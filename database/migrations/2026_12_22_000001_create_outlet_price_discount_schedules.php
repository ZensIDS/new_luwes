<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penampungan jadwal Diskon Toko massal (berlaku mulai / sampai). Saat periode selesai, Diskon Toko
 * pada aturan yang masih bernilai promo diset ke 0. Sengaja tanpa foreign key agar aman untuk
 * sinkronisasi database lokal <-> hosting.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outlet_price_discount_schedules')) {
            return;
        }

        Schema::create('outlet_price_discount_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('outlet_id')->index();
            $table->string('scope', 20);                       // all | folder | brand
            $table->string('scope_value', 100)->nullable();
            $table->string('scope_label', 150)->nullable();
            $table->string('type', 20);                        // nominal | percentage
            $table->decimal('value', 15, 2);
            $table->boolean('overwrite')->default(true);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();               // null = permanen
            // scheduled | active | ended | cancelled | completed (permanen, sudah diterapkan)
            $table->string('status', 20)->default('scheduled')->index();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->unsignedInteger('rule_count')->default(0);      // aturan yang diisi diskon saat mulai
            $table->unsignedInteger('restored_count')->default(0);  // aturan yang diset 0 saat selesai
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_price_discount_schedules');
    }
};
