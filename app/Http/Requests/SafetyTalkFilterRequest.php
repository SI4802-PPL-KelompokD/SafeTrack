<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class SafetyTalkFilterRequest extends ListFilterRequest
{
    protected function filterRules(): array
    {
        return ['status' => ['nullable', Rule::in(['pending', 'verified'])]];
    }
}
