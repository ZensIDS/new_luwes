<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray($request)
    {
        // Sort stocks by status and serial_number
        $sortedStocks = $this->relationLoaded('stocks')
            ? $this->stocks->sortBy('status')->sortBy('serial_number')
            : collect();
        $loadedOwnerStocks = $this->relationLoaded('ownerStocks') ? $this->ownerStocks : collect();
        $ownerStocks = $loadedOwnerStocks->where('qty', '>', 0)->values();
        // Saldo batch MINUS (negatif, hanya dimuat untuk daftar kasir). Dijumlahkan ke stok sistem
        // supaya produk yang sedang minus tampil negatif; HPP dan daftar batch tetap hanya batch positif.
        $deficitQty = (int) $loadedOwnerStocks->where('qty', '<', 0)->sum('qty');
        $systemStock = (int) $ownerStocks->sum('qty') + $deficitQty;
        // The relation being loaded is the context signal. An outlet with zero
        // stock must return zero, not fall back to warehouse stock.
        $isOutletContext = $this->relationLoaded('ownerStocks');
        // Konteks gudang: pakai stock_qty dari withSum() bila ada, agar tidak 1 query SUM per baris.
        $warehouseStock = fn () => array_key_exists('stock_qty', $this->resource->getAttributes())
            ? (int) $this->stock_qty
            : $this->total_stock;
        $priceRule = $this->relationLoaded('outletPrices') ? $this->outletPrices->first() : null;
        $displayPrice = $this->harga_jual;
        if ($isOutletContext && $ownerStocks->first()) {
            $displayPrice = app(\App\Services\PriceCalculator::class)
                ->calculateItem(app(\App\Services\LatestHpp::class)->fromLoaded($ownerStocks, $this->harga_beli), $priceRule, $this->resource)['price'];
        } elseif ($isOutletContext && $request->filled('outlet_id')) {
            // Produk stok 0 di outlet (boleh dijual jadi stok minus): harga dihitung sama seperti di keranjang.
            $displayPrice = app(\App\Services\PriceCalculator::class)
                ->calculateItem(app(\App\Services\LatestHpp::class)->forProduct((int) $request->input('outlet_id'), (int) $this->id), $priceRule, $this->resource)['price'];
        }

        if ($request->boolean('compact')) {
            return [
                'id' => $this->id,
                'name' => $this->name,
                'barcode' => $this->code,
                'code' => $this->code,
                'harga_jual' => $displayPrice,
                'price_set' => ! $isOutletContext || $priceRule !== null,
                'is_serialized' => $this->is_serialized,
                'total_stock' => $isOutletContext ? $systemStock : $warehouseStock(),
                'outlet_stock' => $isOutletContext ? $systemStock : null,
            ];
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'barcode' => $this->code,
            'desc' => $this->desc,
            'image' => $this->pic,
            'code' => $this->code,
            'brand' => $this->brand,
            'model' => $this->model,
            'harga_jual' => $displayPrice,
            'image_url' => asset($this->pic),
            'is_serialized' => $this->is_serialized,
            'total_stock' => $isOutletContext ? $systemStock : $warehouseStock(),
            'outlet_stock' => $isOutletContext ? $systemStock : null,
            'price_rule' => ($priceRule = $priceRule ? app(\App\Services\PricePromoOverlay::class)->apply($priceRule) : null) ? [
                'disc_brand_type' => $priceRule->disc_brand_type,
                'disc_brand_value' => $priceRule->disc_brand_value,
                'pajak_type' => $priceRule->pajak_type,
                'pajak_value' => $priceRule->pajak_value,
                'disc_tambahan_type' => $priceRule->disc_tambahan_type,
                'disc_tambahan_value' => $priceRule->disc_tambahan_value,
                'disc_tambahan_2_type' => $priceRule->disc_tambahan_2_type,
                'disc_tambahan_2_value' => $priceRule->disc_tambahan_2_value,
                'disc_tambahan_3_type' => $priceRule->disc_tambahan_3_type,
                'disc_tambahan_3_value' => $priceRule->disc_tambahan_3_value,
                'disc_tambahan_4_type' => $priceRule->disc_tambahan_4_type,
                'disc_tambahan_4_value' => $priceRule->disc_tambahan_4_value,
                'margin_type' => $priceRule->margin_type,
                'margin_value' => $priceRule->margin_value,
                'disc_toko_type' => $priceRule->disc_toko_type,
                'disc_toko_value' => $priceRule->disc_toko_value,
                'outlet_adjustment_type' => $priceRule->outlet_adjustment_type,
                'outlet_adjustment_value' => $priceRule->outlet_adjustment_value,
            ] : null,
            'owner_stocks' => $ownerStocks->map(fn ($ownerStock) => [
                'id' => $ownerStock->id,
                'qty' => $ownerStock->qty,
                'available' => $ownerStock->qty > 0,
                'hpp' => $ownerStock->hpp,
                'batch_number' => $ownerStock->batch_number,
                'expired_at' => optional($ownerStock->expired_at)->toDateString(),
                'serial_number' => $ownerStock->stock?->serial_number,
            ])->values(),
            'stocks' => $sortedStocks->map(fn ($stock) => [
                'id' => $stock->id,
                'status' => $stock->status,
                'serial_number' => $stock->serial_number,
                'qty' => $stock->qty,
                'expired_at' => optional($stock->expired_at)->toDateString(),
                'available' => $stock->qty > 0,
            ])->values(), // values() to reset keys after sorting
        ];
    }
}