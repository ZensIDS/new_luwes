<?php

namespace App\Http\Controllers;

use App\Exports\StockOpnameTemplateExport;
use App\Models\Pembelian;
use App\Models\Product;
use App\Models\RefundPembelian;
use App\Models\RefundPembelianItem;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Support\SearchHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;

class StockController extends Controller
{
    // NEW INDEX STOCK WITHOUT SKU
    public function index()
    {
        // Halaman awal cuma butuh opsi filter (query ringan), TIDAK ambil data stock sama sekali.
        $kategoriOptions = \App\Models\Category::orderBy('name')->pluck('name');

        $lokasiOptions = Product::whereNotNull('lokasi')
            ->where('lokasi', '!=', '')
            ->distinct()
            ->orderBy('lokasi')
            ->pluck('lokasi');

        return view('stocks.index', [
            'kategoriOptions' => $kategoriOptions,
            'lokasiOptions'   => $lokasiOptions,
        ]);
    }

    public function getIndexData(Request $request)
    {
        $draw        = (int) $request->input('draw');
        $start       = max((int) $request->input('start', 0), 0);
        $length      = (int) $request->input('length', 25);
        $length      = $length > 0 ? min($length, 100) : 25; // guard, jangan biarkan client minta ribuan per page
        $searchValue = trim((string) ($request->input('search.value', '')));
        $kategori    = $request->input('kategori');
        $lokasi      = $request->input('lokasi');

        $orderColIndex = (int) $request->input('order.0.column', 2);
        $orderDir      = strtolower($request->input('order.0.dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        // Mapping index kolom DataTables (urutan kolom di stocks/index.blade.php) -> ekspresi SQL.
        // 0 No | 1 Code | 2 Product | 3 Konversi | 4 Harga Beli | 5 Stock Outlet |
        // 6 Qty Reserved | 7 Qty Warehouse | 8 Created | 9 Expired | 10 Status | 11 Action
        // (Mapping lama masih pakai urutan kolom sebelum kolom SKU dihapus, sehingga
        //  sort di kolom Qty Warehouse malah mengurutkan berdasarkan qty_reserved.)
        $sortableColumns = [
            1  => 'products.code',
            2  => 'products.name',
            3  => 'g.total_qty',
            4  => 's.harga_beli',
            5  => 'COALESCE(o.total_owner_qty, 0)',
            6  => 'g.total_reserved',
            7  => 'g.total_qty',
            8  => 's.created_at',
            9  => 's.expired_at',
            10 => 's.status',
        ];
        $orderBy = $sortableColumns[$orderColIndex] ?? 'products.name';

        // ==== SUMBER KEBENARAN STOK: SUM(stocks.qty) per produk (semua batch/SKU) ====
        // Angka ini sama dengan Product::withStockTotals() dan Product::total_stock.
        //  - total_qty      = SUM(qty)          -> stok fisik gudang (semua batch, bukan cuma 1 baris)
        //  - total_reserved = SUM(qty_reserved) -> reservasi (sudah termasuk di total_qty)
        //  - last_stock_id  = baris "representatif" (batch terakhir yang MASIH ada isinya) untuk
        //                     kolom harga/created/expired/status
        // Produk dengan total 0 disembunyikan; total negatif sengaja tetap muncul supaya anomali kelihatan.
        $grouped = Stock::query()
            ->select('product_id')
            ->selectRaw('COALESCE(MAX(CASE WHEN qty > 0 THEN id END), MAX(id)) as last_stock_id')
            ->selectRaw('SUM(qty) as total_qty')
            ->selectRaw('SUM(qty_reserved) as total_reserved')
            ->groupBy('product_id')
            ->havingRaw('SUM(qty) <> 0')
            ->toBase(); // toBase() = global scope SoftDeletes ikut diterapkan

        // Stok di outlet: SUM semua owner_stocks per produk (bukan hanya dari 1 baris stock)
        $ownerTotals = DB::table('owner_stocks')
            ->whereNull('deleted_at')
            ->select('product_id')
            ->selectRaw('SUM(qty) as total_owner_qty')
            ->groupBy('product_id');

        // recordsTotal: total produk (tanpa filter search/kategori/lokasi) yang punya stok
        $recordsTotal = DB::query()->fromSub($grouped, 'g')->count();

        // Join ke products, categories, dan stocks (baris representatif) langsung di SQL
        // supaya search/filter/sort semuanya jalan di database.
        // Nama supplier TIDAK ikut di query ini (tidak dipakai search/sort); untuk kolom Supplier
        // namanya diambil terpisah hanya untuk baris di halaman ini ($supplierMap di bawah).
        $base = DB::query()->fromSub($grouped, 'g')
            ->join('products', 'products.id', '=', 'g.product_id')
            ->whereNull('products.deleted_at')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->join('stocks as s', 's.id', '=', 'g.last_stock_id')
            ->leftJoinSub($ownerTotals, 'o', 'o.product_id', '=', 'g.product_id');

        if ($kategori) {
            $base->where('categories.name', $kategori);
        }

        if ($lokasi) {
            $base->where('products.lokasi', $lokasi);
        }

        // ==== SEARCH ====
        // Pencarian luas (LIKE %kata%): "kacang hijau" menemukan "ABC KACANG HIJAU".
        // Dicari di nama produk, kode produk (= barcode, boleh sebagian: "4567" menemukan "12345678"),
        // SKU, dan serial number. Tiap kata harus ketemu (AND), boleh di kolom berbeda.
        if ($searchValue !== '') {
            SearchHelper::apply($base, $searchValue, function ($q, $like) {
                $q->where('products.name', 'like', $like)
                    ->orWhere('products.code', 'like', $like)
                    ->orWhere('s.sku', 'like', $like)
                    ->orWhere('s.serial_number', 'like', $like);
            });
        }

        $recordsFiltered = (clone $base)->count();

        $rows = $base
            ->orderByRaw("{$orderBy} {$orderDir}") // $orderBy dari whitelist, $orderDir sudah divalidasi
            // Tie-breaker unik (g.product_id unik per baris) supaya paging tidak menggandakan/melewatkan baris.
            ->orderBy('g.product_id', $orderDir)
            ->offset($start)
            ->limit($length)
            ->get([
                'g.product_id',
                'g.total_qty',
                'g.total_reserved',
                DB::raw('COALESCE(o.total_owner_qty, 0) as total_owner_qty'),
                's.id as stock_id',
                's.sku',
                's.serial_number',
                's.harga_beli',
                's.created_at',
                's.expired_at',
                's.status',
                's.pembelian_id',
                'products.name as product_name',
                'products.code as product_code',
                'products.konversi_qty',
                'products.satuan_besar',
                'products.satuan',
                'categories.name as category_name',
                'products.lokasi',
            ]);

        $pembelianIds = $rows->pluck('pembelian_id')->filter()->unique()->all();
        $supplierMap = \App\Models\Pembelian::whereIn('id', $pembelianIds)
            ->with('supplier:id,name')
            ->get()
            ->keyBy('id')
            ->map(fn($p) => $p->supplier?->name ?? '-');

        $data = $rows->map(function ($row) use ($supplierMap) {
            return [
                'product_id'     => $row->product_id,
                'stock_id'       => $row->stock_id,
                'code'           => $row->serial_number ?: $row->product_code,
                'product_name'   => $row->product_name,
                'konversi_qty'   => $row->konversi_qty,
                'satuan_besar'   => $row->satuan_besar,
                'satuan'         => $row->satuan ?? 'PCS',
                'harga_beli'     => (float) $row->harga_beli,
                'stock_outlet'   => (int) $row->total_owner_qty,
                'qty_reserved'   => (int) $row->total_reserved,
                'qty_warehouse'  => (int) $row->total_qty,
                'created_at'     => $row->created_at ? \Carbon\Carbon::parse($row->created_at)->format('h:i a / d-M-Y') : '-',
                'expired_at'     => $row->expired_at ? \Carbon\Carbon::parse($row->expired_at)->format('d-M-Y') : '-',
                'status'         => $row->status,
                'supplier'       => $row->pembelian_id ? ($supplierMap->get($row->pembelian_id) ?? '-') : '-',
            ];
        });

        return response()->json([
            'draw'            => $draw,
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $data->values(),
        ]);
    }

    // OLD INDEX STOCK WITH SKU
    // public function index()
    // {
    //     return view('stocks.index', [
    //         'stocks' => Stock::with([
    //             'product.category',
    //             'pembelian.supplier',
    //             'ownerStock.owner',
    //         ])
    //             ->orderBy('created_at', 'desc')
    //             ->orderBy('expired_at')
    //             ->get()
    //     ]);
    // }

    public function show(Stock $stock)
    {
        $stock->delete();

        $total = $stock->pembelian->stocks->sum('subtotal');
        $stock->pembelian->update(['total' => $total]);

        return redirect()->back()->with('toast_success', 'Berhasil Menghapus Data!');
    }

    public function destroy(Stock $stock)
    {
        dd(
            'destory Stock',
            $stock->toArray(),
            $stock->pembelian->toArray()
        );
        // $stock->delete();

        return redirect()->back()->with('toast_success', 'Berhasil Menghapus Data!');
    }

    public function history(Stock $stock)
    {
        $activities = Activity::forSubject($stock)
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function ($activity) {
                return [
                    'source'     => 'activity',
                    'date'       => $activity->created_at->format('d M Y H:i'),
                    'user'       => $activity->causer?->name ?? 'System',
                    'event'      => $activity->event,
                    'properties' => $activity->properties,
                ];
            });

        $movements = StockMovement::where('product_id', $stock->product_id)
            ->whereNull('owner_id') // exclude movement toko (in di OwnerStock outlet tujuan) - lihat KartuStokBuilder
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function ($movement) {
                return [
                    'source'  => 'movement',
                    'date'    => $movement->created_at->format('d M Y H:i'),
                    'user'    => $movement->user?->name ?? 'System',
                    'type'    => $movement->type,
                    'qty_in'  => $movement->qty_in,
                    'qty_out' => $movement->qty_out,
                    'balance' => $movement->balance,
                    'notes'   => $movement->notes,
                ];
            });

        return response()->json(['success' => true, 'activities' => $activities, 'movements' => $movements]);
    }

    //kartu
    public function kartu(Request $request)
    {
        return view('stocks.kartu');
    }

    public function searchStock(Request $request)
    {
        $search = trim((string) $request->get('q', ''));
        $page = max((int) $request->get('page', 1), 1);
        $perPage = 20;

        // Semua produk yang punya baris stok (termasuk batch tanpa SKU), supaya
        // totalnya sama dengan menu Stok / Produk.
        $query = Product::query()->whereHas('stocks');

        if ($search !== '') {
            // Pencarian luas: nama atau kode/barcode produk, boleh sebagian dan di bagian mana saja.
            SearchHelper::applyColumns($query, $search, ['name', 'code']);
        }

        $total = (clone $query)->count();

        $products = $query
            ->orderBy('name')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get()
            ->map(function ($product) {
                return [
                    'id'   => $product->id,
                    'text' => "{$product->name} | {$product->code}",
                ];
            });

        return response()->json([
            'results' => $products,
            'pagination' => [
                'more' => ($page * $perPage) < $total,
            ],
        ]);
    }

    public function getKartuData(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id'
        ], [
            'product_id.required' => 'Produk harus dipilih.',
            'product_id.exists' => 'Produk yang dipilih tidak ditemukan.',
        ]);

        $product = Product::find($request->product_id);

        if (! $product) {
            return response()->json(['error' => 'Produk tidak ditemukan'], 404);
        }

        return response()->json(app(\App\Services\KartuStokBuilder::class)->build($product));
    }

    //opname
    public function opname(Request $request)
    {
        $lokasiOptions = Product::whereNotNull('lokasi')
            ->where('lokasi', '!=', '')
            ->distinct()
            ->orderBy('lokasi')
            ->pluck('lokasi');

        $supplierOptions = \App\Models\Supplier::orderBy('name')
            ->whereHas('pembelians.stocks', fn($q) => $q->where('qty', '>=', 0)->whereNotNull('sku'))
            ->get(['id', 'name']);

        return view('stocks.opname', [
            'lokasiOptions'   => $lokasiOptions,
            'supplierOptions' => $supplierOptions,
        ]);
    }

    public function getOpnameData(Request $request)
    {
        $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
        ]);

        $query = Stock::with('product', 'pembelian.supplier')
            ->where('qty', '>=', 0)
            ->whereNotNull('sku')
            ->orderBy('product_id')
            ->orderBy('sku');

        $query->whereHas('pembelian', fn($q) => $q->where('supplier_id', $request->input('supplier_id')));

        if ($lokasi = $request->input('lokasi')) {
            $query->whereHas('product', fn($q) => $q->where('lokasi', $lokasi));
        }

        $hpp = app(\App\Services\OpnameHpp::class);
        $rows = $query->get();
        $storeHpp = $hpp->fromStore($rows->pluck('product_id'));

        $stocks = $rows
            ->filter(fn($stock) => $stock->product !== null) // produk sudah dihapus -> skip dari opname
            // Urut abjad berdasarkan nama produk (natural & tidak peka huruf besar/kecil:
            // "Gula 2" sebelum "Gula 10"), lalu SKU/batch, lalu id sebagai penentu terakhir.
            ->sort(fn($a, $b) => strnatcasecmp($a->product->name ?? '', $b->product->name ?? '')
                ?: strnatcasecmp((string) $a->sku, (string) $b->sku)
                ?: $a->id <=> $b->id)
            ->map(function ($stock) use ($hpp, $storeHpp) {
                return [
                    'id'            => $stock->id,
                    'product_id'    => $stock->product_id,
                    'product_name'  => $stock->product->name,
                    'product_code'  => $stock->product->code,
                    'sku'           => $stock->sku,
                    'satuan'        => $stock->product->satuan ?? 'pcs',
                    'harga_beli'    => $hpp->resolve($storeHpp, $stock->product_id, $stock->harga_beli, $stock->product->harga_beli) ?: null,
                    'qty'           => $stock->qty,
                    'qty_reserved'  => $stock->qty_reserved,
                    'qty_available' => $stock->qty_available,
                    'keterangan'    => $stock->adjustment?->keterangan ?? '',
                    'supplier'      => $stock->pembelian?->supplier?->name ?? '-',
                ];
            });

        return response()->json(['stocks' => $stocks->values()]);
    }

    public function saveOpname(Request $request)
    {
        $request->validate([
            'adjustment_date'           => 'required|date',
            'items'                     => 'required|array',
            'items.*.stock_id'          => 'required|exists:stocks,id',
            'items.*.selisih'           => 'required|numeric',
            'items.*.system_qty'        => 'nullable|numeric',
            'items.*.physical_qty'      => 'nullable|numeric',
            'items.*.keterangan'        => 'nullable|string',
        ], [
            'adjustment_date.required'  => 'Tanggal penyesuaian harus diisi.',
            'adjustment_date.date'      => 'Tanggal penyesuaian harus berupa tanggal yang valid.',
            'items.required'            => 'Item harus diisi.',
            'items.array'               => 'Item harus berupa array.',
            'items.*.stock_id.required' => 'Stok harus dipilih.',
            'items.*.stock_id.exists'   => 'Stok yang dipilih tidak ditemukan.',
            'items.*.selisih.required'  => 'Selisih harus diisi.',
            'items.*.selisih.numeric'   => 'Selisih harus berupa angka.',
            'items.*.keterangan.string' => 'Keterangan harus berupa teks.',
        ]);

        DB::beginTransaction();
        try {
            // Muat stok sekali (bukan find() per item). Instance dipakai bersama bila stok yang sama muncul dua kali.
            $stocksById = Stock::whereIn('id', collect($request->items)
                    ->filter(fn ($i) => $i['selisih'] != 0)->pluck('stock_id')->unique()->all())
                ->get()
                ->keyBy('id');

            foreach ($request->items as $item) {
                if ($item['selisih'] != 0) {
                    $stock = $stocksById[$item['stock_id']];

                    // Create adjustment record
                    $savedAdj = StockAdjustment::create([
                        'adjustment_date' => $request->adjustment_date,
                        'product_id'      => $stock->product_id,
                        'stock_id'        => $stock->id,
                        'sku'             => $stock->sku,
                        'quantity'        => $item['selisih'],
                        'system_qty'      => $item['system_qty'] ?? $stock->qty,
                        'physical_qty'    => $item['physical_qty'] ?? ($stock->qty + $item['selisih']),
                        'reason'          => $item['keterangan'] ?? null,
                        'status'          => 'Selesai',
                        'keterangan'      => $item['keterangan'] ?? null,
                    ]);

                    $newQty = $stock->qty + $item['selisih'];
                    $stock->update(['qty' => $newQty]);

                    // Log movement
                    StockMovement::create([
                        'product_id'     => $stock->product_id,
                        'user_id'        => auth()->id(),
                        'type'           => 'adjustment',
                        'reference_type' => StockAdjustment::class,
                        'reference_id'   => $savedAdj->id,
                        'qty_in'         => $item['selisih'] > 0 ? $item['selisih'] : 0,
                        'qty_out'        => $item['selisih'] < 0 ? abs($item['selisih']) : 0,
                        'balance'        => $newQty,
                        'notes'          => "Stock opname adjustment - SKU: {$stock->sku} - " . ($item['keterangan'] ?? 'Stock adjustment'),
                    ]);
                }
            }

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Stok opname berhasil disimpan']);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => 'Gagal menyimpan: ' . $e->getMessage()], 500);
        }
    }

    // OLD OPNAME TEMPLATE WITH SKU
    // public function exportOpnameTemplate(Request $request)
    // {
    //     $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

    //     $query = Stock::with('product')
    //         ->where('qty', '>=', 0)
    //         ->whereNotNull('sku')
    //         ->orderBy('product_id')
    //         ->orderBy('sku');

    //     if ($lokasi = $request->input('lokasi')) {
    //         $query->whereHas('product', fn($q) => $q->where('lokasi', $lokasi));
    //     }

    //     if ($supplierId = $request->input('supplier_id')) {
    //         $query->whereHas('pembelian', fn($q) => $q->where('supplier_id', $supplierId));
    //     }

    //     $stocks = $query->get();
    //     $date   = date('Y-m-d');

    //     return Excel::download(
    //         new StockOpnameTemplateExport($stocks, $date, $settings),
    //         'Template_Stock_Opname-'.$date.'.xlsx'
    //     );
    // }

    // NEW OPNAME TEMPLATE WITHOUT SKU
    public function exportOpnameTemplate(Request $request)
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        $query = Stock::with('product')
            ->selectRaw('
                product_id,
                SUM(qty) as total_qty,
                MAX(id) as last_stock_id
            ')
            ->where('qty', '>=', 0)
            ->groupBy('product_id')
            ->orderBy('product_id');

        if ($lokasi = $request->input('lokasi')) {
            $query->whereHas('product', fn($q) => $q->where('lokasi', $lokasi));
        }

        if ($supplierId = $request->input('supplier_id')) {
            $query->whereHas('pembelian', fn($q) => $q->where('supplier_id', $supplierId));
        }

        // Konversi ke collection Stock-like agar kompatibel dengan StockOpnameTemplateExport.
        // Ambil semua Stock sekaligus (beserta product) agar tidak ada find() & lazy-load per baris.
        $rows = $query->get();
        $stocksById = Stock::with('product')
            ->whereIn('id', $rows->pluck('last_stock_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $stocks = $rows->map(function ($row) use ($stocksById) {
            $stock = $stocksById->get($row->last_stock_id);
            // Lewati stok yang produknya sudah dihapus (soft delete) / tidak ada
            if (! $stock || ! $stock->product) {
                return null;
            }
            $stock->qty = (int) ($row->total_qty ?? 0);

            return $stock;
        })->filter()
            // Urut abjad berdasarkan nama produk (natural & tidak peka huruf besar/kecil)
            ->sort(fn($a, $b) => strnatcasecmp($a->product->name ?? '', $b->product->name ?? '')
                ?: $a->product_id <=> $b->product_id)
            ->values();

        $date = date('Y-m-d');

        // HPP dari toko (diisi di memori saja, tidak disimpan).
        $hpp = app(\App\Services\OpnameHpp::class);
        $storeHpp = $hpp->fromStore($stocks->pluck('product_id'));
        $stocks->each(fn ($s) => $s->harga_beli = $hpp->resolve($storeHpp, $s->product_id, $s->harga_beli, $s->product->harga_beli) ?: null);

        return Excel::download(
            new StockOpnameTemplateExport($stocks, $date, $settings),
            'Template_Stock_Opname-' . $date . '.xlsx'
        );
    }
}