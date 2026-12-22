<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Pembersihan: rancangan awal jadwal diskon memakai tabel catatan nilai lama. Rancangan final cukup
 * satu tabel (diskon selesai = 0), jadi tabel itu dan dua kolom yang tidak terpakai dihapus bila ada.
 * Aman dijalankan di database yang belum pernah memiliki tabel tersebut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('outlet_price_discount_schedule_items');

        if (Schema::hasTable('outlet_price_discount_schedules')) {
            foreach (['skipped_busy', 'kept_count'] as $column) {
                if (Schema::hasColumn('outlet_price_discount_schedules', $column)) {
                    Schema::dropColumns('outlet_price_discount_schedules', [$column]);
                }
            }
        }
    }

    public function down(): void
    {
        // Tidak ada yang dikembalikan: tabel dan kolom itu sudah tidak dipakai.
    }
};
