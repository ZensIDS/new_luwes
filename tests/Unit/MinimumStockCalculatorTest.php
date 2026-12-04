<?php

namespace Tests\Unit;

use App\Services\MinimumStockCalculator;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Tahap F (bagian tanpa database): F1 (saklar basis), F10 (jendela), F11 (eligible),
 * F13 (frekuensi/faktor), F15 (rumus dasar), F18 (guard lonjakan).
 * Skenario yang butuh data DO/POUT/movement (F2-F9, F12, F14, F16, F17) dijalankan terpisah.
 */
class MinimumStockCalculatorTest extends TestCase
{
    private MinimumStockCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calc = new MinimumStockCalculator();
    }

    // F1 (bagian saklar): nilai selain "sales" jatuh ke receipts.
    public function test_f1_active_basis_switch(): void
    {
        config(['min_stock.basis' => 'sales']);
        $this->assertSame('sales', MinimumStockCalculator::activeBasis());

        config(['min_stock.basis' => 'receipts']);
        $this->assertSame('receipts', MinimumStockCalculator::activeBasis());

        config(['min_stock.basis' => 'ngawur']);
        $this->assertSame('receipts', MinimumStockCalculator::activeBasis());
    }

    // F10: asOf 4 Des 2026 -> jendela 1 Sep 00:00:00 s/d 30 Nov 23:59:59; bulan berjalan tidak ikut.
    public function test_f10_window_boundaries(): void
    {
        [$start, $end] = $this->calc->window(Carbon::parse('2026-12-04'));

        $this->assertSame('2026-09-01 00:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 23:59:59', $end->format('Y-m-d H:i:s'));
        $this->assertSame(['2026-09', '2026-10', '2026-11'], $this->calc->windowMonths($start, $end));
        $this->assertTrue(Carbon::parse('2026-09-01 00:00:00')->between($start, $end));
        $this->assertTrue(Carbon::parse('2026-11-30 23:59:59')->between($start, $end));
        $this->assertFalse(Carbon::parse('2026-12-01 00:00:00')->between($start, $end));
    }

    // F11: masuk pertama bulan lalu -> belum eligible; >= bulan awal jendela -> eligible.
    public function test_f11_eligibility(): void
    {
        [$start] = $this->calc->window(Carbon::parse('2026-12-04'));

        $this->assertFalse($this->calc->isEligible(Carbon::parse('2026-11-10'), $start));
        $this->assertFalse($this->calc->isEligible(Carbon::parse('2026-10-31'), $start));
        $this->assertTrue($this->calc->isEligible(Carbon::parse('2026-09-15'), $start));
        $this->assertTrue($this->calc->isEligible(Carbon::parse('2026-08-20'), $start));
        $this->assertFalse((bool) $this->calc->isEligible(null, $start));
    }

    // F13: 1 DO + 2 POUT = 3 kejadian = 1/bulan -> faktor 2,5; 9 kejadian = 3/bulan -> faktor 1,25.
    public function test_f13_frequency_and_factor(): void
    {
        $a = $this->calc->rule(30, 3, true, 0);
        $this->assertSame(1, $a['frequency']);
        $this->assertSame(2.5, $a['factor']);
        $this->assertSame(25, $a['min_stock']); // 30/3 x 2,5

        $b = $this->calc->rule(30, 9, true, 0);
        $this->assertSame(3, $b['frequency']);
        $this->assertSame(1.25, $b['factor']);
        $this->assertSame(13, $b['min_stock']); // CEIL(10 x 1,25)

        $this->assertSame(4, $this->calc->rule(30, 100, true, 0)['frequency']); // batas atas 4
        $this->assertSame(0.625, $this->calc->rule(30, 100, true, 0)['factor']);
        $this->assertSame(1, $this->calc->rule(30, 0, true, 0)['frequency']);   // batas bawah 1
    }

    // F15 (rumus dasar): belum eligible memakai nilai manual yang dioper; adjustment persen = CEIL(dasar x (1+p/100)).
    public function test_f15_base_rule_and_adjustment_formula(): void
    {
        $this->assertSame(7, $this->calc->rule(100, 3, false, 7)['min_stock']);

        $dasar = $this->calc->rule(30, 3, true, 0)['min_stock']; // 25
        $this->assertSame(30, (int) ceil($dasar * (1 + 20 / 100)));
    }

    // F18: guard lonjakan.
    public function test_f18_spike_guard(): void
    {
        config(['min_stock.spike_cap' => 2.0]);

        // bulan 0 / 4.000 / 1.000 -> median 1.000, batas 2.000 -> 0 + 2.000 + 1.000
        $this->assertEquals(3000.0, $this->calc->cappedTotal([0, 4000, 1000]));

        // bulan stabil -> tidak berubah
        $this->assertEquals(9600.0, $this->calc->cappedTotal([2400, 4600, 2600]));

        // median 0 -> pembanding rata-rata (300), batas 600
        $this->assertEquals(600.0, $this->calc->cappedTotal([0, 0, 900]));

        // spike_cap = 0 -> sama dengan tanpa guard
        config(['min_stock.spike_cap' => 0]);
        $this->assertEquals(5000.0, $this->calc->cappedTotal([0, 4000, 1000]));
    }
}