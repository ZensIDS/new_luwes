@extends('layouts.master')
@section('title', 'Penerimaan Barang')
@section('container')
    @php
        $isLocked = $pembelian->receipt_status === 'completed' && $pembelian->stocks->count() > 0;
    @endphp

    <section class="content-header">
        <h1>Penerimaan Barang <small>{{ $pembelian->code }}</small></h1>
        <ol class="breadcrumb">
            <li><a href="{{ route('penerimaan.index') }}">Penerimaan Barang</a></li>
            <li class="active">{{ $pembelian->code }}</li>
        </ol>
    </section>

    <section class="content">
        <form
            action="{{ $isLocked ? route('pembelian.update-penerimaan', $pembelian) : route('pembelian.store-penerimaan', $pembelian) }}"
            method="POST"
            enctype="multipart/form-data">
            @csrf

            <div class="row">
                <div class="col-md-12">
                    <div class="box {{ $isLocked ? 'box-success' : 'box-warning' }}">
                        <div class="box-header with-border">
                            <h3 class="box-title">
                                <i class="fa fa-cubes"></i> Input Barang Diterima
                            </h3>
                            <div class="box-tools pull-right">
                                @if($isLocked)
                                    <span class="label label-success">
                                        <i class="fa fa-lock"></i> Tersimpan
                                    </span>
                                @else
                                    <span class="label label-warning">
                                        <i class="fa fa-pencil"></i> Belum disimpan
                                    </span>
                                @endif
                            </div>
                        </div>
                        <div class="box-body table-responsive text-nowrap" style="padding:0">
                            {{-- Barcode Scanner Highlight --}}
                            <div style="padding:10px 15px; border-bottom:1px solid #ddd; background:#fafafa;">
                                <div class="input-group" style="max-width:400px;">
                                    <span class="input-group-addon" style="background:#00c0ef;color:#fff;">
                                        <i class="fa fa-barcode"></i>
                                    </span>
                                    <input type="text"
                                        id="scan-highlight-input"
                                        class="form-control"
                                        placeholder="Scan / ketik sebagian barcode untuk highlight produk..."
                                        autocomplete="off">
                                    <span class="input-group-btn">
                                        <button type="button" id="btn-clear-highlight" class="btn btn-default" title="Clear highlight">
                                            <i class="fa fa-times"></i>
                                        </button>
                                    </span>
                                </div>
                                <small class="text-muted">
                                    <i class="fa fa-info-circle"></i> Scan barcode, atau ketik sebagian barcode (minimal 3 karakter, mis. <code>4567</code>), untuk menemukan & highlight produk di tabel.
                                    <span id="scan-highlight-info" style="margin-left:6px;font-weight:bold;"></span>
                                </small>
                            </div>
                            <table class="table table-bordered table-striped" style="margin:0">
                                <thead>
                                    <tr>
                                        <th class="text-center">No</th>
                                        <th>Product</th>
                                        <th>Satuan</th>
                                        <th>Qty PO</th>
                                        <th>SKU</th>
                                        <th>Expired</th>
                                        <th>Qty Terima</th>
                                        <th class="text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($pembelian->pembelianProducts as $item)
                                        @php
                                            $existingStocks = $pembelian->stocks()
                                                ->where('product_id', $item->product_id)
                                                ->get();
                                            if ($existingStocks->isEmpty()) {
                                                $existingStocks = collect([null]);
                                            }
                                        @endphp
                                        @foreach ($existingStocks as $stockIndex => $stock)
                                            <tr data-row-index="{{ $loop->parent?->index }}_{{ $stockIndex }}" data-product-code="{{ $item->product->code }}">
                                                <td class="text-center text-muted">
                                                    <div class="d-flex align-items-center justify-content-center gap-2">
                                                        <input type="checkbox"
                                                            class="form-check-input m-0 chk-autosave"
                                                            data-row-index="{{ $loop->parent?->index }}_{{ $stockIndex }}"
                                                            data-product-id="{{ $item->product_id }}"
                                                            data-stock-id="{{ $stock->id ?? '' }}"
                                                            {{ $stock ? 'checked' : '' }}>
                                                        @if(!$isLocked)
                                                            <input type="hidden"
                                                                id="confirmed-{{ $loop->parent?->index }}_{{ $stockIndex }}"
                                                                name="items[{{ $loop->parent?->index }}_{{ $stockIndex }}][confirmed]"
                                                                value="{{ $stock ? 1 : 0 }}">
                                                        @endif
                                                        <small>{{ $loop->parent?->iteration }}.{{ $loop->iteration }}</small>
                                                    </div>
                                                </td>
                                                <td>
                                                    <strong>{{ $item->product->name }}</strong>
                                                    <br><p style="font-size:14px;"><strong>{{ $item->product->code }}</strong></p>

                                                    @if(!$isLocked)
                                                        <input type="hidden"
                                                            name="items[{{ $loop->parent?->index }}_{{ $stockIndex }}][product_id]"
                                                            value="{{ $item->product_id }}">
                                                        <input type="hidden"
                                                            id="stock-id-{{ $loop->parent?->index }}_{{ $stockIndex }}"
                                                            name="items[{{ $loop->parent?->index }}_{{ $stockIndex }}][stock_id]"
                                                            value="{{ $stock->id ?? '' }}">
                                                    @endif
                                                </td>
                                                <td>{{ $item->product->satuan ?? '-' }}</td>
                                                <td>{{ $item->qty }} <span class="label label-info">{{ $item->product?->konversiDisplay($item->qty) }}</span></td>
                                                <td>
                                                    @if($isLocked)
                                                        <span class="text-success"><strong>{{ $stock->sku ?? '-' }}</strong></span>
                                                    @else
                                                        @php $skuValue = $stock->sku ?? $skuMap[$item->product_id] ?? ''; @endphp
                                                        <input type="text"
                                                            name="items[{{ $loop->parent?->index }}_{{ $stockIndex }}][sku]"
                                                            class="form-control input-sm input-sku"
                                                            placeholder="SKU"
                                                            value="{{ old('items.' . $loop->parent?->index . '_' . $stockIndex . '.sku', $skuValue) }}"
                                                            readonly>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($isLocked)
                                                        <span class="text-muted">{{ $stock?->expired_at?->format('d/m/Y') ?? '-' }}</span>
                                                    @else
                                                        <div class="input-group input-group-sm" style="min-width:170px">
                                                            <input type="date"
                                                                name="items[{{ $loop->parent?->index }}_{{ $stockIndex }}][expired_at]"
                                                                class="form-control input-sm input-expired"
                                                                value="{{ old('items.' . $loop->parent?->index . '_' . $stockIndex . '.expired_at', $stock?->expired_at?->format('Y-m-d')) }}">
                                                            <span class="input-group-btn">
                                                                <button type="button"
                                                                    class="btn btn-success btn-sm btn-update-expired"
                                                                    data-stock-id="{{ $stock->id ?? '' }}"
                                                                    title="Update tanggal expired"
                                                                    {{ !$stock ? 'disabled' : '' }}>
                                                                    <i class="fa fa-check"></i>
                                                                </button>
                                                            </span>
                                                        </div>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($isLocked)
                                                        <span class="label label-success">{{ $stock->qty ?? 0 }}</span>
                                                        <span class="label label-info">{{ $item->product?->konversiDisplay($stock->qty ?? 0) }}</span>
                                                    @else
                                                        <input type="number"
                                                            name="items[{{ $loop->parent?->index }}_{{ $stockIndex }}][qty_diterima]"
                                                            class="form-control input-sm text-center input-qty"
                                                            min="0" max="{{ $item->qty }}"
                                                            value="{{ old('items.' . $loop->parent?->index . '_' . $stockIndex . '.qty_diterima', $stock->qty ?? $item->qty) }}"
                                                            {{ $stock ? 'readonly' : '' }}>
                                                    @endif
                                                </td>
                                                <td class="text-center">
                                                    <button type="button"
                                                        class="btn btn-danger btn-xs btn-cancel-receipt"
                                                        data-stock-id="{{ $stock->id ?? '' }}"
                                                        data-sku="{{ $stock->sku ?? '' }}"
                                                        data-product="{{ $item->product->name }}"
                                                        title="Batalkan penerimaan produk ini"
                                                        style="{{ $stock ? '' : 'display:none' }}">
                                                        <i class="fa fa-undo"></i> Batalkan
                                                    </button>
                                                    <span class="text-muted cancel-placeholder" style="{{ $stock ? 'display:none' : '' }}">-</span>
                                                </td>
                                            </tr>
                                        @endforeach
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if($isLocked)
                            <div class="box-footer text-muted">
                                <i class="fa fa-lock"></i> Items sudah tersimpan dan tidak bisa diubah.
                                @if($pembelian->stocks->count())
                                    <a href="{{ route('laporan.penerimaan', [$pembelian->id, 'po']) }}" class="btn btn-info btn-xs pull-right">
                                        <i class="fa fa-file-excel-o"></i> Export Pembelian
                                    </a>
                                @endif
                            </div>
                        @else
                            <div class="box-footer text-muted">
                                <i class="fa fa-info-circle"></i> Isi SKU & qty lalu klik <strong>Simpan Penerimaan</strong>.
                            </div>
                        @endif
                    </div>
                </div>
                <div class="col-md-12">
                    <div class="row">
                        <div class="col-md-6">
                            {{-- Detail Penerimaan --}}
                            <div class="box box-primary">
                                <div class="box-header with-border">
                                    <h3 class="box-title"><i class="fa fa-clipboard"></i> Detail Penerimaan</h3>
                                    @if($isLocked)
                                        <div class="box-tools pull-right">
                                            <span class="label label-success"><i class="fa fa-lock"></i> Items Terkunci</span>
                                        </div>
                                    @endif
                                </div>
                                <div class="box-body">
                                    <div class="form-group">
                                        <label>Nomor Pembelian <span class="text-danger">*</span></label>
                                        <input type="text" name="code_gr" class="form-control"
                                            value="{{ old('code_gr', $pembelian->code_gr ?? str_replace('PO', 'PEMBELIAN', $pembelian->code)) }}"
                                            required>
                                    </div>
                                    <div class="form-group">
                                        <label>Tanggal Penerimaan <span class="text-danger">*</span></label>
                                        <input type="datetime-local" name="receipt_date" class="form-control"
                                            value="{{ old('receipt_date', $pembelian->receipt_date?->format('Y-m-d\TH:i') ?? now()->format('Y-m-d\TH:i')) }}"
                                            required>
                                    </div>
                                    <div class="form-group">
                                        <label>PIC Penerima <span class="text-danger">*</span></label>
                                        <input type="text" name="receipt_pic" class="form-control"
                                            value="{{ old('receipt_pic', $pembelian->receipt_pic ?? auth()->user()->name) }}"
                                            required>
                                    </div>
                                    <div class="form-group">
                                        <label>Status Penerimaan <span class="text-danger">*</span></label>
                                        <select name="receipt_status" class="form-control" required>
                                            <option value="draft"      {{ old('receipt_status', $pembelian->receipt_status) == 'draft'     ? 'selected' : '' }}>Draft</option>
                                            <option value="validated"  {{ old('receipt_status', $pembelian->receipt_status) == 'validated' ? 'selected' : '' }}>Validated</option>
                                            <option value="completed"  {{ old('receipt_status', $pembelian->receipt_status) == 'completed' ? 'selected' : '' }}>Completed</option>
                                        </select>
                                        @if(!$isLocked)
                                            <span class="help-block">
                                                <i class="fa fa-info-circle"></i> Set ke <strong>Completed</strong> untuk publish stok ke gudang. Setelah itu items tidak bisa diubah.
                                            </span>
                                        @endif
                                    </div>
                                    <div class="form-group">
                                        <label>Bukti Foto <small class="text-muted">(opsional)</small></label>
                                        <input type="file" name="receipt_photo" class="form-control" accept="image/*">
                                        <small class="text-muted">JPG/PNG, max 2MB</small>
                                        @if($pembelian->receipt_photo)
                                            <div style="margin-top:6px">
                                                <a href="{{ asset('storage/' . $pembelian->receipt_photo) }}" target="_blank">
                                                    <img src="{{ asset('storage/' . $pembelian->receipt_photo) }}"
                                                        style="max-width:100%; max-height:120px; border-radius:4px; border:1px solid #ddd;">
                                                </a>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                                <div class="box-footer">
                                    <a href="{{ route('penerimaan.index') }}" class="btn btn-default">
                                        <i class="fa fa-arrow-left"></i> Kembali
                                    </a>
                                    <button type="submit" class="btn btn-primary pull-right">
                                        <i class="fa fa-save"></i>
                                        {{ $isLocked ? 'Update Detail' : 'Simpan Penerimaan' }}
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            {{-- PO Info --}}
                            <div class="box box-default">
                                <div class="box-header with-border">
                                    <h3 class="box-title"><i class="fa fa-file-text-o"></i> Info Purchase Order</h3>
                                    <div class="box-tools pull-right">
                                        <button type="button" class="btn btn-box-tool" data-widget="collapse">
                                            <i class="fa fa-minus"></i>
                                        </button>
                                    </div>
                                </div>
                                <div class="box-body">
                                    <table class="table table-condensed" style="margin:0">
                                        <tr><th width="130">Kode PO</th><td><strong>{{ $pembelian->code }}</strong></td></tr>
                                        <tr><th>Supplier</th><td>{{ $pembelian->supplier->name }}</td></tr>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </section>
@endsection

@section('page-script')
<script>
    // Safety-net: apa pun status AJAX autosave per-item (selesai atau belum),
    // pastikan saat form utama benar-benar di-submit, nilai "confirmed" tiap baris
    // disinkronkan ulang berdasarkan status checkbox yang SEBENARNYA saat itu.
    // Ini mencegah item yang sudah dicentang user tapi AJAX-nya belum sempat
    // selesai dibalas server (race condition) ikut ter-skip / tidak tersimpan.
    // Simpan nilai expired awal supaya bisa dibandingkan saat submit.
    $('.input-expired').each(function() {
        $(this).data('orig', $(this).val());
    });

    // ===== Draft isian yang belum tersimpan (expired & qty) =====
    // Disimpan di browser supaya tidak hilang bila halaman ter-refresh, tertutup,
    // atau form disimpan sebagai draft sementara sebagian baris belum dicentang.
    var DRAFT_KEY = 'penerimaan_draft_{{ $pembelian->id }}';
    var DRAFT_TTL = 7 * 24 * 60 * 60 * 1000;
    var IS_LOCKED = @json($isLocked);

    function draftRows(callback) {
        var seen = {};
        $('.chk-autosave').each(function() {
            var $chk = $(this);
            var $row = $chk.closest('tr');
            var stockId = $(`#stock-id-${$chk.data('row-index')}`).val();
            var key;
            if (stockId) {
                key = 's' + stockId;
            } else {
                var productId = $chk.data('product-id');
                seen[productId] = (seen[productId] || 0) + 1;
                key = 'p' + productId + ':' + seen[productId];
            }
            callback(key, $row.find('.input-expired'), $row.find('.input-qty'), !!stockId);
        });
    }

    function saveDraft() {
        if (IS_LOCKED) return;
        var rows = {};
        draftRows(function(key, $exp, $qty, saved) {
            var entry = {};
            var exp = $exp.val() || '';
            var orig = $exp.data('orig') || '';
            if (saved ? exp !== orig : exp !== '') {
                entry.exp = exp;
                entry.base = orig;
            }
            if (!saved && $qty.val() !== $qty.attr('max')) {
                entry.qty = $qty.val();
            }
            if (Object.keys(entry).length) rows[key] = entry;
        });
        try {
            if (Object.keys(rows).length) {
                localStorage.setItem(DRAFT_KEY, JSON.stringify({ at: Date.now(), rows: rows }));
            } else {
                localStorage.removeItem(DRAFT_KEY);
            }
        } catch (e) {}
    }

    function restoreDraft() {
        try {
            if (IS_LOCKED) {
                localStorage.removeItem(DRAFT_KEY);
                return;
            }
            var draft = JSON.parse(localStorage.getItem(DRAFT_KEY) || 'null');
            if (!draft || Date.now() - draft.at > DRAFT_TTL) return;
            draftRows(function(key, $exp, $qty, saved) {
                var entry = draft.rows[key];
                if (!entry) return;
                // Lewati bila nilai di server sudah berubah sejak draft dibuat.
                if (entry.exp !== undefined && (!saved || entry.base === ($exp.data('orig') || ''))) {
                    $exp.val(entry.exp);
                }
                if (!saved && entry.qty !== undefined) {
                    $qty.val(entry.qty);
                }
            });
        } catch (e) {}
    }

    restoreDraft();
    $(document).on('input change', '.input-expired, .input-qty', saveDraft);

    $('form').on('submit', function(e) {
        // Checkbox nonaktif = autosave masih berjalan; tunggu dulu supaya tidak tersimpan dua kali.
        if ($(this).find('.chk-autosave:disabled').length) {
            e.preventDefault();
            alert('Masih menyimpan item. Tunggu sebentar lalu klik simpan lagi.');
            return;
        }

        $(this).find('.chk-autosave').each(function() {
            let $chk = $(this);
            let rowIndex = $chk.data('row-index');
            let $confirmed = $(`#confirmed-${rowIndex}`);
            if ($confirmed.length) {
                $confirmed.val($chk.is(':checked') ? 1 : 0);
            }

            // Kurangi jumlah field yang dikirim (PHP max_input_vars default 1000
            // memotong field di PO besar sehingga SKU/qty baris terakhir "hilang").
            //  - Baris TIDAK dicentang  -> tidak diterima, tidak perlu dikirim.
            //  - Baris sudah tersimpan lewat autosave & expired tidak berubah
            //    -> tidak ada yang perlu diproses ulang.
            let $row = $chk.closest('tr');
            let stockIdVal = $(`#stock-id-${rowIndex}`).val();
            let skip = false;

            if (!$chk.is(':checked')) {
                skip = true;
            } else if (stockIdVal) {
                let $exp = $row.find('.input-expired');
                skip = ($exp.val() || '') === ($exp.data('orig') || '');
            }

            if (skip) {
                $row.find('input[name^="items["]').prop('disabled', true);
            }
        });
    });

    $(document).on('change', '.chk-autosave', function() {
        let $checkbox = $(this);
        let $row = $checkbox.closest('tr');

        let rowIndexForConfirm = $checkbox.data('row-index');

        if (!$checkbox.is(':checked')) {
            // Saat di-uncheck, item dianggap belum dikonfirmasi lagi
            // sehingga tidak akan ikut diproses saat form utama di-submit.
            $(`#confirmed-${rowIndexForConfirm}`).val(0);
            return; // hanya trigger AJAX saat dicentang, bukan saat di-uncheck
        }

        let productId  = $checkbox.data('product-id');
        let stockId    = $checkbox.data('stock-id');
        let sku        = $row.find('.input-sku').val();
        let expiredAt  = $row.find('.input-expired').val();
        let qty        = $row.find('.input-qty').val();

        if (!sku || qty === '' || qty === null) {
            alert('SKU dan Qty Diterima wajib diisi sebelum menyimpan.');
            $checkbox.prop('checked', false);
            return;
        }

        $checkbox.prop('disabled', true);
        $row.css('opacity', '0.6');

        $.ajax({
            url: "{{ route('pembelian.penerimaan.save-item', $pembelian->id) }}",
            method: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                product_id: productId,
                stock_id: stockId,
                sku: sku,
                expired_at: expiredAt,
                qty_diterima: qty,
            },
            dataType: 'json',
            success: function(response) {
                $row.css('opacity', '1');
                $checkbox.prop('disabled', false);

                if (response.success) {
                    $checkbox.data('stock-id', response.stock_id);

                    // PENTING: update hidden input stock_id supaya submit form utama tahu ini UPDATE bukan CREATE
                    let rowIndex = $checkbox.data('row-index');
                    $(`#stock-id-${rowIndex}`).val(response.stock_id);
                    // Tandai item ini sudah terkonfirmasi (dicentang & tersimpan),
                    // sehingga baru ikut diproses saat form utama di-submit.
                    $(`#confirmed-${rowIndex}`).val(1);

                    $row.addClass('bg-light-green');
                    // SKU & Qty dikunci setelah tersimpan, tapi Expired tetap bisa diedit lewat tombol terpisah
                    $row.find('.input-sku, .input-qty').prop('readonly', true);
                    $row.find('.btn-update-expired')
                        .prop('disabled', false)
                        .data('stock-id', response.stock_id);

                    $row.find('.input-expired').data('orig', expiredAt || '');
                    saveDraft();

                    // Munculkan tombol Batalkan langsung tanpa refresh
                    $row.find('.btn-cancel-receipt')
                        .data('stock-id', response.stock_id)
                        .data('sku', sku)
                        .prop('disabled', false)
                        .show();
                    $row.find('.cancel-placeholder').hide();
                } else {
                    alert(response.message);
                    $checkbox.prop('checked', false);
                }
            },
            error: function(xhr) {
                $row.css('opacity', '1');
                $checkbox.prop('disabled', false);
                $checkbox.prop('checked', false);
                $(`#confirmed-${rowIndexForConfirm}`).val(0);

                let msg = 'Gagal menyimpan item.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                }
                alert(msg);
            }
        });
    });

    $(document).on('click', '.btn-cancel-receipt', function() {
        let $btn    = $(this);
        let stockId = $btn.data('stock-id');
        let sku     = $btn.data('sku');
        let product = $btn.data('product');

        if (!stockId) {
            return;
        }

        if (!confirm('Batalkan penerimaan "' + product + '" (SKU ' + sku + ')?\n\nStok batch ini akan dihapus dan dikembalikan ke belum diterima, riwayat movement penerimaannya ikut dibersihkan.')) {
            return;
        }

        let $row = $btn.closest('tr');
        let $icon = $btn.find('i');
        $btn.prop('disabled', true);
        $icon.removeClass('fa-undo').addClass('fa-spinner fa-spin');

        $.ajax({
            url: "{{ route('pembelian.penerimaan.cancel-item', $pembelian->id) }}",
            method: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                stock_id: stockId,
            },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    // Halaman terkunci (completed) tidak punya isian yang bisa hilang.
                    if (IS_LOCKED) {
                        window.location.reload();
                        return;
                    }
                    resetRow($row, response);
                    $btn.prop('disabled', false);
                    $icon.removeClass('fa-spinner fa-spin').addClass('fa-undo');
                } else {
                    $btn.prop('disabled', false);
                    $icon.removeClass('fa-spinner fa-spin').addClass('fa-undo');
                    alert(response.message);
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false);
                $icon.removeClass('fa-spinner fa-spin').addClass('fa-undo');

                let msg = 'Gagal membatalkan penerimaan.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                }
                alert(msg);
            }
        });
    });

    // Kembalikan SATU baris ke status belum diterima; baris lain tidak disentuh.
    function resetRow($row, response) {
        let $chk = $row.find('.chk-autosave');
        let rowIndex = $chk.data('row-index');

        $(`#stock-id-${rowIndex}`).val('');
        $(`#confirmed-${rowIndex}`).val(0);
        $chk.prop('checked', false).data('stock-id', '');

        $row.removeClass('bg-light-green');
        $row.find('.input-qty').prop('readonly', false).val(response.qty);
        $row.find('.input-expired').data('orig', '');
        $row.find('.btn-update-expired').prop('disabled', true).data('stock-id', '');
        $row.find('.btn-cancel-receipt').data('stock-id', '').hide();
        $row.find('.cancel-placeholder').show();

        if (response.reopened) {
            $('select[name="receipt_status"]').val('draft');
        }
        saveDraft();
    }

    $(document).on('click', '.btn-update-expired', function() {
        let $btn      = $(this);
        let $row      = $btn.closest('tr');
        let stockId   = $btn.data('stock-id');
        let expiredAt = $row.find('.input-expired').val();

        if (!stockId) {
            alert('Item ini belum tersimpan. Centang checkbox terlebih dahulu sebelum update expired.');
            return;
        }

        let $icon = $btn.find('i');
        $btn.prop('disabled', true);
        $icon.removeClass('fa-check').addClass('fa-spinner fa-spin');

        $.ajax({
            url: "{{ route('pembelian.penerimaan.update-expired', $pembelian->id) }}",
            method: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                stock_id: stockId,
                expired_at: expiredAt,
            },
            dataType: 'json',
            success: function(response) {
                $btn.prop('disabled', false);
                $icon.removeClass('fa-spinner fa-spin').addClass('fa-check');

                if (response.success) {
                    $row.find('.input-expired').data('orig', expiredAt || '');
                    saveDraft();
                    $row.find('.input-expired').css('background-color', '#dff0d8');
                    setTimeout(function() {
                        $row.find('.input-expired').css('background-color', '');
                    }, 1000);
                } else {
                    alert(response.message);
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false);
                $icon.removeClass('fa-spinner fa-spin').addClass('fa-calendar');

                let msg = 'Gagal update expired.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                }
                alert(msg);
            }
        });
    });
</script>
<script>
    var $lastHighlighted = null;
    var scanFlashInterval = null; // efek kedip baris pertama; harus dihentikan saat highlight dihapus
    var SCAN_PLACEHOLDER = 'Scan / ketik sebagian barcode untuk highlight produk...';
    var SCAN_MIN_AUTO_LENGTH = 3; // ketik manual: otomatis cari setelah minimal 3 karakter

    // keepInput = true -> hanya hapus highlight, isi kolom scan dibiarkan
    // (dipakai saat user masih mengetik, supaya ketikannya tidak terhapus)
    function clearHighlight(keepInput) {
        if (scanFlashInterval) {
            clearInterval(scanFlashInterval);
            scanFlashInterval = null;
        }
        if ($lastHighlighted) {
            $lastHighlighted.each(function() {
                $(this).css('background-color', '').css('outline', '');
            });
            $lastHighlighted = null;
        }
        $('#scan-highlight-info').text('');
        if (!keepInput) {
            $('#scan-highlight-input').val('');
        }
    }

    // Cari baris produk berdasarkan barcode (data-product-code).
    // 1) Kalau ada yang cocok PERSIS, pakai itu saja (scan barcode penuh tidak ikut
    //    menyorot produk lain yang barcode-nya kebetulan memuat angka yang sama).
    // 2) Kalau tidak ada, cocokkan SEBAGIAN (di bagian mana saja): "4567" / "2345"
    //    menemukan barcode "12345678".
    function findRowsByBarcode(query) {
        var $rows = $('table tbody tr[data-product-code]');

        function codeOf(el) {
            return ($(el).attr('data-product-code') || '').toString().trim().toLowerCase();
        }

        var $exact = $rows.filter(function() {
            var code = codeOf(this);
            return code !== '' && code === query;
        });
        if ($exact.length) {
            return { $rows: $exact, exact: true };
        }

        var $partial = $rows.filter(function() {
            var code = codeOf(this);
            return code !== '' && code.indexOf(query) !== -1;
        });
        return { $rows: $partial, exact: false };
    }

    // fromScanner = true saat dipicu tombol Enter (scanner fisik biasanya mengirim Enter)
    function processHighlightScan(barcode, fromScanner) {
        barcode = (barcode || '').trim().toLowerCase();

        clearHighlight(true);
        if (!barcode) return;

        var found = findRowsByBarcode(barcode);
        var $matched = found.$rows;
        var $input = $('#scan-highlight-input');

        console.log('Barcode:', barcode);
        console.log('Matched rows:', $matched.length);

        if ($matched.length === 0) {
            $input.css('border-color', '#e74c3c');
            $('#scan-highlight-info').css('color', '#e74c3c').text('"' + barcode + '" tidak ditemukan di list');

            setTimeout(function() {
                $input.css('border-color', '');
                // Kosongkan kolom hanya untuk hasil scan (Enter) dan hanya kalau isinya belum diganti,
                // supaya ketikan manual user tidak terhapus.
                if (fromScanner && $input.val().trim().toLowerCase() === barcode) {
                    $input.val('');
                    $('#scan-highlight-info').text('');
                }
            }, 2000);
            return;
        }

        $input.css('border-color', '');
        $('#scan-highlight-info').css('color', '#00a65a')
            .text($matched.length + ' baris cocok' + (found.exact ? '' : ' (sebagian barcode)'));

        $matched.each(function() {
            $(this).css('background-color', '#fff3cd').css('outline', '2px solid #f39c12');
        });

        $lastHighlighted = $matched;

        var $firstMatch = $matched.first();
        var offsetTop = $firstMatch.offset().top;

        // Cari scroll container yang sebenarnya (AdminLTE pakai .content-wrapper)
        var $scrollContainer = $('body');
        var possibleContainers = ['.content-wrapper', '.wrapper', 'main', '.main-content'];

        $.each(possibleContainers, function(i, selector) {
            var $el = $(selector);
            if ($el.length && $el[0].scrollHeight > $el[0].clientHeight) {
                $scrollContainer = $el;
                return false;
            }
        });

        console.log('Scroll container:', $scrollContainer[0].tagName, $scrollContainer[0].className);

        var containerScrollTop = $scrollContainer.scrollTop();
        var containerOffsetTop = $scrollContainer.offset() ? $scrollContainer.offset().top : 0;
        var targetScroll = containerScrollTop + offsetTop - containerOffsetTop - 120;

        console.log('Container scrollTop:', containerScrollTop);
        console.log('Container offsetTop:', containerOffsetTop);
        console.log('Final target:', targetScroll);

        $scrollContainer.stop(true).animate({
            scrollTop: targetScroll
        }, 500, function() {
            // Hasil pencarian sudah berganti / dihapus selama animasi scroll -> jangan kedipkan baris lama
            if ($lastHighlighted !== $matched) return;

            var flashCount = 0;
            scanFlashInterval = setInterval(function() {
                $firstMatch.css('background-color', flashCount % 2 === 0 ? '#ffe082' : '#fff3cd');
                flashCount++;
                if (flashCount >= 6) {
                    clearInterval(scanFlashInterval);
                    scanFlashInterval = null;
                    $firstMatch.css('background-color', '#fff3cd');
                }
            }, 150);
        });
    }

    // Cegah submit form utama secara tidak sengaja saat tombol Enter ditekan
    // di field lain (mis. tertekan otomatis oleh scanner barcode fisik saat
    // fokus tidak berada di kolom scan). Tombol Enter di textarea tetap diizinkan.
    $('form').on('keydown', 'input:not([type=submit]):not([type=button])', function(e) {
        if (e.key === 'Enter' && this.id !== 'scan-highlight-input') {
            e.preventDefault();
        }
    });

    var scanTimer = null;

    $('#scan-highlight-input').on('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(scanTimer); // batalkan pencarian otomatis yang masih menunggu
            processHighlightScan($(this).val(), true);
        }
    });

    // Ketik manual: cari otomatis (jeda 300ms) mulai 3 karakter, hasil ikut berubah
    // saat ketikan ditambah / dikurangi. Kolom TIDAK dikosongkan saat mengetik.
    $('#scan-highlight-input').on('input', function() {
        clearTimeout(scanTimer);
        var val = $(this).val();
        if (val.trim().length >= SCAN_MIN_AUTO_LENGTH) {
            scanTimer = setTimeout(function() {
                processHighlightScan(val, false);
            }, 300);
        } else {
            clearHighlight(true);
            $(this).css('border-color', '');
        }
    });

    $('#btn-clear-highlight').on('click', function() {
        clearTimeout(scanTimer);
        clearHighlight();
        $('#scan-highlight-input').css('border-color', '').focus();
    });

    // Auto focus ke scan input saat halaman load
    $(document).ready(function() {
        $('#scan-highlight-input').focus();
    });

    // Auto focus kembali setelah scan selesai (setelah timeout not found)
    // sudah ter-handle karena input tidak di-clear otomatis

    // Kalau user klik area kosong (bukan input/button lain), kembalikan focus ke scan
    $(document).on('click', function(e) {
        var $target = $(e.target);
        var isOtherInteractive = $target.is('input, textarea, select, button, a, label') ||
                                 $target.closest('button, a, label, .select2').length;
        if (!isOtherInteractive) {
            $('#scan-highlight-input').focus();
        }
    });
</script>
@endsection