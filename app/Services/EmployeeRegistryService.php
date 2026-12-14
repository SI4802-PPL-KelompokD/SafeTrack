<?php

namespace App\Services;

use App\Http\Requests\StoreEmployeeRegistryRequest;
use App\Models\Department;
use App\Models\EmployeeRegistry;
use App\Models\EmploymentStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class EmployeeRegistryService
{
    public function __construct(
        private readonly NikCodeService $nikCodes,
        private readonly PenggunaService $penggunaService,
    ) {}

    public const EXPORT_COLUMNS = [
        'nik' => 'NIK',
        'full_name' => 'Nama',
        'department_id' => 'Departemen',
        'employment_status_id' => 'Status Kepegawaian',
        'is_active' => 'Status Akun',
    ];

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int, nik: ?string}
     */
    public function store(array $rows, bool $updateExisting = false): array
    {
        try {
            return DB::transaction(function () use ($rows, $updateExisting): array {
                $this->validateRows($rows, $updateExisting);
                $counts = ['created' => 0, 'updated' => 0, 'nik' => null];
                foreach ($rows as $index => $row) {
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
                    if (count($rows) === 1) {
                        $counts['nik'] = $employee->nik;
                    }
                    if ($account) {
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
                    $counts[$isNew ? 'created' : 'updated']++;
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

    /** @return array{rows: list<array<string, mixed>>, preview: list<array<string, mixed>>, created: int, updated: int} */
    public function preview(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'xlsx'], true)) {
            throw ValidationException::withMessages(['file' => 'Gunakan file Excel (.xlsx) atau CSV.']);
        }
        $rawRows = $extension === 'csv' ? $this->readCsv($file->getRealPath()) : $this->readXlsx($file->getRealPath());
        $rawHeader = array_shift($rawRows) ?? [];
        $header = array_map($this->headerField(...), $rawHeader);
        if (! in_array('nik', $header, true) || count($header) !== count(array_unique($header)) || in_array(null, $header, true)) {
            throw ValidationException::withMessages(['file' => 'Gunakan kolom NIK, Nama, Departemen, Status Kepegawaian, dan Status Akun. NIK wajib disertakan; kolom tidak boleh ganda.']);
        }
        $departments = Department::all();
        $employmentStatuses = EmploymentStatus::all();
        $rows = [];
        $errors = [];
        foreach ($rawRows as $index => $raw) {
            if (count($raw) > count($header)) {
                $errors['rows.'.$index][] = 'Baris '.($index + 2).': jumlah kolom melebihi header.';

                continue;
            }
            $row = array_combine($header, array_pad($raw, count($header), ''));
            $row = array_map(trim(...), $row);
            $row['nik'] = $row['nik'] === '' ? null : $row['nik'];
            foreach (['department_id' => $departments, 'employment_status_id' => $employmentStatuses] as $field => $references) {
                if (! array_key_exists($field, $row)) {
                    continue;
                }
                $label = self::EXPORT_COLUMNS[$field];
                $value = $row[$field];
                if ($value === '') {
                    $row[$field] = null;

                    continue;
                }
                $matches = $references->filter(static fn (Model $reference): bool => mb_strtolower($reference->name) === mb_strtolower($value) || mb_strtolower($reference->code) === mb_strtolower($value));
                if ($matches->count() !== 1) {
                    $errors['rows.'.$index][] = 'Baris '.($index + 2).': '.$label.' "'.$value.'" tidak ditemukan atau ambigu. Gunakan nama/kode pada data master.';
                } else {
                    $row[$field] = $matches->first()->id;
                }
            }
            if (array_key_exists('is_active', $row)) {
                $status = mb_strtolower($row['is_active']);
                if (! in_array($status, ['aktif', 'nonaktif'], true)) {
                    $errors['rows.'.$index][] = 'Baris '.($index + 2).': Status Akun harus Aktif atau Nonaktif.';
                } else {
                    $row['is_active'] = $status === 'aktif';
                }
            }
            $rows[] = $row;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $this->validateRows($rows, true);
        $existing = EmployeeRegistry::with('user')->whereIn('nik', array_column($rows, 'nik'))->get()->keyBy(static fn (EmployeeRegistry $employee): string => mb_strtolower($employee->nik));
        $preview = [];
        $created = 0;
        $updated = 0;
        foreach ($rows as $index => $row) {
            $employee = $existing->get(mb_strtolower((string) $row['nik']));
            $values = [];
            foreach (array_keys(self::EXPORT_COLUMNS) as $field) {
                $values[$field] = array_key_exists($field, $row) ? $row[$field] : $employee?->{$field};
            }
            $preview[] = [
                'line' => $index + 2, 'nik' => $row['nik'] ?? 'Otomatis saat Import', 'full_name' => $values['full_name'],
                'department' => $departments->firstWhere('id', $values['department_id'])?->name ?? '-',
                'employment_status' => $employmentStatuses->firstWhere('id', $values['employment_status_id'])?->name ?? '-',
                'status' => $values['is_active'] ? 'Aktif' : 'Nonaktif', 'operation' => $employee ? 'Perbarui' : 'Tambah',
            ];
            $employee ? $updated++ : $created++;
        }

        return ['rows' => $rows, 'preview' => $preview, 'created' => $created, 'updated' => $updated];
    }

    private function headerField(string $value): ?string
    {
        return match (mb_strtolower(trim(ltrim($value, "\xEF\xBB\xBF")))) {
            'nik' => 'nik',
            'nama', 'name', 'nama resmi' => 'full_name',
            'departemen' => 'department_id',
            'status kepegawaian' => 'employment_status_id',
            'status akun' => 'is_active',
            default => null,
        };
    }

    /** @param list<array<string, mixed>> $rows */
    private function validateRows(array $rows, bool $updateExisting): void
    {
        if ($rows === [] || count($rows) > 5000) {
            throw ValidationException::withMessages(['file' => 'File harus berisi 1 sampai 5000 baris data.']);
        }
        $request = new StoreEmployeeRegistryRequest;
        $existing = EmployeeRegistry::with(['user' => fn ($query) => $query->withTrashed()])->whereIn('nik', array_column($rows, 'nik'))->get()->keyBy(static fn (EmployeeRegistry $employee): string => mb_strtolower($employee->nik));
        $errors = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $key = mb_strtolower((string) ($row['nik'] ?? ''));
            $employee = $existing->get($key);
            $rules = $request->rules();
            if ($updateExisting) {
                $rules['nik'] = ['present', 'nullable', 'string', 'max:40', 'regex:'.NikCodeService::EMPLOYEE_PATTERN];
                if ($key !== '' && ! $employee) {
                    $errors['rows.'.$index][] = 'Baris '.($index + 2).': NIK tidak terdaftar. Kosongkan NIK untuk menambahkan karyawan baru.';
                }
            }
            if ($employee && $updateExisting) {
                foreach (['full_name', 'department_id', 'employment_status_id', 'is_active'] as $field) {
                    if (! array_key_exists($field, $row)) {
                        unset($rules[$field]);
                    }
                }
            }
            $validator = Validator::make($row, $rules, [
                ...$request->messages(),
                'nik.regex' => 'Format NIK karyawan harus EMP-001, EMP-002, dan seterusnya.',
            ]);
            foreach ($validator->errors()->all() as $message) {
                $errors['rows.'.$index][] = 'Baris '.($index + 2).': '.$message;
            }
            if ($employee?->user && ($employee->user->role !== 'employee' || $employee->user->trashed())) {
                $errors['rows.'.$index][] = 'Baris '.($index + 2).': NIK akun Admin atau akun arsip tidak dapat digunakan.';
            }
            if ($key !== '' && isset($seen[$key])) {
                $errors['rows.'.$index][] = 'Baris '.($index + 2).': NIK duplikat dalam file.';
            }
            $seen[$key] = true;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<int>|null  $userIds
     * @param  list<string>  $columns
     */
    public function export(?array $userIds, array $columns): string
    {
        $columns = array_values(array_unique(['nik', ...$columns]));
        if (array_diff($columns, array_keys(self::EXPORT_COLUMNS)) !== []) {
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

        return (new XlsxWorkbookWriter)->write('Karyawan', array_map(static fn (string $column): string => self::EXPORT_COLUMNS[$column], $columns), $rows);
    }

    /** @return list<list<string>> */
    private function readCsv(string $path): array
    {
        $stream = fopen($path, 'r');
        try {
            $rows = [];
            while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $rows[] = array_map(static fn (?string $value): string => $value ?? '', $row);
                if (count($rows) > 5001) {
                    throw ValidationException::withMessages(['file' => 'Maksimal 5000 baris data.']);
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private function xml(ZipArchive $zip, string $entry): SimpleXMLElement
    {
        $content = $zip->getFromName($entry);
        if ($content === false || str_contains($content, '<!DOCTYPE')) {
            throw ValidationException::withMessages(['file' => 'Struktur file Excel tidak valid.']);
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                throw ValidationException::withMessages(['file' => 'Struktur file Excel tidak valid.']);
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<list<string>> */
    private function readXlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak valid.']);
        }
        try {
            $size = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $size += $zip->statIndex($index)['size'];
            }
            if ($size > 20 * 1024 * 1024) {
                throw ValidationException::withMessages(['file' => 'Isi file Excel terlalu besar.']);
            }
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $sheets = $workbook->xpath('//*[local-name()="sheet"]');
            if ($sheets === []) {
                throw ValidationException::withMessages(['file' => 'File Excel tidak memiliki lembar kerja.']);
            }
            $relationshipId = (string) ($sheets[0]?->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id ?? '');
            $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $sheetPath = '';
            foreach ($relationships->children() as $relationship) {
                if ((string) $relationship['Id'] === $relationshipId) {
                    $target = (string) $relationship['Target'];
                    $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->xpath('//*[local-name()="si"]') as $item) {
                    $shared[] = implode('', array_map(strval(...), $item->xpath('.//*[local-name()="t"]')));
                }
            }
            $rows = [];
            $nikColumn = 'A';
            $columnCount = 0;
            foreach ($this->xml($zip, $sheetPath)->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                $rowNumber = (int) $row['r'];
                if ($rowNumber < 1 || $rowNumber > 5001) {
                    throw ValidationException::withMessages(['file' => 'Maksimal 5000 baris data.']);
                }
                while (count($rows) < $rowNumber - 1) {
                    $rows[] = array_fill(0, $columnCount ?: 5, '');
                }
                $values = array_fill(0, $columnCount ?: 5, '');
                foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                    $reference = (string) $cell['r'];
                    $column = preg_replace('/\d/', '', $reference);
                    if (! in_array($column, ['A', 'B', 'C', 'D', 'E'], true) || $cell->xpath('./*[local-name()="f"]') !== []) {
                        throw ValidationException::withMessages(['file' => 'Baris '.(string) $row['r'].': gunakan maksimal lima kolom data tanpa formula.']);
                    }
                    $type = (string) $cell['t'];
                    $value = (string) ($cell->xpath('./*[local-name()="v"]')[0] ?? '');
                    $text = match ($type) {
                        's' => $shared[(int) $value] ?? '',
                        'inlineStr' => implode('', array_map(strval(...), $cell->xpath('.//*[local-name()="t"]'))),
                        default => $value,
                    };
                    if ($column === $nikColumn && count($rows) > 0 && $text !== '' && ! in_array($type, ['s', 'inlineStr', 'str'], true)) {
                        throw ValidationException::withMessages(['file' => 'Baris '.(string) $row['r'].': simpan NIK sebagai teks agar nol di depan terjaga.']);
                    }
                    $columnIndex = ord($column) - ord('A');
                    if (count($rows) > 0 && $columnIndex >= $columnCount && $text === '') {
                        continue;
                    }
                    $values[$columnIndex] = $text;
                }
                if ($rows === []) {
                    while ($values !== [] && end($values) === '') {
                        array_pop($values);
                    }
                    $columnCount = count($values);
                    foreach ($values as $index => $header) {
                        if ($this->headerField($header) === 'nik') {
                            $nikColumn = chr(ord('A') + $index);
                        }
                    }
                }
                $rows[] = $values;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }
}
