<?php

namespace Tests\Feature;

use App\Models\SaleOffEvent;
use App\Models\User;
use App\Services\CustomerChatbotTools;
use App\Services\GeminiChatbotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class ChatbotFunctionCallingTest extends TestCase
{
    use RefreshDatabase;

    public function test_tool_arguments_cannot_select_another_users_identity_or_time_range(): void
    {
        $authenticatedUser = User::factory()->create();
        $tools = app(CustomerChatbotTools::class);

        foreach ([
            [CustomerChatbotTools::GET_ACTIVE_PROMOTIONS, ['date' => '2026-12-01']],
            [CustomerChatbotTools::GET_MY_ORDERS, ['user_id' => $authenticatedUser->user_id + 1]],
            [CustomerChatbotTools::GET_MY_ORDERS, ['order_id' => 'OTHER-ORDER']],
            [CustomerChatbotTools::GET_MY_ORDERS, ['fields' => ['address', 'tele_number']]],
        ] as [$toolName, $arguments]) {
            $rejected = false;

            try {
                $tools->invoke($toolName, $arguments, $authenticatedUser);
            } catch (InvalidArgumentException) {
                $rejected = true;
            }
            $this->assertTrue($rejected, "Tool {$toolName} must reject unexpected arguments.");
        }
    }

    public function test_active_promotions_are_time_filtered_and_return_only_public_fields(): void
    {
        $now = Carbon::create(2026, 12, 1, 12, 0, 0, config('app.timezone'));
        $this->travelTo($now);
        $user = User::factory()->create();

        SaleOffEvent::create([
            'name' => 'Active promotion',
            'sale_off_percentage' => 15,
            'start_time' => $now->copy()->subHour(),
            'end_time' => $now->copy(),
        ]);
        SaleOffEvent::create([
            'name' => 'Starts later',
            'sale_off_percentage' => 20,
            'start_time' => $now->copy()->addSecond(),
            'end_time' => $now->copy()->addHour(),
        ]);
        SaleOffEvent::create([
            'name' => 'Already ended',
            'sale_off_percentage' => 10,
            'start_time' => $now->copy()->subHours(2),
            'end_time' => $now->copy()->subSecond(),
        ]);

        $result = app(CustomerChatbotTools::class)->invoke(
            CustomerChatbotTools::GET_ACTIVE_PROMOTIONS,
            [],
            $user
        );

        $this->assertCount(1, $result['promotions']);
        $this->assertSame(
            ['name', 'discount_percent', 'starts_at', 'ends_at', 'starts_weekday'],
            array_keys($result['promotions'][0])
        );
        $this->assertSame('Active promotion', $result['promotions'][0]['name']);
        $this->assertSame(15.0, $result['promotions'][0]['discount_percent']);
        $this->assertSame($now->toIso8601String(), $result['promotions'][0]['ends_at']);
    }

    public function test_upcoming_promotions_respect_vietnamese_month_boundaries(): void
    {
        $now = Carbon::create(2026, 12, 1, 0, 0, 0, 'Asia/Ho_Chi_Minh');
        $this->travelTo($now);
        $user = User::factory()->create();

        $this->createPromotionAtUtc('First moment after month start', '2026-11-30 17:00:01', '2026-11-30 18:00:01');
        $this->createPromotionAtUtc('Last evening of month', '2026-12-31 16:30:00', '2026-12-31 17:00:00');
        $this->createPromotionAtUtc('After month end', '2026-12-31 17:30:00', '2026-12-31 18:00:00');

        $result = app(CustomerChatbotTools::class)->invoke(
            CustomerChatbotTools::GET_ACTIVE_PROMOTIONS,
            [],
            $user
        );

        $this->assertSame(
            ['First moment after month start', 'Last evening of month'],
            array_column($result['upcoming_this_month'], 'name')
        );
        $this->assertSame('2026-12-31T23:30:00+07:00', $result['upcoming_this_month'][1]['starts_at']);
        $this->assertSame(
            'Upcoming events are listed through 2026-12-31 inclusive (Asia/Ho_Chi_Minh); events starting after this date are not included.',
            $result['range_note']
        );
    }

    public function test_upcoming_promotion_weekday_and_times_are_converted_from_utc_to_vietnam_time(): void
    {
        $now = Carbon::create(2026, 12, 1, 0, 0, 0, 'Asia/Ho_Chi_Minh');
        $this->travelTo($now);
        $user = User::factory()->create();
        $this->createPromotionAtUtc('Sunday promotion', '2026-12-05 18:00:00', '2026-12-05 19:00:00');

        $result = app(CustomerChatbotTools::class)->invoke(
            CustomerChatbotTools::GET_ACTIVE_PROMOTIONS,
            [],
            $user
        );

        $promotion = $result['upcoming_this_month'][0];
        $this->assertSame('2026-12-06T01:00:00+07:00', $promotion['starts_at']);
        $this->assertSame('2026-12-06T02:00:00+07:00', $promotion['ends_at']);
        $this->assertSame('Sunday', $promotion['starts_weekday']);
        $this->assertSame(
            ['name', 'discount_percent', 'starts_at', 'ends_at', 'starts_weekday'],
            array_keys($promotion)
        );
    }

    public function test_upcoming_promotions_are_limited_to_ten_and_sorted_by_start_time(): void
    {
        $now = Carbon::create(2026, 12, 1, 0, 0, 0, 'Asia/Ho_Chi_Minh');
        $this->travelTo($now);
        $user = User::factory()->create();

        foreach (range(12, 1) as $day) {
            $utcStart = Carbon::create(2026, 12, $day, 1, 0, 0, 'Asia/Ho_Chi_Minh')->setTimezone('UTC');
            $this->createPromotionAtUtc(
                'Promotion ' . $day,
                $utcStart->format('Y-m-d H:i:s'),
                $utcStart->copy()->addHour()->format('Y-m-d H:i:s')
            );
        }

        $result = app(CustomerChatbotTools::class)->invoke(
            CustomerChatbotTools::GET_ACTIVE_PROMOTIONS,
            [],
            $user
        );

        $this->assertCount(10, $result['upcoming_this_month']);
        $this->assertSame(
            range(1, 10),
            array_map(
                static fn (array $promotion): int => (int) substr($promotion['name'], strlen('Promotion ')),
                $result['upcoming_this_month']
            )
        );
    }

    public function test_unknown_tool_names_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(CustomerChatbotTools::class)->invoke(
            'arbitrary_database_query',
            [],
            User::factory()->create()
        );
    }

    public function test_function_call_rounds_preserve_model_content_and_normalize_only_the_final_answer(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $modelContent = [
            'role' => 'model',
            'parts' => [[
                'functionCall' => [
                    'name' => CustomerChatbotTools::GET_MY_ORDERS,
                    'args' => (object) [],
                ],
                'thought_signature' => 'opaque-signature',
            ]],
            'thought_signature' => 'content-signature',
        ];
        $requests = [];
        $this->fakeGeminiResponses([
            ['candidates' => [['content' => $modelContent]]],
            ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Orders retrieved.']]]]]],
            $this->freeformAnswerResponse('There are no orders in your account.'),
        ], $requests);

        $result = $this->answerFor($user);

        $this->assertSame('There are no orders in your account.', $result['reply']);
        $this->assertCount(3, $requests);
        $this->assertArrayHasKey('tools', $requests[0]);
        $this->assertArrayNotHasKey('generationConfig', $requests[0]);
        $this->assertEquals($modelContent, $requests[1]['contents'][1]);
        $this->assertStringContainsString('"args":{}', Http::recorded()[1][0]->body());
        $this->assertSame(
            [
                'functionResponse' => [
                    'name' => CustomerChatbotTools::GET_MY_ORDERS,
                    'response' => ['result' => ['orders' => [], 'has_more' => false]],
                ],
            ],
            $requests[1]['contents'][2]['parts'][0]
        );
        $this->assertArrayNotHasKey('tools', $requests[2]);
        $this->assertSame('application/json', $requests[2]['generationConfig']['responseMimeType']);
    }

    public function test_no_function_call_falls_back_to_the_existing_freeform_json_request(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $requests = [];
        $this->fakeGeminiResponses([
            ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'No live lookup needed.']]]]]],
            $this->freeformAnswerResponse('I can help with that.'),
        ], $requests);

        $result = $this->answerFor($user);

        $this->assertSame('I can help with that.', $result['reply']);
        $this->assertCount(2, $requests);
        $this->assertArrayHasKey('tools', $requests[0]);
        $this->assertArrayNotHasKey('generationConfig', $requests[0]);
        $this->assertArrayNotHasKey('tools', $requests[1]);
        $this->assertSame('application/json', $requests[1]['generationConfig']['responseMimeType']);
    }

    public function test_gemini_tool_request_error_falls_back_without_exposing_a_tool_error(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $requests = [];
        $this->fakeGeminiResponses([
            Http::response(['error' => ['message' => 'Function calling unavailable']], 400),
            $this->freeformAnswerResponse('I can help with that.'),
        ], $requests);

        $result = $this->answerFor($user);

        $this->assertSame('I can help with that.', $result['reply']);
        $this->assertCount(2, $requests);
        $this->assertArrayHasKey('tools', $requests[0]);
        $this->assertArrayNotHasKey('tools', $requests[1]);
        $this->assertSame('application/json', $requests[1]['generationConfig']['responseMimeType']);
    }

    public function test_tool_execution_stops_after_three_rounds(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $toolRoundResponse = [
            'candidates' => [[
                'content' => [
                    'role' => 'model',
                    'parts' => [[
                        'functionCall' => [
                        'name' => CustomerChatbotTools::GET_MY_ORDERS,
                            'args' => (object) [],
                        ],
                    ]],
                ],
            ]],
        ];
        $requests = [];
        $this->fakeGeminiResponses([
            $toolRoundResponse,
            $toolRoundResponse,
            $toolRoundResponse,
            $this->freeformAnswerResponse('There are no orders in your account.'),
        ], $requests);

        $result = $this->answerFor($user);

        $this->assertSame('There are no orders in your account.', $result['reply']);
        $this->assertCount(4, $requests);
        $this->assertCount(3, array_filter($requests, static fn (array $request): bool => isset($request['tools'])));
        $this->assertArrayNotHasKey('tools', $requests[3]);
        $this->assertSame('application/json', $requests[3]['generationConfig']['responseMimeType']);
    }

    private function answerFor(User $user): array
    {
        return app(GeminiChatbotService::class)->answerFreeform(
            'What is the status of my latest order?',
            'en',
            authenticatedUser: $user
        );
    }

    private function freeformAnswerResponse(string $reply): array
    {
        return [
            'candidates' => [[
                'content' => ['parts' => [[
                    'text' => json_encode([
                        'reply' => $reply,
                        'visual_audience' => 'customer',
                    ]),
                ]]],
            ]],
        ];
    }

    private function createPromotionAtUtc(string $name, string $start, string $end): SaleOffEvent
    {
        $timezone = 'Asia/Ho_Chi_Minh';

        return SaleOffEvent::create([
            'name' => $name,
            'sale_off_percentage' => 15,
            'start_time' => Carbon::parse($start, 'UTC')->setTimezone($timezone),
            'end_time' => Carbon::parse($end, 'UTC')->setTimezone($timezone),
        ]);
    }

    private function fakeGeminiResponses(array $responses, array &$requests): void
    {
        Http::fake(function ($request) use (&$responses, &$requests) {
            $requests[] = $request->data();
            $response = array_shift($responses);

            return $response instanceof \Illuminate\Http\Client\Response || $response instanceof \GuzzleHttp\Promise\PromiseInterface
                ? $response
                : Http::response($response);
        });
    }
}
