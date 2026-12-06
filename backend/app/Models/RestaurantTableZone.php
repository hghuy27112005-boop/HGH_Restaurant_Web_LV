<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestaurantTableZone extends Model
{
    protected $table = 'restaurant_table_zones';
    public $timestamps = false;

    protected $fillable = ['floor', 'zone_code', 'row_count', 'column_count'];
    protected $casts = ['floor' => 'integer', 'row_count' => 'integer', 'column_count' => 'integer'];
}
