<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use RuntimeException;

class DishAiDraftCache
{
    /** Reuse only identical inputs; never cache exceptions as successful reviews. */
    public function remember(string $purpose, array $inputs, callable $generate): array
    {
        $key = 'dish-ai-draft:v1:'.auth()->id().':'.$purpose.':'.hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR));
        $cached = cache()->get($key);
        if (is_array($cached)) return $cached;
        if (cache()->has($key.':cooldown')) throw new RuntimeException('Dish AI is temporarily unavailable for these inputs.');
        try {
            $result = $generate();
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            cache()->put($key.':cooldown', true, now()->addMinute());
            throw $exception;
        }
        cache()->put($key, $result, now()->addHours(24));
        return $result;
    }
}
