<?php

namespace Tests\Feature;

use App\Services\GeminiChatbotService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FavoriteRecommendationValidationTest extends TestCase
{
    private array $favorites = [['dish_id'=>1,'name_vi'=>'Tôm chiên','ingredients'=>'Tôm']];
    private array $menu = [['dish_id'=>2,'name_vi'=>'Tôm hấp','ingredients'=>'Tôm'], ['dish_id'=>7,'name_vi'=>'Rau luộc','ingredients'=>'Rau']];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function ai(array $scores): void
    {
        Http::fake(['generativelanguage.googleapis.com/*'=>Http::response([
            'candidates'=>[['content'=>['parts'=>[['text'=>json_encode(['scores'=>$scores])]]]]],
        ])]);
    }

    private static function row(mixed $id, mixed $score = 75): array
    {
        return ['candidate_id'=>$id,'ingredient_score'=>$score,'flavor_score'=>75,'technique_score'=>75,'role_score'=>75];
    }

    public function test_schema_restricts_candidates_and_backend_maps_only_verified_tokens_to_real_ids(): void
    {
        $this->ai([self::row('dish_7',50),self::row('dish_2',90)]);
        $service = app(GeminiChatbotService::class);
        $this->assertSame([2,7],$service->recommendDishesByFavorites($this->favorites,$this->menu));
        Http::assertSent(function ($request) {
            $schema = $request->data()['generationConfig']['responseSchema']['properties']['scores'];
            return $schema['minItems'] === 2 && $schema['maxItems'] === 2
                && $schema['items']['properties']['candidate_id']['enum'] === ['dish_2','dish_7']
                && $schema['items']['properties']['ingredient_score']['minimum'] === 0
                && $schema['items']['properties']['ingredient_score']['maximum'] === 100;
        });
        // Equivalent ordering reuses only the previously validated cache entry.
        $this->assertSame([2,7],$service->recommendDishesByFavorites($this->favorites,array_reverse($this->menu)));
        Http::assertSentCount(1);
    }

    public static function invalidResponses(): array
    {
        return [
            'favorite returned'=>[[self::row('dish_1'),self::row('dish_2'),self::row('dish_7')]],
            'unknown candidate'=>[[self::row('dish_2'),self::row('dish_999')]],
            'duplicate candidate'=>[[self::row('dish_2'),self::row('dish_2')]],
            'missing candidate'=>[[self::row('dish_2')]],
            'numeric ID instead of token'=>[[self::row(2),self::row('dish_7')]],
            'float score'=>[[self::row('dish_2',75.5),self::row('dish_7')]],
            'numeric string score'=>[[self::row('dish_2','75'),self::row('dish_7')]],
            'score over 100'=>[[self::row('dish_2',101),self::row('dish_7')]],
            'negative score'=>[[self::row('dish_2',-1),self::row('dish_7')]],
            'scores object instead of list'=>[['one'=>self::row('dish_2'),'two'=>self::row('dish_7')]],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function test_backend_rejects_bad_output_even_if_provider_ignores_schema_and_never_caches_it(array $bad): void
    {
        $sequence = Http::sequence();
        foreach ([$bad, [self::row('dish_2'),self::row('dish_7')]] as $rows) {
            $sequence->push(['candidates'=>[['content'=>['parts'=>[['text'=>json_encode(['scores'=>$rows])]]]]]]);
        }
        Http::fake(['generativelanguage.googleapis.com/*'=>$sequence]);
        $service = app(GeminiChatbotService::class);
        try {
            $service->recommendDishesByFavorites($this->favorites,$this->menu);
            $this->fail('Invalid provider output must not be accepted.');
        } catch (\RuntimeException $error) {
            $this->assertStringStartsWith('Gemini ', $error->getMessage());
        }
        $this->assertSame([2,7],$service->recommendDishesByFavorites($this->favorites,$this->menu));
        Http::assertSentCount(2); // Invalid output must never be cached.
    }

    public function test_empty_menu_does_not_call_ai_and_low_affinity_is_not_padded(): void
    {
        $service = app(GeminiChatbotService::class);
        $this->assertSame([],$service->recommendDishesByFavorites($this->favorites,[]));
        Http::assertNothingSent();
        $this->ai([self::row('dish_2',0),self::row('dish_7',0)]);
        $this->assertSame([],$service->recommendDishesByFavorites($this->favorites,$this->menu));
    }
}
