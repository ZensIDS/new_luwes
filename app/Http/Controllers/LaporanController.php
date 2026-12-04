<?php

namespace App\Http\Controllers;

use App\Exports\DeliveryOrderSingleExport;
use App\Exports\KartuStokExport;
use App\Exports\LabaRugiExport;
use App\Exports\LaporanAktifitasExport;
use App\Exports\LaporanBarangKeluarExport;
use App\Exports\LaporanBarangMasukExport;
use App\Exports\LaporanPembelianBarangExport;
use App\Exports\LaporanPenerimaanBarangExport;
use App\Exports\LaporanPengirimanExport;
use App\Exports\LaporanPergerakanExport;
use App\Exports\LaporanPickingPackingExport;
use App\Exports\LaporanPOExport;
use App\Exports\LaporanPRExport;
use App\Exports\PembelianExport;
use App\Exports\PembelianSingleExport;
use App\Exports\PembelianSupplierExport;
use App\Exports\PenerimaanExport;
use App\Exports\PengeluaranExport;
use App\Exports\PenjualanExport;
use App\Exports\PenjualanKasirExport;
use App\Exports\PenjualanSupplierExport;
use App\Exports\PickingListSingleExport;
use App\Exports\RequestOrderSingleExport;
use App\Exports\ReturOutletExport;
use App\Exports\ReturOutletSingleExport;
use App\Exports\ReturPembelianSingleExport;
use App\Exports\ReturSupplierExport;
use App\Exports\StockExport;
use App\Exports\StockOpnameExport;
use App\Exports\OutletAllStockExport;
use App\Exports\OutletMinimalStockExport;
use App\Exports\KassaHarianExport;
use App\Exports\OutletPenjualanExport;
use App\Exports\OutletSellOutBrandExport;
use App\Exports\OutletRafaksiExport;
use App\Exports\OutletReturExport;
use App\Exports\LaporanToko\ReportMeta;
use App\Models\DeliveryOrder;
use App\Models\Outlet;
use App\Models\Pembelian;
use App\Models\PickingList;
use App\Models\Product;
use App\Models\ProductMinimumAdjustment;
use App\Models\RefundPembelian;
use App\Models\RequestOrder;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OutletLaporanService;
use App\Services\PriceFolderIndex;
use App\Support\OutletAccess;
use App\Support\ReportQuery;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class LaporanController extends Controller
{
    public function index()
    {
        return view('laporan.index', [
            'cashiers' => User::where('role', 'staff-outlet')->get(),
            'outlets' => Outlet::get(),
            'suppliers' => Supplier::get(),
        ]);
    }

    public function indexOutlet()
    {
        $viewer = auth()->user();

        return view('laporan.outlet', [
            // Pilihan akun kasir HANYA akun ber-role kasir (tanpa superadmin/owner/staff-outlet).
            // Role kasir yang melihat hanya mendapat akun kasir di outletnya sendiri.
            'cashiers' => User::where('role', 'kasir')
                ->when($viewer?->role === 'kasir', fn ($q) => $q->where('outlet_id', $viewer->outlet_id))
                ->orderBy('name')->get(),
            'outlets' => OutletAccess::outlets(),
            'rafaksis' => \App\Models\Promotion::query()->orderByDesc('start_at')->orderBy('name')->get(),
            'categories' => \App\Models\Category::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function exportPembelian(Request $request, $id = null)
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        if ($id) {
            $pembelian = Pembelian::with(['supplier', 'pembelianProducts.product'])->findOrFail($id);

            // Sort collection pembelianProducts berdasarkan nama product
            $pembelian->pembelianProducts = $pembelian->pembelianProducts->sortBy(function ($item) {
                return $item->product->name ?? '';
            })->values();

            $safeCode = preg_replace('/[^A-Za-z0-9\-]/', '_', $pembelian->code);

            return Excel::download(new PembelianSingleExport($pembelian, $settings), 'Dokumen_PO-' . $safeCode . '.xlsx');
        }

        return Excel::download(new PembelianExport($request, $settings), 'laporan-pembelian.xlsx');
    }

    public function exportPickingList(Request $request, $id = null)
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        if ($id) {
            $pickinglist = PickingList::with(['requestOrder', 'items.product'])->findOrFail($id);
            $lokasi = $request->query('lokasi') ?: null;

            return Excel::download(new PickingListSingleExport($pickinglist, $settings, $lokasi), 'Dokumen_Picking_list-' . $pickinglist->code . '.xlsx');
        }

        return abort(404);
    }

    public function exportRequestOrder(Request $request, $id = null)
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        if ($id) {
            $requestOrder = RequestOrder::with(['owner', 'requestedBy', 'items.product', 'additionalNotes'])->findOrFail($id);

            return Excel::download(new RequestOrderSingleExport($requestOrder, $settings), 'Dokumen_Surat_Permintaan_Barang_(SPB)-' . $requestOrder->code . '.xlsx');
        }

        return abort(404);
    }

    public function exportDeliveryOrder(Request $request, $id = null)
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        if ($id) {
            $deliveryOrder = DeliveryOrder::with(['owner', 'requestOrder', 'items.product'])->findOrFail($id);

            return Excel::download(new DeliveryOrderSingleExport($deliveryOrder, $settings), 'Dokumen_Surat_Jalan-' . $deliveryOrder->code . '.xlsx');
        }

        return abort(404);
    }

    // $id = ID PRODUK (sesuai tombol Export di halaman Kartu Stok), bukan ID stock.
    public function exportKartuStok(Request $request, $id = null)
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        if (! $id) {
            return abort(404);
        }

        $product = Product::findOrFail($id);
        $kartu   = app(\App\Services\KartuStokBuilder::class)->build($product);

        return Excel::download(new KartuStokExport($product, $kartu, $settings), 'Kartu_Stok-' . $product->code . '.xlsx');
    }

    public function exportStockOpname(Request $request)
    {
        // Halaman Stock Opname Gudang mengirim satu tanggal ('tanggal'); laporan memakai rentang tanggal.
        if (! $request->filled('tanggal_mulai') && $request->filled('tanggal')) {
            $request->merge([
                'tanggal_mulai' => $request->input('tanggal'),
                'tanggal_selesai' => $request->input('tanggal'),
            ]);
        }

        return Excel::download(new StockOpnameExport($request), ReportMeta::fileNameFor($request, 'Stok-Opname'));
    }

    public function exportPenerimaan(Request $request, Pembelian $pembelian, $type = 'po')
    {
        $settings = json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];

        $pembelian->load(['supplier', 'pembelianProducts.product', 'stocks.product']);

        return Excel::download(
            new PenerimaanExport($pembelian, $type, $settings),
            'Penerimaan-' . $type . ' ' . $pembelian->code . '.xlsx'
        );
    }

    public function exportPembelianSupplier(Request $request)
    {
        return Excel::download(new PembelianSupplierExport($request), 'laporan-pembelian-supplier-outlet.xlsx');
    }

    public function exportPenjualan(Request $request)
    {
        return Excel::download(new PenjualanExport($request), 'laporan-penjualan.xlsx');
    }

    public function exportPenjualanKasir(Request $request)
    {
        return Excel::download(new PenjualanKasirExport($request), 'laporan-penjualan-kasir.xlsx');
    }

    public function exportPenjualanSupplier(Request $request)
    {
        return Excel::download(new PenjualanSupplierExport($request), 'laporan-penjualan-supplier.xlsx');
    }

    public function exportStock(Request $request)
    {
        return Excel::download(new StockExport($request), ReportMeta::fileNameFor($request, 'Stok-Barang', now()));
    }

    public function exportPengeluaran()
    {
        return Excel::download(new PengeluaranExport, 'laporan-pengeluaran.xlsx');
    }

    public function exportLabaRugi()
    {
        return Excel::download(new LabaRugiExport, 'laporan-laba-rugi.xlsx');
    }

    public function exportOutletMinimalStock(Request $request)
    {
        return Excel::download(new OutletMinimalStockExport($request), ReportMeta::fileNameFor($request, 'Minimal-Stock-Toko', $request->filled('tanggal_selesai') ? \Carbon\Carbon::parse($request->input('tanggal_selesai')) : now()));
    }

    public function exportOutletPenjualan(Request $request)
    {
        return Excel::download(new OutletPenjualanExport($request), ReportMeta::fileNameFor($request, 'Penjualan-Toko'));
    }

    /**
     * Sell Out Brand: berapa banyak satu brand (nama depan barang) terjual pada periode.
     * Brand wajib diisi. Tidak tersedia untuk role kasir.
     */
    public function exportOutletSellOutBrand(Request $request)
    {
        $request->validate([
            'brand' => ['required', 'string', 'max:100'],
            'outlet_id' => ['nullable', 'integer'],
            'kasir_id' => ['nullable', 'integer'],
            'tanggal_mulai' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $brand = OutletLaporanService::brandFromRequest($request);
        abort_if($brand === null, 422, 'Brand wajib diisi.');

        // Akun kasir yang bisa dipilih hanya role kasir (dijaga juga di server, bukan hanya di pilihan layar).
        if ($request->filled('kasir_id')) {
            abort_unless(
                User::whereKey((int) $request->input('kasir_id'))->where('role', 'kasir')->exists(),
                422,
                'Akun kasir harus ber-role kasir.'
            );
        }

        // Role kasir hanya boleh melihat data outletnya sendiri (outlet sudah dikunci OutletAccess);
        // filter akun kasir juga hanya boleh akun di outlet yang sama.
        $viewer = $request->user();
        if ($viewer?->role === 'kasir' && $request->filled('kasir_id')) {
            abort_unless(
                User::whereKey((int) $request->input('kasir_id'))->where('outlet_id', $viewer->outlet_id)->exists(),
                403,
                'Akun kasir tersebut bukan dari outlet Anda.'
            );
        }

        $slug = trim((string) preg_replace('/[^A-Za-z0-9\-]+/', '-', $brand), '-') ?: 'Brand';

        return Excel::download(
            new OutletSellOutBrandExport($request, $brand),
            ReportMeta::fileNameFor($request, 'Sell-Out-Brand-'.$slug)
        );
    }

    /** Laporan Penjualan Kassa harian: satu baris per sesi kasir pada satu tanggal. */
    public function exportOutletKassa(Request $request)
    {
        $request->validate([
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $export = new KassaHarianExport($request);

        return Excel::download($export, $export->fileName());
    }

    public function exportOutletRafaksi(Request $request)
    {
        return Excel::download(new OutletRafaksiExport($request), ReportMeta::fileNameFor($request, 'Rafaksi-Toko', null, ReportMeta::promotionRange($request)));
    }

    public function exportOutletRetur(Request $request)
    {
        return Excel::download(new OutletReturExport($request), ReportMeta::fileNameFor($request, 'Retur-Penjualan-Toko'));
    }

    public function exportOutletAllStock(Request $request)
    {
        // Nama file memuat brand bila difilter, sama seperti Stok Toko Harian.
        $brand = OutletLaporanService::brandFromRequest($request);
        $brandSlug = $brand ? '-'.(trim((string) preg_replace('/[^A-Za-z0-9\-]+/', '-', $brand), '-') ?: 'Brand') : '';

        return Excel::download(new OutletAllStockExport($request), ReportMeta::fileNameFor($request, 'All-Stock-Toko'.$brandSlug, now()));
    }

    /** Daftar barang satu outlet (Barcode + Nama Barang), semua barang atau satu folder nama awal. */
    public function exportOutletProductList(Request $request)
    {
        $export = new OutletProductListExport($request);

        // fileName() memvalidasi outlet lebih dulu (wajib dipilih; staff-outlet terkunci ke outletnya).
        return Excel::download($export, $export->fileName());
    }

    /** Daftar folder (kata pertama nama produk) satu outlet untuk pilihan di modal laporan. */
    public function outletProductFolders(Request $request, PriceFolderIndex $folders)
    {
        $outletId = OutletAccess::id($request, true);

        return response()->json(['folders' => $folders->folders($outletId)]);
    }

    public function exportReturSupplier(Request $request)
    {
        return Excel::download(
            new ReturSupplierExport($request),
            ReportMeta::fileNameFor($request, 'Retur-Supplier')
        );
    }

    public function exportReturOutlet(Request $request)
    {
        return Excel::download(
            new ReturOutletExport($request),
            ReportMeta::fileNameFor($request, 'Retur-Toko-ke-Gudang')
        );
    }

    public function exportReturPembelianSingle(RefundPembelian $refundPembelian)
    {
        $settings = $this->getSettings();
        $refundPembelian->load('supplier', 'user', 'refundPembelianItems.product', 'refundPembelianItems.stock.pembelian');

        return Excel::download(
            new ReturPembelianSingleExport($refundPembelian, $settings),
            'Dokumen_Retur_Pembelian-' . $refundPembelian->code . '.xlsx'
        );
    }

    public function exportReturOutletSingle(RefundPembelian $refundPembelian)
    {
        $settings = $this->getSettings();
        $refundPembelian->load('outlet', 'deliveryOrder', 'user', 'refundPembelianItems.product', 'refundPembelianItems.stock');

        return Excel::download(
            new ReturOutletSingleExport($refundPembelian, $settings),
            'Dokumen_Retur_Outlet-' . $refundPembelian->code . '.xlsx'
        );
    }

    public function pdfReturPembelianSingle(RefundPembelian $refundPembelian)
    {
        $settings = $this->getSettings();
        $retur    = $refundPembelian->load('supplier', 'user', 'refundPembelianItems.product', 'refundPembelianItems.stock');

        return Pdf::loadView('exports.pdf.retur-pembelian-single', compact('retur', 'settings'))
            ->setPaper('a4', 'landscape')
            ->stream('Dokumen_Retur_Pembelian-' . $retur->code . '.pdf');
    }

    public function pdfReturOutletSingle(RefundPembelian $refundPembelian)
    {
        $settings = $this->getSettings();
        $retur    = $refundPembelian->load('outlet', 'deliveryOrder', 'user', 'refundPembelianItems.product', 'refundPembelianItems.stock');

        return Pdf::loadView('exports.pdf.retur-outlet-single', compact('retur', 'settings'))
            ->setPaper('a4', 'landscape')
            ->stream('Dokumen_Retur_Outlet-' . $retur->code . '.pdf');
    }

    public function pdfReturSupplier(Request $request)
    {
        $settings          = $this->getSettings();
        [$mulai, $selesai] = $this->dateRange($request);

        $rows = RefundPembelian::with([
            'supplier',
            'refundPembelianItems.product',
            'refundPembelianItems.stock.pembelian',
        ])
            ->where('type', 'gudang_ke_supplier')
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'tanggal', $mulai, $selesai))
            ->orderBy('tanggal')
            ->get()
            ->flatMap(fn($retur) => $retur->refundPembelianItems->each(fn($item) => $item->retur = $retur));

        return Pdf::loadView('exports.pdf.laporan-retur-supplier', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')
            ->stream('Laporan_Retur_Ke_Supplier_Keseluruhan.pdf');
    }

    public function pdfReturOutlet(Request $request)
    {
        $settings          = $this->getSettings();
        [$mulai, $selesai] = $this->dateRange($request);

        $rows = RefundPembelian::with([
            'outlet',
            'deliveryOrder',
            'refundPembelianItems.product',
            'refundPembelianItems.stock',
        ])
            ->where('type', 'outlet_ke_gudang')
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'tanggal', $mulai, $selesai))
            ->orderBy('tanggal')
            ->get()
            ->flatMap(fn($retur) => $retur->refundPembelianItems->each(fn($item) => $item->retur = $retur));

        return Pdf::loadView('exports.pdf.laporan-retur-outlet', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')
            ->stream('Laporan_Retur_Outlet_Keseluruhan.pdf');
    }

    // ── PDF Methods ──────────────────────────────────────────────────────────

    protected function getSettings(): array
    {
        return json_decode(Storage::disk('public')->get('settings.json'), true) ?? [];
    }

    protected function dateRange(Request $request): array
    {
        return [
            $request->input('tanggal_mulai', now()->startOfMonth()->format('Y-m-d')),
            $request->input('tanggal_selesai', now()->format('Y-m-d')),
        ];
    }

    public function pdfPO(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $pembelians = Pembelian::with(['supplier', 'pembelianProducts.product'])
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'created_at', $mulai, $selesai))
            ->orderBy('created_at')->get();

        $rows = [];
        $no   = 1;
        foreach ($pembelians as $p) {
            foreach ($p->pembelianProducts as $pp) {
                $kQty  = $pp->product?->konversiDisplay($pp->qty) ?? '-';
                $qtyRcv = $pp->qty_received ?? $pp->qty;
                $kRcv  = $pp->product?->konversiDisplay($qtyRcv) ?? '-';
                $rows[] = [
                    'no' => $no++,
                    'tanggal' => $p->created_at->isoFormat('DD MMM YYYY'),
                    'kode_po' => $p->code,
                    'no_pr' => $p->requestOrder?->code ?? '-',
                    'supplier' => $p->supplier?->name ?? '-',
                    'kode_barang' => $pp->product?->code ?? '-',
                    'nama_barang' => $pp->product?->name ?? '-',
                    'qty' => $pp->qty . ($kQty && $kQty !== '-' ? " ({$kQty})" : ''),
                    'satuan' => $pp->product?->satuan ?? 'PCS',
                    'harga_total' => $pp->subtotal,
                    'qty_diterima' => $qtyRcv . ($kRcv && $kRcv !== '-' ? " ({$kRcv})" : ''),
                    'status' => ucfirst($p->status ?? '-'),
                    'keterangan' => '',
                ];
            }
        }

        return Pdf::loadView('exports.pdf.laporan-po', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_PO.pdf');
    }

    public function pdfPR(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $orders = RequestOrder::with(['owner', 'items.product'])
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'request_date', $mulai, $selesai))
            ->orderBy('request_date')->get();

        $rows = [];
        $no   = 1;
        foreach ($orders as $ro) {
            foreach ($ro->items as $item) {
                $k = $item->product?->konversiDisplay($item->qty_requested) ?? '-';
                $rows[] = [
                    'no' => $no++,
                    'tanggal' => \Carbon\Carbon::parse($ro->request_date)->isoFormat('DD MMM YYYY'),
                    'kode_pr' => $ro->code,
                    'outlet' => $ro->owner?->name ?? '-',
                    'kode_barang' => $item->product?->code ?? '-',
                    'nama_barang' => $item->product?->name ?? '-',
                    'qty' => $item->qty_requested . ($k && $k !== '-' ? " ({$k})" : ''),
                    'satuan' => $item->product?->satuan ?? 'PCS',
                    'status' => ucfirst($ro->status ?? '-'),
                    'kode_po' => '-',
                    'keterangan' => '',
                ];
            }
        }

        return Pdf::loadView('exports.pdf.laporan-pr', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_PR.pdf');
    }

    public function pdfBarangMasuk(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $query = ReportQuery::betweenDates(
            StockMovement::with(['product'])->where('qty_in', '>', 0),
            'created_at', $mulai, $selesai
        );
        ReportQuery::preparePdf();
        ReportQuery::guardPdfRows((clone $query)->count());
        $movements = $query->orderBy('created_at')->get();

        // 1 query per tipe dokumen (bukan 1 query per baris)
        $refs = ReportQuery::resolveReferences($movements, [
            Pembelian::class => ['supplier'],
        ]);

        $movements = $movements->map(function ($m) use ($refs) {
            $ref = ReportQuery::ref($refs, $m);
            $m->doc_code = $ref?->code ?? '-';
            $m->supplier_n = $m->reference_type === Pembelian::class
                ? ($ref?->supplier?->name ?? '-')
                : '-';
            preg_match('/SKU:\s*(\S+)/', $m->notes ?? '', $matches);
            $m->batch = $matches[1] ?? '-';

            return $m;
        });

        return Pdf::loadView('exports.pdf.laporan-barang-masuk', compact('movements', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Barang_Masuk.pdf');
    }

    public function pdfBarangKeluar(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $query = ReportQuery::betweenDates(
            StockMovement::with(['product'])->where('qty_out', '>', 0),
            'created_at', $mulai, $selesai
        );
        ReportQuery::preparePdf();
        ReportQuery::guardPdfRows((clone $query)->count());
        $movements = $query->orderBy('created_at')->get();

        $refs = ReportQuery::resolveReferences($movements, [
            DeliveryOrder::class => ['owner', 'requestOrder.owner'],
        ]);

        $movements = $movements->map(function ($m) use ($refs) {
            $ref = ReportQuery::ref($refs, $m);
            $m->doc_code = $ref?->code ?? '-';
            $m->tujuan = $ref?->owner?->name ?? $ref?->requestOrder?->owner?->name ?? '-';
            preg_match('/SKU:\s*(\S+)/', $m->notes ?? '', $matches);
            $m->batch = $matches[1] ?? '-';

            return $m;
        });

        return Pdf::loadView('exports.pdf.laporan-barang-keluar', compact('movements', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Barang_Keluar.pdf');
    }

    public function pdfStok(Request $request)
    {
        $settings  = $this->getSettings();
        $stocks    = Stock::with(['product.category', 'pembelian'])->orderBy('product_id')->get();
        $minimums = app(\App\Services\MinimumStockCalculator::class)->forWarehouse();

        return Pdf::loadView('exports.pdf.laporan-stok', compact('stocks', 'settings', 'minimums'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Stok_Barang.pdf');
    }

    // $id = ID PRODUK (sesuai tombol Export di halaman Kartu Stok), bukan ID stock.
    public function pdfKartuStok(Request $request, $id)
    {
        $settings = $this->getSettings();

        $product = Product::with('category')->findOrFail($id);
        $kartu   = app(\App\Services\KartuStokBuilder::class)->build($product);

        return Pdf::loadView('exports.pdf.kartu-stok', [
            'product'      => $product,
            'transactions' => $kartu['transactions']->all(),
            'summary'      => $kartu['product_summary'],
            'suppliers'    => $kartu['product']['suppliers'],
            'settings'     => $settings,
        ])
            ->setPaper('a4', 'portrait')
            ->stream('Kartu_Stok-' . $product->code . '.pdf');
    }

    public function pdfPenerimaanBarang(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $stocks = Stock::with(['pembelian.supplier', 'product'])
            ->whereHas('pembelian')
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'created_at', $mulai, $selesai))
            ->orderBy('created_at')->get();

        return Pdf::loadView('exports.pdf.laporan-penerimaan', compact('stocks', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Penerimaan_Barang.pdf');
    }

    public function pdfPenerimaanSingle($id)
    {
        $settings = $this->getSettings();

        $pembelian = Pembelian::with([
            'supplier',
            'pembelianProducts.product',
            'stocks.product',
        ])->findOrFail($id);

        return Pdf::loadView('exports.pdf.laporan-penerimaan-single', compact('pembelian', 'settings'))
            ->setPaper('a4', 'portrait')
            ->stream('Penerimaan_Barang-' . ($pembelian->code_gr ?? $pembelian->code) . '.pdf');
    }

    public function pdfPengiriman(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $deliveries = DeliveryOrder::with(['owner', 'requestOrder', 'items.product'])
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'delivery_date', $mulai, $selesai))
            ->orderBy('delivery_date')->get();

        $rows = [];
        $no = 1;
        foreach ($deliveries as $do) {
            foreach ($do->items as $item) {
                $k = $item->product?->konversiDisplay($item->qty) ?? '-';
                $rows[] = [
                    'no' => $no++,
                    'tanggal' => \Carbon\Carbon::parse($do->delivery_date)->isoFormat('DD MMM YYYY'),
                    'no_sj' => $do->code,
                    'no_do' => $do->requestOrder?->code ?? '-',
                    'tujuan' => $do->owner?->name ?? '-',
                    'kode_barang' => $item->product?->code ?? '-',
                    'nama_barang' => $item->product?->name ?? '-',
                    'batch' => $item->sku ?? '-',
                    'qty_kirim' => $item->qty . ($k && $k !== '-' ? " ({$k})" : ''),
                    'satuan' => $item->product?->satuan ?? 'PCS',
                    'status' => ucfirst($do->status ?? '-'),
                    'keterangan' => '',
                ];
            }
        }

        return Pdf::loadView('exports.pdf.laporan-pengiriman', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Pengiriman.pdf');
    }

    public function pdfPicking(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $pickings = PickingList::with(['requestOrder.owner', 'items.product'])
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'created_at', $mulai, $selesai))
            ->orderBy('created_at')->get();

        $rows = [];
        $no = 1;
        foreach ($pickings as $pk) {
            foreach ($pk->items as $item) {
                $kOrd  = $item->product?->konversiDisplay($item->qty_to_pick) ?? '-';
                $kPick = $item->product?->konversiDisplay($item->qty_picked) ?? '-';
                $rows[] = [
                    'no' => $no++,
                    'tanggal' => $pk->created_at->isoFormat('DD MMM YYYY'),
                    'kode_picking' => $pk->code,
                    'kode_do' => $pk->deliveryOrder?->code ?? '-',
                    'tujuan' => $pk->requestOrder?->owner?->name ?? '-',
                    'kode_barang' => $item->product?->code ?? '-',
                    'nama_barang' => $item->product?->name ?? '-',
                    'lokasi' => $item->location ?? '-',
                    'qty_order' => $item->qty_to_pick . ($kOrd && $kOrd !== '-' ? " ({$kOrd})" : ''),
                    'qty_pick'  => $item->qty_picked . ($kPick && $kPick !== '-' ? " ({$kPick})" : ''),
                    'qty_pack'  => $item->qty_picked . ($kPick && $kPick !== '-' ? " ({$kPick})" : ''),
                    'status' => ucfirst($pk->status ?? '-'),
                    'picker' => $pk->picker?->name ?? '-',
                    'packer' => '-',
                    'keterangan' => $pk->notes ?? '',
                ];
            }
        }

        return Pdf::loadView('exports.pdf.laporan-picking', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Picking_Packing.pdf');
    }

    public function pdfAktifitas(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        // product.suppliers di-eager-load (sebelumnya lazy-load per baris)
        $query = ReportQuery::betweenDates(
            StockMovement::with(['product.suppliers']),
            'created_at', $mulai, $selesai
        );
        ReportQuery::preparePdf();
        ReportQuery::guardPdfRows((clone $query)->count());
        $movements = $query->orderBy('created_at')->get();

        $refs = ReportQuery::resolveReferences($movements);

        $movements = $movements
            ->map(function ($m) use ($refs) {
                $m->jenis    = $m->qty_in > 0 ? 'Penerimaan' : 'Pengiriman';
                $m->doc_code = ReportQuery::ref($refs, $m)?->code ?? '-';
                $m->pic = optional($m->product?->suppliers)->pluck('pic_supplier')?->filter()->implode(', ');
                $m->lokasi   = $m->product?->lokasi;
                $m->status   = $m->type;
                $m->qty      = max($m->qty_in ?? 0, $m->qty_out ?? 0);

                return $m;
            });

        return Pdf::loadView('exports.pdf.laporan-aktifitas', compact('movements', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Aktifitas_Gudang.pdf');
    }

    public function pdfPembelianBarang(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $pembelians = Pembelian::with(['supplier', 'pembelianProducts.product'])
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'created_at', $mulai, $selesai))
            ->orderBy('created_at')->get();

        $rows = [];
        $no = 1;
        foreach ($pembelians as $p) {
            foreach ($p->pembelianProducts as $pp) {
                $k = $pp->product?->konversiDisplay($pp->qty) ?? '-';
                $rows[] = [
                    'no' => $no++,
                    'tanggal' => $p->created_at->isoFormat('DD MMM YYYY'),
                    'kode_po' => $p->code,
                    'supplier' => $p->supplier?->name ?? '-',
                    'kode_barang' => $pp->product?->code ?? '-',
                    'nama_barang' => $pp->product?->name ?? '-',
                    'qty' => $pp->qty . ($k && $k !== '-' ? " ({$k})" : ''),
                    'satuan' => $pp->product?->satuan ?? 'PCS',
                    'harga_satuan' => $pp->harga_beli,
                    'total_harga' => $pp->subtotal,
                    'status' => ucfirst($p->status ?? '-'),
                    'keterangan' => '',
                ];
            }
        }

        return Pdf::loadView('exports.pdf.laporan-pembelian', compact('rows', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Pembelian_Barang.pdf');
    }

    public function pdfFakturPembelian($id)
    {
        $settings = $this->getSettings();

        $pembelian = Pembelian::with([
            'supplier',
            'pembelianProducts.product',
            'pembelianTransaction',
        ])->findOrFail($id);

        $paymentHistory = $pembelian->pembelianTransaction?->payment_history ?? [];

        return Pdf::loadView('exports.pdf.faktur-pembelian', compact('pembelian', 'paymentHistory', 'settings'))
            ->setPaper('a4', 'portrait')
            ->stream('Faktur_Pembelian-' . $pembelian->code . '.pdf');
    }

    public function pdfOpname(Request $request)
    {
        [$mulai, $selesai] = $this->dateRange($request);
        $settings = $this->getSettings();

        $adjustments = StockAdjustment::with(['product', 'stock'])
            ->tap(fn ($q) => \App\Support\ReportQuery::betweenDates($q, 'adjustment_date', $mulai, $selesai))
            ->orderBy('adjustment_date')->get();

        return Pdf::loadView('exports.pdf.laporan-opname', compact('adjustments', 'settings', 'mulai', 'selesai'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Stock_Opname.pdf');
    }

    public function pdfPergerakan(Request $request)
    {
        $settings = $this->getSettings();

        // Min stok gudang: hasil 3 bulan (atau default manual) + adjustment aktif (sumber sama dengan PO).
        $minimums = app(\App\Services\MinimumStockCalculator::class)->forWarehouse();

        $movementStats = StockMovement::selectRaw('product_id, SUM(qty_out) as total_out, MIN(created_at) as first_date, MAX(created_at) as last_date')
            ->groupBy('product_id')->get()->keyBy('product_id');

        // Per PRODUK dengan stok fisik = SUM(stocks.qty) semua batch (bukan per baris batch)
        $rows = Product::with('category')
            ->withSum('stocks as stock_qty', 'qty')
            ->whereHas('stocks')
            ->orderBy('code')
            ->get()
            ->map(function ($p) use ($movementStats, $minimums) {
            $s = (object) ['product_id' => $p->id, 'product' => $p, 'qty' => (int) ($p->stock_qty ?? 0)];
            $stat       = $movementStats[$s->product_id] ?? null;
            $totalOut   = (int) ($stat?->total_out ?? 0);
            $months     = max(1, (int) \Carbon\Carbon::parse($stat?->first_date ?? now())->diffInMonths(now()) + 1);
            $avgKeluar  = round($totalOut / $months, 1);
            $hariTanpa  = $stat ? now()->diffInDays(\Carbon\Carbon::parse($stat->last_date)) : 0;
            $minStok    = (int) ($minimums[$s->product_id]['min_final'] ?? ($s->product?->min_stock ?? 0));
            $qty        = $s->qty ?? 0;
            $qtyReorder = $qty <= $minStok ? max(0, $minStok * 2 - $qty) : 0;
            $kStok      = $s->product?->konversiDisplay($qty) ?? '-';
            $kReorder   = $s->product?->konversiDisplay($qtyReorder) ?? '-';

            return [
                'kode_barang'   => $s->product?->code ?? '-',
                'nama_barang'   => $s->product?->name ?? '-',
                'stok'          => $qty . ($kStok && $kStok !== '-' ? " ({$kStok})" : ''),
                'avg_keluar'    => $avgKeluar,
                'hari_tanpa'    => $hariTanpa,
                'kategori'      => $avgKeluar >= 10 ? 'Fast Moving' : ($avgKeluar >= 3 ? 'Medium Moving' : 'Slow Moving'),
                'status_stok'   => $qty > $minStok ? 'Aman' : ($qty > 0 ? 'Kritis' : 'Habis'),
                'min_stok'      => $minStok,
                'saran_reorder' => $qty <= $minStok ? 'Ya' : 'Tidak',
                'qty_reorder'   => $qty <= $minStok ? ($qtyReorder . ($kReorder && $kReorder !== '-' ? " ({$kReorder})" : '')) : 0,
                'keterangan'    => '',
            ];
        })->values()->all();

        return Pdf::loadView('exports.pdf.laporan-pergerakan', compact('rows', 'settings'))
            ->setPaper('a4', 'landscape')->stream('Laporan_Pergerakan_Stok.pdf');
    }

    // ── Excel Methods (new) ──────────────────────────────────────────────────

    public function exportLaporanPO(Request $request)
    {
        return Excel::download(new LaporanPOExport($request), ReportMeta::fileNameFor($request, 'PO'));
    }

    public function exportPR(Request $request)
    {
        return Excel::download(new LaporanPRExport($request), ReportMeta::fileNameFor($request, 'PR-Toko'));
    }

    public function exportBarangMasuk(Request $request)
    {
        return Excel::download(new LaporanBarangMasukExport($request), ReportMeta::fileNameFor($request, 'Barang-Masuk'));
    }

    public function exportBarangKeluar(Request $request)
    {
        return Excel::download(new LaporanBarangKeluarExport($request), ReportMeta::fileNameFor($request, 'Barang-Keluar'));
    }

    public function exportPenerimaanBarang(Request $request)
    {
        return Excel::download(new LaporanPenerimaanBarangExport($request), ReportMeta::fileNameFor($request, 'Penerimaan-Barang'));
    }

    public function exportPengiriman(Request $request)
    {
        return Excel::download(new LaporanPengirimanExport($request), ReportMeta::fileNameFor($request, 'Pengiriman-Barang'));
    }

    public function exportPickingPacking(Request $request)
    {
        return Excel::download(new LaporanPickingPackingExport($request), ReportMeta::fileNameFor($request, 'Picking-Packing'));
    }

    public function exportAktifitas(Request $request)
    {
        return Excel::download(new LaporanAktifitasExport($request), ReportMeta::fileNameFor($request, 'Aktivitas-Gudang'));
    }

    public function exportPembelianBarang(Request $request)
    {
        return Excel::download(new LaporanPembelianBarangExport($request), ReportMeta::fileNameFor($request, 'Pembelian-Barang'));
    }

    public function exportPergerakan(Request $request)
    {
        return Excel::download(new LaporanPergerakanExport($request), ReportMeta::fileNameFor($request, 'Pergerakan-Stok', now()));
    }

    public function pdfOutletMinimalStock(Request $request)
    {
        return $this->outletPdf($request, 'minimumStock', 'exports.pdf.outlet.minimal-stock', 'Laporan_Outlet_Minimal_Stock.pdf');
    }

    public function pdfOutletPenjualan(Request $request)
    {
        return $this->outletPdf($request, 'sales', 'exports.pdf.outlet.penjualan', 'Laporan_Outlet_Penjualan.pdf');
    }

    public function pdfOutletRafaksi(Request $request)
    {
        return $this->outletPdf($request, 'rafaksi', 'exports.pdf.outlet.rafaksi', 'Laporan_Outlet_Rafaksi.pdf');
    }

    public function pdfOutletRetur(Request $request)
    {
        return $this->outletPdf($request, 'returns', 'exports.pdf.outlet.retur', 'Laporan_Outlet_Retur.pdf');
    }

    public function pdfOutletAllStock(Request $request)
    {
        return $this->outletPdf($request, 'allStock', 'exports.pdf.outlet.all-stock', 'Laporan_Outlet_All_Stock.pdf');
    }

    protected function outletPdf(Request $request, string $method, string $view, string $filename)
    {
        $data = app(OutletLaporanService::class)->{$method}($request);
        $data['settings'] = $this->getSettings();

        return Pdf::loadView($view, $data)
            ->setPaper('a4', 'landscape')
            ->stream($filename);
    }
}