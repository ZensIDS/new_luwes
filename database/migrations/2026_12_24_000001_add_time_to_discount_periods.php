<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Jam mulai / sampai (opsional). NULL = sejak 00:00 / sampai akhir hari, sehingga data lama tidak berubah. */
return new class extends Migration
{
    private const TABLES = ['outlet_price_promos', 'outlet_price_discount_schedules'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            foreach (['start_time', 'end_time'] as $column) {
                if (Schema::hasTable($name) && ! Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->time($column)->nullable());
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            foreach (['start_time', 'end_time'] as $column) {
                if (Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
