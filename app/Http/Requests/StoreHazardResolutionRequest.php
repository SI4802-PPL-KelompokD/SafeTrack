<?php

namespace App\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreHazardResolutionRequest extends FormRequest
{
    public function authorize(): Response
    {
        $clientRequestId = $this->input('client_request_id');

        return Gate::inspect('submitResolution', [
            $this->route('hazardReport'),
            is_string($clientRequestId) && Str::isUuid($clientRequestId) ? $clientRequestId : null,
        ]);
    }

    public function rules(): array
    {
        return [
            'department_id' => ['bail', 'required', 'integer', Rule::exists('departments', 'id')->where('is_active', true)],
            'photo' => ['bail', 'required', 'image', 'mimes:jpg,jpeg,png', 'extensions:jpg,jpeg,png', 'max:5120', 'dimensions:min_width=1,min_height=1'],
            'client_request_id' => ['nullable', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'department_id.required' => 'Pilih Departemen Penyelesai.',
            'department_id.integer' => 'Departemen Penyelesai tidak valid.',
            'department_id.exists' => 'Pilih Departemen Penyelesai yang tersedia dan aktif.',
            'photo.required' => 'Foto bukti wajib diunggah.',
            'photo.uploaded' => 'Foto bukti gagal diunggah. Silakan coba lagi.',
            'photo.image' => 'Foto bukti harus berupa gambar JPG atau PNG yang valid.',
            'photo.mimes' => 'Foto bukti harus berupa gambar JPG atau PNG yang valid.',
            'photo.extensions' => 'Foto bukti harus berekstensi JPG, JPEG, atau PNG.',
            'photo.max' => 'Ukuran foto bukti maksimal 5 MB.',
            'photo.dimensions' => 'Foto bukti harus berupa gambar JPG atau PNG yang valid.',
            'client_request_id.uuid' => 'Pengajuan tidak valid. Silakan coba lagi.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('hazards.show', [$this->route('hazardReport'), 'pengajuan' => 1]);
    }
}
