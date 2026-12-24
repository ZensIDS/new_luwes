<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutletPriceDiscountSchedule extends Model
{
    use Concerns\HasDiscountPeriod;

    protected $fillable = [
        'outlet_id', 'scope', 'scope_value', 'scope_label', 'type', 'value', 'overwrite',
        'starts_on', 'ends_on', 'start_time', 'end_time', 'status', 'applied_at', 'restored_at',
        'rule_count', 'restored_count', 'created_by',
    ];

    protected $casts = [
        'value' => 'float',
        'overwrite' => 'boolean',
        'starts_on' => 'date',
        'ends_on' => 'date',
        'applied_at' => 'datetime',
        'restored_at' => 'datetime',
    ];
}
