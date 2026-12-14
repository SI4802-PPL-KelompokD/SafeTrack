<?php

namespace App\Http\Requests;

use App\Models\HazardResolution;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class VerifyHazardResolutionRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('verifyResolution', $this->route('hazardReport'));
    }

    /** @return array{decision: array<int, mixed>, review_notes: list<string>} */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in([
                HazardResolution::STATUS_ACCEPTED,
                HazardResolution::STATUS_REJECTED,
            ])],
            'review_notes' => ['required', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'decision.required' => 'Pilih keputusan verifikasi.',
            'decision.string' => 'Keputusan verifikasi tidak valid.',
            'decision.in' => 'Keputusan verifikasi tidak valid.',
            'review_notes.required' => 'Alasan verifikasi wajib diisi.',
            'review_notes.string' => 'Alasan verifikasi tidak valid.',
            'review_notes.max' => 'Alasan verifikasi maksimal 1000 karakter.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('hazards.show', $this->route('hazardReport'));
    }
}
