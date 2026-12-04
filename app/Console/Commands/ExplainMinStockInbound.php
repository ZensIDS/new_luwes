<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\MinimumStockCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tahap D3 todolist_mis_stock.md: diagnosa produk dengan min stok basis barang masuk yang tinggi.
 * Hanya MEMBACA data. Memakai sumber yang sama dengan rumus (receiptLines), jadi angkanya bisa dicocokkan.
 *
 *   php artisan min-stock:explain-inbound               (30 produk dengan min terbesar)
 *   php artisan min-stock:explain-inbound --top=60
 *   php artisan min-stock:explain-inbound --product=1409 (rincian dokumen satu produk)
 */
class ExplainMinStockInbound extends Command
{
    protected $signature = 'min-stock:explain-inbound
        {--as-of= : Tanggal acuan jendela 3 bulan (default: hari ini)}
        {--top=30 : Jumlah produk dengan min terbesar}
        {--product= : ID produk untuk rincian per dokumen}';

    protected $description = 'Jelaskan asal angka min stok basis barang masuk (per bulan, jumlah dokumen, dokumen terbesar, penjualan, stok), hanya membaca data.';

    public function handle(MinimumStockCalculator $calculator): int
    {
        $asOf = $this->option('as-of') ? Carbon::parse($this->option('as-of'))->endOfDay() : now();
        [$windowStart, $windowEnd] = $calculator->window($asOf);
        $this->info('Jendela: '.$windowStart->toDateString().' s/d '.$windowEnd->toDateString().' | basis: '.MinimumStockCalculator::activeBasis());

        $minimums = $calculator->forWarehouse(null, $asOf);

        if ($this->option('product')) {
            $ids = [(int) $this->option('product')];
        } else {
            uasort($minimums, fn ($a, $b) => $b['min_final'] <=> $a['min_final']);
            $ids = array_slice(array_keys($minimums), 0, max(1, (int) $this->option('top')));
        }

        $lines = collect($calculator->receiptLines($windowStart, $windowEnd, $ids))->groupBy('product_id');
        $sold = $calculator->salesAggregates($windowStart, $windowEnd, null, $ids);
        $stocks = DB::table('stocks')->whereNull('deleted_at')->whereIn('product_id', $ids)
            ->selectRaw('product_id, SUM(qty) AS qty')->groupBy('product_id')->pluck('qty', 'product_id');
        $names = Product::withTrashed()->whereIn('id', $ids)->pluck('name', 'id');

        $months = [];
        for ($m = $windowStart->copy(); $m->lte($windowEnd); $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }

        $table = [];
        foreach ($ids as $id) {
            $rows = $lines->get($id, collect());
            $total = (float) $rows->sum('qty');
            $max = (float) ($rows->max('qty') ?? 0);
            // Total setelah guard lonjakan, dihitung per outlet seperti rumus sebenarnya.
            $guarded = 0.0;
            foreach ($rows->groupBy('outlet_id') as $outletRows) {
                $guarded += $calculator->cappedTotal(array_map(
                    fn ($ym) => (float) $outletRows->filter(fn ($r) => str_starts_with($r['date'], $ym))->sum('qty'),
                    $months
                ));
            }
            $perMonth = [];
            foreach ($months as $ym) {
                $perMonth[] = $this->n($rows->filter(fn ($r) => str_starts_with($r['date'], $ym))->sum('qty'));
            }
            $soldQty = (float) collect($sold['sales'])->filter(fn ($v, $k) => (int) explode('-', $k)[1] === $id)->sum();

            $table[] = array_merge(
                [$id, mb_strimwidth((string) ($names[$id] ?? ''), 0, 28, '..'), $minimums[$id]['min_final'] ?? 0],
                $perMonth,
                [
                    $this->n($total),
                    $this->n($guarded),
                    $rows->pluck('doc')->unique()->count(),
                    $this->n($max).($total > 0 ? ' ('.round($max / $total * 100).'%)' : ''),
                    $this->n($soldQty),
                    $this->n((float) ($stocks[$id] ?? 0)),
                ]
            );
        }

        $this->table(array_merge(['id', 'nama', 'min'], $months, ['masuk 3bln', 'setelah guard', '#dok', 'baris terbesar', 'terjual 3bln', 'stok gudang']), $table);
        $this->line('Baris terbesar = qty terbesar dalam satu item dokumen (persen dari total masuk). Persen tinggi = dominasi satu kiriman (kemungkinan stok awal).');

        if ($this->option('product')) {
            $this->newLine();
            $this->info('=== Rincian dokumen produk #'.$ids[0].' ===');
            $this->table(['tanggal', 'dokumen', 'outlet', 'qty', 'jalur'], $lines->get($ids[0], collect())->sortBy('date')->map(fn ($r) => [
                $r['date'], $r['doc'], $r['outlet_id'], $this->n($r['qty']), $r['legacy'] ? 'DO lama' : 'movement',
            ])->values()->all());
        }

        return self::SUCCESS;
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }
}