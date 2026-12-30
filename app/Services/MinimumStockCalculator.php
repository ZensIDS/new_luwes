<?php

namespace App\Services;

use App\Models\DeliveryOrder;
use App\Models\OutletPurchase;
use App\Models\Product;
use App\Models\ProductMinimumAdjustment;
use App\Models\RefundPenjualan;
use App\Support\ReportQuery;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Perhitungan min stok otomatis 3 bulan (sumber tunggal untuk laporan Minimal Stock dan PO gudang).
 *
 * Aturan (dipindahkan apa adanya dari OutletLaporanService::minimumStock()):
 *  - Jendela  = 3 bulan penuh SEBELUM bulan berjalan (bulan ke-4 memakai bulan 1-3, bulan ke-5 memakai 2-4, ...).
 *  - Penjualan = qty item penjualan (status paid / null) di jendela, dikurangi retur per item,
 *                ditambah qty replacement di jendela.
 *  - Frekuensi = jumlah PO outlet (OutletPurchase berstatus pending/received, DRAFT tidak dihitung) di jendela / 3,
 *                dibulatkan ke atas, dibatasi 1..4.
 *  - Faktor    = 1 => 2,5 | 2 => 1,875 | 3 => 1,25 | 4 => 0,625.
 *  - Eligible  = penjualan pertama ada di bulan awal jendela atau lebih lama.
 *  - Min stok  = eligible ? CEIL(rata-rata terjual per bulan x faktor) : products.min_stock (default manual).
 *    Basis receipts: min manual (products.min_stock) TIDAK dipakai; belum eligible = min 0 (source "insufficient").
 *
 * Untuk gudang (PO): min dasar produk = JUMLAH min tiap outlet; produk eligible bila penjualan pertamanya di
 * outlet mana pun sudah memenuhi syarat. Adjustment aktif (product_minimum_adjustments) menambah min dasar:
 *   min_final = CEIL(min_dasar x (1 + persen / 100)).
 *
 * TAHAP G (revisi.md): basis receipts memakai rumus RATA-RATA (config min_stock.formula, default average):
 *    min dasar = CEIL(total masuk toko 3 bulan / 3). Faktor, frekuensi, dan pemotong lonjakan tidak dipakai.
 *    Syarat data 3 bulan (eligible) dan adjustment persen tetap. formula = factor mengembalikan rumus lama.
 *
 * BASIS (config/min_stock.php, MIN_STOCK_BASIS):
 *  - sales    : rumus di atas apa adanya (rollback).
 *  - receipts : "penjualan" diganti BARANG MASUK toko 3 bulan (default).
 *      Qty       = SUM(qty_in) movement penerimaan toko (type in, owner_id terisi, reference DO/POUT final),
 *                  ditambah fallback DO lama: DO delivered/completed yang TIDAK punya movement toko,
 *                  qty = qty_sent, tanggal = COALESCE(received_date, delivery_date, tanggal dibuat).
 *      Frekuensi = jumlah dokumen penerimaan (DO + POUT) per outlet di jendela / 3, dibulatkan ke atas, 1..4.
 *      Eligible  = barang masuk pertama ada di bulan awal jendela atau lebih lama.
 *      Retur penjualan, Set Stock, pelunasan stok minus, retur outlet ke gudang BUKAN barang masuk.
 *    Guard lonjakan (config min_stock.spike_cap, default 2): qty tiap bulan dipotong maksimal 2 x median bulanan.
 *    Faktor, pembulatan, adjustment, dan jendela sama dengan basis sales.
 *
 * Semua pengambilan data memakai agregasi SQL (bukan memuat seluruh riwayat penjualan ke memori).
 */
class MinimumStockCalculator
{
    public const MONTHS = 3;

    private const FACTORS = [1 => 2.5, 2 => 1.875, 3 => 1.25, 4 => 0.625];

    public const BASIS_SALES = 'sales';

    public const BASIS_RECEIPTS = 'receipts';

    /** Tahap G: rumus min stok basis receipts. average = CEIL(total masuk 3 bulan / 3) (default), factor = rumus lama. */
    public const FORMULA_AVERAGE = 'average';

    public const FORMULA_FACTOR = 'factor';

    /** Rumus aktif. Basis sales (rollback) selalu memakai faktor. Tanpa key config = average. */
    public static function activeFormula(): string
    {
        if (self::activeBasis() === self::BASIS_SALES) {
            return self::FORMULA_FACTOR;
        }

        return config('min_stock.formula', self::FORMULA_AVERAGE) === self::FORMULA_FACTOR
            ? self::FORMULA_FACTOR
            : self::FORMULA_AVERAGE;
    }

    private const DO_FINAL = ['delivered', 'completed'];

    /** Basis aktif dari config (nilai tak dikenal jatuh ke receipts). */
    public static function activeBasis(): string
    {
        return config('min_stock.basis', self::BASIS_RECEIPTS) === self::BASIS_SALES
            ? self::BASIS_SALES
            : self::BASIS_RECEIPTS;
    }

    /** Agregat sesuai basis aktif (struktur kembalian sama dengan salesAggregates). */
    public function basisAggregates(Carbon $windowStart, Carbon $windowEnd, ?int $outletId = null, ?array $productIds = null): array
    {
        return self::activeBasis() === self::BASIS_SALES
            ? $this->salesAggregates($windowStart, $windowEnd, $outletId, $productIds)
            : $this->receiptAggregates($windowStart, $windowEnd, $outletId, $productIds);
    }

    /** Jumlah kejadian per outlet sesuai basis aktif: outlet_id => total. */
    public function basisEventCounts(Carbon $windowStart, Carbon $windowEnd, ?int $outletId = null): Collection
    {
        return self::activeBasis() === self::BASIS_SALES
            ? $this->poCounts($windowStart, $windowEnd, $outletId)
            : $this->receiptEventCounts($windowStart, $windowEnd, $outletId);
    }

    /** @return array{0: Carbon, 1: Carbon} [awal jendela, akhir jendela] */
    public function window(?Carbon $asOf = null): array
    {
        $asOf = ($asOf ? $asOf->copy() : now())->endOfDay();
        $end = $asOf->copy()->startOfMonth()->subSecond();
        $start = $end->copy()->startOfMonth()->subMonths(self::MONTHS - 1);

        return [$start, $end];
    }

    /**
     * Rumus per outlet x produk.
     *
     * @return array{average_sold: float, po_per_month: float, frequency: int, factor: float, min_stock: int}
     */
    public function rule(float $soldQty, int $poCount, bool $eligible, int $manualMin): array
    {
        $averageSold = $soldQty / self::MONTHS;
        $poPerMonth = $poCount / self::MONTHS;
        $frequency = max(1, min(4, (int) ceil($poPerMonth)));
        $factor = self::FACTORS[$frequency];

        // Tahap G1: rumus rata-rata, faktor dan frekuensi tidak dipakai (dikembalikan sebagai 1 / null untuk info).
        if (self::activeFormula() === self::FORMULA_AVERAGE) {
            $frequency = null;
            $factor = 1.0;
        }

        return [
            'average_sold' => $averageSold,
            'po_per_month' => $poPerMonth,
            'frequency' => $frequency,
            'factor' => $factor,
            // round() dulu supaya 30/3 = 10 tidak jadi 11 karena pecahan float.
            'min_stock' => $eligible ? (int) ceil(round($averageSold * $factor, 6)) : $manualMin,
        ];
    }

    /** Eligible bila bulan penjualan pertama <= bulan awal jendela. */
    public function isEligible($firstSale, Carbon $windowStart): bool
    {
        return $firstSale
            && Carbon::parse($firstSale)->startOfMonth()->lte($windowStart->copy()->startOfMonth());
    }

    /**
     * Qty terjual bersih di jendela dan penjualan pertama, per "outlet-produk".
     *
     * @param  array<int>|null  $productIds  null = semua produk
     * @return array{sales: Collection, first_sales: Collection}
     *         sales: key "outlet_id-product_id" => qty; first_sales: key => Carbon
     */
    public function salesAggregates(Carbon $windowStart, Carbon $windowEnd, ?int $outletId = null, ?array $productIds = null): array
    {
        if ($productIds !== null && $productIds === []) {
            return ['sales' => collect(), 'first_sales' => collect()];
        }

        // 1) Penjualan pertama (seluruh riwayat sampai akhir jendela), 1 query agregat.
        $firstSales = collect();
        $this->soldItemsQuery($outletId, $productIds)
            ->where('pj.created_at', '<=', $windowEnd)
            ->groupBy('pj.outlet_id', 'pi.product_id')
            ->selectRaw('pj.outlet_id, pi.product_id, MIN(pj.created_at) AS first_sale')
            ->get()
            ->each(function ($row) use ($firstSales) {
                $firstSales[$row->outlet_id.'-'.$row->product_id] = Carbon::parse($row->first_sale);
            });

        // 2) Qty terjual di jendela (belum dikurangi retur), 1 query agregat.
        $sales = collect();
        $this->soldItemsQuery($outletId, $productIds)
            ->where('pj.created_at', '>=', $windowStart)
            ->where('pj.created_at', '<=', $windowEnd)
            ->groupBy('pj.outlet_id', 'pi.product_id')
            ->selectRaw('pj.outlet_id, pi.product_id, SUM(pi.qty) AS qty')
            ->get()
            ->each(function ($row) use ($sales) {
                $sales[$row->outlet_id.'-'.$row->product_id] = (float) $row->qty;
            });

        // 3) Kurangi retur per item: aturan lama max(0, qty - retur) == qty - min(qty, retur).
        //    Hanya item yang pernah diretur yang diambil (jumlahnya jauh lebih kecil dari seluruh item).
        $returned = $this->returnedQuantities($windowEnd, $outletId, $productIds);
        foreach ($returned->keys()->chunk(1000) as $chunk) {
            $this->soldItemsQuery($outletId, $productIds)
                ->whereIn('pi.id', $chunk->all())
                ->where('pj.created_at', '>=', $windowStart)
                ->where('pj.created_at', '<=', $windowEnd)
                ->get(['pi.id', 'pi.qty', 'pj.outlet_id', 'pi.product_id'])
                ->each(function ($row) use ($sales, $returned) {
                    $key = $row->outlet_id.'-'.$row->product_id;
                    $sales[$key] = ($sales[$key] ?? 0) - min((float) $row->qty, (float) ($returned[$row->id] ?? 0));
                });
        }

        // 4) Tambah qty replacement di jendela.
        DB::table('refund_penjualan_items as ri')
            ->join('refund_penjualans as rp', 'rp.id', '=', 'ri.refund_penjualan_id')
            ->whereNull('rp.deleted_at')
            ->where('ri.type', 'replacement')
            ->whereBetween('rp.created_at', [$windowStart, $windowEnd])
            ->when($outletId, fn ($query) => $query->where('rp.outlet_id', $outletId))
            ->when($productIds !== null, fn ($query) => $query->whereIn('ri.product_id', $productIds))
            ->groupBy('rp.outlet_id', 'ri.product_id')
            ->selectRaw('rp.outlet_id, ri.product_id, SUM(COALESCE(ri.qty, 0)) AS qty')
            ->get()
            ->each(function ($row) use ($sales) {
                $key = $row->outlet_id.'-'.$row->product_id;
                $sales[$key] = ($sales[$key] ?? 0) + (float) $row->qty;
            });

        return ['sales' => $sales, 'first_sales' => $firstSales];
    }

    /**
     * Barang masuk toko di jendela dan masuk pertama, per "outlet-produk" (basis receipts).
     * Struktur kembalian sama dengan salesAggregates(): sales = qty masuk, first_sales = masuk pertama.
     *
     * @param  array<int>|null  $productIds  null = semua produk
     * @return array{sales: Collection, first_sales: Collection}
     */
    public function receiptAggregates(Carbon $windowStart, Carbon $windowEnd, ?int $outletId = null, ?array $productIds = null): array
    {
        if ($productIds !== null && $productIds === []) {
            return ['sales' => collect(), 'first_sales' => collect()];
        }

        $monthly = []; // "outlet-produk" => [Y-m => qty masuk]
        $firstSales = collect();

        // 1) Movement penerimaan toko (DO + POUT final): masuk pertama (sampai akhir jendela) dan qty per bulan di jendela.
        foreach ([DeliveryOrder::class, OutletPurchase::class] as $type) {
            $this->receiptMovementsQuery($type, $outletId, $productIds)
                ->where('m.created_at', '<=', $windowEnd)
                ->groupBy('m.owner_id', 'm.product_id')
                ->selectRaw('m.owner_id AS outlet_id, m.product_id, MIN(m.created_at) AS first_at')
                ->get()
                ->each(fn ($row) => $this->keepEarliest($firstSales, $row->outlet_id.'-'.$row->product_id, Carbon::parse($row->first_at)));

            $this->receiptMovementsQuery($type, $outletId, $productIds)
                ->where('m.created_at', '>=', $windowStart)
                ->where('m.created_at', '<=', $windowEnd)
                ->groupBy('m.owner_id', 'm.product_id', DB::raw("DATE_FORMAT(m.created_at, '%Y-%m')"))
                ->selectRaw("m.owner_id AS outlet_id, m.product_id, DATE_FORMAT(m.created_at, '%Y-%m') AS ym, SUM(m.qty_in) AS qty")
                ->get()
                ->each(function ($row) use (&$monthly) {
                    $key = $row->outlet_id.'-'.$row->product_id;
                    $monthly[$key][$row->ym] = ($monthly[$key][$row->ym] ?? 0) + (float) $row->qty;
                });
        }

        // 2) Fallback DO lama (tanpa movement toko): qty_sent dan tanggal terima.
        $dateExpr = 'COALESCE(d.received_date, d.delivery_date, DATE(d.created_at))';

        $this->legacyDoItemsQuery($outletId, $productIds)
            ->whereRaw("{$dateExpr} <= ?", [$windowEnd->toDateString()])
            ->groupBy('d.owner_id', 'i.product_id')
            ->selectRaw("d.owner_id AS outlet_id, i.product_id, MIN({$dateExpr}) AS first_at")
            ->get()
            ->each(fn ($row) => $this->keepEarliest($firstSales, $row->outlet_id.'-'.$row->product_id, Carbon::parse($row->first_at)));

        $this->legacyDoItemsQuery($outletId, $productIds)
            ->whereRaw("{$dateExpr} >= ?", [$windowStart->toDateString()])
            ->whereRaw("{$dateExpr} <= ?", [$windowEnd->toDateString()])
            ->groupBy('d.owner_id', 'i.product_id', DB::raw("DATE_FORMAT({$dateExpr}, '%Y-%m')"))
            ->selectRaw("d.owner_id AS outlet_id, i.product_id, DATE_FORMAT({$dateExpr}, '%Y-%m') AS ym, SUM(i.qty_sent) AS qty")
            ->get()
            ->each(function ($row) use (&$monthly) {
                $key = $row->outlet_id.'-'.$row->product_id;
                $monthly[$key][$row->ym] = ($monthly[$key][$row->ym] ?? 0) + (float) $row->qty;
            });

        // 3) Total jendela per outlet-produk, dengan guard lonjakan (H1) bila aktif.
        $months = $this->windowMonths($windowStart, $windowEnd);
        $sales = collect();
        foreach ($monthly as $key => $byMonth) {
            $values = array_map(fn ($ym) => (float) ($byMonth[$ym] ?? 0), $months);
            $sales[$key] = $this->cappedTotal($values);
        }

        return ['sales' => $sales, 'first_sales' => $firstSales];
    }

    /** @return array<int, string> daftar bulan "Y-m" di jendela (3 bulan). */
    public function windowMonths(Carbon $windowStart, Carbon $windowEnd): array
    {
        $months = [];
        for ($m = $windowStart->copy()->startOfMonth(); $m->lte($windowEnd); $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }

        return $months;
    }

    /**
     * Guard lonjakan (Tahap H1, hanya basis receipts): qty tiap bulan dipotong maksimal
     * (spike_cap x median bulanan). Median 0 memakai rata-rata sebagai pembanding. spike_cap <= 0 = guard mati.
     * Produk dengan masuk stabil tidak berubah; yang punya satu bulan melonjak (stok awal / kiriman sekali) dipotong.
     *
     * @param  array<int, float>  $monthly  qty per bulan jendela (bulan tanpa masuk = 0)
     */
    public function cappedTotal(array $monthly): float
    {
        // Tahap G5: pemotong lonjakan dimatikan untuk rumus rata-rata (apa pun isi config spike_cap).
        $multiplier = self::activeFormula() === self::FORMULA_AVERAGE ? 0.0 : (float) config('min_stock.spike_cap', 0);
        if ($multiplier <= 0 || count($monthly) === 0) {
            return (float) array_sum($monthly);
        }

        $sorted = array_values($monthly);
        sort($sorted);
        $n = count($sorted);
        $median = $n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;
        $reference = $median > 0 ? $median : array_sum($monthly) / $n;
        $cap = $multiplier * $reference;

        return (float) array_sum(array_map(fn ($v) => min($v, $cap), $monthly));
    }

    /**
     * Jumlah dokumen penerimaan (DO + POUT, movement toko + DO lama) per outlet di jendela: outlet_id => total.
     * Pengganti poCounts() untuk basis receipts. DO lama tidak punya movement, jadi tidak mungkin terhitung dobel.
     */
    public function receiptEventCounts(Carbon $windowStart, Carbon $windowEnd, ?int $outletId = null): Collection
    {
        $counts = collect();

        foreach ([DeliveryOrder::class, OutletPurchase::class] as $type) {
            $this->receiptMovementsQuery($type, $outletId, null)
                ->where('m.qty_in', '>', 0)
                ->where('m.created_at', '>=', $windowStart)
                ->where('m.created_at', '<=', $windowEnd)
                ->groupBy('m.owner_id')
                ->selectRaw('m.owner_id AS outlet_id, COUNT(DISTINCT m.reference_id) AS total')
                ->get()
                ->each(fn ($row) => $counts[$row->outlet_id] = ($counts[$row->outlet_id] ?? 0) + (int) $row->total);
        }

        $dateExpr = 'COALESCE(d.received_date, d.delivery_date, DATE(d.created_at))';
        $this->legacyDoItemsQuery($outletId, null)
            ->whereRaw("{$dateExpr} >= ?", [$windowStart->toDateString()])
            ->whereRaw("{$dateExpr} <= ?", [$windowEnd->toDateString()])
            ->groupBy('d.owner_id')
            ->selectRaw('d.owner_id AS outlet_id, COUNT(DISTINCT d.id) AS total')
            ->get()
            ->each(fn ($row) => $counts[$row->outlet_id] = ($counts[$row->outlet_id] ?? 0) + (int) $row->total);

        return $counts;
    }

    /**
     * Baris barang masuk mentah di jendela (untuk diagnosa, bukan untuk rumus): satu baris per item dokumen.
     * Sumber dan filter sama persis dengan receiptAggregates() (movement DO/POUT final + fallback DO lama).
     *
     * @param  array<int>  $productIds
     * @return array<int, array{outlet_id: int, product_id: int, doc: string, date: string, qty: float, legacy: bool}>
     */
    public function receiptLines(Carbon $windowStart, Carbon $windowEnd, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $lines = [];
        foreach ([DeliveryOrder::class => 'DO', OutletPurchase::class => 'POUT'] as $type => $label) {
            $this->receiptMovementsQuery($type, null, $productIds)
                ->where('m.created_at', '>=', $windowStart)
                ->where('m.created_at', '<=', $windowEnd)
                ->get(['m.owner_id', 'm.product_id', 'm.reference_id', 'm.created_at', 'm.qty_in'])
                ->each(function ($r) use (&$lines, $label) {
                    $lines[] = [
                        'outlet_id' => (int) $r->owner_id, 'product_id' => (int) $r->product_id,
                        'doc' => $label.'#'.$r->reference_id, 'date' => substr((string) $r->created_at, 0, 10),
                        'qty' => (float) $r->qty_in, 'legacy' => false,
                    ];
                });
        }

        $dateExpr = 'COALESCE(d.received_date, d.delivery_date, DATE(d.created_at))';
        $this->legacyDoItemsQuery(null, $productIds)
            ->whereRaw("{$dateExpr} >= ?", [$windowStart->toDateString()])
            ->whereRaw("{$dateExpr} <= ?", [$windowEnd->toDateString()])
            ->get(['d.owner_id', 'i.product_id', 'd.id', 'd.code', 'i.qty_sent', DB::raw("{$dateExpr} AS rdate")])
            ->each(function ($r) use (&$lines) {
                $lines[] = [
                    'outlet_id' => (int) $r->owner_id, 'product_id' => (int) $r->product_id,
                    'doc' => (string) $r->code, 'date' => substr((string) $r->rdate, 0, 10),
                    'qty' => (float) $r->qty_sent, 'legacy' => true,
                ];
            });

        return $lines;
    }

    private function keepEarliest(Collection $bag, string $key, Carbon $date): void
    {
        if (! isset($bag[$key]) || $date->lt($bag[$key])) {
            $bag[$key] = $date;
        }
    }

    /**
     * Movement penerimaan toko untuk satu jenis dokumen: type in, sisi toko (owner_id terisi, DO "send" yang
     * menulis sisi gudang dikecualikan), dokumen final dan tidak terhapus.
     */
    private function receiptMovementsQuery(string $referenceType, ?int $outletId, ?array $productIds)
    {
        $query = DB::table('stock_movements as m')
            ->where('m.type', 'in')
            ->whereNotNull('m.owner_id')
            ->whereNotNull('m.owner_stock_id')
            ->where('m.reference_type', $referenceType)
            ->when($outletId, fn ($q) => $q->where('m.owner_id', $outletId))
            ->when($productIds !== null, fn ($q) => $q->whereIn('m.product_id', $productIds));

        if ($referenceType === DeliveryOrder::class) {
            return $query->join('delivery_orders as d', 'd.id', '=', 'm.reference_id')
                ->whereNull('d.deleted_at')
                ->whereIn('d.status', self::DO_FINAL);
        }

        return $query->join('outlet_purchases as p', 'p.id', '=', 'm.reference_id')
            ->whereNull('p.deleted_at')
            ->where('p.status', OutletPurchase::STATUS_RECEIVED);
    }

    /** Item DO final (qty_sent > 0) dari DO yang tidak punya movement toko sama sekali (jalur lama). */
    private function legacyDoItemsQuery(?int $outletId, ?array $productIds)
    {
        return DB::table('delivery_order_items as i')
            ->join('delivery_orders as d', 'd.id', '=', 'i.delivery_order_id')
            ->whereNull('d.deleted_at')
            ->whereNotNull('d.owner_id')
            ->whereIn('d.status', self::DO_FINAL)
            ->where('i.qty_sent', '>', 0)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('stock_movements as lm')
                    ->whereColumn('lm.reference_id', 'd.id')
                    ->where('lm.reference_type', DeliveryOrder::class)
                    ->where('lm.type', 'in')
                    ->whereNotNull('lm.owner_id');
            })
            ->when($outletId, fn ($q) => $q->where('d.owner_id', $outletId))
            ->when($productIds !== null, fn ($q) => $q->whereIn('i.product_id', $productIds));
    }

    /** Jumlah PO outlet (OutletPurchase pending/received, tanpa draft) di jendela: outlet_id => total. */
    public function poCounts(Carbon $windowStart, Carbon $windowEnd, ?int $outletId = null): Collection
    {
        return OutletPurchase::query()
            ->whereIn('status', [OutletPurchase::STATUS_PENDING, OutletPurchase::STATUS_RECEIVED])
            ->select('outlet_id', DB::raw('COUNT(*) as total'))
            ->tap(fn ($q) => ReportQuery::betweenDates($q, 'purchase_date', $windowStart->toDateString(), $windowEnd->toDateString()))
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->groupBy('outlet_id')
            ->pluck('total', 'outlet_id');
    }

    /**
     * Min stok untuk GUDANG per produk (dipakai PO / Cek Barang).
     *
     * @param  array<int>|null  $productIds  null = semua produk
     * @return array<int, array{
     *     source: string, min_dasar: int, min_final: int, adjustment_pct: float,
     *     average_sold: float, manual_min: int, first_sale: ?Carbon
     * }>  key = product_id; source: "auto" (3 bulan) | "insufficient" (belum cukup data, basis receipts) | "manual" (belum 3 bulan, hanya basis sales)
     */
    public function forWarehouse(?array $productIds = null, ?Carbon $asOf = null, ?int $supplierId = null): array
    {
        $asOf = $asOf ? $asOf->copy() : now();
        [$windowStart, $windowEnd] = $this->window($asOf);

        $manual = Product::query()
            ->when($productIds !== null, fn ($query) => $query->whereIn('id', $productIds))
            ->pluck('min_stock', 'id');

        $aggregate = $this->basisAggregates($windowStart, $windowEnd, null, $productIds);
        $poCounts = $this->basisEventCounts($windowStart, $windowEnd);

        // Jumlahkan min tiap outlet per produk (rumus outlet sama dengan laporan lama).
        $autoMin = [];
        $sold = [];
        foreach ($aggregate['sales'] as $key => $qty) {
            [$outlet, $product] = array_map('intval', explode('-', $key));
            $rule = $this->rule(max(0.0, (float) $qty), (int) ($poCounts[$outlet] ?? 0), true, 0);
            $autoMin[$product] = ($autoMin[$product] ?? 0) + $rule['min_stock'];
            $sold[$product] = ($sold[$product] ?? 0) + max(0.0, (float) $qty);
        }

        // Produk eligible bila penjualan pertamanya di outlet mana pun sudah cukup lama.
        // $firstSaleByProduct = penjualan pertama paling awal di semua outlet (info laporan).
        $eligible = [];
        $firstSaleByProduct = [];
        foreach ($aggregate['first_sales'] as $key => $firstSale) {
            $product = (int) explode('-', $key)[1];
            if (! isset($eligible[$product]) && $this->isEligible($firstSale, $windowStart)) {
                $eligible[$product] = true;
            }
            if (! isset($firstSaleByProduct[$product]) || $firstSale->lt($firstSaleByProduct[$product])) {
                $firstSaleByProduct[$product] = $firstSale;
            }
        }

        $adjustments = ProductMinimumAdjustment::query()
            ->activeOn($asOf->toDateString())
            ->when($productIds !== null, fn ($query) => $query->whereIn('product_id', $productIds))
            ->orderByDesc('active_from')
            ->orderByDesc('id')
            ->get(['product_id', 'adjustment_percentage'])
            ->unique('product_id')
            ->pluck('adjustment_percentage', 'product_id');

        // Jarak kirim supplier (minggu) dari rata-rata PO. 1 bulan dihitung 4 minggu: faktor = minggu / 4.
        $weeks = $this->deliveryWeeks($windowStart, $windowEnd, $productIds, $supplierId);

        $result = [];
        foreach ($manual as $productId => $manualMin) {
            $manualMin = (int) ($manualMin ?? 0);
            $isAuto = isset($eligible[$productId]);
            // Basis receipts: products.min_stock (min manual) TIDAK dipakai. Produk belum punya data 3 bulan = min 0.
            // Basis sales (rollback): perilaku lama, memakai min manual.
            $useManual = self::activeBasis() === self::BASIS_SALES;
            $base = $isAuto ? (int) ($autoMin[$productId] ?? 0) : ($useManual ? $manualMin : 0);
            $pct = (float) ($adjustments[$productId] ?? 0);

            // Min stok = rata-rata 3 bulan x faktor kirim supplier (hanya rumus rata-rata).
            // Faktor 1 (1 bulan sekali / belum ada PO) = hasil sama seperti sebelumnya.
            $factor = ($weeks[$productId] ?? 4) / 4;
            if ($isAuto && $factor < 1 && self::activeFormula() === self::FORMULA_AVERAGE) {
                $base = (int) ceil(round(($sold[$productId] ?? 0) / self::MONTHS * $factor, 6));
            }

            $result[(int) $productId] = [
                'source' => $isAuto ? 'auto' : ($useManual ? 'manual' : 'insufficient'),
                'basis' => self::activeBasis(),
                'min_dasar' => $base,
                'min_final' => $pct > 0 ? (int) ceil($base * (1 + $pct / 100)) : $base,
                'adjustment_pct' => $pct,
                'average_sold' => (float) (($sold[$productId] ?? 0) / self::MONTHS),
                'manual_min' => $manualMin,
                'first_sale' => $firstSaleByProduct[$productId] ?? null,
            ];
        }

        return $result;
    }

    /**
     * Jarak kirim per produk dalam minggu (1..4), diperkirakan dari seringnya PO ke supplier pada jendela
     * 3 bulan. Dengan $supplierId (form PO) dipakai supplier itu; tanpa itu dipakai jarak TERLAMA dari
     * semua supplier produk. Supplier tanpa PO dihitung 4 minggu.
     *
     * PO dihitung per tanggal (beberapa PO di hari yang sama = 1); PO terhapus, ditolak owner,
     * atau tanpa barang tidak dihitung.
     *
     * @return Collection<int, int> product_id => minggu
     */
    private function deliveryWeeks(Carbon $windowStart, Carbon $windowEnd, ?array $productIds, ?int $supplierId): Collection
    {
        $supplierWeeks = DB::table('pembelians as pb')
            ->whereNull('pb.deleted_at')
            ->whereNotNull('pb.supplier_id')
            ->where(fn ($q) => $q->whereNull('pb.owner_approval_status')->orWhere('pb.owner_approval_status', '!=', 'rejected'))
            ->whereBetween('pb.created_at', [$windowStart, $windowEnd])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('pembelian_products as pp')
                ->whereColumn('pp.pembelian_id', 'pb.id'))
            ->when($supplierId, fn ($query) => $query->where('pb.supplier_id', $supplierId))
            ->groupBy('pb.supplier_id')
            ->selectRaw('pb.supplier_id, COUNT(DISTINCT DATE(pb.created_at)) AS total')
            ->pluck('total', 'supplier_id')
            ->map(fn ($total) => $this->weeksFromPoCount((int) $total));

        $weeks = [];
        DB::table('product_supplier')
            ->join('suppliers', 'suppliers.id', '=', 'product_supplier.supplier_id')
            ->whereNull('suppliers.deleted_at')
            ->when($supplierId, fn ($query) => $query->where('suppliers.id', $supplierId))
            ->when($productIds !== null, fn ($query) => $query->whereIn('product_supplier.product_id', $productIds))
            ->get(['product_supplier.product_id', 'product_supplier.supplier_id'])
            ->each(function ($row) use (&$weeks, $supplierWeeks) {
                $weeks[$row->product_id] = max($weeks[$row->product_id] ?? 1, $supplierWeeks[$row->supplier_id] ?? 4);
            });

        return collect($weeks);
    }

    /** Dalam 3 bulan: 12+ PO = tiap 1 minggu, 6-11 = 2 minggu, 4-5 = 3 minggu, 0-3 = 1 bulan. */
    public function weeksFromPoCount(int $count): int
    {
        return match (true) {
            $count >= 12 => 1,
            $count >= 6 => 2,
            $count >= 4 => 3,
            default => 4,
        };
    }

    /**
     * Min stok untuk SATU OUTLET per produk (dipakai Cek Barang Belanja Langsung / POUT toko).
     *
     * Memakai ulang rule(), salesAggregates() dan poCounts() dengan filter outlet, jadi rumus gudang tidak berubah:
     *  - Eligible per outlet x produk: penjualan pertama DI OUTLET ITU ada di bulan awal jendela atau lebih lama.
     *  - Eligible  : min_dasar = CEIL(rata-rata terjual/bulan x faktor), faktor dari jumlah POUT outlet itu
     *                (pending + received, tanpa draft) di jendela.
     *  - Tidak eligible: min 0, source "insufficient" (badge "data belum cukup"). products.min_stock TIDAK dipakai.
     *  - Adjustment aktif per produk (sama dengan gudang): min_final = CEIL(min_dasar x (1 + persen / 100)).
     *
     * @param  array<int>  $productIds
     * @return array<int, array{
     *     source: string, min_dasar: int, min_final: int, adjustment_pct: float, average_sold: float,
     *     po_per_month: float, frequency: int, factor: float, first_sale: ?Carbon
     * }>  key = product_id; source: "auto" (3 bulan) | "insufficient" (data belum cukup)
     */
    public function forOutlet(int $outletId, array $productIds, ?Carbon $asOf = null): array
    {
        $productIds = array_values(array_unique(array_map('intval', array_filter($productIds))));
        if ($productIds === []) {
            return [];
        }

        $asOf = $asOf ? $asOf->copy() : now();
        [$windowStart, $windowEnd] = $this->window($asOf);

        $aggregate = $this->basisAggregates($windowStart, $windowEnd, $outletId, $productIds);
        $poCount = (int) ($this->basisEventCounts($windowStart, $windowEnd, $outletId)[$outletId] ?? 0);

        $adjustments = ProductMinimumAdjustment::query()
            ->activeOn($asOf->toDateString())
            ->whereIn('product_id', $productIds)
            ->orderByDesc('active_from')
            ->orderByDesc('id')
            ->get(['product_id', 'adjustment_percentage'])
            ->unique('product_id')
            ->pluck('adjustment_percentage', 'product_id');

        $result = [];
        foreach ($productIds as $productId) {
            $key = $outletId.'-'.$productId;
            $firstSale = $aggregate['first_sales'][$key] ?? null;
            $eligible = $this->isEligible($firstSale, $windowStart);
            $sold = max(0.0, (float) ($aggregate['sales'][$key] ?? 0));

            $rule = $this->rule($sold, $poCount, $eligible, 0);
            $base = $eligible ? (int) $rule['min_stock'] : 0;
            $pct = (float) ($adjustments[$productId] ?? 0);

            $result[$productId] = [
                'source' => $eligible ? 'auto' : 'insufficient',
                'basis' => self::activeBasis(),
                'min_dasar' => $base,
                'min_final' => $pct > 0 ? (int) ceil($base * (1 + $pct / 100)) : $base,
                'adjustment_pct' => $pct,
                'average_sold' => (float) $rule['average_sold'],
                'po_per_month' => (float) $rule['po_per_month'],
                'frequency' => $rule['frequency'] === null ? null : (int) $rule['frequency'],
                'factor' => (float) $rule['factor'],
                'first_sale' => $firstSale,
            ];
        }

        return $result;
    }

    /**
     * Retur per item penjualan: penjualan_item_id => qty diretur (sampai $end).
     * Retur tanpa penjualan_item_id dialokasikan ke invoice terbaru yang memenuhi syarat di outlet yang sama.
     * (Dipindahkan dari OutletLaporanService; $productIds opsional untuk membatasi ke produk tertentu.)
     */
    public function returnedQuantities(Carbon $end, ?int $outletId, ?array $productIds = null): Collection
    {
        $refunds = RefundPenjualan::query()
            ->where('created_at', '<=', $end)
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->when($productIds !== null, fn ($query) => $query->whereHas('items', function ($items) use ($productIds) {
                $items->where('type', 'return')->whereIn('product_id', $productIds);
            }))
            ->with(['items' => function ($items) use ($productIds) {
                $items->where('type', 'return');
                if ($productIds !== null) {
                    $items->whereIn('product_id', $productIds);
                }
            }])
            ->orderBy('created_at')->orderBy('id')->get();
        $items = $refunds->flatMap(fn ($refund) => $refund->items->where('type', 'return'));
        $allocated = $items->filter(fn ($item) => $item->penjualan_item_id)
            ->groupBy('penjualan_item_id')
            ->map(fn ($group) => (float) $group->sum('qty'));
        $unlinked = $items->reject(fn ($item) => $item->penjualan_item_id);
        if ($unlinked->isEmpty()) {
            return $allocated;
        }

        $candidates = \App\Models\PenjualanItem::query()
            ->whereIn('product_id', $unlinked->pluck('product_id')->unique())
            ->whereHas('penjualan', function ($query) use ($end, $outletId) {
                $query->where('created_at', '<=', $end)
                    ->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                    ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId));
            })
            ->with('penjualan')
            ->get()
            ->sort(fn ($a, $b) => $b->penjualan->created_at <=> $a->penjualan->created_at ?: $b->id <=> $a->id)
            ->groupBy(fn ($item) => $item->penjualan->outlet_id.'-'.$item->product_id);

        foreach ($refunds as $refund) {
            foreach ($refund->items->where('type', 'return')->reject(fn ($item) => $item->penjualan_item_id) as $item) {
                $remaining = (float) $item->qty;
                foreach ($candidates->get($refund->outlet_id.'-'.$item->product_id, collect()) as $candidate) {
                    if ($remaining <= 0) {
                        break;
                    }
                    if ($candidate->penjualan->created_at->gt($refund->created_at)
                        || ($refund->penjualan_id && (int) $candidate->penjualan_id !== (int) $refund->penjualan_id)) {
                        continue;
                    }
                    $available = max(0, (float) $candidate->qty - (float) ($allocated[$candidate->id] ?? 0));
                    $take = min($remaining, $available);
                    $allocated[$candidate->id] = (float) ($allocated[$candidate->id] ?? 0) + $take;
                    $remaining -= $take;
                }
            }
        }

        return $allocated;
    }

    /** Dasar query: item penjualan valid (item & penjualan tidak terhapus, status paid/null, outlet terisi). */
    private function soldItemsQuery(?int $outletId, ?array $productIds)
    {
        return DB::table('penjualan_items as pi')
            ->join('penjualans as pj', 'pj.id', '=', 'pi.penjualan_id')
            ->whereNull('pi.deleted_at')
            ->whereNull('pj.deleted_at')
            ->whereNotNull('pj.outlet_id')
            ->where(function ($query) {
                $query->where('pj.status', 'paid')->orWhereNull('pj.status');
            })
            ->when($outletId, fn ($query) => $query->where('pj.outlet_id', $outletId))
            ->when($productIds !== null, fn ($query) => $query->whereIn('pi.product_id', $productIds));
    }
}