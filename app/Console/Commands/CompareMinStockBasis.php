<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\Product;
use App\Services\MinimumStockCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Tahap D todolist_mis_stock.md: bandingkan min stok basis lama (sales) dengan basis baru (receipts).
 * Hanya MEMBACA data (tidak mengubah apa pun). Basis dipindah sementara lewat config di dalam proses command.
 *
 *   php artisan min-stock:compare-basis
 *   php artisan min-stock:compare-basis --as-of=2026-12-04 --top=30
 *   php artisan min-stock:compare-basis --outlet=1
 *   php artisan min-stock:compare-basis --csv      (tulis storage/app/min-stock-compare.csv)
 *
 * Tanpa --outlet: min GUDANG (min_final, yang dipakai lonceng, dashboard, dan PO).
 * Dengan --outlet: min satu outlet (yang dipakai Cek Barang POUT).
 */
class CompareMinStockBasis extends Command
{
    protected $signature = 'min-stock:compare-basis
        {--as-of= : Tanggal acuan jendela 3 bulan (default: hari ini)}
        {--outlet= : ID outlet (default: gudang)}
        {--top=20 : Jumlah selisih terbesar yang ditampilkan}
        {--csv : Tulis seluruh perbandingan ke storage/app/min-stock-compare.csv}';

    protected $description = 'Tahap G7: bandingkan min stok barang masuk x faktor (lama) dengan rata-rata masuk 3 bulan (baru), hanya membaca data.';

    public function handle(MinimumStockCalculator $calculator): int
    {
        $asOf = $this->option('as-of') ? Carbon::parse($this->option('as-of'))->endOfDay() : now();
        $outletId = $this->option('outlet') ? (int) $this->option('outlet') : null;
        [$windowStart, $windowEnd] = $calculator->window($asOf);

        $this->info('Jendela: '.$windowStart->toDateString().' s/d '.$windowEnd->toDateString());
        $this->line('Rumus aktif: '.MinimumStockCalculator::activeFormula());
        $this->line('Guard lonjakan (spike_cap, hanya rumus lama): '.((float) config('min_stock.spike_cap') > 0 ? config('min_stock.spike_cap').' x median bulanan' : 'MATI'));
        $this->line($outletId
            ? 'Cakupan: outlet #'.$outletId.' ('.(Outlet::withTrashed()->find($outletId)?->name ?? 'tidak ditemukan').')'
            : 'Cakupan: GUDANG (min_final)');

        // Tahap G7: lama = barang masuk x faktor (+ guard lonjakan dari config), baru = rata-rata masuk 3 bulan.
        $original = config('min_stock.basis');
        $originalCap = config('min_stock.spike_cap');
        $originalFormula = config('min_stock.formula');
        try {
            config(['min_stock.basis' => MinimumStockCalculator::BASIS_RECEIPTS, 'min_stock.formula' => MinimumStockCalculator::FORMULA_FACTOR]);
            $old = $this->compute($calculator, $outletId, $asOf, $windowStart, $windowEnd);

            // Pembanding: rumus faktor TANPA guard lonjakan.
            config(['min_stock.spike_cap' => 0]);
            $raw = $this->compute($calculator, $outletId, $asOf, $windowStart, $windowEnd);

            config(['min_stock.formula' => MinimumStockCalculator::FORMULA_AVERAGE, 'min_stock.spike_cap' => $originalCap]);
            $new = $this->compute($calculator, $outletId, $asOf, $windowStart, $windowEnd);
        } finally {
            config(['min_stock.basis' => $original, 'min_stock.spike_cap' => $originalCap, 'min_stock.formula' => $originalFormula]);
        }

        $ids = array_values(array_unique(array_merge(array_keys($old), array_keys($new))));
        $products = Product::withTrashed()->whereIn('id', $ids)->get(['id', 'code', 'name'])->keyBy('id');

        $rows = [];
        $up = $down = $same = 0;
        $manualToAuto = $autoToManual = $zeroToPositive = $positiveToZero = 0;
        $capped = 0;
        foreach ($ids as $id) {
            $o = $old[$id] ?? ['min' => 0, 'source' => '-'];
            $n = $new[$id] ?? ['min' => 0, 'source' => '-'];
            $diff = $n['min'] - $o['min'];
            $noGuard = ($raw[$id]['min'] ?? 0);
            if ($o['min'] < $noGuard) {
                $capped++;
            }

            if ($diff > 0) {
                $up++;
            } elseif ($diff < 0) {
                $down++;
            } else {
                $same++;
            }
            if ($o['source'] !== 'auto' && $n['source'] === 'auto') {
                $manualToAuto++;
            }
            if ($o['source'] === 'auto' && $n['source'] !== 'auto') {
                $autoToManual++;
            }
            if ($o['min'] <= 0 && $n['min'] > 0) {
                $zeroToPositive++;
            }
            if ($o['min'] > 0 && $n['min'] <= 0) {
                $positiveToZero++;
            }

            $rows[] = [
                'product_id' => $id,
                'code' => $products[$id]->code ?? '',
                'name' => $products[$id]->name ?? '',
                'min_lama' => $o['min'],
                'sumber_lama' => $o['source'],
                'min_baru' => $n['min'],
                'sumber_baru' => $n['source'],
                'min_tanpa_guard' => $noGuard,
                'selisih' => $diff,
            ];
        }

        $this->newLine();
        $this->table(['Ringkasan', 'Jumlah'], [
            ['Produk dibandingkan', count($rows)],
            ['Min naik (baru > lama)', $up],
            ['Min turun (baru < lama)', $down],
            ['Min sama', $same],
            ['Sumber manual/belum cukup -> auto', $manualToAuto],
            ['Sumber auto -> manual/belum cukup', $autoToManual],
            ['Min 0 -> lebih dari 0', $zeroToPositive],
            ['Min lebih dari 0 -> 0', $positiveToZero],
            ['Produk terpotong guard lonjakan (rumus lama)', $capped],
        ]);

        $sumOld = array_sum(array_column($rows, 'min_lama'));
        $sumNew = array_sum(array_column($rows, 'min_baru'));
        $sumRaw = array_sum(array_column($rows, 'min_tanpa_guard'));
        $this->line('Total min (semua produk): lama '.number_format($sumOld, 0, ',', '.').' | baru '.number_format($sumNew, 0, ',', '.').' | lama tanpa guard '.number_format($sumRaw, 0, ',', '.'));

        $top = max(1, (int) $this->option('top'));
        usort($rows, fn ($a, $b) => abs($b['selisih']) <=> abs($a['selisih']) ?: $a['product_id'] <=> $b['product_id']);

        $this->newLine();
        $this->info("=== {$top} selisih terbesar ===");
        $this->table(
            ['id', 'kode', 'nama', 'min lama (faktor)', 'sumber lama', 'min baru (rata-rata)', 'lama tanpa guard', 'sumber baru', 'selisih'],
            array_map(fn ($r) => [$r['product_id'], $r['code'], mb_strimwidth((string) $r['name'], 0, 32, '..'), $r['min_lama'], $r['sumber_lama'], $r['min_baru'], $r['min_tanpa_guard'], $r['sumber_baru'], $r['selisih']], array_slice($rows, 0, $top))
        );

        if ($this->option('csv')) {
            $path = storage_path('app/min-stock-compare.csv');
            $fh = fopen($path, 'w');
            fputcsv($fh, array_keys($rows[0] ?? ['product_id' => '']));
            foreach ($rows as $r) {
                fputcsv($fh, $r);
            }
            fclose($fh);
            $this->info('CSV ditulis: '.$path);
        }

        return self::SUCCESS;
    }

    /** @return array<int, array{min: int, source: string}> product_id => ... untuk basis yang sedang aktif di config. */
    private function compute(MinimumStockCalculator $calculator, ?int $outletId, Carbon $asOf, Carbon $windowStart, Carbon $windowEnd): array
    {
        $result = [];

        if ($outletId === null) {
            foreach ($calculator->forWarehouse(null, $asOf) as $productId => $row) {
                $result[$productId] = ['min' => (int) $row['min_final'], 'source' => $row['source']];
            }

            return $result;
        }

        $productIds = $calculator->basisAggregates($windowStart, $windowEnd, $outletId)['first_sales']
            ->keys()->map(fn ($key) => (int) explode('-', $key)[1])->unique()->values()->all();

        foreach (array_chunk($productIds, 500) as $chunk) {
            foreach ($calculator->forOutlet($outletId, $chunk, $asOf) as $productId => $row) {
                $result[$productId] = ['min' => (int) $row['min_final'], 'source' => $row['source']];
            }
        }

        return $result;
    }
}