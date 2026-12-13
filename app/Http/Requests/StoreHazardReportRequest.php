<?php

namespace App\Http\Requests;

use App\Models\HazardReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreHazardReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', HazardReport::class);
    }

    /**
     * Pelapor, departemen, status, waktu lapor, verifier SENGAJA tidak ada di sini:
     * semuanya ditentukan server dari akun login.
     */
    public function rules(): array
    {
        return [
            'client_request_id' => ['required', 'uuid'],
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

    public function attributes(): array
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
            'client_request_id' => 'ID permintaan',
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Judul laporan wajib diisi.',
            'category_id.required' => 'Kategori wajib dipilih.',
            'category_id.exists' => 'Kategori tidak valid.',
            'work_area_id.exists' => 'Area kerja tidak valid.',
            'location.required' => 'Lokasi wajib diisi.',
            'description.required' => 'Deskripsi temuan wajib diisi.',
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
