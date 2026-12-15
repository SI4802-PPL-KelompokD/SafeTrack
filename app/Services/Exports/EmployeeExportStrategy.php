<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class EmployeeExportStrategy extends AbstractExportStrategy
{
    public function key(): string
    {
        return 'employees';
    }

    public function metadata(): array
    {
        return [
            'label' => 'Data Karyawan',
            'short_label' => 'Data Karyawan',
            'description' => 'Daftar akun karyawan & admin beserta NIK, username, email, departemen, role, dan status aktif.',
            'statuses' => [
                'active' => 'Aktif',
                'inactive' => 'Nonaktif',
            ],
        ];
    }

    public function query(ExportFilter $filter): Builder
    {
        $query = User::query();
        $this->applyDateRange($query, 'created_at', $filter);
        $this->applyDepartment($query, 'department_id', $filter);

        if ($filter->status === 'active') {
            $query->where('is_active', true);
        } elseif ($filter->status === 'inactive') {
            $query->where('is_active', false);
        }

        return $query;
    }

    protected function sheetName(): string
    {
        return 'Data Karyawan';
    }

    protected function headers(): array
    {
        return [
            'No', 'NIK', 'Nama Lengkap', 'Username', 'Email',
            'Departemen', 'Role', 'Status Akun', 'Tanggal Terdaftar',
        ];
    }

    protected function fetchRecords(ExportFilter $filter): Collection
    {
        return $this->query($filter)
            ->with(['department:id,name,is_hse', 'employeeRegistry:id,nik'])
            ->orderBy('name')
            ->get();
    }

    protected function formatRecord(int $number, mixed $record): array
    {
        /** @var User $record */
        return [
            $number,
            $record->employeeRegistry?->nik ?? '-',
            $record->name ?? '-',
            $record->username ?? '-',
            $record->email ?? '-',
            $record->department?->name ?? '-',
            $record->role_label,
            $record->is_active ? 'Aktif' : 'Nonaktif',
            optional($record->created_at)->format('Y-m-d H:i') ?? '-',
        ];
    }
}
