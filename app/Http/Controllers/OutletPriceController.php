<?php

namespace App\Http\Controllers;

use App\Http\Requests\OutletPriceRequest;
use App\Http\Requests\NewProductFromPriceRequest;
use App\Http\Requests\UpdateProductFromPriceRequest;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletPrice;
use App\Models\OwnerStock;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\LatestHpp;
use App\Services\OtherIncomeService;
use App\Services\PriceCalculator;
use App\Services\PriceFolderIndex;
use App\Support\HargaBeliGuard;
use App\Support\OutletAccess;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

class OutletPriceController extends Controller
{
    private const HPP_LOG_NAME = 'OutletPriceHpp';

    /** Session key: outlet terakhir yang dibuka di halaman Master Harga Jual. */
    private const LAST_OUTLET_SESSION = 'outlet_prices.last_outlet_id';

    /** Session key: kata pencarian terakhir di outlet tersebut. */
    private const LAST_SEARCH_SESSION = 'outlet_prices.last_search';

    /**
     * Session key: tampilan terakhir yang dibuka di outlet tersebut
     * (['folder' => string, 'all' => bool, 'latest' => bool, 'page' => int]).
     * Dipakai untuk kembali ke halaman yang sama setelah edit aturan harga.
     */
    private const LAST_VIEW_SESSION = 'outlet_prices.last_view';

    /** Kolom diskon di outlet_prices: Disc Reg, Disc 1-4, Disc Toko (dasar filter "dengan / tanpa diskon"). */
    private const DISCOUNT_COLUMNS = [
        'disc_brand_value',
        'disc_tambahan_value',
        'disc_tambahan_2_value',
        'disc_tambahan_3_value',
        'disc_tambahan_4_value',
        'disc_toko_value',
    ];

    /**
     * Pilihan filter Diskon (?promo=) => kolom yang salah satunya harus > 0.
     * Pilihan lain: '' (semua, tanpa filter) dan 'tanpa' (semua kolom diskon kosong).
     */
    private const PROMO_COLUMNS = [
        'diskon' => self::DISCOUNT_COLUMNS,
        'disc_reg' => ['disc_brand_value'],
        'disc_12' => ['disc_tambahan_value', 'disc_tambahan_2_value'],
        'disc_toko' => ['disc_toko_value'],
    ];

    /**
     * Kolom yang bisa di-sort dari header tabel: kunci URL (?sort=) => [kolom nilai, kolom tipe].
     * Kolom komponen di-sort lewat SQL; 'hpp' dan 'harga_jual' dihitung di PHP (lihat computedSortPage()).
     */
    private const SQL_SORTS = [
        'pajak' => ['pajak_value', 'pajak_type'],
        'disc_reg' => ['disc_brand_value', 'disc_brand_type'],
        'disc1' => ['disc_tambahan_value', 'disc_tambahan_type'],
        'disc2' => ['disc_tambahan_2_value', 'disc_tambahan_2_type'],
        'disc_toko' => ['disc_toko_value', 'disc_toko_type'],
        'margin' => ['margin_value', 'margin_type'],
        'penyesuaian' => ['outlet_adjustment_value', 'outlet_adjustment_type'],
    ];

    private const COMPUTED_SORTS = ['hpp', 'harga_jual'];

    /**
     * Penyesuaian Harga Outlet (nominal, Rp) yang otomatis terisi di form saat outlet tertentu dipilih.
     * Format: [outlet_id => nominal].
     */
    private const OUTLET_ADJUSTMENT_DEFAULTS = [
        2 => 100,
    ];

    /**
     * Outlet yang dipakai di index: pilihan di URL, kalau kosong pakai outlet terakhir yang dibuka
     * (disimpan di session), baru fallback ke outlet milik user. Hasilnya diingat lagi.
     */
    private function resolveOutletId(Request $request): ?int
    {
        if (! $request->filled('outlet_id') && ! $this->isOutletRestricted($request)) {
            $lastId = $this->lastOutletId();
            if ($lastId) {
                $request->merge(['outlet_id' => $lastId]);
            }
        }

        $outletId = OutletAccess::id($request, false);

        if ($outletId) {
            session([self::LAST_OUTLET_SESSION => $outletId]);
        }

        return $outletId;
    }

    /**
     * Parameter URL index setelah create/update/hapus: outlet yang dikerjakan + pencarian terakhir
     * (hanya jika pencarian itu memang di outlet yang sama).
     */
    private function indexParams(?int $outletId, bool $withPage = true): array
    {
        $params = array_filter(['outlet_id' => $outletId]);
        $search = (string) session(self::LAST_SEARCH_SESSION, '');

        if ($outletId && (int) session(self::LAST_OUTLET_SESSION, 0) === (int) $outletId) {
            $view = (array) session(self::LAST_VIEW_SESSION, []);

            if ($search !== '') {
                $params['search'] = $search;
            } else {
                // Tanpa pencarian: kembali ke folder / "Semua Barang" / "Terakhir Ditambahkan" yang tadi dibuka.
                if (! empty($view['folder'])) {
                    $params['folder'] = $view['folder'];
                } elseif (! empty($view['all'])) {
                    $params['all'] = 1;
                } elseif (! empty($view['latest'])) {
                    $params['latest'] = 1;
                }
            }

            // Filter diskon yang tadi aktif ikut kembali (berlaku untuk folder, semua, terakhir, dan pencarian).
            if (self::isPromoFilter($view['promo'] ?? '')) {
                $params['promo'] = $view['promo'];
            }

            // Urutan kolom (klik header) yang tadi aktif ikut kembali.
            if (! empty($view['sort'])) {
                $params['sort'] = $view['sort'];
                $params['dir'] = ($view['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
            }

            // Halaman (pagination) terakhir yang dibuka; tidak dipakai setelah hapus karena halamannya bisa hilang.
            if ($withPage && (int) ($view['page'] ?? 1) > 1) {
                $params['page'] = (int) $view['page'];
            }
        }

        return $params;
    }

    /** Parameter index setelah membuat aturan harga BARU: folder "Terakhir Ditambahkan". */
    private function latestParams(?int $outletId): array
    {
        return array_filter(['outlet_id' => $outletId]) + ['latest' => 1];
    }

    /**
     * Parameter index setelah aturan harga BARU dibuat: kembali ke folder atau pencarian yang tadi dibuka
     * (halaman 1). Selain itu (kartu folder, "Semua Barang" A-Z, outlet lain) -> "Terakhir Ditambahkan".
     */
    private function returnParamsAfterCreate(?int $outletId): array
    {
        $params = $this->indexParams($outletId, false);
        // Aturan baru bisa saja tidak cocok dengan filter diskon yang aktif, jadi filter dilepas.
        unset($params['promo']);

        return (isset($params['folder']) || isset($params['search']))
            ? $params
            : $this->latestParams($outletId);
    }

    /** Nilai ?promo= yang sah (selain kosong = semua). */
    private static function isPromoFilter(mixed $value): bool
    {
        return $value === 'tanpa' || (is_string($value) && isset(self::PROMO_COLUMNS[$value]));
    }

    private function lastOutletId(): ?int
    {
        $lastId = (int) session(self::LAST_OUTLET_SESSION, 0);

        return $lastId && Outlet::whereKey($lastId)->exists() ? $lastId : null;
    }

    private function isOutletRestricted(Request $request): bool
    {
        return $request->user() && in_array($request->user()->role, ['staff-outlet', 'kasir'], true);
    }

    public function index(Request $request, PriceCalculator $calculator, PriceFolderIndex $folderIndex)
    {
        $this->ensureManagementAccess();
        // Buka tanpa parameter (misal dari menu) = outlet terakhir tetap dipakai, pencarian mulai kosong.
        // Pencarian hanya dibawa lewat redirect setelah simpan/edit/hapus (lihat indexParams()).
        $outletId = $this->resolveOutletId($request);

        $search = trim((string) $request->input('search', ''));
        session([self::LAST_SEARCH_SESSION => $search]);

        // Tampilan: kartu folder (awal) atau daftar produk. Pencarian selalu mencari di SEMUA produk
        // outlet, jadi folder diabaikan saat ada kata pencarian.
        $folderParam = PriceFolderIndex::normalize((string) $request->query('folder', ''));
        $activeFolder = ($search === '' && $folderParam !== '') ? $folderParam : null;
        $showAll = $search === '' && $activeFolder === null && $request->boolean('all');
        // Folder khusus "Terakhir Ditambahkan": semua barang, urut dari aturan harga yang paling baru dibuat.
        $showLatest = $search === '' && $activeFolder === null && ! $showAll && $request->boolean('latest');
        // Filter diskon: '' = semua, 'diskon' = punya diskon, 'tanpa' = tanpa diskon (nilai lain dianggap semua).
        // Pencarian baru yang dikirim tanpa parameter promo (mis. dari kotak cari di atas) tidak boleh mereset filter diskon:
        // pakai filter terakhir di outlet yang sama. "Semua" yang dipilih eksplisit mengirim promo kosong, jadi tetap bisa mereset.
        $lastView = (array) session(self::LAST_VIEW_SESSION, []);
        $promo = $request->query('promo');
        if ($promo === null && $search !== '' && (int) ($lastView['outlet_id'] ?? 0) === (int) $outletId) {
            $promo = $lastView['promo'] ?? '';
        }
        $promo = self::isPromoFilter($promo) ? $promo : '';
        // Urutan kolom dari klik header: ?sort=<kunci>&dir=asc|desc (kunci di luar daftar diabaikan).
        $sort = (string) $request->query('sort', '');
        $sort = (array_key_exists($sort, self::SQL_SORTS) || in_array($sort, self::COMPUTED_SORTS, true)) ? $sort : '';
        $sortDir = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $mode = ! $outletId ? 'none' : (($search !== '' || $activeFolder !== null || $showAll || $showLatest) ? 'products' : 'folders');

        if ($outletId) {
            session([self::LAST_VIEW_SESSION => [
                'outlet_id' => $outletId,
                'folder' => $activeFolder ?? '',
                'all' => $showAll,
                'latest' => $showLatest,
                'promo' => $mode === 'products' ? $promo : '',
                'sort' => $mode === 'products' ? $sort : '',
                'dir' => $sortDir,
                'page' => $mode === 'products' ? max(1, (int) $request->query('page', 1)) : 1,
            ]]);
        }

        // Daftar folder (dari cache) dipakai kartu folder dan pilihan folder di popup Print.
        $folders = $outletId ? $folderIndex->folders($outletId) : [];
        $totalAll = $folderIndex->totalOf($folders);

        $prices = $mode === 'products'
            ? $this->pricePage($outletId, $search, $activeFolder, $showLatest, $promo, $sort, $sortDir)
            : new LengthAwarePaginator([], 0, 25);

        if ($outletId) {
            $latestHpp = app(LatestHpp::class)->forProducts($outletId, $prices->getCollection()->pluck('product_id'));

            // Stok terkini outlet ini per produk (SUM owner_stocks.qty), 1 query untuk satu halaman.
            $outletStocks = OwnerStock::where('owner_id', $outletId)
                ->whereIn('product_id', $prices->getCollection()->pluck('product_id'))
                ->selectRaw('product_id, SUM(qty) as total_qty')
                ->groupBy('product_id')
                ->pluck('total_qty', 'product_id');

            // Supplier terkait per produk (PO terakhir, atau relasi supplier terakhir bila belum ada PO).
            $supplierNames = $this->relatedSupplierNames($prices->getCollection()->pluck('product_id')->unique()->values()->all());

            $prices->getCollection()->each(function (OutletPrice $price) use ($calculator, $latestHpp, $outletStocks, $supplierNames) {
                $product = $price->product;

                $price->setAttribute('category_name', $product?->category?->name);
                $price->setAttribute('supplier_name', $supplierNames[$price->product_id] ?? null);

                $price->setAttribute('print_hpp', (float) ($latestHpp[$price->product_id] ?? 0));
                $price->setAttribute('outlet_stock_qty', (int) ($outletStocks[$price->product_id] ?? 0));
                $calculated = $calculator->calculateItem(
                    (float) ($latestHpp[$price->product_id] ?? 0),
                    $price,
                    $product
                );

                $price->setAttribute('print_price_hpp_after_tax', $calculated['hpp_setelah_pajak']);
                $plain = $calculator->calculateWithoutDiscount((float) ($latestHpp[$price->product_id] ?? 0), $price, $product);
                $price->setAttribute('print_price_margin', max(0, $plain['price'] - $plain['hpp_setelah_pajak']));
                // Harga coret = harga jual tanpa diskon (sama dengan yang dipakai label harga).
                $price->setAttribute('print_price_strike', $plain['price']);
                $price->setAttribute('print_price_net', $calculated['price']);
            });
        }

        return view('outlet-prices.index', [
            'prices' => $prices,
            'outlets' => OutletAccess::outlets(),
            'selectedOutletId' => $outletId,
            'mode' => $mode,
            'folders' => $folders,
            'totalAll' => $totalAll,
            'activeFolder' => $activeFolder,
            'showAll' => $showAll,
            'showLatest' => $showLatest,
            'searchTerm' => $search,
            'promoFilter' => $promo,
            'sortKey' => $sort,
            'sortDir' => $sortDir,
            'categories' => $mode === 'products' ? Category::orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    /**
     * Nama supplier terkait per produk untuk satu halaman (2 query + 1 untuk nama, tanpa N+1).
     *
     * Aturan:
     *  1. Kalau produk sudah pernah masuk PO: supplier dari PO terbaru yang memuat produk itu.
     *  2. Kalau belum pernah ada PO: supplier yang paling akhir dikaitkan ke produk (product_supplier).
     *
     * @param  array<int,int>  $productIds
     * @return array<int,string>  product_id => nama supplier
     */
    private function relatedSupplierNames(array $productIds): array
    {
        if (! $productIds) {
            return [];
        }

        $supplierIds = [];

        // 1. PO terakhir (urut dari yang terbaru, ambil kemunculan pertama per produk).
        $poRows = DB::table('pembelian_products as pp')
            ->join('pembelians as po', 'po.id', '=', 'pp.pembelian_id')
            ->whereIn('pp.product_id', $productIds)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('pembelian_products', 'deleted_at'), fn ($q) => $q->whereNull('pp.deleted_at'))
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('pembelians', 'deleted_at'), fn ($q) => $q->whereNull('po.deleted_at'))
            ->whereNotNull('po.supplier_id')
            ->orderByDesc('po.created_at')
            ->orderByDesc('po.id')
            ->get(['pp.product_id', 'po.supplier_id']);

        foreach ($poRows as $row) {
            $supplierIds[$row->product_id] ??= (int) $row->supplier_id;
        }

        // 2. Belum ada PO: supplier yang paling akhir dikaitkan.
        $missing = array_values(array_diff($productIds, array_keys($supplierIds)));
        if ($missing) {
            $linkRows = DB::table('product_supplier')
                ->whereIn('product_id', $missing)
                ->orderByDesc('id') // relasi dibuat tanpa timestamps (withTimestamps), jadi id terbesar = paling akhir dikaitkan
                ->get(['product_id', 'supplier_id']);

            foreach ($linkRows as $row) {
                $supplierIds[$row->product_id] ??= (int) $row->supplier_id;
            }
        }

        if (! $supplierIds) {
            return [];
        }

        $names = Supplier::withTrashed()
            ->whereIn('id', array_unique($supplierIds))
            ->pluck('name', 'id');

        $result = [];
        foreach ($supplierIds as $productId => $supplierId) {
            if (isset($names[$supplierId])) {
                $result[$productId] = $names[$supplierId];
            }
        }

        return $result;
    }

    /**
     * Satu halaman master harga (25 baris) untuk satu outlet, tanpa perlu index tambahan.
     *
     * "Deferred join": query pengurutan HANYA mengambil kolom id (sort kecil, tidak membebani memori
     * walau satu outlet punya puluhan ribu aturan harga); baris lengkap + relasi baru dimuat untuk
     * 25 id di halaman ini. Search berbasis AWALAN (LIKE 'kata%') lewat subquery IN.
     * Urutan: lihat komentar di orderBy di bawah (default A-Z nama produk, termasuk saat folder / pencarian).
     */
    private function pricePage(int $outletId, string $search, ?string $folder = null, bool $latest = false, string $promo = '', string $sort = '', string $sortDir = 'asc'): LengthAwarePaginator
    {
        $sortDir = $sortDir === 'desc' ? 'desc' : 'asc';

        if (in_array($sort, self::COMPUTED_SORTS, true)) {
            $page = $this->computedSortPage($outletId, $search, $folder, $promo, $sort, $sortDir);
        } else {
            $query = $this->filteredPriceQuery($outletId, $search, $folder, $promo)->select('outlet_prices.id');

            if (isset(self::SQL_SORTS[$sort])) {
                // Urut per kelompok supaya satuan tidak tercampur: kosong (—), lalu persen (%), lalu nominal (Rp);
                // di dalam kelompok diurutkan menurut angkanya. Kolom di sini dari daftar tetap (aman dari injection).
                [$valueColumn, $typeColumn] = self::SQL_SORTS[$sort];
                $value = "COALESCE(outlet_prices.{$valueColumn}, 0)";
                $query
                    ->orderByRaw("CASE WHEN {$value} = 0 THEN 0 WHEN LOWER(TRIM(outlet_prices.{$typeColumn})) = 'percentage' THEN 1 ELSE 2 END {$sortDir}")
                    ->orderByRaw("{$value} {$sortDir}")
                    ->orderBy('outlet_prices.id');
            } else {
                // Urutan:
                //  - "Terakhir Ditambahkan": yang paling baru dibuat di atas.
                //  - Selain itu (Semua Barang, folder apa pun, hasil pencarian, filter diskon): abjad nama produk (A-Z).
                //    Tidak lagi menurut waktu diperbarui, supaya urutan tetap stabil setelah barang diedit.
                $query->when(
                    $latest,
                    fn ($q) => $q->orderByDesc('outlet_prices.created_at')->orderByDesc('outlet_prices.id'),
                    fn ($q) => $q->orderBy('products.name')->orderBy('outlet_prices.id')
                );
            }

            $page = $query->paginate(25);
        }

        $page = $page
            ->withQueryString()
            ->appends(array_filter([
                'outlet_id' => $outletId,
                'search' => $search,
                'promo' => $promo,
                'sort' => $sort,
                'dir' => $sort !== '' ? $sortDir : '',
            ], fn ($v) => $v !== '' && $v !== null));

        $ids = $page->getCollection()->pluck('id');
        $order = $ids->flip();

        $page->setCollection(
            OutletPrice::with(['outlet', 'product.category'])
                ->whereIn('id', $ids)
                ->get()
                ->sortBy(fn (OutletPrice $price) => $order[$price->id])
                ->values()
        );

        return $page;
    }

    /**
     * Query dasar master harga satu outlet (pencarian awalan, filter diskon, folder) tanpa select/urutan.
     * Dipakai bersama oleh urutan biasa (SQL) dan urutan hasil hitungan (HPP / Harga Jual).
     */
    private function filteredPriceQuery(int $outletId, string $search, ?string $folder, string $promo)
    {
        $prefix = $search !== '' ? addcslashes($search, '\\%_') . '%' : null;

        return OutletPrice::query()
            ->where('outlet_prices.outlet_id', $outletId)
            ->when($prefix !== null, fn ($query) => $query->whereIn('outlet_prices.product_id', Product::query()
                ->select('id')
                ->where(fn ($productQuery) => $productQuery
                    ->where('name', 'like', $prefix)
                    ->orWhere('code', 'like', $prefix))))
            // Filter diskon langsung dari kolom outlet_prices (tanpa hitung per baris).
            ->when(isset(self::PROMO_COLUMNS[$promo]), function ($query) use ($promo) {
                $query->where(function ($q) use ($promo) {
                    foreach (self::PROMO_COLUMNS[$promo] as $column) {
                        $q->orWhereRaw("COALESCE(outlet_prices.{$column}, 0) > 0");
                    }
                });
            })
            ->when($promo === 'tanpa', function ($query) {
                foreach (self::DISCOUNT_COLUMNS as $column) {
                    $query->whereRaw("COALESCE(outlet_prices.{$column}, 0) <= 0");
                }
            })
            ->leftJoin('products', 'products.id', '=', 'outlet_prices.product_id')
            // Di dalam folder: kunci folder dihitung dari nama produk (sama dengan hitungan card folder).
            ->when($folder !== null, fn ($query) => app(PriceFolderIndex::class)->constrain($query, $folder));
    }

    /**
     * Urut berdasarkan HPP atau Harga Jual. Dua nilai ini TIDAK ada di database (HPP = batch stok terbaru,
     * Harga Jual = hasil PriceCalculator), jadi dihitung dengan kode yang sama persis dengan yang dipakai
     * tabel (LatestHpp + PriceCalculator), lalu diurutkan dan dipotong per halaman. Hanya id + nilai yang
     * disimpan di memori; baris lengkap tetap dimuat 25 per halaman oleh pricePage().
     */
    private function computedSortPage(int $outletId, string $search, ?string $folder, string $promo, string $sort, string $sortDir): LengthAwarePaginator
    {
        $calculator = app(PriceCalculator::class);
        $latestHpp = app(LatestHpp::class);
        $values = [];

        $this->filteredPriceQuery($outletId, $search, $folder, $promo)
            ->select('outlet_prices.*')
            ->orderBy('outlet_prices.id')
            ->chunk(1000, function ($rules) use (&$values, $outletId, $sort, $calculator, $latestHpp) {
                $hppMap = $latestHpp->forProducts($outletId, $rules->pluck('product_id'));

                foreach ($rules as $rule) {
                    $hpp = (float) ($hppMap[$rule->product_id] ?? 0);

                    $values[$rule->id] = $sort === 'hpp'
                        ? $hpp
                        : (float) $calculator->calculateItem($hpp, $rule)['price'];
                }
            });

        $direction = $sortDir === 'desc' ? -1 : 1;
        $sortedIds = collect($values)
            ->map(fn ($value, $id) => [$value, $id])
            ->values()
            ->sort(fn ($a, $b) => (($a[0] <=> $b[0]) * $direction) ?: ($a[1] <=> $b[1]))
            ->pluck(1);

        $currentPage = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator(
            $sortedIds->forPage($currentPage, 25)->map(fn ($id) => (object) ['id' => $id])->values(),
            $sortedIds->count(),
            25,
            $currentPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page']
        );
    }

    /**
     * Riwayat perubahan HPP produk di outlet ini (dari activity log batch stok outlet),
     * untuk modal di kolom HPP pada index.
     */
    public function hppHistory(OutletPrice $outletPrice)
    {
        $this->ensureManagementAccess();

        // Batch MINUS tidak pernah menjadi sumber HPP (HPP-nya hanya perkiraan), jadi tidak ikut riwayat.
        $stocks = OwnerStock::withTrashed()
            ->notDeficit()
            ->where('owner_id', $outletPrice->outlet_id)
            ->where('product_id', $outletPrice->product_id)
            ->get(['id', 'batch_number'])
            ->keyBy('id');

        // 1) Perubahan HPP pada batch stok outlet ini.
        $batchRows = $stocks->isEmpty()
            ? collect()
            : Activity::where('subject_type', (new OwnerStock)->getMorphClass())
                ->whereIn('subject_id', $stocks->keys())
                ->whereNotNull('properties->attributes->hpp')
                ->latest()
                ->limit(200)
                ->with('causer')
                ->get()
                ->filter(fn ($activity) => isset($activity->properties['attributes']['hpp']))
                ->map(function ($activity) use ($stocks) {
                    $stock = $stocks->get($activity->subject_id);
                    $old = $activity->event === 'created' ? null : ($activity->properties['old']['hpp'] ?? null);

                    return [
                        'at' => $activity->created_at,
                        'source' => 'Batch ' . ($stock?->batch_number ?: ('#' . $activity->subject_id)),
                        'old' => $old === null ? null : (float) $old,
                        'new' => (float) $activity->properties['attributes']['hpp'],
                        'user' => $activity->causer?->name ?? 'System',
                        'event' => $activity->event,
                    ];
                });

        // 2) Outlet belum punya batch -> HPP diambil dari harga beli produk; perubahan HPP
        //    dari form master harga disimpan ke sana, jadi riwayatnya diambil dari log produk.
        $product = $outletPrice->product;
        $productRows = ! $product
            ? collect()
            : Activity::forSubject($product)
                ->whereNotNull('properties->attributes->harga_beli')
                ->latest()
                ->limit(200)
                ->with('causer')
                ->get()
                ->filter(fn ($activity) => isset($activity->properties['attributes']['harga_beli']))
                ->map(function ($activity) {
                    $old = $activity->event === 'created' ? null : ($activity->properties['old']['harga_beli'] ?? null);

                    return [
                        'at' => $activity->created_at,
                        'source' => 'Harga beli produk',
                        'old' => $old === null ? null : (float) $old,
                        'new' => (float) $activity->properties['attributes']['harga_beli'],
                        'user' => $activity->causer?->name ?? 'System',
                        'event' => $activity->event,
                    ];
                });

        // 3) Perubahan HPP yang dilakukan langsung dari form master harga ini.
        $masterRows = Activity::where('log_name', self::HPP_LOG_NAME)
            ->where('subject_type', $outletPrice->getMorphClass())
            ->where('subject_id', $outletPrice->id)
            ->latest()
            ->limit(200)
            ->with('causer')
            ->get()
            ->map(function ($activity) {
                $batch = $activity->properties['batch_number'] ?? null;
                $target = ($activity->properties['target'] ?? null) === 'batch'
                    ? ' (batch ' . ($batch ?: 'terbaru') . ')'
                    : ' (harga beli produk)';

                return [
                    'target' => ($activity->properties['target'] ?? null) === 'batch' ? 'batch' : 'product',
                    'at' => $activity->created_at,
                    'source' => 'Master harga' . $target,
                    'old' => isset($activity->properties['old']) ? (float) $activity->properties['old'] : null,
                    'new' => (float) ($activity->properties['new'] ?? 0),
                    'user' => $activity->causer?->name ?? 'System',
                    'event' => 'updated',
                ];
            });

        // Log otomatis batch / produk yang kembar dengan catatan master harga (perubahan yang sama,
        // user sama, waktu berdekatan) dibuang supaya tidak tampil dobel.
        // Kembar hanya bila sasaran catatan master harga sama: log batch kembar dengan master (batch),
        // log produk kembar dengan master (harga beli produk). Perubahan "Harga beli produk" dari Edit Barang
        // tidak dianggap kembar dengan master (batch), karena keduanya perubahan berbeda.
        $isMirror = fn (array $row, string $target) => $row['event'] === 'updated' && $masterRows->contains(
            fn (array $master) => $master['target'] === $target
                && $master['user'] === $row['user']
                && abs($master['new'] - $row['new']) < 0.005
                && abs($master['at']->getTimestamp() - $row['at']->getTimestamp()) <= 10
        );

        $data = $batchRows->reject(fn (array $row) => $isMirror($row, 'batch'))
            ->concat($productRows->reject(fn (array $row) => $isMirror($row, 'product')))
            ->concat($masterRows)
            ->sortBy(fn ($row) => $row['at']->getTimestamp())
            ->map(fn ($row) => [
                'date' => $row['at']->format('d M Y H:i'),
                'user' => $row['user'],
                'batch' => $row['source'],
                'old' => $row['old'],
                'new' => $row['new'],
                'event' => $row['event'],
            ])
            ->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function create(Request $request)
    {
        $this->ensureManagementAccess();
        $newPrice = new OutletPrice([
            'disc_brand_type' => 'percentage',
            'pajak_type' => 'percentage',
            'pajak_value' => 0,
            'disc_tambahan_type' => 'percentage',
            'disc_tambahan_value' => 0,
            'disc_tambahan_2_type' => 'percentage',
            'disc_tambahan_2_value' => 0,
            'disc_tambahan_3_type' => 'percentage',
            'disc_tambahan_3_value' => 0,
            'disc_tambahan_4_type' => 'percentage',
            'disc_tambahan_4_value' => 0,
            'margin_type' => 'percentage',
            'margin_value' => 0,
            'disc_toko_type' => 'percentage',
            'disc_toko_value' => 0,
            'outlet_adjustment_type' => 'nominal',
            'outlet_adjustment_value' => 0,
            'is_active' => true,
        ]);

        // Setelah daftar produk baru: outlet & produk langsung terpilih di form ini.
        $outlets = OutletAccess::outlets();
        if ($request->filled('outlet_id') && $outlets->contains('id', (int) $request->query('outlet_id'))) {
            $newPrice->outlet_id = (int) $request->query('outlet_id');
        } elseif (! $request->filled('outlet_id') && ($lastId = $this->lastOutletId()) && $outlets->contains('id', $lastId)) {
            $newPrice->outlet_id = $lastId;
        }

        return view('outlet-prices.form', [
            'price' => $newPrice,
            'outlets' => $outlets,
            'selectedProduct' => $this->selectedProduct($request->old('product_id', $request->query('product_id'))),
            'method' => 'POST',
            'action' => route('outlet-prices.store'),
            'previewHpp' => null,
            'outletAdjustmentDefaults' => self::OUTLET_ADJUSTMENT_DEFAULTS,
            // Untuk panel "Daftarkan Produk Baru" (hanya dipakai di mode tambah)
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'statusProdukOptions' => Product::STATUS_PRODUK,
            'listingNominal' => app(OtherIncomeService::class)->listingNominal(),
        ]);
    }

    /**
     * Aturan harga yang sudah ada untuk kombinasi outlet + produk (JSON), supaya form tambah
     * bisa langsung memuat isian lama. Menyimpan form lalu memperbarui aturan itu (lihat store()).
     */
    public function existingRule(Request $request)
    {
        $this->ensureManagementAccess();
        $request->validate([
            'outlet_id' => 'required|integer|exists:outlets,id',
            'product_id' => 'required|integer|exists:products,id',
        ]);

        $outletId = (int) $request->outlet_id;
        if (! OutletAccess::outlets()->contains('id', $outletId)) {
            return response()->json(['exists' => false]);
        }

        $price = OutletPrice::where('outlet_id', $outletId)
            ->where('product_id', (int) $request->product_id)
            ->first();

        if (! $price) {
            return response()->json(['exists' => false]);
        }

        return response()->json([
            'exists' => true,
            'updated_at' => $price->updated_at?->format('d M Y H:i'),
            'rule' => [
                'disc_brand_type' => $price->disc_brand_type,
                'disc_brand_value' => (float) $price->disc_brand_value,
                'pajak_type' => $price->pajak_type,
                'pajak_value' => (float) $price->pajak_value,
                'disc_tambahan_type' => $price->disc_tambahan_type,
                'disc_tambahan_value' => (float) $price->disc_tambahan_value,
                'disc_tambahan_2_type' => $price->disc_tambahan_2_type,
                'disc_tambahan_2_value' => (float) $price->disc_tambahan_2_value,
                'disc_tambahan_3_type' => $price->disc_tambahan_3_type,
                'disc_tambahan_3_value' => (float) $price->disc_tambahan_3_value,
                'disc_tambahan_4_type' => $price->disc_tambahan_4_type,
                'disc_tambahan_4_value' => (float) $price->disc_tambahan_4_value,
                'margin_type' => $price->margin_type,
                'margin_value' => (float) $price->margin_value,
                'disc_toko_type' => $price->disc_toko_type,
                'disc_toko_value' => (float) $price->disc_toko_value,
                'outlet_adjustment_type' => $price->outlet_adjustment_type,
                'outlet_adjustment_value' => (float) $price->outlet_adjustment_value,
                'effective_from' => $price->effective_from?->format('Y-m-d'),
                'effective_until' => $price->effective_until?->format('Y-m-d'),
                'note' => $price->note,
                'is_active' => (bool) $price->is_active,
            ],
        ]);
    }

    public function store(OutletPriceRequest $request)
    {
        $wasUpdate = false;

        DB::transaction(function () use ($request, &$wasUpdate) {
            $price = OutletPrice::withTrashed()->firstOrNew([
                'outlet_id' => $request->outlet_id,
                'product_id' => $request->product_id,
            ]);
            $price->fill([
                ...Arr::except($request->validated(), ['hpp', 'hpp_changed', 'hpp_unit', 'hpp_besar']),
                'created_by' => auth()->id(),
                'is_active' => $request->boolean('is_active', true),
            ]);
            if ($price->trashed()) {
                $price->restore();
            }
            // Aturan untuk outlet + produk ini sudah ada: simpan = perbarui aturan lama (bukan buat baru).
            $wasUpdate = $price->exists;
            if ($price->exists) {
                // Simpan ulang data lama selalu memperbarui updated_at, walau isinya sama.
                $price->setUpdatedAt(now());
            }
            $price->save();

            $this->syncLatestHpp($request, $price);
        });

        // Aturan BARU: kembali ke folder / pencarian yang tadi dibuka (halaman 1, karena urutannya terakhir
        // diperbarui, jadi aturan baru ada paling atas). Kalau tadi tidak sedang di folder/pencarian
        // (kartu folder, "Semua Barang" A-Z, atau outlet lain), pakai folder "Terakhir Ditambahkan".
        // Kalau hanya memperbarui aturan lama, kembali ke halaman terakhir yang dibuka (sama seperti edit).
        return redirect()
            ->route('outlet-prices.index', $wasUpdate
                ? $this->indexParams((int) $request->outlet_id, false)
                : $this->returnParamsAfterCreate((int) $request->outlet_id))
            ->with('toast_success', $wasUpdate
                ? 'Aturan harga yang sudah ada berhasil diperbarui.'
                : 'Master harga outlet berhasil disimpan.');
    }

    /**
     * Daftarkan produk baru langsung dari form master harga (untuk staff outlet),
     * lalu kembali ke form aturan harga dengan produk & outlet sudah terpilih.
     * Validasi sama dengan menu Product (barcode unik, dll).
     */
    public function storeProduct(NewProductFromPriceRequest $request)
    {
        $this->ensureManagementAccess();

        // harga_beli sudah dikonversi ke per satuan kecil bila diinput per satuan besar
        $data = $request->productData();
        if (($data['status_produk'] ?? 'sudah') !== 'tambahan_diskon') {
            $data['status_produk_note'] = null;
        }

        try {
            $product = DB::transaction(function () use ($request, $data) {
                // Jalur resmi C: Master Harga Jual boleh mengisi harga beli produk baru (HargaBeliGuard).
                $product = HargaBeliGuard::allow('master-harga', fn () => Product::create($data));

                if ($request->filled('supplier_ids')) {
                    $product->suppliers()->sync($request->supplier_ids);
                }

                // Status Listing: catat Other Income (umum, tanpa outlet) di transaksi yang sama.
                // Gagal mencatat (mis. nominal belum diatur) = produk batal dibuat (B2).
                if (($data['status_produk'] ?? 'sudah') === 'listing') {
                    app(OtherIncomeService::class)->recordListing($product, $request->user());
                }

                return $product;
            });
        } catch (ValidationException $e) {
            // Form ini memakai error bag "newProduct" (terpisah dari form aturan harga), C5.
            throw $e->errorBag('newProduct');
        }

        $outletId = $request->filled('outlet_id') ? (int) $request->input('outlet_id') : null;

        return redirect()
            ->route('outlet-prices.create', array_filter([
                'product_id' => $product->id,
                'outlet_id' => $outletId,
            ]))
            ->with('toast_success', "Produk \"{$product->name}\" berhasil didaftarkan. Silakan atur harga jualnya.");
    }

    /**
     * Data produk (JSON) untuk mengisi panel "Edit Barang" di form tambah aturan harga.
     * Termasuk kategori, supplier, status produk, satuan & konversi, serta info jendela Other Income Listing
     * (sama seperti halaman edit Product) supaya panel bisa menampilkan keterangan yang benar.
     */
    public function editProduct(Product $product)
    {
        $this->ensureManagementAccess();

        $otherIncome = app(OtherIncomeService::class);
        $listingAlreadyRecorded = $otherIncome->hasListing($product);
        $listingWindowOpen = (int) $product->update_count === 0 && ! $listingAlreadyRecorded;

        return response()->json([
            'id' => $product->id,
            'code' => $product->code,
            'name' => $product->name,
            'category_id' => $product->category_id,
            'satuan' => $product->satuan,
            'satuan_besar' => $product->satuan_besar,
            'konversi_qty' => $product->konversi_qty !== null ? (float) $product->konversi_qty : null,
            'harga_beli' => (float) $product->harga_beli,
            'harga_beli_besar' => $product->harga_beli_besar !== null ? (float) $product->harga_beli_besar : null,
            'supplier_ids' => $product->suppliers()->pluck('suppliers.id')->values(),
            'status_produk' => $product->status_produk ?: 'sudah',
            'status_produk_note' => $product->status_produk_note,
            'brand' => $product->brand,
            'min_stock' => (int) $product->min_stock,
            'warna' => $product->warna,
            'ukuran' => $product->ukuran,
            'model' => $product->model,
            'lokasi' => $product->lokasi,
            // 'trigger' = simpan ini masih memicu income Listing; 'recorded' = sudah pernah tercatat; 'closed' = sudah lewat jendela.
            'listing_mode' => $listingWindowOpen ? 'trigger' : ($listingAlreadyRecorded ? 'recorded' : 'closed'),
            'listing_nominal' => $otherIncome->listingNominal(),
        ]);
    }

    /**
     * Simpan hasil "Edit Barang" dari form master harga. Aturan simpan sama dengan ProductController::update
     * (kunci baris, pemicu Other Income Listing hanya di update pertama, hitung update_count, sinkron supplier),
     * tetapi hanya kolom yang tampil di panel yang diubah.
     *
     * Dipanggil lewat AJAX (JSON) supaya isian form harga yang sudah diketik tidak hilang;
     * tanpa JSON tetap ada redirect ke form tambah dengan produk terpilih.
     */
    public function updateProduct(UpdateProductFromPriceRequest $request, Product $product)
    {
        $this->ensureManagementAccess();

        $data = $request->productData();
        if (($data['status_produk'] ?? 'sudah') !== 'tambahan_diskon') {
            $data['status_produk_note'] = null;
        }

        $oldHargaBeli = null;

        try {
            $locked = DB::transaction(function () use ($request, $data, $product, &$oldHargaBeli) {
                // Kunci baris produk: dua simpan bersamaan tidak bisa sama-sama lolos jendela Listing.
                $locked = Product::lockForUpdate()->findOrFail($product->id);
                $oldHargaBeli = (float) $locked->harga_beli;

                $isFirstUpdate = (int) $locked->update_count === 0;
                $newStatus = $data['status_produk'] ?? $locked->status_produk;

                // harga_beli (kecil) & harga_beli_besar sudah dihitung konsisten di productData();
                // model Product juga menjaga keduanya tetap sinkron saat disimpan.
                // Jalur resmi C: Master Harga Jual boleh mengubah harga beli lewat panel Edit Barang (HargaBeliGuard).
                HargaBeliGuard::allow('master-harga', fn () => $locked->update($data));

                $service = app(OtherIncomeService::class);
                if ($isFirstUpdate && $newStatus === 'listing' && ! $service->hasListing($locked)) {
                    $service->recordListing($locked, $request->user());
                }

                // Sama seperti form Product: setiap simpan lewat form edit dihitung satu update.
                $locked->increment('update_count');

                $locked->suppliers()->sync($request->input('supplier_ids', []));

                return $locked;
            });
        } catch (ValidationException $e) {
            // Panel memakai error bag "newProduct" (terpisah dari form aturan harga).
            throw $e->errorBag('newProduct');
        }

        $message = "Barang \"{$locked->name}\" berhasil diperbarui.";

        // Dipakai form harga: bila harga beli satuan kecil benar-benar berubah, HPP di Preview diisi harga baru
        // (HPP batch baru ikut berubah nanti saat aturan harga disimpan, lewat jalur resmi syncLatestHpp).
        $hargaBeliChanged = $oldHargaBeli !== null && abs((float) $locked->harga_beli - $oldHargaBeli) >= 0.005;

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'product' => [
                    'id' => $locked->id,
                    'code' => $locked->code,
                    'name' => $locked->name,
                    'harga_beli' => (float) $locked->harga_beli,
                    'harga_beli_changed' => $hargaBeliChanged,
                ],
            ]);
        }

        return redirect()
            ->route('outlet-prices.create', array_filter([
                'product_id' => $locked->id,
                'outlet_id' => $request->filled('outlet_id') ? (int) $request->input('outlet_id') : null,
            ]))
            ->with('toast_success', $message);
    }

    /**
     * Edit cepat satu kolom produk dari tabel master harga (klik 2x pada sel).
     * Hanya barcode (code), nama (name), dan kategori (category_id). Satu kolom per request.
     *
     * Sengaja TIDAK memakai updateProduct(): itu mewajibkan seluruh isi panel, menambah update_count,
     * dan bisa memicu Other Income Listing. Edit cepat hanya mengubah kolom yang dikirim.
     * Perubahan tetap tercatat di activity log dan cache folder ikut di-reset oleh model Product.
     */
    public function inlineUpdateProduct(Request $request, Product $product)
    {
        $this->ensureManagementAccess();

        $field = (string) $request->input('field');
        abort_unless(in_array($field, ['code', 'name', 'category_id'], true), 422, 'Kolom tidak boleh diedit dari sini.');

        $value = $request->input('value');
        if (in_array($field, ['code', 'name'], true)) {
            $value = trim((string) $value);
            if ($field === 'name') {
                $value = mb_strtoupper($value, 'UTF-8');
            }
        }

        $rules = [
            'code' => ['required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('products', 'code')->ignore($product->id)->whereNull('deleted_at')],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
        ];
        $messages = [
            'code.required' => 'Barcode wajib diisi.',
            'code.unique' => 'Barcode/Code ini sudah digunakan oleh produk lain.',
            'name.required' => 'Nama produk wajib diisi.',
            'category_id.required' => 'Kategori wajib dipilih.',
            'category_id.exists' => 'Kategori tidak valid.',
        ];

        $validator = \Illuminate\Support\Facades\Validator::make([$field => $value], [$field => $rules[$field]], $messages);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first($field)], 422);
        }

        DB::transaction(function () use ($product, $field, $value) {
            $locked = Product::lockForUpdate()->findOrFail($product->id);
            $locked->update([$field => $field === 'category_id' ? (int) $value : $value]);
        });

        $product->refresh();

        return response()->json([
            'success' => true,
            'field' => $field,
            'value' => $field === 'category_id' ? (int) $product->category_id : (string) $product->{$field},
            'display' => $field === 'category_id' ? (string) ($product->category?->name ?? '') : (string) $product->{$field},
        ]);
    }

    public function edit(Request $request, OutletPrice $outletPrice)
    {
        $this->ensureManagementAccess();
        return view('outlet-prices.form', [
            'price' => $outletPrice,
            'outlets' => OutletAccess::outlets(),
            'selectedProduct' => $this->selectedProduct($request->old('product_id', $outletPrice->product_id)),
            'method' => 'PUT',
            'action' => route('outlet-prices.update', $outletPrice),
            'previewHpp' => app(LatestHpp::class)->forProduct((int) $outletPrice->outlet_id, (int) $outletPrice->product_id),
            // Panel "Edit Barang" (sama seperti di form tambah; tombol Daftarkan Produk Baru tidak ditampilkan di sini)
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'statusProdukOptions' => Product::STATUS_PRODUK,
            'listingNominal' => app(OtherIncomeService::class)->listingNominal(),
        ]);
    }

    /**
     * Select2 AJAX untuk pilihan produk: 20 produk per halaman, tanpa COUNT(*)
     * (ambil 1 baris ekstra untuk tahu masih ada halaman berikutnya).
     */
    public function searchProducts(Request $request)
    {
        $this->ensureManagementAccess();

        $search = trim((string) $request->query('q', ''));
        $page = max((int) $request->query('page', 1), 1);
        $perPage = 20;

        $query = Product::query();

        if ($search !== '') {
            $like = addcslashes($search, '\\%_');
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', "%{$like}%")
                    ->orWhere('code', 'like', "{$like}%");
            });
        }

        $rows = $query
            ->orderBy('name')
            ->skip(($page - 1) * $perPage)
            ->take($perPage + 1)
            ->get(['id', 'code', 'name']);

        return response()->json([
            'results' => $rows->take($perPage)->map(fn ($product) => [
                'id' => $product->id,
                'text' => "{$product->code} — {$product->name}",
            ])->values(),
            'pagination' => ['more' => $rows->count() > $perPage],
        ]);
    }

    /**
     * Hanya produk yang sedang terpilih (edit / old input), bukan seluruh katalog.
     */
    private function selectedProduct($productId): ?Product
    {
        return $productId ? Product::select(['id', 'code', 'name'])->find($productId) : null;
    }

    public function previewHpp(Request $request)
    {
        $this->ensureManagementAccess();
        $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'product_id' => 'required|integer|exists:products,id',
        ]);

        $productId = (int) $request->product_id;
        $latest = app(LatestHpp::class);

        // HPP dianggap sama di semua outlet: tanpa outlet dipakai HPP terbaru global.
        $hppKecil = $request->filled('outlet_id')
            ? $latest->forProduct((int) $request->outlet_id, $productId)
            : $latest->forProductGlobal($productId);

        $product = Product::find($productId, ['id', 'satuan', 'satuan_besar', 'konversi_qty']);
        $konversi = (float) ($product?->konversi_qty ?? 0);
        $hasBesar = $product && $product->satuan_besar && $konversi >= 1;

        return response()->json([
            'hpp' => $hppKecil,
            'hpp_kecil' => $hppKecil,
            'hpp_besar' => $hasBesar ? round($hppKecil * $konversi, 2) : null,
            'satuan' => $product?->satuan,
            'satuan_besar' => $hasBesar ? $product->satuan_besar : null,
            'konversi_qty' => $hasBesar ? $konversi : null,
            'konversi_text' => $hasBesar ? $product->konversi_string : '-',
        ]);
    }

    /**
     * Kalau HPP diubah dari form master harga, simpan sebagai HPP terbaru.
     * Hanya jalan bila form menandai angkanya benar-benar diubah (hpp_changed),
     * supaya angka bawaan form tidak menimpa data tanpa disengaja.
     */
    private function syncLatestHpp(Request $request, OutletPrice $price): void
    {
        if (! $request->boolean('hpp_changed') || $request->input('hpp') === null) {
            return;
        }

        $outletId = (int) $price->outlet_id;
        $productId = (int) $price->product_id;
        $hpp = round((float) $request->input('hpp'), 2);

        // HPP diisi per satuan besar: HPP per satuan kecil (yang dipakai hitung harga jual) = besar / konversi.
        $product = Product::find($productId, ['id', 'konversi_qty']);
        $konversi = (float) ($product?->konversi_qty ?? 0);
        $inputBesar = $request->input('hpp_unit') === 'besar'
            && $request->filled('hpp_besar')
            && $konversi >= 1;
        $hppBesar = $inputBesar ? round((float) $request->input('hpp_besar'), 2) : null;
        if ($inputBesar) {
            $hpp = round($hppBesar / $konversi, 2);
        }

        $latest = app(LatestHpp::class);
        $oldHpp = $latest->forProduct($outletId, $productId);
        $stock = $latest->stockFor($outletId, $productId);

        // Jalur resmi C: HPP terbaru dari Master Harga Jual (HargaBeliGuard).
        HargaBeliGuard::allow('master-harga', function () use ($stock, $hpp, $hppBesar, $konversi, $productId) {
            if ($stock) {
                $stock->update(['hpp' => $hpp]);

                return;
            }

            $productUpdate = ['harga_beli' => $hpp];
            if ($konversi >= 1) {
                // update() query builder tidak memicu sinkronisasi di model Product, jadi harga besar diisi di sini.
                $productUpdate['harga_beli_besar'] = $hppBesar ?? round($hpp * $konversi, 2);
            }
            Product::whereKey($productId)->update($productUpdate);
        });

        if (abs($oldHpp - $hpp) < 0.005) {
            return;
        }

        // Catat eksplisit supaya perubahan HPP dari master harga selalu muncul di riwayat HPP,
        // tidak bergantung pada log otomatis batch / produk.
        activity(self::HPP_LOG_NAME)
            ->performedOn($price)
            ->causedBy(auth()->user())
            ->event('hpp_changed')
            ->withProperties([
                'outlet_id' => $outletId,
                'product_id' => $productId,
                'old' => $oldHpp,
                'new' => $hpp,
                'target' => $stock ? 'batch' : 'product',
                'input_unit' => $inputBesar ? 'besar' : 'kecil',
                'hpp_besar' => $hppBesar,
                'batch_number' => $stock?->batch_number,
            ])
            ->log('HPP diubah dari master harga');
    }

    public function update(OutletPriceRequest $request, OutletPrice $outletPrice)
    {
        DB::transaction(function () use ($request, $outletPrice) {
            $outletPrice->fill([
                ...Arr::except($request->validated(), ['hpp', 'hpp_changed', 'hpp_unit', 'hpp_besar']),
                'is_active' => $request->boolean('is_active'),
            ]);
            // Setiap kali form edit disimpan, updated_at selalu diperbarui
            // (Eloquent biasanya melewatkannya bila tidak ada kolom yang berubah).
            $outletPrice->setUpdatedAt(now());
            $outletPrice->save();

            $this->syncLatestHpp($request, $outletPrice);
        });

        return redirect()
            ->route('outlet-prices.index', $this->indexParams((int) $outletPrice->outlet_id, false))
            ->with('toast_success', 'Master harga outlet berhasil diperbarui.');
    }

    /**
     * Tombol "Kembali" di form edit: tidak mengubah data, tetapi tetap memperbarui updated_at
     * lalu kembali ke index dengan outlet yang sama.
     */
    public function touch(OutletPrice $outletPrice)
    {
        $this->ensureManagementAccess();

        $outletPrice->setUpdatedAt(now());
        $outletPrice->save();

        return redirect()->route('outlet-prices.index', $this->indexParams((int) $outletPrice->outlet_id, false));
    }

    public function destroy(OutletPrice $outletPrice)
    {
        $this->ensureManagementAccess();
        $outletId = $outletPrice->outlet_id;
        $outletPrice->delete();

        return redirect()
            ->route('outlet-prices.index', $this->indexParams((int) $outletId, false))
            ->with('toast_success', 'Master harga outlet berhasil dihapus.');
    }

    private function ensureManagementAccess(): void
    {
        abort_unless(in_array(auth()->user()?->role, ['superadmin', 'admin-gudang', 'owner', 'staff-outlet'], true), 403);
    }
}