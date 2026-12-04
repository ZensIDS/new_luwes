@inject('carbon', 'Carbon\Carbon')

@extends('layouts.master')

@section('title', 'Products')

@section('container')
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1>
            Data Products
        </h1>
    </section>

    <!-- Main content -->
    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                <div class="box">
                    <div class="box-header">
                        <a href="{{ route('product.create') }}" class="btn btn-sm bg-light-blue"><i class="fa fa-plus"></i>Tambah</a>
                        @php
                            $exportFilters = array_filter(
                                request()->only(['search', 'status_produk', 'category_id', 'lokasi']),
                                fn ($v) => $v !== null && $v !== ''
                            );
                        @endphp
                        <a href="{{ route('product.export', $exportFilters) }}" class="btn btn-sm bg-green">
                            <i class="fa fa-download"></i> Export
                        </a>
                        <a href="{{ route('product.export.template') }}" class="btn btn-sm bg-gray">
                            <i class="fa fa-file-excel-o"></i> Template
                        </a>
                        <hr />
                        <a href="{{ route('product.min-stock.export') }}" class="btn btn-sm bg-teal">
                            <i class="fa fa-download"></i> Export Min Stock
                        </a>
                        <a href="{{ route('product.min-stock.export.template') }}" class="btn btn-sm bg-gray">
                            <i class="fa fa-file-excel-o"></i> Template Min Stock
                        </a>
                        <form method="GET" action="{{ route('product.index') }}" class="row" style="margin-top:10px;">
                            <div class="col-xs-12" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                <input type="text" name="search" value="{{ $search }}" class="form-control input-sm"
                                    style="width:220px;" placeholder="Cari kode, nama, brand, model">
                                <select name="status_produk" id="filterStatusProduk" class="form-control input-sm"
                                    style="width:auto; min-width:180px;">
                                    <option value="all" {{ $selectedStatusProduk === 'all' ? 'selected' : '' }}>Filter Status Produk: Semua</option>
                                    @foreach ($statusProdukOptions as $statusValue => $statusLabel)
                                        <option value="{{ $statusValue }}" {{ $selectedStatusProduk === $statusValue ? 'selected' : '' }}>
                                            Filter Status Produk: {{ $statusLabel }}
                                        </option>
                                    @endforeach
                                </select>
                                <select name="category_id" id="filterKategori" class="form-control input-sm select2"
                                    style="width:auto; min-width:180px;">
                                    <option value="">Semua Kategori</option>
                                    @foreach ($categories as $category)
                                        <option value="{{ $category->id }}" {{ (string) $selectedCategoryId === (string) $category->id ? 'selected' : '' }}>
                                            {{ $category->name }}
                                        </option>
                                    @endforeach
                                </select>
                                <select name="lokasi" id="filterLokasi" class="form-control input-sm select2"
                                    style="width:auto; min-width:160px;">
                                    <option value="">Semua Lokasi</option>
                                    @foreach ($locations as $location)
                                        <option value="{{ $location }}" {{ $selectedLokasi === $location ? 'selected' : '' }}>
                                            {{ $location }}
                                        </option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-sm btn-primary">
                                    <i class="fa fa-search"></i> Filter
                                </button>
                                <a href="{{ route('product.index', ['reset' => 1]) }}" class="btn btn-sm btn-default">Reset</a>
                            </div>
                        </form>
                    </div><!-- /.box-header -->

                    @if ($search !== '' && count($products) === 0 && $selectedStatusProduk !== 'all')
                        <div class="box-body" style="padding-bottom:0;">
                            <div class="alert alert-warning" style="margin-bottom:0;">
                                <i class="fa fa-info-circle"></i>
                                Tidak ditemukan dengan filter <strong>Status Produk: {{ $statusProdukOptions[$selectedStatusProduk] ?? $selectedStatusProduk }}</strong>.
                                Produk berstatus lain tidak ikut ditampilkan.
                                <a href="{{ route('product.index', array_merge(request()->only(['search', 'category_id', 'lokasi', 'outlet_id']), ['status_produk' => 'all'])) }}">Cari di semua status</a>
                            </div>
                        </div>
                    @endif

                    <div class="box-body table-responsive text-nowrap">
                        <table id="products-table" class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <td>No</td>
                                    <td>Barcode</td>
                                    {{-- <td>Nama Outlet</td> --}}
                                    <td>Nama</td>
                                    <td>Kategori</td>
                                    <td>Stock Owner</td>
                                    <td>Stock Reserverd</td>
                                    <td>Stock Warehouse</td>
                                    <td>Stock INBOUND</td>
                                    <td>Stock Minimum (Final)</td>
                                    <td>Satuan</td>
                                    <td>Satuan Besar</td>
                                    <td>Konversi</td>
                                    <td>Harga Beli (Kecil)</td>
                                    <td>Harga Beli (Besar)</td>
                                    {{-- <td>Harga Jual</td> --}}
                                    <td>Notif</td>
                                    {{-- <td>Serialized</td> --}}
                                    <td>Aksi</td>
                                    <td style="display:none;">Lokasi</td>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($products as $value)
                                    <tr>
                                        <td>{{ ($products->firstItem() ?? 1) + $loop->index }}</td>
                                        <td>{{ $value->code }}</td>
                                        {{-- <td>{{ $value->outlet?->name }}</td> --}}
                                        <td>{{ $value->name }}</td>
                                        <td>{{ $value->category?->name }}</td>
                                        @php
                                            $ownerQty = (int) ($value->owner_stock_qty ?? 0);
                                            $reservedQty = (int) ($value->reserved_stock_qty ?? 0);
                                            $stockQty = (int) ($value->stock_qty ?? 0); // stok fisik gudang = SUM(stocks.qty)
                                            $pembelianQty = (int) ($value->approved_stock_pembelians_qty ?? 0);
                                            $minInfo = $minimums[$value->id] ?? null;
                                            $minFinal = (int) ($minInfo['min_final'] ?? $value->min_stock ?? 0);
                                            $minSource = $minInfo['source'] ?? 'insufficient';
                                            $minAdj = (float) ($minInfo['adjustment_pct'] ?? 0);
                                        @endphp

                                        <td>
                                            {{ $ownerQty }} {{ $value->satuan ?? '-' }}/<span class="label label-info">{{ $ownerQty > 0 ? $value->konversiDisplay($ownerQty) : '-' }}</span>
                                        </td>
                                        <td>
                                            {{ $reservedQty }} {{ $value->satuan ?? '-' }}/<span class="label label-info">{{ $reservedQty > 0 ? $value->konversiDisplay($reservedQty) : '-' }}</span>
                                        </td>
                                        <td>
                                            {{ $stockQty }} {{ $value->satuan ?? '-' }}/<span class="label label-info">{{ $stockQty > 0 ? $value->konversiDisplay($stockQty) : '-' }}</span>
                                        </td>
                                        <td>
                                            {{ $pembelianQty }} {{ $value->satuan ?? '-' }}/<span class="label label-info">{{ $pembelianQty > 0 ? $value->konversiDisplay($pembelianQty) : '-' }}</span>
                                        </td>
                                        <td>
                                            {{ $minFinal }}
                                            <span class="label label-{{ $minSource === 'auto' ? 'primary' : 'default' }}" title="{{ $minSource === 'auto' ? 'Hasil hitung barang masuk toko 3 bulan' : 'Belum cukup data barang masuk 3 bulan: min 0 (min manual tidak dipakai)' }}">{{ $minSource === 'auto' ? 'auto' : 'belum cukup data' }}</span>
                                            @if ($minAdj > 0)
                                                <span class="label label-warning" title="Adjustment aktif">+adj {{ rtrim(rtrim(number_format($minAdj, 2, '.', ''), '0'), '.') }}%</span>
                                            @endif
                                        </td>
                                        <td>{{ $value->satuan ?? '-' }}</td>
                                        <td>{{ $value->satuan_besar ?? '-' }}</td>
                                        <td>{{ $value->konversi_string }}</td>
                                        <td>
                                            <button type="button" class="btn btn-xs btn-info btn-price-history"
                                                data-toggle="modal" data-target="#priceHistoryModal"
                                                data-id="{{ $value->id }}">
                                                @currency($value->harga_beli)
                                            </button>
                                        </td>
                                        <td>
                                            @if ($value->harga_beli_besar !== null)
                                                @currency($value->harga_beli_besar)
                                            @else
                                                -
                                            @endif
                                        </td>
                                        {{-- <td>@currency($value->harga_jual)</td> --}}
                                        <td>
                                            @if ($minFinal > 0 && $stockQty < $minFinal)
                                            habis, stock tinggal {{ $stockQty }}
                                            @else
                                            aman
                                            @endif
                                        </td>
                                        {{-- <td>{{ $value->is_serialized ? 'Yes' : 'No' }}</td> --}}
                                        <td>
                                            <a class="btn btn-warning"
                                                href="{{ route('product.edit', $value->id) }}">Edit</a>
                                            <form action="{{ route('product.destroy', $value->id) }}" method="post"
                                                style="display: inline;">
                                                @method('delete')
                                                @csrf
                                                <button class="border-0 btn btn-danger"
                                                    onclick="return confirm('Are you sure?')">Hapus</button>
                                            </form>
                                        </td>
                                        <td style="display:none;">{{ $value->lokasi ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>

                        <!-- Price History Modal -->
                        <div class="modal fade" id="priceHistoryModal" tabindex="-1">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <button type="button" class="close" data-dismiss="modal">&times;</button>
                                        <h4 class="modal-title">Price History (Harga Beli)</h4>
                                    </div>
                                    <div class="modal-body">
                                        <table class="table table-bordered table-sm">
                                            <thead>
                                                <tr>
                                                    <th>Date</th>
                                                    <th>User</th>
                                                    <th>Change</th>
                                                </tr>
                                            </thead>
                                            <tbody id="priceHistoryBody">
                                                <tr>
                                                    <td colspan="3" class="text-center">Loading...</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div style="margin-top: 15px;">
                            {{ $products->links() }}
                        </div>
                    </div><!-- /.box-body -->
                </div><!-- /.box -->
            </div><!-- /.col -->
        </div><!-- /.row -->
    </section><!-- /.content -->
@endsection
@section('page-script')
    <script>
        $(document).ready(function() {
            $('#filterKategori, #filterLokasi').select2({
                allowClear: true,
                width: 'style'
            });

            // Price history modal (unchanged)
            $('#priceHistoryModal').on('show.bs.modal', function(event) {
                var button = $(event.relatedTarget);
                var id = button.data('id');
                var modal = $(this);
                modal.find('#priceHistoryBody').html(
                    '<tr><td colspan="3" class="text-center">Loading...</td></tr>');

                $.ajax({
                    url: '/product/' + id + '/price-history',
                    method: 'GET',
                    success: function(res) {
                        var rows = '';
                        if (res.data && res.data.length) {
                            res.data.forEach(function(item) {
                                var change = item.event === 'created' ?
                                    'Created → ' + Number(item.new).toLocaleString() :
                                    Number(item.old).toLocaleString() + ' → ' + Number(
                                        item.new).toLocaleString();
                                rows += '<tr><td>' + item.date + '</td><td>' + item
                                    .user + '</td><td>' + change + '</td></tr>';
                            });
                        } else {
                            rows =
                                '<tr><td colspan="3" class="text-center">No changes found.</td></tr>';
                        }
                        modal.find('#priceHistoryBody').html(rows);
                    },
                    error: function() {
                        modal.find('#priceHistoryBody').html(
                            '<tr><td colspan="3" class="text-center text-danger">Error loading data.</td></tr>'
                            );
                    }
                });
            });

        });
    </script>
@endsection