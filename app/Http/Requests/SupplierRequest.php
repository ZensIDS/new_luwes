<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Models\Supplier;

class SupplierRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $supplier = $this->route('supplier');
        $ignoreId = $supplier instanceof Supplier ? $supplier->id : $supplier;

        return [
            'kode_supplier'            => [
                'required',
                'string',
                Rule::unique('suppliers', 'kode_supplier')
                    ->whereNull('deleted_at')
                    ->ignore($ignoreId),
            ],
            'name'                     => 'required|string',
            'alamat'                   => 'required|string',
            'no_telp'                  => 'required|string',
            'deadline_days'            => 'nullable|array',
            'deadline_days.*'          => 'integer|between:1,7',
            'deadline_interval_weeks'  => 'nullable|integer|in:1,2,3,4',
            'deadline_reference_date'  => 'nullable|date',
        ];
    }

    public function messages()
    {
        return [
            'kode_supplier.required' => 'Kode supplier wajib diisi.',
            'kode_supplier.string' => 'Kode supplier harus berupa teks.',
            'kode_supplier.unique' => 'Kode supplier sudah digunakan supplier lain.',

            'name.required' => 'Nama supplier wajib diisi.',
            'name.string' => 'Nama supplier harus berupa teks.',

            'alamat.required' => 'Alamat supplier wajib diisi.',
            'alamat.string' => 'Alamat supplier harus berupa teks.',

            'no_telp.required' => 'Nomor telepon supplier wajib diisi.',
            'no_telp.string' => 'Nomor telepon harus berupa teks.',

            'deadline_days.array' => 'Format deadline days harus berupa array.',

            'deadline_days.*.integer' => 'Hari deadline harus berupa angka.',
            'deadline_days.*.between' => 'Hari deadline harus antara 1 sampai 7.',

            'deadline_interval_weeks.integer' => 'Interval minggu deadline harus berupa angka.',
            'deadline_interval_weeks.in' => 'Interval minggu deadline harus bernilai 1, 2, 3, atau 4.',

            'deadline_reference_date.date' => 'Tanggal referensi deadline harus berupa format tanggal yang valid.',
        ];
    }
}