<?php

namespace App\Console\Commands;

use App\Models\DeliveryOrder;
use App\Models\Outlet;
use App\Models\OutletPurchase;
use App\Services\MinimumStockCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tahap A todolist_min_stock_barang_masuk.md: audit data barang masuk toko (DO + POUT) sebelum min stok
 * berpindah dari basis penjualan ke basis barang masuk (receipts).
 *
 * "Barang masuk" = movement 'in' sisi toko (owner_id terisi) berreferensi DeliveryOrder / OutletPurchase,
 * karena hanya jalur receive() yang menambah stok toko dan selalu menulis movement itu.
 *
 * Hanya MEMBACA data (tidak mengubah apa pun).
 *
 *   php artisan min-stock:audit-receipts
 *   php artisan min-stock:audit-receipts --as-of=2026-12-04 --detail
 *
 * Hasil akhirnya memberi keputusan A7: apakah fallback legacy (sumber dari tabel item) diperlukan.
 *
 * A9  : rincian DO lama (final, tanpa movement toko) per outlet per bulan, untuk memastikan tanggal dan qty dapat dipercaya.
 * A10 : pratinjau "langsung terlihat": berapa pasangan outlet x produk yang eligible bila barang masuk
 *       (movement + DO lama) dipakai, dibanding basis penjualan sekarang.
 */
class AuditMinStockReceipts extends Command
{
    protected $signature = 'min-stock:audit-receipts
        {--as-of= : Tanggal acuan jendela 3 bulan (default: hari ini)}
        {--detail : Tampilkan seluruh dokumen bermasalah, bukan hanya 10 pertama}';

    protected $description = 'Audit data barang masuk toko (DO + POUT) untuk basis min stok receipts, hanya membaca data.';

    private const DO_FINAL = ['delivered', 'completed'];

    private const EPS = 0.0001;

    public function handle(MinimumStockCalculator $calculator): int
    {
        $asOf = $this->option('as-of') ? Carbon::parse($this->option('as-of'))->endOfDay() : now();
        [$windowStart, $windowEnd] = $calculator->window($asOf);
        $limit = $this->option('detail') ? null : 10;

        $this->info('Jendela: '.$windowStart->toDateString().' s/d '.$windowEnd->toDateString());
        $this->line('Sumber barang masuk: stock_movements type=in, owner_id terisi, reference DO/POUT.');
        $this->newLine();

        $this->a1PerOutlet($windowStart, $windowEnd);
        $a2 = $this->a2DoWithoutMovement($limit);
        $a3 = $this->a3PoutWithoutMovement($limit);
        $this->a4ZeroQtySent($limit);
        $this->a5WarehouseSideMovements();
        $a6 = $this->a6QtyMismatch($limit);
        $this->a8NonFinalOrDeleted($limit);
        $this->a9LegacyDo();
        $this->a10Preview($calculator, $windowStart, $windowEnd);

        $this->newLine();
        $this->info('=== A7. Keputusan fallback legacy ===');
        if ($a2 === 0 && $a3 === 0) {
            $this->line('A2 dan A3 = 0: SEMUA dokumen final punya movement penerimaan. Fallback legacy TIDAK diperlukan.');
        } else {
            $this->warn("A2 = {$a2} DO dan A3 = {$a3} POUT final tanpa movement penerimaan.");
            $this->line('Aplikasi dipakai sejak Juli, jadi DO lama tanpa movement adalah barang yang memang masuk toko lewat jalur lama.');
            $this->line('KEPUTUSAN: fallback DO lama (qty_sent + received_date) DIPAKAI. Pastikan tanggal dan qty di A9 masuk akal.');
        }
        if ($a6 > 0) {
            $this->warn("A6: {$a6} dokumen punya qty movement berbeda dengan qty item (kemungkinan terima ganda / data lama). Tinjau sebelum lanjut ke Tahap C.");
        }

        return self::SUCCESS;
    }

    /** A1. Ringkasan barang masuk per outlet di jendela (dari movement). */
    private function a1PerOutlet(Carbon $windowStart, Carbon $windowEnd): void
    {
        $this->info('=== A1. Barang masuk per outlet di jendela ===');

        $rows = $this->receiptMovements()
            ->where('m.created_at', '>=', $windowStart)
            ->where('m.created_at', '<=', $windowEnd)
            ->groupBy('m.owner_id', 'm.reference_type')
            ->selectRaw('m.owner_id, m.reference_type, COUNT(DISTINCT m.reference_id) AS docs, SUM(m.qty_in) AS qty')
            ->get();

        $outlets = Outlet::withTrashed()->pluck('name', 'id');
        $perOutlet = [];
        foreach ($rows as $row) {
            $id = (int) $row->owner_id;
            $perOutlet[$id] ??= ['do' => 0, 'pout' => 0, 'qty' => 0.0];
            if ($row->reference_type === DeliveryOrder::class) {
                $perOutlet[$id]['do'] += (int) $row->docs;
            } else {
                $perOutlet[$id]['pout'] += (int) $row->docs;
            }
            $perOutlet[$id]['qty'] += (float) $row->qty;
        }

        $table = [];
        foreach ($perOutlet as $id => $data) {
            $table[] = [
                $id,
                $outlets[$id] ?? '(outlet tidak ditemukan)',
                $data['do'],
                $data['pout'],
                $data['do'] + $data['pout'],
                $this->num($data['qty']),
            ];
        }
        usort($table, fn ($a, $b) => $a[0] <=> $b[0]);

        $this->line('Outlet dengan barang masuk di jendela: '.count($table).' dari '.Outlet::count());
        if ($table) {
            $this->table(['outlet_id', 'outlet', 'DO diterima', 'POUT diterima', 'Total dokumen', 'Total qty masuk'], $table);
        } else {
            $this->warn('Tidak ada barang masuk di jendela ini. Basis receipts akan menghasilkan "data belum cukup" untuk semua produk.');
        }
        $this->newLine();
    }

    /** A2. DO final (ada qty_sent > 0) tanpa movement penerimaan sisi toko. */
    private function a2DoWithoutMovement(?int $limit): int
    {
        $this->info('=== A2. DO delivered/completed tanpa movement penerimaan toko ===');

        $query = DB::table('delivery_orders as d')
            ->whereNull('d.deleted_at')
            ->whereIn('d.status', self::DO_FINAL)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('delivery_order_items as i')
                    ->whereColumn('i.delivery_order_id', 'd.id')
                    ->where('i.qty_sent', '>', 0);
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('stock_movements as m')
                    ->whereColumn('m.reference_id', 'd.id')
                    ->where('m.reference_type', DeliveryOrder::class)
                    ->where('m.type', 'in')
                    ->whereNotNull('m.owner_id');
            });

        $count = (clone $query)->count();
        $this->line("Jumlah: {$count}");
        if ($count > 0) {
            $this->listDocs($query->orderBy('d.id')->select('d.id', 'd.code', 'd.owner_id', 'd.status', 'd.received_date', 'd.created_at'), $limit, $count);
        }
        $this->newLine();

        return $count;
    }

    /** A3. POUT received (qty_received > 0) tanpa movement penerimaan toko. */
    private function a3PoutWithoutMovement(?int $limit): int
    {
        $this->info('=== A3. POUT received tanpa movement penerimaan toko ===');

        $query = DB::table('outlet_purchases as p')
            ->whereNull('p.deleted_at')
            ->where('p.status', OutletPurchase::STATUS_RECEIVED)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('outlet_purchase_items as i')
                    ->whereColumn('i.outlet_purchase_id', 'p.id')
                    ->where('i.qty_received', '>', 0);
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('stock_movements as m')
                    ->whereColumn('m.reference_id', 'p.id')
                    ->where('m.reference_type', OutletPurchase::class)
                    ->where('m.type', 'in')
                    ->whereNotNull('m.owner_id');
            });

        $count = (clone $query)->count();
        $this->line("Jumlah: {$count}");
        if ($count > 0) {
            $this->listDocs($query->orderBy('p.id')->select('p.id', 'p.code', 'p.outlet_id', 'p.status', 'p.received_at', 'p.created_at'), $limit, $count);
        }
        $this->newLine();

        return $count;
    }

    /** A4. Item DO pada DO final dengan qty_sent kosong/0 padahal qty > 0 (default kolom = 0). */
    private function a4ZeroQtySent(?int $limit): void
    {
        $this->info('=== A4. Item DO final dengan qty_sent kosong/0 (qty > 0) ===');

        $query = DB::table('delivery_order_items as i')
            ->join('delivery_orders as d', 'd.id', '=', 'i.delivery_order_id')
            ->whereNull('d.deleted_at')
            ->whereIn('d.status', self::DO_FINAL)
            ->where('i.qty', '>', 0)
            ->where(fn ($q) => $q->whereNull('i.qty_sent')->orWhere('i.qty_sent', '<=', 0));

        $items = (clone $query)->count();
        $docs = (clone $query)->distinct()->count('d.id');
        $this->line("Item: {$items} di {$docs} DO. (Wajar bila memang tidak jadi dikirim; yang perlu dicurigai bila DO itu punya movement penerimaan penuh.)");

        if ($docs > 0) {
            $withMovement = (clone $query)
                ->whereExists(function ($q) {
                    $q->select(DB::raw(1))->from('stock_movements as m')
                        ->whereColumn('m.reference_id', 'd.id')
                        ->where('m.reference_type', DeliveryOrder::class)
                        ->where('m.type', 'in')
                        ->whereNotNull('m.owner_id');
                })
                ->distinct()->count('d.id');
            $this->line("Dari itu, DO yang tetap punya movement penerimaan toko: {$withMovement}.");
            if ($withMovement > 0) {
                $this->listDocs(
                    (clone $query)
                        ->whereExists(function ($q) {
                            $q->select(DB::raw(1))->from('stock_movements as m')
                                ->whereColumn('m.reference_id', 'd.id')
                                ->where('m.reference_type', DeliveryOrder::class)
                                ->where('m.type', 'in')
                                ->whereNotNull('m.owner_id');
                        })
                        ->groupBy('d.id', 'd.code', 'd.status')
                        ->orderBy('d.id')
                        ->select('d.id', 'd.code', 'd.status'),
                    $limit,
                    $withMovement
                );
            }
        }
        $this->newLine();
    }

    /** A5. Movement 'in' berreferensi DO/POUT tanpa owner_id (sisi gudang): harus dikecualikan dari basis receipts. */
    private function a5WarehouseSideMovements(): void
    {
        $this->info('=== A5. Movement "in" DO/POUT tanpa owner_id (sisi gudang, DIKECUALIKAN) ===');

        $rows = DB::table('stock_movements as m')
            ->where('m.type', 'in')
            ->whereNull('m.owner_id')
            ->whereIn('m.reference_type', [DeliveryOrder::class, OutletPurchase::class])
            ->groupBy('m.reference_type')
            ->selectRaw('m.reference_type, COUNT(*) AS total, SUM(m.qty_in) AS qty')
            ->get();

        if ($rows->isEmpty()) {
            $this->line('Tidak ada.');
        } else {
            $this->table(
                ['reference_type', 'jumlah movement', 'total qty_in'],
                $rows->map(fn ($r) => [$r->reference_type, $r->total, $this->num((float) $r->qty)])->all()
            );
            $this->line('Ini normal untuk DO (sisa kiriman dikembalikan ke gudang). Filter owner_id NOT NULL wajib dipakai di Tahap C.');
        }
        $this->newLine();
    }

    /** A6. Bandingkan total qty item dokumen dengan total qty_in movement toko (indikasi terima ganda / data lama). */
    private function a6QtyMismatch(?int $limit): int
    {
        $this->info('=== A6. Selisih qty item dokumen vs qty movement penerimaan toko ===');

        $mismatches = [];

        // DO: qty_sent per DO final vs movement.
        $doExpected = DB::table('delivery_order_items as i')
            ->join('delivery_orders as d', 'd.id', '=', 'i.delivery_order_id')
            ->whereNull('d.deleted_at')
            ->whereIn('d.status', self::DO_FINAL)
            ->groupBy('d.id', 'd.code')
            ->selectRaw('d.id, d.code, SUM(COALESCE(i.qty_sent, 0)) AS expected')
            ->get();
        $doActual = $this->movementSums(DeliveryOrder::class);
        foreach ($doExpected as $row) {
            $actual = (float) ($doActual[$row->id] ?? 0);
            // Tanpa movement sama sekali sudah dilaporkan di A2; di sini hanya yang punya movement.
            if (isset($doActual[$row->id]) && abs($actual - (float) $row->expected) > self::EPS) {
                $mismatches[] = ['DO', $row->id, $row->code, $this->num((float) $row->expected), $this->num($actual)];
            }
        }

        // POUT: qty_received per POUT received vs movement.
        $poutExpected = DB::table('outlet_purchase_items as i')
            ->join('outlet_purchases as p', 'p.id', '=', 'i.outlet_purchase_id')
            ->whereNull('p.deleted_at')
            ->where('p.status', OutletPurchase::STATUS_RECEIVED)
            ->groupBy('p.id', 'p.code')
            ->selectRaw('p.id, p.code, SUM(COALESCE(i.qty_received, 0)) AS expected')
            ->get();
        $poutActual = $this->movementSums(OutletPurchase::class);
        foreach ($poutExpected as $row) {
            $actual = (float) ($poutActual[$row->id] ?? 0);
            if (isset($poutActual[$row->id]) && abs($actual - (float) $row->expected) > self::EPS) {
                $mismatches[] = ['POUT', $row->id, $row->code, $this->num((float) $row->expected), $this->num($actual)];
            }
        }

        $count = count($mismatches);
        $this->line("Dokumen berselisih: {$count}");
        if ($count > 0) {
            $this->table(['jenis', 'id', 'kode', 'qty item (qty_sent / qty_received)', 'qty movement toko'], $limit ? array_slice($mismatches, 0, $limit) : $mismatches);
            if ($limit && $count > $limit) {
                $this->line('... '.($count - $limit).' lainnya, jalankan dengan --detail.');
            }
        }
        $this->newLine();

        return $count;
    }

    /** A8. Movement penerimaan toko yang dokumennya sudah dihapus (soft delete) atau belum berstatus final. */
    private function a8NonFinalOrDeleted(?int $limit): void
    {
        $this->info('=== A8. Movement penerimaan toko pada dokumen terhapus / belum final ===');

        $do = DB::table('stock_movements as m')
            ->join('delivery_orders as d', 'd.id', '=', 'm.reference_id')
            ->where('m.reference_type', DeliveryOrder::class)
            ->where('m.type', 'in')
            ->whereNotNull('m.owner_id')
            ->where(fn ($q) => $q->whereNotNull('d.deleted_at')->orWhereNotIn('d.status', self::DO_FINAL))
            ->groupBy('d.id', 'd.code', 'd.status', 'd.deleted_at')
            ->selectRaw('d.id, d.code, d.status, d.deleted_at, SUM(m.qty_in) AS qty')
            ->get();

        $pout = DB::table('stock_movements as m')
            ->join('outlet_purchases as p', 'p.id', '=', 'm.reference_id')
            ->where('m.reference_type', OutletPurchase::class)
            ->where('m.type', 'in')
            ->whereNotNull('m.owner_id')
            ->where(fn ($q) => $q->whereNotNull('p.deleted_at')->orWhere('p.status', '!=', OutletPurchase::STATUS_RECEIVED))
            ->groupBy('p.id', 'p.code', 'p.status', 'p.deleted_at')
            ->selectRaw('p.id, p.code, p.status, p.deleted_at, SUM(m.qty_in) AS qty')
            ->get();

        $rows = [];
        foreach ($do as $r) {
            $rows[] = ['DO', $r->id, $r->code, $r->status, $r->deleted_at ? 'terhapus' : '-', $this->num((float) $r->qty)];
        }
        foreach ($pout as $r) {
            $rows[] = ['POUT', $r->id, $r->code, $r->status, $r->deleted_at ? 'terhapus' : '-', $this->num((float) $r->qty)];
        }

        $this->line('Dokumen: '.count($rows));
        if ($rows) {
            $this->table(['jenis', 'id', 'kode', 'status', 'soft delete', 'qty movement'], $limit ? array_slice($rows, 0, $limit) : $rows);
            $this->line('Di Tahap C, barang masuk hanya dihitung dari dokumen final yang tidak terhapus (join ke header).');
        }
        $this->newLine();
    }

    /**
     * A9. DO final yang tidak punya movement toko sama sekali (jalur lama): rincian per outlet per bulan.
     * Tanggal = received_date, lalu delivery_date, lalu tanggal dibuat. Qty = qty_sent.
     */
    private function a9LegacyDo(): void
    {
        $this->info('=== A9. DO lama (tanpa movement toko): rincian per outlet per bulan ===');

        $dateExpr = 'COALESCE(d.received_date, d.delivery_date, DATE(d.created_at))';

        $rows = DB::table('delivery_order_items as i')
            ->join('delivery_orders as d', 'd.id', '=', 'i.delivery_order_id')
            ->whereNull('d.deleted_at')
            ->whereIn('d.status', self::DO_FINAL)
            ->where('i.qty_sent', '>', 0)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('stock_movements as m')
                    ->whereColumn('m.reference_id', 'd.id')
                    ->where('m.reference_type', DeliveryOrder::class)
                    ->where('m.type', 'in')
                    ->whereNotNull('m.owner_id');
            })
            ->groupBy('d.owner_id', DB::raw("DATE_FORMAT({$dateExpr}, '%Y-%m')"))
            ->orderBy('d.owner_id')
            ->orderBy(DB::raw("DATE_FORMAT({$dateExpr}, '%Y-%m')"))
            ->selectRaw("d.owner_id, DATE_FORMAT({$dateExpr}, '%Y-%m') AS ym,
                COUNT(DISTINCT d.id) AS docs,
                COUNT(DISTINCT CASE WHEN d.received_date IS NULL THEN d.id END) AS docs_no_received,
                COUNT(DISTINCT i.product_id) AS products,
                SUM(i.qty_sent) AS qty")
            ->get();

        if ($rows->isEmpty()) {
            $this->line('Tidak ada DO lama.');
            $this->newLine();

            return;
        }

        $outlets = Outlet::withTrashed()->pluck('name', 'id');
        $this->table(
            ['outlet', 'bulan', 'DO', 'DO tanpa received_date', 'produk', 'total qty_sent'],
            $rows->map(fn ($r) => [
                ($r->owner_id ?? '-').' '.($outlets[$r->owner_id] ?? ''),
                $r->ym ?? '(tanggal kosong)',
                $r->docs,
                $r->docs_no_received,
                $r->products,
                $this->num((float) $r->qty),
            ])->all()
        );

        $noDate = (int) $rows->sum('docs_no_received');
        $this->line('Total DO lama: '.$rows->sum('docs').' (bulan-outlet berbeda dihitung terpisah). DO tanpa received_date: '.$noDate.'.');
        $this->newLine();
    }

    /**
     * A10. Pratinjau eligible: pasangan outlet x produk yang punya barang masuk (movement + DO lama)
     * dibanding pasangan yang punya penjualan, dan berapa yang eligible (masuk/jual pertama <= bulan awal jendela).
     */
    private function a10Preview(MinimumStockCalculator $calculator, Carbon $windowStart, Carbon $windowEnd): void
    {
        $this->info('=== A10. Pratinjau eligible: barang masuk (movement + DO lama) vs penjualan ===');

        $startMonth = $windowStart->copy()->startOfMonth();
        $end = $windowEnd->toDateString();

        $first = []; // "outlet-produk" => Carbon masuk pertama (sampai akhir jendela)

        $this->receiptMovements()
            ->where('m.created_at', '<=', $windowEnd)
            ->groupBy('m.owner_id', 'm.product_id')
            ->selectRaw('m.owner_id, m.product_id, MIN(m.created_at) AS first_at')
            ->get()
            ->each(function ($r) use (&$first) {
                $first[$r->owner_id.'-'.$r->product_id] = Carbon::parse($r->first_at);
            });

        $dateExpr = 'COALESCE(d.received_date, d.delivery_date, DATE(d.created_at))';
        DB::table('delivery_order_items as i')
            ->join('delivery_orders as d', 'd.id', '=', 'i.delivery_order_id')
            ->whereNull('d.deleted_at')
            ->whereIn('d.status', self::DO_FINAL)
            ->where('i.qty_sent', '>', 0)
            ->whereRaw("{$dateExpr} <= ?", [$end])
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('stock_movements as m')
                    ->whereColumn('m.reference_id', 'd.id')
                    ->where('m.reference_type', DeliveryOrder::class)
                    ->where('m.type', 'in')
                    ->whereNotNull('m.owner_id');
            })
            ->groupBy('d.owner_id', 'i.product_id')
            ->selectRaw("d.owner_id, i.product_id, MIN({$dateExpr}) AS first_at")
            ->get()
            ->each(function ($r) use (&$first) {
                $key = $r->owner_id.'-'.$r->product_id;
                $date = Carbon::parse($r->first_at);
                if (! isset($first[$key]) || $date->lt($first[$key])) {
                    $first[$key] = $date;
                }
            });

        $sales = $calculator->salesAggregates($windowStart, $windowEnd)['first_sales'];

        $isEligible = fn ($date) => $date && $date->copy()->startOfMonth()->lte($startMonth);

        $eligReceipt = [];
        foreach ($first as $key => $date) {
            if ($isEligible($date)) {
                $eligReceipt[$key] = true;
            }
        }
        $eligSales = [];
        foreach ($sales as $key => $date) {
            if ($isEligible($date)) {
                $eligSales[$key] = true;
            }
        }

        $productsOf = fn (array $keys) => count(array_unique(array_map(fn ($k) => explode('-', (string) $k)[1], array_keys($keys))));

        $this->table(
            ['', 'Barang masuk (baru)', 'Penjualan (sekarang)'],
            [
                ['Pasangan outlet x produk yang punya data', count($first), count($sales)],
                ['Pasangan yang eligible (auto)', count($eligReceipt), count($eligSales)],
                ['Produk eligible (di minimal 1 outlet, dasar min gudang)', $productsOf($eligReceipt), $productsOf($eligSales)],
                ['Eligible hanya di basis ini', count(array_diff_key($eligReceipt, $eligSales)), count(array_diff_key($eligSales, $eligReceipt))],
            ]
        );
        $this->line('Eligible = masuk/jual pertama jatuh di bulan awal jendela ('.$startMonth->format('Y-m').') atau lebih lama.');
        $this->newLine();
    }

    /** Dasar query movement penerimaan toko (DO + POUT). */
    private function receiptMovements()
    {
        return DB::table('stock_movements as m')
            ->where('m.type', 'in')
            ->whereNotNull('m.owner_id')
            ->whereNotNull('m.owner_stock_id')
            ->whereIn('m.reference_type', [DeliveryOrder::class, OutletPurchase::class]);
    }

    /** reference_id => total qty_in movement penerimaan toko untuk satu jenis dokumen. */
    private function movementSums(string $referenceType): array
    {
        return DB::table('stock_movements as m')
            ->where('m.type', 'in')
            ->whereNotNull('m.owner_id')
            ->where('m.reference_type', $referenceType)
            ->groupBy('m.reference_id')
            ->selectRaw('m.reference_id, SUM(m.qty_in) AS qty')
            ->pluck('qty', 'reference_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    private function listDocs($query, ?int $limit, int $total): void
    {
        $rows = ($limit ? $query->limit($limit) : $query)->get();
        if ($rows->isEmpty()) {
            return;
        }
        $headers = array_keys((array) $rows->first());
        $this->table($headers, $rows->map(fn ($r) => array_map(fn ($v) => (string) $v, array_values((array) $r)))->all());
        if ($limit && $total > $limit) {
            $this->line('... '.($total - $limit).' lainnya, jalankan dengan --detail.');
        }
    }

    private function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') ?: '0';
    }
}