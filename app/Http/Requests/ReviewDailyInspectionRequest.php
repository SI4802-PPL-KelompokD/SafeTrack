<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewDailyInspectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-administration');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'department_id' => ['required', Rule::exists('departments', 'id')->where('is_active', true)],
            'review_notes' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'department_id.required' => 'Departemen PIC wajib dipilih.',
            'department_id.exists' => 'Departemen PIC tidak valid.',
            'review_notes.required' => 'Catatan review wajib diisi.',
            'review_notes.string' => 'Catatan review tidak valid.',
            'review_notes.max' => 'Catatan review maksimal 1000 karakter.',
        ];
    }
}
