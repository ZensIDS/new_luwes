<?php

namespace App\Services;

use App\Models\CashierDrawerEntry;
use App\Models\Category;
use App\Models\CashierSession;
use App\Models\Outlet;
use App\Models\OutletPrice;
use App\Models\OutletPurchase;
use App\Models\OwnerStock;
use App\Models\Penjualan;
use App\Models\PenjualanItem;
use App\Models\PenjualanKresek;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\RefundPenjualan;
use App\Models\Stock;
use App\Support\OutletAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OutletLaporanService
{
    /**
     * Kresek (kantong plastik) bukan produk dan tidak punya kategori di master. Di laporan ia diperlakukan sebagai
     * kategori VIRTUAL: dipilih lewat parameter `include_kresek=1` (bukan `category_ids[]`, yang hanya menerima ID angka).
     */
    public const KRESEK_KEY = 'kresek';

    public const KRESEK_LABEL = 'Kantong Plastik';

    public function filters(Request $request): array
    {
        [$start, $end] = $this->dateRange($request);
        $promotionIds = self::promotionIdsFromRequest($request);

        return [
            'outlet_id' => $this->outletId($request),
            'kasir_id' => $request->filled('kasir_id') ? (int) $request->input('kasir_id') : null,
            'promotion_id' => count($promotionIds) === 1 ? $promotionIds[0] : null,
            'promotion_ids' => $promotionIds,
            'category_ids' => self::categoryIdsFromRequest($request),
            'include_kresek' => self::includeKresekFromRequest($request),
            'mulai' => $start->toDateString(),
            'selesai' => $end->toDateString(),
        ];
    }

    /**
     * Rafaksi terpilih dari request: `promotion_ids[]` (boleh lebih dari satu) atau `promotion_id` lama (satu).
     * Kosong = semua rafaksi.
     *
     * @return int[]
     */
    public static function promotionIdsFromRequest(Request $request): array
    {
        $raw = array_merge(
            (array) $request->input('promotion_ids', []),
            $request->filled('promotion_id') ? [$request->input('promotion_id')] : []
        );

        return array_values(array_unique(array_filter(
            array_map('intval', array_filter($raw, 'is_scalar')),
            fn ($id) => $id > 0
        )));
    }

    /**
     * Kategori produk terpilih dari request: `category_ids[]` (boleh lebih dari satu) atau `category_id` (satu).
     * Kosong = semua kategori (tanpa filter).
     *
     * @return int[]
     */
    public static function categoryIdsFromRequest(Request $request): array
    {
        $raw = array_merge(
            (array) $request->input('category_ids', []),
            $request->filled('category_id') ? [$request->input('category_id')] : []
        );

        return array_values(array_unique(array_filter(
            array_map('intval', array_filter($raw, 'is_scalar')),
            fn ($id) => $id > 0
        )));
    }

    /** Opsi kategori virtual "Kantong Plastik" dipilih di filter (`include_kresek=1`). */
    public static function includeKresekFromRequest(Request $request): bool
    {
        return filter_var($request->input('include_kresek', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Nama kategori terpilih untuk judul laporan (nama kategori + "Kantong Plastik" bila dipilih); kosong = tanpa filter. */
    public static function categoryLabelFor(array $categoryIds, bool $includeKresek): string
    {
        $names = $categoryIds === [] ? [] : Category::whereIn('id', $categoryIds)->orderBy('name')->pluck('name')->all();
        if ($includeKresek) {
            $names[] = self::KRESEK_LABEL;
        }

        return implode(', ', $names);
    }

    /**
     * Apakah laporan sedang difilter kategori (kategori barang dan/atau Kantong Plastik).
     *
     * @param  int[]  $categoryIds
     */
    public static function categoryFilterActive(array $categoryIds, bool $includeKresek): bool
    {
        return $categoryIds !== [] || $includeKresek;
    }

    /**
     * Aturan tunggal: apakah baris kresek ikut dilaporkan.
     *  - Filter brand aktif                      -> tidak (kresek bukan barang brand).
     *  - Tanpa filter kategori                   -> ikut (total INV harus sama dengan struk).
     *  - Hanya kategori barang dipilih           -> tidak ikut.
     *  - "Kantong Plastik" dipilih (+/- kategori) -> ikut.
     *
     * @param  int[]  $categoryIds
     */
    public static function shouldIncludeKresek(array $categoryIds, bool $includeKresek, ?string $brand = null): bool
    {
        if ($brand !== null) {
            return false;
        }

        return $categoryIds === [] || $includeKresek;
    }

    /**
     * Apakah barang (penjualan_items) ikut dilaporkan.
     * Tidak ikut bila HANYA "Kantong Plastik" yang dipilih (tanpa kategori barang).
     *
     * @param  int[]  $categoryIds
     */
    public static function shouldIncludeItems(array $categoryIds, bool $includeKresek): bool
    {
        return ! ($includeKresek && $categoryIds === []);
    }

    /**
     * Periode laporan rafaksi. Tanpa rafaksi terpilih = tanggal dari filter. Bila ada yang dipilih,
     * periodenya dari tanggal rafaksi itu (beberapa rafaksi: paling awal s/d paling akhir); sisi yang
     * rafaksinya tidak punya tanggal tetap memakai tanggal dari filter.
     *
     * @param  \Illuminate\Support\Collection  $promotions  rafaksi terpilih
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function promotionPeriod($promotions, Carbon $start, Carbon $end): array
    {
        if ($promotions->isEmpty()) {
            return [$start, $end];
        }

        $starts = $promotions->map(fn ($p) => $p->start_at);
        $ends = $promotions->map(fn ($p) => $p->end_at);

        return [
            $starts->contains(fn ($d) => $d === null) ? $start : $starts->min()->copy()->startOfDay(),
            $ends->contains(fn ($d) => $d === null) ? $end : $ends->max()->copy()->endOfDay(),
        ];
    }

    /**
     * Brand dari request = kata pertama nama barang (huruf besar), sama dengan folder Master Harga Jual
     * dan laporan Stok Toko Harian. Null bila kosong.
     */
    public static function brandFromRequest(Request $request): ?string
    {
        $brand = PriceFolderIndex::normalize((string) $request->input('brand', ''));
        $brand = preg_split('/\s+/', $brand, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';

        return $brand !== '' ? $brand : null;
    }

    /** Kunci brand sebuah nama barang; harus sama dengan PriceFolderIndex::keySql(). */
    public static function brandKeyOf(string $name): string
    {
        $name = trim($name);
        if ($name === '' || ! preg_match('/^[A-Za-z]/', $name)) {
            return PriceFolderIndex::OTHER;
        }

        return mb_strtoupper(explode(' ', $name, 2)[0], 'UTF-8');
    }

    /** @param int[] $categoryIds kosong = semua kategori */
    protected function inCategories(?Product $product, array $categoryIds): bool
    {
        return $categoryIds === []
            || ($product !== null && in_array((int) $product->category_id, $categoryIds, true));
    }

    /**
     * Kresek satu nota -> baris laporan (bentuk sama dengan saleRow()). Barcode "-", produk = nama kresek (snapshot),
     * rafaksi 0 karena kresek tidak ikut voucher/promo. Kresek yang sudah di-soft-delete (nota dibatalkan) tidak ikut.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function kresekRows(Penjualan $sale): array
    {
        return $sale->kreseks
            ->map(fn (PenjualanKresek $kresek) => [
                'tanggal' => $sale->created_at,
                'invoice' => $sale->code ?? '-',
                'outlet' => $sale->outlet?->name ?? '-',
                'kasir' => $this->cashierName($sale),
                'barcode' => '-',
                'product' => (string) $kresek->name,
                'qty' => (float) $kresek->qty,
                'unit_price' => (float) $kresek->price,
                'rafaksi' => 0.0,
                'subtotal' => (float) $kresek->subtotal,
                'payment_method' => $this->paymentMethod($sale),
                'type' => 'Penjualan',
            ])
            ->values()
            ->all();
    }

    protected function inBrand(?Product $product, string $brand): bool
    {
        return $product !== null && self::brandKeyOf((string) $product->name) === $brand;
    }

    /**
     * @param ?string $brand Bila diisi (Sell Out Brand): hanya barang brand itu yang dihitung. Retur memakai aturan yang
     *                       sama dengan Penjualan Outlet (barang diretur dikurangkan, barang pengganti dihitung).
     *                       Hasil 'transactions', 'paymentMethods' dan 'summary' lalu hanya mencakup barang brand itu.
     *                       Tambahan hasil 'brandStats': per barang qty nota (kotor) dan qty retur.
     */
    public function sales(Request $request, ?string $brand = null): array
    {
        [$start, $end] = $this->dateRange($request);
        $outletId = $this->outletId($request);
        $cashierId = $request->filled('kasir_id') ? (int) $request->input('kasir_id') : null;
        $categoryIds = self::categoryIdsFromRequest($request); // kosong = semua kategori
        $includeKresekFilter = self::includeKresekFromRequest($request); // opsi kategori virtual "Kantong Plastik"
        $categoryFiltered = self::categoryFilterActive($categoryIds, $includeKresekFilter);
        $withKresek = self::shouldIncludeKresek($categoryIds, $includeKresekFilter, $brand);
        $withItems = self::shouldIncludeItems($categoryIds, $includeKresekFilter);
        $brandStats = [];

        $sales = $this->saleQuery($start, $end, $outletId, $cashierId)
            ->when($brand !== null, fn ($query) => $query->whereHas('items.product', fn ($p) => $p->whereRaw(PriceFolderIndex::keySql().' = ?', [$brand])))
            ->when($categoryIds !== [] || ($includeKresekFilter && $brand === null), function ($query) use ($categoryIds, $includeKresekFilter, $brand) {
                // Nota harus punya barang di kategori terpilih dan/atau kresek (bila "Kantong Plastik" dipilih).
                $query->where(function ($q) use ($categoryIds, $includeKresekFilter, $brand) {
                    $kresekInQuery = $includeKresekFilter && $brand === null;
                    if ($categoryIds !== []) {
                        $q->whereHas('items.product', fn ($p) => $p->whereIn('category_id', $categoryIds));
                    }
                    if ($kresekInQuery) {
                        if ($categoryIds !== []) {
                            $q->orWhereHas('kreseks');
                        } else {
                            $q->whereHas('kreseks');
                        }
                    }
                });
            })
            ->with(array_merge([
                'outlet', 'kasir', 'cashierShift', 'paymentMethod',
                'items.product', 'vouchers.products',
            ], $withKresek ? ['kreseks'] : []))
            ->orderBy('created_at')->orderBy('id')->get();

        $rows = collect();
        $transactions = collect();
        $returnedByItem = $this->returnedQuantities($end, $outletId);
        $totalVoucher = 0.0;
        $totalKresek = 0.0; // total Kantong Plastik pada laporan (sudah termasuk di total penjualan)
        // Tahap D4: charge milik satu nota (payment_fee_amount). Hanya dihitung tanpa filter kategori/brand,
        // karena charge tidak bisa dipecah per barang (lihat juga Tahap E3).
        $withCharge = ! $categoryFiltered && $brand === null;
        // Tahap E1/E4: saat difilter kategori atau Sell Out per Brand, voucher/cashback tidak dipotong
        // dan tidak masuk Rafaksi (nilai sebelum voucher). Tanpa filter: tetap seperti biasa (E6).
        $withVoucher = $withCharge;
        $totalCharge = 0.0;

        foreach ($sales as $sale) {
            $voucherByItem = $withVoucher ? $this->voucherAllocation($sale) : [];
            $saleTotal = 0.0;
            $rowsBefore = $rows->count();
            foreach (($withItems ? $sale->items : []) as $item) {
                if ($brand !== null && ! $this->inBrand($item->product, $brand)) {
                    continue;
                }
                if (! $this->inCategories($item->product, $categoryIds)) {
                    continue; // di luar kategori terpilih (voucher tetap dialokasikan dari seluruh item nota)
                }

                $returnedQty = (float) ($returnedByItem[$item->id] ?? 0);
                $qty = max(0, (float) $item->qty - $returnedQty);
                $unitPrice = (float) ($item->price ?? 0);

                if ($brand !== null) {
                    $statKey = ($item->product?->code ?? '-').'|'.($item->product?->name ?? '-');
                    $brandStats[$statKey] ??= ['barcode' => $item->product?->code ?? '-', 'product' => $item->product?->name ?? '-', 'gross' => 0.0, 'returned' => 0.0];
                    $brandStats[$statKey]['gross'] += (float) $item->qty;
                    $brandStats[$statKey]['returned'] += min($returnedQty, (float) $item->qty);
                }

                if ($qty <= 0) {
                    continue;
                }

                $ratio = (float) $item->qty > 0 ? $qty / (float) $item->qty : 0;
                $voucher = (float) ($voucherByItem[$item->id] ?? 0) * $ratio;
                $rafaksi = ((float) ($item->promotion_discount ?? 0) * $ratio + $voucher) / $qty;
                $subtotal = $unitPrice * $qty;
                $saleTotal += $subtotal - $voucher;
                $totalVoucher += $voucher;

                $rows->push($this->saleRow($sale, $item->product, [
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'rafaksi' => $rafaksi,
                    'subtotal' => $subtotal,
                    'type' => 'Penjualan',
                ]));
            }

            // Kresek tidak ikut voucher/promo dan tidak bisa diretur, jadi nilainya penuh (sama dengan struk).
            if ($withKresek) {
                foreach ($this->kresekRows($sale) as $kresekRow) {
                    $saleTotal += $kresekRow['subtotal'];
                    $totalKresek += $kresekRow['subtotal'];
                    $rows->push($kresekRow);
                }
            }

            if ($rows->count() === $rowsBefore) {
                continue; // semua barang di nota ini sudah diretur (tanpa pengganti) dan tanpa kresek: nota tidak dihitung
            }

            $charge = $withCharge ? (float) ($sale->payment_fee_amount ?? 0) : 0.0;
            $totalCharge += $charge;
            $transactions->push([
                'date' => $sale->created_at,
                'invoice' => $sale->code,
                'outlet' => $sale->outlet?->name ?? '-',
                'cashier' => $this->cashierName($sale),
                'payment_method' => $this->paymentMethod($sale),
                'total' => max(0, $saleTotal),
                'charge' => $charge,
            ]);
        }

        // A replacement item is a sale for reporting purposes. It is added at
        // the date of the return, while the returned item is removed above.
        // Bila HANYA "Kantong Plastik" yang dipilih, barang pengganti retur tidak ikut.
        $refunds = ! $withItems ? collect() : $this->refundQuery($start, $end, $outletId)
            ->when($brand !== null, fn ($query) => $query->whereHas('items', fn ($i) => $i->where('type', 'replacement')
                ->whereHas('product', fn ($p) => $p->whereRaw(PriceFolderIndex::keySql().' = ?', [$brand]))))
            ->when($categoryIds !== [], fn ($query) => $query->whereHas('items', fn ($i) => $i->where('type', 'replacement')
                ->whereHas('product', fn ($p) => $p->whereIn('category_id', $categoryIds))))
            ->with(['outlet', 'penjualan.kasir', 'penjualan.cashierShift', 'items.product'])
            ->orderBy('created_at')->orderBy('id')->get();

        foreach ($refunds as $refund) {
            $replacementTotal = 0.0;
            $replacementItems = $refund->items->where('type', 'replacement')
                ->filter(fn ($item) => $brand === null || $this->inBrand($item->product, $brand))
                ->filter(fn ($item) => $this->inCategories($item->product, $categoryIds));
            foreach ($replacementItems as $item) {
                $qty = (float) ($item->qty ?? 0);
                $unitPrice = (float) ($item->unit_price ?? 0);
                $subtotal = (float) ($item->subtotal ?? ($qty * $unitPrice));
                if ($qty <= 0) {
                    continue;
                }

                $replacementTotal += $subtotal;
                $rows->push($this->saleRow($refund->penjualan, $item->product, [
                    'date' => $refund->created_at,
                    'invoice' => $refund->penjualan?->code ?? $refund->code,
                    'outlet' => $refund->outlet?->name ?? '-',
                    'cashier' => $this->cashierName($refund->penjualan),
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'rafaksi' => 0,
                    'subtotal' => $subtotal,
                    'type' => 'Pengganti Retur',
                ]));
            }

            if ($replacementTotal > 0) {
                $transactions->push([
                    'date' => $refund->created_at,
                    'invoice' => $refund->penjualan?->code ?? $refund->code,
                    'outlet' => $refund->outlet?->name ?? '-',
                    'cashier' => $this->cashierName($refund->penjualan),
                    'payment_method' => $refund->payment_method_name ?: $this->paymentMethod($refund->penjualan),
                    'total' => $replacementTotal,
                ]);
            }
        }

        $paymentMethods = $transactions->groupBy('payment_method')->map(fn ($items) => (float) $items->sum('total'));
        // Bon dan Setoran Akhir adalah angka kas per kasir, bukan per produk. Saat filter kategori aktif
        // keduanya tidak bisa dipecah per kategori, jadi dikosongkan (null) dan disembunyikan di Rekap.
        $bon = $categoryFiltered ? null : $this->bonTotal($start, $end, $outletId, $cashierId);
        $setoranAkhir = $categoryFiltered ? null : $this->setoranTotal($start, $end, $outletId, $cashierId);
        $displayRows = $this->withRowSpans(
            $rows->sortBy([['outlet', 'asc'], ['invoice', 'asc'], ['tanggal', 'asc']])->values(),
            ['invoice', 'outlet', 'kasir', 'type'],
            ['invoice', 'outlet']
        );

        return [
            'rows' => $displayRows,
            'transactions' => $transactions->values(),
            'paymentMethods' => $paymentMethods,
            'brandStats' => $brandStats,
            'summary' => [
                'total_penjualan' => (float) $transactions->sum('total'),
                'bon' => $bon,
                'total_voucher' => $withVoucher ? $totalVoucher : null,
                // null saat difilter kategori barang tanpa Kantong Plastik (atau filter brand): tidak ditampilkan.
                'total_kresek' => $withKresek ? $totalKresek : null,
                'before_voucher' => ! $withVoucher,
                // Tahap D4: Total sebelum charge -> Total charge -> Total + charge.
                'total_charge' => $withCharge ? $totalCharge : null,
                'total_plus_charge' => $withCharge ? (float) $transactions->sum('total') + $totalCharge : null,
                'setoran_akhir' => $setoranAkhir,
                'jumlah_transaksi' => $transactions->count(),
                'category_filtered' => $categoryFiltered,
            ],
            ...$this->filters($request),
        ];
    }

    /**
     * Penjualan per sesi kassa per metode bayar, hanya barang pada kategori terpilih (untuk Laporan Kassa Harian).
     * Nota paid, nilai = harga x qty SEBELUM voucher/cashback (Tahap E2, sama dengan Penjualan Outlet difilter).
     * Retur dihitung di sesi tempat retur dicatat: selisih (barang pengganti - barang retur) pada kategori itu;
     * negatif mengurangi Tunai (uang kembali), positif menambah metode bayar retur (default Tunai).
     *
     * @param  int[]  $sessionIds
     * @param  int[]  $categoryIds
     * @param  bool  $includeKresek  kategori virtual "Kantong Plastik" ikut (nilai kresek penuh, tanpa voucher/promo)
     * @return array<int, array<string, float>> [id sesi => [nama metode bayar => nilai]]
     */
    public function categorySalesBySession(array $sessionIds, array $categoryIds, bool $includeKresek = false): array
    {
        $result = [];
        if (! $sessionIds || (! $categoryIds && ! $includeKresek)) {
            return $result;
        }

        $withItems = self::shouldIncludeItems($categoryIds, $includeKresek);

        $sales = Penjualan::query()
            ->whereIn('cashier_session_id', $sessionIds)
            ->where('status', 'paid')
            ->where(function ($q) use ($categoryIds, $includeKresek) {
                // Nota harus punya barang di kategori terpilih dan/atau kresek (bila "Kantong Plastik" dipilih).
                if ($categoryIds !== []) {
                    $q->whereHas('items.product', fn ($p) => $p->whereIn('category_id', $categoryIds));
                }
                if ($includeKresek) {
                    if ($categoryIds !== []) {
                        $q->orWhereHas('kreseks');
                    } else {
                        $q->whereHas('kreseks');
                    }
                }
            })
            ->with(['items.product', 'kreseks'])
            ->get();

        foreach ($sales as $sale) {
            // Tahap E2: difilter kategori = nilai sebelum voucher/cashback.
            $method = trim((string) $sale->payment_method_name) ?: 'Tunai';
            $total = 0.0;
            foreach (($withItems ? $sale->items : []) as $item) {
                if (! $this->inCategories($item->product, $categoryIds)) {
                    continue;
                }
                $total += (float) $item->price * (float) $item->qty;
            }
            if ($includeKresek) {
                $total += (float) $sale->kreseks->sum('subtotal');
            }
            $sid = (int) $sale->cashier_session_id;
            $result[$sid][$method] = ($result[$sid][$method] ?? 0.0) + max(0.0, $total);
        }

        // Bila HANYA "Kantong Plastik" yang dipilih, retur barang tidak ikut (kresek tidak diretur).
        $refunds = ! $withItems ? collect() : RefundPenjualan::query()
            ->whereIn('cashier_session_id', $sessionIds)
            ->whereHas('items.product', fn ($p) => $p->whereIn('category_id', $categoryIds))
            ->with('items.product')
            ->get();

        foreach ($refunds as $refund) {
            $net = 0.0;
            foreach ($refund->items as $item) {
                if (! $this->inCategories($item->product, $categoryIds)) {
                    continue;
                }
                $amount = (float) ($item->subtotal ?? ((float) $item->qty * (float) $item->unit_price));
                $net += $item->type === 'replacement' ? $amount : -$amount;
            }
            if (abs($net) < 0.005) {
                continue;
            }
            $sid = (int) $refund->cashier_session_id;
            $method = $net < 0 ? 'Tunai' : (trim((string) $refund->payment_method_name) ?: 'Tunai');
            $result[$sid][$method] = ($result[$sid][$method] ?? 0.0) + $net;
        }

        return $result;
    }

    public function rafaksi(Request $request): array
    {
        [$start, $end] = $this->dateRange($request);
        $outletId = $this->outletId($request);
        $promotionIds = self::promotionIdsFromRequest($request);
        $selectedPromotions = $promotionIds ? Promotion::whereIn('id', $promotionIds)->get() : collect();
        [$start, $end] = self::promotionPeriod($selectedPromotions, $start, $end);

        $sales = $this->saleQuery($start, $end, $outletId)
            ->whereHas('promotionApplications', function ($query) use ($promotionIds) {
                $query->when($promotionIds, fn ($q) => $q->whereIn('promotion_id', $promotionIds));
            })
            ->with('items.product')
            ->orderBy('created_at')->orderBy('id')->get();

        $rows = collect();
        $returnedByItem = $this->returnedQuantities($end, $outletId);
        foreach ($sales as $sale) {
            foreach ($sale->items as $item) {
                $details = collect(is_array($item->promotion_details) ? $item->promotion_details : []);
                if ($promotionIds) {
                    $details = $details->filter(fn ($detail) => in_array((int) ($detail['promotion_id'] ?? 0), $promotionIds, true));
                }
                if ($details->isEmpty()) {
                    continue;
                }

                $returnedQty = (float) ($returnedByItem[$item->id] ?? 0);
                $qty = max(0, (float) $item->qty - $returnedQty);
                if ($qty <= 0) {
                    continue;
                }

                $promotionQty = (float) $details->sum(fn ($detail) => (float) ($detail['quantity'] ?? 0));
                $discount = (float) $details->sum(fn ($detail) => (float) ($detail['amount'] ?? 0));
                // A return reduces the rafaksi quantity and its discount in the
                // same proportion as the original item quantity.
                $ratio = (float) $item->qty > 0 ? $qty / (float) $item->qty : 0;
                $rafaksiQty = min($qty, $promotionQty * $ratio);
                $discountTotal = $discount * $ratio;
                if ($rafaksiQty <= 0 || $discountTotal <= 0) {
                    continue;
                }

                $promotionNames = $details->map(fn ($detail) => $detail['promotion_name'] ?? $detail['promotion_code'] ?? 'Rafaksi')
                    ->filter()->unique()->implode(', ');
                $unitPrice = (float) ($item->price ?? 0);
                $rows->push([
                    'product_id' => $item->product_id,
                    'barcode' => $item->product?->code ?? '-',
                    'product' => $item->product?->name ?? '-',
                    'qty' => $rafaksiQty,
                    'unit_price' => $unitPrice,
                    'discount_per_unit' => $rafaksiQty > 0 ? $discountTotal / $rafaksiQty : 0,
                    'discount_total' => $discountTotal,
                    'subtotal' => $unitPrice * $rafaksiQty,
                    'keterangan' => $promotionNames ?: 'Rafaksi',
                ]);
            }
        }
        $rows = $rows->groupBy('product_id')->map(function ($productRows) {
            $first = $productRows->first();
            $qty = (float) $productRows->sum('qty');
            $discount = (float) $productRows->sum('discount_total');
            $subtotal = (float) $productRows->sum('subtotal');

            return [
                'barcode' => $first['barcode'],
                'product' => $first['product'],
                'qty' => $qty,
                'unit_price' => $qty > 0 ? $subtotal / $qty : 0,
                'discount_per_unit' => $qty > 0 ? $discount / $qty : 0,
                'discount_total' => $discount,
                'subtotal' => $subtotal,
                'keterangan' => $productRows->pluck('keterangan')->unique()->implode(', '),
            ];
        })->sortBy('product')->values();

        $promotions = Promotion::query()
            ->when($promotionIds, fn ($query) => $query->whereKey($promotionIds))
            ->get();

        return [
            'rows' => $rows->values(),
            'promotions' => $promotions,
            'summary' => [
                'total_penjualan' => (float) $rows->sum('subtotal'),
                'total_diskon' => (float) $rows->sum('discount_total'),
                'qty' => (float) $rows->sum('qty'),
            ],
            ...$this->filters($request),
            'mulai' => $start->toDateString(),
            'selesai' => $end->toDateString(),
        ];
    }

    public function returns(Request $request): array
    {
        [$start, $end] = $this->dateRange($request);
        $outletId = $this->outletId($request);
        $refunds = $this->refundQuery($start, $end, $outletId)
            ->with(['outlet', 'user', 'penjualan', 'items.product'])
            ->orderBy('created_at')->orderBy('id')->get();

        $rows = collect();
        foreach ($refunds as $refund) {
            $returns = $refund->items->where('type', 'return')->values();
            $replacements = $refund->items->where('type', 'replacement')->values();
            $count = max($returns->count(), $replacements->count(), 1);

            for ($index = 0; $index < $count; $index++) {
                $returned = $returns->get($index);
                $replacement = $replacements->get($index);
                $rows->push([
                    'tanggal' => $refund->created_at,
                    'kode_retur' => $refund->code,
                    'invoice' => $refund->penjualan?->code ?? '-',
                    'outlet' => $refund->outlet?->name ?? '-',
                    'petugas' => $refund->user?->name ?? '-',
                    'barang_retur' => $returned?->product?->name ?? '-',
                    'barcode_retur' => $returned?->product?->code ?? '-',
                    'qty_retur' => (float) ($returned?->qty ?? 0),
                    'barang_pengganti' => $replacement?->product?->name ?? '-',
                    'barcode_pengganti' => $replacement?->product?->code ?? '-',
                    'qty_pengganti' => (float) ($replacement?->qty ?? 0),
                    // + = pembeli membayar selisih; - = uang dikembalikan ke pembeli (retur tanpa pengganti).
                    'selisih' => $index === 0 ? (float) ($refund->difference ?? 0) - (float) ($refund->refund_amount ?? 0) : 0,
                    'keterangan' => $refund->notes ?? '',
                ]);
            }
        }

        return [
            'rows' => $rows->values(),
            'summary' => [
                'jumlah_retur' => $refunds->count(),
                'total_barang_retur' => (float) $refunds->flatMap(fn ($refund) => $refund->items)->where('type', 'return')->sum('qty'),
                'total_barang_pengganti' => (float) $refunds->flatMap(fn ($refund) => $refund->items)->where('type', 'replacement')->sum('qty'),
                'total_selisih' => (float) $refunds->sum('difference') - (float) $refunds->sum('refund_amount'),
            ],
            ...$this->filters($request),
        ];
    }

    public function allStock(Request $request): array
    {
        $outletId = $this->outletId($request);

        // Filter brand (opsional): NAMA DEPAN = kata pertama nama barang, sama dengan Stok Toko Harian dan folder
        // Master Harga Jual. Kosong = semua brand.
        $brand = self::brandFromRequest($request);
        $brandProducts = $brand
            ? Product::withTrashed()->select('products.id')->whereRaw(PriceFolderIndex::keySql().' = ?', [$brand])
            : null;

        $stocks = OwnerStock::query()
            ->with(['owner', 'product.category', 'stock'])
            ->when($outletId, fn ($query) => $query->where('owner_id', $outletId))
            ->when($brandProducts, fn ($query) => $query->whereIn('product_id', $brandProducts))
            ->orderBy('owner_id')->orderBy('product_id')->orderBy('id')->get();

        $prices = OutletPrice::query()
            ->currentlyActive()
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->get()->keyBy(fn ($price) => $price->outlet_id.'-'.$price->product_id);

        // A barcode is the product code. Merge all owner-stock batches for
        // the same outlet/product so the report never falls back to SKU rows.
        $rows = $stocks->groupBy(fn ($stock) => $stock->owner_id.'-'.$stock->product_id)->map(function ($stockRows) use ($prices) {
            $stock = $stockRows->first();
            $qty = (float) $stockRows->sum('qty');
            $stockValue = (float) $stockRows->sum(function ($row) {
                $hpp = (float) ($row->hpp ?? $row->stock?->harga_beli ?? $row->product?->harga_beli ?? 0);

                return $hpp * (float) ($row->qty ?? 0);
            });
            $hpp = $qty > 0
                ? $stockValue / $qty
                : (float) ($stock->hpp ?? $stock->stock?->harga_beli ?? $stock->product?->harga_beli ?? 0);
            $price = $prices->get($stock->owner_id.'-'.$stock->product_id);
            $tax = $this->taxAmount($hpp, $price?->pajak_type, $price?->pajak_value);
            $hppAfterTax = $hpp + $tax;

            return [
                'outlet_id' => $stock->owner_id,
                'outlet' => $stock->owner?->name ?? '-',
                'barcode' => $stock->product?->code ?? '-',
                'product' => $stock->product?->name ?? '-',
                'category' => $stock->product?->category?->name ?? '-',
                'qty' => $qty,
                'satuan' => $stock->product?->satuan ?? 'PCS',
                'hpp' => $hpp,
                'tax' => $tax,
                'hpp_after_tax' => $hppAfterTax,
                'inventory_before_tax' => $hpp * $qty,
                'inventory_after_tax' => $hppAfterTax * $qty,
            ];
        })->values();
        $rows = $this->withRowSpans($rows, ['outlet'], ['outlet_id']);

        return [
            'rows' => $rows,
            'summary' => [
                'total_persediaan_sebelum_pajak' => (float) $rows->sum('inventory_before_tax'),
                'total_persediaan_setelah_pajak' => (float) $rows->sum('inventory_after_tax'),
                'total_qty' => (float) $rows->sum('qty'),
            ],
            ...$this->filters($request),
        ];
    }

    /**
     * Laporan Minimal Stock GUDANG, satu baris per produk (K6). Filter outlet tidak dipakai.
     * Angka berasal dari MinimumStockCalculator::forWarehouse() (sumber yang sama dengan PO):
     * min dasar (auto 3 bulan / manual) + adjustment aktif = min final.
     */
    public function minimumStock(Request $request): array
    {
        $calculator = app(MinimumStockCalculator::class);
        $asOf = $request->filled('tanggal_selesai')
            ? Carbon::parse($request->input('tanggal_selesai'))->endOfDay()
            : now()->endOfDay();
        // The rolling window is the three completed months before the current
        // month: month 4 uses months 1-3, month 5 uses months 2-4, etc.
        [$windowStart, $windowEnd] = $calculator->window($asOf);

        $minimums = $calculator->forWarehouse(null, $asOf);
        $warehouseStocks = Stock::query()
            ->select('product_id', DB::raw('SUM(qty) as qty'))
            ->groupBy('product_id')->pluck('qty', 'product_id');

        // Produk yang ditampilkan: yang ada di outlet, terjual di jendela, atau punya min stok > 0.
        $outletProductIds = OwnerStock::query()->select('product_id')->distinct()->pluck('product_id')->flip();
        $productIds = collect($minimums)
            ->filter(fn ($min, $productId) => $outletProductIds->has($productId)
                || $min['average_sold'] > 0
                || $min['min_final'] > 0)
            ->keys();
        $products = Product::with('category')->whereIn('id', $productIds)->get()->keyBy('id');

        $rows = collect();
        foreach ($productIds as $productId) {
            $product = $products->get($productId);
            if (! $product) {
                continue;
            }
            $min = $minimums[$productId];
            $minFinal = $min['min_final'];
            $currentQty = (float) ($warehouseStocks[$productId] ?? 0);
            $outOfStock = $currentQty < $minFinal;
            $isAuto = $min['source'] === 'auto';
            $adjustmentPct = $min['adjustment_pct'];

            $rows->push([
                'product_id' => (int) $productId,
                'barcode' => $product->code ?? '-',
                'product' => $product->name ?? '-',
                'category' => $product->category?->name ?? '-',
                'window_start' => $windowStart->toDateString(),
                'window_end' => $windowEnd->toDateString(),
                'first_sale' => $min['first_sale'],
                'average_sold' => $min['average_sold'],
                'manual_min_stock' => $min['manual_min'],
                'base_min_stock' => $min['min_dasar'],
                'adjustment_pct' => $adjustmentPct,
                'min_stock' => $minFinal,
                'stock_qty' => $currentQty,
                'suggested_po_qty' => $outOfStock ? max(0, $minFinal - $currentQty) : 0,
                'status' => $outOfStock ? 'out_of_stock' : 'normal',
                'source' => $min['source'],
                'calculation_status' => ($isAuto
                    ? (($min['basis'] ?? 'sales') === 'receipts' ? 'auto (3 bulan barang masuk)' : 'auto (3 bulan)')
                    : (($min['source'] ?? '') === 'manual' ? 'manual (belum 3 bulan)' : 'belum cukup data (min 0)'))
                    .($adjustmentPct > 0 ? ' + adj '.rtrim(rtrim(number_format($adjustmentPct, 2, '.', ''), '0'), '.').'%' : ''),
            ]);
        }
        $rows = $rows->sortBy(fn ($row) => mb_strtolower($row['product']))->values();

        return [
            'rows' => $rows,
            'summary' => [
                'total_produk' => $rows->count(),
                'out_of_stock' => $rows->where('status', 'out_of_stock')->count(),
                'total_suggested_po' => (float) $rows->sum('suggested_po_qty'),
            ],
            'asOf' => $asOf->toDateString(),
            'windowStart' => $windowStart->toDateString(),
            'windowEnd' => $windowEnd->toDateString(),
            ...$this->filters($request),
        ];
    }

    protected function dateRange(Request $request): array
    {
        $start = $request->input('tanggal_mulai', now()->startOfMonth()->toDateString());
        $end = $request->input('tanggal_selesai', now()->toDateString());

        return [
            Carbon::parse($start)->startOfDay(),
            Carbon::parse($end)->endOfDay(),
        ];
    }

    /** Mark the first row of each consecutive equal value with its table rowspan. */
    protected function withRowSpans(Collection $rows, array $columns, array $scope): Collection
    {
        $displayRows = $rows->values()->all();
        $count = count($displayRows);
        foreach ($columns as $column) {
            for ($index = 0; $index < $count;) {
                $span = 1;
                while ($index + $span < $count
                    && $displayRows[$index + $span][$column] === $displayRows[$index][$column]
                    && collect($scope)->every(fn ($field) => $displayRows[$index + $span][$field] === $displayRows[$index][$field])) {
                    $span++;
                }
                $displayRows[$index][$column.'_span'] = $span;
                for ($next = 1; $next < $span; $next++) {
                    $displayRows[$index + $next][$column.'_span'] = 0;
                }
                $index += $span;
            }
        }

        return collect($displayRows);
    }

    protected function outletId(Request $request): ?int
    {
        return OutletAccess::id($request, false);
    }

    protected function saleQuery(?Carbon $start, ?Carbon $end, ?int $outletId = null, ?int $cashierId = null)
    {
        return Penjualan::query()
            ->where(function ($query) {
                $query->where('status', 'paid')->orWhereNull('status');
            })
            ->when($start, fn ($query) => $query->where('created_at', '>=', $start))
            ->when($end, fn ($query) => $query->where('created_at', '<=', $end))
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->when($cashierId, fn ($query) => $query->where('kasir_id', $cashierId));
    }

    protected function refundQuery(Carbon $start, Carbon $end, ?int $outletId = null)
    {
        return RefundPenjualan::query()
            ->whereBetween('created_at', [$start, $end])
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId));
    }

    protected function saleRow(?Penjualan $sale, ?Product $product, array $values): array
    {
        return [
            'tanggal' => $values['date'] ?? $sale?->created_at,
            'invoice' => $values['invoice'] ?? $sale?->code ?? '-',
            'outlet' => $values['outlet'] ?? $sale?->outlet?->name ?? '-',
            'kasir' => $values['cashier'] ?? $this->cashierName($sale),
            'barcode' => $product?->code ?? '-',
            'product' => $product?->name ?? '-',
            'qty' => (float) ($values['qty'] ?? 0),
            'unit_price' => (float) ($values['unit_price'] ?? 0),
            'rafaksi' => (float) ($values['rafaksi'] ?? 0),
            'subtotal' => (float) ($values['subtotal'] ?? 0),
            'payment_method' => $values['payment_method'] ?? ($sale ? $this->paymentMethod($sale) : '-'),
            'type' => $values['type'] ?? 'Penjualan',
        ];
    }

    /** Allocate returns without a sale item to the newest eligible invoice at the same outlet. */
    protected function returnedQuantities(Carbon $end, ?int $outletId): \Illuminate\Support\Collection
    {
        return app(MinimumStockCalculator::class)->returnedQuantities($end, $outletId);
    }

    /** Apportion voucher redemptions to the products they apply to. */
    protected function voucherAllocation(Penjualan $sale): array
    {
        $balances = $sale->items->mapWithKeys(fn ($item) => [
            $item->id => (float) $item->price * (float) $item->qty,
        ])->all();
        $allocated = array_fill_keys(array_keys($balances), 0.0);
        foreach ($sale->vouchers as $voucher) {
            $eligible = $sale->items->filter(fn ($item) => $voucher->appliesToProduct((int) $item->product_id))
                ->pluck('id')->all();
            $base = array_sum(array_intersect_key($balances, array_flip($eligible)));
            $remaining = min((float) $voucher->pivot->amount, $base);
            foreach ($eligible as $index => $itemId) {
                $amount = $index === count($eligible) - 1 ? $remaining
                    : min($remaining, $base > 0 ? (float) $voucher->pivot->amount * $balances[$itemId] / $base : 0);
                $allocated[$itemId] += $amount;
                $balances[$itemId] -= $amount;
                $remaining -= $amount;
            }
        }
        // Cashback diperlakukan seperti voucher tanpa kode: selisihnya dibagi proporsional ke item.
        $missing = max(0, (float) ($sale->voucher_total ?? 0) + (float) ($sale->cashback_total ?? 0) - array_sum($allocated));
        $base = array_sum($balances);
        foreach (array_keys($balances) as $itemId) {
            $amount = $base > 0 ? $missing * $balances[$itemId] / $base : 0;
            $allocated[$itemId] += $amount;
        }

        return $allocated;
    }

    protected function paymentMethod(?Penjualan $sale): string
    {
        if (! $sale) {
            return 'Tunai';
        }

        return $sale->paymentMethod?->name ?? $sale->payment_method_name ?? 'Tunai';
    }

    protected function cashierName(?Penjualan $sale): string
    {
        $accountName = $sale?->kasir?->name;
        $shiftName = $sale?->cashierShift?->name;

        if ($accountName && $shiftName) {
            return "{$accountName} ({$shiftName})";
        }

        return $accountName ?: ($shiftName ?: '-');
    }

    protected function bonTotal(Carbon $start, Carbon $end, ?int $outletId, ?int $cashierId): float
    {
        return (float) CashierDrawerEntry::query()
            ->whereIn('type', ['bon', 'cash_out'])
            ->whereBetween(DB::raw('COALESCE(recorded_at, created_at)'), [$start, $end])
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->when($cashierId, fn ($query) => $query->where('cashier_id', $cashierId))
            ->sum('amount');
    }

    protected function setoranTotal(Carbon $start, Carbon $end, ?int $outletId, ?int $cashierId): float
    {
        return (float) CashierSession::query()
            ->whereNotNull('cash_removed')
            ->whereBetween(DB::raw('COALESCE(closed_at, updated_at)'), [$start, $end])
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->when($cashierId, function ($query) use ($cashierId) {
                $query->where(function ($scope) use ($cashierId) {
                    $scope->where('cashier_id', $cashierId)
                        ->orWhere('opening_cashier_id', $cashierId)
                        ->orWhere('closing_cashier_id', $cashierId);
                });
            })
            ->sum('cash_removed');
    }

    protected function taxAmount(float $hpp, ?string $type, $value): float
    {
        $value = max(0, (float) ($value ?? 0));
        if (strtolower((string) $type) === 'percentage') {
            return round($hpp * min(100, $value) / 100, 2);
        }

        return round($value, 2);
    }
}