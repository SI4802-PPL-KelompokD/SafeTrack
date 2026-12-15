<?php

namespace App\Http\Requests;

use App\Models\HazardReport;
use Illuminate\Validation\Rule;

/**
 * Pelapor, departemen, status, waktu lapor, verifier SENGAJA tidak ada di sini:
 * semuanya ditentukan server dari akun login.
 */
class StoreHazardReportRequest extends IdempotentStoreRequest
{
    protected function modelClass(): string
    {
        return HazardReport::class;
    }

    protected function fieldRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'category_id' => ['required', 'integer', Rule::exists('kategori_temuan', 'id')->where('is_active', true)],
            'work_area_id' => [
                'nullable', 'integer',
                Rule::exists('area_kerja', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
            'location' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'immediate_action' => ['nullable', 'string', 'max:1000'],
            'risk_level' => ['required', Rule::in(array_keys(HazardReport::RISK_LABELS))],
            // MIME dicek dari isi file (bukan hanya ekstensi): hanya JPG/PNG, maks 2 MB, 1–3 foto.
            'photos' => ['required', 'array', 'min:1', 'max:3'],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png', 'max:2048'],
        ];
    }

    protected function fieldLabels(): array
    {
        return [
            'title' => 'judul laporan',
            'category_id' => 'kategori',
            'work_area_id' => 'area kerja',
            'location' => 'lokasi',
            'description' => 'deskripsi temuan',
            'immediate_action' => 'tindakan awal',
            'risk_level' => 'tingkat risiko',
            'photos' => 'foto temuan',
            'photos.*' => 'foto temuan',
        ];
    }

    protected function fieldMessages(): array
    {
        return [
            'category_id.required' => 'Kategori wajib dipilih.',
            'category_id.exists' => 'Kategori tidak valid.',
            'work_area_id.exists' => 'Area kerja tidak valid.',
            'description.min' => 'Deskripsi temuan minimal 10 karakter.',
            'risk_level.required' => 'Tingkat risiko wajib dipilih.',
            'risk_level.in' => 'Tingkat risiko tidak valid.',
            'photos.required' => 'Minimal satu foto temuan wajib diunggah.',
            'photos.min' => 'Minimal satu foto temuan wajib diunggah.',
            'photos.max' => 'Maksimal 3 foto temuan.',
            'photos.*.mimes' => 'Foto harus berformat JPG atau PNG.',
            'photos.*.max' => 'Ukuran tiap foto maksimal 2 MB.',
            'photos.*.file' => 'Foto temuan tidak valid.',
        ];
    }
}
