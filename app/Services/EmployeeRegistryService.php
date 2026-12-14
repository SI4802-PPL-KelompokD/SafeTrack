<?php

namespace App\Services;

use App\Models\EmployeeRegistry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EmployeeRegistryService
{
    public const EXPORT_COLUMNS = EmployeeRegistryExporter::COLUMNS;

    public function __construct(
        private readonly NikCodeService $nikCodes,
        private readonly PenggunaService $penggunaService,
        private readonly EmployeeRegistryValidator $validator,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int, nik: ?string}
     */
    public function store(array $rows, bool $updateExisting = false): array
    {
        try {
            return DB::transaction(function () use ($rows, $updateExisting): array {
                $this->validator->validate($rows, $updateExisting);
                $counts = ['created' => 0, 'updated' => 0, 'nik' => null];
                foreach ($rows as $index => $row) {
                    $employee = $this->persistRow($row, $index, $updateExisting);
                    if (count($rows) === 1) {
                        $counts['nik'] = $employee->nik;
                    }
                    $counts[$employee->wasRecentlyCreated ? 'created' : 'updated']++;
                }

                return $counts;
            }, 3);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                throw ValidationException::withMessages(['nik' => 'Data NIK berubah selama proses impor. Klik Test untuk memvalidasi ulang.']);
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $row */
    private function persistRow(array $row, int $index, bool $updateExisting): EmployeeRegistry
    {
        $nik = $row['nik'] ?? null;
        $employee = filled($nik) ? EmployeeRegistry::where('nik', $nik)->lockForUpdate()->first() : null;
        $isNew = $employee === null;
        if (! $isNew && ! $updateExisting) {
            throw ValidationException::withMessages(['nik' => 'NIK sudah terdaftar.']);
        }
        $employee ??= new EmployeeRegistry;
        $account = $isNew ? null : User::withTrashed()->where('employee_registry_id', $employee->id)->lockForUpdate()->first();
        if ($account && ($account->role !== 'employee' || $account->trashed())) {
            throw ValidationException::withMessages(['rows.'.$index => 'Baris '.($index + 2).': NIK akun Admin atau akun arsip tidak dapat diperbarui di sini.']);
        }
        if ($isNew) {
            $employee->nik = $this->nikCodes->next('EMP');
        }
        foreach (['full_name', 'department_id', 'employment_status_id', 'is_active'] as $field) {
            if (array_key_exists($field, $row)) {
                $employee->{$field} = $row[$field];
            }
        }
        $employee->save();
        if ($account) {
            $this->syncAccount($account, $employee, $row);
        }

        return $employee;
    }

    /** @param array<string, mixed> $row */
    private function syncAccount(User $account, EmployeeRegistry $employee, array $row): void
    {
        if (array_key_exists('full_name', $row)) {
            $account->name = $employee->full_name;
        }
        if (array_key_exists('department_id', $row)) {
            $account->department_id = $employee->department_id;
        }
        if (array_key_exists('employment_status_id', $row) && Schema::hasColumn('users', 'status_karyawan_id')) {
            $account->status_karyawan_id = $employee->employment_status_id;
        }
        if (array_key_exists('is_active', $row)) {
            $account->is_active = $employee->is_active;
        }
        $account->save();
        if (! $account->is_active) {
            $this->penggunaService->revokeUserSessions($account);
        }
    }
}
