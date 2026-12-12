<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockDocument extends Model
{
    protected $guarded = [];

    protected $casts = ['draft_items' => 'array', 'document_date' => 'datetime', 'confirmed_at' => 'datetime', 'cost_complete' => 'boolean', 'total' => 'decimal:2'];

    public function items()
    {
        return $this->hasMany(StockDocumentItem::class, 'document_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $document) {
            if ($document->getOriginal('status') === 'confirmed') {
                throw new \LogicException('Confirmed stock documents are immutable.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Stock documents are retained for history.'));
    }
}
