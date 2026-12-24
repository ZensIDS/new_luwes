<?php

namespace App\Http\Controllers;

use App\Models\OutletPrice;
use App\Models\OutletPricePromo;
use App\Models\Product;
use App\Services\LatestHpp;
use App\Services\OutletPriceStoreDiscountScheduler;
use App\Services\PriceCalculator;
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
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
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

        $period = new OutletPricePromo(collect($data)->only(['starts_on', 'ends_on', 'start_time', 'end_time'])->all());
        if ($period->endsAt()->lte($period->startsAt()) || $period->endsAt()->lte(now())) {
            return back()->with('toast_error', 'Waktu sampai harus setelah waktu mulai dan setelah waktu sekarang.');
        }

        $error = DB::transaction(function () use ($data, $outletId, $period) {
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
                ->get()
                ->contains(fn ($p) => $p->startsAt()->lt($period->endsAt()) && $period->startsAt()->lt($p->endsAt()));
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

    /**
     * Data popup: nilai permanen (untuk placeholder) dan perbandingan harga Permanen vs Promo.
     * Hanya membaca; tidak menyimpan apa pun.
     */
    public function preview(Request $request)
    {
        $this->ensureAccess();
        $outletId = (int) OutletAccess::id($request);
        $productId = $request->integer('product_id');

        $rule = OutletPrice::where('outlet_id', $outletId)->where('product_id', $productId)->first();
        abort_unless($rule, 422, 'Produk belum punya aturan harga permanen.');

        // Harga per waktu mulai promo (minimal sekarang), sama seperti cetak label.
        $moment = now();
        $start = (string) $request->input('starts_on');
        $time = (string) $request->input('start_time');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            $startsAt = \Illuminate\Support\Carbon::parse($start . ' ' . (preg_match('/^\d{2}:\d{2}$/', $time) ? $time : '00:00'));
            $moment = $startsAt->max($moment);
        }

        // replicate() = salinan di memori yang tidak ditimpa diskon berjangka tersimpan.
        $base = $rule->replicate();
        app(OutletPriceStoreDiscountScheduler::class)->simulate($outletId, $moment->toDateTimeString(), collect([$productId => $base]));
        $promo = $base->replicate();

        $permanent = [];
        foreach (array_keys(OutletPricePromo::DISCOUNTS) as $key) {
            $permanent[$key] = [
                'type' => $rule->{"{$key}_type"} ?: ($key === 'disc_brand' || $key === 'disc_tambahan' ? 'nominal' : 'percentage'),
                'value' => (float) $rule->{"{$key}_value"},
            ];

            $raw = trim((string) $request->input("{$key}_value"));
            if ($raw !== '') {
                $type = $request->input("{$key}_type") === 'nominal' ? 'nominal' : 'percentage';
                $value = max(0, (float) IndonesianNumber::parse($raw));
                $promo->{"{$key}_type"} = $type;
                $promo->{"{$key}_value"} = $type === 'percentage' ? min(100, $value) : $value;
            }
        }

        $product = Product::findOrFail($productId);
        $hpp = (float) (app(LatestHpp::class)->forProducts($outletId, collect([$productId]))[$productId] ?? $product->harga_beli);
        $calculator = app(PriceCalculator::class);
        $a = $calculator->calculateItem($hpp, $base, $product);
        $b = $calculator->calculateItem($hpp, $promo, $product);

        // [judul, kunci hasil, tanda, selalu tampil]
        $lines = [
            ['HPP', 'hpp', 1, true],
            ['Pajak', 'pajak_amount', 1, false],
            ['Diskon Reguler', 'disc_brand_amount', -1, true],
            ['Diskon Tambahan 1', 'disc_tambahan_amount', -1, true],
            ['Diskon Tambahan 2', 'disc_tambahan_2_amount', -1, false],
            ['Diskon Tambahan 3', 'disc_tambahan_3_amount', -1, false],
            ['Diskon Tambahan 4', 'disc_tambahan_4_amount', -1, false],
            ['Harga Dasar', 'harga_dasar', 1, true],
            ['Margin', 'margin_amount', 1, true],
            ['Harga Aktif', 'harga_aktif', 1, true],
            ['Diskon Toko', 'disc_toko_amount', -1, false],
            ['Penyesuaian Outlet', 'outlet_surcharge', 1, false],
            ['Pembulatan', 'price_rounding', 1, false],
            ['Harga Netto POS', 'price', 1, true],
        ];
        $rows = [];
        foreach ($lines as [$label, $key, $sign, $always]) {
            if ($always || (float) $a[$key] != 0 || (float) $b[$key] != 0) {
                $rows[] = [$label, $sign * (float) $a[$key], $sign * (float) $b[$key]];
            }
        }

        return response()->json(['permanent' => $permanent, 'rows' => $rows, 'date' => $moment->format('d/m/Y H:i')]);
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
