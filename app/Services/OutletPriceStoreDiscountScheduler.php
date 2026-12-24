<?php

namespace App\Services;

use App\Models\OutletPriceDiscountSchedule as Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Jadwal Diskon Toko massal. Hanya menulis disc_toko_type / disc_toko_value pada aturan harga yang ada:
 * diisi saat tanggal mulai, diset ke 0 saat periode selesai. Tanggal di aturan harga
 * (effective_from / effective_until) tidak disentuh.
 */
class OutletPriceStoreDiscountScheduler
{
    public function __construct(private readonly OutletPriceStoreDiscountBulk $bulk)
    {
    }

    /**
     * @param  array<int,array<string,mixed>>|null  $changes  diisi daftar perubahan bila jadwal langsung berjalan
     */
    public function create(
        int $outletId,
        string $scope,
        ?string $scopeValue,
        ?string $scopeLabel,
        string $type,
        float $value,
        bool $overwrite,
        ?string $startsOn,
        ?string $endsOn,
        ?int $userId,
        ?array &$changes = null,
        ?string $startTime = null,
        ?string $endTime = null
    ): Schedule {
        $schedule = Schedule::create([
            'outlet_id' => $outletId,
            'scope' => $scope,
            'scope_value' => $scope === 'all' ? null : $scopeValue,
            'scope_label' => $scopeLabel,
            'type' => $type,
            'value' => $value,
            'overwrite' => $overwrite,
            'starts_on' => $startsOn ?: today()->toDateString(),
            'ends_on' => $endsOn ?: null,
            'start_time' => $startTime ?: null,
            'end_time' => $endTime ?: null,
            'status' => 'scheduled',
            'created_by' => $userId,
        ]);

        // Waktu mulai sudah tiba: langsung diterapkan, tidak menunggu penjadwal.
        if ($schedule->startsAt()->lte(now())) {
            return $this->activate($schedule, $changes);
        }

        return $schedule;
    }

    /**
     * Isi Diskon Toko pada aturan yang cocok. Aman dipanggil berulang (hanya status "scheduled").
     *
     * @param  array<int,array<string,mixed>>|null  $changes
     */
    public function activate(Schedule $schedule, ?array &$changes = null): Schedule
    {
        return DB::transaction(function () use ($schedule, &$changes) {
            $locked = Schedule::lockForUpdate()->find($schedule->id);
            if (! $locked || $locked->status !== 'scheduled') {
                return $locked ?? $schedule;
            }

            $updated = 0;

            $this->bulk->matchingRules($locked->outlet_id, $locked->scope, $locked->scope_value)
                ->with('product:id,code,name')
                ->lockForUpdate()
                ->chunkById(300, function ($rules) use ($locked, &$updated, &$changes) {
                    foreach ($rules as $rule) {
                        $oldType = (string) ($rule->disc_toko_type ?: 'nominal');
                        $oldValue = (float) ($rule->disc_toko_value ?? 0);

                        if (! $locked->overwrite && $oldValue > 0) {
                            continue;
                        }
                        if ($oldValue > 0 && $oldType === $locked->type && abs($oldValue - $locked->value) < 0.005) {
                            continue;
                        }

                        if ($changes !== null) {
                            $changes[] = [
                                'code' => $rule->product?->code,
                                'name' => $rule->product?->name,
                                'old_type' => $oldType,
                                'old_value' => $oldValue,
                                'new_type' => $locked->type,
                                'new_value' => $locked->value,
                            ];
                        }

                        $rule->disc_toko_type = $locked->type;
                        $rule->disc_toko_value = $locked->value;
                        $rule->setUpdatedAt(now());
                        $rule->save();
                        $updated++;
                    }
                }, 'outlet_prices.id', 'id');

            $locked->update([
                'status' => $locked->ends_on === null ? 'completed' : 'active',
                'applied_at' => now(),
                'rule_count' => $updated,
            ]);

            $this->log('Jadwal diskon toko massal diterapkan', $locked);

            return $locked;
        });
    }

    /**
     * Akhiri jadwal: Diskon Toko diset ke 0, hanya pada aturan yang cakupannya cocok DAN nilainya masih sama
     * dengan nilai promo (aturan yang sudah diubah manual tidak ditimpa).
     */
    public function restore(Schedule $schedule, string $finalStatus = 'ended'): Schedule
    {
        return DB::transaction(function () use ($schedule, $finalStatus) {
            $locked = Schedule::lockForUpdate()->find($schedule->id);
            if (! $locked || ! in_array($locked->status, ['scheduled', 'active'], true)) {
                return $locked ?? $schedule;
            }

            $reset = 0;

            // Jadwal yang belum mulai belum mengubah apa pun: cukup dibatalkan.
            if ($locked->status === 'active') {
                $this->bulk->matchingRules($locked->outlet_id, $locked->scope, $locked->scope_value)
                    ->where('outlet_prices.disc_toko_type', $locked->type)
                    ->whereBetween('outlet_prices.disc_toko_value', [$locked->value - 0.005, $locked->value + 0.005])
                    ->lockForUpdate()
                    ->chunkById(300, function ($rules) use (&$reset) {
                        foreach ($rules as $rule) {
                            $rule->disc_toko_value = 0;
                            $rule->setUpdatedAt(now());
                            $rule->save();
                            $reset++;
                        }
                    }, 'outlet_prices.id', 'id');
            }

            $locked->update([
                'status' => $finalStatus,
                'restored_at' => now(),
                'restored_count' => $reset,
            ]);

            $this->log('Jadwal diskon toko massal diakhiri', $locked);

            return $locked;
        });
    }

    /**
     * Dipanggil penjadwal tiap menit (dan tombol "Jalankan sekarang"): akhiri yang sudah lewat, mulai yang sudah tiba.
     *
     * @return array{ended:int,started:int}
     */
    public function runDue(): array
    {
        $ended = 0;
        $started = 0;

        foreach ($this->endingSchedules()->get() as $schedule) {
            try {
                $this->restore($schedule);
                $ended++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        foreach ($this->startingSchedules()->get() as $schedule) {
            try {
                $this->activate($schedule);
                $started++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['ended' => $ended, 'started' => $started];
    }

    /** Jumlah jadwal yang seharusnya sudah diproses penjadwal tetapi belum. */
    public function pendingCount(?int $outletId = null): int
    {
        $count = fn ($query) => ($outletId ? $query->where('outlet_id', $outletId) : $query)->count();

        return $count($this->endingSchedules()) + $count($this->startingSchedules());
    }

    private function startingSchedules()
    {
        return Schedule::query()->where('status', 'scheduled')
            ->where(fn ($q) => $q->whereDate('starts_on', '<', Carbon::today())
                ->orWhere(fn ($today) => $today->whereDate('starts_on', Carbon::today())
                    ->where(fn ($t) => $t->whereNull('start_time')->orWhere('start_time', '<=', now()->format('H:i:s')))))
            ->orderBy('starts_on')->orderBy('start_time');
    }

    /**
     * Perkirakan Diskon Toko tiap produk pada waktu tertentu (Y-m-d H:i:s), mengikuti urutan penjadwal
     * (yang selesai diproses dulu, lalu yang mulai). Aturan hanya diubah di memori, TIDAK disimpan.
     *
     * @param  \Illuminate\Support\Collection<int,\App\Models\OutletPrice>  $rules  dikunci dengan product_id
     */
    public function simulate(int $outletId, string $date, $rules): void
    {
        $events = [];
        foreach (Schedule::where('outlet_id', $outletId)->whereIn('status', ['scheduled', 'active'])->get() as $s) {
            $starts = $s->startsAt()->toDateTimeString();
            if ($s->status === 'scheduled' && $starts <= $date) {
                $events[] = [$starts, 1, $s->id, $s];
            }
            $resetOn = $s->endsAt()?->toDateTimeString();
            if ($resetOn && $resetOn <= $date) {
                $events[] = [$resetOn, 0, $s->id, $s];
            }
        }
        usort($events, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        foreach ($events as [, $isStart, , $s]) {
            $inScope = $this->bulk->matchingRules($outletId, $s->scope, $s->scope_value)->pluck('product_id')->flip();
            foreach ($rules as $productId => $rule) {
                if (! $inScope->has($productId)) {
                    continue;
                }
                $old = (float) $rule->disc_toko_value;
                if ($isStart) {
                    if ($s->overwrite || $old <= 0) {
                        $rule->disc_toko_type = $s->type;
                        $rule->disc_toko_value = $s->value;
                    }
                } elseif (($rule->disc_toko_type ?: 'nominal') === $s->type && abs($old - $s->value) < 0.005) {
                    $rule->disc_toko_value = 0;
                }
            }
        }
    }

    private function endingSchedules()
    {
        // Tanpa jam, "Berlaku sampai" inklusif (diset 0 mulai hari berikutnya). Dengan jam, tepat pada jam itu.
        return Schedule::query()->where('status', 'active')->whereNotNull('ends_on')
            ->where(fn ($q) => $q->whereDate('ends_on', '<', Carbon::today())
                ->orWhere(fn ($today) => $today->whereDate('ends_on', Carbon::today())
                    ->whereNotNull('end_time')->where('end_time', '<=', now()->format('H:i:s'))));
    }

    private function log(string $message, Schedule $schedule): void
    {
        try {
            activity('OutletPriceStoreDiscountBulk')
                ->withProperties($schedule->only([
                    'id', 'outlet_id', 'scope', 'scope_value', 'type', 'value', 'starts_on', 'ends_on',
                    'status', 'rule_count', 'restored_count',
                ]))
                ->log($message);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
