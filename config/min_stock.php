<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Basis perhitungan min stok otomatis
    |--------------------------------------------------------------------------
    |
    | receipts : 3 bulan BARANG MASUK toko (DO + POUT yang benar-benar menambah stok toko,
    |            ditambah DO lama yang belum punya movement). Ini default.
    | sales    : 3 bulan PENJUALAN (rumus lama). Dipakai hanya untuk rollback.
    |
    | Nilai default sengaja ada di file ini (bukan di .env) supaya server lokal dan hosting
    | otomatis sama walau .env tidak diisi. Isi MIN_STOCK_BASIS=sales di .env KEDUA server
    | (DbSync tidak menyinkronkan .env) hanya bila perlu rollback, lalu jalankan php artisan cache:clear.
    |
    */

    'basis' => env('MIN_STOCK_BASIS', 'receipts'),

    /*
    |--------------------------------------------------------------------------
    | Guard lonjakan (hanya basis receipts)
    |--------------------------------------------------------------------------
    |
    | Qty barang masuk tiap bulan dipotong maksimal (spike_cap x median bulanan) per outlet x produk,
    | supaya kiriman besar sekali (stok awal, event) tidak membuat min stok melambung.
    | Produk dengan masuk stabil tidak berubah. Isi MIN_STOCK_SPIKE_CAP=0 untuk mematikan guard.
    |
    */

    'spike_cap' => (float) env('MIN_STOCK_SPIKE_CAP', 2.0),

];