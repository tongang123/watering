<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WateringState extends Model
{
    protected $fillable = [
        'moisture',
        'is_raining',
        'tank_empty',
        'pump_state',
        'manual_override'
    ];

    protected $attributes = [
        'moisture' => 0,
        'is_raining' => false,
        'tank_empty' => false,
        'pump_state' => 'OFF',
        'manual_override' => 'AUTO'
    ];
}
