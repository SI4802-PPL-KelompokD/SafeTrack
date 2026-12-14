<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ArchiveSafetyTalkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return ['reason' => 'alasan pengarsipan'];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan pengarsipan wajib diisi.',
            'reason.min' => 'Alasan pengarsipan minimal 5 karakter.',
        ];
    }
}
