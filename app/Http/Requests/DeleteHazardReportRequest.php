<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleteHazardReportRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->deletion_reason)) {
            $this->merge([
                'deletion_reason' => trim($this->deletion_reason),
            ]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'deletion_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'deletion_reason.required' => 'Alasan penghapusan wajib diisi.',
            'deletion_reason.min' => 'Alasan penghapusan minimal 5 karakter.',
            'deletion_reason.max' => 'Alasan penghapusan maksimal 1000 karakter.',
        ];
    }
}
