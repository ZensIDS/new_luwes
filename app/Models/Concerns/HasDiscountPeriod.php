<?php

namespace App\Models\Concerns;

use Illuminate\Support\Carbon;

/** Periode diskon: starts_on + start_time sampai ends_on + end_time. */
trait HasDiscountPeriod
{
    public function startsAt(): Carbon
    {
        return Carbon::parse($this->starts_on->toDateString() . ' ' . ($this->start_time ?: '00:00'));
    }

    /** Batas akhir (tidak termasuk). Tanpa jam = berlaku sampai akhir hari. Null = tanpa batas. */
    public function endsAt(): ?Carbon
    {
        if (! $this->ends_on) {
            return null;
        }

        return $this->end_time
            ? Carbon::parse($this->ends_on->toDateString() . ' ' . $this->end_time)
            : Carbon::parse($this->ends_on->toDateString())->addDay();
    }

    public function isRunningAt(Carbon $moment): bool
    {
        return $moment->gte($this->startsAt()) && (! $this->endsAt() || $moment->lt($this->endsAt()));
    }

    /** Ringkas supaya muat di label. */
    public function periodLabel(): string
    {
        $start = $this->start_time ? substr($this->start_time, 0, 5) : null;
        $end = $this->end_time ? substr($this->end_time, 0, 5) : null;

        if (! $this->ends_on) {
            return 'Mulai ' . $this->starts_on->format('d/m/y') . ($start ? " {$start}" : '');
        }
        if (! $start && ! $end) {
            return $this->starts_on->format('d/m/y') . ' - ' . $this->ends_on->format('d/m/y');
        }
        if ($this->starts_on->isSameDay($this->ends_on)) {
            return $this->starts_on->format('d/m') . ' ' . ($start ?? '00:00') . '-' . ($end ?? '24:00');
        }

        return trim($this->starts_on->format('d/m') . " {$start}") . ' - ' . trim($this->ends_on->format('d/m') . " {$end}");
    }
}
