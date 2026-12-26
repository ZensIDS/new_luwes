<?php

namespace App\Services;

use App\Models\OutletPrice;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Diskon Toko massal untuk Master Harga Jual.
 *
 * Alat bantu saja: hanya menulis disc_toko_type dan disc_toko_value pada aturan harga yang SUDAH ADA
 * di satu outlet. Tidak membuat aturan baru, tidak menyentuh HPP/pajak/margin/komponen lain, dan
 * tidak mengubah PriceCalculator, POS, label, atau form aturan harga.
 *
 * Cakupan:
 *  - all    : semua aturan harga di outlet
 *  - folder2: awalan 2 kata nama produk (mis. "THE FACE" dan "THE ORIGINOTE" terpisah)
 *  - folder : awalan nama produk (kata pertama nama, sama dengan folder di Master Harga Jual)
 *  - brand  : kolom brand di data produk (tidak peka huruf besar/kecil dan spasi)
 */
class OutletPriceStoreDiscountBulk
{
    public const SCOPES = ['all', 'folder2', 'folder', 'brand'];

    private const MISSING_LIST_LIMIT = 200;

    public function __construct(
        private readonly PriceFolderIndex $folders,
        private readonly LatestHpp $latestHpp,
        private readonly PriceCalculator $calculator
    ) {
    }

    /** Pilihan untuk popup: folder (awalan nama) dan brand beserta jumlah aturan harga di outlet. */
    public function options(int $outletId): array
    {
        $folders = collect($this->folders->folders($outletId))
            ->reject(fn (array $folder) => $folder['key'] === PriceFolderIndex::OTHER)
            ->map(fn (array $folder) => ['value' => $folder['key'], 'label' => $folder['label'], 'total' => $folder['total']])
            ->values()
            ->all();

        $brands = OutletPrice::query()
            ->join('products', 'products.id', '=', 'outlet_prices.product_id')
            ->where('outlet_prices.outlet_id', $outletId)
            ->whereNull('products.deleted_at')
            ->whereRaw("TRIM(COALESCE(products.brand, '')) <> ''")
            ->selectRaw('LOWER(TRIM(products.brand)) as brand_key, MIN(TRIM(products.brand)) as brand_label, COUNT(*) as total')
            ->groupBy('brand_key')
            ->orderBy('brand_label')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['value' => $row->brand_key, 'label' => $row->brand_label, 'total' => (int) $row->total])
            ->values()
            ->all();

        return ['folders2' => $this->twoWordOptions($outletId), 'folders' => $folders, 'brands' => $brands];
    }

    /** Pilihan awalan 2 kata. Nama yang hanya satu kata tetap muncul sebagai satu kata. */
    private function twoWordOptions(int $outletId): array
    {
        return OutletPrice::query()
            ->join('products', 'products.id', '=', 'outlet_prices.product_id')
            ->where('outlet_prices.outlet_id', $outletId)
            ->whereNull('products.deleted_at')
            // Sama seperti folder 1 kata: nama yang diawali angka/simbol tidak ditawarkan.
            ->whereRaw("LEFT(TRIM(products.name), 1) REGEXP '^[A-Za-z]'")
            ->selectRaw($this->twoWordKeySql() . ' as prefix_key, COUNT(*) as total')
            ->groupBy('prefix_key')
            ->orderBy('prefix_key')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['value' => $row->prefix_key, 'label' => $row->prefix_key, 'total' => (int) $row->total])
            ->values()
            ->all();
    }

    /** Dua kata pertama nama produk; spasi ganda dirapatkan dulu supaya tidak dihitung sebagai kata. */
    private function twoWordKeySql(): string
    {
        return "UPPER(SUBSTRING_INDEX(REPLACE(REPLACE(TRIM(products.name), '  ', ' '), '  ', ' '), ' ', 2))";
    }

    /** Aturan harga outlet yang cocok dengan cakupan (aturan yang sudah dihapus / produk terhapus tidak ikut). */
    public function matchingRules(int $outletId, string $scope, ?string $value): Builder
    {
        $query = OutletPrice::query()
            ->select('outlet_prices.*')
            ->join('products', 'products.id', '=', 'outlet_prices.product_id')
            ->where('outlet_prices.outlet_id', $outletId)
            ->whereNull('products.deleted_at');

        $this->constrainProducts($query, $scope, $value);

        return $query;
    }

    /**
     * Pratinjau: tidak menulis apa pun.
     *
     * @return array<string,mixed>
     */
    public function preview(int $outletId, string $scope, ?string $value, string $type, float $discount, bool $overwrite): array
    {
        $stats = $this->walk($outletId, $scope, $value, $type, $discount, $overwrite, apply: false);
        $missing = $this->productsWithoutRule($outletId, $scope, $value);

        return [
            'matched' => $stats['matched'],
            'to_update' => $stats['updated'],
            'same' => $stats['same'],
            'skipped_filled' => $stats['skipped_filled'],
            'exceeds' => $stats['exceeds'],
            'overwritten' => $stats['overwritten'],
            // Semua baris yang akan diubah; popup menampilkan sebagian, CSV pratinjau berisi seluruhnya.
            'rows' => $stats['rows'],
            'missing_total' => $missing['total'],
            'missing' => $missing['items'],
        ];
    }

    /**
     * Terapkan dalam satu transaksi: gagal di tengah = tidak ada yang berubah.
     *
     * @return array<string,mixed>
     */
    public function apply(int $outletId, string $scope, ?string $value, string $type, float $discount, bool $overwrite): array
    {
        $stats = DB::transaction(fn () => $this->walk($outletId, $scope, $value, $type, $discount, $overwrite, apply: true));
        $missing = $this->productsWithoutRule($outletId, $scope, $value);

        return [
            'matched' => $stats['matched'],
            'updated' => $stats['updated'],
            'same' => $stats['same'],
            'skipped_filled' => $stats['skipped_filled'],
            'exceeds' => $stats['exceeds'],
            'changes' => $stats['changes'],
            'missing_total' => $missing['total'],
            'missing' => $missing['items'],
        ];
    }

    /** @return array<string,mixed> */
    private function walk(int $outletId, string $scope, ?string $value, string $type, float $discount, bool $overwrite, bool $apply): array
    {
        $stats = ['matched' => 0, 'updated' => 0, 'same' => 0, 'skipped_filled' => 0, 'exceeds' => 0, 'overwritten' => 0, 'rows' => [], 'changes' => []];

        $query = $this->matchingRules($outletId, $scope, $value);
        if ($apply) {
            $query->lockForUpdate();
        }

        $query->with('product')
            ->chunkById(300, function ($rules) use (&$stats, $outletId, $type, $discount, $overwrite, $apply) {
                $hpp = $this->latestHpp->forProducts($outletId, $rules->pluck('product_id'));

                foreach ($rules as $rule) {
                    $stats['matched']++;

                    $oldType = (string) ($rule->disc_toko_type ?: 'nominal');
                    $oldValue = (float) ($rule->disc_toko_value ?? 0);

                    if (! $overwrite && $oldValue > 0) {
                        $stats['skipped_filled']++;
                        continue;
                    }

                    if ($oldValue > 0 && $oldType === $type && abs($oldValue - $discount) < 0.005) {
                        $stats['same']++;
                        continue;
                    }

                    $productHpp = (float) ($hpp[$rule->product_id] ?? 0);
                    $before = $this->calculator->calculateItem($productHpp, $rule, $rule->product);

                    $after = clone $rule;
                    $after->disc_toko_type = $type;
                    $after->disc_toko_value = $discount;
                    $afterCalc = $this->calculator->calculateItem($productHpp, $after, $rule->product);

                    // Diskon nominal yang lebih besar dari Harga Aktif membuat harga jadi 0 (dipotong di kalkulator).
                    if ($type === 'nominal' && $discount > (float) $before['harga_aktif']) {
                        $stats['exceeds']++;
                    }

                    $stats['updated']++;
                    if ($oldValue > 0) {
                        $stats['overwritten']++;
                    }

                    if (! $apply) {
                        $stats['rows'][] = [
                            'code' => $rule->product?->code,
                            'name' => $rule->product?->name,
                            'old_discount' => $this->label($oldType, $oldValue),
                            'new_discount' => $this->label($type, $discount),
                            'old_price' => (float) $before['price'],
                            'new_price' => (float) $afterCalc['price'],
                        ];
                        continue;
                    }

                    $stats['changes'][] = [
                        'code' => $rule->product?->code,
                        'name' => $rule->product?->name,
                        'old_type' => $oldType,
                        'old_value' => $oldValue,
                        'new_type' => $type,
                        'new_value' => $discount,
                    ];

                    // Sama seperti simpan lewat form: updated_at ikut diperbarui.
                    $rule->disc_toko_type = $type;
                    $rule->disc_toko_value = $discount;
                    $rule->setUpdatedAt(now());
                    $rule->save();
                }
            }, 'outlet_prices.id', 'id');

        return $stats;
    }

    /**
     * Produk yang cocok dengan cakupan tetapi belum punya aturan harga di outlet ini (dilewati).
     * Untuk cakupan "all" tidak dihitung (isinya seluruh katalog).
     *
     * @return array{total:int,items:array<int,array{code:?string,name:string}>}
     */
    private function productsWithoutRule(int $outletId, string $scope, ?string $value): array
    {
        if ($scope === 'all') {
            return ['total' => 0, 'items' => []];
        }

        $query = Product::query()
            ->whereNotExists(function ($sub) use ($outletId) {
                $sub->select(DB::raw(1))
                    ->from('outlet_prices')
                    ->whereColumn('outlet_prices.product_id', 'products.id')
                    ->where('outlet_prices.outlet_id', $outletId)
                    ->whereNull('outlet_prices.deleted_at');
            });

        $this->constrainProducts($query, $scope, $value);

        $total = (clone $query)->count();
        $items = $query->orderBy('name')
            ->limit(self::MISSING_LIST_LIMIT)
            ->get(['code', 'name'])
            ->map(fn (Product $product) => ['code' => $product->code, 'name' => $product->name])
            ->all();

        return ['total' => $total, 'items' => $items];
    }

    /** Batasi query yang memakai tabel `products` ke cakupan folder / brand. */
    private function constrainProducts($query, string $scope, ?string $value): void
    {
        if ($scope === 'folder2') {
            $query->whereRaw($this->twoWordKeySql() . ' = ?', [PriceFolderIndex::normalize((string) $value)]);
        } elseif ($scope === 'folder') {
            $query->whereRaw('(' . PriceFolderIndex::keySql() . ') = ?', [PriceFolderIndex::normalize((string) $value)]);
        } elseif ($scope === 'brand') {
            $query->whereRaw('LOWER(TRIM(products.brand)) = ?', [mb_strtolower(trim((string) $value), 'UTF-8')]);
        }
    }

    private function label(string $type, float $value): string
    {
        $number = rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');

        return $type === 'percentage' ? $number . '%' : 'Rp' . $number;
    }
}