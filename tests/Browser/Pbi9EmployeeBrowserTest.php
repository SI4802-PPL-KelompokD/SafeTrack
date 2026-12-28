<?php

namespace Tests\Browser;

use App\Models\HazardReport;
use App\Models\User;
use App\Services\XlsxWorkbookWriter;
use Database\Seeders\Pbi9EmployeeFixtureSeeder;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsPbi9EmployeeFixtures;
use Tests\DuskTestCase;

class Pbi9EmployeeBrowserTest extends DuskTestCase
{
    use BuildsPbi9EmployeeFixtures;
    use DatabaseTruncation;

    private string $downloadDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->downloadDirectory = base_path(config('dusk.artifacts')).'/downloads/'.md5($this->nameWithDataSet());
        if (! is_dir($this->downloadDirectory)) {
            mkdir($this->downloadDirectory, 0755, true);
        }
        $this->additionalBrowserPreferences = ['download.default_directory' => str_replace('/', DIRECTORY_SEPARATOR, $this->downloadDirectory), 'download.prompt_for_download' => false];
    }

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach ($this->temporaryFiles as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function login(Browser $browser, string $username = 'h1'): void
    {
        $browser->visit('/login')->type('login', $username)->type('password', Pbi9EmployeeFixtureSeeder::PASSWORD)
            ->click('button[type="submit"]')->waitForLocation('/dashboard');
    }

    private function management(Browser $browser): void
    {
        $this->login($browser);
        $browser->visit('/admin/pengguna')->waitFor('#userTableBody');
    }

    private function row(string $alias): string
    {
        return '#user-row-'.$this->fixtureUser($alias)->id;
    }

    private function search(Browser $browser, string $keyword): void
    {
        $browser->waitForReload(fn (Browser $page) => $page->type('#inputSearch', $keyword)->keys('#inputSearch', WebDriverKeys::ENTER));
    }

    private function filter(Browser $browser, string $selector, string $value): void
    {
        if ($browser->value($selector) === $value) {
            return;
        }
        $browser->waitForReload(fn (Browser $page) => $page->select($selector, $value));
    }

    private function create(Browser $browser, string $name = 'Kevin M Baru', bool $active = true): void
    {
        $payload = $this->employeePayload();
        $browser->click('#btnCreateEmployee')->waitFor('#modalCreateEmployee.open')
            ->assertAttribute('#createNik', 'readonly', 'true')->type('#createFullName', $name)
            ->select('#createDepartment', (string) $payload['department_id'])
            ->select('#createEmploymentStatus', (string) $payload['employment_status_id'])
            ->select('#createAccountStatus', $active ? '1' : '0')->click('#btnSaveEmployee');
    }

    private function register(Browser $browser, string $nik = 'EMP-005'): void
    {
        $browser->visit('/register')->type('nik', $nik)->type('username', 'Vins')->type('email', 'vins@example.test')
            ->type('password', Pbi9EmployeeFixtureSeeder::PASSWORD)->click('button[type="submit"]')->waitForLocation('/login');
        $this->login($browser, 'Vins');
        $browser->assertSee('Kevin M');
    }

    private function changeStatus(Browser $browser, string $alias): void
    {
        $browser->click($this->row($alias).' .employee-status-switch')->waitFor('#modalEmployeeStatus.open');
        $browser->assertSeeIn('#employeeStatusDescription', $this->fixtureUser($alias)->name);
        $browser->waitForReload(fn (Browser $page) => $page->click('#btnConfirmEmployeeStatus'));
        $browser->waitFor('#userTableBody');
    }

    /** @param list<string>|null $headers
     * @param  list<list<string>>|null  $rows
     */
    private function file(string $format = 'csv', ?array $headers = null, ?array $rows = null): string
    {
        $headers ??= $this->importHeaders();
        $rows ??= $this->newEmployeeRows();
        if ($format === 'xlsx') {
            $path = (new XlsxWorkbookWriter)->write('Karyawan', $headers, $rows);
        } else {
            $path = tempnam(sys_get_temp_dir(), 'pbi9-');
            unlink($path);
            $path .= '.'.$format;
            file_put_contents($path, $this->csvContent($headers, $rows));
        }
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function upload(Browser $browser, string $path): void
    {
        $browser->click('#btnEmployeeActions')->waitFor('#employeeActionsMenu:not([hidden])')
            ->click('#btnImportEmployees')->waitFor('#modalUploadEmployees.open')
            ->assertVisible('#btnChooseEmployeeImportFile')->attach('#employeeImportFile', $path)
            ->waitFor('#modalImportEmployees.open')->waitUntil('!document.querySelector("#btnTestEmployeeImport").disabled')
            ->assertDisabled('#btnConfirmEmployeeImport');
    }

    private function preview(Browser $browser, string $path): void
    {
        $this->upload($browser, $path);
        $browser->click('#btnTestEmployeeImport');
    }

    private function download(Browser $browser): string
    {
        $browser->waitUsing(15, 100, fn (): bool => count(glob($this->downloadDirectory.'/*.xlsx')) > 0 && count(glob($this->downloadDirectory.'/*.crdownload')) === 0, 'File XLSX harus selesai diunduh Chrome.');

        return glob($this->downloadDirectory.'/*.xlsx')[0];
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_tc09_01_creates_automatic_nik_without_login_account(bool $active): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser) use ($active): void {
            $this->management($browser);
            $this->create($browser, active: $active);
            $browser->waitFor('#modalEmployeeSuccess.open')->assertSeeIn('#employeeSuccessMessage', 'data berhasil ditambahkan!')
                ->assertSeeIn('#employeeSuccessDetail', 'EMP-1000');
            $this->evidence($browser);
        });
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'full_name' => 'Kevin M Baru', 'is_active' => $active]);
        $this->assertDatabaseCount('users', 6);
    }

    public function test_tc09_02_rejects_blank_name_without_creating_data(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->browse(function (Browser $browser): void {
            $this->management($browser);
            $this->create($browser, '   ');
            $browser->waitForText('Nama resmi wajib diisi.')->assertSeeIn('#createEmployeeError', 'Nama resmi wajib diisi.');
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc09_03_registers_with_official_name_and_logs_in_by_username(): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser): void {
            $this->register($browser);
            $this->evidence($browser, 'official-name');
            $browser->logout();
            $this->management($browser);
            $this->search($browser, 'Kevin M');
            $browser->assertSeeIn('#userTableBody', 'Kevin M')->assertSeeIn('#userTableBody', 'EMP-005');
            $this->evidence($browser);
        });
        $this->assertDatabaseHas('users', ['name' => 'Kevin M', 'username' => 'Vins']);
        $this->assertDatabaseCount('users', 7);
    }

    #[TestWith(['Aditya'])]
    #[TestWith(['EMP-001'])]
    #[TestWith(['aditya@example.test'])]
    #[TestWith(['NoMatch'])]
    #[TestWith(['empty'])]
    public function test_tc09_04_searches_and_displays_correct_empty_states(string $keyword): void
    {
        $this->fixture();
        if ($keyword === 'empty') {
            User::where('role', 'employee')->delete();
        }
        $this->browse(function (Browser $browser) use ($keyword): void {
            $this->management($browser);
            if ($keyword !== 'empty') {
                $this->search($browser, $keyword);
            }
            if ($keyword === 'NoMatch' || $keyword === 'empty') {
                $browser->assertSeeIn('#userTableBody', $keyword === 'empty' ? 'Belum ada data karyawan' : 'Data tidak ditemukan');
            } else {
                $browser->assertPresent($this->row('K1'))->assertMissing($this->row('K2'));
            }
            $browser->assertMissing($this->row('H2'))->assertMissing($this->row('KD'));
            $this->evidence($browser);
        });
    }

    #[TestWith(['department'])]
    #[TestWith(['status'])]
    #[TestWith(['combined'])]
    public function test_tc09_05_filters_and_resets_criteria(string $criterion): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser) use ($criterion): void {
            $this->management($browser);
            if ($criterion !== 'status') {
                $this->filter($browser, '#selectDepartment', (string) $this->fixtureUser('K2')->department_id);
            }
            if ($criterion !== 'department') {
                $this->filter($browser, '#selectStatus', '0');
            }
            if ($criterion === 'combined') {
                $this->search($browser, 'Nabila');
            }
            $browser->assertPresent($this->row('K2'))->assertMissing($this->row('K1'));
            $this->evidence($browser, 'filtered');
            $this->search($browser, '');
            $this->filter($browser, '#selectDepartment', '');
            $this->filter($browser, '#selectStatus', '');
            $browser->assertPresent($this->row('K1'))->assertPresent($this->row('K2'))->assertPresent($this->row('K3'));
            $this->evidence($browser);
        });
    }

    #[TestWith(['K1'])]
    #[TestWith(['K2'])]
    public function test_tc09_06_updates_department_for_active_and_inactive_accounts(string $alias): void
    {
        $this->fixture();
        $employee = $this->fixtureUser($alias);
        $identity = $employee->only(['name', 'username', 'employee_registry_id', 'is_active']);
        $department = DB::table('departments')->where('code', 'ENG')->value('id');
        $employment = DB::table('status_karyawan')->where('code', 'contract')->value('id');
        $this->browse(function (Browser $browser) use ($alias, $department, $employment): void {
            $this->management($browser);
            $browser->click($this->row($alias).' .btn-action-kelola')->waitFor('#modalManagePengguna.open')->select('#modalDeptSelect', (string) $department)
                ->click('#modalManagePengguna .btn-modal-cancel')->waitUntilMissing('#modalManagePengguna.open');
            $browser->assertSeeIn($this->row($alias).' .row-dept', $alias === 'K1' ? 'Operations' : 'HCGS');
            $browser->click($this->row($alias).' .btn-action-kelola')->waitFor('#modalManagePengguna.open')->select('#modalDeptSelect', (string) $department)
                ->select('#modalEmploymentSelect', (string) $employment)->click('#btnSubmitManageUser')->waitUntilMissing('#modalManagePengguna.open')->refresh()->waitFor('#userTableBody')
                ->assertSeeIn($this->row($alias).' .row-dept', 'Engineering')->assertSeeIn($this->row($alias).' .row-employment', 'Karyawan Kontrak');
            $this->evidence($browser);
        });
        $this->assertSame($identity, $employee->fresh()->only(array_keys($identity)));
        $this->assertSame($department, $employee->fresh()->department_id);
        $this->assertSame($employment, $employee->fresh()->status_karyawan_id);
        $this->assertSame($department, $employee->employeeRegistry->fresh()->department_id);
    }

    public function test_tc09_07_switches_off_and_on_and_preserves_login_identity_and_history(): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K3');
        $identity = $employee->only(['id', 'name', 'username', 'password', 'employee_registry_id', 'department_id']);
        $report = HazardReport::where('reporter_id', $employee->id)->firstOrFail();
        $history = $report->getRawOriginal();
        $this->browse(function (Browser $admin, Browser $worker): void {
            $this->login($worker, 'k3');
            $this->management($admin);
            $this->changeStatus($admin, 'K3');
            $admin->assertSeeIn($this->row('K3').' .row-status-container', 'Nonaktif');
            $worker->visit('/dashboard')->waitForLocation('/login')->assertGuest();
            $worker->type('login', 'k3')->type('password', Pbi9EmployeeFixtureSeeder::PASSWORD)->click('button[type="submit"]')->waitForText('Akun Anda berstatus nonaktif')->assertGuest();
            $this->evidence($worker, 'inactive-login');
            $this->filter($admin, '#selectStatus', '0');
            $this->changeStatus($admin, 'K3');
            $this->filter($admin, '#selectStatus', '');
            $admin->assertSeeIn($this->row('K3').' .row-status-container', 'Aktif');
            $this->login($worker, 'k3');
            $worker->assertAuthenticatedAs($this->fixtureUser('K3'));
            $this->evidence($admin);
        });
        $this->assertNotSoftDeleted($employee);
        $this->assertSame($identity, $employee->fresh()->only(array_keys($identity)));
        $this->assertSame($history, $report->fresh()->getRawOriginal());
        $this->assertSame($employee->id, $report->fresh()->reporter->id);
    }

    #[TestWith(['K1', true])]
    #[TestWith(['K2', false])]
    public function test_tc09_08_cancels_status_switch_and_keeps_original_status_after_reload(string $alias, bool $active): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->browse(function (Browser $browser) use ($alias, $active): void {
            $this->management($browser);
            $browser->click($this->row($alias).' .employee-status-switch')->waitFor('#modalEmployeeStatus.open')
                ->click('#modalEmployeeStatus .btn-modal-cancel')->waitUntilMissing('#modalEmployeeStatus.open')->refresh()->waitFor('#userTableBody');
            if ($active) {
                $browser->assertChecked($this->row($alias).' .employee-status-switch');
            } else {
                $browser->assertNotChecked($this->row($alias).' .employee-status-switch');
            }
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['ABC-001', 'Gunakan NIK karyawan berformat'])]
    #[TestWith(['EMP-999999', 'NIK tidak terdaftar'])]
    #[TestWith(['EMP-001', 'NIK sudah digunakan'])]
    #[TestWith(['EMP-006', 'NIK tidak terdaftar'])]
    public function test_tc09_09_rejects_invalid_unregistered_used_or_inactive_nik(string $nik, string $message): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->browse(function (Browser $browser) use ($nik, $message): void {
            $browser->visit('/register')->type('nik', $nik)->type('username', 'Vins')->type('email', 'vins@example.test')
                ->type('password', Pbi9EmployeeFixtureSeeder::PASSWORD)->click('button[type="submit"]')
                ->waitForText($message)->assertGuest();
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['csv', false])]
    #[TestWith(['xlsx', false])]
    #[TestWith(['csv', true])]
    public function test_tc09_10_tests_and_imports_file_with_automatic_codes(string $format, bool $drag): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $path = $this->file($format);
        $this->browse(function (Browser $browser) use ($path, $drag, $before): void {
            $this->management($browser);
            if ($drag) {
                $browser->click('#btnEmployeeActions')->click('#btnImportEmployees')->waitFor('#modalUploadEmployees.open');
                $encoded = base64_encode(file_get_contents($path));
                $browser->script('window.pbi9Drop = new DataTransfer(); window.pbi9Drop.items.add(new File([Uint8Array.from(atob("'.$encoded.'"), c => c.charCodeAt(0))], "employees.csv", {type: "text/csv"})); document.querySelector("#modalUploadEmployees .modal-card").dispatchEvent(new DragEvent("dragenter", {bubbles:true, cancelable:true, dataTransfer:window.pbi9Drop}));');
                $browser->assertPresent('#employeeUploadDropzone.is-dragging');
                $this->evidence($browser, 'drag-feedback');
                $this->demoPause($browser);
                $browser->script('document.querySelector("#modalUploadEmployees .modal-card").dispatchEvent(new DragEvent("drop", {bubbles:true, cancelable:true, dataTransfer:window.pbi9Drop}));');
                $browser->waitFor('#modalImportEmployees.open')->waitUntil('!document.querySelector("#btnTestEmployeeImport").disabled')->assertDisabled('#btnConfirmEmployeeImport')->click('#btnTestEmployeeImport');
            } else {
                $this->preview($browser, $path);
            }
            $browser->waitFor('#employeeImportPreview:not([hidden])')->assertSeeIn('#employeeImportRows', 'Calon Impor Satu')
                ->assertSeeIn('#employeeImportRows', 'Otomatis saat Import');
            $this->assertSame($before, $this->snapshot());
            $this->evidence($browser, 'test-no-writes');
            $browser->click('#btnConfirmEmployeeImport')->waitFor('#modalEmployeeSuccess.open')->assertSeeIn('#employeeSuccessMessage', 'data berhasil ditambahkan!');
            $this->evidence($browser);
        });
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'full_name' => 'Calon Impor Satu', 'is_active' => true]);
        $this->assertDatabaseHas('nik', ['nik' => 'EMP-1001', 'full_name' => 'Calon Impor Dua', 'is_active' => false]);
        $this->assertDatabaseCount('users', 6);
    }

    #[TestWith(['header'])]
    #[TestWith(['blank-name'])]
    #[TestWith(['department'])]
    #[TestWith(['status'])]
    #[TestWith(['unknown'])]
    #[TestWith(['format'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['corrupt'])]
    #[TestWith(['cancel'])]
    #[TestWith(['replace'])]
    public function test_tc09_11_blocks_invalid_or_cancelled_import(string $variant): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $headers = $this->importHeaders();
        $rows = $this->newEmployeeRows();
        if ($variant === 'header') {
            $headers[0] = 'Wrong';
        }
        if ($variant === 'blank-name') {
            $rows[1][1] = '';
        }
        if ($variant === 'department') {
            $rows[1][2] = 'UNKNOWN';
        }
        if ($variant === 'status') {
            $rows[1][4] = 'Unknown';
        }
        if ($variant === 'unknown') {
            $rows[1][0] = 'EMP-888888';
        }
        if ($variant === 'format') {
            $rows[1][0] = '123';
        }
        if ($variant === 'duplicate') {
            $rows[0][0] = 'EMP-001';
            $rows[1][0] = 'EMP-001';
        }
        $path = $this->file($variant === 'corrupt' ? 'xlsx' : 'csv', $headers, $rows);
        if ($variant === 'corrupt') {
            file_put_contents($path, 'not a workbook');
        }
        $this->browse(function (Browser $browser) use ($variant, $path): void {
            $this->management($browser);
            $this->preview($browser, $path);
            if (in_array($variant, ['cancel', 'replace'], true)) {
                $browser->waitFor('#employeeImportPreview:not([hidden])')->assertEnabled('#btnConfirmEmployeeImport');
                if ($variant === 'cancel') {
                    $browser->click('#btnCancelEmployeeImport')->waitUntilMissing('#modalImportEmployees.open')->refresh()->waitFor('#userTableBody');
                } else {
                    $browser->click('#btnChangeEmployeeImportFile')->attach('#employeeImportFile', $this->file('csv', rows: [['', 'Replacement', 'OPS', 'permanent', 'Aktif']]))
                        ->waitUntil('!document.querySelector("#btnTestEmployeeImport").disabled')->assertDisabled('#btnConfirmEmployeeImport');
                }
            } else {
                $browser->waitFor('#importEmployeeError:not([hidden])')->assertDisabled('#btnConfirmEmployeeImport');
                $this->assertNotSame('', trim($browser->text('#importEmployeeError')));
            }
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_tc09_12_exports_all_master_data_as_text_nik_despite_filters(bool $empty): void
    {
        $this->fixture();
        if ($empty) {
            User::where('role', 'employee')->delete();
            DB::table('nik')->whereNotIn('id', User::withTrashed()->pluck('employee_registry_id'))->delete();
        }
        $before = $this->snapshot();
        $this->browse(function (Browser $browser) use ($empty): void {
            $this->management($browser);
            $this->search($browser, 'NoMatch');
            $browser->click('#btnEmployeeActions')->click('a[href$="/export/all"]');
            $workbook = $this->readEmployeeWorkbook($this->download($browser));
            $this->assertSame($this->importHeaders(), $workbook['headers']);
            $this->assertCount($empty ? 0 : 5, $workbook['rows']);
            if (! $empty) {
                $niks = array_column($workbook['rows'], 0);
                sort($niks);
                $this->assertSame(['EMP-001', 'EMP-003', 'EMP-004', 'EMP-005', 'EMP-006'], $niks);
            }
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc09_13_exports_selected_rows_and_columns_with_mandatory_nik(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->browse(function (Browser $browser): void {
            $this->management($browser);
            $browser->assertAttribute('#btnExportEmployees', 'hidden', 'true')->check('#selectAllEmployees')
                ->assertChecked($this->row('K1').' .employee-row-checkbox')->assertChecked($this->row('K2').' .employee-row-checkbox')
                ->uncheck($this->row('K3').' .employee-row-checkbox')->assertVisible('#btnExportEmployees')->click('#btnExportEmployees')
                ->waitFor('#modalExportEmployees.open')->assertDisabled('.employee-export-column[value="nik"]')
                ->uncheck('.employee-export-column[value="department_id"]')->uncheck('.employee-export-column[value="employment_status_id"]')
                ->click('#btnDownloadEmployeeExport');
            $workbook = $this->readEmployeeWorkbook($this->download($browser));
            $this->assertSame(['NIK', 'Nama', 'Status Akun'], $workbook['headers']);
            $niks = array_column($workbook['rows'], 0);
            sort($niks);
            $this->assertSame(['EMP-001', 'EMP-003'], $niks);
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_tc09_14_imports_edited_export_to_update_existing_nik_and_optional_new_row(bool $partial): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K3');
        $identity = $employee->only(['id', 'username', 'email', 'password', 'employee_registry_id']);
        $history = HazardReport::where('reporter_id', $employee->id)->firstOrFail()->getRawOriginal();
        $this->browse(function (Browser $browser) use ($partial, $employee): void {
            $this->management($browser);
            if ($partial) {
                $browser->check($this->row('K3').' .employee-row-checkbox')->click('#btnExportEmployees')->waitFor('#modalExportEmployees.open')
                    ->uncheck('.employee-export-column[value="full_name"]')->uncheck('.employee-export-column[value="employment_status_id"]')
                    ->uncheck('.employee-export-column[value="is_active"]')->click('#btnDownloadEmployeeExport');
            } else {
                $browser->click('#btnEmployeeActions')->click('a[href$="/export/all"]');
            }
            $book = $this->readEmployeeWorkbook($this->download($browser));
            $rows = [];
            foreach ($book['rows'] as $row) {
                if ($row[0] === 'EMP-004') {
                    $rows[] = $partial ? ['EMP-004', 'ENG'] : ['EMP-004', 'Nama Diperbarui', 'ENG', 'contract', 'Nonaktif'];
                }
            }
            if (! $partial) {
                $rows[] = ['', 'Tambahan Massal', 'OPS', 'permanent', 'Aktif'];
            }
            $browser->refresh()->waitFor('#userTableBody');
            $this->preview($browser, $this->file('xlsx', $book['headers'], $rows));
            $browser->waitFor('#employeeImportPreview:not([hidden])')->click('#btnConfirmEmployeeImport')->waitFor('#modalEmployeeSuccess.open')
                ->assertSeeIn('#employeeSuccessMessage', 'perubahan data berhasil!');
            $this->evidence($browser);
            $this->assertSame('Engineering', $employee->fresh()->department->name);
        });
        $this->assertSame($identity, $employee->fresh()->only(array_keys($identity)));
        $this->assertSame($history, HazardReport::where('reporter_id', $employee->id)->firstOrFail()->getRawOriginal());
        $this->assertSame($partial ? $employee->name : 'Nama Diperbarui', $employee->fresh()->name);
        $this->assertSame($partial, $employee->fresh()->is_active);
        $this->assertDatabaseCount('users', 6);
        if (! $partial) {
            $this->assertDatabaseHas('nik', ['nik' => 'EMP-1000', 'full_name' => 'Tambahan Massal']);
        }
    }

    #[TestWith([null, 401])]
    #[TestWith(['k3', 403])]
    public function test_tc09_15_denies_non_admin_access_to_all_management_endpoints(?string $username, int $status): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->browse(function (Browser $browser) use ($username, $status): void {
            if ($username !== null) {
                $this->login($browser, $username);
            } else {
                $browser->visit('/login');
            }
            $endpoints = $this->managementEndpoints();
            $statuses = $browser->driver->executeAsyncScript('const done=arguments[arguments.length-1]; const endpoints=arguments[0]; const token=document.querySelector("meta[name=csrf-token]")?.content; Promise.all(endpoints.map(async ([method,url]) => (await fetch(url, {method, headers:{Accept:"application/json", "X-CSRF-TOKEN":token || "", "Content-Type":"application/json"}, ...(method === "GET" ? {} : {body:JSON.stringify({})})})).status)).then(done);', [$endpoints]);
            $this->assertSame(array_fill(0, count($endpoints), $status), $statuses);
            $browser->visit('/admin/pengguna');
            if ($username === null) {
                $browser->waitForLocation('/login')->assertGuest();
            } else {
                $browser->assertSee('403');
            }
            $this->evidence($browser);
        });
        $this->assertSame($before, $this->snapshot());
    }
}
