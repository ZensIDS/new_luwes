<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Diskon berjangka per produk. Aturan permanen di outlet_prices tidak diubah.
 * Kolom diskon NULL = ikut aturan permanen. Tanpa foreign key agar aman untuk sinkron lokal <-> hosting.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outlet_price_promos')) {
            return;
        }

        Schema::create('outlet_price_promos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('outlet_id');
            $table->unsignedBigInteger('product_id');
            foreach (['disc_brand', 'disc_tambahan', 'disc_tambahan_2', 'disc_tambahan_3', 'disc_tambahan_4'] as $key) {
                $table->string("{$key}_type", 20)->nullable();
                $table->decimal("{$key}_value", 15, 2)->nullable();
            }
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['outlet_id', 'product_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_price_promos');
    }
};
