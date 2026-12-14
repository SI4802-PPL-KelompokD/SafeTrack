<?php

namespace Tests\Concerns;

use App\Models\User;
use Database\Seeders\Pbi9EmployeeFixtureSeeder;
use Illuminate\Support\Facades\DB;
use ZipArchive;

trait BuildsPbi9EmployeeFixtures
{
    private function fixture(): void
    {
        $this->seed(Pbi9EmployeeFixtureSeeder::class);
    }

    private function fixtureUser(string $alias): User
    {
        return User::withTrashed()->where('username', strtolower($alias))->firstOrFail();
    }

    /** @return array<string, array> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['users', 'nik', 'hazard_reports', 'nik_sequences'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy($table === 'nik_sequences' ? 'prefix' : 'id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $snapshot;
    }

    /** @return array<string, mixed> */
    private function employeePayload(): array
    {
        return ['full_name' => 'Kevin M Baru', 'department_id' => DB::table('departments')->where('code', 'OPS')->value('id'), 'employment_status_id' => DB::table('status_karyawan')->where('code', 'permanent')->value('id'), 'is_active' => true];
    }

    /** @return array<string, mixed> */
    private function managementPayload(string $alias = 'K1'): array
    {
        return ['department_id' => DB::table('departments')->where('code', 'ENG')->value('id'), 'employment_status_id' => DB::table('status_karyawan')->where('code', 'contract')->value('id'), 'is_active' => $this->fixtureUser($alias)->is_active];
    }

    /** @return array<string, string> */
    private function registrationPayload(string $nik = 'EMP-005'): array
    {
        return ['nik' => $nik, 'username' => 'Vins', 'email' => 'vins@example.test', 'password' => Pbi9EmployeeFixtureSeeder::PASSWORD];
    }

    /** @return list<string> */
    private function importHeaders(): array
    {
        return ['NIK', 'Nama', 'Departemen', 'Status Kepegawaian', 'Status Akun'];
    }

    /** @return list<list<string>> */
    private function newEmployeeRows(): array
    {
        return [['', 'Calon Impor Satu', 'OPS', 'permanent', 'Aktif'], ['', 'Calon Impor Dua', 'HCGS', 'contract', 'Nonaktif']];
    }

    /** @param list<string> $headers
     * @param  list<list<string>>  $rows
     */
    private function csvContent(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        foreach ([$headers, ...$rows] as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return $content;
    }

    /** @return array{headers: list<string>, rows: list<list<string>>} */
    private function readEmployeeWorkbook(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'Unduhan harus berupa workbook XLSX valid.');
        try {
            $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $this->assertNotFalse($xml);
            $rows = [];
            foreach ($xml->xpath('//*[local-name()="row"]') as $index => $row) {
                $values = [];
                foreach ($row->xpath('./*[local-name()="c"]') as $column => $cell) {
                    if ($index > 0 && $column === 0) {
                        $this->assertSame('inlineStr', (string) $cell['t'], 'NIK harus bertipe teks Excel.');
                    }
                    $values[] = implode('', array_map(strval(...), $cell->xpath('.//*[local-name()="t"]')));
                }
                $rows[] = $values;
            }
            $headers = array_shift($rows);

            return ['headers' => $headers, 'rows' => $rows];
        } finally {
            $zip->close();
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private function managementEndpoints(): array
    {
        return [['GET', route('admin.pengguna.index')], ['POST', route('admin.pengguna.store')], ['PUT', route('admin.pengguna.update', $this->fixtureUser('K1'))], ['PATCH', route('admin.pengguna.status', $this->fixtureUser('K1'))], ['POST', route('admin.pengguna.import.preview')], ['POST', route('admin.pengguna.import.confirm')], ['DELETE', route('admin.pengguna.import.cancel')], ['GET', route('admin.pengguna.export.all')], ['POST', route('admin.pengguna.export.selected')]];
    }
}
