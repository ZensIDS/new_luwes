<?php

namespace App\Exports\LaporanToko;

use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** B1 sheet 2: rekap per metode pembayaran, bon, voucher, setoran akhir. */
class OutletPenjualanRekapSheet extends BaseLaporanTokoExport
{
    public function __construct(private readonly Request $request, private readonly array $data) {}

    protected function makeMeta(): ReportMeta
    {
        $meta = ReportMeta::fromRequest($this->request, 'REKAP PENJUALAN OUTLET', 'Penjualan-Toko', ['outlet', 'kasir', 'kategori']);

        return empty($this->data['summary']['before_voucher']) ? $meta : $meta->withInfo(['Keterangan' => 'Belum dikurangi voucher/cashback dan charge']);
    }

    protected function sheetName(): string
    {
        return 'Rekap';
    }

    /** Pola toko (huruf 18, A4 portrait, wrap, tanpa footer): todolist_font_laporan_toko. */
    protected function tokoLayout(): bool
    {
        return true;
    }

    protected function build(SheetWriter $w, Worksheet $sheet, ReportMeta $meta): void
    {
        $summary = $this->data['summary'] ?? [];

        $w->columns([
            ['h' => 'Keterangan', 'min' => 24, 'max' => 30, 'wrap' => true],
            ['h' => 'Nilai', 'fmt' => Theme::FMT_RUPIAH, 'min' => 17],
        ])->kop()->info()->header();

        $w->section('Penjualan per Metode Pembayaran');
        $first = null;
        foreach (($this->data['paymentMethods'] ?? []) as $method => $amount) {
            $r = $w->row([$method, (float) $amount]);
            $first ??= $r;
        }
        $hasCharge = ($summary['total_charge'] ?? null) !== null;
        $w->totalRow($hasCharge ? 'Total Sebelum Charge' : 'Total Penjualan', $first === null ? [] : [2 => 'sum'], [
            'from' => $first ?? 0, 'to' => $first === null ? -1 : $w->currentRow() - 1, 'sub' => true,
        ]);
        // Tahap D4: charge per nota dipisah dari pendapatan (tidak tampil saat difilter kategori).
        if ($hasCharge) {
            $w->row(['Total Charge', (float) $summary['total_charge']]);
            $w->totalRow('Total + Charge', [2 => (float) $summary['total_plus_charge']], ['sub' => true]);
        }

        // Bon dan Setoran Akhir adalah angka kas per kasir, bukan per produk: disembunyikan saat filter kategori aktif.
        $categoryFiltered = (bool) ($summary['category_filtered'] ?? false);

        $w->section($categoryFiltered ? 'Lainnya (Bon dan Setoran Akhir tidak ditampilkan: laporan difilter kategori)' : 'Lainnya');
        if (($summary['total_kresek'] ?? null) !== null) {
            $w->row(['Total Kantong Plastik (sudah termasuk di total)', (float) $summary['total_kresek']]);
        }
        if (! $categoryFiltered) {
            $w->row(['Bon', (float) ($summary['bon'] ?? 0)]);
        }
        if (($summary['total_voucher'] ?? null) !== null) {
            $w->row(['Total Voucher', (float) $summary['total_voucher']]);
        }
        if (! $categoryFiltered) {
            $w->row(['Setoran Akhir', (float) ($summary['setoran_akhir'] ?? 0)]);
        }
        $w->row(['Jumlah Transaksi', (int) ($summary['jumlah_transaksi'] ?? 0)], [
            'fmt' => [2 => Theme::FMT_NUMBER],
        ]);
    }
}