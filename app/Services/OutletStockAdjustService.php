<?php

namespace App\Services;

use App\Models\OwnerStock;
use App\Support\HargaBeliGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Adjustment stok toko berdasarkan TOTAL per produk (tanpa memilih batch).
 *
 * - Berkurang: batch expired dulu, lalu batch terlama (sama dengan urutan jual kasir).
 * - Bertambah: batch terbaru yang belum expired; kalau tidak ada, dibuat batch baru.
 * - Stok minus ditutup jadi 0; total akhir = angka yang diinput.
 *
 * Pencatatan memakai OutletStockService::adjust() (sama dengan opname),
 * jadi otomatis masuk StockAdjustment + Kartu Stok.
 */
class OutletStockAdjustService
{
    public const NOTE_PREFIX = 'Adjustment stok toko';

    public function __construct(
        protected OutletStockService $stockService,
        protected LatestHpp $latestHpp
    ) {
    }

    /**
     * @return array{before:int,after:int}
     */
    public function adjustTotal(
        int $outletId,
        int $productId,
        int $targetQty,
        int $expectedQty,
        string $reason,
        ?Authenticatable $user = null
    ): array {
        return DB::transaction(function () use ($outletId, $productId, $targetQty, $expectedQty, $reason, $user) {
            $all = OwnerStock::where('owner_id', $outletId)
                ->where('product_id', $productId)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($all->isEmpty()) {
                throw new RuntimeException('Produk ini belum punya stok di toko tersebut.');
            }

            $before = (int) $all->sum('qty');

            // Stok bisa berubah (mis. ada penjualan) selagi popup terbuka.
            if ($before !== $expectedQty) {
                throw new RuntimeException("Stok sudah berubah menjadi {$before}. Tutup popup, lalu cek ulang stok fisiknya.");
            }
            if ($targetQty === $before) {
                return ['before' => $before, 'after' => $before];
            }

            $batches = $all->reject(fn (OwnerStock $b) => $b->isDeficit())->values();
            $plan = self::plan(
                $batches->map(fn (OwnerStock $b) => [
                    'id' => $b->id,
                    'qty' => (int) $b->qty,
                    'expired' => $b->expired_at !== null && $b->expired_at->lt(today()),
                ])->all(),
                $targetQty
            );

            $code = 'ADJ-' . now()->format('ymdHis') . '-' . Str::upper(Str::random(4));
            $notes = self::NOTE_PREFIX . " {$code} - {$reason}";

            if ($plan['new_batch'] > 0) {
                // HPP turunan dari HPP terbaru, bukan input harga baru (HargaBeliGuard).
                $hpp = $this->latestHpp->forProduct($outletId, $productId);
                $new = HargaBeliGuard::allow('turunan', fn () => OwnerStock::create([
                    'owner_id' => $outletId,
                    'product_id' => $productId,
                    'qty' => 0,
                    'sku' => $code,
                    'batch_number' => $code,
                    'hpp' => $hpp,
                    'source_type' => 'adjustment',
                    'created_by' => $user?->getAuthIdentifier(),
                ]));
                $batches->push($new);
                $all->push($new);
                $plan['targets'][$new->id] = $plan['new_batch'];
            }

            // Batch minus ditutup: angka input adalah hasil hitung fisik final.
            foreach ($all as $batch) {
                $target = $batch->isDeficit() ? 0 : $plan['targets'][$batch->id];
                $this->stockService->adjust($batch, (float) $target, today()->toDateString(), $reason, $user, $notes);
            }

            return ['before' => $before, 'after' => $targetQty];
        });
    }

    /**
     * Hitung qty akhir tiap batch. Batch harus urut dari terlama ke terbaru.
     *
     * @param  array<int,array{id:int,qty:int,expired:bool}>  $batches
     * @return array{targets:array<int,int>,new_batch:int}
     */
    public static function plan(array $batches, int $targetQty): array
    {
        $targets = [];
        foreach ($batches as $batch) {
            $targets[$batch['id']] = max(0, $batch['qty']);
        }

        $delta = $targetQty - array_sum($targets);
        $newBatch = 0;

        if ($delta < 0) {
            $remaining = -$delta;
            $expired = array_filter($batches, fn ($b) => $b['expired']);
            $fresh = array_filter($batches, fn ($b) => ! $b['expired']);

            foreach (array_merge($expired, $fresh) as $batch) {
                $take = min($remaining, $targets[$batch['id']]);
                $targets[$batch['id']] -= $take;
                $remaining -= $take;
            }
        } elseif ($delta > 0) {
            $fresh = array_values(array_filter($batches, fn ($b) => ! $b['expired']));

            if ($fresh) {
                $targets[$fresh[count($fresh) - 1]['id']] += $delta;
            } else {
                $newBatch = $delta;
            }
        }

        return ['targets' => $targets, 'new_batch' => $newBatch];
    }
}
