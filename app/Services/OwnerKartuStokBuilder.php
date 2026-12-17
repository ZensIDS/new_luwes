<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\OutletPurchase;
use App\Models\OwnerStock;
use App\Models\Product;
use App\Models\RefundPembelian;
use App\Models\RefundPenjualan;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * Versi toko dari KartuStokBuilder (gudang).
 *
 * Kartu stok dihitung per PRODUK. Tahap F4: running balance dihitung per produk per outlet
 * (bukan per batch), baris satu transaksi yang terpecah ke beberapa batch digabung.
 *
 * Stok fisik = owner_stocks.qty (sumber kebenaran). Saldo kartu = total Masuk - Keluar di
 * stock_movements. Selisih keduanya ditampilkan apa adanya.
 *
 * Query dibuat konstan (tidak bergantung jumlah baris): 1x batch, 1x movement,
 * 1x adjustment, 1x outlet, dan 1x supplier pembelian langsung.
 */
class OwnerKartuStokBuilder
{
    /**
     * @param  iterable<int>  $outletIds  outlet yang boleh diakses user
     * @param  int|null       $outletId   filter satu outlet (null = semua outlet yang boleh diakses)
     */
    public function build(Product $product, iterable $outletIds, ?int $outletId = null): array
    {
        $scope = $outletId ? [$outletId] : collect($outletIds)->values()->all();

        $outletNames = Outlet::whereIn('id', $scope)->pluck('name', 'id');

        // Semua batch produk ini di outlet terkait.
        $stocks = OwnerStock::with('stock.pembelian.supplier')
            ->whereIn('owner_id', $scope)
            ->where('product_id', $product->id)
            ->orderBy('owner_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Supplier untuk batch hasil pembelian langsung outlet (1x query).
        $purchaseIds = $stocks
            ->where('source_type', OutletPurchase::class)
            ->pluck('source_id')
            ->filter()
            ->unique()
            ->values();

        $purchaseSuppliers = $purchaseIds->isNotEmpty()
            ? OutletPurchase::withTrashed()
                ->with('supplier:id,name')
                ->whereIn('id', $purchaseIds)
                ->get()
                ->mapWithKeys(fn ($purchase) => [$purchase->id => $purchase->supplier?->name])
            : collect();

        // Semua pergerakan produk ini di outlet terkait (1x query).
        $movements = StockMovement::whereIn('owner_id', $scope)
            ->where('product_id', $product->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get([
                'id', 'owner_id', 'owner_stock_id', 'type', 'reference_type',
                'reference_id', 'qty_in', 'qty_out', 'notes', 'created_at',
            ]);

        // Tahap F4: SATU saldo berjalan per produk per outlet (tanpa batch). Baris satu transaksi
        // yang terpecah ke beberapa batch digabung (outlet + referensi + menit yang sama).
        $keteranganMap = $this->buildKeteranganMap($movements);
        $rows = collect();
        $saldo = [];

        foreach ($movements->groupBy('owner_id') as $ownerId => $group) {
            $outlet = $outletNames[$ownerId] ?? '-';
            $running = 0.0;
            $merged = [];
            foreach ($group as $movement) {
                $key = $movement->reference_type && $movement->reference_id
                    ? $movement->reference_type.'#'.$movement->reference_id.'@'.$movement->created_at->format('Y-m-d H:i')
                    : 'm#'.$movement->id;
                // Satu adjustment total bisa mengenai beberapa batch: gabung lewat kode ADJ yang sama.
                if (preg_match('/^'.OutletStockAdjustService::NOTE_PREFIX.' (ADJ-\d+-[A-Z0-9]+)/', (string) $movement->notes, $match)) {
                    $key = $match[1];
                }
                $last = array_key_last($merged);
                if ($last !== null && $merged[$last]['key'] === $key) {
                    $merged[$last]['masuk'] += (float) ($movement->qty_in ?? 0);
                    $merged[$last]['keluar'] += (float) ($movement->qty_out ?? 0);
                    $merged[$last]['is_return'] = $merged[$last]['is_return'] || $this->isReturn($movement);
                    $this->appendKeteranganPart($merged[$last]['ket'], $keteranganMap[$movement->id] ?? '');
                    continue;
                }
                $ket = [];
                $this->appendKeteranganPart($ket, $keteranganMap[$movement->id] ?? '');
                $merged[] = [
                    'key' => $key,
                    'movement' => $movement,
                    'masuk' => (float) ($movement->qty_in ?? 0),
                    'keluar' => (float) ($movement->qty_out ?? 0),
                    'is_return' => $this->isReturn($movement),
                    'ket' => $ket,
                ];
            }

            foreach ($merged as $m) {
                $stokAwal = $running;
                $running = $stokAwal + $m['masuk'] - $m['keluar'];
                $movement = $m['movement'];
                $rows->push([
                    'sort_key'   => $movement->created_at->format('Y-m-d H:i:s').'-'.str_pad((string) $movement->id, 10, '0', STR_PAD_LEFT),
                    'tanggal'    => $movement->created_at->format('Y-m-d H:i'),
                    'outlet'     => $outlet,
                    'type'       => $movement->type,
                    'is_return'  => $m['is_return'],
                    'stok_awal'  => $stokAwal,
                    'masuk'      => $m['masuk'],
                    'keluar'     => $m['keluar'],
                    'stok_akhir' => $running,
                    'keterangan' => $m['ket'] ? implode(' | ', $m['ket']) : '-',
                ]);
            }
            $saldo[$ownerId] = $running;
        }

        // Ringkasan per outlet (stok fisik vs saldo kartu), tanpa rincian batch.
        $outletSummary = collect($scope)->map(function ($ownerId) use ($stocks, $saldo, $outletNames) {
            $qty = (float) $stocks->where('owner_id', $ownerId)->sum('qty');
            $kartu = (float) ($saldo[$ownerId] ?? 0);

            return ['outlet' => $outletNames[$ownerId] ?? '-', 'qty' => $qty, 'saldo_kartu' => $kartu, 'selisih' => $qty - $kartu];
        })->filter(fn ($row) => $row['qty'] != 0 || $row['saldo_kartu'] != 0)->values();

        $totalQty   = (float) $stocks->sum('qty');
        $totalSaldo = (float) array_sum($saldo);
        // F5: nilai persediaan = SUM(stok fisik x HPP) semua batch, hanya sebagai total.
        $totalNilai = (float) $stocks->sum(fn ($stock) => (float) $stock->qty * (float) $stock->hpp);

        $suppliersDisplay = $stocks
            ->map(fn ($stock) => $stock->stock?->pembelian?->supplier?->name
                ?? ($stock->source_type === OutletPurchase::class ? ($purchaseSuppliers[$stock->source_id] ?? null) : null))
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        // Urut waktu; saat "semua outlet" kolom outlet tetap ditampilkan.
        $transactions = $rows
            ->sortBy('sort_key')
            ->values()
            ->map(function ($row) {
                unset($row['sort_key']);

                return $row;
            });

        return [
            'product' => [
                'id'           => $product->id,
                'code'         => $product->code,
                'name'         => $product->name,
                'lokasi'       => $product->lokasi,
                'suppliers'    => $suppliersDisplay ?: '-',
                'satuan'       => $product->satuan,
                'satuan_besar' => $product->satuan_besar,
                'konversi_qty' => $product->konversi_qty,
            ],
            'transactions'    => $transactions->values(),
            'product_summary' => [
                'total_qty'         => $totalQty,
                'total_saldo_kartu' => $totalSaldo,
                'total_selisih'     => $totalQty - $totalSaldo,
                'total_nilai'       => $totalNilai,
                'outlets'           => $outletSummary,
            ],
        ];
    }

    protected function batchLabel(OwnerStock $stock): string
    {
        return $stock->batch_number ?: ($stock->sku ?: ($stock->stock?->serial_number ?: '-'));
    }

    protected function isReturn($movement): bool
    {
        return in_array($movement->reference_type, [RefundPembelian::class, RefundPenjualan::class], true)
            || str_contains(mb_strtolower((string) $movement->notes), 'retur');
    }

    /**
     * Query StockAdjustment SEKALI SAJA (whereIn), lalu dipetakan per movement_id di memory.
     */
    protected function buildKeteranganMap(Collection $movements): array
    {
        $map = [];

        if ($movements->isEmpty()) {
            return $map;
        }

        $adjustmentIds = $movements
            ->where('reference_type', StockAdjustment::class)
            ->pluck('reference_id')
            ->unique()
            ->values();

        $adjustments = $adjustmentIds->isNotEmpty()
            ? StockAdjustment::whereIn('id', $adjustmentIds)->get(['id', 'keterangan', 'reason'])->keyBy('id')
            : collect();

        foreach ($movements as $movement) {
            $parts = [];

            $this->appendKeteranganPart($parts, $movement->notes);

            if ($movement->reference_type === StockAdjustment::class) {
                $adjustment = $adjustments->get($movement->reference_id);

                if ($adjustment) {
                    $this->appendKeteranganPart($parts, $adjustment->keterangan);
                    $this->appendKeteranganPart($parts, $adjustment->reason);
                }
            }

            $map[$movement->id] = ! empty($parts) ? implode(' | ', $parts) : '-';
        }

        return $map;
    }

    protected function appendKeteranganPart(array &$parts, ?string $value): void
    {
        $value = trim((string) $value);

        if ($value === '') {
            return;
        }

        $normalizedValue = mb_strtolower($value);

        foreach ($parts as $part) {
            $normalizedPart = mb_strtolower($part);

            if (
                $normalizedPart === $normalizedValue
                || str_contains($normalizedPart, $normalizedValue)
                || str_contains($normalizedValue, $normalizedPart)
            ) {
                return;
            }
        }

        $parts[] = $value;
    }
}