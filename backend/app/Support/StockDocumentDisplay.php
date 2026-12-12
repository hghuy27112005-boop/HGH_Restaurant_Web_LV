<?php

namespace App\Support;

use App\Models\Ingredient;
use App\Models\IngredientStockLot;
use App\Models\StockDocument;
use App\Support\StockDecimal as D;

/** Read-only presentation of historical stock-unit lines in their purchase units. */
final class StockDocumentDisplay
{
    public static function items(StockDocument $document): array
    {
        $document->loadMissing('items');
        $ingredients = Ingredient::whereIn('ingredient_id', $document->items->pluck('ingredient_id'))->get()->keyBy('ingredient_id');
        $lots = IngredientStockLot::whereIn('inventory_lot_id', $document->items->pluck('inventory_lot_id'))->get()->keyBy('inventory_lot_id');

        return $document->items->map(function ($item) use ($ingredients, $lots) {
            $row = $item->toArray();
            $ingredient = $ingredients->get($item->ingredient_id);
            $lot = $lots->get($item->inventory_lot_id);
            $stockUnit = $ingredient?->quantity_unit;
            $purchaseUnit = $lot?->purchase_unit && $lot->purchase_unit !== $stockUnit ? $lot->purchase_unit : $ingredient?->purchase_unit;
            $factor = $lot?->purchase_unit === $purchaseUnit ? $lot->purchase_to_stock_factor : $ingredient?->purchase_to_stock_factor;
            if ($item->unit === $stockUnit && $purchaseUnit && $purchaseUnit !== $stockUnit && $factor && D::cmp($factor, 0) > 0) {
                $row['unit'] = $purchaseUnit;
                $row['actual_quantity'] = D::div($item->stock_quantity, $factor, 9);
                $row['document_quantity'] = $item->document_quantity === null ? null : D::div($item->document_quantity, $factor, 9);
                $row['unit_price'] = $item->unit_price === null ? null : D::mul($item->unit_price, $factor, 6);
            }

            return $row;
        })->all();
    }
}
