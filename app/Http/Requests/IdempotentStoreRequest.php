<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Form simpan yang aman dari klik ganda lewat client_request_id. */
abstract class IdempotentStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', $this->modelClass());
    }

    public function rules(): array
    {
        return ['client_request_id' => ['required', 'uuid']] + $this->fieldRules();
    }

    public function attributes(): array
    {
        return ['client_request_id' => 'ID permintaan'] + $this->fieldLabels();
    }

    public function messages(): array
    {
        return ['required' => ':Attribute wajib diisi.'] + $this->fieldMessages();
    }

    /** @return class-string */
    abstract protected function modelClass(): string;

    abstract protected function fieldRules(): array;

    abstract protected function fieldLabels(): array;

    abstract protected function fieldMessages(): array;
}
