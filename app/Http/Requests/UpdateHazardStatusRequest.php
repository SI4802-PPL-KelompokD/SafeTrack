<?php

namespace App\Http\Requests;

use App\Models\HazardReport;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateHazardStatusRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::authorize('updateStatus', $this->route('hazardReport'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in([
                HazardReport::STATUS_OPEN,
                HazardReport::STATUS_IN_PROGRESS,
                HazardReport::STATUS_CLOSED,
            ])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.required' => 'Pilih status baru.',
            'status.in' => 'Status laporan tidak valid.',
        ];
    }
}
