<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SimpanTargetHseRequest extends FormRequest
{
    /** @return array{ambang_poin: list<string>} */
    public function rules(): array
    {
        return [
            'ambang_poin' => ['bail', 'required', 'regex:/\A-?[0-9]+\z/', 'integer', 'between:0,2147483647'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'ambang_poin.required' => 'Ambang target HSE wajib diisi.',
            'ambang_poin.regex' => 'Ambang target HSE harus berupa bilangan bulat.',
            'ambang_poin.integer' => 'Ambang target HSE harus berupa bilangan bulat.',
            'ambang_poin.between' => 'Ambang target HSE harus antara 0 dan 2147483647 poin.',
        ];
    }
}
