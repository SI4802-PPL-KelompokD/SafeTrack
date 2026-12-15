<?php

namespace App\Services;

use App\Models\EmployeeRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class EmployeeRegistryExporter
{
    public const COLUMNS = [
        'nik' => 'NIK',
        'full_name' => 'Nama',
        'department_id' => 'Departemen',
        'employment_status_id' => 'Status Kepegawaian',
        'is_active' => 'Status Akun',
    ];

    /**
     * @param  list<int>|null  $userIds
     * @param  list<string>  $columns
     */
    public function export(?array $userIds, array $columns): string
    {
        $columns = array_values(array_unique(['nik', ...$columns]));
        if (array_diff($columns, array_keys(self::COLUMNS)) !== []) {
            throw ValidationException::withMessages(['columns' => 'Kolom ekspor tidak valid.']);
        }

        $query = EmployeeRegistry::with(['department', 'employmentStatus', 'user.department']);
        if ($userIds === null) {
            $query->whereDoesntHave('user', static function (Builder $query): void {
                $query->withTrashed()->where(static function (Builder $query): void {
                    $query->where('role', '!=', 'employee')->orWhereNotNull('deleted_at');
                });
            });
        } else {
            $query->whereHas('user', static fn (Builder $query): Builder => $query->where('role', 'employee')->whereIn('id', $userIds));
        }

        $employees = $query->orderBy('full_name')->orderBy('id')->get();
        if ($userIds !== null && $employees->count() !== count($userIds)) {
            throw ValidationException::withMessages(['user_ids' => 'Pilih akun karyawan yang tersedia dan memiliki NIK. Muat ulang daftar jika data sudah berubah.']);
        }

        $rows = [];
        foreach ($employees as $employee) {
            $values = [
                'nik' => (string) $employee->nik,
                'full_name' => $employee->user?->name ?? $employee->full_name,
                'department_id' => $employee->user ? ($employee->user->department?->name ?? '') : ($employee->department?->name ?? ''),
                'employment_status_id' => $employee->employmentStatus?->name ?? '',
                'is_active' => ($employee->user?->is_active ?? $employee->is_active) ? 'Aktif' : 'Nonaktif',
            ];
            $rows[] = array_map(static fn (string $column): string => $values[$column], $columns);
        }

        $headers = array_map(
            static fn (string $column): string => self::COLUMNS[$column],
            $columns,
        );

        return (new XlsxWorkbookWriter)->write('Karyawan', $headers, $rows);
    }
}
