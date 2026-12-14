<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DailyInspectionFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'work_area_id' => ['nullable', 'integer'],
            'shift_id'     => ['nullable', 'integer'],
            'status'       => ['nullable', Rule::in(['submitted', 'reviewed', 'closed'])],
            'date_from'    => ['nullable', 'date'],
            // Aturan urutan hanya berlaku bila kedua tanggal terisi (KP-14)
            'date_to'      => array_filter([
                'nullable',
                'date',
                $this->filled('date_from') ? 'after_or_equal:date_from' : null,
            ]),
        ];
    }

    public function messages(): array
    {
        return [
            'date_to.after_or_equal' => 'Tanggal akhir tidak boleh lebih awal dari tanggal awal.',
        ];
    }
}