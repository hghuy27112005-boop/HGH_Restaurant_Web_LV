<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GeminiChatbotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Http, Route};
use Tests\TestCase;

class GeminiApiKeyRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.api_key_admin'=>'admin-test-key', 'services.gemini.api_key_user'=>'user-test-key',
            'services.gemini.max_requests_per_minute'=>1]);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*'=>Http::response([
            'candidates'=>[['content'=>['parts'=>[['text'=>'Thank you for your feedback.']]]]],
        ])]);
        $probe = function (Request $request) {
            // Even an admin account using a customer feature must use the customer key.
            $request->setUserResolver(fn () => new User(['role'=>'admin']));
            return response()->json(['reply'=>app(GeminiChatbotService::class)->generateRatingResponse(5, null, 'en')]);
        };
        Route::post('/api/gemini-key-probe', $probe);
        Route::post('/api/admin/gemini-key-probe', $probe);
    }

    public function test_each_side_sends_its_own_key_and_keeps_the_same_response(): void
    {
        $this->postJson('/api/gemini-key-probe', ['audience'=>'admin'], ['X-Gemini-Audience'=>'admin'])
            ->assertOk()->assertExactJson(['reply'=>'Thank you for your feedback.']);
        $this->postJson('/api/admin/gemini-key-probe', ['audience'=>'user'])
            ->assertOk()->assertExactJson(['reply'=>'Thank you for your feedback.']);
        $sent = Http::recorded()->pluck(0);
        $this->assertSame(['user-test-key'], $sent[0]->header('x-goog-api-key'));
        $this->assertSame(['admin-test-key'], $sent[1]->header('x-goog-api-key'));
        $this->assertSame($sent[0]->data(), $sent[1]->data());
        Http::assertSentCount(2); // A full user-side limiter does not consume the admin-side slot.
    }

    public function test_missing_user_key_never_falls_back_to_admin_key(): void
    {
        config(['services.gemini.api_key_user'=>'']);
        $this->postJson('/api/gemini-key-probe')->assertOk();
        Http::assertSent(fn ($request) => $request->header('x-goog-api-key') === ['']);
        Http::assertNotSent(fn ($request) => $request->header('x-goog-api-key') === ['admin-test-key']);
    }

    public function test_missing_admin_key_never_falls_back_to_user_key(): void
    {
        config(['services.gemini.api_key_admin'=>'']);
        $this->postJson('/api/admin/gemini-key-probe')->assertOk();
        Http::assertSent(fn ($request) => $request->header('x-goog-api-key') === ['']);
        Http::assertNotSent(fn ($request) => $request->header('x-goog-api-key') === ['user-test-key']);
    }

    public function test_console_maintenance_uses_admin_key(): void
    {
        $this->assertNull(request()->route());
        app(GeminiChatbotService::class)->generateRatingResponse(5, null, 'en');
        Http::assertSent(fn ($request) => $request->header('x-goog-api-key') === ['admin-test-key']);
    }
}
