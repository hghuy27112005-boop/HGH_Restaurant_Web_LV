<?php
namespace App\Support;

use App\Models\IngredientStockTransaction;
use Carbon\Carbon;
use Illuminate\Http\Request;

final class InventoryReportPeriod
{
    public static function bounds(Request $request): array
    {
        $data = InventoryValidation::validate($request, ['from'=>'nullable|date','to'=>'nullable|date|after_or_equal:from']);
        $ranges = InventoryHistoryDates::ranges($request);
        $selected = array_fill_keys(array_map(fn ($range) => substr($range[0],0,10),$ranges),true);
        if ($ranges) return [Carbon::parse($ranges[0][0]),Carbon::parse($ranges[array_key_last($ranges)][1]),$selected];
        if ($request->boolean('calendar')) return [Carbon::parse(IngredientStockTransaction::min('created_at') ?? today())->startOfDay(),today()->addDay(),[]];
        return [Carbon::parse($data['from'] ?? now()->subDays(29)->toDateString())->startOfDay(),Carbon::parse($data['to'] ?? today()->toDateString())->startOfDay()->addDay(),[]];
    }
}
