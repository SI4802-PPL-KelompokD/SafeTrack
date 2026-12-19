<?php

namespace App\Services;

use App\Http\Requests\StoreEmployeeRegistryRequest;
use App\Models\EmployeeRegistry;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EmployeeRegistryValidator
{
    private const ROW_PREFIX = 'Baris ';

    /** @param list<array<string, mixed>> $rows */
    public function validate(array $rows, bool $updateExisting): void
    {
        if ($rows === [] || count($rows) > 5000) {
            throw ValidationException::withMessages(['file' => 'File harus berisi 1 sampai 5000 baris data.']);
        }
        $request = new StoreEmployeeRegistryRequest;
        $existing = EmployeeRegistry::with(['user' => fn (HasOne $query): HasOne => $query->withTrashed()])->whereIn('nik', array_column($rows, 'nik'))->get()->keyBy(static fn (EmployeeRegistry $employee): string => mb_strtolower($employee->nik));
        $errors = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $errorKey = 'rows.'.$index;
            $prefix = self::ROW_PREFIX.($index + 2).': ';
            $key = mb_strtolower((string) ($row['nik'] ?? ''));
            $employee = $existing->get($key);
            $rules = $this->rulesForRow($request, $row, $employee, $updateExisting);
            if ($updateExisting && $key !== '' && ! $employee) {
                $errors[$errorKey][] = $prefix.'NIK tidak terdaftar. Kosongkan NIK untuk menambahkan karyawan baru.';
            }
            $validator = Validator::make($row, $rules, [
                ...$request->messages(),
                'nik.regex' => 'Format NIK karyawan harus EMP-001, EMP-002, dan seterusnya.',
            ]);
            foreach ($validator->errors()->all() as $message) {
                $errors[$errorKey][] = $prefix.$message;
            }
            if ($employee?->user && ($employee->user->role !== 'employee' || $employee->user->trashed())) {
                $errors[$errorKey][] = $prefix.'NIK akun Admin atau akun arsip tidak dapat digunakan.';
            }
            if ($key !== '' && isset($seen[$key])) {
                $errors[$errorKey][] = $prefix.'NIK duplikat dalam file.';
            }
            $seen[$key] = true;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function rulesForRow(StoreEmployeeRegistryRequest $request, array $row, ?EmployeeRegistry $employee, bool $updateExisting): array
    {
        $rules = $request->rules();
        if ($updateExisting) {
            $rules['nik'] = ['present', 'nullable', 'string', 'max:40', 'regex:'.NikCodeService::EMPLOYEE_PATTERN];
        }
        if ($employee && $updateExisting) {
            foreach (['full_name', 'department_id', 'employment_status_id', 'is_active'] as $field) {
                if (! array_key_exists($field, $row)) {
                    unset($rules[$field]);
                }
            }
        }

        return $rules;
    }
}
