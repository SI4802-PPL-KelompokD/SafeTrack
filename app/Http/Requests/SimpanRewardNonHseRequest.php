<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SimpanRewardNonHseRequest extends FormRequest
{
    /** @return array{name: list<string>, required_points: list<string>} */
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:100'],
            'required_points' => ValidasiAmbangPoinSap::RULES,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama reward wajib diisi.',
            'name.string' => 'Nama reward harus berupa teks.',
            'name.max' => 'Nama reward maksimal 100 karakter.',
            ...ValidasiAmbangPoinSap::messages('required_points', 'Ambang poin reward'),
        ];
    }
}
