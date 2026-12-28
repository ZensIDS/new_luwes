<script>
    $(function () {
        var $modal = $('#storeDiscountBulkModal');
        if (!$modal.length) return;

        var urls = {
            options: @json(route('outlet-prices.store-discount.options', ['outlet_id' => $selectedOutletId])),
            preview: @json(route('outlet-prices.store-discount.preview')),
            apply: @json(route('outlet-prices.store-discount.apply')),
            export: @json(route('outlet-prices.store-discount.export')),
            printLabels: @json(route('cashier.print.products')),
            schedules: @json(route('outlet-prices.store-discount.schedules', ['outlet_id' => $selectedOutletId])),
            runDue: @json(route('outlet-prices.store-discount.run-due')),
            cancel: @json(url('outlet-prices-bulk/store-discount/schedules')) + '/{id}/cancel?outlet_id=' + @json($selectedOutletId)
        };
        var isSuper = @json(auth()->user()?->role === 'superadmin');
        var outletId = @json($selectedOutletId);
        var csrf = @json(csrf_token());
        var options = null;
        var applied = false;
        var PREVIEW_PAGE_SIZE = 50; // baris per halaman di popup; Excel pratinjau berisi semua baris
        var previewRows = [];
        var schedulePage = 1;
        var scheduleRequest = null;
        var previewPage = 1;
        var formSession = 0; // naik setiap form direset, supaya balasan server dari form lama diabaikan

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
                overwrite: $('#sd-overwrite').val(),
                scope_label: scopeLabel(),
                starts_on: isSuper ? $('#sd-starts').val() : '',
                ends_on: isSuper ? $('#sd-ends').val() : '',
                start_time: isSuper ? $('#sd-start-time').val() : '',
                end_time: isSuper ? $('#sd-end-time').val() : ''
            };
        }

        function fillScopeValues() {
            var scope = $('#sd-scope').val();
            var $select = $('#sd-scope-value').empty();
            $('#sd-scope-value-group').toggle(scope !== 'all');
            if (scope === 'all' || !options) return;

            var list = {folder2: options.folders2, folder: options.folders, brand: options.brands}[scope];
            $('label[for="sd-scope-value"]').text(scope === 'brand' ? 'Brand' : 'Awalan nama produk');
            $('#sd-scope-hint').text({
                folder2: 'Dua kata pertama nama produk, mis. THE FACE dan THE ORIGINOTE terpisah. Angka = jumlah aturan harga.',
                folder: 'Satu kata pertama, sama dengan folder di Master Harga Jual. Cocok untuk brand satu kata.',
                brand: 'Dari kolom brand di data produk; huruf besar/kecil dan spasi di pinggir diabaikan.'
            }[scope]);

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

            if (data.overwritten > 0 && isSuper && $('#sd-ends').val()) {
                html += '<div class="alert alert-warning">' + data.overwritten +
                    ' aturan sudah punya Diskon Toko dan akan ditimpa. Setelah periode selesai nilainya menjadi 0, bukan kembali ke nilai lama. ' +
                    'Pilih "Lewati" bila diskon lama tidak boleh berubah.</div>';
            }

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
                    '<i class="fa fa-download"></i> Unduh pratinjau (Excel)</a></p>' +
                    '<div id="sd-preview-table"></div><div id="sd-preview-pager"></div>';
            }

            $('#sd-result').html(html + renderMissing(data));
            $('#sd-apply').prop('disabled', data.to_update < 1);
            if (rows.length) renderPreviewPage();
        }

        function hasDates() {
            return isSuper && ($('#sd-starts').val() || $('#sd-ends').val() || $('#sd-start-time').val() || $('#sd-end-time').val());
        }

        function updateApplyLabel() {
            $('#sd-apply').html('<i class="fa fa-check"></i> ' + (hasDates() ? 'Jadwalkan' : 'Terapkan'));
        }

        // Kembalikan popup ke lembaran baru: isian, hasil pratinjau, dan tombol.
        function resetForm() {
            formSession++;
            $('#sd-scope').val('folder2');
            $('#sd-type').val('percentage');
            $('#sd-prefix').text('%');
            $('#sd-value').val('');
            $('#sd-overwrite').val('1');
            $('#sd-starts, #sd-ends, #sd-start-time, #sd-end-time').val('');
            fillScopeValues();

            previewRows = [];
            previewPage = 1;
            changeRows = [];
            clearResult();
            $('#sd-download').hide();
            $('#sd-preview').prop('disabled', false).html('<i class="fa fa-search"></i> Lihat pratinjau');
            updateApplyLabel();
            $modal.find('.sd-bulk-body').scrollTop(0);
        }

        function formatDate(iso) {
            if (!iso) return '';
            var p = iso.split('-');
            return p[2] + '/' + p[1] + '/' + p[0];
        }

        var STATUS_LABEL = {
            scheduled: 'Menunggu mulai',
            active: 'Berjalan',
            ended: 'Selesai (diskon jadi 0)',
            cancelled: 'Dibatalkan',
            completed: 'Permanen (sudah diterapkan)'
        };

        function discountLabel(type, value) {
            var n = Number(value) || 0;
            return type === 'percentage' ? n.toLocaleString('id-ID') + '%' : money(n);
        }

        function periodLabel(s) {
            return formatDate(s.starts_on) + (s.start_time ? ' ' + s.start_time : '') +
                (s.ends_on ? ' – ' + formatDate(s.ends_on) + (s.end_time ? ' ' + s.end_time : '') : ' – tanpa batas');
        }

        function renderSchedules(data) {
            $('#sd-pending').toggle(data.pending > 0);
            if (data.pending > 0) {
                $('#sd-pending-badge').text(data.pending).show();
            } else {
                $('#sd-pending-badge').hide();
            }

            if (!data.schedules.length) {
                $('#sd-schedules').html('<span class="text-muted small">Belum ada jadwal.</span>');
                return;
            }

            $('#sd-schedules').html(
                '<div class="table-responsive"><table class="table table-bordered table-condensed sd-table"><thead><tr>' +
                '<th>Cakupan</th><th>Diskon</th><th>Periode</th><th>Status</th><th class="sd-num">Aturan</th><th>Aksi</th><th>Cetak label</th></tr></thead><tbody>' +
                data.schedules.map(function (s) {
                    var note = '';
                    if (s.status === 'ended' || s.status === 'cancelled') {
                        note = '<br><small class="text-muted">' + s.restored_count + ' aturan diset 0</small>';
                    }
                    var action = (s.status === 'scheduled' || s.status === 'active')
                        ? '<button type="button" class="btn btn-default btn-xs sd-cancel" data-id="' + s.id + '" data-status="' + s.status + '">' +
                          (s.status === 'active' ? 'Akhiri sekarang' : 'Batalkan') + '</button>'
                        : '';
                    var print = '';
                    if (s.status === 'scheduled' || s.status === 'active' || s.status === 'completed') {
                        [['68', 'Label 68 mm'], ['100', 'A4 (label 68 mm)']].forEach(function (p) {
                            print += '<button type="button" class="btn bg-purple btn-xs sd-print-labels" data-id="' + s.id +
                                '" data-paper="' + p[0] + '" style="display:block; width:100%; margin:2px 0"><i class="fa fa-print"></i> ' + p[1] + '</button>';
                        });
                    }
                    return '<tr><td>' + esc(s.scope_label) + '</td>' +
                        '<td class="sd-num">' + esc(discountLabel(s.type, s.value)) + '</td>' +
                        '<td style="white-space:nowrap">' + esc(periodLabel(s)) + '</td>' +
                        '<td>' + esc(STATUS_LABEL[s.status] || s.status) + note + '</td>' +
                        '<td class="sd-num">' + s.rule_count + '</td><td>' + action + '</td><td style="white-space:nowrap">' + (print || '-') + '</td></tr>';
                }).join('') + '</tbody></table></div>' + schedulePager(data));
        }

        function schedulePager(data) {
            var info = '<span class="text-muted small">Halaman ' + data.page + ' dari ' + data.last_page +
                ' — ' + data.total.toLocaleString('id-ID') + ' jadwal</span>';
            if (data.last_page < 2) return info;

            var items = '<li class="' + (data.page === 1 ? 'disabled' : '') + '"><a href="#" class="sd-sched-page" data-page="' + (data.page - 1) + '">&lsaquo; Sebelumnya</a></li>';
            pageList(data.page, data.last_page).forEach(function (n) {
                items += n === '…'
                    ? '<li class="disabled"><span>…</span></li>'
                    : '<li class="' + (n === data.page ? 'active' : '') + '"><a href="#" class="sd-sched-page" data-page="' + n + '">' + n + '</a></li>';
            });
            items += '<li class="' + (data.page === data.last_page ? 'disabled' : '') + '"><a href="#" class="sd-sched-page" data-page="' + (data.page + 1) + '">Berikutnya &rsaquo;</a></li>';

            return info + '<ul class="pagination pagination-sm" style="display:block;margin:6px 0 0">' + items + '</ul>';
        }

        function loadSchedules(page) {
            if (!isSuper) return;
            if (page) schedulePage = page;
            // Klik halaman beruntun: batalkan permintaan lama supaya hasilnya tidak menimpa yang baru.
            if (scheduleRequest) scheduleRequest.abort();
            $('#sd-schedules').css('opacity', .5);
            scheduleRequest = $.getJSON(urls.schedules + '&page=' + schedulePage).done(function (data) {
                // Halaman terakhir bisa kosong setelah data berkurang: mundur satu halaman.
                if (!data.schedules.length && schedulePage > 1) {
                    return loadSchedules(Math.max(1, data.last_page));
                }
                schedulePage = data.page;
                renderSchedules(data);
            }).fail(function (xhr, status) {
                if (status === 'abort') return;
                $('#sd-schedules').html('<span class="text-danger small">Daftar jadwal gagal dimuat.</span>');
            }).always(function (a, status) {
                if (status !== 'abort') $('#sd-schedules').css('opacity', 1);
            });
        }

        // File Excel berkop dibuat di server dari baris yang sama dengan yang tampil di popup.
        var changeRows = [];

        function downloadExcel(kind, rows) {
            var $form = $('<form method="POST" target="_blank" style="display:none"></form>').attr('action', urls.export);
            $.each({_token: csrf, outlet_id: outletId, kind: kind, scope_label: scopeLabel(), rows: JSON.stringify(rows)}, function (name, value) {
                $('<input type="hidden">').attr('name', name).val(value).appendTo($form);
            });
            $form.appendTo('body').submit().remove();
        }

        function buildDownload(changes) {
            changeRows = changes.map(function (c) {
                return {
                    code: c.code,
                    name: c.name,
                    old_discount: c.old_type ? discountLabel(c.old_type, c.old_value) : '-',
                    new_discount: discountLabel(c.new_type, c.new_value)
                };
            });
            $('#sd-download').show();
        }

        $('#sd-download').on('click', function (event) {
            event.preventDefault();
            downloadExcel('changes', changeRows);
        });

        $modal.on('click', '#sd-preview-download', function (event) {
            event.preventDefault();
            downloadExcel('preview', previewRows);
        });

        // Sama dengan "Cetak label terpilih" di halaman utama, tetapi isinya semua produk cakupan jadwal.
        $modal.on('click', '.sd-print-labels', function () {
            var $form = $('<form method="POST" target="_blank" style="display:none"></form>').attr('action', urls.printLabels);
            $.each({_token: csrf, print: 1, outlet_id: outletId, schedule_id: $(this).data('id'),
                mode: 'thermal', paper: $(this).data('paper')}, function (name, value) {
                $('<input type="hidden">').attr('name', name).val(value).appendTo($form);
            });
            $form.appendTo('body').submit().remove();
        });

        function request(url, done, $button) {
            clearResult();
            var data = payload();
            if (data.value === null) { showError('Nilai diskon harus diisi (angka).'); return; }
            if (data.scope !== 'all' && !data.scope_value) { showError('Pilih folder atau brand terlebih dahulu.'); return; }

            var label = $button.html();
            var session = formSession;
            $('#sd-preview, #sd-apply').prop('disabled', true);
            $button.text('Memproses…');

            $.post(url, data).done(function (result) {
                if (session === formSession) return done(result);
                // Popup sudah direset saat server masih memproses: jangan tampilkan hasil lama.
                // Kalau yang diproses "Terapkan", data sudah berubah, jadi halaman tetap harus dimuat ulang.
                if (url !== urls.apply) return;
                if ($modal.hasClass('in')) applied = true;
                else window.location.reload();
            }).fail(function (xhr) {
                if (session !== formSession) return;
                var json = xhr.responseJSON || {};
                var first = json.errors ? Object.values(json.errors)[0][0] : null;
                showError(first || json.message || 'Proses gagal. Tidak ada data yang diubah.');
            }).always(function () {
                if (session !== formSession) return;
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
            var confirmText = hasDates()
                ? 'Jadwalkan Diskon Toko ' + text + ' ke ' + scopeLabel() + '?\n\n' +
                  'Periode: ' + (formatDate($('#sd-starts').val()) || 'hari ini') + ' ' + $('#sd-start-time').val() + ' – ' + (formatDate($('#sd-ends').val()) || 'tanpa batas') + ' ' + $('#sd-end-time').val() + '.\n' +
                  'Setelah waktu sampai, Diskon Toko menjadi 0.'
                : 'Terapkan Diskon Toko ' + text + ' ke ' + scopeLabel() + '?\n\n' +
                  'Harga jual POS produk yang terkena akan berubah. Tidak bisa dibatalkan otomatis; ' +
                  'unduh daftar perubahan setelah proses selesai.';
            if (!window.confirm(confirmText)) {
                return;
            }
            request(urls.apply, function (result) {
                if (result.scheduled) {
                    var sch = result.schedule;
                    var running = sch.status === 'active' || sch.status === 'completed';
                    applied = running;
                    if (running && result.changes.length) buildDownload(result.changes);
                    $('#sd-apply').prop('disabled', true);
                    $('#sd-result').html('<div class="alert alert-success"><strong>' +
                        (running ? 'Jadwal dibuat dan sudah berjalan.' : 'Jadwal dibuat.') + '</strong> ' +
                        esc(sch.scope_label) + ' — ' + esc(discountLabel(sch.type, sch.value)) + ', periode ' + esc(periodLabel(sch)) + '.' +
                        (running ? '<br>' + sch.rule_count + ' aturan harga diubah.' :
                            '<br>Diskon mulai berlaku pada tanggal mulai. Sampai saat itu harga tidak berubah.') +
                        (sch.ends_on ? '<br>Setelah ' + esc(formatDate(sch.ends_on) + (sch.end_time ? ' ' + sch.end_time : '')) + ' Diskon Toko menjadi 0.' : '') + '</div>');
                    loadSchedules();
                    return;
                }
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
        $('#sd-scope, #sd-scope-value, #sd-type, #sd-value, #sd-overwrite, #sd-starts, #sd-ends, #sd-start-time, #sd-end-time').on('change input', clearResult);
        $('#sd-starts, #sd-ends, #sd-start-time, #sd-end-time').on('change input', updateApplyLabel);

        $modal.on('click', '.sd-sched-page', function (event) {
            event.preventDefault();
            if ($(this).closest('li').hasClass('disabled')) return;
            loadSchedules(parseInt($(this).data('page'), 10) || 1);
        });

        $modal.on('click', '.sd-cancel', function () {
            var $btn = $(this);
            var active = $btn.data('status') === 'active';
            if (!window.confirm(active
                ? 'Akhiri jadwal ini sekarang? Diskon Toko diset 0.'
                : 'Batalkan jadwal ini? Harga belum berubah dan tidak akan diubah.')) {
                return;
            }
            $btn.prop('disabled', true);
            $.post(urls.cancel.replace('{id}', $btn.data('id')), {_token: csrf}).done(function () {
                if (active) applied = true; // harga berubah kembali: muat ulang halaman saat popup ditutup
                loadSchedules();
            }).fail(function (xhr) {
                showError((xhr.responseJSON || {}).message || 'Jadwal gagal diubah.');
                $btn.prop('disabled', false);
            });
        });

        $('#sd-run-due').on('click', function () {
            var $btn = $(this).prop('disabled', true);
            $.post(urls.runDue, {_token: csrf}).done(function (r) {
                if (r.started || r.ended) applied = true;
                loadSchedules();
            }).fail(function () {
                showError('Jadwal gagal dijalankan.');
            }).always(function () {
                $btn.prop('disabled', false);
            });
        });
        $('#sd-scope').on('change', fillScopeValues);
        $('#sd-type').on('change', function () {
            $('#sd-prefix').text($(this).val() === 'percentage' ? '%' : 'Rp');
        });

        if (isSuper) {
            $.getJSON(urls.schedules).done(function (data) {
                if (data.pending > 0) $('#sd-pending-badge').text(data.pending).show();
            });
        }

        $modal.on('show.bs.modal', function () {
            applied = false;
            resetForm();
            loadSchedules(1);
            loadOptions();
        });
        // Setelah diterapkan, muat ulang halaman supaya tabel menampilkan Diskon Toko yang baru.
        $modal.on('hidden.bs.modal', function () {
            if (applied) window.location.reload();
        });
    });
</script>