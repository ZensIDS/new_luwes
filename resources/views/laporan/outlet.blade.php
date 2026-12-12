@extends('layouts.master')
@section('title', 'Laporan Toko')
@section('container')
@include('laporan.partials._style')

@php
    $groups = [
        'Penjualan' => [
            ['id'=>'outlet_penjualan', 'title'=>'Penjualan Outlet', 'icon'=>'fa-shopping-cart', 'color'=>'green', 'xls'=>'laporan.outlet.penjualan',
             'date'=>true, 'outlet'=>true, 'cashier'=>true, 'rafaksi'=>false, 'category'=>true, 'kresek'=>true,
             'desc'=>'Penjualan per kasir lengkap dengan rekap metode pembayaran, bon, dan setoran akhir. Bisa difilter per kategori produk (satu atau beberapa), termasuk Kantong Plastik.'],
            ['id'=>'outlet_sell_out_brand', 'title'=>'Sell Out Brand', 'icon'=>'fa-line-chart', 'color'=>'purple', 'xls'=>'laporan.outlet.sell-out-brand',
             'date'=>true, 'outlet'=>true, 'brand'=>true, 'brand_required'=>true, 'cashier'=>true, 'cashier_role'=>'kasir', 'rafaksi'=>false,
             'desc'=>'Berapa banyak satu brand terjual: rekap harian per invoice, rekap per hari, dan rekap per produk. Brand = nama depan barang. Retur tidak dihitung, barang pengganti dihitung.'],
            ['id'=>'outlet_kassa', 'title'=>'Penjualan Kassa Harian', 'icon'=>'fa-calculator', 'color'=>'blue', 'xls'=>'laporan.outlet.kassa',
             'date'=>false, 'single_date'=>true, 'outlet'=>true, 'cashier'=>false, 'rafaksi'=>false, 'category'=>true, 'kresek'=>true,
             'desc'=>'Per kassa pada satu tanggal: nama kasir, saldo awal, penjualan tunai dan per metode bayar, bon, setoran, dan setoran total. Bisa difilter per kategori produk (satu atau beberapa), termasuk Kantong Plastik.'],
            ['id'=>'outlet_rafaksi', 'title'=>'Rafaksi Outlet', 'icon'=>'fa-tags', 'color'=>'amber', 'xls'=>'laporan.outlet.rafaksi',
             'date'=>true, 'outlet'=>true, 'cashier'=>false, 'rafaksi'=>true,
             'desc'=>'Penjualan produk pada periode rafaksi beserta diskon per unit dan total diskon.'],
            ['id'=>'outlet_retur', 'title'=>'Retur Penjualan', 'icon'=>'fa-exchange', 'color'=>'red', 'xls'=>'laporan.outlet.retur',
             'date'=>true, 'outlet'=>true, 'cashier'=>false, 'rafaksi'=>false,
             'desc'=>'Transaksi retur, barang yang diretur, dan barang penggantinya.'],
        ],
        'Stok' => [
            ['id'=>'outlet_stok_harian', 'title'=>'Stok Toko Harian', 'icon'=>'fa-clipboard', 'color'=>'blue', 'xls'=>'laporan.outlet.stok-harian',
             'date'=>false, 'single_date'=>true, 'outlet'=>true, 'brand'=>true, 'cashier'=>false, 'rafaksi'=>false,
             'desc'=>'Cek stok tiap pagi per barang: stok awal, stok masuk, stok keluar, dan sisa pada satu tanggal. Bisa difilter per brand (nama depan barang).'],
            ['id'=>'outlet_all_stock', 'title'=>'All Stock Outlet', 'icon'=>'fa-cubes', 'color'=>'teal', 'xls'=>'laporan.outlet.all-stock',
             'date'=>false, 'outlet'=>true, 'brand'=>true, 'cashier'=>false, 'rafaksi'=>false,
             'desc'=>'Stok per barcode produk, termasuk HPP, HPP + pajak, dan rekap persediaan. Bisa difilter per brand (nama depan barang).'],
            ['id'=>'outlet_minimal_stock', 'title'=>'Minimal Stock & Alokasi PO', 'icon'=>'fa-bar-chart', 'color'=>'purple', 'xls'=>'laporan.outlet.minimal-stock',
             'date'=>false, 'outlet'=>false, 'cashier'=>false, 'rafaksi'=>false,
             'desc'=>'Stok minimal per produk gudang, status out of stock, dan saran qty PO.'],
        ],
        'Permintaan ke Gudang' => [
            ['id'=>'pr', 'title'=>'PR (Permintaan ke Gudang)', 'icon'=>'fa-file-text-o', 'color'=>'blue', 'xls'=>'laporan.export.pr',
             'date'=>true, 'outlet'=>false, 'cashier'=>false, 'rafaksi'=>false,
             'desc'=>'Rekap permintaan barang dari toko ke gudang.'],
            ['id'=>'retur_outlet', 'title'=>'Retur Toko ke Gudang', 'icon'=>'fa-undo', 'color'=>'red', 'xls'=>'laporan.retur-outlet',
             'date'=>true, 'outlet'=>false, 'cashier'=>false, 'rafaksi'=>false,
             'desc'=>'Retur barang dari toko ke gudang.'],
        ],
    ];

    // Role kasir hanya mendapat laporan Sell Out Brand; laporan lain disembunyikan.
    if (auth()->user()?->role === 'kasir') {
        $groups = [
            'Penjualan' => array_values(array_filter(
                $groups['Penjualan'],
                fn ($r) => $r['id'] === 'outlet_sell_out_brand'
            )),
        ];
    }

    // Laporan Kassa memuat angka kas: hanya superadmin / owner / staff-outlet (sama dengan route-nya).
    if (! in_array(auth()->user()?->role, ['superadmin', 'owner', 'staff-outlet'], true)) {
        $groups['Penjualan'] = array_values(array_filter(
            $groups['Penjualan'],
            fn ($r) => $r['id'] !== 'outlet_kassa'
        ));
    }
@endphp

<section class="content-header">
    <h1>{{ auth()->user()?->role === 'kasir' ? 'Sell Out Brand' : 'Laporan Toko' }} <small>{{ auth()->user()?->role === 'kasir' ? 'Pilih brand dan tanggal, lihat preview atau unduh Excel' : 'Pilih laporan, atur filter, lalu unduh Excel' }}</small></h1>
</section>

<section class="content">
    <div class="rpt-toolbar">
        <p class="rpt-hint">
            <i class="fa fa-info-circle"></i>
            Penjualan yang diretur tidak dihitung sebagai penjualan; barang pengganti tetap dihitung.
        </p>
        <div class="rpt-search">
            <i class="fa fa-search"></i>
            <input type="text" id="rptSearch" class="form-control" placeholder="Cari laporan..." autocomplete="off">
        </div>
    </div>

    @foreach ($groups as $groupName => $items)
        <div class="rpt-group">
            <h3 class="rpt-group-title">{{ $groupName }}</h3>
            <div class="rpt-grid">
                @foreach ($items as $r)
                    <button type="button" class="rpt-card rpt-c-{{ $r['color'] }}" data-toggle="modal" data-target="#modal_{{ $r['id'] }}">
                        <span class="rpt-icon"><i class="fa {{ $r['icon'] }}"></i></span>
                        <h4>{{ $r['title'] }}</h4>
                        <p>{{ $r['desc'] }}</p>
                        <span class="rpt-open">Buka <i class="fa fa-arrow-right"></i></span>
                    </button>
                @endforeach
            </div>
        </div>
    @endforeach

    <div class="rpt-empty"><i class="fa fa-search fa-2x"></i><p>Tidak ada laporan yang cocok.</p></div>

    @foreach (collect($groups)->flatten(1) as $r)
        @include('laporan.partials._modal', ['r' => $r])
    @endforeach
</section>
@endsection

@section('page-script')
    @include('laporan.partials._script')
@endsection