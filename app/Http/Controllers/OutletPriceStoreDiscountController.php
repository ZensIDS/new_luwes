<?php

namespace App\Http\Controllers;

use App\Services\OutletPriceStoreDiscountBulk;
use App\Support\OutletAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

        return response()->json($bulk->preview(
            $outletId,
            $data['scope'],
            $data['scope_value'] ?? null,
            $data['type'],
            (float) $data['value'],
            $request->boolean('overwrite')
        ));
    }

    public function apply(Request $request, OutletPriceStoreDiscountBulk $bulk): JsonResponse
    {
        $this->ensureManagementAccess();
        [$outletId, $data] = $this->validated($request);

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
        ], [
            'scope_value.required_unless' => 'Pilih folder atau brand terlebih dahulu.',
            'value.required' => 'Nilai diskon harus diisi.',
            'value.numeric' => 'Nilai diskon harus berupa angka.',
            'value.max' => 'Nilai diskon terlalu besar (persentase maksimal 100).',
        ]);

        return [$outletId, $data];
    }

    private function ensureManagementAccess(): void
    {
        abort_unless(in_array(auth()->user()?->role, ['superadmin', 'admin-gudang', 'owner', 'staff-outlet'], true), 403);
    }
}
