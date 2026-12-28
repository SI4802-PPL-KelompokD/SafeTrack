<?php

namespace App\Http\Requests;

final class ValidasiAmbangPoinSap
{
    public const array RULES = ['bail', 'required', 'regex:/\A-?[0-9]+\z/', 'integer', 'between:0,2147483647'];

    /** @return array<string, string> */
    public static function messages(string $field, string $label): array
    {
        $integerMessage = "{$label} harus berupa bilangan bulat.";

        return [
            "{$field}.required" => "{$label} wajib diisi.",
            "{$field}.regex" => $integerMessage,
            "{$field}.integer" => $integerMessage,
            "{$field}.between" => "{$label} harus antara 0 dan 2147483647 poin.",
        ];
    }
}
