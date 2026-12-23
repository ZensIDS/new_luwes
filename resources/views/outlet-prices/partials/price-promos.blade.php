{{-- Diskon berjangka: baris kedua di bawah produk (DataTables child row), popup isian, dan cetak label. --}}
@php
    $promoRows = \Illuminate\Support\Facades\Schema::hasTable('outlet_price_promos')
        ? \App\Models\OutletPricePromo::where('outlet_id', $selectedOutletId)
            ->whereDate('ends_on', '>=', today()->toDateString())->orderBy('starts_on')->get()
        : collect();
    $discounts = \App\Models\OutletPricePromo::DISCOUNTS;
    $promoData = $promoRows->map(fn ($p) => $p->only(collect($discounts)->keys()
        ->flatMap(fn ($key) => ["{$key}_type", "{$key}_value"])->all()) + [
        'id' => $p->id, 'product_id' => $p->product_id,
        'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on->toDateString(),
        'period' => $p->periodLabel(), 'running' => $p->starts_on->lte(today()),
        'delete_url' => route('outlet-prices.promos.destroy', $p),
    ])->values();
    $upcomingDates = $promoRows->groupBy(fn ($p) => $p->starts_on->toDateString());
@endphp

<div id="promo-print-bar" style="display:none; margin:8px 0">
    <span class="text-muted">Cetak semua label diskon berjangka yang mulai tanggal:</span>
    <select id="promo-print-date" class="form-control input-sm" style="display:inline-block; width:auto">
        @foreach ($upcomingDates as $date => $items)
            <option value="{{ $date }}">{{ \Illuminate\Support\Carbon::parse($date)->format('d/m/Y') }} ({{ $items->count() }} produk)</option>
        @endforeach
    </select>
    <button type="button" class="btn bg-purple btn-sm promo-print" data-paper="68"><i class="fa fa-print"></i> Label 68 mm</button>
    <button type="button" class="btn bg-purple btn-sm promo-print" data-paper="100"><i class="fa fa-print"></i> A4 (label 68 mm)</button>
</div>

<div class="modal fade" id="promoModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route('outlet-prices.promos.store') }}">
            @csrf
            <input type="hidden" name="outlet_id" value="{{ $selectedOutletId }}">
            <input type="hidden" name="product_id">
            <input type="hidden" name="promo_id">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">Diskon berjangka</h4>
                <small class="text-muted" id="promo-product"></small>
            </div>
            <div class="modal-body">
                <p class="text-muted small">Kosongkan diskon yang ingin tetap mengikuti aturan permanen. Isi 0 untuk mematikannya selama periode.</p>
                @foreach ($discounts as $key => $title)
                    <div class="form-group">
                        <label>{{ $title }}</label>
                        <div class="row">
                            <div class="col-xs-4">
                                <select name="{{ $key }}_type" class="form-control">
                                    <option value="percentage">Persen</option>
                                    <option value="nominal">Rupiah</option>
                                </select>
                            </div>
                            <div class="col-xs-8"><input type="text" inputmode="decimal" name="{{ $key }}_value" class="form-control"></div>
                        </div>
                    </div>
                @endforeach
                <div class="row">
                    <div class="col-xs-6"><label>Mulai</label><input type="date" name="starts_on" class="form-control" required></div>
                    <div class="col-xs-6"><label>Sampai</label><input type="date" name="ends_on" class="form-control" required></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Tutup</button>
                <button type="submit" class="btn btn-primary">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script>
    // jQuery dan DataTables dimuat setelah konten, jadi tunggu halaman selesai.
    window.addEventListener('load', function () {
        var promos = @json($promoData);
        var discounts = @json($discounts);
        var printUrl = @json(route('cashier.print.products'));
        var csrf = @json(csrf_token());
        var outletId = @json($selectedOutletId);
        var $table = $('#example1');

        function esc(v) { return $('<div>').text(v == null ? '' : v).html(); }
        function disc(type, value) {
            return type === 'percentage' ? value + '%' : 'Rp ' + Number(value).toLocaleString('id-ID');
        }
        function printButtons(id) {
            return [['68', 'Label 68 mm'], ['100', 'A4 (label 68 mm)']].map(function (p) {
                return '<button type="button" class="btn bg-purple btn-xs promo-print" data-id="' + id + '" data-paper="' + p[0] +
                    '"><i class="fa fa-print"></i> ' + p[1] + '</button>';
            }).join(' ');
        }
        function promoHtml(p) {
            // Tampilkan hanya diskon yang diisi; sisanya mengikuti aturan permanen.
            var filled = $.map(discounts, function (title, key) {
                if (p[key + '_value'] === null) return null;
                return esc(title + ': ' + disc(p[key + '_type'], p[key + '_value']));
            }).join(' &middot; ');
            return '<div style="padding:2px 8px"><span class="label ' + (p.running ? 'label-success">Berjalan' : 'label-warning">Akan datang') + '</span> ' +
                '<b>Berjangka ' + esc(p.period) + '</b> &middot; ' + filled + ' &nbsp; ' +
                '<button type="button" class="btn btn-warning btn-xs promo-open" data-id="' + p.id + '">Ubah</button> ' +
                '<button type="button" class="btn btn-danger btn-xs promo-delete" data-id="' + p.id + '">Hapus</button> ' +
                printButtons(p.id) + '</div>';
        }

        function productId($tr) { return Number($tr.find('[data-field="code"]').data('id')); }

        function decorate() {
            var dt = $.fn.DataTable.isDataTable('#example1') ? $table.DataTable() : null;
            if (!dt) return;
            dt.rows({page: 'current'}).every(function () {
                var $tr = $(this.node()), id = productId($tr);
                if (!$tr.find('.promo-add').length) {
                    $tr.find('td:last').append(' <button type="button" class="btn btn-info promo-add">Diskon berjangka</button>');
                }
                var list = promos.filter(function (p) { return p.product_id === id; });
                if (list.length) this.child(list.map(promoHtml).join('')).show();
            });
        }
        $table.on('draw.dt init.dt', decorate);
        // Tunggu inisialisasi DataTables halaman selesai.
        setTimeout(function () {
            decorate();
            if (promos.length) $('#promo-print-bar').insertBefore($table.closest('.dataTables_wrapper')).show();
        }, 0);

        function openModal(productIdValue, name, p) {
            var $m = $('#promoModal');
            $m.find('form')[0].reset();
            $m.find('[name=product_id]').val(productIdValue);
            $m.find('[name=promo_id]').val(p ? p.id : '');
            if (p) {
                var fields = ['starts_on', 'ends_on'];
                $.each(discounts, function (key) { fields.push(key + '_type', key + '_value'); });
                fields.forEach(function (k) {
                    var v = p[k];
                    if (v !== null && k.indexOf('_value') > 0) v = String(v).replace('.', ',');
                    $m.find('[name=' + k + ']').val(v);
                });
            }
            $('#promo-product').text(name);
            $m.modal('show');
        }

        $(document).on('click', '.promo-add', function () {
            var $tr = $(this).closest('tr');
            openModal(productId($tr), $tr.find('[data-field="name"]').data('value'), null);
        });
        $(document).on('click', '.promo-open', function () {
            var id = $(this).data('id');
            var p = promos.filter(function (x) { return x.id === id; })[0];
            var name = $(this).closest('tr').prev().find('[data-field="name"]').data('value');
            openModal(p.product_id, name, p);
        });
        function post(url, fields, newTab) {
            var $f = $('<form method="POST" style="display:none"></form>').attr('action', url);
            if (newTab) $f.attr('target', '_blank');
            fields._token = csrf;
            $.each(fields, function (n, v) { $('<input type="hidden">').attr('name', n).val(v).appendTo($f); });
            $f.appendTo('body').submit().remove();
        }
        $(document).on('click', '.promo-delete', function () {
            var id = $(this).data('id');
            var p = promos.filter(function (x) { return x.id === id; })[0];
            if (confirm('Hapus diskon berjangka ini? Harga kembali ke aturan permanen.')) {
                post(p.delete_url, {_method: 'DELETE', outlet_id: outletId}, false);
            }
        });
        $(document).on('click', '.promo-print', function () {
            var fields = {print: 1, outlet_id: outletId, mode: 'warna', paper: $(this).data('paper')};
            if ($(this).data('id')) fields.promo_id = $(this).data('id');
            else fields.promo_date = $('#promo-print-date').val();
            post(printUrl, fields, true);
        });
    });
</script>
