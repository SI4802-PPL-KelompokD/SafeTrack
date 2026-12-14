<?php

namespace Tests\Feature;

use App\Models\HazardReport;
use App\Models\User;
use App\Services\NikCodeService;
use App\Services\XlsxWorkbookWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsPbi9EmployeeFixtures;
use Tests\TestCase;

class Pbi9EmployeeManagementTest extends TestCase
{
    use BuildsPbi9EmployeeFixtures, RefreshDatabase;

    /** @param list<string>|null $headers
     * @param  list<list<string>>|null  $rows
     */
    private function importFile(string $format = 'csv', ?array $headers = null, ?array $rows = null): UploadedFile
    {
        $headers ??= $this->importHeaders();
        $rows ??= $this->newEmployeeRows();
        if ($format === 'xlsx') {
            $path = (new XlsxWorkbookWriter)->write('Karyawan', $headers, $rows);
            $content = file_get_contents($path);
            unlink($path);
        } else {
            $content = $this->csvContent($headers, $rows);
        }

        return UploadedFile::fake()->createWithContent('karyawan.'.$format, $content);
    }

    private function previewImport(UploadedFile $file): string
    {
        $response = $this->post(route('admin.pengguna.import.preview'), ['file' => $file], ['Accept' => 'application/json'])->assertOk();

        return $response->json('token');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_tc09_01_creates_preregistration_with_unique_automatic_nik(bool $active): void
    {
        $this->fixture();
        $payload = [...$this->employeePayload(), 'is_active' => $active];
        $this->actingAs($this->fixtureUser('H1'))->postJson(route('admin.pengguna.store'), $payload)->assertCreated()
            ->assertJsonPath('message', 'data berhasil ditambahkan!')->assertJsonPath('nik', 'EMP-1000');
        $this->postJson(route('admin.pengguna.store'), [...$payload, 'full_name' => 'Karyawan Berikutnya'])->assertCreated()->assertJsonPath('nik', 'EMP-1001');
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'full_name' => 'Kevin M Baru', 'is_active' => $active]);
        $this->assertDatabaseCount('users', 6);
        $this->assertSame('ADMIN-003', app(NikCodeService::class)->next('ADMIN'));
        $this->assertDatabaseHas('nik_sequences', ['prefix' => 'EMP', 'last_number' => 1001]);
    }

    public function test_tc09_01_normalization_preserves_account_and_report_identity(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        foreach (DB::table('nik')->get() as $row) {
            DB::table('nik')->where('id', $row->id)->update(['nik' => 'OLD-'.$row->id]);
        }
        $migration = require database_path('migrations/2026_12_14_041732_standardize_nik_codes_and_create_nik_sequences.php');
        $migration->up();
        $this->assertDatabaseHas('nik', ['id' => $this->fixtureUser('H1')->employee_registry_id, 'nik' => 'ADMIN-001', 'legacy_nik' => 'OLD-'.$this->fixtureUser('H1')->employee_registry_id]);
        $this->assertDatabaseHas('nik', ['id' => $this->fixtureUser('K1')->employee_registry_id, 'nik' => 'EMP-001']);
        $after = $this->snapshot();
        $this->assertSame($before['users'], $after['users']);
        $this->assertSame($before['hazard_reports'], $after['hazard_reports']);
        $this->assertCount(count($before['nik']), $after['nik']);
    }

    public function test_tc09_01_role_changes_use_separate_prefixes_without_recycling_numbers(): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K3');
        $identity = $employee->only(['id', 'name', 'username', 'email', 'password', 'employee_registry_id']);
        $this->actingAs($this->fixtureUser('H2'))->patch(route('admin.user-roles.update', $employee), ['role' => 'admin'])->assertRedirect();
        $this->assertSame('ADMIN-003', $employee->employeeRegistry->fresh()->nik);
        $this->patch(route('admin.user-roles.update', $employee), ['role' => 'employee'])->assertRedirect();
        $this->assertSame('EMP-1000', $employee->employeeRegistry->fresh()->nik);
        $this->assertSame($identity, $employee->fresh()->only(array_keys($identity)));
    }

    #[TestWith(['full_name', '', 'full_name'])]
    #[TestWith(['department_id', 999999, 'department_id'])]
    #[TestWith(['employment_status_id', 999999, 'employment_status_id'])]
    #[TestWith(['is_active', 'invalid', 'is_active'])]
    #[TestWith(['nik', 'EMP-050', 'nik'])]
    public function test_tc09_02_rejects_invalid_form_without_changes(string $field, mixed $value, string $error): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->actingAs($this->fixtureUser('H1'))->postJson(route('admin.pengguna.store'), [...$this->employeePayload(), $field => $value])->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc09_02_allows_unassigned_department_and_employment_status(): void
    {
        $this->fixture();
        $this->actingAs($this->fixtureUser('H1'))->postJson(route('admin.pengguna.store'), [...$this->employeePayload(), 'department_id' => null, 'employment_status_id' => null])->assertCreated();
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'department_id' => null, 'employment_status_id' => null]);
    }

    public function test_tc09_03_registers_and_logs_in_with_official_name(): void
    {
        $this->fixture();
        $this->post('/register', $this->registrationPayload())->assertRedirect(route('login'));
        $employee = User::where('username', 'Vins')->sole();
        $this->assertSame('Kevin M', $employee->name);
        $this->assertSame('EMP-005', $employee->employeeRegistry->nik);
        $this->post('/login', ['login' => 'Vins', 'password' => $this->registrationPayload()['password']])->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk()->assertSee('Kevin M');
        $this->assertAuthenticatedAs($employee);
        $this->actingAs($this->fixtureUser('H1'))->get(route('admin.pengguna.index', ['search' => 'Kevin M']))->assertOk()->assertSee('EMP-005')->assertSee('Kevin M');
        $this->assertDatabaseCount('users', 7);
    }

    #[TestWith(['Aditya'])]
    #[TestWith(['EMP-001'])]
    #[TestWith(['aditya@example.test'])]
    #[TestWith(['NoMatch'])]
    #[TestWith(['empty'])]
    public function test_tc09_04_lists_searches_and_renders_empty_states(string $keyword): void
    {
        $this->fixture();
        if ($keyword === 'empty') {
            User::where('role', 'employee')->delete();
        }
        $response = $this->actingAs($this->fixtureUser('H1'))->get(route('admin.pengguna.index', ['search' => $keyword === 'empty' ? '' : $keyword]));
        $response->assertOk();
        if ($keyword === 'NoMatch' || $keyword === 'empty') {
            $response->assertSee($keyword === 'empty' ? 'Belum ada data karyawan' : 'Data tidak ditemukan');
        } else {
            $response->assertSee('Aditya Pratama')->assertDontSee('Nabila Anindya');
        }
        $response->assertDontSee('user-row-'.$this->fixtureUser('H2')->id, false)->assertDontSee('user-row-'.$this->fixtureUser('KD')->id, false);
    }

    #[TestWith(['department'])]
    #[TestWith(['status'])]
    #[TestWith(['combined'])]
    public function test_tc09_05_filters_and_resets_criteria(string $criterion): void
    {
        $this->fixture();
        $filters = match ($criterion) {
            'department' => ['department_id' => $this->fixtureUser('K2')->department_id],
            'status' => ['status' => '0'],
            default => ['department_id' => $this->fixtureUser('K2')->department_id, 'status' => '0', 'search' => 'Nabila'],
        };
        $this->actingAs($this->fixtureUser('H1'))->get(route('admin.pengguna.index', $filters))->assertOk()->assertSee('Nabila Anindya')->assertDontSee('Aditya Pratama');
        $this->get(route('admin.pengguna.index'))->assertOk()->assertSee('Nabila Anindya')->assertSee('Aditya Pratama')->assertSee('Karyawan Pemilik Laporan');
    }

    #[TestWith(['K1'])]
    #[TestWith(['K2'])]
    public function test_tc09_06_updates_department_and_employment_preserving_other_fields(string $alias): void
    {
        $this->fixture();
        $employee = $this->fixtureUser($alias);
        $before = $employee->only(['name', 'username', 'email', 'password', 'is_active', 'employee_registry_id']);
        $this->actingAs($this->fixtureUser('H1'))->putJson(route('admin.pengguna.update', $employee), $this->managementPayload($alias))->assertOk();
        $this->assertSame($before, $employee->fresh()->only(array_keys($before)));
        $this->assertSame($this->managementPayload($alias)['department_id'], $employee->fresh()->department_id);
        $this->assertSame($this->managementPayload($alias)['employment_status_id'], $employee->employeeRegistry->fresh()->employment_status_id);
        foreach ([null, 999999] as $department) {
            $snapshot = $this->snapshot();
            $this->putJson(route('admin.pengguna.update', $employee), [...$this->managementPayload($alias), 'department_id' => $department])->assertUnprocessable()->assertJsonValidationErrors('department_id');
            $this->assertSame($snapshot, $this->snapshot());
        }
    }

    public function test_tc09_07_switches_off_and_on_preserving_identity_and_history(): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K3');
        $identity = $employee->only(['id', 'name', 'username', 'password', 'employee_registry_id', 'department_id']);
        $report = HazardReport::where('reporter_id', $employee->id)->sole();
        $history = $report->getRawOriginal();
        $this->actingAs($this->fixtureUser('H1'))->patchJson(route('admin.pengguna.status', $employee), ['is_active' => false])->assertOk();
        $this->assertNotSoftDeleted($employee);
        auth()->forgetGuards();
        $this->post('/login', ['login' => 'k3', 'password' => $this->registrationPayload()['password']])->assertSessionHasErrors('login');
        $this->assertGuest();
        $this->actingAs($this->fixtureUser('H1'))->patchJson(route('admin.pengguna.status', $employee), ['is_active' => true])->assertOk();
        auth()->forgetGuards();
        $this->post('/login', ['login' => 'k3', 'password' => $this->registrationPayload()['password']])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($employee);
        $this->assertSame($identity, $employee->fresh()->only(array_keys($identity)));
        $this->assertSame($history, $report->fresh()->getRawOriginal());
        $this->assertSame($employee->id, $report->fresh()->reporter->id);
    }

    public function test_tc09_08_cancellation_does_not_change_status(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->actingAs($this->fixtureUser('H1'))->get(route('admin.pengguna.index'))->assertOk()->assertSee('Konfirmasi Perubahan Status')->assertSee('Batal');
        $this->get(route('admin.pengguna.index'))->assertOk();
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['ABC-001', 'Gunakan NIK karyawan berformat'])]
    #[TestWith(['EMP-999999', 'NIK tidak terdaftar'])]
    #[TestWith(['EMP-001', 'NIK sudah digunakan'])]
    #[TestWith(['EMP-006', 'NIK tidak terdaftar'])]
    public function test_tc09_09_rejects_registration_with_ineligible_nik(string $nik, string $message): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $response = $this->post('/register', $this->registrationPayload($nik))->assertSessionHasErrors('nik');
        $this->assertStringContainsString($message, session('errors')->first('nik'));
        $this->assertGuest();
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['csv'])]
    #[TestWith(['xlsx'])]
    public function test_tc09_10_tests_and_imports_new_rows_with_automatic_nik(string $format): void
    {
        $this->fixture();
        $this->actingAs($this->fixtureUser('H1'));
        $before = $this->snapshot();
        $token = $this->previewImport($this->importFile($format));
        $this->assertSame($before, $this->snapshot());
        $this->postJson(route('admin.pengguna.import.confirm'), ['token' => $token])->assertOk()->assertJsonPath('created', 2)->assertJsonPath('updated', 0)->assertJsonPath('message', 'data berhasil ditambahkan!');
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'full_name' => 'Calon Impor Satu', 'is_active' => true]);
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1001', 'full_name' => 'Calon Impor Dua', 'is_active' => false]);
        $this->assertDatabaseCount('users', 6);
    }

    #[TestWith(['empty'])]
    #[TestWith(['corrupt'])]
    #[TestWith(['unsupported'])]
    #[TestWith(['header'])]
    #[TestWith(['blank-name'])]
    #[TestWith(['department'])]
    #[TestWith(['status'])]
    #[TestWith(['unknown'])]
    #[TestWith(['format'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['oversize'])]
    #[TestWith(['too-many-rows'])]
    public function test_tc09_11_rejects_invalid_file_or_mixed_batch(string $variant): void
    {
        $this->fixture();
        $this->actingAs($this->fixtureUser('H1'));
        $rows = $this->newEmployeeRows();
        $headers = $this->importHeaders();
        match ($variant) {
            'header' => $headers[1] = 'Wrong', 'blank-name' => $rows[1][1] = '', 'department' => $rows[1][2] = 'Unknown', 'status' => $rows[1][4] = 'Maybe',
            'unknown' => $rows[1][0] = 'EMP-999999', 'format' => $rows[1][0] = 'INVALID!', 'duplicate' => $rows = [['EMP-001', 'First', 'OPS', 'permanent', 'Aktif'], ['EMP-001', 'Second', 'OPS', 'permanent', 'Aktif']],
            'too-many-rows' => $rows = array_fill(0, 5001, $rows[0]), default => null,
        };
        $file = match ($variant) {
            'empty' => UploadedFile::fake()->createWithContent('empty.csv', ''),
            'corrupt' => UploadedFile::fake()->createWithContent('broken.xlsx', 'not a workbook'),
            'unsupported' => UploadedFile::fake()->createWithContent('unsupported.txt', 'wrong'),
            'oversize' => UploadedFile::fake()->create('oversize.csv', 5121),
            default => $this->importFile('csv', $headers, $rows),
        };
        $before = $this->snapshot();
        $this->post(route('admin.pengguna.import.preview'), ['file' => $file], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonStructure(['errors']);
        $this->postJson(route('admin.pengguna.import.confirm'), ['token' => 'invalid'])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['cancel'])]
    #[TestWith(['replace'])]
    #[TestWith(['changed-target'])]
    public function test_tc09_11_requires_current_valid_test_before_import(string $variant): void
    {
        $this->fixture();
        $this->actingAs($this->fixtureUser('H1'));
        $this->postJson(route('admin.pengguna.import.confirm'))->assertUnprocessable();
        $file = $variant === 'changed-target' ? $this->importFile('csv', ['NIK', 'Nama'], [['EMP-001', 'Updated Name']]) : $this->importFile();
        $token = $this->previewImport($file);
        if ($variant === 'cancel') {
            $this->deleteJson(route('admin.pengguna.import.cancel'))->assertOk();
        } elseif ($variant === 'replace') {
            $this->previewImport($this->importFile());
        } else {
            $this->fixtureUser('K1')->delete();
        }
        $before = $this->snapshot();
        $this->postJson(route('admin.pengguna.import.confirm'), ['token' => $token])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_tc09_12_exports_all_allowed_master_rows_regardless_of_filters(bool $empty): void
    {
        $this->fixture();
        if ($empty) {
            DB::table('nik')->whereNotIn('id', User::withTrashed()->pluck('employee_registry_id'))->delete();
            User::where('role', 'employee')->delete();
        }
        $before = $this->snapshot();
        $response = $this->actingAs($this->fixtureUser('H1'))->get(route('admin.pengguna.export.all', ['search' => 'NoMatch', 'status' => 1]))->assertOk()->assertDownload();
        $file = $response->baseResponse->getFile()->getPathname();
        try {
            $book = $this->readEmployeeWorkbook($file);
            $this->assertSame($this->importHeaders(), $book['headers']);
            $this->assertCount($empty ? 0 : 5, $book['rows']);
            if (! $empty) {
                $niks = array_column($book['rows'], 0);
                sort($niks);
                $this->assertSame(['EMP-001', 'EMP-003', 'EMP-004', 'EMP-005', 'EMP-006'], $niks);
            }
        } finally {
            unlink($file);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc09_13_exports_selected_accounts_and_columns_with_mandatory_text_nik(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $response = $this->actingAs($this->fixtureUser('H1'))->postJson(route('admin.pengguna.export.selected'), ['user_ids' => [$this->fixtureUser('K1')->id, $this->fixtureUser('K2')->id], 'columns' => ['full_name', 'is_active']])->assertOk()->assertDownload();
        $file = $response->baseResponse->getFile()->getPathname();
        try {
            $book = $this->readEmployeeWorkbook($file);
            $this->assertSame(['NIK', 'Nama', 'Status Akun'], $book['headers']);
            $this->assertSame([['EMP-001', 'Aditya Pratama', 'Aktif'], ['EMP-003', 'Nabila Anindya', 'Nonaktif']], $book['rows']);
        } finally {
            unlink($file);
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['mixed'])]
    #[TestWith(['partial'])]
    public function test_tc09_14_export_edit_import_updates_existing_identity_and_preserves_omitted_fields(string $variant): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K3');
        $before = $employee->getRawOriginal();
        $history = HazardReport::where('reporter_id', $employee->id)->sole()->getRawOriginal();
        $this->actingAs($this->fixtureUser('H1'));
        $response = $variant === 'mixed' ? $this->get(route('admin.pengguna.export.all')) : $this->postJson(route('admin.pengguna.export.selected'), ['user_ids' => [$employee->id], 'columns' => ['department_id']]);
        $response->assertOk()->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $book = $this->readEmployeeWorkbook($path);
        } finally {
            unlink($path);
        }
        $rows = $book['rows'];
        foreach ($rows as &$row) {
            if ($row[0] === 'EMP-004') {
                if ($variant === 'mixed') {
                    $row = ['EMP-004', 'Nama Resmi Diperbarui', 'ENG', 'contract', 'Nonaktif'];
                } else {
                    $row[1] = 'ENG';
                }
            }
        }
        unset($row);
        if ($variant === 'mixed') {
            $rows[] = ['', 'Tambahan Impor', 'OPS', 'permanent', 'Aktif'];
        }
        $token = $this->previewImport($this->importFile('xlsx', $book['headers'], $rows));
        $this->postJson(route('admin.pengguna.import.confirm'), ['token' => $token])->assertOk()->assertJsonPath('message', 'perubahan data berhasil!')->assertJsonPath('created', $variant === 'mixed' ? 1 : 0);
        $after = $employee->fresh()->getRawOriginal();
        foreach (['id', 'username', 'email', 'password', 'employee_registry_id'] as $field) {
            $this->assertSame($before[$field], $after[$field]);
        }
        $this->assertSame($this->managementPayload()['department_id'], $employee->fresh()->department_id);
        $this->assertSame($history, HazardReport::where('reporter_id', $employee->id)->sole()->getRawOriginal());
        if ($variant === 'partial') {
            $this->assertSame($before['name'], $after['name']);
            $this->assertSame($before['is_active'], $after['is_active']);
        } else {
            $this->assertSame('Nama Resmi Diperbarui', $after['name']);
            $this->assertFalse($employee->fresh()->is_active);
            $this->assertSame('Nama Resmi Diperbarui', $employee->employeeRegistry->fresh()->full_name);
            $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'full_name' => 'Tambahan Impor']);
        }
    }

    #[TestWith([null])]
    #[TestWith(['K3'])]
    public function test_tc09_15_requires_admin_for_every_management_endpoint(?string $alias): void
    {
        $this->fixture();
        if ($alias !== null) {
            $this->actingAs($this->fixtureUser($alias));
        }
        $before = $this->snapshot();
        foreach ($this->managementEndpoints() as [$method, $url]) {
            $this->json($method, $url)->assertStatus($alias === null ? 401 : 403);
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['H1', 422])]
    #[TestWith(['H2', 422])]
    #[TestWith(['KD', 404])]
    #[TestWith(['unknown', 404])]
    public function test_tc09_15_rejects_protected_or_missing_targets(string $alias, int $status): void
    {
        $this->fixture();
        $this->actingAs($this->fixtureUser('H1'));
        $before = $this->snapshot();
        $id = $alias === 'unknown' ? 999999 : $this->fixtureUser($alias)->id;
        $this->patchJson(route('admin.pengguna.status', $id), ['is_active' => false])->assertStatus($status);
        $this->putJson(route('admin.pengguna.update', $id), $this->managementPayload())->assertStatus($status);
        $this->postJson(route('admin.pengguna.export.selected'), ['user_ids' => [$id], 'columns' => ['full_name']])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc09_15_rejects_unapproved_export_columns_and_empty_selection(): void
    {
        $this->fixture();
        $this->actingAs($this->fixtureUser('H1'));
        $before = $this->snapshot();
        $this->postJson(route('admin.pengguna.export.selected'), ['user_ids' => [$this->fixtureUser('K1')->id], 'columns' => ['password']])->assertUnprocessable();
        $this->postJson(route('admin.pengguna.export.selected'), ['user_ids' => [], 'columns' => ['full_name']])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }
}
