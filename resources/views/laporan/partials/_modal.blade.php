{{--
    Modal filter laporan.
    Variabel: $r (definisi laporan), $outlets, $cashiers, $rafaksis (opsional), $categories (opsional).
    Setiap input memakai atribut data-param, nama parameter query saat export.
--}}
<div id="modal_{{ $r['id'] }}" class="modal fade rpt-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title rpt-c-{{ $r['color'] }}">
                    <span class="rpt-icon rpt-c-{{ $r['color'] }}"><i class="fa {{ $r['icon'] }}"></i></span>
                    {{ $r['title'] }}
                </h4>
            </div>

            <div class="modal-body">
                <p class="rpt-desc">{{ $r['desc'] }}</p>

                @if (!empty($r['date']))
                    <div class="rpt-presets">
                        <button type="button" class="btn btn-default btn-xs js-preset" data-range="today">Hari ini</button>
                        <button type="button" class="btn btn-default btn-xs js-preset" data-range="7d">7 hari terakhir</button>
                        <button type="button" class="btn btn-default btn-xs js-preset" data-range="month">Bulan ini</button>
                        <button type="button" class="btn btn-default btn-xs js-preset" data-range="lastmonth">Bulan lalu</button>
                    </div>
                    <div class="row">
                        <div class="col-sm-6 form-group">
                            <label>Tanggal mulai</label>
                            <input type="date" class="form-control js-start" data-param="tanggal_mulai"
                                value="{{ now()->startOfMonth()->format('Y-m-d') }}">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Tanggal selesai</label>
                            <input type="date" class="form-control js-end" data-param="tanggal_selesai"
                                value="{{ now()->format('Y-m-d') }}">
                        </div>
                    </div>
                @endif

                @if (!empty($r['single_date']))
                    <div class="rpt-presets">
                        <button type="button" class="btn btn-default btn-xs js-preset-day" data-offset="0">Hari ini</button>
                        <button type="button" class="btn btn-default btn-xs js-preset-day" data-offset="-1">Kemarin</button>
                    </div>
                    <div class="form-group">
                        <label>Tanggal</label>
                        <input type="date" class="form-control js-day" data-param="tanggal"
                            value="{{ now()->format('Y-m-d') }}">
                    </div>
                @endif

                @if (!empty($r['outlet']))
                    @php $outletRequired = !empty($r['outlet_required']); @endphp
                    <div class="form-group">
                        <label>Outlet @if ($outletRequired)<span class="text-red">*</span>@endif</label>
                        <select class="form-control" data-param="outlet_id" @if ($outletRequired) data-required="1" @endif>
                            <option value="">{{ $outletRequired ? '-- Pilih outlet --' : 'Semua outlet' }}</option>
                            @foreach ($outlets as $outlet)
                                <option value="{{ $outlet->id }}" {{ $outletRequired && $outlets->count() === 1 ? 'selected' : '' }}>{{ $outlet->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                @if (!empty($r['brand']))
                    <div class="form-group">
                        <label>Brand (nama depan barang){!! !empty($r['brand_required']) ? ' <span class="text-red">*</span>' : '' !!}</label>
                        <select class="form-control js-brand" data-param="brand" style="width:100%;"
                            {{ !empty($r['brand_required']) ? 'data-required=1' : '' }}
                            data-url="{{ route('laporan.outlet.stok-harian.brands') }}"
                            data-placeholder="Ketik 2 huruf nama depan, mis. IN"><option value=""></option></select>
                        <span class="help-block" style="margin-bottom:0;">
                            Ketik minimal 2 huruf, lalu pilih brand dari daftar.{{ empty($r['brand_required']) ? ' Kosongkan untuk semua brand.' : ' Wajib dipilih.' }}
                        </span>
                        @if (!empty($r['brand_required']))
                            <p class="rpt-error js-brand-error"><i class="fa fa-exclamation-circle"></i> Pilih brand terlebih dahulu.</p>
                        @endif
                    </div>
                @endif

                @if (!empty($r['cashier']))
                    <div class="form-group">
                        <label>Akun kasir</label>
                        <select class="form-control" data-param="kasir_id">
                            <option value="">Semua kasir</option>
                            {{-- 'cashier_role' => 'kasir' pada definisi laporan: hanya akun ber-role kasir yang bisa dipilih. --}}
                            @foreach ($cashiers->where('role', 'kasir') as $cashier)
                                <option value="{{ $cashier->id }}">{{ $cashier->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                @if (!empty($r['rafaksi']))
                    {{-- Kosong = semua rafaksi; "Pilih rafaksi" mengirim promotion_ids[] (boleh lebih dari satu). --}}
                    <div class="form-group js-rafaksi-box">
                        <label>Rafaksi</label>
                        <div class="rpt-choice">
                            <label class="radio-inline">
                                <input type="radio" class="js-rafaksi-mode" name="rafaksi_mode_{{ $r['id'] }}" value="all" checked> Semua rafaksi
                            </label>
                            <label class="radio-inline">
                                <input type="radio" class="js-rafaksi-mode" name="rafaksi_mode_{{ $r['id'] }}" value="selected"> Pilih rafaksi tertentu
                            </label>
                        </div>
                        <div class="js-rafaksi-picker" style="display:none; margin-top:8px;">
                            <select class="form-control js-rafaksi-select" data-param="promotion_ids" multiple style="width:100%;"
                                data-placeholder="Klik / ketik nama rafaksi, boleh lebih dari satu">
                                @foreach ($rafaksis as $rafaksi)
                                    <option value="{{ $rafaksi->id }}">
                                        {{ $rafaksi->name }}
                                        ({{ optional($rafaksi->start_at)->format('d/m/Y') ?? '-' }} - {{ optional($rafaksi->end_at)->format('d/m/Y') ?? '-' }})
                                    </option>
                                @endforeach
                            </select>
                            <span class="help-block" style="margin-bottom:0;">
                                <a href="#" class="js-rafaksi-all">Pilih semua</a> &middot; <a href="#" class="js-rafaksi-none">Kosongkan</a>
                                &middot; <span class="js-rafaksi-count">0 dipilih</span>.
                                Periode laporan mengikuti tanggal rafaksi yang dipilih; tiap rafaksi tampil sebagai tabel sendiri.
                            </span>
                            <p class="rpt-error js-rafaksi-error"><i class="fa fa-exclamation-circle"></i> Pilih minimal satu rafaksi, atau pilih "Semua rafaksi".</p>
                        </div>
                    </div>
                @endif

                @if (!empty($r['category']))
                    {{-- Kosong = semua kategori (default); "Pilih kategori" mengirim category_ids[] (boleh lebih dari satu). --}}
                    <div class="form-group js-category-box">
                        <label>Kategori Produk</label>
                        <div class="rpt-choice">
                            <label class="radio-inline">
                                <input type="radio" class="js-category-mode" name="category_mode_{{ $r['id'] }}" value="all" checked> Semua kategori
                            </label>
                            <label class="radio-inline">
                                <input type="radio" class="js-category-mode" name="category_mode_{{ $r['id'] }}" value="selected"> Pilih kategori tertentu
                            </label>
                        </div>
                        <div class="js-category-picker" style="display:none; margin-top:8px;">
                            <select class="form-control js-category-select" data-param="category_ids" multiple style="width:100%;"
                                data-placeholder="Klik / ketik nama kategori, boleh lebih dari satu">
                                @foreach (($categories ?? []) as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endforeach
                                @if (!empty($r['kresek']))
                                    {{-- Kategori virtual (kresek bukan produk): dikirim sebagai include_kresek=1, bukan category_ids[]. --}}
                                    <option value="{{ \App\Services\OutletLaporanService::KRESEK_KEY }}">{{ \App\Services\OutletLaporanService::KRESEK_LABEL }}</option>
                                @endif
                            </select>
                            <span class="help-block" style="margin-bottom:0;">
                                <a href="#" class="js-category-all">Pilih semua</a> &middot; <a href="#" class="js-category-none">Kosongkan</a>
                                &middot; <span class="js-category-count">0 dipilih</span>.
                                Bon dan Setoran Akhir tidak ditampilkan bila laporan difilter per kategori.
                            </span>
                            <p class="rpt-error js-category-error"><i class="fa fa-exclamation-circle"></i> Pilih minimal satu kategori, atau pilih "Semua kategori".</p>
                        </div>
                    </div>
                @endif

                @if (empty($r['date']) && empty($r['single_date']) && empty($r['outlet']) && empty($r['cashier']) && empty($r['rafaksi']))
                    <p class="text-muted" style="margin:0;">Laporan ini tidak memerlukan filter.</p>
                @endif

                <p class="rpt-error js-date-error"><i class="fa fa-exclamation-circle"></i> Tanggal mulai tidak boleh lebih besar dari tanggal selesai.</p>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Batal</button>
                @if (\App\Http\Controllers\LaporanPreviewController::supports($r['id']))
                    <button type="button" class="btn btn-info js-preview" data-url="{{ route('laporan.outlet.preview', $r['id']) }}" data-title="{{ $r['title'] }}">
                        <i class="fa fa-eye"></i> Preview
                    </button>
                @endif
                <a href="{{ route($r['xls']) }}" class="btn btn-success js-export" data-url="{{ route($r['xls']) }}">
                    <i class="fa fa-file-excel-o"></i> Unduh Excel
                </a>
            </div>
        </div>
    </div>
</div>