<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookingTable;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStock;
use App\Models\StockDocument;
use App\Services\InventoryIngredientNameReview;
use App\Support\IngredientIdentity;
use App\Support\InventoryCatalog;
use App\Support\InventoryCatalog as Catalog;
use App\Support\InventoryValidation;
use App\Support\StockDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockCatalogController extends Controller
{
    public function reviewName(Request $request, InventoryIngredientNameReview $reviewer)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = InventoryValidation::validate($request, ['ingredient_name_vi' => 'required|string|max:255']);
        try {
            $result = $reviewer->review($data['ingredient_name_vi']);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => Catalog::text('Chưa thể kiểm tra/dịch tên nguyên liệu. Hãy thử lại, chưa lưu tên chưa được xác minh.', 'Ingredient name review/translation is unavailable. Retry before saving an unverified name.')], 503);
        }

        return response()->json(['valid' => $result['valid'], 'name_vi' => $result['name_vi'], 'name_en' => $result['name_en'], 'message' => $result['valid'] ? '' : $reviewer->message($result)]);
    }

    public function save(Request $request, ?int $id = null)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = InventoryValidation::validate($request, [
            'ingredient_key' => 'prohibited', 'ingredient_code' => 'prohibited', 'cost_per_unit' => 'prohibited', 'ingredient_name' => 'nullable|string|max:255', 'ingredient_name_vi' => 'required|string|max:255',
            'ingredient_group' => ['required', Rule::in(Catalog::GROUPS)], 'aliases' => 'nullable|array', 'aliases.*' => 'string|max:255',
            'stock_kind' => 'required|in:solid,liquid', 'quantity_unit' => 'required|in:g,ml', 'purchase_unit' => ['required', Rule::in(Catalog::UNITS)],
            'purchase_to_stock_factor' => 'required|numeric|decimal:0,4|gt:0|max:1000000',
            'ingredient_price' => 'required|numeric|decimal:0,4|gt:0|max:999999999999',
            'preparation_basis' => 'required|in:input_weight,edible_weight', 'yield_percent' => 'nullable|numeric|gt:0|lte:100',
            'minimum_stock' => 'required|numeric|decimal:0,3|min:0|max:999999999', 'expiry_warning_days' => 'required|integer|min:1|max:3650',
        ]);
        $data['ingredient_name_vi'] = Catalog::name($data['ingredient_name_vi']);
        $reviewer = app(InventoryIngredientNameReview::class);
        try {
            $review = $reviewer->review($data['ingredient_name_vi']);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => Catalog::text('Chưa thể kiểm tra/dịch tên nguyên liệu. Hãy thử lại trước khi lưu.', 'Ingredient name review/translation is unavailable. Retry before saving.')], 503);
        }
        if (! $review['valid']) {
            throw ValidationException::withMessages(['ingredient_name_vi' => $reviewer->message($review)]);
        }
        $data['ingredient_name'] = $review['name_en'];
        if (isset(Catalog::STANDARD_FACTORS[$data['purchase_unit']])) {
            $data['purchase_to_stock_factor'] = Catalog::STANDARD_FACTORS[$data['purchase_unit']];
        }
        if (($data['stock_kind'] === 'solid' && in_array($data['purchase_unit'], ['ml', 'l'])) || ($data['stock_kind'] === 'liquid' && in_array($data['purchase_unit'], ['g', 'kg']))) {
            throw ValidationException::withMessages(['purchase_unit' => Catalog::text('Đơn vị mua không phù hợp loại nguyên liệu.', 'Purchase unit does not match the ingredient type.')]);
        }
        if (($data['stock_kind'] === 'solid' ? 'g' : 'ml') !== $data['quantity_unit'] || ($data['preparation_basis'] === 'edible_weight' && empty($data['yield_percent']))) {
            throw ValidationException::withMessages(['quantity_unit' => InventoryCatalog::text('Kiểm tra đơn vị và tỷ lệ thu hồi.', 'Check unit and yield.')]);
        }
        $data['cost_per_unit'] = StockDecimal::div($data['ingredient_price'],$data['purchase_to_stock_factor'],4);
        if (StockDecimal::cmp($data['cost_per_unit'],0) <= 0 || StockDecimal::cmp($data['cost_per_unit'],'99999999.9999') > 0) {
            throw ValidationException::withMessages(['ingredient_price'=>Catalog::text('Giá nguyên liệu sau quy đổi về g/ml phải lớn hơn 0 và nằm trong giới hạn lưu trữ.', 'Ingredient cost converted to g/ml must be positive and within the storage limit.')]);
        }
        unset($data['ingredient_price']);
        $ingredient = DB::transaction(function () use ($id, $data) {
            // Serialize manual catalog edits so concurrent requests cannot pass the same name check.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['inventory-catalog-names']);
            $ingredient = $id ? Ingredient::whereKey($id)->lockForUpdate()->firstOrFail() : new Ingredient;
            $normalize = function ($name) {
                $name = Catalog::name((string) $name);
                if (class_exists(\Normalizer::class)) {
                    $name = \Normalizer::normalize($name, \Normalizer::FORM_C);
                }

                return mb_strtolower($name, 'UTF-8');
            };
            foreach (['ingredient_name_vi', 'ingredient_name'] as $field) {
                $duplicate = Ingredient::when($id, fn ($query) => $query->where('ingredient_id', '<>', $id))->get(['ingredient_id', $field])->first(fn ($row) => $normalize($row->$field) === $normalize($data[$field]));
                if ($duplicate) {
                    throw ValidationException::withMessages([$field => Catalog::text('Tên nguyên liệu đã được sử dụng bởi '.$duplicate->ingredient_code.'. Hãy dùng nguyên liệu đã có hoặc đặt tên phân biệt đúng bản chất.', 'This ingredient name is already used by '.$duplicate->ingredient_code.'. Use the existing ingredient or a name that identifies a genuinely different ingredient.')]);
                }
            }
            if (! $id) {
                $data['ingredient_key'] = IngredientIdentity::key($data['ingredient_name']);
            }
            if (! $id && Ingredient::where('ingredient_key', $data['ingredient_key'])->exists()) {
                throw ValidationException::withMessages(['ingredient_name' => Catalog::text('Nguyên liệu đã có trong danh mục.', 'This ingredient already exists.')]);
            }
            if ($id && ($ingredient->stocks()->exists() || $ingredient->dishRules()->exists())) {
                foreach (['stock_kind', 'quantity_unit', 'preparation_basis', 'yield_percent'] as $field) {
                    if ((string) ($data[$field] ?? '') !== (string) ($ingredient->$field ?? '') && ! ($field === 'yield_percent' && is_numeric($data[$field] ?? null) && (float) $data[$field] === (float) $ingredient->$field)) {
                        throw ValidationException::withMessages([$field => InventoryCatalog::text('Thuộc tính đang được sử dụng, không đổi trực tiếp.', 'This property is in use and cannot be changed directly.')]);
                    }
                }
            }
            $ingredient->fill($data);
            if (! $id) {
                $ingredient->fill(['approval_status' => 'approved', 'is_active' => true]);
            }
            $ingredient->save();

            return $ingredient;
        });

        return response()->json(['data' => [...$ingredient->toArray(), 'ingredient_code' => $ingredient->ingredient_code, 'ingredient_price' => StockDecimal::mul($ingredient->cost_per_unit,$ingredient->purchase_to_stock_factor,4)]], $id ? 200 : 201);
    }

    public function toggle(Request $request, int $id)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = InventoryValidation::validate($request, ['is_discontinued' => 'required|boolean']);

        return DB::transaction(function () use ($id, $data) {
            $ingredient = Ingredient::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($data['is_discontinued']) {
                $dishes = DB::table('dish_ingredient_rules')->join('dishes', 'dishes.dish_id', '=', 'dish_ingredient_rules.dish_id')->where('ingredient_id', $id)->where('dishes.is_active', true)->whereNull('dishes.deleted_at')->pluck('dishes.dish_id');
                $held = IngredientReservation::where('ingredient_id', $id)->where('status', 'active')->exists();
                $stock = IngredientStock::where('ingredient_id', $id)->where('quantity_left', '>', 0)->exists();
                $orders = IngredientReservation::where('ingredient_id', $id)->whereIn('status', ['active', 'consumed'])->where(function ($query) {
                    $query->whereExists(function ($q) {
                        $q->selectRaw('1')->from('booking_tables')->whereColumn('order_id', 'ingredient_stock_reservations.order_id')->whereNotIn('booking_status', BookingTable::persistedStatuses(['completed', 'rejected', 'compensated', 'no_show', 'cancelled', 'converted_to_delivery']));
                    })->orWhereExists(function ($q) {
                        $q->selectRaw('1')->from('deliveries')->whereColumn('order_id', 'ingredient_stock_reservations.order_id')->whereNotIn('delivery_status', ['completed', 'cancelled', 'rejected', 'failed']);
                    })->orWhereExists(function ($q) {
                        $q->selectRaw('1')->from('kitchen_order_runs')->whereColumn('order_id', 'ingredient_stock_reservations.order_id')->whereIn('status', ['queued', 'cooking']);
                    });
                })->exists();
                $draft = StockDocument::where('status', 'draft')->get()->contains(fn ($d) => collect($d->draft_items)->contains(fn ($line) => (int) $line['ingredient_id'] === $id));
                if ($dishes->isNotEmpty() || $held || $stock || $orders || $draft) {
                    $reasons = [];
                    if ($stock) {
                        $quantity = StockDecimal::value(IngredientStock::where('ingredient_id', $id)->sum('quantity_left'));
                        $reasons[] = Catalog::text('còn tồn '.$quantity.' '.$ingredient->quantity_unit, 'stock remains: '.$quantity.' '.$ingredient->quantity_unit);
                    }
                    if ($dishes->isNotEmpty()) {
                        $reasons[] = Catalog::text('còn '.$dishes->count().' món đang bán sử dụng nguyên liệu', $dishes->count().' active dishes use this ingredient');
                    }
                    if ($held) {
                        $reasons[] = Catalog::text('còn nguyên liệu đang giữ cho đơn', 'stock is reserved for orders');
                    }
                    if ($orders) {
                        $reasons[] = Catalog::text('còn đơn đang xử lý', 'orders are still in progress');
                    }
                    if ($draft) {
                        $reasons[] = Catalog::text('còn phiếu nháp liên quan', 'draft documents reference this ingredient');
                    }

                    return response()->json(['code' => 'RESOURCE_IN_USE', 'message' => Catalog::text('Chưa thể ngừng sử dụng: ', 'Cannot discontinue: ').implode('; ', $reasons).'.', 'details' => ['dish_ids' => $dishes, 'reservations' => $held, 'stock' => $stock, 'orders' => $orders, 'drafts' => $draft]], 409);
                }
            }
            $ingredient->update(['is_discontinued' => $data['is_discontinued']]);

            return response()->json(['data' => $ingredient]);
        });
    }
}
