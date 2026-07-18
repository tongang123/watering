<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SensorLog extends Model
{
    protected $fillable = [
        'moisture',
        'is_raining',
        'tank_empty',
        'pump_state'
    ];
}
