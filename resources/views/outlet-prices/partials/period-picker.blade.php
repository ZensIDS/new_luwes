{{-- Kotak "Mulai" dan "Sampai" dengan kalender + jam seperti di voucher. Nilainya disalin ke input
     tanggal dan jam yang lama (disembunyikan), jadi penyimpanan dan perhitungan tidak berubah. --}}
<style>
    .daterangepicker { z-index: 1065 !important; }
    /* Posisi diatur sendiri (selalu di atas), jadi panah bawaan disembunyikan. */
    .daterangepicker.period-popup:before, .daterangepicker.period-popup:after { display: none; }
    .daterangepicker.period-popup { max-height: calc(100vh - 16px); overflow-y: auto; }
</style>
<script>
    window.addEventListener('load', function () {
        var $ = window.jQuery;
        var fields = [];

        // [input tanggal, input jam, jam awal di kalender]
        [['#sd-starts', '#sd-start-time', 0], ['#sd-ends', '#sd-end-time', 23],
         ['#promoModal [name=starts_on]', '#promoModal [name=start_time]', 0],
         ['#promoModal [name=ends_on]', '#promoModal [name=end_time]', 23]].forEach(function (pair) {
            var $date = $(pair[0]), $time = $(pair[1]);
            if (!$date.length || !$.fn.daterangepicker) return; // tanpa pustaka, input lama tetap dipakai

            var $text = $('<input type="text" class="form-control" readonly placeholder="Pilih tanggal dan jam" style="background:#fff; cursor:pointer">');
            var $clear = $('<span class="input-group-btn"><button type="button" class="btn btn-default" title="Kosongkan">&times;</button></span>');
            var $group = $('<div class="input-group"></div>').append($text, $clear).insertAfter($date);

            $date.hide().prop('required', false);
            // Sembunyikan jam lama beserta labelnya.
            if ($time.closest('.modal').is('#promoModal')) {
                $time.closest('.row').hide();
                $time.closest('.row').next('small').hide();
            } else {
                $time.hide();
                $('label[for="' + $time.attr('id') + '"]').hide();
            }

            function show() {
                var d = $date.val();
                $text.val(d ? moment(d, 'YYYY-MM-DD').format('DD/MM/YYYY') + ($time.val() ? ' ' + $time.val() : '') : '');
            }
            function open() {
                var picker = $text.data('daterangepicker');
                if (picker) { picker.remove(); $text.removeData('daterangepicker'); }
                var start = $date.val()
                    ? moment($date.val() + ' ' + ($time.val() || (pair[2] ? '23:30' : '00:00')), 'YYYY-MM-DD HH:mm')
                    : moment().startOf('day').hour(pair[2]).minute(pair[2] ? 30 : 0);
                $text.daterangepicker({
                    singleDatePicker: true,
                    timePicker: true,
                    timePickerIncrement: 30,
                    timePicker12Hour: false,
                    timePicker24Hour: true,
                    format: 'DD/MM/YYYY HH:mm',
                    locale: {format: 'DD/MM/YYYY HH:mm', applyLabel: 'Pilih', cancelLabel: 'Batal'},
                    autoUpdateInput: false,
                    startDate: start,
                    endDate: start,
                    parentEl: '#' + $date.closest('.modal').attr('id')
                });
                $text.on('apply.daterangepicker.period', function (event, p) {
                    $date.val(p.startDate.format('YYYY-MM-DD'));
                    $time.val(p.startDate.format('HH:mm'));
                    setTimeout(show, 0); // setelah pustaka selesai menulis ke kotak
                    $date.trigger('change');
                    $time.trigger('change');
                });
                var instance = $text.data('daterangepicker');
                // Pustaka memindahkan popup sendiri saat tanggal diklik; ganti dengan posisi tetap kita.
                instance.move = place;
                instance.show();
                instance.container.off('.periodpos').on('click.periodpos change.periodpos mouseup.periodpos', function () {
                    setTimeout(place, 0);
                });
                setTimeout(place, 0);
            }
            // Selalu di atas kotak; bila ruang atas kurang, menempel di tepi atas layar.
            function place() {
                var picker = $text.data('daterangepicker');
                if (!picker) return;
                var $box = picker.container.addClass('period-popup');
                var box = $text[0].getBoundingClientRect();
                var top = Math.max(8, box.top - $box.outerHeight() - 4);
                var left = Math.max(8, Math.min(box.left, window.innerWidth - $box.outerWidth() - 8));
                $box.css({position: 'fixed', top: top + 'px', left: left + 'px', right: 'auto', bottom: 'auto'});
            }

            $text.on('click', function () {
                $text.off('.period');
                open();
            });
            $clear.on('click', function () {
                $date.val('').trigger('change');
                $time.val('').trigger('change');
                show();
            });
            fields.push({modal: $date.closest('.modal'), show: show});
        });

        // Isi kotak saat popup dibuka (ubah promo).
        fields.forEach(function (f) { f.modal.on('shown.bs.modal', f.show); });

        $('#promoModal form').on('submit', function (event) {
            var $f = $(this);
            if (!$f.find('[name=starts_on]').val() || !$f.find('[name=ends_on]').val()) {
                event.preventDefault();
                alert('Isi waktu mulai dan sampai.');
            }
        });
    });
</script>
