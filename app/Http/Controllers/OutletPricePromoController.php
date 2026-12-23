<?php

namespace App\Http\Controllers;

use App\Models\OutletPrice;
use App\Models\OutletPricePromo;
use App\Support\IndonesianNumber;
use App\Support\OutletAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OutletPricePromoController extends Controller
{
    /** Tambah atau ubah diskon berjangka satu produk. */
    public function store(Request $request)
    {
        $this->ensureAccess();
        $outletId = OutletAccess::id($request);

        $keys = array_keys(OutletPricePromo::DISCOUNTS);
        $input = $request->all();
        $rules = [];
        foreach ($keys as $key) {
            $field = "{$key}_value";
            $rules["{$key}_type"] = ['required', 'in:percentage,nominal'];
            $rules[$field] = ['nullable', 'numeric', 'min:0'];
            $raw = trim((string) ($input[$field] ?? ''));
            $input[$field] = $raw === '' ? null : IndonesianNumber::parse($raw);
        }

        $validator = Validator::make($input, [
            'promo_id' => ['nullable', 'integer'],
            'product_id' => ['required', 'integer'],
            ...$rules,
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'after_or_equal:today'],
        ], [
            'ends_on.after_or_equal' => 'Tanggal sampai tidak boleh sebelum tanggal mulai atau sebelum hari ini.',
        ]);
        if ($validator->fails()) {
            return back()->with('toast_error', $validator->errors()->first());
        }
        $data = $validator->validated();

        if (collect($keys)->every(fn ($key) => $data["{$key}_value"] === null)) {
            return back()->with('toast_error', 'Isi minimal satu diskon.');
        }
        foreach ($keys as $key) {
            if ($data["{$key}_type"] === 'percentage' && (float) $data["{$key}_value"] > 100) {
                return back()->with('toast_error', 'Diskon persen maksimal 100.');
            }
        }

        $error = DB::transaction(function () use ($data, $outletId) {
            // Kunci aturan permanen: dua simpan bersamaan tidak bisa membuat periode bertabrakan.
            $rule = OutletPrice::where('outlet_id', $outletId)
                ->where('product_id', $data['product_id'])
                ->lockForUpdate()->first();
            if (! $rule) {
                return 'Buat aturan harga permanen untuk produk ini terlebih dahulu.';
            }

            $overlap = OutletPricePromo::where('outlet_id', $outletId)
                ->where('product_id', $data['product_id'])
                ->when($data['promo_id'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))
                ->whereDate('starts_on', '<=', $data['ends_on'])
                ->whereDate('ends_on', '>=', $data['starts_on'])
                ->exists();
            if ($overlap) {
                return 'Periode bertabrakan dengan diskon berjangka lain pada produk ini.';
            }

            $promo = empty($data['promo_id'])
                ? new OutletPricePromo(['outlet_id' => $outletId, 'product_id' => $data['product_id'], 'created_by' => auth()->id()])
                : OutletPricePromo::where('outlet_id', $outletId)
                    ->where('product_id', $data['product_id'])->findOrFail($data['promo_id']);

            $promo->fill(collect($data)->except(['promo_id', 'product_id'])->all())->save();

            return null;
        });

        return $error
            ? back()->with('toast_error', $error)
            : back()->with('toast_success', 'Diskon berjangka disimpan.');
    }

    public function destroy(Request $request, OutletPricePromo $promo)
    {
        $this->ensureAccess();
        abort_unless((int) OutletAccess::id($request) === (int) $promo->outlet_id, 403);
        $promo->delete();

        return back()->with('toast_success', 'Diskon berjangka dihapus. Harga kembali ke aturan permanen.');
    }

    private function ensureAccess(): void
    {
        abort_unless(in_array(auth()->user()?->role, ['superadmin', 'admin-gudang', 'owner', 'staff-outlet'], true), 403);
    }
}
