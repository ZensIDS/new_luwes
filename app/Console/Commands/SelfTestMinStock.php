<?php

namespace App\Console\Commands;

use App\Models\DeliveryOrder;
use App\Models\OutletPurchase;
use App\Models\Penjualan;
use App\Models\RefundPembelian;
use App\Models\RefundPenjualan;
use App\Models\StockAdjustment;
use App\Services\MinimumStockCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tahap F todolist_mis_stock.md: uji skenario basis "receipts" memakai data uji sementara.
 *
 * Tiap skenario berjalan di dalam transaksi database lalu di-ROLLBACK, jadi data asli tidak berubah.
 * Tanggal uji memakai tahun 2024 (as-of 2024-04-15, jendela 2024-01-01 s/d 2024-03-31) supaya tidak
 * bercampur dengan data asli. Memakai 2 outlet dan 12 produk pertama yang sudah ada di database.
 *
 *   php artisan min-stock:selftest
 *   php artisan min-stock:selftest --only=F13
 *
 * Tidak dijalankan di production kecuali --force. Cakupan: F2-F9, F10, F11, F12, F13, F14, F15, F17.
 * F1 (regresi basis sales vs angka lama), F16 (tampilan) dan F18 (unit test) dicek terpisah.
 */
class SelfTestMinStock extends Command
{
    protected $signature = 'min-stock:selftest {--only= : Jalankan satu skenario saja, mis. F13} {--force : Izinkan di production}';

    protected $description = 'Uji skenario basis receipts (data uji dalam transaksi, di-rollback).';

    private MinimumStockCalculator $calc;
    private Carbon $asOf;
    private Carbon $start;
    private Carbon $end;
    private int $o1;
    private int $o2;
    /** @var array<int> */
    private array $p = [];
    private int $seq = 0;
    private int $pass = 0;
    private int $fail = 0;

    public function handle(MinimumStockCalculator $calc): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Ditolak di production. Pakai --force bila memang yakin.');

            return self::FAILURE;
        }

        $this->calc = $calc;
        $this->asOf = Carbon::parse('2024-04-15')->endOfDay();
        [$this->start, $this->end] = $calc->window($this->asOf);

        $outlets = DB::table('outlets')->orderBy('id')->limit(2)->pluck('id')->all();
        $this->p = DB::table('products')->orderBy('id')->limit(12)->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (count($outlets) < 2 || count($this->p) < 12) {
            $this->error('Butuh minimal 2 outlet dan 12 produk di database.');

            return self::FAILURE;
        }
        [$this->o1, $this->o2] = array_map('intval', $outlets);

        $this->info("Jendela {$this->start->toDateString()} s/d {$this->end->toDateString()} | outlet {$this->o1},{$this->o2}");

        $only = strtoupper((string) $this->option('only'));
        $scenarios = [
            'F2' => 'f2', 'F3' => 'f3', 'F4' => 'f4', 'F5' => 'f5', 'F6' => 'f6', 'F7' => 'f7',
            'F8' => 'f8', 'F9' => 'f9', 'F10' => 'f10', 'F11' => 'f11', 'F12' => 'f12',
            'F13' => 'f13', 'F14' => 'f14', 'F15' => 'f15', 'F17' => 'f17',
        ];

        $oldCap = config('min_stock.spike_cap');
        $oldBasis = config('min_stock.basis');
        $oldFormula = config('min_stock.formula');
        config(['min_stock.basis' => 'receipts', 'min_stock.spike_cap' => 0, 'min_stock.formula' => 'average']); // Tahap G

        foreach ($scenarios as $code => $method) {
            if ($only !== '' && $only !== $code) {
                continue;
            }
            DB::beginTransaction();
            try {
                $this->$method($code);
            } catch (\Throwable $e) {
                $this->fail++;
                $this->error("[$code] ERROR: ".$e->getMessage());
            } finally {
                DB::rollBack();
            }
        }

        config(['min_stock.basis' => $oldBasis, 'min_stock.spike_cap' => $oldCap, 'min_stock.formula' => $oldFormula]);

        $this->line('');
        $this->line("Lolos: {$this->pass} | Gagal: {$this->fail}");

        return $this->fail ? self::FAILURE : self::SUCCESS;
    }

    // ---------------------------------------------------------------- skenario

    private function f2(string $c): void
    {
        $a = $this->p[0];
        $b = $this->p[1];
        // DO delivered, qty 12, qty_sent 10, ada movement qty_in 10.
        $do = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 12, 10]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 10, '2024-02-10 09:00:00');
        // DO lama (tanpa movement), qty 12, qty_sent 10.
        $this->makeDo($this->o1, 'delivered', '2024-02-11', [[$b, 12, 10]]);

        $this->eq($c, 'DO bermovement: qty_sent 10 terhitung 10', $this->qty($this->o1, $a), 10.0);
        $this->eq($c, 'DO lama (fallback): terhitung qty_sent 10', $this->qty($this->o1, $b), 10.0);
    }

    private function f3(string $c): void
    {
        [$a, $b] = [$this->p[0], $this->p[1]];
        $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 12, 0]]);
        $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$b, 12, null]]);

        $this->eq($c, 'qty_sent 0: qty tidak terhitung', $this->qty($this->o1, $a), 0.0);
        $this->eq($c, 'qty_sent NULL: qty tidak terhitung', $this->qty($this->o1, $b), 0.0);
        $this->eq($c, 'qty_sent 0/NULL: frekuensi 0', $this->events($this->o1), 0);
    }

    private function f4(string $c): void
    {
        [$a, $b] = [$this->p[0], $this->p[1]];
        $this->makeDo($this->o1, 'sent', '2024-02-10', [[$a, 5, 5]]); // tanpa movement
        $do = $this->makeDo($this->o1, 'sent', '2024-02-10', [[$b, 5, 5]]);
        $this->moveIn($this->o1, $b, DeliveryOrder::class, $do, 5, '2024-02-10 09:00:00'); // dengan movement

        $this->eq($c, 'DO sent tanpa movement tidak terhitung', $this->qty($this->o1, $a), 0.0);
        $this->eq($c, 'DO sent dengan movement tidak terhitung', $this->qty($this->o1, $b), 0.0);
        $this->eq($c, 'DO sent: frekuensi 0', $this->events($this->o1), 0);
    }

    private function f5(string $c): void
    {
        [$a, $b, $d] = [$this->p[0], $this->p[1], $this->p[2]];
        foreach ([[$a, 'draft'], [$b, 'pending']] as [$prod, $status]) {
            $po = $this->makePout($this->o1, $status, '2024-02-10', [[$prod, 10, null]]);
            $this->moveIn($this->o1, $prod, OutletPurchase::class, $po, 10, '2024-02-10 09:00:00');
        }
        $po = $this->makePout($this->o1, 'received', '2024-02-10', [[$d, 10, 8]]);
        $this->moveIn($this->o1, $d, OutletPurchase::class, $po, 8, '2024-02-10 09:00:00');

        $this->eq($c, 'POUT draft tidak terhitung', $this->qty($this->o1, $a), 0.0);
        $this->eq($c, 'POUT pending tidak terhitung', $this->qty($this->o1, $b), 0.0);
        $this->eq($c, 'POUT received qty 10, diterima 8 -> 8', $this->qty($this->o1, $d), 8.0);
        $this->eq($c, 'Frekuensi hanya POUT received (1)', $this->events($this->o1), 1);
    }

    private function f6(string $c): void
    {
        $a = $this->p[0];
        foreach ([Penjualan::class, RefundPenjualan::class, StockAdjustment::class] as $i => $type) {
            $this->moveIn($this->o1, $a, $type, 900000 + $i, 7, '2024-02-10 09:00:00');
        }
        $this->eq($c, 'Retur/pembatalan penjualan/Set Stock bukan barang masuk', $this->qty($this->o1, $a), 0.0);
        $this->eq($c, 'Frekuensi 0', $this->events($this->o1), 0);
    }

    private function f7(string $c): void
    {
        $a = $this->p[0];
        $do = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 10, 10]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 10, '2024-02-10 09:00:00');
        // Retur outlet ke gudang = movement keluar toko.
        $this->moveRaw($this->o1, $a, 'out', RefundPembelian::class, 900001, 0, 4, '2024-02-20 09:00:00');

        $this->eq($c, 'Retur outlet ke gudang tidak mengurangi barang masuk', $this->qty($this->o1, $a), 10.0);
    }

    private function f8(string $c): void
    {
        $a = $this->p[0];
        $do = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 10, 10]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 10, '2024-02-10 09:00:00');
        // Movement sisi gudang (owner_id NULL) untuk DO yang sama.
        $this->moveRaw(null, $a, 'in', DeliveryOrder::class, $do, 3, 0, '2024-02-10 09:00:00', null);

        $this->eq($c, 'Movement sisi gudang tidak terhitung', $this->qty($this->o1, $a), 10.0);
        $this->eq($c, 'Frekuensi 1 dokumen', $this->events($this->o1), 1);
    }

    private function f9(string $c): void
    {
        $a = $this->p[0];
        $do = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 10, 10]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 10, '2024-02-10 09:00:00', 'settleDeficit 3');

        $this->eq($c, 'Masuk 10 menutup stok minus 3 tetap terhitung 10', $this->qty($this->o1, $a), 10.0);
    }

    private function f10(string $c): void
    {
        [$a, $b, $d] = [$this->p[0], $this->p[1], $this->p[2]];
        foreach ([[$a, '2024-01-01 00:00:00'], [$b, '2024-03-31 23:59:59'], [$d, '2024-04-01 00:00:00']] as [$prod, $at]) {
            $do = $this->makeDo($this->o1, 'delivered', substr($at, 0, 10), [[$prod, 5, 5]]);
            $this->moveIn($this->o1, $prod, DeliveryOrder::class, $do, 5, $at);
        }
        $this->eq($c, 'Hari pertama jendela (01-01 00:00:00) terhitung', $this->qty($this->o1, $a), 5.0);
        $this->eq($c, 'Hari terakhir (03-31 23:59:59) terhitung', $this->qty($this->o1, $b), 5.0);
        $this->eq($c, 'Bulan berjalan (04-01) tidak terhitung', $this->qty($this->o1, $d), 0.0);
    }

    private function f11(string $c): void
    {
        [$a, $b] = [$this->p[0], $this->p[1]];
        // a: masuk pertama Maret (bulan ke-3 jendela) -> belum eligible.
        $do = $this->makeDo($this->o1, 'delivered', '2024-03-10', [[$a, 30, 30]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 30, '2024-03-10 09:00:00');
        // b: masuk pertama Desember 2023 (>= 3 bulan lalu), qty jendela 30 (1 dokumen).
        $do0 = $this->makeDo($this->o1, 'delivered', '2023-12-20', [[$b, 5, 5]]);
        $this->moveIn($this->o1, $b, DeliveryOrder::class, $do0, 5, '2023-12-20 09:00:00');
        $do1 = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$b, 30, 30]]);
        $this->moveIn($this->o1, $b, DeliveryOrder::class, $do1, 30, '2024-02-10 09:00:00');

        $r = $this->calc->forOutlet($this->o1, [$a, $b], $this->asOf);
        $this->eq($c, 'Masuk pertama Maret -> insufficient, min 0', [$r[$a]['source'], $r[$a]['min_dasar']], ['insufficient', 0]);
        // Tahap G: 30 masuk di jendela / 3 = 10 (tanpa faktor).
        $this->eq($c, 'Masuk pertama Des 2023 -> auto, min 10 (30 / 3)', [$r[$b]['source'], $r[$b]['min_dasar']], ['auto', 10]);
    }

    private function f12(string $c): void
    {
        $a = $this->p[0];
        DB::table('products')->where('id', $a)->update(['min_stock' => 99]);
        $this->moveIn($this->o1, $a, StockAdjustment::class, 900002, 50, '2024-02-10 09:00:00'); // Set Stock

        $w = $this->calc->forWarehouse([$a], $this->asOf)[$a];
        $o = $this->calc->forOutlet($this->o1, [$a], $this->asOf)[$a];
        $this->eq($c, 'Gudang: hanya Set Stock -> insufficient, min 0 (min manual 99 tidak dipakai)', [$w['source'], $w['min_dasar']], ['insufficient', 0]);
        $this->eq($c, 'Outlet: hanya Set Stock -> insufficient, min 0', [$o['source'], $o['min_dasar']], ['insufficient', 0]);
    }

    private function f13(string $c): void
    {
        $a = $this->p[0];
        // 1 DO + 2 POUT = 3 kejadian
        $do = $this->makeDo($this->o1, 'delivered', '2024-01-10', [[$a, 3, 3]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 3, '2024-01-10 09:00:00');
        foreach (['2024-02-10', '2024-03-10'] as $d) {
            $po = $this->makePout($this->o1, 'received', $d, [[$a, 3, 3]]);
            $this->moveIn($this->o1, $a, OutletPurchase::class, $po, 3, $d.' 09:00:00');
        }
        $this->eq($c, '1 DO + 2 POUT = 3 kejadian', $this->events($this->o1), 3);
        $r = $this->calc->forOutlet($this->o1, [$a], $this->asOf)[$a];
        // Tahap G: faktor tidak dipakai lagi, frekuensi tidak berpengaruh. 9 masuk / 3 = 3.
        $this->eq($c, '3 kejadian -> tanpa faktor, min 3 (9 / 3)', [$r['frequency'], $r['factor'], $r['min_dasar']], [null, 1.0, 3]);

        // tambah 6 DO lagi -> 9 kejadian = 3/bulan -> faktor 1,25
        for ($i = 0; $i < 6; $i++) {
            $d2 = $this->makeDo($this->o1, 'delivered', '2024-02-1'.$i, [[$a, 1, 1]]);
            $this->moveIn($this->o1, $a, DeliveryOrder::class, $d2, 1, '2024-02-1'.$i.' 09:00:00');
        }
        $this->eq($c, '9 kejadian', $this->events($this->o1), 9);
        $r = $this->calc->forOutlet($this->o1, [$a], $this->asOf)[$a];
        // 15 masuk / 3 = 5, jumlah kejadian tidak mengubah hasil.
        $this->eq($c, '9 kejadian -> tanpa faktor, min 5 (15 / 3)', [$r['frequency'], $r['factor'], $r['min_dasar']], [null, 1.0, 5]);
    }

    private function f14(string $c): void
    {
        $a = $this->p[0];
        // Outlet 1: masuk pertama Des 2023, jendela 30 (1 dokumen). Outlet 2: pertama Des 2023, jendela 60 (1 dokumen).
        foreach ([[$this->o1, 30], [$this->o2, 60]] as [$o, $qty]) {
            $d0 = $this->makeDo($o, 'delivered', '2023-12-20', [[$a, 1, 1]]);
            $this->moveIn($o, $a, DeliveryOrder::class, $d0, 1, '2023-12-20 09:00:00');
            $d1 = $this->makeDo($o, 'delivered', '2024-02-10', [[$a, $qty, $qty]]);
            $this->moveIn($o, $a, DeliveryOrder::class, $d1, $qty, '2024-02-10 09:00:00');
        }
        $m1 = $this->calc->forOutlet($this->o1, [$a], $this->asOf)[$a]['min_dasar'];
        $m2 = $this->calc->forOutlet($this->o2, [$a], $this->asOf)[$a]['min_dasar'];
        $w = $this->calc->forWarehouse([$a], $this->asOf)[$a]['min_dasar'];
        $this->eq($c, "Min gudang = jumlah min outlet ($m1 + $m2)", $w, $m1 + $m2);
    }

    private function f15(string $c): void
    {
        $a = $this->p[0];
        $d0 = $this->makeDo($this->o1, 'delivered', '2023-12-20', [[$a, 1, 1]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $d0, 1, '2023-12-20 09:00:00');
        $d1 = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 30, 30]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $d1, 30, '2024-02-10 09:00:00');
        DB::table('product_minimum_adjustments')->insert([
            'product_id' => $a, 'adjustment_percentage' => 20, 'active_from' => '2024-01-01',
            'active_until' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $w = $this->calc->forWarehouse([$a], $this->asOf)[$a];
        $o = $this->calc->forOutlet($this->o1, [$a], $this->asOf)[$a];
        $expected = (int) ceil($w['min_dasar'] * 1.2);
        $this->eq($c, 'Gudang: min_final = CEIL(dasar x 1,2)', [$w['min_dasar'], $w['min_final']], [$w['min_dasar'], $expected]);
        $this->eq($c, 'Outlet: min_final = CEIL(dasar x 1,2)', $o['min_final'], (int) ceil($o['min_dasar'] * 1.2));
    }

    private function f17(string $c): void
    {
        [$a, $b, $d, $e] = [$this->p[0], $this->p[1], $this->p[2], $this->p[3]];
        // a: DO dengan movement 10 DAN item qty_sent 10 -> terhitung 10 (tidak dobel 20).
        $do = $this->makeDo($this->o1, 'delivered', '2024-02-10', [[$a, 10, 10]]);
        $this->moveIn($this->o1, $a, DeliveryOrder::class, $do, 10, '2024-02-10 09:00:00');
        // b: DO lama received_date kosong -> delivery_date (Maret).
        $this->makeDo($this->o1, 'delivered', null, [[$b, 4, 4]], '2024-03-05');
        // d: DO lama received_date dan delivery_date kosong -> tanggal dibuat (Februari).
        $this->makeDo($this->o1, 'delivered', null, [[$d, 6, 6]], null, '2024-02-02 08:00:00');
        // e: DO lama tanggal terima di luar jendela (April) -> tidak terhitung.
        $this->makeDo($this->o1, 'delivered', '2024-04-02', [[$e, 9, 9]]);

        $this->eq($c, 'DO bermovement tidak dobel (10)', $this->qty($this->o1, $a), 10.0);
        $this->eq($c, 'DO lama tanpa received_date memakai delivery_date', $this->qty($this->o1, $b), 4.0);
        $this->eq($c, 'DO lama tanpa kedua tanggal memakai tanggal dibuat', $this->qty($this->o1, $d), 6.0);
        $this->eq($c, 'DO lama di luar jendela tidak terhitung', $this->qty($this->o1, $e), 0.0);
    }

    // ---------------------------------------------------------------- helper hitung

    private function qty(int $outlet, int $product): float
    {
        $agg = $this->calc->receiptAggregates($this->start, $this->end, $outlet, [$product]);

        return (float) ($agg['sales'][$outlet.'-'.$product] ?? 0);
    }

    private function events(int $outlet): int
    {
        return (int) ($this->calc->receiptEventCounts($this->start, $this->end, $outlet)[$outlet] ?? 0);
    }

    private function eq(string $code, string $label, $actual, $expected): void
    {
        $ok = $actual == $expected;
        $ok ? $this->pass++ : $this->fail++;
        $fmt = fn ($v) => is_array($v) ? json_encode($v) : (string) $v;
        $this->line(($ok ? '  <info>OK</info>   ' : '  <error>GAGAL</error>').' ['.$code.'] '.$label.($ok ? '' : ' | hasil '.$fmt($actual).', harusnya '.$fmt($expected)));
    }

    // ---------------------------------------------------------------- helper data uji

    private function stockId(int $outlet, int $product): int
    {
        $this->seq++;

        return (int) DB::table('owner_stocks')->insertGetId([
            'owner_id' => $outlet, 'product_id' => $product, 'qty' => 0,
            'batch_number' => 'SELFTEST-'.$this->seq.'-'.uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<int, array{0:int,1:?int,2:?int}> $items [product, qty, qty_sent] */
    private function makeDo(int $outlet, string $status, ?string $receivedDate, array $items, ?string $deliveryDate = null, ?string $createdAt = null): int
    {
        $this->seq++;
        $created = $createdAt ?? '2024-02-01 08:00:00';
        $id = (int) DB::table('delivery_orders')->insertGetId([
            'code' => 'SELFTEST-DO-'.$this->seq.'-'.uniqid(), 'owner_id' => $outlet, 'status' => $status,
            'delivery_date' => $deliveryDate ?? $receivedDate, 'received_date' => $receivedDate,
            'created_at' => $created, 'updated_at' => $created,
        ]);
        foreach ($items as [$product, $qty, $sent]) {
            DB::table('delivery_order_items')->insert([
                'delivery_order_id' => $id, 'product_id' => $product, 'qty' => $qty, 'qty_sent' => $sent,
                'created_at' => $created, 'updated_at' => $created,
            ]);
        }

        return $id;
    }

    /** @param array<int, array{0:int,1:?int,2:?int}> $items [product, qty, qty_received] */
    private function makePout(int $outlet, string $status, string $date, array $items): int
    {
        $this->seq++;
        $id = (int) DB::table('outlet_purchases')->insertGetId([
            'code' => 'SELFTEST-PO-'.$this->seq.'-'.uniqid(), 'outlet_id' => $outlet, 'supplier_id' => null,
            'purchase_date' => $date, 'status' => $status, 'received_at' => $status === 'received' ? $date.' 09:00:00' : null,
            'created_at' => $date.' 08:00:00', 'updated_at' => $date.' 08:00:00',
        ]);
        foreach ($items as [$product, $qty, $received]) {
            DB::table('outlet_purchase_items')->insert([
                'outlet_purchase_id' => $id, 'product_id' => $product, 'qty' => $qty, 'qty_received' => $received,
                'harga_beli' => 0, 'subtotal' => 0, 'created_at' => $date.' 08:00:00', 'updated_at' => $date.' 08:00:00',
            ]);
        }

        return $id;
    }

    private function moveIn(int $outlet, int $product, string $refType, int $refId, int $qty, string $at, ?string $notes = null): void
    {
        $this->moveRaw($outlet, $product, 'in', $refType, $refId, $qty, 0, $at, $this->stockId($outlet, $product), $notes);
    }

    private function moveRaw(?int $outlet, int $product, string $type, string $refType, int $refId, int $in, int $out, string $at, ?int $stockId = null, ?string $notes = null): void
    {
        if ($outlet !== null && $stockId === null) {
            $stockId = $this->stockId($outlet, $product);
        }
        DB::table('stock_movements')->insert([
            'product_id' => $product, 'owner_id' => $outlet, 'owner_stock_id' => $stockId, 'type' => $type,
            'reference_type' => $refType, 'reference_id' => $refId, 'qty_in' => $in, 'qty_out' => $out,
            'notes' => $notes, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }
}