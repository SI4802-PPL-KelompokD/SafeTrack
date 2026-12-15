<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Aturan filter bersama untuk halaman daftar: kata kunci, rentang tanggal, dan arsip. */
abstract class ListFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // akses dijaga middleware auth + policy masing-masing model
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'archive' => ['nullable', 'boolean'],
        ] + $this->filterRules();
    }

    public function messages(): array
    {
        return [
            'to.after_or_equal' => 'Tanggal akhir harus setelah tanggal mulai.',
            'from.date' => 'Tanggal mulai tidak valid.',
            'to.date' => 'Tanggal akhir tidak valid.',
            'status.in' => 'Status tidak dikenal.',
        ] + $this->filterMessages();
    }

    /** Aturan tambahan khusus halaman tersebut. */
    abstract protected function filterRules(): array;

    protected function filterMessages(): array
    {
        return [];
    }
}
