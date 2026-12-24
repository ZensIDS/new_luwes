<?php

namespace App\Http\Controllers;

use App\Exports\DiskonTokoMassalExport;
use App\Models\Outlet;
use App\Models\OutletPriceDiscountSchedule;
use App\Services\OutletPriceStoreDiscountBulk;
use App\Services\OutletPriceStoreDiscountScheduler;
use App\Support\OutletAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Diskon Toko massal di Master Harga Jual (alat bantu; lihat OutletPriceStoreDiscountBulk).
 * Hak akses sama dengan mengelola aturan harga di OutletPriceController.
 */
class OutletPriceStoreDiscountController extends Controller
{
    public function options(Request $request, OutletPriceStoreDiscountBulk $bulk): JsonResponse
    {
        $this->ensureManagementAccess();

        return response()->json($bulk->options(OutletAccess::id($request)));
    }

    public function preview(Request $request, OutletPriceStoreDiscountBulk $bulk): JsonResponse
    {
        $this->ensureManagementAccess();
        [$outletId, $data] = $this->validated($request);

        $preview = $bulk->preview(
            $outletId,
            $data['scope'],
            $data['scope_value'] ?? null,
            $data['type'],
            (float) $data['value'],
            $request->boolean('overwrite')
        );

        return response()->json($preview);
    }

    /** Excel berkop dari baris yang sedang tampil di popup (tidak mengubah data). */
    public function export(Request $request)
    {
        $this->ensureManagementAccess();
        $outletId = OutletAccess::id($request);

        $data = $request->validate([
            'kind' => ['required', Rule::in(['preview', 'changes'])],
            'rows' => ['required', 'json'],
            'scope_label' => ['nullable', 'string', 'max:150'],
        ]);
        $rows = array_filter((array) json_decode($data['rows'], true), 'is_array');

        $disk = Storage::disk('public');
        $settings = $disk->exists('settings.json') ? (json_decode($disk->get('settings.json'), true) ?? []) : [];

        $info = [
            'Outlet' => Outlet::find($outletId)?->name ?? $outletId,
            'Cakupan' => $data['scope_label'] ?? '-',
            'Tanggal Cetak' => now()->format('d/m/Y H:i'),
            'Jumlah Produk' => count($rows),
        ];

        $prefix = $data['kind'] === 'preview' ? 'pratinjau-diskon-toko' : 'perubahan-diskon-toko';

        return Excel::download(
            new DiskonTokoMassalExport($data['kind'], $rows, $info, $settings),
            $prefix . '-outlet' . $outletId . '-' . now()->format('YmdHi') . '.xlsx'
        );
    }

    public function apply(Request $request, OutletPriceStoreDiscountBulk $bulk, OutletPriceStoreDiscountScheduler $scheduler): JsonResponse
    {
        $this->ensureManagementAccess();
        [$outletId, $data] = $this->validated($request);

        // Ada tanggal mulai/sampai: simpan sebagai jadwal (hanya superadmin). Tanpa tanggal: langsung diterapkan.
        if ($request->anyFilled(['starts_on', 'ends_on', 'start_time', 'end_time'])) {
            $this->ensureSuperadmin();

            return $this->schedule($request, $scheduler, $outletId, $data);
        }

        $result = $bulk->apply(
            $outletId,
            $data['scope'],
            $data['scope_value'] ?? null,
            $data['type'],
            (float) $data['value'],
            $request->boolean('overwrite')
        );

        try {
            activity('OutletPriceStoreDiscountBulk')
                ->causedBy($request->user())
                ->withProperties([
                    'outlet_id' => $outletId,
                    'scope' => $data['scope'],
                    'scope_value' => $data['scope_value'] ?? null,
                    'type' => $data['type'],
                    'value' => (float) $data['value'],
                    'overwrite' => $request->boolean('overwrite'),
                    'updated' => $result['updated'],
                    'same' => $result['same'],
                    'skipped_filled' => $result['skipped_filled'],
                ])
                ->log('Diskon toko massal diterapkan');
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json($result);
    }

    /** Daftar jadwal outlet (superadmin, 30 terbaru, 10 per halaman) beserta jumlah jadwal yang menunggu diproses. */
    public function schedules(Request $request, OutletPriceStoreDiscountScheduler $scheduler): JsonResponse
    {
        $this->ensureSuperadmin();
        $outletId = OutletAccess::id($request);

        // Hanya 30 jadwal terbaru yang ditampilkan, dibagi 10 per halaman (maksimal 3 halaman).
        $latestIds = OutletPriceDiscountSchedule::where('outlet_id', $outletId)
            ->orderByDesc('id')
            ->limit(30)
            ->pluck('id');

        $page = OutletPriceDiscountSchedule::whereIn('id', $latestIds)
            ->orderByDesc('id')
            ->paginate(10);

        return response()->json([
            'schedules' => $page->getCollection()->map(fn (OutletPriceDiscountSchedule $s) => $this->scheduleRow($s))->values(),
            'pending' => $scheduler->pendingCount($outletId),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /** Batalkan jadwal yang belum mulai, atau akhiri lebih cepat jadwal yang berjalan (Diskon Toko diset 0). */
    public function cancel(Request $request, int $schedule, OutletPriceStoreDiscountScheduler $scheduler): JsonResponse
    {
        $this->ensureSuperadmin();

        $model = OutletPriceDiscountSchedule::where('outlet_id', OutletAccess::id($request))->findOrFail($schedule);
        abort_unless(in_array($model->status, ['scheduled', 'active'], true), 422, 'Jadwal ini sudah selesai atau dibatalkan.');

        $model = $scheduler->restore($model, 'cancelled');

        return response()->json($this->scheduleRow($model));
    }

    /** Tombol "Jalankan sekarang": sama dengan yang dikerjakan penjadwal otomatis. */
    public function runDue(Request $request, OutletPriceStoreDiscountScheduler $scheduler): JsonResponse
    {
        $this->ensureSuperadmin();

        return response()->json($scheduler->runDue());
    }

    private function schedule(Request $request, OutletPriceStoreDiscountScheduler $scheduler, int $outletId, array $data): JsonResponse
    {
        $label = trim((string) $request->input('scope_label', ''));

        // Cek urutan waktu sebelum apa pun ditulis.
        $period = new OutletPriceDiscountSchedule([
            'starts_on' => ($data['starts_on'] ?? null) ?: today()->toDateString(),
            'ends_on' => $data['ends_on'] ?? null,
            'start_time' => $data['start_time'] ?? null,
            'end_time' => $data['end_time'] ?? null,
        ]);
        if (! empty($data['end_time']) && empty($data['ends_on'])) {
            throw ValidationException::withMessages(['end_time' => 'Isi tanggal sampai bila memakai jam sampai.']);
        }
        if ($period->endsAt() && ($period->endsAt()->lte($period->startsAt()) || $period->endsAt()->lte(now()))) {
            throw ValidationException::withMessages(['end_time' => 'Waktu sampai harus setelah waktu mulai dan setelah waktu sekarang.']);
        }

        $changes = [];
        $schedule = $scheduler->create(
            $outletId,
            $data['scope'],
            $data['scope_value'] ?? null,
            $label !== '' ? mb_substr($label, 0, 150) : null,
            $data['type'],
            (float) $data['value'],
            $request->boolean('overwrite'),
            $data['starts_on'] ?? null,
            $data['ends_on'] ?? null,
            $request->user()?->id,
            $changes,
            $data['start_time'] ?? null,
            $data['end_time'] ?? null
        );

        return response()->json([
            'scheduled' => true,
            'schedule' => $this->scheduleRow($schedule),
            'changes' => $changes,
        ]);
    }

    /** @return array<string,mixed> */
    private function scheduleRow(OutletPriceDiscountSchedule $s): array
    {
        return [
            'id' => $s->id,
            'scope' => $s->scope,
            'scope_label' => $s->scope === 'all' ? 'Semua produk' : ($s->scope_label ?: $s->scope_value),
            'type' => $s->type,
            'value' => $s->value,
            'starts_on' => $s->starts_on?->format('Y-m-d'),
            'ends_on' => $s->ends_on?->format('Y-m-d'),
            'start_time' => $s->start_time ? substr($s->start_time, 0, 5) : null,
            'end_time' => $s->end_time ? substr($s->end_time, 0, 5) : null,
            'status' => $s->status,
            'rule_count' => $s->rule_count,
            'restored_count' => $s->restored_count,
        ];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function validated(Request $request): array
    {
        $outletId = OutletAccess::id($request);

        $data = $request->validate([
            'scope' => ['required', Rule::in(OutletPriceStoreDiscountBulk::SCOPES)],
            'scope_value' => ['nullable', 'required_unless:scope,all', 'string', 'max:100'],
            'type' => ['required', Rule::in(['nominal', 'percentage'])],
            'value' => ['required', 'numeric', 'min:0', $request->input('type') === 'percentage' ? 'max:100' : 'max:100000000'],
            'overwrite' => ['nullable', 'boolean'],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => array_filter([
                'nullable', 'date_format:Y-m-d', 'after_or_equal:today',
                $request->filled('starts_on') ? 'after_or_equal:starts_on' : null,
            ]),
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
        ], [
            'start_time.date_format' => 'Format jam mulai tidak valid.',
            'end_time.date_format' => 'Format jam sampai tidak valid.',
            'starts_on.after_or_equal' => 'Tanggal mulai tidak boleh sebelum hari ini.',
            'ends_on.after_or_equal' => 'Tanggal sampai tidak boleh sebelum tanggal mulai atau hari ini.',
            'starts_on.date_format' => 'Format tanggal mulai tidak valid.',
            'ends_on.date_format' => 'Format tanggal sampai tidak valid.',
            'scope_value.required_unless' => 'Pilih folder atau brand terlebih dahulu.',
            'value.required' => 'Nilai diskon harus diisi.',
            'value.numeric' => 'Nilai diskon harus berupa angka.',
            'value.max' => 'Nilai diskon terlalu besar (persentase maksimal 100).',
        ]);

        return [$outletId, $data];
    }

    private function ensureSuperadmin(): void
    {
        abort_unless(auth()->user()?->role === 'superadmin', 403, 'Hanya superadmin yang boleh mengatur jadwal diskon.');
    }

    private function ensureManagementAccess(): void
    {
        abort_unless(in_array(auth()->user()?->role, ['superadmin', 'admin-gudang', 'owner', 'staff-outlet'], true), 403);
    }
}
