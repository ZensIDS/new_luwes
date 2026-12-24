<?php

namespace App\Services;

use App\Models\OutletPrice;
use App\Models\OutletPricePromo;
use Illuminate\Support\Facades\Schema;

/**
 * Menimpakan diskon berjangka ke aturan permanen (di memori saja, tidak disimpan).
 * Dipakai oleh PriceCalculator, sehingga kasir, cek harga, dan label memakai hitungan yang sama.
 */
class PricePromoOverlay
{
    /** Waktu harga (Y-m-d H:i:s). Null = sekarang. Diisi saat mencetak label untuk promo yang belum mulai. */
    private ?string $asOf = null;

    private array $cache = [];

    private ?bool $ready = null;

    public function useDate(?string $date): void
    {
        $this->asOf = $date;
    }

    public function find(int $outletId, int $productId): ?OutletPricePromo
    {
        // Aman bila file sudah dipasang tetapi migrate belum dijalankan.
        $this->ready ??= Schema::hasTable('outlet_price_promos');
        if (! $this->ready) {
            return null;
        }

        $moment = $this->asOf ? \Illuminate\Support\Carbon::parse($this->asOf) : now();
        $date = $moment->toDateString();
        $this->cache["{$outletId}|{$date}"] ??= OutletPricePromo::where('outlet_id', $outletId)
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        // Satu produk bisa punya beberapa periode jam pada hari yang sama.
        return $this->cache["{$outletId}|{$date}"]->get($productId)?->first(fn ($p) => $p->isRunningAt($moment));
    }

    public function apply(OutletPrice $rule): OutletPrice
    {
        if (! $rule->exists || ! $rule->outlet_id || ! $rule->product_id) {
            return $rule;
        }

        $promo = $this->find((int) $rule->outlet_id, (int) $rule->product_id);
        if (! $promo) {
            return $rule;
        }

        $copy = clone $rule;
        foreach (array_keys(OutletPricePromo::DISCOUNTS) as $key) {
            if ($promo->{"{$key}_value"} !== null) {
                $copy->setAttribute("{$key}_type", $promo->{"{$key}_type"});
                $copy->setAttribute("{$key}_value", $promo->{"{$key}_value"});
            }
        }

        return $copy;
    }
}
