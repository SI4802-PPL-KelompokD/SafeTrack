<?php

namespace App\Services;

use App\Models\Department;
use App\Models\EmployeeRegistry;
use App\Models\EmploymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class EmployeeImportPreview
{
    public function __construct(
        private readonly EmployeeSpreadsheetImporter $importer,
        private readonly EmployeeRegistryValidator $validator,
    ) {}

    /** @return array{rows: list<array<string, mixed>>, preview: list<array<string, mixed>>, created: int, updated: int} */
    public function build(UploadedFile $file): array
    {
        $rawRows = $this->importer->read($file);
        $rawHeader = array_shift($rawRows) ?? [];
        $header = array_map($this->importer->headerField(...), $rawHeader);
        if (! in_array('nik', $header, true) || count($header) !== count(array_unique($header)) || in_array(null, $header, true)) {
            throw ValidationException::withMessages(['file' => 'Gunakan kolom NIK, Nama, Departemen, Status Kepegawaian, dan Status Akun. NIK wajib disertakan; kolom tidak boleh ganda.']);
        }
        $departments = Department::all();
        $employmentStatuses = EmploymentStatus::all();
        $references = ['department_id' => $departments, 'employment_status_id' => $employmentStatuses];
        $rows = $this->normalizeRows($rawRows, $header, $references);
        $this->validator->validate($rows, true);

        return $this->previewRows($rows, $references);
    }

    /**
     * @param  list<list<string>>  $rawRows
     * @param  list<string>  $header
     * @param  array{department_id: Collection, employment_status_id: Collection}  $references
     * @return list<array<string, mixed>>
     */
    private function normalizeRows(array $rawRows, array $header, array $references): array
    {
        $rows = [];
        $errors = [];
        foreach ($rawRows as $index => $raw) {
            try {
                if (count($raw) > count($header)) {
                    throw ValidationException::withMessages(['row' => 'jumlah kolom melebihi header.']);
                }
                $row = array_map(trim(...), array_combine($header, array_pad($raw, count($header), '')));
                $rows[] = $this->normalizeRow($row, $references);
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $messages) {
                    foreach ($messages as $message) {
                        $errors['rows.'.$index][] = 'Baris '.($index + 2).': '.$message;
                    }
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array{department_id: Collection, employment_status_id: Collection}  $references
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row, array $references): array
    {
        $row['nik'] = $row['nik'] === '' ? null : $row['nik'];
        $errors = [];
        foreach ($references as $field => $records) {
            if (! array_key_exists($field, $row)) {
                continue;
            }
            try {
                $row[$field] = $this->referenceId($row[$field], $records, EmployeeRegistryExporter::COLUMNS[$field]);
            } catch (ValidationException $exception) {
                $errors[$field] = $exception->errors()['reference'];
            }
        }
        if (array_key_exists('is_active', $row)) {
            $status = mb_strtolower($row['is_active']);
            if (! in_array($status, ['aktif', 'nonaktif'], true)) {
                $errors['is_active'] = ['Status Akun harus Aktif atau Nonaktif.'];
            } else {
                $row['is_active'] = $status === 'aktif';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $row;
    }

    /** @param Collection<int, Model> $references */
    private function referenceId(string $value, Collection $references, string $label): ?int
    {
        if ($value === '') {
            return null;
        }
        $matches = $references->filter(static fn (Model $reference): bool => mb_strtolower($reference->name) === mb_strtolower($value) || mb_strtolower($reference->code) === mb_strtolower($value));
        if ($matches->count() !== 1) {
            throw ValidationException::withMessages(['reference' => $label.' "'.$value.'" tidak ditemukan atau ambigu. Gunakan nama/kode pada data master.']);
        }

        return $matches->first()->id;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array{department_id: Collection, employment_status_id: Collection}  $references
     * @return array{rows: list<array<string, mixed>>, preview: list<array<string, mixed>>, created: int, updated: int}
     */
    private function previewRows(array $rows, array $references): array
    {
        $existing = EmployeeRegistry::with('user')->whereIn('nik', array_column($rows, 'nik'))->get()->keyBy(static fn (EmployeeRegistry $employee): string => mb_strtolower($employee->nik));
        $preview = [];
        $created = 0;
        $updated = 0;
        foreach ($rows as $index => $row) {
            $employee = $existing->get(mb_strtolower((string) $row['nik']));
            $values = [];
            foreach (array_keys(EmployeeRegistryExporter::COLUMNS) as $field) {
                $values[$field] = array_key_exists($field, $row) ? $row[$field] : $employee?->{$field};
            }
            $preview[] = [
                'line' => $index + 2, 'nik' => $row['nik'] ?? 'Otomatis saat Import', 'full_name' => $values['full_name'],
                'department' => $references['department_id']->firstWhere('id', $values['department_id'])?->name ?? '-',
                'employment_status' => $references['employment_status_id']->firstWhere('id', $values['employment_status_id'])?->name ?? '-',
                'status' => $values['is_active'] ? 'Aktif' : 'Nonaktif', 'operation' => $employee ? 'Perbarui' : 'Tambah',
            ];
            $employee ? $updated++ : $created++;
        }

        return ['rows' => $rows, 'preview' => $preview, 'created' => $created, 'updated' => $updated];
    }
}
