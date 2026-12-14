<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class KonfirmasiHapusAturanKonversiRequest extends FormRequest
{
    /** @return array{confirmed: list<string>} */
    public function rules(): array
    {
        return [
            'confirmed' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['confirmed.accepted' => 'Konfirmasi penghapusan aturan terlebih dahulu.'];
    }
}
