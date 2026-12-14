<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDailyInspectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'work_area_id' => [
                'required',
                Rule::exists('area_kerja', 'id')
                    ->where('is_active', true),
            ],

            'shift_id' => [
                'required',
                Rule::exists('shift', 'id')
                    ->where('is_active', true),
            ],

            'pic_department_id' => [
                'required',
                Rule::exists('departments', 'id')
                    ->where('is_active', true),
            ],

            'inspection_date' => [
                'required',
                'date',
                'before_or_equal:today',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'client_request_id' => [
                'nullable',
                'uuid',
            ],

            'answers' => [
                'required',
                'array',
                'min:1',
            ],

            'answers.*.question_id' => [
                'required',
                'integer',
                'exists:inspection_questions,id',
            ],

            'answers.*.answer' => [
                'required',
                'in:yes,no',
            ],

            'answers.*.description' => [
                'required_if:answers.*.answer,no',
                'nullable',
                'string',
                'max:2000',
            ],

            'answers.*.photo' => [
                'required_if:answers.*.answer,no',
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'work_area_id.required'
                => 'Area kerja wajib dipilih.',
            'work_area_id.exists'
                => 'Area kerja tidak valid atau tidak aktif.',

            'shift_id.required'
                => 'Shift wajib dipilih.',
            'shift_id.exists'
                => 'Shift tidak valid atau tidak aktif.',

            'pic_department_id.required'
                => 'Departemen PIC wajib dipilih.',
            'pic_department_id.exists'
                => 'Departemen PIC tidak valid atau tidak aktif.',

            'inspection_date.required'
                => 'Tanggal inspeksi wajib diisi.',
            'inspection_date.date'
                => 'Tanggal inspeksi harus berupa tanggal yang valid.',
            'inspection_date.before_or_equal'
                => 'Tanggal inspeksi tidak boleh melewati hari ini.',

            'notes.string'
                => 'Catatan harus berupa teks.',
            'notes.max'
                => 'Catatan maksimal 2000 karakter.',

            'client_request_id.uuid'
                => 'ID permintaan harus berformat UUID.',

            'answers.required'
                => 'Jawaban inspeksi wajib diisi.',
            'answers.array'
                => 'Format jawaban inspeksi tidak valid.',
            'answers.min'
                => 'Minimal satu pertanyaan harus dijawab.',

            'answers.*.question_id.required'
                => 'Pertanyaan inspeksi wajib dipilih.',
            'answers.*.question_id.integer'
                => 'ID pertanyaan harus berupa angka.',
            'answers.*.question_id.exists'
                => 'Pertanyaan inspeksi tidak valid.',

            'answers.*.answer.required'
                => 'Setiap pertanyaan wajib dijawab.',
            'answers.*.answer.in'
                => 'Jawaban harus berupa Ya atau Tidak.',

            'answers.*.description.required_if'
                => 'Deskripsi kondisi wajib diisi untuk jawaban Tidak.',
            'answers.*.description.string'
                => 'Deskripsi kondisi harus berupa teks.',
            'answers.*.description.max'
                => 'Deskripsi kondisi maksimal 2000 karakter.',

            'answers.*.photo.required_if'
                => 'Foto kondisi wajib diunggah untuk jawaban Tidak.',
            'answers.*.photo.image'
                => 'Foto kondisi harus berupa gambar.',
            'answers.*.photo.mimes'
                => 'Foto kondisi harus berformat JPG, JPEG, PNG, atau WEBP.',
            'answers.*.photo.max'
                => 'Ukuran foto kondisi maksimal 5 MB.',
        ];
    }

    public function attributes(): array
    {
        return [
            'work_area_id' => 'Area kerja',
            'shift_id' => 'Shift',
            'pic_department_id' => 'Departemen PIC',
            'inspection_date' => 'Tanggal inspeksi',
            'notes' => 'Catatan',
            'client_request_id' => 'ID permintaan',
            'answers' => 'Jawaban inspeksi',
            'answers.*.question_id' => 'Pertanyaan inspeksi',
            'answers.*.answer' => 'Jawaban',
            'answers.*.description' => 'Deskripsi kondisi',
            'answers.*.photo' => 'Foto kondisi',
        ];
    }
}
