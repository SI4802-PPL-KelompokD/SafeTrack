<?php

namespace App\Http\Requests;

use App\Models\SafetyTalk;
use App\Support\IdFormat;

/**
 * Pelaksana, departemen, dan status SENGAJA tidak ada di sini: selalu diambil dari akun login / server.
 */
class StoreSafetyTalkRequest extends IdempotentStoreRequest
{
    protected function modelClass(): string
    {
        return SafetyTalk::class;
    }

    protected function fieldRules(): array
    {
        return [
            'topic' => ['required', 'string', 'max:200'],
            'held_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.IdFormat::today()],
            'participants_count' => ['required', 'integer', 'min:1', 'max:1000'],
            'content' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }

    protected function fieldLabels(): array
    {
        return [
            'topic' => 'topik Safety Talk',
            'held_on' => 'tanggal pelaksanaan',
            'participants_count' => 'jumlah peserta',
            'content' => 'catatan / materi',
        ];
    }

    protected function fieldMessages(): array
    {
        return [
            'held_on.date_format' => 'Format tanggal pelaksanaan tidak valid.',
            'held_on.before_or_equal' => 'Tanggal pelaksanaan tidak boleh di masa depan.',
            'participants_count.integer' => 'Jumlah peserta harus berupa angka.',
            'participants_count.min' => 'Jumlah peserta minimal 1 orang.',
            'participants_count.max' => 'Jumlah peserta maksimal 1000 orang.',
            'content.min' => 'Catatan / materi minimal 5 karakter.',
        ];
    }
}
