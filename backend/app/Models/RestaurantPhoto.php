<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestaurantPhoto extends Model
{
    protected $attributes = ['is_illustration' => true];

    protected $fillable = ['table_number', 'restaurant_table_id', 'table_type_id', 'table_capacity', 'path', 'caption_vi', 'caption_en', 'is_illustration', 'sort_order'];

    protected $casts = ['table_number' => 'integer', 'restaurant_table_id' => 'integer', 'table_capacity' => 'integer', 'is_illustration' => 'boolean', 'sort_order' => 'integer'];

    public function tableType()
    {
        return $this->belongsTo(\App\Models\TableType::class, 'table_type_id', 'table_type_id');
    }
}
