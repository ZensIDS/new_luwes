{{-- Diskon Toko massal: hanya mengisi disc_toko_* pada aturan harga yang sudah ada di outlet ini. --}}
<div class="modal fade" id="storeDiscountBulkModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">Diskon Toko Massal</h4>
            </div>
            <div class="modal-body sd-bulk-body">
                <p class="text-muted small" style="margin-top:0">
                    Mengisi <strong>Diskon Toko</strong> untuk banyak produk sekaligus di outlet ini. Hanya Diskon Toko yang diubah;
                    HPP, pajak, margin, dan komponen harga lain tidak disentuh. Produk yang belum punya aturan harga dilewati.
                </p>

                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="sd-scope">Cakupan</label>
                        <select id="sd-scope" class="form-control">
                            <option value="folder2">Awalan 2 kata nama produk (brand)</option>
                            <option value="folder">Awalan 1 kata nama produk</option>
                            <option value="brand">Kolom brand di data produk</option>
                            <option value="all">Semua produk outlet ini</option>
                        </select>
                    </div>
                    <div class="col-sm-8 form-group" id="sd-scope-value-group">
                        <label for="sd-scope-value">Brand</label>
                        <select id="sd-scope-value" class="form-control"></select>
                        <span class="help-block" id="sd-scope-hint" style="margin-bottom:0"></span>
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="sd-type">Tipe potongan</label>
                        <select id="sd-type" class="form-control">
                            <option value="percentage">% — Persentase</option>
                            <option value="nominal">Rp — Nominal</option>
                        </select>
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="sd-value">Nilai Diskon Toko</label>
                        <div class="input-group">
                            <span class="input-group-addon" id="sd-prefix">%</span>
                            <input type="text" id="sd-value" class="form-control" inputmode="decimal" placeholder="0" autocomplete="off">
                        </div>
                        <span class="help-block" style="margin-bottom:0">Isi 0 untuk menghapus Diskon Toko.</span>
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="sd-overwrite">Jika Diskon Toko sudah terisi</label>
                        <select id="sd-overwrite" class="form-control">
                            <option value="1">Timpa dengan nilai baru</option>
                            <option value="0">Lewati (hanya isi yang masih kosong)</option>
                        </select>
                    </div>
                </div>

                @if (auth()->user()?->role === 'superadmin')
                    <div class="row">
                        <div class="col-sm-4 form-group">
                            <label for="sd-starts">Berlaku mulai</label>
                            <input type="date" id="sd-starts" class="form-control" min="{{ now()->toDateString() }}">
                            <label for="sd-start-time" class="small text-muted" style="margin-top:4px">Jam mulai (opsional)</label>
                            <input type="time" id="sd-start-time" class="form-control">
                            <span class="help-block" style="margin-bottom:0">Kosong = langsung berlaku.</span>
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="sd-ends">Berlaku sampai</label>
                            <input type="date" id="sd-ends" class="form-control" min="{{ now()->toDateString() }}">
                            <label for="sd-end-time" class="small text-muted" style="margin-top:4px">Jam sampai (opsional)</label>
                            <input type="time" id="sd-end-time" class="form-control">
                            <span class="help-block" style="margin-bottom:0">Kosong = tanpa batas waktu.</span>
                        </div>
                        <div class="col-sm-4 form-group">
                            <p class="text-muted small" style="margin-top:25px">
                                Setelah tanggal sampai, Diskon Toko menjadi 0. Harga dan tanggal di aturan harga tidak berubah.
                            </p>
                        </div>
                    </div>
                @endif

                <div class="alert alert-danger" id="sd-error" style="display:none"></div>
                <div id="sd-result"></div>

                @if (auth()->user()?->role === 'superadmin')
                    <hr style="margin:16px 0 10px">
                    <div class="alert alert-warning" id="sd-pending" style="display:none">
                        Ada jadwal yang menunggu diproses (penjadwal otomatis belum menjalankannya).
                        <button type="button" class="btn btn-warning btn-xs" id="sd-run-due" style="margin-left:6px">Jalankan sekarang</button>
                    </div>
                    <p style="margin-bottom:4px"><strong>Jadwal Diskon Toko massal</strong> (outlet ini)</p>
                    <div id="sd-schedules"><span class="text-muted small">Memuat…</span></div>
                @endif
            </div>
            <div class="modal-footer">
                <a href="#" class="btn btn-default pull-left" id="sd-download" style="display:none">
                    <i class="fa fa-download"></i> Unduh daftar perubahan (Excel)
                </a>
                <button type="button" class="btn btn-default" data-dismiss="modal" id="sd-close">Tutup</button>
                <button type="button" class="btn btn-info" id="sd-preview"><i class="fa fa-search"></i> Lihat pratinjau</button>
                <button type="button" class="btn btn-warning" id="sd-apply" disabled><i class="fa fa-check"></i> Terapkan</button>
            </div>
        </div>
    </div>
</div>
<style>
    #storeDiscountBulkModal .sd-bulk-body { max-height: 70vh; overflow-y: auto; }
    #storeDiscountBulkModal .sd-table th, #storeDiscountBulkModal .sd-table td { white-space: normal; word-break: break-word; vertical-align: middle; }
    #storeDiscountBulkModal .sd-preview-scroll { overflow-x: auto; }
        #storeDiscountBulkModal .sd-num { white-space: nowrap; text-align: right; }
    #storeDiscountBulkModal .sd-missing { max-height: 160px; overflow-y: auto; font-size: 12px; margin: 6px 0 0; padding-left: 18px; }
</style>