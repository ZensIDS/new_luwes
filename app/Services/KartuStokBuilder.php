<?php

namespace App\Services;

use App\Models\Pembelian;
use App\Models\Product;
use App\Models\RefundPembelian;
use App\Models\RefundPembelianItem;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\StockMovement;

/**
 * Satu-satunya tempat kartu stok per produk dihitung. Dipakai oleh halaman Kartu Stok
 * (JSON), export Excel, dan export PDF supaya angkanya selalu sama.
 *
 * Stok fisik = stocks.qty (sumber kebenaran). Saldo kartu = total Masuk - Keluar di
 * stock_movements. Selisih keduanya ditampilkan apa adanya.
 */
class KartuStokBuilder
{
    public function build(Product $product): array
    {
        // Stok fisik = stocks.qty semua batch (sumber kebenaran yang sama dengan menu Stok & Produk).
        $stocks = Stock::with('pembelian.supplier')
            ->where('product_id', $product->id)
            ->get();

        // Kartu stok gudang: movement owner stock outlet tidak ikut.
        $movements = StockMovement::where('product_id', $product->id)
            ->whereNull('owner_id')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Tahap F1/F2: SATU saldo berjalan per produk, urut waktu. Baris dari satu transaksi yang
        // terpecah ke beberapa batch digabung (referensi sama, menit yang sama).
        $keteranganMap = $this->buildKeteranganMap($movements, null);
        $groups = [];
        foreach ($movements as $movement) {
            $key = $movement->reference_type && $movement->reference_id
                ? $movement->reference_type.'#'.$movement->reference_id.'@'.$movement->created_at->format('Y-m-d H:i')
                : 'm#'.$movement->id;
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['key'] === $key) {
                $groups[$last]['masuk'] += (float) ($movement->qty_in ?? 0);
                $groups[$last]['keluar'] += (float) ($movement->qty_out ?? 0);
                $groups[$last]['ket'][] = $keteranganMap[$movement->id] ?? '-';
                continue;
            }
            $groups[] = [
                'key' => $key,
                'tanggal' => $movement->created_at->format('Y-m-d'),
                'masuk' => (float) ($movement->qty_in ?? 0),
                'keluar' => (float) ($movement->qty_out ?? 0),
                'ket' => [$keteranganMap[$movement->id] ?? '-'],
            ];
        }

        $transactions = collect();
        $running = 0.0;
        foreach ($groups as $group) {
            $stokAwal = $running;
            $running = $stokAwal + $group['masuk'] - $group['keluar'];
            $transactions->push([
                'tanggal'    => $group['tanggal'],
                'stok_awal'  => $stokAwal,
                'masuk'      => $group['masuk'],
                'keluar'     => $group['keluar'],
                'stok_akhir' => $running,
                'keterangan' => $this->mergeKeterangan($group['ket']),
            ]);
        }

        $totalQty      = (float) $stocks->sum('qty');
        $totalReserved = (float) $stocks->sum('qty_reserved');
        // F5: nilai persediaan = SUM(stok fisik x harga beli) tiap batch, hanya ditampilkan sebagai total.
        $totalNilai    = (float) $stocks->sum(fn ($s) => (float) $s->qty * (float) $s->harga_beli);

        $suppliersDisplay = $stocks
            ->map(fn ($s) => $s->pembelian?->supplier?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        return [
            'product' => [
                'id'           => $product->id,
                'name'         => $product->name,
                'code'         => $product->code,
                'lokasi'       => $product->lokasi,
                'suppliers'    => $suppliersDisplay ?: '-',
                'konversi_qty' => $product->konversi_qty,
                'satuan_besar' => $product->satuan_besar,
                'satuan'       => $product->satuan,
            ],
            'transactions' => $transactions->values(),
            'product_summary' => [
                'total_qty'         => $totalQty,
                'total_reserved'    => $totalReserved,
                'total_saldo_kartu' => $running,
                // F7: selisih stok fisik vs saldo kartu ditampilkan sebagai satu angka.
                'total_selisih'     => $totalQty - $running,
                'total_nilai'       => $totalNilai,
            ],
        ];
    }

    /** Gabung keterangan beberapa batch: buang penanda "SKU: ..." dan duplikat. */
    protected function mergeKeterangan(array $items): string
    {
        $parts = [];
        foreach ($items as $item) {
            foreach (explode(' | ', (string) $item) as $piece) {
                $piece = trim((string) preg_replace('/,?\s*SKU:\s*\S+(\s+-\s+)?/u', ' ', $piece));
                $piece = trim(preg_replace('/\s{2,}/', ' ', $piece), " -,");
                if ($piece !== '') {
                    $this->appendKeteranganPart($parts, $piece);
                }
            }
        }

        return $parts ? implode(' | ', $parts) : '-';
    }

    /**
     * Petakan tiap StockMovement ke TEPAT SATU batch (Stock).
     *
     * Urutan pencocokan:
     *  1. "SKU: <sku>" di kolom notes (SKU terpanjang dicek dulu dan harus berakhir tepat
     *     di batas kata, jadi "SKU: AB-10" tidak salah dikira "AB-1").
     *  2. Movement lama tanpa SKU di notes tapi ber-referensi ke Pembelian yang hanya
     *     punya 1 batch untuk produk ini.
     *  3. Sisanya -> $unassigned.
     *
     * @return array{0: array<int, \Illuminate\Support\Collection>, 1: \Illuminate\Support\Collection}
     */
    protected function assignMovementsToStocks($movements, $stocks): array
    {
        $byStock    = [];
        $unassigned = collect();

        $skuIndex = $stocks
            ->filter(fn ($s) => filled($s->sku))
            ->sortByDesc(fn ($s) => mb_strlen($s->sku))
            ->values();

        $stocksByPembelian = $stocks->filter(fn ($s) => $s->pembelian_id)->groupBy('pembelian_id');

        foreach ($movements as $movement) {
            $matched = null;
            $notes   = (string) $movement->notes;

            if ($notes !== '') {
                foreach ($skuIndex as $candidate) {
                    $pattern = '/SKU:\s*' . preg_quote($candidate->sku, '/') . '(?=\s+-\s|,|\s*$)/u';
                    if (preg_match($pattern, $notes)) {
                        $matched = $candidate;
                        break;
                    }
                }
            }

            if (! $matched
                && $movement->reference_type === Pembelian::class
                && $movement->reference_id
            ) {
                $candidates = $stocksByPembelian->get($movement->reference_id, collect());
                if ($candidates->count() === 1) {
                    $matched = $candidates->first();
                }
            }

            if ($matched) {
                $byStock[$matched->id] = ($byStock[$matched->id] ?? collect())->push($movement);
            } else {
                $unassigned->push($movement);
            }
        }

        return [$byStock, $unassigned];
    }

    /**
     * Query StockAdjustment & RefundPembelianItem SEKALI SAJA (pakai whereIn),
     * lalu hasilnya dipetakan per movement_id di memory.
     * $stock boleh null (untuk movement yang tidak terpetakan ke batch manapun).
     */
    protected function buildKeteranganMap($movements, ?Stock $stock): array
    {
        $map = [];

        if ($movements->isEmpty()) {
            return $map;
        }

        // Kelompokkan reference_id per tipe, supaya bisa 1x query per tipe (bukan per baris)
        $adjustmentIds = $movements
            ->where('reference_type', StockAdjustment::class)
            ->pluck('reference_id')
            ->unique()
            ->values();

        $refundMovementIds = $movements
            ->where('reference_type', RefundPembelian::class)
            ->pluck('reference_id')
            ->unique()
            ->values();

        $productId = $movements->first()->product_id;

        // 1x query untuk semua StockAdjustment terkait
        $adjustments = $adjustmentIds->isNotEmpty()
            ? StockAdjustment::whereIn('id', $adjustmentIds)
                ->when($stock, fn ($q) => $q->where('stock_id', $stock->id))
                ->get()
                ->keyBy('id')
            : collect();

        // 1x query untuk semua RefundPembelianItem terkait
        $refundItems = $refundMovementIds->isNotEmpty()
            ? RefundPembelianItem::whereIn('refund_pembelian_id', $refundMovementIds)
                ->where('product_id', $productId)
                ->when($stock, function ($query) use ($stock) {
                    $query->where(function ($q) use ($stock) {
                        $q->where('stock_id', $stock->id)
                            ->orWhere('sku', $stock->sku);
                    });
                })
                ->orderByDesc('id')
                ->get()
                ->groupBy('refund_pembelian_id') // ambil yang 'latest' per refund_pembelian_id nanti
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

            if ($movement->reference_type === RefundPembelian::class) {
                $refundItem = optional($refundItems->get($movement->reference_id))->first();

                if ($refundItem && ! empty($refundItem->alasan)) {
                    $this->appendKeteranganPart($parts, 'Alasan retur: ' . $refundItem->alasan);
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