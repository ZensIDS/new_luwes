<?php

namespace App\Services;

use App\Models\OwnerStock;

/**
 * HPP untuk stock opname gudang, diambil dari stok TOKO.
 * Urutan: batch toko terbaru yang masih tersedia -> batch toko terbaru apa pun
 * -> harga beli batch gudang -> harga beli produk. Hanya untuk tampilan; tidak mengubah data.
 */
class OpnameHpp
{
    /** @return array<int,float> product_id => HPP toko (hanya yang ada nilainya) */
    public function fromStore(iterable $productIds): array
    {
        $result = [];
        foreach (collect($productIds)->filter()->unique()->values()->chunk(1000) as $ids) {
            $rows = OwnerStock::whereIn('product_id', $ids->all())
                ->notDeficit()
                ->where('hpp', '>', 0)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->get(['id', 'product_id', 'hpp', 'qty', 'expired_at']);

            foreach ($rows->groupBy('product_id') as $productId => $batches) {
                $available = $batches->first(fn ($b) => (float) $b->qty > 0
                    && (! $b->expired_at || \Illuminate\Support\Carbon::parse($b->expired_at)->gte(today())));
                $result[$productId] = (float) ($available ?? $batches->first())->hpp;
            }
        }

        return $result;
    }

    public function resolve(array $store, int $productId, $batchPrice, $productPrice): float
    {
        return (float) ($store[$productId] ?? 0) ?: (float) $batchPrice ?: (float) $productPrice;
    }
}
