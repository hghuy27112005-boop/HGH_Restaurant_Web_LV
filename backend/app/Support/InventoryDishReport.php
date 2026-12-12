<?php
namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Aggregate recorded cooking costs; count each order item once regardless of ingredients/lots. */
final class InventoryDishReport
{
    private static function base(Request $request)
    {
        $data = InventoryValidation::validate($request, ['channel'=>'nullable|in:booking_table,delivery','ingredient_filter'=>'nullable|boolean','ingredient_ids'=>'nullable|array|max:1000','ingredient_ids.*'=>'integer|min:1','page'=>'nullable|integer|min:1']);
        [$from,$until] = InventoryReportPeriod::bounds($request);
        $query = DB::table('ingredient_stock_transactions as t')
            ->join('ingredient_stocks as s','s.ingredient_stock_id','=','t.ingredient_stock_id')
            ->leftJoin('stock_document_items as di','di.transaction_id','=','t.ingredient_transaction_id')
            ->leftJoin('order_items as oi',fn ($join) => $join->on('oi.order_item_id','=','di.order_item_id')->on('oi.order_id','=','t.order_id')->on('di.ingredient_id','=','s.ingredient_id'))
            ->leftJoin('dishes as d','d.dish_id','=','oi.dish_id')
            ->leftJoin('orders as o','o.order_id','=','t.order_id')
            ->where('t.transaction_type','consumption')->where('t.created_at','>=',$from)->where('t.created_at','<',$until);
        InventoryHistoryDates::apply($query,$request,['t.created_at']);
        if (!empty($data['channel'])) $query->where('o.order_type',$data['channel']);
        if ($request->boolean('ingredient_filter')) $query->whereIn('s.ingredient_id',$data['ingredient_ids'] ?? []);
        return $query;
    }

    public static function summary(Request $request): array
    {
        $base = self::base($request);
        $unlinked = (clone $base)->whereNull('d.dish_id')->count();
        $base->whereNotNull('d.dish_id');
        $items = (clone $base)->select('oi.order_item_id','d.dish_id','oi.quantity')->distinct();
        $servings = DB::query()->fromSub($items,'used_items')->selectRaw('dish_id, SUM(quantity) AS servings')->groupBy('dish_id');
        $costs = (clone $base)->selectRaw('d.dish_id, d.dish_name AS name_vi, d.dish_name_en AS name_en, SUM(COALESCE(ROUND(t.quantity*t.cost_per_stock_unit,2),0)) AS known_cost_total, COUNT(*) FILTER (WHERE t.cost_per_stock_unit IS NULL) AS unknown_cost_movements')->groupBy('d.dish_id','d.dish_name','d.dish_name_en');
        $page = DB::query()->fromSub($costs,'costs')->joinSub($servings,'counts','counts.dish_id','=','costs.dish_id')->select('costs.*','counts.servings')->orderByDesc('counts.servings')->orderBy('costs.dish_id')->paginate(10);
        $page->through(fn ($row) => ['dish_id'=>$row->dish_id,'name_vi'=>$row->name_vi,'name_en'=>$row->name_en,'servings'=>(int)$row->servings,
            'cost_total'=>$row->unknown_cost_movements ? null : StockDecimal::value($row->known_cost_total,2),'known_cost_total'=>StockDecimal::value($row->known_cost_total,2),'unknown_cost_movements'=>(int)$row->unknown_cost_movements]);
        return ['data'=>$page->items(),'last_page'=>$page->lastPage(),'total'=>$page->total(),'unattributed_movements'=>$unlinked];
    }

    public static function details(Request $request, int $dishId): array
    {
        $rows = self::base($request)->where('d.dish_id',$dishId)->join('ingredients as i','i.ingredient_id','=','s.ingredient_id')
            ->selectRaw('i.ingredient_id, i.ingredient_name_vi AS name_vi, i.ingredient_name AS name_en, t.unit_code AS unit, SUM(t.quantity) AS quantity, SUM(COALESCE(ROUND(t.quantity*t.cost_per_stock_unit,2),0)) AS known_cost_total, COUNT(*) FILTER (WHERE t.cost_per_stock_unit IS NULL) AS unknown_cost_movements')
            ->groupBy('i.ingredient_id','i.ingredient_name_vi','i.ingredient_name','t.unit_code')->orderBy('i.ingredient_id')->get();
        return ['data'=>$rows->map(fn ($row) => ['ingredient_id'=>$row->ingredient_id,'name_vi'=>$row->name_vi,'name_en'=>$row->name_en,'unit'=>$row->unit,'quantity'=>StockDecimal::value($row->quantity),
            'cost_total'=>$row->unknown_cost_movements ? null : StockDecimal::value($row->known_cost_total,2),'unknown_cost_movements'=>(int)$row->unknown_cost_movements])];
    }
}
