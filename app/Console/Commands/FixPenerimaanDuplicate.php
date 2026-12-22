<?php

namespace App\Console\Commands;

use App\Models\DeliveryOrderItem;
use App\Models\OwnerStock;
use App\Models\Pembelian;
use App\Models\PickingListItem;
use App\Models\Product;
use App\Models\RefundPembelianItem;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Membersihkan penerimaan PO yang tercatat dobel (PO, produk, dan SKU sama).
 *
 *   php artisan penerimaan:fix-duplicate           (simulasi, tidak mengubah apa pun)
 *   php artisan penerimaan:fix-duplicate --apply   (perbaiki; backup database dulu)
 *   Tambahkan --barcode=KODE untuk membatasi ke satu produk.
 */
class FixPenerimaanDuplicate extends Command
{
    protected $signature = 'penerimaan:fix-duplicate {--apply : Tulis perubahan} {--barcode= : Batasi ke satu barcode produk}';

    protected $description = 'Cari dan bersihkan penerimaan PO yang tercatat dobel';

    public function handle(): int
    {
        $groups = Stock::query()
            ->select('pembelian_id', 'product_id', 'sku')
            ->whereNotNull('pembelian_id')
            ->groupBy('pembelian_id', 'product_id', 'sku')
            ->havingRaw('COUNT(*) > 1')
            ->when($this->option('barcode'), fn ($q, $code) => $q->whereIn(
                'product_id',
                Product::where('code', $code)->pluck('id')
            ))
            ->get();

        $rows = [];
        foreach ($groups as $g) {
            $rows[] = DB::transaction(function () use ($g) {
                $stocks = Stock::where('pembelian_id', $g->pembelian_id)
                    ->where('product_id', $g->product_id)
                    ->where('sku', $g->sku)
                    ->orderBy('id')->lockForUpdate()->get();

                $pattern = '/SKU: ?' . preg_quote((string) $g->sku, '/') . '(?=,|\s|$)/';
                $movements = StockMovement::where('reference_type', Pembelian::class)
                    ->where('reference_id', $g->pembelian_id)
                    ->where('product_id', $g->product_id)
                    ->orderBy('id')->get()
                    ->filter(fn ($m) => preg_match($pattern, (string) $m->notes) === 1)
                    ->values();

                $qty = (float) $stocks->first()->qty;
                $ids = $stocks->pluck('id');

                // Otomatis hanya bila semua batch masih utuh dan movement-nya pas satu per batch.
                $safe = $movements->count() === $stocks->count()
                    && $stocks->every(fn ($s) => (float) $s->qty === $qty && (float) $s->qty_reserved == 0)
                    && $movements->every(fn ($m) => (float) $m->qty_in === $qty
                        && str_starts_with((string) $m->notes, 'Goods receipt'))
                    && ! PickingListItem::whereIn('stock_id', $ids)->exists()
                    && ! DeliveryOrderItem::whereIn('stock_id', $ids)->exists()
                    && ! OwnerStock::whereIn('stock_id', $ids)->exists()
                    && ! RefundPembelianItem::whereIn('stock_id', $ids)->exists()
                    && ! StockAdjustment::whereIn('stock_id', $ids)->exists();

                $product = Product::find($g->product_id);
                $status = $safe ? 'bisa diperbaiki' : 'CEK MANUAL';

                if ($safe && $this->option('apply')) {
                    $stocks->slice(1)->each->delete(); // soft delete
                    StockMovement::whereIn('id', $movements->slice(1)->pluck('id'))->delete();

                    Pembelian::find($g->pembelian_id)?->pembelianProducts()
                        ->where('product_id', $g->product_id)
                        ->update(['qty_diterima' => Stock::where('pembelian_id', $g->pembelian_id)
                            ->where('product_id', $g->product_id)->sum('qty')]);
                    $product?->updateStockValue();
                    $status = 'diperbaiki';
                }

                return [$g->pembelian_id, $product?->code, $product?->name, $g->sku, $stocks->count(), $qty, $status];
            });
        }

        $this->table(['PO', 'Barcode', 'Produk', 'SKU', 'Jml batch', 'Qty', 'Status'], $rows);
        $this->info(count($rows) . ' data dobel ditemukan.');

        return self::SUCCESS;
    }
}
