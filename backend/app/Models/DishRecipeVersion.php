<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DishRecipeVersion extends Model
{
    protected $fillable = ['dish_id', 'version', 'status', 'snapshot', 'created_by', 'published_by', 'published_at'];
    protected $casts = ['snapshot' => 'array', 'published_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            foreach (['dish_id', 'version', 'snapshot', 'created_by'] as $field) {
                if ($version->isDirty($field)) throw new \LogicException('Recipe version snapshots are immutable; save a new revision.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Recipe version history is retained.'));
    }
}
