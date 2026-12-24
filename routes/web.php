<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CartUserController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CashierPrintController;
use App\Http\Controllers\CashierSessionController;
use App\Http\Controllers\CashierSlipController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DbSyncStatusController;
use App\Http\Controllers\DeficitStockController;
use App\Http\Controllers\ExpiredStockController;
use App\Http\Controllers\KasController;
use App\Http\Controllers\LaporanController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\OtherIncomeCategoryController;
use App\Http\Controllers\OtherIncomeController;
use App\Http\Controllers\OutletController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\PembelianController;
use App\Http\Controllers\PengeluaranController;
use App\Http\Controllers\PenjualanController;
use App\Http\Controllers\PriceCheckerController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductMinimumAdjustmentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\RefundPembelianController;
use App\Http\Controllers\RefundPenjualanController;
use App\Http\Controllers\RequestOrderController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SalesmanController;
use App\Http\Controllers\SliderController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\WishlistController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

// Public in-store product price and promotion checker. The kiosk does not
// require a customer account; the optional outlet_id keeps the result tied to
// the store where the checker is installed.
Route::get('/price-checker', [PriceCheckerController::class, 'index'])->name('price-checker.index');
Route::get('/price-checker/lookup', [PriceCheckerController::class, 'lookup'])
    ->middleware('throttle:60,1,pricechecker')
    ->name('price-checker.lookup');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['role:admin-gudang|staff-outlet|kasir|owner|superadmin'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/db-sync/status', DbSyncStatusController::class)
        ->middleware('role:admin-gudang|owner|superadmin')
        ->name('db-sync.status');
    Route::get('/db-sync/progress', [DbSyncStatusController::class, 'progress'])
        ->middleware('role:admin-gudang|owner|superadmin')
        ->name('db-sync.progress');
    Route::get('/db-sync/conflict', [DbSyncStatusController::class, 'conflict'])
        ->middleware('role:admin-gudang|owner|superadmin')
        ->name('db-sync.conflict');
    Route::middleware('role:owner|superadmin')->group(function () {
        Route::post('/db-sync/run', [DbSyncStatusController::class, 'run'])->name('db-sync.run');
        Route::post('/db-sync/cancel', [DbSyncStatusController::class, 'cancel'])->name('db-sync.cancel');
        Route::post('/db-sync/resolve', [DbSyncStatusController::class, 'resolve'])->name('db-sync.resolve');
        Route::post('/db-sync/resolve-all', [DbSyncStatusController::class, 'resolveAll'])->name('db-sync.resolve-all');
    });
    Route::get('/setting', [DashboardController::class, 'setting'])->name('setting');
    Route::post('/setting-store', [DashboardController::class, 'store'])->name('setting.store');
    Route::get('/get-customer/{penjualan_id}', [CustomerController::class, 'getCustomer']);
    Route::get('/get-penjualan/{outlet_id}', [PenjualanController::class, 'getPenjualan']);
    Route::get('/penjualan-detail/{penjualan_id}/items', [PenjualanController::class, 'getItems']);
    Route::get('/penjualan/data', [PenjualanController::class, 'getIndexData'])->name('penjualan.index.data');
    Route::get('/penjualan/reprint-search', [PenjualanController::class, 'reprintSearch'])->name('penjualan.reprint-search');
    Route::resource('/penjualan', PenjualanController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
    Route::get('/penjualan/{penjualan}/print', [PenjualanController::class, 'print'])->name('penjualan.print');
    Route::get('/qz/certificate', [\App\Http\Controllers\QzSignController::class, 'certificate'])->name('qz.certificate');
    Route::post('/qz/sign', [\App\Http\Controllers\QzSignController::class, 'sign'])->name('qz.sign');
    Route::get('/refundPenjualan/invoices', [RefundPenjualanController::class, 'invoices'])->name('refundPenjualan.invoices');
    Route::get('/refundPenjualan/products', [RefundPenjualanController::class, 'products'])->name('refundPenjualan.products');
    Route::get('/refundPenjualan/stocks', [RefundPenjualanController::class, 'stocks'])->name('refundPenjualan.stocks');
    Route::resource('/refundPenjualan', RefundPenjualanController::class)->only(['index', 'create', 'store', 'show']);
    Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
    Route::post('/cart', [CartController::class, 'store'])->name('cart.store');
    Route::post('/cart-change-qty', [CartController::class, 'changeQty'])->name('cart.change-qty');
    Route::post('/cart/destroy', [CartController::class, 'destroy'])->name('cart.destroy');
    Route::delete('/cart-empty', [CartController::class, 'empty'])->name('cart.empty');
    Route::post('/wishlist-pos', [CartController::class, 'addToWishlist'])->name('wishlist-pos.store');
    Route::get('/wishlist-pos/{outlet_id}', [CartController::class, 'getWishlist'])->name('wishlist-pos.index');
    Route::post('/wishlist/move-to-cart', [CartController::class, 'moveToCart'])->name('wishlist.move-to-cart');
    Route::get('/get-pembelian/{outlet_id}', [PembelianController::class, 'getPembelian']);
    Route::get('/pembelian-detail/{pembelian_id}/items', [PembelianController::class, 'getItems']);

    Route::get('/kasir', [UserController::class, 'kasir'])->name('kasir.index');
    Route::get('/cashier-sessions/history', [CashierSessionController::class, 'history'])->name('cashier.history');
    Route::match(['get', 'post'], '/cashier/print/products', [CashierPrintController::class, 'products'])->name('cashier.print.products');
    Route::get('/cashier/print/vouchers', [CashierPrintController::class, 'vouchers'])->name('cashier.print.vouchers');
    Route::post('/outlet/{outlet}/cashier/open', [CashierSessionController::class, 'open'])->name('cashier.open');
    Route::post('/cashier-sessions/{cashierSession}/change-shift', [CashierSessionController::class, 'changeShift'])->name('cashier.change-shift');
    Route::post('/cashier-sessions/{cashierSession}/drawer-entry', [CashierSessionController::class, 'entry'])->name('cashier.drawer-entry');
    Route::post('/cashier-sessions/{cashierSession}/close', [CashierSessionController::class, 'close'])->name('cashier.close');
    Route::put('/cashier-sessions/{cashierSession}/close', [CashierSessionController::class, 'update'])->name('cashier.update-close');
    Route::get('/cashier-sessions/{cashierSession}/close-difference', [CashierSessionController::class, 'closeDifference'])->name('cashier.close-difference');
    Route::get('/cashier-entries/{entry}/print-bon', [CashierSlipController::class, 'bon'])->name('cashier.print-bon');
    Route::get('/cashier-sessions/{cashierSession}/print-close', [CashierSlipController::class, 'close'])->name('cashier.print-close');
    Route::resource('/customer', CustomerController::class);
    Route::resource('/kas', KasController::class);
    Route::resource('/payment', PaymentMethodController::class);
    // Master Kresek: daftar aktif untuk layar kasir (semua role), CRUD hanya superadmin & staff-outlet.
    Route::get('/kresek/active', [\App\Http\Controllers\KresekController::class, 'active'])->name('kresek.active');
    Route::resource('/kresek', \App\Http\Controllers\KresekController::class)
        ->except(['show'])
        ->middleware('role:superadmin|staff-outlet');
    Route::get('/outlet/{outlet}/products', [ProductController::class, 'outletProducts'])
        ->middleware('throttle:120,1,search')
        ->name('outlet.products');
    Route::resource('/outlet', OutletController::class);
    Route::get('/outlet/{outlet_id}/kas', [OutletController::class, 'getKas']);
    Route::resource('/supplier', SupplierController::class);
    Route::resource('/salesman', SalesmanController::class);
    Route::resource('/category', CategoryController::class);
    Route::get('/category-product', [CategoryController::class, 'indexProduct'])->name('category.product.index');
    Route::get('/category-product-create', [CategoryController::class, 'createProduct'])->name('category.product.create');
    Route::get('/category-product/{category}/edit', [CategoryController::class, 'editProduct'])->name('category.product.edit');

    Route::get('/product/minimum-adjustment/products', [ProductMinimumAdjustmentController::class, 'products'])
        ->name('product.minimum-adjustment.products');
    Route::post('/product/minimum-adjustment', [ProductMinimumAdjustmentController::class, 'store'])
        ->name('product.minimum-adjustment.store');
    // Cek barcode langsung dari form (harus sebelum resource agar tidak ketangkap /product/{product})
    Route::get('/product/check-barcode', [ProductController::class, 'checkBarcode'])
        ->middleware('throttle:120,1')
        ->name('product.check-barcode');
    // Saran barcode buatan sendiri (awalan huruf + nomor urut)
    Route::get('/product/suggest-barcode', [ProductController::class, 'suggestBarcode'])
        ->middleware('throttle:120,1')
        ->name('product.suggest-barcode');
    Route::resource('/product', ProductController::class);

    // Stok Gudang: staff-outlet hanya boleh melihat (index), tidak boleh aksi lain (show/destroy/dll)
    Route::resource('/stock', StockController::class)->only(['index'])->middleware('role:superadmin|admin-gudang|owner|staff-outlet');
    Route::resource('/stock', StockController::class)->except(['index'])->middleware('role:superadmin|admin-gudang|owner');
    Route::get('/outlet-prices/export', [App\Http\Controllers\OutletPriceController::class, 'exportMaster'])->name('outlet-prices.export');
    // Diskon Toko massal (alat bantu; hanya menulis disc_toko_* pada aturan harga yang sudah ada)
    Route::get('/outlet-prices-bulk/store-discount/options', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'options'])->name('outlet-prices.store-discount.options');
    Route::post('/outlet-prices-bulk/store-discount/preview', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'preview'])->name('outlet-prices.store-discount.preview');
    Route::post('/outlet-prices-bulk/store-discount/export', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'export'])->name('outlet-prices.store-discount.export');
    Route::post('/outlet-prices-bulk/store-discount/apply', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'apply'])->name('outlet-prices.store-discount.apply');
    Route::get('/outlet-prices-bulk/store-discount/schedules', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'schedules'])->name('outlet-prices.store-discount.schedules');
    Route::post('/outlet-prices-bulk/store-discount/schedules/run-due', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'runDue'])->name('outlet-prices.store-discount.run-due');
    Route::post('/outlet-prices-bulk/store-discount/schedules/{schedule}/cancel', [App\Http\Controllers\OutletPriceStoreDiscountController::class, 'cancel'])->name('outlet-prices.store-discount.cancel');
    Route::post('/outlet-prices-promos/preview', [App\Http\Controllers\OutletPricePromoController::class, 'preview'])->name('outlet-prices.promos.preview');
    Route::post('/outlet-prices-promos', [App\Http\Controllers\OutletPricePromoController::class, 'store'])->name('outlet-prices.promos.store');
    Route::delete('/outlet-prices-promos/{promo}', [App\Http\Controllers\OutletPricePromoController::class, 'destroy'])->name('outlet-prices.promos.destroy');
    Route::resource('/outlet-prices', App\Http\Controllers\OutletPriceController::class)->except(['show']);
    Route::post('/outlet-prices/products', [App\Http\Controllers\OutletPriceController::class, 'storeProduct'])->name('outlet-prices.products.store');
    Route::get('/outlet-prices/products/search', [App\Http\Controllers\OutletPriceController::class, 'searchProducts'])->middleware('throttle:120,1,search')->name('outlet-prices.products.search');
    Route::get('/outlet-prices/existing', [App\Http\Controllers\OutletPriceController::class, 'existingRule'])->name('outlet-prices.existing');
    Route::get('/outlet-prices/preview-hpp', [App\Http\Controllers\OutletPriceController::class, 'previewHpp'])->name('outlet-prices.preview-hpp');
    Route::get('/outlet-prices/products/{product}', [App\Http\Controllers\OutletPriceController::class, 'editProduct'])->whereNumber('product')->name('outlet-prices.products.show');
    Route::put('/outlet-prices/products/{product}', [App\Http\Controllers\OutletPriceController::class, 'updateProduct'])->whereNumber('product')->name('outlet-prices.products.update');
    Route::patch('/outlet-prices/products/{product}/inline', [App\Http\Controllers\OutletPriceController::class, 'inlineUpdateProduct'])->whereNumber('product')->name('outlet-prices.products.inline');
    Route::get('/outlet-prices/{outletPrice}/hpp-history', [App\Http\Controllers\OutletPriceController::class, 'hppHistory'])->name('outlet-prices.hpp-history');
    Route::post('/outlet-prices/{outletPrice}/touch', [App\Http\Controllers\OutletPriceController::class, 'touch'])->name('outlet-prices.touch');
    Route::get('/outlet-purchases/data', [App\Http\Controllers\OutletPurchaseController::class, 'getIndexData'])->name('outlet-purchases.index.data');
    Route::post('/outlet-purchases/{outletPurchase}/receive', [App\Http\Controllers\OutletPurchaseController::class, 'receive'])->name('outlet-purchases.receive');
    Route::get('/outlet-purchases/{outletPurchase}/cek-barang', [App\Http\Controllers\OutletPurchaseController::class, 'cekBarang'])->name('outlet-purchases.cek-barang');
    Route::post('/outlet-purchases/{outletPurchase}/autosave-header', [App\Http\Controllers\OutletPurchaseController::class, 'autosaveHeader'])->name('outlet-purchases.autosave-header');
    Route::post('/outlet-purchases/{outletPurchase}/items', [App\Http\Controllers\OutletPurchaseController::class, 'autosaveItem'])->name('outlet-purchases.autosave-item');
    Route::delete('/outlet-purchases/{outletPurchase}/items/{item}', [App\Http\Controllers\OutletPurchaseController::class, 'destroyItem'])->name('outlet-purchases.destroy-item');
    Route::get('/outlet-purchases/{outletPurchase}/print', [App\Http\Controllers\OutletPurchaseController::class, 'print'])->name('outlet-purchases.print');
    Route::post('/outlet-purchases/{outletPurchase}/finish', [App\Http\Controllers\OutletPurchaseController::class, 'finish'])->name('outlet-purchases.finish');
    Route::resource('/outlet-purchases', App\Http\Controllers\OutletPurchaseController::class)->only(['index', 'create', 'show', 'edit', 'destroy']);
    Route::get('/owner-stock-kartu', [App\Http\Controllers\OwnerStockController::class, 'kartu'])->name('owner-stocks.kartu');
    Route::get('/owner-stock-kartu/data', [App\Http\Controllers\OwnerStockController::class, 'getKartuData'])->name('owner-stocks.kartu.data');
    Route::get('/owner-stock-kartu/search', [App\Http\Controllers\OwnerStockController::class, 'searchKartuProducts'])->middleware('throttle:120,1,search')->name('owner-stocks.kartu.search');
    Route::get('/owner-stock-opname', [App\Http\Controllers\OwnerStockController::class, 'opname'])->name('owner-stock-opname');
    Route::get('/owner-stock-opname/data', [App\Http\Controllers\OwnerStockController::class, 'getOpnameData'])->name('owner-stock-opname.data');
    Route::get('/owner-stock-opname/search', [App\Http\Controllers\OwnerStockController::class, 'searchOpnameProducts'])->middleware('throttle:120,1,opnamesearch')->name('owner-stock-opname.search');
    Route::post('/owner-stock-opname/save', [App\Http\Controllers\OwnerStockController::class, 'saveOpname'])->name('owner-stock-opname.save');
    Route::post('/owner-stocks/adjust', [App\Http\Controllers\OwnerStockController::class, 'adjustTotal'])->name('owner-stocks.adjust');

    // Set Stock (isi / koreksi stok toko dengan scan barcode): hanya superadmin + staff-outlet.
    Route::middleware('role:superadmin|staff-outlet')->prefix('set-stock')->name('set-stock.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SetStockController::class, 'index'])->name('index');
        Route::get('/scan', [\App\Http\Controllers\SetStockController::class, 'scan'])->middleware('throttle:240,1,setstockscan')->name('scan');
        Route::get('/search', [\App\Http\Controllers\SetStockController::class, 'search'])->middleware('throttle:240,1,setstocksearch')->name('search');
        Route::get('/draft', [\App\Http\Controllers\SetStockController::class, 'draft'])->name('draft');
        Route::get('/export', [\App\Http\Controllers\SetStockController::class, 'export'])->middleware('throttle:20,1,setstockexport')->name('export');
        Route::post('/item', [\App\Http\Controllers\SetStockController::class, 'storeItem'])->name('item.store');
        Route::delete('/item/{item}', [\App\Http\Controllers\SetStockController::class, 'destroyItem'])->name('item.destroy');
        Route::post('/save', [\App\Http\Controllers\SetStockController::class, 'save'])->middleware('throttle:10,1,setstocksave')->name('save');
    });

    // Stok Minus (penjualan melebihi stok sistem): hanya admin outlet / owner / superadmin.
    Route::middleware('role:superadmin|owner|staff-outlet')->group(function () {
        Route::get('/stok-minus', [DeficitStockController::class, 'index'])->name('deficit-stocks.index');
        Route::get('/stok-minus/penjualan', [DeficitStockController::class, 'oversold'])->name('deficit-stocks.oversold');
        Route::post('/stok-minus/{ownerStock}/tutup', [DeficitStockController::class, 'close'])->name('deficit-stocks.close');
        // Stok Expired: batch expired / akan expired + musnahkan (write-off).
        Route::get('/stok-expired', [ExpiredStockController::class, 'index'])->name('expired-stocks.index');
        Route::post('/stok-expired/{ownerStock}/musnahkan', [ExpiredStockController::class, 'writeOff'])->name('expired-stocks.write-off');
    });
    Route::get('/voucher/lookup', [VoucherController::class, 'lookup'])->name('voucher.lookup');
    Route::get('/voucher/options', [VoucherController::class, 'options'])->name('voucher.options');
    Route::get('/campaign/create', [CampaignController::class, 'create'])->name('campaign.create');
    Route::get('/campaign/products/search', [CampaignController::class, 'searchProducts'])->middleware('throttle:120,1,search')->name('campaign.products.search');
    Route::get('/campaign/products/scan', [CampaignController::class, 'scanProduct'])->middleware('throttle:120,1,search')->name('campaign.products.scan');
    Route::post('/campaign', [CampaignController::class, 'store'])->name('campaign.store');
    Route::get('/campaign/{type}/{id}/edit', [CampaignController::class, 'edit'])
        ->whereIn('type', ['voucher', 'promotion'])
        ->name('campaign.edit');
    Route::put('/campaign/{type}/{id}', [CampaignController::class, 'update'])
        ->whereIn('type', ['voucher', 'promotion'])
        ->name('campaign.update');
    Route::get('/voucher/data', [VoucherController::class, 'getIndexData'])->name('voucher.index.data');
    Route::resource('/voucher', VoucherController::class);
    Route::resource('/promotion', PromotionController::class)->except(['show']);
    Route::resource('/slider', SliderController::class);

    Route::resource('/pengeluaran', PengeluaranController::class);

    // Pendapatan Lain / Other Income (pemasukan di luar penjualan kasir). Semua role boleh mengakses; staff-outlet dan kasir
    // dibatasi ke outlet sendiri di controller. Kategori dan nominal Listing: hanya superadmin dan owner (K11).
    Route::middleware('role:superadmin|owner')
        ->prefix('other-income/categories')
        ->name('other-income.categories.')
        ->group(function () {
            Route::get('/', [OtherIncomeCategoryController::class, 'index'])->name('index');
            Route::post('/', [OtherIncomeCategoryController::class, 'store'])->name('store');
            Route::put('/listing-nominal', [OtherIncomeCategoryController::class, 'updateListingNominal'])->name('listing-nominal');
            Route::put('/{otherIncomeCategory}', [OtherIncomeCategoryController::class, 'update'])->whereNumber('otherIncomeCategory')->name('update');
            Route::delete('/{otherIncomeCategory}', [OtherIncomeCategoryController::class, 'destroy'])->whereNumber('otherIncomeCategory')->name('destroy');
        });
    Route::prefix('other-income')->name('other-income.')->group(function () {
        Route::get('/', [OtherIncomeController::class, 'index'])->name('index');
        Route::get('/export', [OtherIncomeController::class, 'export'])->name('export');
        Route::get('/create', [OtherIncomeController::class, 'create'])->name('create');
        Route::get('/products/search', [OtherIncomeController::class, 'searchProducts'])->middleware('throttle:120,1,search')->name('products.search');
        Route::post('/', [OtherIncomeController::class, 'store'])->name('store');
        Route::get('/{otherIncome}/edit', [OtherIncomeController::class, 'edit'])->whereNumber('otherIncome')->name('edit');
        Route::put('/{otherIncome}', [OtherIncomeController::class, 'update'])->whereNumber('otherIncome')->name('update');
        Route::delete('/{otherIncome}', [OtherIncomeController::class, 'destroy'])->whereNumber('otherIncome')->name('destroy');
    });
    Route::get('/pembelian/cek-stok-produk', [PembelianController::class, 'getAllProducts'])->name('pembelian.all-products');
    Route::get('pembelian/data', [PembelianController::class, 'getIndexData'])->name('pembelian.index.data');
    Route::get('pembelian/penerimaan/data', [PembelianController::class, 'getPenerimaanIndexData'])->name('pembelian.penerimaan.index.data');
    Route::post('pembelian/draft', [PembelianController::class, 'createDraft'])->name('pembelian.draft');
    Route::resource('/pembelian', PembelianController::class);
    Route::prefix('pembelian/{pembelian}')->group(function () {
        Route::post('autosave-header', [PembelianController::class, 'autosaveHeader'])->name('pembelian.autosave-header');
        Route::post('items', [PembelianController::class, 'autosaveItem'])->name('pembelian.autosave-item');
        Route::delete('items/{item}', [PembelianController::class, 'destroyItem'])->name('pembelian.destroy-item');
        Route::post('finish', [PembelianController::class, 'finish'])->name('pembelian.finish');
    });

    Route::post('/pembelian/{pembelian}/owner-approve', [PembelianController::class, 'approveOwner'])->name('pembelian.owner-approve');
    Route::post('/pembelian/{pembelian}/owner-reject', [PembelianController::class, 'rejectOwner'])->name('pembelian.owner-reject');
    Route::get('/pembelian/{pembelian}/pembayaran/edit', [PembelianController::class, 'editPembayaran'])->name('pembelian.pembayaran.edit');
    Route::put('/pembelian/{pembelian}/pembayaran', [PembelianController::class, 'updatePembayaran'])->name('pembelian.pembayaran.update');
    Route::get('/pembelian/{pembelian}/publish', [PembelianController::class, 'publish'])->name('pembelian.publish');

    Route::get('/penerimaan', [PembelianController::class, 'penerimaanIndex'])->name('penerimaan.index');
    Route::get('/pembelian/{pembelian}/penerimaan', [PembelianController::class, 'penerimaan'])->name('pembelian.penerimaan');
    Route::post('/pembelian/{pembelian}/penerimaan', [PembelianController::class, 'storePenerimaan'])->name('pembelian.store-penerimaan');
    Route::post('/pembelian/{pembelian}/update-penerimaan', [PembelianController::class, 'updatePenerimaan'])->name('pembelian.update-penerimaan');
    Route::post('/pembelian/{pembelian}/penerimaan/save-item', [PembelianController::class, 'savePenerimaanItem'])
        ->name('pembelian.penerimaan.save-item');
    Route::post('/pembelian/{pembelian}/penerimaan/update-expired', [PembelianController::class, 'updatePenerimaanExpired'])
        ->name('pembelian.penerimaan.update-expired');
    Route::post('/pembelian/{pembelian}/penerimaan/cancel-item', [PembelianController::class, 'cancelPenerimaanItem'])
        ->name('pembelian.penerimaan.cancel-item');

    Route::get('/pembelian/{pembelian}/print', [PembelianController::class, 'print'])->name('pembelian.print');
    Route::get('/pembelian/{id}/destroy', [PembelianController::class, 'stockDestroy'])->name('pembelian.stock.destroy');
    Route::get('/supplier/{supplier}/products', [App\Http\Controllers\PembelianController::class, 'getProductsBySupplier'])->name('supplier.products');

    Route::get('/retur/supplier/{supplier}/products', [RefundPembelianController::class, 'getSupplierProducts'])->name('retur.supplier.products');
    Route::get('/retur/outlet/{outlet}/products', [RefundPembelianController::class, 'getOutletProducts'])->name('retur.outlet.products');

    Route::get('/refundPembelian/{refundPembelian}/terima', [RefundPembelianController::class, 'terimaForm'])->name('refundPembelian.terima.form');
    Route::post('/refundPembelian/{refundPembelian}/terima', [RefundPembelianController::class, 'terima'])->name('refundPembelian.terima');

    Route::resource('/refundPembelian', RefundPembelianController::class);

    Route::get('/laporan', [LaporanController::class, 'index'])->name('laporan.index');
    Route::get('/laporan/outlet', [LaporanController::class, 'indexOutlet'])->name('laporan.outlet.index');
    Route::get('/laporan/outlet/minimal-stock', [LaporanController::class, 'exportOutletMinimalStock'])->name('laporan.outlet.minimal-stock')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/penjualan', [LaporanController::class, 'exportOutletPenjualan'])->name('laporan.outlet.penjualan')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/sell-out-brand', [LaporanController::class, 'exportOutletSellOutBrand'])->name('laporan.outlet.sell-out-brand')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/kassa', [LaporanController::class, 'exportOutletKassa'])->name('laporan.outlet.kassa')->middleware(['role:superadmin|owner|staff-outlet', 'throttle:10,1']);
    Route::get('/laporan/outlet/rafaksi', [LaporanController::class, 'exportOutletRafaksi'])->name('laporan.outlet.rafaksi')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/retur', [LaporanController::class, 'exportOutletRetur'])->name('laporan.outlet.retur')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/all-stock', [LaporanController::class, 'exportOutletAllStock'])->name('laporan.outlet.all-stock')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/stok-harian', \App\Http\Controllers\LaporanStokHarianController::class)->name('laporan.outlet.stok-harian')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/preview/{report}', [\App\Http\Controllers\LaporanPreviewController::class, 'show'])->name('laporan.outlet.preview')->middleware('throttle:20,1');
    Route::get('/laporan/outlet/stok-harian/brands', [\App\Http\Controllers\LaporanStokHarianController::class, 'brands'])->name('laporan.outlet.stok-harian.brands')->middleware('throttle:120,1,search');
    Route::get('/laporan/outlet/product-list', [LaporanController::class, 'exportOutletProductList'])->name('laporan.outlet.product-list')->middleware('throttle:10,1');
    Route::get('/laporan/outlet/product-folders', [LaporanController::class, 'outletProductFolders'])->name('laporan.outlet.product-folders');
    Route::get('/laporan/pembelian/{id?}', [LaporanController::class, 'exportPembelian'])->name('laporan.pembelian');
    Route::get('/laporan/pickinglist/{id?}', [LaporanController::class, 'exportPickingList'])->name('laporan.pickinglist');
    Route::get('/laporan/request-order/{id?}', [LaporanController::class, 'exportRequestOrder'])->name('laporan.request-order');
    Route::get('/laporan/delivery-order/{id?}', [LaporanController::class, 'exportDeliveryOrder'])->name('laporan.delivery-order');
    Route::get('/laporan/kartu-stok/{id?}', [LaporanController::class, 'exportKartuStok'])->name('laporan.kartu-stok');
    Route::get('/laporan/stock-opname', [LaporanController::class, 'exportStockOpname'])->name('laporan.stock-opname')->middleware('throttle:10,1');
    Route::get('/laporan/penerimaan/{pembelian}/{type?}', [LaporanController::class, 'exportPenerimaan'])->name('laporan.penerimaan');

    Route::get('/laporan/pembelian-supplier', [LaporanController::class, 'exportPembelianSupplier'])->name('laporan.pembelian-supplier')->middleware('throttle:10,1');
    Route::get('/laporan/penjualan', [LaporanController::class, 'exportPenjualan'])->name('laporan.penjualan')->middleware('throttle:10,1');
    Route::get('/laporan/penjualan-kasir', [LaporanController::class, 'exportPenjualanKasir'])->name('laporan.penjualan-kasir')->middleware('throttle:10,1');
    Route::get('/laporan/penjualan-supplier', [LaporanController::class, 'exportPenjualanSupplier'])->name('laporan.penjualan-supplier')->middleware('throttle:10,1');
    Route::get('/laporan/stock', [LaporanController::class, 'exportStock'])->name('laporan.stock')->middleware('throttle:10,1');
    Route::get('/laporan/pengeluaran', [LaporanController::class, 'exportPengeluaran'])->name('laporan.pengeluaran');
    Route::get('/laporan/labarugi', [LaporanController::class, 'exportLabaRugi'])->name('laporan.labarugi');

    // Request Orders
    Route::get('request-orders/data', [RequestOrderController::class, 'getIndexData'])->name('request-orders.index.data');
    Route::resource('request-orders', App\Http\Controllers\RequestOrderController::class);
    Route::post('request-orders/{requestOrder}/update-stocks', [App\Http\Controllers\RequestOrderController::class, 'updateStocks'])->name('request-orders.update-stocks');
    Route::get('request-orders/{requestOrder}/verify', [App\Http\Controllers\RequestOrderController::class, 'verify'])->name('request-orders.verify');
    Route::post('request-orders/{requestOrder}/verify', [App\Http\Controllers\RequestOrderController::class, 'processVerification'])->name('request-orders.process-verification');

    Route::get('request-orders/{requestOrder}/process', [App\Http\Controllers\RequestOrderController::class, 'processView'])->name('request-orders.process');
    Route::post('request-orders/{requestOrder}/scan-pick', [App\Http\Controllers\RequestOrderController::class, 'scanPick'])->name('request-orders.scan-pick');
    Route::post('request-orders/{requestOrder}/complete-ship', [App\Http\Controllers\RequestOrderController::class, 'completeAndShip'])->name('request-orders.complete-ship');
    Route::post('request-orders/{requestOrder}/update-qty', [App\Http\Controllers\RequestOrderController::class, 'updateQtyToPick'])->name('request-orders.update-qty');


    Route::prefix('request-orders/{requestOrder}')->group(function () {
        Route::post('autosave-header', [App\Http\Controllers\RequestOrderController::class, 'autosaveHeader'])->name('request-orders.autosave-header');
        Route::post('items', [App\Http\Controllers\RequestOrderController::class, 'autosaveItem'])->name('request-orders.autosave-item');
        Route::delete('items/{item}', [App\Http\Controllers\RequestOrderController::class, 'destroyItem'])->name('request-orders.destroy-item');
        Route::post('notes', [App\Http\Controllers\RequestOrderController::class, 'autosaveNote'])->name('request-orders.autosave-note');
        Route::delete('notes/{note}', [App\Http\Controllers\RequestOrderController::class, 'destroyNote'])->name('request-orders.destroy-note');
        Route::post('finish', [App\Http\Controllers\RequestOrderController::class, 'finish'])->name('request-orders.finish');
    });

    // Picking Lists
    Route::resource('picking-lists', App\Http\Controllers\PickingListController::class);
    Route::post('request-orders/{requestOrder}/generate-picking', [App\Http\Controllers\PickingListController::class, 'generate'])->name('picking-lists.generate');
    Route::post('picking-lists/{pickingList}/start', [App\Http\Controllers\PickingListController::class, 'startPicking'])->name('picking-lists.start');
    Route::get('picking-lists/{pickingList}/pick', [App\Http\Controllers\PickingListController::class, 'pick'])->name('picking-lists.pick');
    Route::patch('picking-list-items/{item}', [App\Http\Controllers\PickingListController::class, 'updateItem'])->name('picking-list-items.update');
    Route::post('picking-lists/{pickingList}/complete', [App\Http\Controllers\PickingListController::class, 'complete'])->name('picking-lists.complete');
    Route::post('picking-lists/{pickingList}/bulk-update', [App\Http\Controllers\PickingListController::class, 'bulkUpdate'])->name('picking-lists.bulk-update');
    Route::patch('picking-lists/{pickingList}/picker-name', [App\Http\Controllers\PickingListController::class, 'updatePickerName'])->name('picking-lists.update-picker-name');

    // Delivery Orders
    Route::get('delivery-orders/data', [App\Http\Controllers\DeliveryOrderController::class, 'getIndexData'])->name('delivery-orders.index.data');
    Route::resource('delivery-orders', App\Http\Controllers\DeliveryOrderController::class);
    Route::post('picking-lists/{pickingList}/generate-do', [App\Http\Controllers\DeliveryOrderController::class, 'generate'])->name('delivery-orders.generate');
    Route::post('delivery-orders/{deliveryOrder}/send', [App\Http\Controllers\DeliveryOrderController::class, 'send'])->name('delivery-orders.send');
    Route::post('delivery-orders/{deliveryOrder}/receive', [App\Http\Controllers\DeliveryOrderController::class, 'receive'])->name('delivery-orders.receive');

    // Owner Stocks
    Route::get('owner-stocks', [App\Http\Controllers\OwnerStockController::class, 'index'])->name('owner-stocks.index');
    Route::get('owner-stocks/data', [App\Http\Controllers\OwnerStockController::class, 'getIndexData'])->name('owner-stocks.index.data');
    Route::get('owner-stocks/history', [App\Http\Controllers\OwnerStockController::class, 'history'])->name('owner-stocks.history');
    Route::get('stocks/data', [StockController::class, 'getIndexData'])->middleware('role:superadmin|admin-gudang|owner|staff-outlet')->name('stocks.index.data');
    Route::get('owner-stocks/{owner}', [App\Http\Controllers\OwnerStockController::class, 'show'])->name('owner-stocks.show');

    Route::get('/product/{product}/price-history', [App\Http\Controllers\ProductController::class, 'priceHistory'])->name('product.price-history');
    Route::get('/stock/{stock}/history', [App\Http\Controllers\StockController::class, 'history'])->middleware('role:superadmin|admin-gudang|owner|staff-outlet')->name('stock.history');

    // Stock Kartu
    Route::get('/stock-kartu', [App\Http\Controllers\StockController::class, 'kartu'])->middleware('role:superadmin|admin-gudang|owner|staff-outlet')->name('stock.kartu');
    Route::get('/stocks/search', [StockController::class, 'searchStock'])->middleware(['role:superadmin|admin-gudang|owner|staff-outlet', 'throttle:120,1,search'])->name('stocks.search');
    Route::get('/stock/kartu/data', [App\Http\Controllers\StockController::class, 'getKartuData'])->middleware('role:superadmin|admin-gudang|owner|staff-outlet')->name('stock.kartu.data');

    // Stock Opname
    Route::get('/stock-opname', [App\Http\Controllers\StockController::class, 'opname'])->middleware('role:superadmin|admin-gudang|owner')->name('stock.opname');
    Route::get('/stock-opname/data', [App\Http\Controllers\StockController::class, 'getOpnameData'])->middleware('role:superadmin|admin-gudang|owner')->name('stock.opname.data');
    Route::post('/stock-opname/save', [App\Http\Controllers\StockController::class, 'saveOpname'])->middleware('role:superadmin|admin-gudang|owner')->name('stock.opname.save');
    Route::get('/stock-opname/export-template', [App\Http\Controllers\StockController::class, 'exportOpnameTemplate'])->middleware('role:superadmin|admin-gudang|owner')->name('stock.opname.export-template');

    // Supplier
    Route::get('suppliers/check-kode', [SupplierController::class, 'checkKode'])->name('supplier.check-kode')->middleware('throttle:120,1');
    Route::get('suppliers/export', [SupplierController::class, 'export'])->name('supplier.export')->middleware('throttle:10,1');
    Route::get('suppliers/export-template', [SupplierController::class, 'exportTemplate'])->name('supplier.export.template')->middleware('throttle:10,1');
    Route::post('suppliers/import', [SupplierController::class, 'import'])->name('supplier.import');

    // Category
    Route::get('categories/product/export', [CategoryController::class, 'exportProduct'])->name('category.product.export');
    Route::get('categories/pengeluaran/export', [CategoryController::class, 'exportPengeluaran'])->name('category.pengeluaran.export');
    Route::get('categories/export-template', [CategoryController::class, 'exportTemplate'])->name('category.export.template');
    Route::post('categories/import', [CategoryController::class, 'import'])->name('category.import');

    // Product
    Route::get('products/export', [ProductController::class, 'export'])->name('product.export')->middleware('throttle:10,1');
    Route::get('products/export-template', [ProductController::class, 'exportTemplate'])->name('product.export.template')->middleware('throttle:10,1');
    Route::get('products/min-stock/export', [ProductController::class, 'exportMinStock'])->name('product.min-stock.export')->middleware('throttle:10,1');
    Route::get('products/min-stock/export-template', [ProductController::class, 'exportMinStockTemplate'])->name('product.min-stock.export.template')->middleware('throttle:10,1');

    // Laporan PDF & Excel
    Route::get('laporan/pdf/po', [LaporanController::class, 'pdfPO'])->name('laporan.pdf.po')->middleware('throttle:10,1');
    Route::get('laporan/pdf/pr', [LaporanController::class, 'pdfPR'])->name('laporan.pdf.pr')->middleware('throttle:10,1');
    Route::get('laporan/pdf/barang-masuk', [LaporanController::class, 'pdfBarangMasuk'])->name('laporan.pdf.barang-masuk')->middleware('throttle:10,1');
    Route::get('laporan/pdf/barang-keluar', [LaporanController::class, 'pdfBarangKeluar'])->name('laporan.pdf.barang-keluar')->middleware('throttle:10,1');
    Route::get('laporan/pdf/stok', [LaporanController::class, 'pdfStok'])->name('laporan.pdf.stok')->middleware('throttle:10,1');
    Route::get('laporan/pdf/kartu-stok/{id}', [LaporanController::class, 'pdfKartuStok'])->name('laporan.pdf.kartu-stok')->middleware('throttle:10,1');
    Route::get('laporan/pdf/penerimaan', [LaporanController::class, 'pdfPenerimaanBarang'])->name('laporan.pdf.penerimaan')->middleware('throttle:10,1');
    Route::get('laporan/pdf/penerimaan/{id}', [LaporanController::class, 'pdfPenerimaanSingle'])->name('laporan.pdf.penerimaan-single')->middleware('throttle:10,1');
    Route::get('laporan/pdf/pengiriman', [LaporanController::class, 'pdfPengiriman'])->name('laporan.pdf.pengiriman')->middleware('throttle:10,1');
    Route::get('laporan/pdf/picking', [LaporanController::class, 'pdfPicking'])->name('laporan.pdf.picking')->middleware('throttle:10,1');
    Route::get('laporan/pdf/aktifitas', [LaporanController::class, 'pdfAktifitas'])->name('laporan.pdf.aktifitas')->middleware('throttle:10,1');
    Route::get('laporan/pdf/pembelian', [LaporanController::class, 'pdfPembelianBarang'])->name('laporan.pdf.pembelian')->middleware('throttle:10,1');
    Route::get('laporan/pdf/faktur-pembelian/{id}', [LaporanController::class, 'pdfFakturPembelian'])->name('laporan.pdf.faktur-pembelian')->middleware('throttle:10,1');
    Route::get('laporan/pdf/opname', [LaporanController::class, 'pdfOpname'])->name('laporan.pdf.opname')->middleware('throttle:10,1');
    Route::get('laporan/pdf/pergerakan', [LaporanController::class, 'pdfPergerakan'])->name('laporan.pdf.pergerakan')->middleware('throttle:10,1');

    Route::get('laporan/export/po', [LaporanController::class, 'exportLaporanPO'])->name('laporan.export.po')->middleware('throttle:10,1');
    Route::get('laporan/export/pr', [LaporanController::class, 'exportPR'])->name('laporan.export.pr')->middleware('throttle:10,1');
    Route::get('laporan/export/barang-masuk', [LaporanController::class, 'exportBarangMasuk'])->name('laporan.export.barang-masuk')->middleware('throttle:10,1');
    Route::get('laporan/export/barang-keluar', [LaporanController::class, 'exportBarangKeluar'])->name('laporan.export.barang-keluar')->middleware('throttle:10,1');
    Route::get('laporan/export/penerimaan', [LaporanController::class, 'exportPenerimaanBarang'])->name('laporan.export.penerimaan')->middleware('throttle:10,1');
    Route::get('laporan/export/pengiriman', [LaporanController::class, 'exportPengiriman'])->name('laporan.export.pengiriman')->middleware('throttle:10,1');
    Route::get('laporan/export/picking', [LaporanController::class, 'exportPickingPacking'])->name('laporan.export.picking')->middleware('throttle:10,1');
    Route::get('laporan/export/aktifitas', [LaporanController::class, 'exportAktifitas'])->name('laporan.export.aktifitas')->middleware('throttle:10,1');
    Route::get('laporan/export/pembelian', [LaporanController::class, 'exportPembelianBarang'])->name('laporan.export.pembelian')->middleware('throttle:10,1');
    Route::get('laporan/export/pergerakan', [LaporanController::class, 'exportPergerakan'])->name('laporan.export.pergerakan')->middleware('throttle:10,1');

    Route::get('/laporan/retur-supplier', [LaporanController::class, 'exportReturSupplier'])->name('laporan.retur-supplier')->middleware('throttle:10,1');
    Route::get('/laporan/retur-outlet', [LaporanController::class, 'exportReturOutlet'])->name('laporan.retur-outlet')->middleware('throttle:10,1');

    Route::get('/laporan/retur-pembelian/{refundPembelian}/export', [LaporanController::class, 'exportReturPembelianSingle'])->name('laporan.retur-pembelian.single');
    Route::get('/laporan/retur-outlet/{refundPembelian}/export', [LaporanController::class, 'exportReturOutletSingle'])->name('laporan.retur-outlet.single');
    Route::get('/laporan/pdf/retur-pembelian/{refundPembelian}', [LaporanController::class, 'pdfReturPembelianSingle'])->name('laporan.pdf.retur-pembelian-single')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/retur-outlet/{refundPembelian}', [LaporanController::class, 'pdfReturOutletSingle'])->name('laporan.pdf.retur-outlet-single')->middleware('throttle:10,1');

    Route::get('/laporan/pdf/retur-supplier', [LaporanController::class, 'pdfReturSupplier'])->name('laporan.pdf.retur-supplier')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/retur-outlet', [LaporanController::class, 'pdfReturOutlet'])->name('laporan.pdf.retur-outlet')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/outlet/minimal-stock', [LaporanController::class, 'pdfOutletMinimalStock'])->name('laporan.pdf.outlet.minimal-stock')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/outlet/penjualan', [LaporanController::class, 'pdfOutletPenjualan'])->name('laporan.pdf.outlet.penjualan')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/outlet/rafaksi', [LaporanController::class, 'pdfOutletRafaksi'])->name('laporan.pdf.outlet.rafaksi')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/outlet/retur', [LaporanController::class, 'pdfOutletRetur'])->name('laporan.pdf.outlet.retur')->middleware('throttle:10,1');
    Route::get('/laporan/pdf/outlet/all-stock', [LaporanController::class, 'pdfOutletAllStock'])->name('laporan.pdf.outlet.all-stock')->middleware('throttle:10,1');
});

Route::middleware(['role:superadmin'])->group(function () {
    Route::resource('/admin', AdminController::class);

    // Perintah perawatan lewat URL: hanya superadmin (sebelumnya terbuka tanpa login).
    Route::get('/optimize-clear', [MaintenanceController::class, 'optimizeClear'])->name('maintenance.optimize-clear');
    Route::get('/storage-link', [MaintenanceController::class, 'storageLink'])->name('maintenance.storage-link');
});

require __DIR__ . '/auth.php';