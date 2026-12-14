<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class EmployeeSpreadsheetImporter
{
    public function __construct(private readonly EmployeeXlsxReader $xlsxReader) {}

    /** @return list<list<string>> */
    public function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'xlsx'], true)) {
            throw ValidationException::withMessages(['file' => 'Gunakan file Excel (.xlsx) atau CSV.']);
        }

        return $extension === 'csv'
            ? $this->readCsv($file->getRealPath())
            : $this->xlsxReader->read($file->getRealPath());
    }

    public function headerField(string $value): ?string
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
}
