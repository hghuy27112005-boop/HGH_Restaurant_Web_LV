<?php

namespace App\Services;

use App\Models\IngredientStockTransaction;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use App\Support\StockDecimal as D;
use Illuminate\Support\Str;

/** Groups immutable movements without creating a second reservation or balance. */
class StockDocumentService
{
    private ?StockDocument $context = null;

    private ?array $lineContext = null;

    private bool $lineRecorded = false;

    public function hasContext(): bool
    {
        return $this->context !== null;
    }

    public function within(StockDocument $document, array $line, callable $callback): mixed
    {
        $previous = [$this->context, $this->lineContext, $this->lineRecorded];
        [$this->context, $this->lineContext, $this->lineRecorded] = [$document, $line, false];
        try {
            return $callback();
        } finally {
            [$this->context, $this->lineContext, $this->lineRecorded] = $previous;
        }
    }

    public function create(string $kind, ?int $actor, ?string $orderId = null, ?string $requestKey = null, ?string $reason = null): StockDocument
    {
        // An identity-backed suffix remains unique under concurrent requests.
        $document = StockDocument::create([
            'code' => 'TMP-'.Str::uuid(), 'kind' => $kind, 'request_key' => $requestKey ?? Str::uuid(),
            'order_id' => $orderId, 'created_by' => $actor, 'document_date' => now(), 'reason' => $reason,
            'total' => '0.00', 'cost_complete' => true,
        ]);
        $document->update(['code' => ($kind === 'receipt' ? 'PN-' : 'PX-').now()->format('Ymd').'-'.str_pad((string) $document->id, 4, '0', STR_PAD_LEFT)]);

        return $document;
    }

    public function record(IngredientStockTransaction $movement, ?int $orderItemId = null): void
    {
        if (! in_array($movement->transaction_type, ['receipt', 'issue', 'consumption']) && ! ($this->context && $movement->transaction_type === 'reversal')) {
            return;
        }
        $kind = $movement->transaction_type === 'receipt' ? 'receipt' : 'issue';
        $document = $this->context;
        if (! $document && $movement->order_id) {
            $document = StockDocument::where('order_id', $movement->order_id)->lockForUpdate()->first();
        }
        $document ??= $this->create($kind, $movement->actor_user_id, $movement->order_id, reason: $movement->reason);
        if ($document->status === 'confirmed') {
            throw new \LogicException('Cannot append to a confirmed document.');
        }
        $lot = $movement->lot;
        $ingredient = $movement->stock->ingredient;
        $receipt = $kind === 'receipt' && $movement->transaction_type !== 'reversal';
        $quantity = $receipt ? $lot->purchase_quantity : $movement->quantity;
        $price = $receipt ? ($this->lineContext['unit_price'] ?? D::div($lot->purchase_cost, $quantity)) : $movement->cost_per_stock_unit;
        $amount = $receipt ? $lot->purchase_cost : ($price === null ? null : D::mul($quantity, $price, 2));
        $unit = $receipt ? $lot->purchase_unit : $movement->unit_code;
        if (! $receipt && isset($this->lineContext['issue_factor'])) {
            $factor = $this->lineContext['issue_factor'];
            $quantity = D::div($movement->quantity, $factor, 9);
            $price = $price === null ? null : D::mul($price, $factor, 6);
            $unit = $this->lineContext['issue_unit'];
        }
        StockDocumentItem::create([
            'document_id' => $document->id, 'transaction_id' => $movement->ingredient_transaction_id,
            'ingredient_id' => $ingredient->ingredient_id, 'inventory_lot_id' => $lot->inventory_lot_id,
            'order_item_id' => $orderItemId,
            'name_vi' => $ingredient->ingredient_name_vi ?? '', 'name_en' => $ingredient->ingredient_name ?? '',
            'ingredient_code' => $ingredient->ingredient_code, 'batch_code' => $lot->batch_code,
            'unit' => $unit,
            'document_quantity' => ! $this->lineRecorded ? ($this->lineContext['document_quantity'] ?? null) : null,
            'actual_quantity' => $quantity, 'stock_quantity' => $movement->quantity,
            'unit_price' => $price, 'amount' => $amount, 'expiry_date' => $lot->expiry_date,
            'note' => $this->lineContext['note'] ?? null,
        ]);
        $this->lineRecorded = true;
        $document->total = D::add($document->total, $amount ?? '0', 2);
        $document->cost_complete = $document->cost_complete && $amount !== null;
        $document->save();
        // Bulk receipt/issue and order cooking finalize after all lines succeed.
        if (! $this->context && ! $movement->order_id) {
            $this->confirm($document);
        }
    }

    public function confirm(StockDocument $document): void
    {
        $document->refresh();
        if ($document->status !== 'confirmed') {
            $document->update(['status' => 'confirmed', 'confirmed_at' => now(), 'draft_items' => null]);
        }
    }
}
