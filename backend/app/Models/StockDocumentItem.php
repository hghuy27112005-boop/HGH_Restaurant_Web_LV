<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockDocumentItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function document()
    {
        return $this->belongsTo(StockDocument::class, 'document_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Stock document lines are immutable.'));
        static::deleting(fn () => throw new \LogicException('Stock document lines are retained for history.'));
    }
}
