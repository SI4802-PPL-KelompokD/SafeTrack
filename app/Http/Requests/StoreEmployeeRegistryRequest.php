<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeRegistryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return in_array($this->user()?->role, ['admin', 'super_admin'], true);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'nik' => ['prohibited'],
            'full_name' => ['required', 'string', 'max:255'],
            'department_id' => ['present', 'nullable', 'integer', Rule::exists('departments', 'id')->where('is_active', true)],
            'employment_status_id' => ['present', 'nullable', 'integer', 'exists:status_karyawan,id'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'nik.prohibited' => 'NIK dibuat otomatis oleh sistem. Kosongkan NIK pada form tambah karyawan.',
            'full_name.required' => 'Nama resmi wajib diisi.',
            'full_name.max' => 'Nama resmi maksimal 255 karakter.',
            'department_id.present' => 'Kolom Departemen wajib disertakan untuk data baru.',
            'department_id.exists' => 'Departemen tidak ditemukan atau sedang nonaktif.',
            'employment_status_id.present' => 'Kolom Status Kepegawaian wajib disertakan untuk data baru.',
            'employment_status_id.exists' => 'Status kepegawaian tidak ditemukan.',
            'is_active.required' => 'Status akun wajib dipilih.',
            'is_active.boolean' => 'Status akun harus Aktif atau Nonaktif.',
        ];
    }
}
