<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class EmployeeExportStrategy implements ExportStrategyInterface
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

        if ($start = $filter->startCarbon()) {
            $query->where('created_at', '>=', $start);
        }
        if ($end = $filter->endCarbon()) {
            $query->where('created_at', '<=', $end);
        }
        if ($filter->departmentId !== null) {
            $query->where('department_id', $filter->departmentId);
        }
        if ($filter->status === 'active') {
            $query->where('is_active', true);
        } elseif ($filter->status === 'inactive') {
            $query->where('is_active', false);
        }

        return $query;
    }

    public function buildDataset(ExportFilter $filter, string $timestamp): array
    {
        $records = $this->query($filter)
            ->with(['department:id,name,is_hse', 'employeeRegistry:id,nik'])
            ->orderBy('name')
            ->get();

        $rows = [];
        foreach ($records as $index => $employee) {
            $rows[] = [
                $index + 1,
                $employee->employeeRegistry?->nik ?? '-',
                $employee->name ?? '-',
                $employee->username ?? '-',
                $employee->email ?? '-',
                $employee->department?->name ?? '-',
                $employee->role_label,
                $employee->is_active ? 'Aktif' : 'Nonaktif',
                optional($employee->created_at)->format('Y-m-d H:i') ?? '-',
            ];
        }

        return [
            'sheet_name' => 'Data Karyawan',
            'filename' => "safetrack_employees_{$timestamp}.xlsx",
            'headers' => [
                'No', 'NIK', 'Nama Lengkap', 'Username', 'Email',
                'Departemen', 'Role', 'Status Akun', 'Tanggal Terdaftar',
            ],
            'rows' => $rows,
        ];
    }
}
