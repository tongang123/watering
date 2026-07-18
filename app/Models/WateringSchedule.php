<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WateringSchedule extends Model
{
    protected $fillable = [
        'start_time',
        'duration',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean'
    ];
}
