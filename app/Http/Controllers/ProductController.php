<?php

namespace App\Http\Controllers;

use App\Services\MinimumStockCalculator;
use App\Exports\ProductsExport;
use App\Exports\ProductsMinStockExport;
use App\Http\Requests\ProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\OwnerStock;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Supplier;
use App\Services\OtherIncomeService;
use App\Support\HargaBeliGuard;
use App\Support\OutletAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;

class ProductController extends Controller
{
    /** Session key: filter/pencarian/halaman terakhir di daftar produk. */
    private const INDEX_QUERY_SESSION = 'product.index_query';

    /**
     * Return only products available in the requested outlet for the cashier.
     * The outlet is part of the URL so the client cannot accidentally fall
     * back to the global product listing.
     */
    public function outletProducts(Request $request, Outlet $outlet)
    {
        $request->merge([
            'outlet_id' => $outlet->id,
            'status_produk' => 'all',
            'compact' => true,
        ]);
        $request->headers->set('Accept', 'application/json');

        return $this->index($request);
    }

    public function index(Request $request)
    {
        // Hanya halaman web (bukan JSON/kasir). Filter diingat supaya setelah tambah/edit/hapus
        // daftar kembali ke posisi yang sama; membuka /product tanpa parameter (misal dari menu)
        // = mulai bersih.
        if (! $request->wantsJson() && ! $request->boolean('compact')) {
            if (empty($request->query())) {
                session()->forget(self::INDEX_QUERY_SESSION);
            } else {
                session([self::INDEX_QUERY_SESSION => array_filter(
                    $request->only(['outlet_id', 'status_produk', 'search', 'category_id', 'lokasi', 'page']),
                    fn ($value) => $value !== null && $value !== ''
                )]);
            }
        }

        // Kasir/staff-outlet selalu discope ke outlet miliknya sendiri, terlepas dari
        // outlet_id yang dikirim dari klien.
        if (in_array($request->user()?->role, ['staff-outlet', 'kasir'], true)) {
            $request->merge(['outlet_id' => OutletAccess::id($request)]);
        }
        $outletId = $request->input('outlet_id');
        // Daftar Produk (halaman web) bawaannya menampilkan SEMUA status. Pemanggil JSON/kasir (compact) tanpa
        // parameter status tetap memakai 'sudah' seperti sebelumnya, supaya hasil pencarian di form lain tidak berubah.
        $defaultStatus = (! $request->wantsJson() && ! $request->boolean('compact')) ? 'all' : 'sudah';
        $statusFilter = $request->input('status_produk', $defaultStatus);
        $products = Product::query();

        // Stok outlet yang masih bisa dijual (qty > 0 dan belum kedaluwarsa).
        // expired_at dibandingkan langsung (bukan whereDate) supaya index bisa dipakai.
        $outletStockScope = function ($query) use ($outletId) {
            $query->where('owner_id', $outletId)
                ->where('qty', '>', 0)
                ->where(function ($expiryQuery) {
                    $expiryQuery->whereNull('expired_at')->orWhere('expired_at', '>=', today());
                });
        };

        $search = trim((string) $request->input('search', ''));

        // Pencarian kasir (compact) tanpa kata kunci tidak menampilkan produk apa pun:
        // daftar hanya muncul setelah kasir mencari.
        if ($outletId && $search === '' && $request->boolean('compact') && request()->wantsJson()) {
            return ProductResource::collection(Product::query()->whereRaw('1 = 0')->paginate(10));
        }

        if ($search !== '') {
            // Jalur scan barcode/serial (kasir): pencocokan eksak dulu. Bila ketemu, tidak perlu
            // menjalankan LIKE '%...%' di 5 kolom + subquery serial yang berat.
            $exactIds = $outletId ? $this->exactScanMatches($search, $outletId, $outletStockScope, ! $request->boolean('compact')) : collect();

            if ($exactIds->isNotEmpty()) {
                $products = $products->whereIn('products.id', $exactIds);
            } else {
                // Nama dicari dari AWAL nama ("mus" menemukan "MUSTIKA AYU", bukan "HAIR MUSK").
                // Berlaku untuk halaman product dan pencarian kasir (F2).
                $isCompact = $request->boolean('compact');
                $nameLike = addcslashes($search, '\\%_') . '%';

                $products = $products->where(function ($query) use ($search, $nameLike, $isCompact, $outletId, $outletStockScope) {
                    $query->where('name', 'LIKE', $nameLike);

                    if ($isCompact) {
                        // Kasir (F2): kode/barcode juga dari awal; brand/model tidak ikut dicari agar hasil tidak melebar.
                        $query->orWhere('code', 'LIKE', $nameLike);
                    } else {
                        $query->orWhere('code', 'LIKE', "%{$search}%")
                            ->orWhere('brand', 'LIKE', "%{$search}%")
                            ->orWhere('model', 'LIKE', "%{$search}%");
                    }

                    if (! $outletId) {
                        // Pencarian harga hanya dipertahankan di daftar produk gudang (admin);
                        // di kasir kolom angka ini tidak berguna dan memperberat query.
                        $query->orWhere('harga_jual', 'LIKE', "%{$search}%");
                    }

                    if ($outletId) {
                        // Serial number hanya dicari bila input terlihat seperti serial (>= 4 karakter, tanpa spasi),
                        // karena subquery bersarang ke owner_stocks -> stocks ini bagian terberat pencarian.
                        if ($this->looksLikeSerial($search, 4)) {
                            $query->orWhereHas('ownerStocks', function ($stockQuery) use ($outletStockScope, $search) {
                                $outletStockScope($stockQuery);
                                $stockQuery->whereHas('stock', fn ($stock) => $stock->where('serial_number', 'LIKE', "%{$search}%"));
                            });
                        }
                    } else {
                        $query->orWhereHas('stocks', function ($stockQuery) use ($search) {
                            $stockQuery->where('serial_number', 'LIKE', "%{$search}%")
                                ->orWhere('status', 'LIKE', "%{$search}%");
                        });
                    }
                });
            }
        }

        // Pencarian kasir (compact) menampilkan produk walau stok sistem 0 karena penjualan boleh
        // membuat stok minus. Daftar produk biasa dengan filter outlet tetap hanya yang berstok.
        if ($outletId && ! $request->boolean('compact')) {
            $products = $products->whereHas('ownerStocks', $outletStockScope);
        }

        // Pencarian kasir (compact): produk yang harganya belum diatur di Master Harga Jual (outlet-prices)
        // tidak ditampilkan. Scan barcode (scan=1) tetap menemukan produknya supaya kasir mendapat
        // pesan "(harga belum diatur)" dan bukan "barcode tidak ditemukan".
        if ($outletId && $request->boolean('compact') && ! $request->boolean('scan')) {
            $products = $products->whereHas('outletPrices', function ($priceQuery) use ($outletId) {
                $priceQuery->where('outlet_id', $outletId)->currentlyActive();
            });
        }

        if ($request->filled('category_id')) {
            $products = $products->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('lokasi')) {
            $products = $products->where('lokasi', $request->lokasi);
        }

        if ($statusFilter !== 'all') {
            $products = $products->where('status_produk', $statusFilter);
        }

        if (request()->wantsJson()) {
            $compact = $request->boolean('compact');
            $relations = [
                'outletPrices' => function ($query) use ($outletId, $compact) {
                    if ($outletId) {
                        $query->where('outlet_id', $outletId);
                    }
                    if (! $compact) {
                        $query->with('outlet');
                    }
                    $query->currentlyActive();
                },
            ];

            if (! $compact) {
                $relations['category'] = 'category:id,name';
            }

            if ($outletId) {
                // Cashier searches only need stock owned by this outlet. Do not
                // hydrate warehouse stocks for every search result.
                $relations['ownerStocks'] = function ($query) use ($outletStockScope, $compact, $outletId) {
                    if ($compact) {
                        // Stok sistem untuk kasir = batch yang bisa dijual + saldo batch MINUS (negatif),
                        // supaya produk yang sedang minus tampil negatif (merah), bukan 0.
                        $query->where('owner_id', $outletId)
                            ->where(function ($stockQuery) {
                                $stockQuery->where(function ($sellable) {
                                    $sellable->where('qty', '>', 0)
                                        ->where(function ($expiryQuery) {
                                            $expiryQuery->whereNull('expired_at')->orWhere('expired_at', '>=', today());
                                        });
                                })->orWhere(function ($deficit) {
                                    $deficit->where('batch_number', OwnerStock::DEFICIT_BATCH)->where('qty', '<', 0);
                                });
                            });
                    } else {
                        $outletStockScope($query);
                    }

                    if ($compact) {
                        $query->select([
                            'owner_stocks.id',
                            'owner_stocks.owner_id',
                            'owner_stocks.product_id',
                            'owner_stocks.qty',
                            'owner_stocks.hpp',
                            'owner_stocks.created_at',
                        ]);
                    } else {
                        $query->with('stock');
                    }
                };
            } else {
                $relations['stocks'] = function ($query) {
                    $query->where('qty', '>', 0)
                        ->orderBy('status')
                        ->orderBy('serial_number');
                };
            }

            if ($compact) {
                $products->select([
                    'products.id',
                    'products.name',
                    'products.code',
                    'products.harga_beli',
                    'products.harga_jual',
                    'products.is_serialized',
                    'products.created_at',
                ]);
            }

            if (! $outletId) {
                // Konteks gudang: total stok dihitung di query (1 subselect), bukan accessor total_stock per baris.
                $products->withSum('stocks as stock_qty', 'qty');
            }

            // Halaman selalu 10 baris (klien kasir tidak lagi mengirim per_page).
            $products = $products
                ->with($relations)
                ->latest()
                // Tie-break id: halaman berikutnya (scroll kasir) tidak menggandakan / melewatkan baris yang created_at-nya sama.
                ->orderByDesc('products.id')
                ->paginate(10);

            return ProductResource::collection($products);
        }

        $products = $products
            ->with('category:id,name')
            // stock_qty (SUM qty), reserved_stock_qty (SUM qty_reserved), owner_stock_qty (SUM owner_stocks.qty)
            // -> sumber angka yang sama dengan menu Stok, Dashboard, dan Laporan
            ->withStockTotals()
            ->withSum([
                'stockPembelians as approved_stock_pembelians_qty' => function ($query) {
                    $query->whereHas('pembelian', fn($pembelian) => $pembelian->where('owner_approval_status', 'approved'));
                },
            ], 'qty')
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->paginate(10)
            ->withQueryString();

        // Min stok final (hasil 3 bulan / default manual + adjustment) hanya untuk 10 produk di halaman ini.
        $minimums = app(MinimumStockCalculator::class)->forWarehouse($products->pluck('id')->all());

        return view('products.index', [
            'products' => $products,
            'minimums' => $minimums,
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'locations' => Product::query()
                ->whereNotNull('lokasi')
                ->where('lokasi', '!=', '')
                ->distinct()
                ->orderBy('lokasi')
                ->pluck('lokasi'),
            'search' => $request->search,
            'selectedCategoryId' => $request->input('category_id'),
            'selectedLokasi' => $request->input('lokasi'),
            'statusProdukOptions' => Product::STATUS_PRODUK,
            'selectedStatusProduk' => $statusFilter,
        ]);
    }

    public function create()
    {
        return view('products.create', [
            'outlets' => Outlet::get(),
            'suppliers' => Supplier::get(),
            'categories' => Category::get(),
            'statusProdukOptions' => Product::STATUS_PRODUK,
            // Keterangan Other Income Listing di bawah dropdown status (null = nominal belum diatur).
            'listingNominal' => app(OtherIncomeService::class)->listingNominal(),
        ]);
    }

    public function store(ProductRequest $request)
    {
        $data = $request->productData();
        if (($data['status_produk'] ?? 'sudah') !== 'tambahan_diskon') {
            $data['status_produk_note'] = null;
        }

        // Handle file upload
        if ($request->hasFile('pic')) {
            // Get the uploaded file
            $file = $request->file('pic');

            // Generate a unique file name
            $fileName = time() . '.' . $file->getClientOriginalExtension();

            // Store the file
            $file->storeAs('public/pics', $fileName);

            // Add the file path to the data array
            $data['pic'] = 'storage/pics/' . $fileName;
        }

        try {
            // Satu transaksi: bila status = Listing, income Listing dicatat di transaksi yang sama.
            // Gagal mencatat income (mis. nominal Listing belum diatur) = produk batal dibuat (B1).
            DB::transaction(function () use ($request, $data) {
                // Jalur resmi A: Edit Product boleh mengisi harga beli (HargaBeliGuard).
                $product = HargaBeliGuard::allow('edit-product', fn () => Product::create($data));

                // Sync suppliers (multiple select)
                if ($request->has('supplier_ids')) {
                    $product->suppliers()->sync($request->supplier_ids);
                }

                if (($data['status_produk'] ?? 'sudah') === 'listing') {
                    app(OtherIncomeService::class)->recordListing($product, $request->user());
                }
            });
        } catch (\Throwable $e) {
            // Transaksi batal, jangan tinggalkan file gambar yatim.
            if (! empty($data['pic'])) {
                Storage::delete(str_replace('storage', 'public', $data['pic']));
            }

            throw $e;
        }

        return redirect(route('product.index', session(self::INDEX_QUERY_SESSION, [])))->with('toast_success', 'Berhasil Menyimpan Data!');
    }

    public function show(Product $product)
    {
        return response()->json([
            'id' => $product->id,
            'name' => $product->name,
            'code' => $product->code,
            'brand' => $product->brand,
            'model' => $product->model,
            'harga_beli' => $product->harga_beli,
            'harga_jual' => $product->harga_jual,
            'is_serialized' => $product->is_serialized,
            'total_stock' => $product->total_stock,
        ]);
    }

    public function edit(Product $product)
    {
        $otherIncome = app(OtherIncomeService::class);
        $listingAlreadyRecorded = $otherIncome->hasListing($product);

        return view('products.edit', [
            'product' => $product->load('suppliers'),
            'outlets' => Outlet::get(),
            'suppliers' => Supplier::get(),
            'categories' => Category::get(),
            'statusProdukOptions' => Product::STATUS_PRODUK,
            // Jendela pemicu Other Income Listing (create / update pertama), dipakai view di Tahap C.
            'listingWindowOpen' => (int) $product->update_count === 0 && ! $listingAlreadyRecorded,
            'listingAlreadyRecorded' => $listingAlreadyRecorded,
            'listingNominal' => $otherIncome->listingNominal(),
            // optional: selected supplier IDs for form
            'selectedSuppliers' => $product->suppliers->pluck('id')->toArray(),
        ]);
    }

    public function update(ProductRequest $request, Product $product)
    {
        $data = $request->productData();
        if (($data['status_produk'] ?? 'sudah') !== 'tambahan_diskon') {
            $data['status_produk_note'] = null;
        }

        $oldPic = null;
        if ($request->hasFile('pic')) {
            $oldPic = $product->pic;
            // Store the new image file (gambar lama baru dihapus setelah transaksi sukses)
            $file = $request->file('pic');
            $fileName = time() . '.' . $file->getClientOriginalExtension();
            $file->storeAs('public/pics', $fileName);
            $data['pic'] = 'storage/pics/' . $fileName;
        }

        try {
            DB::transaction(function () use ($request, $data, $product) {
                // Kunci baris produk: dua simpan bersamaan (dua tab / klik ganda) dibaca bergantian,
                // jadi tidak ada yang lolos dua kali lewat jendela update pertama (B3, B4).
                $locked = Product::lockForUpdate()->findOrFail($product->id);

                $isFirstUpdate = (int) $locked->update_count === 0;
                $newStatus = $data['status_produk'] ?? $locked->status_produk;

                // Jalur resmi A: Edit Product boleh mengubah harga beli (HargaBeliGuard).
                HargaBeliGuard::allow('edit-product', fn () => $locked->update($data));

                // Pemicu hanya bila: update PERTAMA + status baru Listing + belum punya Listing income.
                // Update kedua dst tidak pernah memicu, berapa kali pun status dibolak-balik (B5).
                $service = app(OtherIncomeService::class);
                if ($isFirstUpdate && $newStatus === 'listing' && ! $service->hasListing($locked)) {
                    $service->recordListing($locked, $request->user());
                }

                // Setiap simpan lewat form Product dihitung satu update, walau tidak ada yang berubah.
                // Hanya method ini yang menaikkan angka (sinkron HPP / stok tidak, B6).
                $locked->increment('update_count');

                // Sync suppliers (multiple select)
                if ($request->has('supplier_ids')) {
                    $locked->suppliers()->sync($request->supplier_ids);
                } else {
                    // If no supplier selected, detach all
                    $locked->suppliers()->detach();
                }
            });
        } catch (\Throwable $e) {
            // Transaksi batal (mis. nominal Listing belum diatur): gambar baru dibuang, gambar lama tetap.
            if ($oldPic !== null && ! empty($data['pic'])) {
                Storage::delete(str_replace('storage', 'public', $data['pic']));
            }

            throw $e;
        }

        if ($oldPic) {
            Storage::delete(str_replace('storage', 'public', $oldPic));
        }

        return redirect(route('product.index', session(self::INDEX_QUERY_SESSION, [])))->with('toast_success', 'Berhasil Menyimpan Data!');
    }

    public function destroy(Product $product)
    {
        $totalStock = Stock::where('product_id', $product->id)->sum('qty');

        if ($totalStock > 0) {
            return redirect()->back()->with(
                'toast_error',
                "Tidak dapat menghapus produk \"{$product->name}\" karena masih memiliki stok sebanyak {$totalStock}. Kosongkan stok terlebih dahulu sebelum menghapus produk."
            );
        }

        // Delete the image file
        if ($product->pic) {
            Storage::delete(str_replace('storage', 'public', $product->pic));
        }

        $product->delete();

        return redirect(route('product.index', session(self::INDEX_QUERY_SESSION, [])))->with('toast_success', 'Berhasil Menghapus Data!');
    }

    /**
     * Cek barcode langsung dari form (tanpa menunggu simpan).
     * Produk yang sudah dihapus (soft delete) TIDAK dihitung (sama dengan validasi unik di ProductRequest).
     * Hasil memuat status produk dan tautan daftar (semua status): daftar Produk bawaan hanya menampilkan
     * status "Sudah", jadi produk berstatus lain (Listing, Free produk, dst.) tidak terlihat di sana.
     */
    public function checkBarcode(Request $request)
    {
        $code = trim((string) $request->query('code', ''));

        if ($code === '') {
            return response()->json(['exists' => false, 'product' => null]);
        }

        $ignoreId = (int) $request->query('ignore_id');

        // Produk yang sudah dihapus (soft delete) tidak dihitung: barcode-nya boleh dipakai lagi.
        $product = Product::query()
            ->where('code', $code)
            ->when($ignoreId > 0, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->first(['id', 'code', 'name', 'status_produk', 'deleted_at']);

        return response()->json([
            'exists' => (bool) $product,
            'product' => $product ? [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'trashed' => $product->trashed(),
                'status_produk' => $product->status_produk,
                'status_label' => $product->status_produk_label,
                'list_url' => route('product.index', ['search' => $product->code, 'status_produk' => 'all']),
            ] : null,
        ]);
    }

    /**
     * Saran barcode buatan sendiri (awalan huruf + nomor urut, mis. K00001 / I00001 / LO00001).
     * User cukup mengetik awalannya; dikembalikan: jumlah terpakai, nomor berikutnya, kode terakhir, dan nomor kosong.
     *
     * - Nomor berikutnya = nomor terbesar + 1, termasuk barang yang sudah dihapus (nomor lama tidak dipakai ulang).
     * - Nomor kosong hanya dari nomor yang tidak pernah dipakai (barang terhapus dianggap terpakai).
     * - Hanya kode berpola "huruf + angka saja" yang dihitung, jadi awalan K tidak ikut menghitung KL00001
     *   dan barcode pabrik (angka semua) tidak tersentuh.
     */
    public function suggestBarcode(Request $request)
    {
        $typed = strtoupper(trim((string) $request->query('q', '')));

        if (! preg_match('/^([A-Z]{1,10})(\d{0,12})$/', $typed, $m)) {
            return response()->json(['valid' => false]);
        }

        [, $prefix, $digits] = $m;

        $rows = Product::withTrashed()
            ->where('code', 'like', $prefix.'%')
            ->get(['id', 'code', 'name', 'deleted_at']);

        $items = [];
        $widths = [];
        foreach ($rows as $row) {
            if (! preg_match('/^'.$prefix.'(\d+)$/i', (string) $row->code, $mm)) {
                continue;
            }
            $number = (int) $mm[1];
            $items[] = ['n' => $number, 'code' => (string) $row->code, 'name' => (string) $row->name, 'trashed' => $row->trashed()];
            $widths[strlen($mm[1])] = ($widths[strlen($mm[1])] ?? 0) + 1;
        }

        // Panjang angka mengikuti yang paling banyak dipakai (K00001 = 5 digit); awalan baru = 5 digit.
        $width = 5;
        if ($widths) {
            arsort($widths);
            $width = (int) array_key_first($widths);
        }
        $format = fn (int $n) => $prefix.str_pad((string) $n, $width, '0', STR_PAD_LEFT);

        $used = collect($items)->pluck('n')->unique()->sort()->values();
        $max = (int) ($used->last() ?? 0);
        $active = collect($items)->where('trashed', false);

        // Nomor kosong: rentang angka 1..max yang belum pernah dipakai.
        $gaps = [];
        $gapTotal = 0;
        $expected = 1;
        foreach ($used as $n) {
            if ($n > $expected) {
                $gapTotal += $n - $expected;
                if (count($gaps) < 10) {
                    $gaps[] = ['from' => $format($expected), 'to' => $format($n - 1), 'count' => $n - $expected];
                }
            }
            $expected = $n + 1;
        }

        // Kode terakhir (nomor terbesar, barang aktif); bila user sudah mengetik sebagian angka, hanya yang cocok.
        $recent = $active
            ->when($digits !== '', fn ($c) => $c->filter(fn ($i) => str_starts_with(strtoupper($i['code']), $prefix.$digits)))
            ->sortByDesc('n')
            ->take(5)
            ->map(fn ($i) => ['code' => $i['code'], 'name' => $i['name']])
            ->values();

        return response()->json([
            'valid' => true,
            'prefix' => $prefix,
            'digits' => $digits,
            'width' => $width,
            'count' => $active->count(),
            'deleted_count' => count($items) - $active->count(),
            'next' => $format($max + 1),
            'recent' => $recent,
            'gaps' => $gaps,
            'gap_total' => $gapTotal,
        ]);
    }

    public function priceHistory(Product $product)
    {
        $activities = Activity::forSubject($product)
            ->orderBy('created_at', 'asc')
            ->get()
            ->filter(function ($activity) {
                return isset($activity->properties['attributes']['harga_beli']);
            })
            ->map(function ($activity, $index) use (&$prev) {
                $new = $activity->properties['attributes']['harga_beli'];
                $old = $activity->event === 'created'
                    ? null
                    : ($activity->properties['old']['harga_beli'] ?? null);

                return [
                    'date'  => $activity->created_at->format('d M Y H:i'),
                    'user'  => $activity->causer?->name ?? 'System',
                    'old'   => (float) $old,
                    'new'   => (float) $new,
                    'event' => $activity->event,
                ];
            })->values();

        return response()->json(['success' => true, 'data' => $activities]);
    }

    ///-----------------------------------------------------------------------------------------------

    public function export(Request $request)
    {
        // Ikut filter yang sedang aktif di halaman Data Products (kosong = export semua produk).
        $filters = $request->only(['search', 'status_produk', 'category_id', 'lokasi']);

        return Excel::download(new ProductsExport(filters: $filters), 'products.xlsx');
    }

    public function exportTemplate()
    {
        return Excel::download(new ProductsExport(templateOnly: true), 'template_products.xlsx');
    }

    public function exportMinStock()
    {
        return Excel::download(new ProductsMinStockExport(), 'products_min_stock.xlsx');
    }

    public function exportMinStockTemplate()
    {
        return Excel::download(new ProductsMinStockExport(templateOnly: true), 'template_min_stock.xlsx');
    }

    /**
     * Input terlihat seperti barcode/serial: cukup panjang dan tanpa spasi.
     */
    private function looksLikeSerial(string $search, int $minLength): bool
    {
        return mb_strlen($search) >= $minLength && ! preg_match('/\s/', $search);
    }

    /**
     * Pencocokan eksak untuk scan barcode (code) atau serial number di stok outlet.
     * Hanya dicoba bila input terlihat seperti barcode (>= 6 karakter, tanpa spasi).
     * Hasil kosong = lanjut ke pencarian LIKE biasa.
     */
    private function exactScanMatches(string $search, $outletId, \Closure $outletStockScope, bool $requireStock = true)
    {
        if (! $this->looksLikeSerial($search, 6)) {
            return collect();
        }

        return Product::query()
            ->where(function ($query) use ($search, $outletStockScope) {
                $query->where('code', $search)
                    ->orWhereHas('ownerStocks', function ($stockQuery) use ($search, $outletStockScope) {
                        $outletStockScope($stockQuery);
                        $stockQuery->whereHas('stock', fn ($stock) => $stock->where('serial_number', $search));
                    });
            })
            ->when($requireStock, fn ($query) => $query->whereHas('ownerStocks', $outletStockScope))
            ->limit(10)
            ->pluck('products.id');
    }
}