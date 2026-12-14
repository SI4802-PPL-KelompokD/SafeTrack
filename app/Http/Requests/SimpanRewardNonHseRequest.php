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
            'required_points' => ['bail', 'required', 'regex:/\A-?[0-9]+\z/', 'integer', 'between:0,2147483647'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama reward wajib diisi.',
            'name.string' => 'Nama reward harus berupa teks.',
            'name.max' => 'Nama reward maksimal 100 karakter.',
            'required_points.required' => 'Ambang poin reward wajib diisi.',
            'required_points.regex' => 'Ambang poin reward harus berupa bilangan bulat.',
            'required_points.integer' => 'Ambang poin reward harus berupa bilangan bulat.',
            'required_points.between' => 'Ambang poin reward harus antara 0 dan 2147483647 poin.',
        ];
    }
}
