<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OutletPricePromo extends Model
{
    use SoftDeletes;

    /** Diskon yang bisa diberi jangka waktu: awalan kolom => judul. */
    public const DISCOUNTS = [
        'disc_brand' => 'Disc Reg',
        'disc_tambahan' => 'Disc Tambahan 1',
        'disc_tambahan_2' => 'Disc Tambahan 2',
        'disc_tambahan_3' => 'Disc Tambahan 3',
        'disc_tambahan_4' => 'Disc Tambahan 4',
    ];

    protected $fillable = [
        'outlet_id', 'product_id', 'disc_brand_type', 'disc_brand_value',
        'disc_tambahan_type', 'disc_tambahan_value', 'disc_tambahan_2_type', 'disc_tambahan_2_value',
        'disc_tambahan_3_type', 'disc_tambahan_3_value', 'disc_tambahan_4_type', 'disc_tambahan_4_value',
        'starts_on', 'ends_on', 'created_by',
    ];

    protected $casts = [
        'disc_brand_value' => 'float',
        'disc_tambahan_value' => 'float',
        'disc_tambahan_2_value' => 'float',
        'disc_tambahan_3_value' => 'float',
        'disc_tambahan_4_value' => 'float',
        'starts_on' => 'date',
        'ends_on' => 'date',
    ];

    public function periodLabel(): string
    {
        return $this->starts_on->format('d/m/y') . ' - ' . $this->ends_on->format('d/m/y');
    }
}
