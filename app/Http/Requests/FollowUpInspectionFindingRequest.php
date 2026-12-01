<?php

namespace App\Http\Requests;

use App\Models\DailyInspection;
use App\Models\InspectionFinding;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class FollowUpInspectionFindingRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var DailyInspection $inspection */
        $inspection = $this->route('dailyInspection');
        /** @var InspectionFinding $finding */
        $finding = $this->route('finding');

        return $this->user() !== null
            && (int) $finding->answer?->daily_inspection_id === (int) $inspection->id
            && $finding->isAssignedToDepartmentOf($this->user());
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException('Akses ditolak.');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'corrective_action' => ['required', 'string', 'min:10', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo.required' => 'Foto penyelesaian wajib diunggah.',
            'photo.file' => 'Foto gagal diunggah. Silakan coba lagi.',
            'photo.uploaded' => 'Foto gagal diunggah. Silakan coba lagi.',
            'photo.mimes' => 'Foto harus berformat JPG, PNG, atau WebP.',
            'photo.max' => 'Ukuran foto maksimal 2 MB.',
            'corrective_action.required' => 'Keterangan penyelesaian wajib diisi.',
            'corrective_action.min' => 'Keterangan penyelesaian minimal 10 karakter.',
            'corrective_action.max' => 'Keterangan penyelesaian maksimal 2000 karakter.',
        ];
    }

    /**
     * File yang melewati batas upload_max_filesize server dilaporkan PHP sebagai upload gagal,
     * padahal penyebabnya ukuran file; tampilkan pesan ukuran yang sesuai.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $photo = $this->file('photo');

                if ($photo !== null
                    && in_array($photo->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ) {
                    $validator->errors()->forget('photo');
                    $validator->errors()->add('photo', 'Ukuran foto maksimal 2 MB.');
                }
            },
        ];
    }
}
