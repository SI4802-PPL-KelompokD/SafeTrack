<?php

namespace App\Http\Requests;

use App\Models\HazardReport;
use Illuminate\Validation\Rule;

class HazardReportFilterRequest extends ListFilterRequest
{
    protected function filterRules(): array
    {
        return [
            'status' => ['nullable', Rule::in(array_keys(HazardReport::STATUS_LABELS))],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    protected function filterMessages(): array
    {
        return ['department_id.exists' => 'Departemen tidak ditemukan.'];
    }
}
