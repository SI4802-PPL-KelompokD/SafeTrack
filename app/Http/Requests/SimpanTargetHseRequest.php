<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SimpanTargetHseRequest extends FormRequest
{
    /** @return array{ambang_poin: list<string>} */
    public function rules(): array
    {
        return [
            'ambang_poin' => ValidasiAmbangPoinSap::RULES,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ValidasiAmbangPoinSap::messages('ambang_poin', 'Ambang target HSE');
    }
}
