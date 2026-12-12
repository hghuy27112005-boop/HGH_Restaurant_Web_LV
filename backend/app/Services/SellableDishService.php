<?php

namespace App\Services;

use App\Models\Dish;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Central gate for dishes that are currently approved for customer sale. */
class SellableDishService
{
    /** @param array<int, int|string> $dishIds @return array<int, bool> */
    public function availabilityByDishIds(array $dishIds): array
    {
        $ids = collect($dishIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        if ($ids->isEmpty()) return [];

        $rows = DB::table('dish_ingredient_rules as rules')
            ->leftJoin('dish_recipe_measurements as measurements', function ($join): void {
                $join->on('measurements.dish_id', '=', 'rules.dish_id')
                    ->on('measurements.ingredient_id', '=', 'rules.ingredient_id');
            })
            ->leftJoin('ingredients', 'ingredients.ingredient_id', '=', 'rules.ingredient_id')
            ->whereIn('rules.dish_id', $ids)
            ->select([
                'rules.dish_id', 'rules.ingredient_id', 'ingredients.approval_status', 'ingredients.is_discontinued', 'ingredients.quantity_unit as stock_unit',
                'measurements.quantity_unit as recipe_unit', 'measurements.quantity_standard',
            ])->get()->groupBy('dish_id');
        $ingredientIds = $rows->flatten()->pluck('ingredient_id')->unique()->values()->all();
        $available = app(InventoryLedgerService::class)->availableStockQuantities($ingredientIds);

        $result = [];
        foreach ($ids as $id) {
            $dishRows = $rows->get($id, collect());
            $result[$id] = $dishRows->isNotEmpty() && $dishRows->every(function ($row) use ($available): bool {
                $quantity = is_numeric($row->quantity_standard) ? (float) $row->quantity_standard : 0.0;
                return !$row->is_discontinued && $row->approval_status === 'approved'
                    && in_array($row->stock_unit, ['g', 'ml'], true)
                    && $row->recipe_unit === $row->stock_unit
                    && $quantity > 0
                    && (float) ($available[(int) $row->ingredient_id] ?? 0) + 0.0005 >= $quantity;
            });
        }
        return $result;
    }

    public function publicMenuQuery(?Builder $query = null): Builder
    {
        return ($query ?? Dish::query())
            ->where('dishes.is_active', true)
            ->whereExists(function ($published): void {
                $published->selectRaw('1')
                    ->from('dish_recipe_versions')
                    ->whereColumn('dish_recipe_versions.dish_id', 'dishes.dish_id')
                    ->where('dish_recipe_versions.status', 'published');
            });
    }

    public function isSellable(int $dishId): bool
    {
        return $this->publicMenuQuery()->where('dishes.dish_id', $dishId)->exists();
    }

    /** @param array<int, int|string> $dishIds */
    public function assertDishIds(array $dishIds, bool $lock = false, ?string $language = null): void
    {
        $ids = collect($dishIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        if ($ids->isEmpty()) return;

        if ($lock) {
            // Dish publication/hide operations lock the same dish rows. Holding these
            // locks through payment and reservation prevents a publish-state race.
            $dishes = Dish::query()->whereIn('dish_id', $ids)->orderBy('dish_id')->lockForUpdate()->get(['dish_id', 'is_active']);
            $activeIds = $dishes->where('is_active', true)->pluck('dish_id')->map(fn ($id) => (int) $id);
            $publishedIds = DB::table('dish_recipe_versions')->whereIn('dish_id', $activeIds)
                ->where('status', 'published')->distinct()->pluck('dish_id')->map(fn ($id) => (int) $id);
            $sellableCount = $activeIds->intersect($publishedIds)->count();
        } else {
            $sellableCount = $this->publicMenuQuery()->whereIn('dishes.dish_id', $ids)->distinct()->count('dishes.dish_id');
        }

        if ($sellableCount !== $ids->count()) {
            $english = $language === 'en';
            throw ValidationException::withMessages([
                'items' => $english
                    ? 'One or more dishes are unavailable until an approved recipe version is published.'
                    : 'Một hoặc nhiều món chưa được bán vì chưa có phiên bản công thức được duyệt và công bố.',
            ]);
        }
    }

    public function assertOrderSellable(Order $order, bool $lock = false, ?string $language = null): void
    {
        $order->loadMissing('items');
        $this->assertDishIds($order->items->pluck('dish_id')->all(), $lock, $language);
    }
}
