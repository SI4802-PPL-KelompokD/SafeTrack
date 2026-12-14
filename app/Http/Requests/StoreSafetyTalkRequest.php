<?php

namespace App\Http\Requests;

use App\Models\SafetyTalk;
use App\Support\IdFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreSafetyTalkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', SafetyTalk::class);
    }

    /**
     * Pelaksana, departemen, dan status SENGAJA tidak ada di sini: selalu diambil dari akun login / server.
     */
    public function rules(): array
    {
        return [
            'client_request_id' => ['required', 'uuid'],
            'topic' => ['required', 'string', 'max:200'],
            'held_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.IdFormat::today()],
            'participants_count' => ['required', 'integer', 'min:1', 'max:1000'],
            'content' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'topic' => 'topik Safety Talk',
            'held_on' => 'tanggal pelaksanaan',
            'participants_count' => 'jumlah peserta',
            'content' => 'catatan / materi',
            'client_request_id' => 'ID permintaan',
        ];
    }

    public function messages(): array
    {
        return [
            'topic.required' => 'Topik Safety Talk wajib diisi.',
            'held_on.required' => 'Tanggal pelaksanaan wajib diisi.',
            'held_on.date_format' => 'Format tanggal pelaksanaan tidak valid.',
            'held_on.before_or_equal' => 'Tanggal pelaksanaan tidak boleh di masa depan.',
            'participants_count.required' => 'Jumlah peserta wajib diisi.',
            'participants_count.integer' => 'Jumlah peserta harus berupa angka.',
            'participants_count.min' => 'Jumlah peserta minimal 1 orang.',
            'participants_count.max' => 'Jumlah peserta maksimal 1000 orang.',
            'content.required' => 'Catatan / materi wajib diisi.',
            'content.min' => 'Catatan / materi minimal 5 karakter.',
        ];
    }
}
