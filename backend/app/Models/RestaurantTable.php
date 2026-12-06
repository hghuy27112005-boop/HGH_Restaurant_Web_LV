<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestaurantTable extends Model
{
    protected $table = 'restaurant_tables';
    
    protected $primaryKey = 'restaurant_table_id';
    public $incrementing = true;
    protected $keyType = 'integer';

    public $timestamps = true;

    protected $fillable = [
        'table_number', 'is_active',
        'table_type_id',
        'floor', 'zone_code', 'map_x', 'map_y',
    ];

    protected $casts = [
        'table_number' => 'integer',
        'is_active' => 'boolean',
        'floor' => 'integer', 'map_x' => 'integer', 'map_y' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // ============================================
    // RELATIONSHIPS
    // ============================================

    public function tableType()
    {
        return $this->belongsTo(TableType::class, 'table_type_id', 'table_type_id');
    }

    public function bookings()
    {
        return $this->hasMany(BookingTable::class, 'restaurant_table_id', 'restaurant_table_id');
    }
}
