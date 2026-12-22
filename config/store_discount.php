<?php

return [
    /*
    | Menjalankan jadwal Diskon Toko massal (mulai / selesai) otomatis lewat scheduler Laravel.
    | Default: ikut DB_SYNC_ENABLED, yaitu aktif di PC server lokal dan mati di hosting, sehingga
    | jadwal tidak dikerjakan dobel di dua sisi. Untuk server tunggal tanpa sinkron, isi
    | STORE_DISCOUNT_SCHEDULER=true di .env (dan pastikan cron `schedule:run` berjalan tiap menit).
    */
    'scheduler_enabled' => (bool) env('STORE_DISCOUNT_SCHEDULER', env('DB_SYNC_ENABLED', false)),
];
