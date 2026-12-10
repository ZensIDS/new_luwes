@extends('layouts.master')
@section('title', 'Kartu Stok')
@section('container')
    <section class="content-header">
        <h1>Kartu Stok</h1>
    </section>
    <section class="content">
        <div class="row">
            <div class="col-sm-12">
                <div class="box">
                    <div class="box-header">
                        <h3 class="box-title"><strong>KARTU STOK</strong></h3>
                    </div>
                    <div class="box-body">
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label class="form-label">Pilih Produk</label>
                                <select id="selectProduct" class="form-control" style="width: 100%">
                                    <option value="">-- Pilih Produk --</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">&nbsp;</label>
                                <button id="btnLoadKartu" class="btn btn-primary form-control" disabled>
                                    <i class="fa fa-search"></i> Tampilkan Kartu
                                </button>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">&nbsp;</label>
                                <a id="btnExportKartu" href="#" class="btn btn-success form-control" style="pointer-events:none; opacity:0.6;">
                                    <i class="fa fa-file-excel-o"></i> Export Excel
                                </a>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">&nbsp;</label>
                                <a id="btnExportPdfKartu" href="#" target="_blank" class="btn btn-danger form-control" style="pointer-events:none; opacity:0.6;">
                                    <i class="fa fa-file-pdf-o"></i> Export PDF
                                </a>
                            </div>
                        </div>

                        <!-- Info Product -->
                        <table class="table table-borderless" style="width: 60%">
                            <tr>
                                <td style="width: 30%">Nama Produk</td>
                                <td>: <span id="displayProduct">-</span></td>
                            </tr>
                            <tr>
                                <td>Barcode</td>
                                <td>: <span id="displayCode">-</span></td>
                            </tr>
                            <tr>
                                <td>Supplier</td>
                                <td>: <span id="displaySupplier">-</span></td>
                            </tr>
                        </table>

                        <!-- Transaction Table -->
                        <div class="table-responsive">
                            <table id="kartuTable" class="table table-bordered table-striped">
                                <thead>
                                    <tr>
                                        <th>No</th>
                                        <th>Tanggal</th>
                                        <th>Stok Awal</th>
                                        <th>Masuk</th>
                                        <th>Keluar</th>
                                        <th>Stok Akhir</th>
                                        <th>Keterangan</th>
                                    </tr>
                                </thead>
                                <tbody id="tableBody">
                                    <tr>
                                        <td colspan="7" class="text-center">Pilih Produk untuk menampilkan data</td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr id="rowTotalStokProduk" style="display:none;">
                                        <th colspan="5" class="text-right">STOK FISIK GUDANG</th>
                                        <th id="totalStokProduk">0</th>
                                        <th></th>
                                    </tr>
                                    <tr id="rowSaldoKartu" style="display:none;">
                                        <th colspan="5" class="text-right">SALDO KARTU / SELISIH</th>
                                        <th id="totalSaldoKartu">0</th>
                                        <th id="totalSelisih"></th>
                                    </tr>
                                    <tr>
                                        <th colspan="5" class="text-right">TOTAL NILAI PERSEDIAAN (Rp)</th>
                                        <th id="totalPersediaan">0</th>
                                        <th></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

@section('page-script')
    <script>
        function konversiDisplay(qty, konversiQty, satuanBesar, satuan) {
            satuan = satuan || 'PCS';
            qty = parseInt(qty) || 0;
            if (!konversiQty || !satuanBesar) return null;
            var boxes = Math.floor(qty / konversiQty);
            var rem = qty % konversiQty;
            if (rem === 0) return boxes + ' ' + satuanBesar;
            if (boxes > 0) return boxes + ' ' + satuanBesar + ' ' + rem + ' ' + satuan;
            return qty + ' ' + satuan;
        }

        function formatRupiah(amount) {
            return new Intl.NumberFormat('id-ID').format(amount);
        }

        $(document).ready(function() {
            let productMeta = {};

            // Initialize select2 - sekarang search Product, bukan SKU
            $('#selectProduct').select2({
                placeholder: '-- Pilih Produk --',
                width: '100%',
                minimumInputLength: 2,
                ajax: {
                    url: '{{ route('stocks.search') }}',
                    dataType: 'json',
                    delay: 300,
                    data: function (params) {
                        return {
                            q: params.term,
                            page: params.page || 1
                        };
                    },
                    processResults: function (data) {
                        return {
                            results: data.results,
                            pagination: data.pagination
                        };
                    },
                    cache: true
                },
                language: {
                    inputTooShort: function () {
                        return 'Ketik minimal 2 huruf untuk mencari produk...';
                    },
                    searching: function () {
                        return 'Mencari...';
                    },
                    noResults: function () {
                        return 'Produk tidak ditemukan';
                    }
                }
            });

            // Enable button when product selected
            $('#selectProduct').on('change', function() {
                $('#btnLoadKartu').prop('disabled', !$(this).val());
            });

            // Load kartu data
            $('#btnLoadKartu').on('click', function() {
                const productId = $('#selectProduct').val();

                if (!productId) return;

                $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Loading...');

                $.ajax({
                    url: '{{ route('stock.kartu.data') }}',
                    method: 'GET',
                    data: {
                        product_id: productId
                    },
                    success: function(response) {
                        productMeta = response.product;

                        $('#displayProduct').text(response.product.name);
                        $('#displayCode').text(response.product.code);
                        $('#displaySupplier').text(response.product.suppliers);

                        renderKartuTable(response.transactions, productMeta);
                        renderProductStockSummary(response.product_summary, response.product, productMeta);

                        $('#btnLoadKartu').prop('disabled', false).html(
                            '<i class="fa fa-search"></i> Tampilkan Kartu');

                        $('#btnExportKartu')
                            .attr('href', '{{ route('laporan.kartu-stok') }}/' + productId)
                            .css({'pointer-events': 'auto', 'opacity': '1'});

                        $('#btnExportPdfKartu')
                            .attr('href', '{{ url('laporan/pdf/kartu-stok') }}/' + productId)
                            .css({'pointer-events': 'auto', 'opacity': '1'});
                    },
                    error: function() {
                        alert('Gagal memuat data kartu stok');
                        $('#btnLoadKartu').prop('disabled', false).html(
                            '<i class="fa fa-search"></i> Tampilkan Kartu');
                    }
                });
            });

            function renderKartuTable(transactions, meta) {
                meta = meta || {};
                const tbody = $('#tableBody');
                tbody.empty();

                if (!transactions || transactions.length === 0) {
                    tbody.append(
                        '<tr><td colspan="7" class="text-center">Tidak ada transaksi untuk produk ini</td></tr>');
                    return;
                }

                //TODO fix, use the Product's konversiDisplay instead
                function fmtQty(qty) {
                    var k = konversiDisplay(qty, meta.konversi_qty, meta.satuan_besar, meta.satuan);
                    return qty + (k ? ' <span class="label label-info">' + k + '</span>' : '');
                }

                transactions.forEach((item, index) => {
                    tbody.append(`
                        <tr>
                            <td>${index + 1}</td>
                            <td>${item.tanggal}</td>
                            <td class="text-right">${fmtQty(item.stok_awal)}</td>
                            <td class="text-right">${fmtQty(item.masuk)}</td>
                            <td class="text-right">${fmtQty(item.keluar)}</td>
                            <td class="text-right"><strong>${fmtQty(item.stok_akhir)}</strong></td>
                            <td><small>${item.keterangan}</small></td>
                        </tr>
                    `);
                });
            }

            function renderProductStockSummary(summary, product, meta) {
                if (!summary) {
                    $('#rowTotalStokProduk').hide();
                    $('#rowSaldoKartu').hide();
                    return;
                }

                const totalDisplay = fmtQtyStandalone(summary.total_qty, meta);
                $('#totalStokProduk').html(totalDisplay);
                $('#rowTotalStokProduk').show();

                // Nilai persediaan = SUM(stok fisik x harga beli) semua SKU
                $('#totalPersediaan').text(formatRupiah(summary.total_nilai || 0));

                // Tahap F7: saldo kartu vs stok fisik sebagai satu angka selisih.
                const selisih = Number(summary.total_selisih || 0);
                $('#totalSaldoKartu').html(fmtQtyStandalone(summary.total_saldo_kartu, meta));
                $('#totalSelisih').html(selisih === 0 ? 'Selisih: 0'
                    : '<span class="text-danger">Selisih: ' + (selisih > 0 ? '+' : '') + selisih + '</span>');
                $('#rowSaldoKartu').show();
            }

            // Helper terpisah karena fmtQty di dalam renderKartuTable pakai closure atas `meta` lokal
            function fmtQtyStandalone(qty, meta) {
                meta = meta || {};
                const k = konversiDisplay(qty, meta.konversi_qty, meta.satuan_besar, meta.satuan);
                return qty + (k ? ' <span class="label label-info">' + k + '</span>' : '');
            }
        });
    </script>
@endsection