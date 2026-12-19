<script>
    $(function () {
        var $modal = $('#storeDiscountBulkModal');
        if (!$modal.length) return;

        var urls = {
            options: @json(route('outlet-prices.store-discount.options', ['outlet_id' => $selectedOutletId])),
            preview: @json(route('outlet-prices.store-discount.preview')),
            apply: @json(route('outlet-prices.store-discount.apply'))
        };
        var outletId = @json($selectedOutletId);
        var csrf = @json(csrf_token());
        var options = null;
        var applied = false;
        var PREVIEW_PAGE_SIZE = 50; // baris per halaman di popup; CSV pratinjau berisi semua baris
        var previewRows = [];
        var previewPage = 1;

        function esc(text) {
            return $('<div>').text(text == null ? '' : String(text)).html();
        }

        function money(n) {
            return 'Rp' + Math.round(Number(n) || 0).toLocaleString('id-ID');
        }

        function showError(message) {
            $('#sd-error').text(message).show();
        }

        function clearResult() {
            $('#sd-error').hide();
            $('#sd-result').empty();
            $('#sd-apply').prop('disabled', true);
        }

        // Nilai diketik gaya Indonesia: persen "12,5" -> 12.5 ; nominal "5.000" -> 5000.
        function parseValue() {
            var raw = $.trim($('#sd-value').val());
            if (raw === '') return null;
            var n = $('#sd-type').val() === 'nominal'
                ? raw.replace(/[^0-9]/g, '')
                : raw.replace(/[^0-9,.]/g, '').replace(',', '.');
            n = parseFloat(n);
            return isNaN(n) ? null : n;
        }

        function scopeLabel() {
            var scope = $('#sd-scope').val();
            if (scope === 'all') return 'semua produk outlet ini';
            return $('#sd-scope-value option:selected').text().replace(/\s*\(\d+\)$/, '') || '-';
        }

        function payload() {
            var scope = $('#sd-scope').val();
            return {
                _token: csrf,
                outlet_id: outletId,
                scope: scope,
                scope_value: scope === 'all' ? '' : $('#sd-scope-value').val(),
                type: $('#sd-type').val(),
                value: parseValue(),
                overwrite: $('#sd-overwrite').val()
            };
        }

        function fillScopeValues() {
            var scope = $('#sd-scope').val();
            var $select = $('#sd-scope-value').empty();
            $('#sd-scope-value-group').toggle(scope !== 'all');
            if (scope === 'all' || !options) return;

            var list = scope === 'folder' ? options.folders : options.brands;
            $('label[for="sd-scope-value"]').text(scope === 'folder' ? 'Awalan nama produk' : 'Brand');
            $('#sd-scope-hint').text(scope === 'folder'
                ? 'Daftar sama dengan folder di Master Harga Jual (kata pertama nama produk). Angka = jumlah aturan harga.'
                : 'Dari kolom brand di data produk; huruf besar/kecil dan spasi di pinggir diabaikan.');

            if (!list.length) {
                $select.append('<option value="">(tidak ada data)</option>');
                return;
            }
            list.forEach(function (item) {
                $select.append($('<option>').val(item.value).text(item.label + ' (' + item.total + ')'));
            });
        }

        function loadOptions() {
            $.getJSON(urls.options).done(function (data) {
                options = data;
                fillScopeValues();
            }).fail(function () {
                showError('Daftar brand gagal dimuat. Muat ulang halaman lalu coba lagi.');
            });
        }

        function renderMissing(data) {
            if (!data.missing_total) return '';
            var items = data.missing.map(function (p) {
                return '<li>' + esc((p.code || '-') + ' — ' + p.name) + '</li>';
            }).join('');
            var more = data.missing_total > data.missing.length
                ? '<li>… dan ' + (data.missing_total - data.missing.length) + ' produk lainnya</li>' : '';
            return '<div class="alert alert-warning" style="margin-top:10px">' +
                '<strong>' + data.missing_total + ' produk dilewati</strong> karena belum punya aturan harga di outlet ini ' +
                '(buat dulu lewat Tambah Aturan Harga, lalu jalankan lagi).' +
                '<ul class="sd-missing">' + items + more + '</ul></div>';
        }

        function pageList(current, total) {
            // Halaman pertama, terakhir, dan sekitar halaman yang sedang dibuka; sisanya "…".
            var pages = [];
            for (var i = 1; i <= total; i++) {
                if (i === 1 || i === total || Math.abs(i - current) <= 2) pages.push(i);
            }
            var out = [];
            pages.forEach(function (n, idx) {
                if (idx > 0 && n - pages[idx - 1] > 1) out.push('…');
                out.push(n);
            });
            return out;
        }

        function renderPreviewPage() {
            var total = Math.max(1, Math.ceil(previewRows.length / PREVIEW_PAGE_SIZE));
            previewPage = Math.min(Math.max(1, previewPage), total);
            var start = (previewPage - 1) * PREVIEW_PAGE_SIZE;
            var shown = previewRows.slice(start, start + PREVIEW_PAGE_SIZE);

            $('#sd-preview-table').html(
                '<div class="sd-preview-scroll"><table class="table table-bordered table-condensed sd-table"><thead><tr>' +
                '<th>Produk</th><th>Diskon Toko</th><th class="sd-num">Harga sebelum</th><th class="sd-num">Harga sesudah</th>' +
                '</tr></thead><tbody>' +
                shown.map(function (s) {
                    return '<tr><td>' + esc((s.code || '-') + ' — ' + s.name) + '</td>' +
                        '<td>' + esc(s.old_discount) + ' → ' + esc(s.new_discount) + '</td>' +
                        '<td class="sd-num">' + money(s.old_price) + '</td>' +
                        '<td class="sd-num">' + money(s.new_price) + '</td></tr>';
                }).join('') + '</tbody></table></div>');

            var info = '<span class="text-muted small">Menampilkan ' + (start + 1) + '–' + (start + shown.length) +
                ' dari ' + previewRows.length.toLocaleString('id-ID') + ' produk</span>';
            if (total < 2) {
                $('#sd-preview-pager').html(info);
                return;
            }

            var items = '<li class="' + (previewPage === 1 ? 'disabled' : '') + '"><a href="#" class="sd-page" data-page="' + (previewPage - 1) + '">&lsaquo; Sebelumnya</a></li>';
            pageList(previewPage, total).forEach(function (n) {
                items += n === '…'
                    ? '<li class="disabled"><span>…</span></li>'
                    : '<li class="' + (n === previewPage ? 'active' : '') + '"><a href="#" class="sd-page" data-page="' + n + '">' + n + '</a></li>';
            });
            items += '<li class="' + (previewPage === total ? 'disabled' : '') + '"><a href="#" class="sd-page" data-page="' + (previewPage + 1) + '">Berikutnya &rsaquo;</a></li>';

            $('#sd-preview-pager').html(info + '<ul class="pagination pagination-sm" style="display:block;margin:6px 0 0">' + items + '</ul>');
        }

        function renderPreview(data) {
            var html = '<div class="alert alert-info" style="margin-bottom:10px">' +
                'Cakupan: <strong>' + esc(scopeLabel()) + '</strong> — ' + data.matched + ' aturan harga cocok.<br>' +
                '<strong>' + data.to_update + '</strong> akan diubah' +
                ', ' + data.same + ' sudah sama' +
                ', ' + data.skipped_filled + ' dilewati karena Diskon Toko sudah terisi.</div>';

            if (data.exceeds > 0) {
                html += '<div class="alert alert-warning">' + data.exceeds +
                    ' produk memakai diskon nominal yang lebih besar dari Harga Aktif, jadi harganya akan menjadi Rp0. Periksa nilainya.</div>';
            }

            var rows = data.rows || [];
            previewRows = rows;
            previewPage = 1;
            if (rows.length) {
                html += '<p style="margin-bottom:4px"><strong>Produk yang akan diubah</strong> (harga jual POS)' +
                    ' <a href="#" id="sd-preview-download" class="btn btn-default btn-xs" style="margin-left:6px">' +
                    '<i class="fa fa-download"></i> Unduh pratinjau (CSV)</a></p>' +
                    '<div id="sd-preview-table"></div><div id="sd-preview-pager"></div>';
            }

            $('#sd-result').html(html + renderMissing(data));
            $('#sd-apply').prop('disabled', data.to_update < 1);
            if (rows.length) renderPreviewPage();

            if (rows.length) {
                var csv = [['Kode', 'Nama', 'Diskon Toko lama', 'Diskon Toko baru', 'Harga sebelum', 'Harga sesudah']]
                    .concat(rows.map(function (r) {
                        return [r.code, r.name, r.old_discount, r.new_discount, Math.round(r.old_price), Math.round(r.new_price)];
                    }));
                $('#sd-preview-download')
                    .attr('href', csvUrl(csv))
                    .attr('download', 'pratinjau-diskon-toko-massal-outlet' + outletId + '-' + stamp() + '.csv');
            }
        }

        function csvCell(value) {
            return '"' + String(value == null ? '' : value).replace(/"/g, '""') + '"';
        }

        // CSV dibuat di browser dari data yang sama (tidak ada beban server tambahan).
        function csvUrl(rows) {
            // Kolom Kode yang hanya berisi angka ditulis sebagai teks (="123") supaya Excel tidak mengubahnya
            // menjadi 4.89714E+12 atau membuang nol di depan.
            var csv = '\ufeffsep=;\r\n' + rows.map(function (r, rowIndex) {
                return r.map(function (value, col) {
                    return (rowIndex > 0 && col === 0 && /^[0-9]+$/.test(String(value)))
                        ? '"=""' + value + '"""'
                        : csvCell(value);
                }).join(';');
            }).join('\r\n');
            return URL.createObjectURL(new Blob([csv], {type: 'text/csv;charset=utf-8'}));
        }

        function stamp() {
            return new Date().toISOString().slice(0, 16).replace(/[-:T]/g, '');
        }

        function buildDownload(changes) {
            var rows = [['Kode', 'Nama', 'Tipe lama', 'Nilai lama', 'Tipe baru', 'Nilai baru']]
                .concat(changes.map(function (c) {
                    return [c.code, c.name, c.old_type, c.old_value, c.new_type, c.new_value];
                }));
            $('#sd-download')
                .attr('href', csvUrl(rows))
                .attr('download', 'diskon-toko-massal-outlet' + outletId + '-' + stamp() + '.csv')
                .show();
        }

        function request(url, done, $button) {
            clearResult();
            var data = payload();
            if (data.value === null) { showError('Nilai diskon harus diisi (angka).'); return; }
            if (data.scope !== 'all' && !data.scope_value) { showError('Pilih folder atau brand terlebih dahulu.'); return; }

            var label = $button.html();
            $('#sd-preview, #sd-apply').prop('disabled', true);
            $button.text('Memproses…');

            $.post(url, data).done(done).fail(function (xhr) {
                var json = xhr.responseJSON || {};
                var first = json.errors ? Object.values(json.errors)[0][0] : null;
                showError(first || json.message || 'Proses gagal. Tidak ada data yang diubah.');
            }).always(function () {
                $button.html(label);
                $('#sd-preview').prop('disabled', false);
            });
        }

        // Pindah halaman pratinjau (tidak memanggil server; baris sudah ada di browser).
        $modal.on('click', '.sd-page', function (event) {
            event.preventDefault();
            if ($(this).closest('li').hasClass('disabled')) return;
            previewPage = parseInt($(this).data('page'), 10) || 1;
            renderPreviewPage();
        });

        $('#sd-preview').on('click', function () {
            request(urls.preview, renderPreview, $(this));
        });

        $('#sd-apply').on('click', function () {
            var data = payload();
            var text = (data.type === 'percentage' ? data.value + '%' : money(data.value));
            if (!window.confirm('Terapkan Diskon Toko ' + text + ' ke ' + scopeLabel() + '?\n\n' +
                'Harga jual POS produk yang terkena akan berubah. Tidak bisa dibatalkan otomatis; ' +
                'unduh daftar perubahan setelah proses selesai.')) {
                return;
            }
            request(urls.apply, function (result) {
                applied = true;
                buildDownload(result.changes);
                $('#sd-apply').prop('disabled', true);
                $('#sd-result').html(
                    '<div class="alert alert-success"><strong>Selesai.</strong> ' + result.updated + ' aturan harga diubah, ' +
                    result.same + ' sudah sama, ' + result.skipped_filled + ' dilewati karena sudah terisi.</div>' +
                    renderMissing(result));
            }, $(this));
        });

        // Input berubah = pratinjau lama tidak berlaku lagi.
        $('#sd-scope, #sd-scope-value, #sd-type, #sd-value, #sd-overwrite').on('change input', clearResult);
        $('#sd-scope').on('change', fillScopeValues);
        $('#sd-type').on('change', function () {
            $('#sd-prefix').text($(this).val() === 'percentage' ? '%' : 'Rp');
        });

        $modal.on('show.bs.modal', function () {
            applied = false;
            clearResult();
            $('#sd-download').hide();
            loadOptions();
        });
        // Setelah diterapkan, muat ulang halaman supaya tabel menampilkan Diskon Toko yang baru.
        $modal.on('hidden.bs.modal', function () {
            if (applied) window.location.reload();
        });
    });
</script>
