<?php

namespace App\Exports;

use App\Exports\LaporanToko\BaseLaporanTokoExport;
use App\Exports\LaporanToko\ReportMeta;
use App\Exports\LaporanToko\SheetWriter;
use App\Exports\LaporanToko\Theme;
use App\Models\CashierDrawerEntry;
use App\Models\CashierSession;
use App\Models\Outlet;
use App\Services\OutletLaporanService;
use App\Support\OutletAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Laporan Toko: Penjualan Kassa harian (satu baris per sesi kassa).
 *
 * Kolom: Nama Kassa (akun kassa), Nama Kasir (semua shift di sesi itu, satu per baris), Saldo Awal,
 * Penjualan Tunai, Penjualan per metode bayar non-tunai (kolom dinamis), Total Non Tunai, Total Pendapatan
 * (tunai + non-tunai, semua metode), Bon, Setoran (setoran tutup kasir), Setoran Total (Bon + Setoran).
 *
 * Parameter request: tanggal (Y-m-d, default hari ini), category_ids[] (opsional; kosong = semua kategori), include_kresek=1 (opsional; kategori virtual "Kantong Plastik"), outlet_id (opsional; staff-outlet terkunci ke outletnya).
 * Sesi dipilih menurut tanggal buka. Sesi belum tutup tetap tampil (tanda "BELUM TUTUP", setoran "-").
 * Penjualan memakai CashierSession::breakdownFor() (paid, belum dihapus; sama dengan Tutup Kasir).
 * Filter kategori (category_ids[]): penjualan dihitung dari barang pada kategori itu saja; Bon dan Setoran Total
 * tidak bisa dipecah per kategori sehingga ditulis "-" dan tidak dijumlahkan (sama dengan Penjualan Outlet).
 */
class KassaHarianExport extends BaseLaporanTokoExport
{
    private ?int $outletId = null;
    private ?Carbon $date = null;
    /** @var int[] kosong = semua kategori */
    private array $categoryIds = [];
    /** Kategori virtual "Kantong Plastik" dipilih. */
    private bool $includeKresek = false;
    private bool $resolved = false;
    private ?array $data = null;

    public function __construct(private readonly Request $request) {}

    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }

        $this->outletId = OutletAccess::id($this->request, false);
        $this->categoryIds = OutletLaporanService::categoryIdsFromRequest($this->request);
        $this->includeKresek = OutletLaporanService::includeKresekFromRequest($this->request);
        $this->date = Carbon::parse($this->request->input('tanggal') ?: now()->toDateString())->startOfDay();
        $this->resolved = true;
    }

    public function fileName(): string
    {
        $this->resolve();
        $outlet = $this->outletId
            ? (string) Outlet::whereKey($this->outletId)->value('name')
            : 'Semua-Outlet';
        $slug = trim((string) preg_replace('/[^A-Za-z0-9\-]+/', '-', $outlet), '-') ?: 'Outlet';

        return sprintf('Laporan-Kassa-Harian-%s_%s.xlsx', $slug, $this->date->format('Y-m-d'));
    }

    /**
     * @return array{rows: array<int,array<string,mixed>>, methods: string[], open: int, category_filtered: bool, kresek_shown: bool}
     */
    private function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }
        $this->resolve();

        $sessions = CashierSession::query()
            ->with(['outlet:id,name', 'cashier:id,name,role', 'shifts'])
            ->whereBetween('opened_at', [$this->date->copy()->startOfDay(), $this->date->copy()->endOfDay()])
            // Hanya sesi milik akun ber-role kasir (siapa pun yang melihat laporan); superadmin/owner tidak masuk.
            ->whereHas('cashier', fn ($query) => $query->where('role', 'kasir'))
            ->when($this->outletId, fn ($query) => $query->where('outlet_id', $this->outletId))
            ->orderBy('outlet_id')
            ->orderBy('opened_at')
            ->get();

        $ids = $sessions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $breakdowns = CashierSession::breakdownFor($ids);

        // BON / kas masuk per sesi: satu query (soft delete otomatis dibuang oleh model).
        $drawer = [];
        if ($ids) {
            $entries = CashierDrawerEntry::query()
                ->whereIn('cashier_session_id', $ids)
                ->whereIn('type', ['bon', 'cash_out', 'cash_in'])
                ->selectRaw('cashier_session_id, type, SUM(amount) as total')
                ->groupBy('cashier_session_id', 'type')
                ->get();

            foreach ($entries as $entry) {
                $key = (int) $entry->cashier_session_id;
                $field = $entry->type === 'cash_in' ? 'cash_in' : 'bon';
                $drawer[$key][$field] = ($drawer[$key][$field] ?? 0.0) + (float) $entry->total;
            }
        }

        // Retur penjualan di sesi ini: uang kembali ke pembeli MENGURANGI pendapatan (tunai);
        // selisih yang dibayar pembeli untuk barang pengganti lebih mahal MENAMBAH pendapatan sesuai metode bayarnya.
        $refunds = [];
        if ($ids) {
            foreach (\App\Models\RefundPenjualan::query()->whereIn('cashier_session_id', $ids)->get(['cashier_session_id', 'refund_amount', 'difference', 'payment_method_name']) as $refund) {
                $key = (int) $refund->cashier_session_id;
                $refunds[$key]['refund'] = ($refunds[$key]['refund'] ?? 0.0) + (float) $refund->refund_amount;
                if ((float) $refund->difference > 0) {
                    $method = trim((string) $refund->payment_method_name) ?: 'Tunai';
                    $refunds[$key]['extra'][$method] = ($refunds[$key]['extra'][$method] ?? 0.0) + (float) $refund->difference;
                }
            }
        }

        // Total Kantong Plastik per sesi (informasi; nilainya sudah termasuk di Penjualan Tunai/Non Tunai).
        $kresekBySession = [];
        if ($ids) {
            foreach (\Illuminate\Support\Facades\DB::table('penjualan_kreseks as pk')
                ->join('penjualans as p', 'p.id', '=', 'pk.penjualan_id')
                ->whereIn('p.cashier_session_id', $ids)
                ->where('p.status', 'paid')
                ->whereNull('p.deleted_at')
                ->whereNull('pk.deleted_at')
                ->selectRaw('p.cashier_session_id as sid, SUM(pk.subtotal) as total')
                ->groupBy('p.cashier_session_id')
                ->get() as $kresekRow) {
                $kresekBySession[(int) $kresekRow->sid] = (float) $kresekRow->total;
            }
        }

        $categoryFiltered = OutletLaporanService::categoryFilterActive($this->categoryIds, $this->includeKresek);
        // Difilter kategori barang TANPA Kantong Plastik: kresek tidak ikut hitungan, kolomnya diisi "-".
        $kresekShown = ! $categoryFiltered || $this->includeKresek;
        $categorySales = $categoryFiltered
            ? app(OutletLaporanService::class)->categorySalesBySession($ids, $this->categoryIds, $this->includeKresek)
            : [];

        $methods = [];
        $rows = [];
        $open = 0;

        foreach ($sessions as $session) {
            $id = (int) $session->id;
            $b = $breakdowns[$id] ?? CashierSession::emptyBreakdown();
            $closed = $session->status === 'closed';
            $open += $closed ? 0 : 1;

            $tunai = 0.0;
            $nonCash = [];
            if ($categoryFiltered) {
                // Filter kategori: penjualan dihitung dari barang pada kategori terpilih (sudah termasuk retur).
                foreach (($categorySales[$id] ?? []) as $method => $amount) {
                    if (CashierSession::isCashPaymentName($method)) {
                        $tunai += $amount;
                    } else {
                        $nonCash[$method] = ($nonCash[$method] ?? 0.0) + $amount;
                        $methods[$method] = true;
                    }
                }
            }
            foreach ($categoryFiltered ? [] : $b['payments'] as $payment) {
                if ($payment['is_cash']) {
                    $tunai += (float) $payment['total'];
                } else {
                    $nonCash[$payment['name']] = ($nonCash[$payment['name']] ?? 0.0) + (float) $payment['total'];
                    $methods[$payment['name']] = true;
                }
            }

            $tunai -= $categoryFiltered ? 0.0 : (float) ($refunds[$id]['refund'] ?? 0.0);
            foreach (($categoryFiltered ? [] : ($refunds[$id]['extra'] ?? [])) as $method => $amount) {
                if (CashierSession::isCashPaymentName($method)) {
                    $tunai += $amount;
                } else {
                    $nonCash[$method] = ($nonCash[$method] ?? 0.0) + $amount;
                    $methods[$method] = true;
                }
            }

            $bon = (float) ($drawer[$id]['bon'] ?? 0.0);
            // Tahap D5: charge sesi (sudah termasuk di Tunai/Non Tunai karena grand_total memuat charge).
            // Saat difilter kategori charge tidak dihitung (milik nota, bukan per barang).
            $charge = $categoryFiltered ? 0.0 : (float) ($b['charge_total'] ?? 0);

            $setoranTutup = $closed ? (float) ($session->cash_removed ?? $session->closing_cash ?? 0) : null;
            $kasir = $session->shifts->pluck('name')->filter()->implode("\n");
            // Nama kassa = nama akun (user) yang membuka sesi; Nama Kasir = nama kasir di tiap shift.
            $kassaName = $session->cashier?->name ?? '-';

            $rows[] = [
                'outlet' => $session->outlet?->name ?? '-',
                'kassa' => $kassaName,
                'kasir' => $kasir !== '' ? $kasir : $kassaName,
                'closed' => $closed,
                'opening' => (float) $session->opening_cash,
                'tunai' => $tunai,
                'non_cash' => $nonCash,
                'total_non_cash' => array_sum($nonCash),
                'total_income' => $tunai + array_sum($nonCash),
                'kresek' => $kresekShown ? (float) ($kresekBySession[$id] ?? 0.0) : null,
                'charge' => $charge,
                'before_charge' => $tunai + array_sum($nonCash) - $charge,
                'bon' => $bon,
                'setoran' => $setoranTutup,
                'total_setoran' => $bon + (float) ($setoranTutup ?? 0),
            ];
        }

        $methods = array_keys($methods);
        sort($methods, SORT_NATURAL | SORT_FLAG_CASE);

        return $this->data = ['rows' => $rows, 'methods' => $methods, 'open' => $open, 'category_filtered' => $categoryFiltered, 'kresek_shown' => $kresekShown];
    }

    protected function makeMeta(): ReportMeta
    {
        $this->resolve();
        $data = $this->data();
        $range = [$this->date->copy()->startOfDay(), $this->date->copy()->endOfDay()];

        $base = ReportMeta::fromRequest($this->request, 'LAPORAN PENJUALAN KASSA HARIAN', 'Kassa-Harian', ['outlet', 'kategori'], null, $range);

        $info = $base->info + [
            'Jumlah Sesi' => number_format(count($data['rows']), 0, ',', '.').' sesi',
            'Belum Tutup' => number_format($data['open'], 0, ',', '.').' sesi',
        ] + ($data['category_filtered'] ? ['Keterangan' => 'Belum dikurangi voucher/cashback dan charge'] : [])
          + ($data['kresek_shown'] ? ['Kantong Plastik' => 'Sudah termasuk di Penjualan Tunai/Non Tunai (bukan tambahan)'] : []);

        return new ReportMeta(
            $base->title,
            $base->fileLabel,
            $base->start,
            $base->end,
            $info,
            $base->settings,
            $base->printedBy,
            $base->printedAt,
            $base->snapshot,
        );
    }

    protected function sheetName(): string
    {
        return 'Kassa Harian';
    }

    /** Pola toko (huruf 18, A4 portrait, wrap, tanpa footer): todolist_font_laporan_toko. */
    protected function tokoLayout(): bool
    {
        return true;
    }

    protected function build(SheetWriter $w, Worksheet $sheet, ReportMeta $meta): void
    {
        $data = $this->data();
        $rp = Theme::FMT_RUPIAH;

        // Pola toko: 6 kolom inti. Nama Kassa, Saldo Awal, kolom per metode bayar, dan Setoran dibuang
        // (non tunai diwakili Total Non Tunai, Setoran diwakili Setoran Total).
        $cols = [
            ['h' => 'Nama Kasir', 'wrap' => true],
            ['h' => 'Penjualan Tunai', 'fmt' => $rp],
            ['h' => 'Total Non Tunai', 'fmt' => $rp],
            ['h' => 'Sebelum Charge', 'fmt' => $rp],
            ['h' => 'Charge', 'fmt' => $rp],
            ['h' => 'Total + Charge', 'fmt' => $rp],
            ['h' => 'Kantong Plastik', 'fmt' => $rp],
            ['h' => 'Bon', 'fmt' => $rp],
            ['h' => 'Setoran Total', 'fmt' => $rp],
        ];

        $w->columns($cols)->kop()->info()->header();

        $outletNow = null;
        $perOutlet = ! $this->outletId;

        foreach ($data['rows'] as $row) {
            if ($perOutlet && $row['outlet'] !== $outletNow) {
                $outletNow = $row['outlet'];
                $w->section($outletNow);
            }

            // Bon dan Setoran adalah angka kas per sesi, bukan per produk: bila difilter kategori diisi "-".
            $w->row([
                $row['kasir'].($row['closed'] ? '' : "\n(BELUM TUTUP)"),
                $row['tunai'],
                $row['total_non_cash'],
                $row['before_charge'],
                $data['category_filtered'] ? '-' : $row['charge'],
                $row['total_income'],
                $row['kresek'] ?? '-',
                $data['category_filtered'] ? '-' : $row['bon'],
                $data['category_filtered'] ? '-' : $row['total_setoran'],
            ], $row['closed'] ? [] : ['fill' => Theme::WARN_BG, 'font' => Theme::WARN_FG]);
        }

        if ($data['rows']) {
            $w->totalRow(
                'TOTAL',
                $data['category_filtered']
                    ? [2 => 'sum', 3 => 'sum', 4 => 'sum', 6 => 'sum'] + ($data['kresek_shown'] ? [7 => 'sum'] : [])
                    : [2 => 'sum', 3 => 'sum', 4 => 'sum', 5 => 'sum', 6 => 'sum', 7 => 'sum', 8 => 'sum', 9 => 'sum'],
                ['grand' => true]
            );
        }
    }
}