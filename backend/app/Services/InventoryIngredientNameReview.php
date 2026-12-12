<?php

namespace App\Services;

use App\Support\InventoryCatalog;
use Illuminate\Support\Facades\Cache;

class InventoryIngredientNameReview
{
    public function review(string $name): array
    {
        $name = InventoryCatalog::name($name);
        if (! preg_match('/\p{L}/u', $name) || preg_match('/[\r\n<>]|\b(?:ver(?:sion)?|v)\s*\d+\b/iu', $name)) {
            return ['valid' => false, 'name_vi' => $name, 'name_en' => '', 'reason_vi' => 'Hãy dùng tên nguyên liệu có nghĩa, không thêm nhãn phiên bản hoặc nội dung ghi chú.', 'reason_en' => 'Use a meaningful ingredient name without version labels or notes.'];
        }
        $key = 'inventory-name-review:v1:'.hash('sha256', config('services.gemini.model').'|'.mb_strtolower($name));
        $result = Cache::remember($key, now()->addHours(6), fn () => app(GeminiChatbotService::class)->reviewInventoryIngredientName($name));

        return [...$result, 'name_vi' => $name, 'name_en' => $result['valid'] ? InventoryCatalog::name($result['name_en']) : ''];
    }

    public function message(array $result): string
    {
        return InventoryCatalog::text($result['reason_vi'] ?: 'Tên chưa xác định được là một nguyên liệu hợp lệ.', $result['reason_en'] ?: 'The name could not be identified as a valid ingredient.');
    }
}
