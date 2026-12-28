<?php

namespace Tests\Browser;

use App\Models\AturanKonversiPoin;
use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\InspectionQuestion;
use App\Models\Reward;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use Database\Seeders\Pbi9EmployeeFixtureSeeder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\DuskTestCase;

/**
 * PBI-6 / ST-8: pembatasan hak akses berbasis role melalui browser nyata.
 *
 * Jalankan server dengan environment Dusk dan WebDriver seperti browser test lain,
 * lalu: php artisan dusk tests/Browser/Pbi06AccessControlBrowserTest.php
 * Gunakan DUSK_HEADLESS=false untuk melihat browser selama pengujian.
 * Fixture PBI-9 digunakan ulang untuk akun dan departemen.
 */
class Pbi06AccessControlBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const READ_PAUSE_MS = 3000;

    private const FIELD_PAUSE_MS = 1000;

    private const SUBMIT_PAUSE_MS = 2000;

    private const PRIMARY_ACCOUNTS = [
        'K1' => [
            'name' => 'Budi Hartono',
            'username' => 'budihartono',
            'email' => 'budihartono@gmail.com',
        ],
        'H1' => [
            'name' => 'Aditya Pratama',
            'username' => 'aditya.pratama',
            'email' => 'aditya.pratama@safetrack.com',
        ],
    ];

    protected function tearDown(): void
    {
        try {
            foreach (static::$browsers as $browser) {
                $this->pauseForObservation($browser);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if (! $app->environment('testing') || $app['config']->get('database.default') !== 'mysql'
            || $app['config']->get('database.connections.mysql.database') !== 'safetrack_dusk') {
            throw new RuntimeException('Browser test ST-8 hanya boleh memakai APP_ENV=testing dan MySQL safetrack_dusk.');
        }

        return $app;
    }

    public static function administrativePages(): array
    {
        return [
            'Kelola Karyawan' => ['admin.pengguna.index'],
            'Data Master' => ['admin.data-master'],
            'Shift' => ['shifts.index'],
            'Departemen' => ['admin.departments.index'],
            'Area Kerja' => ['admin.work-areas.index'],
            'Detail Area Kerja' => ['admin.work-areas.show'],
            'Pencapaian SAP' => ['sap.index'],
            'Aturan Konversi Poin' => ['sap.aturan-konversi.index'],
            'Ekspor Laporan' => ['admin.exports.index'],
            'Jejak Audit' => ['audit.index'],
        ];
    }

    public static function employeeAdministrativePages(): array
    {
        $cases = [];
        foreach (['K1' => 'non-HSE', 'KHSE' => 'HSE'] as $alias => $label) {
            foreach (self::administrativePages() as $feature => [$name]) {
                $cases[$label.' '.$feature] = [$alias, $name];
            }
        }

        return $cases;
    }

    public static function adminRolePages(): array
    {
        $cases = [];
        foreach (['H1' => 'admin', 'H2' => 'super_admin'] as $alias => $role) {
            foreach (self::administrativePages() as $feature => [$name]) {
                $cases[$role.' '.$feature] = [$alias, $name];
            }
        }

        return $cases;
    }

    #[Group('TS06-03')]
    public function test_tc06_00_demo_kelola_karyawan_admin_allowed_employee_denied(): void
    {
        $this->fixture();

        $this->browse(function (Browser $browser): void {
            $this->login($browser, 'H1');
            $browser->visitRoute('admin.pengguna.index')->waitFor('#userTableBody')
                ->assertSee('Budi Hartono');
            $this->assertSame(200, $this->request($browser, 'GET', route('admin.pengguna.index', [], false), json: false)['status']);
            $this->evidence($browser, 'admin-diizinkan');
            $this->pauseForObservation($browser);
            $browser->click('form[action$="/logout"] button')->waitForLocation('/login');

            $this->login($browser, 'K1');
            $browser->assertScript('document.querySelector("aside").innerText.toLowerCase().includes("administrasi")', false);
            $url = route('admin.pengguna.index', [], false);
            $this->assertSame(403, $this->request($browser, 'GET', $url, json: false)['status']);
            $browser->visit($url)->waitFor('#access-denied-card')
                ->assertSeeIn('#access-denied-card', 'Akses ditolak')
                ->assertSeeIn('#access-denied-card', 'Kelola Karyawan')
                ->assertSeeIn('#access-denied-card', 'Karyawan')
                ->assertSeeIn('.topbar', 'Budi Hartono')
                ->assertSeeLink('Kembali ke Ringkasan')->assertSeeLink('Lihat Laporan Saya')
                ->assertMissing('aside a[href="'.route('admin.pengguna.index').'"]');
            $this->evidence($browser, 'karyawan-ditolak');
        });
    }

    #[TestWith(['K1'])]
    #[TestWith(['KHSE'])]
    #[Group('TS06-01')]
    #[Group('TC06-01')]
    public function test_tc06_01_employees_login_without_administrative_navigation(string $alias): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser) use ($alias): void {
            $this->login($browser, $alias);
            $browser->assertSee('Ringkasan')
                ->assertScript('document.querySelector("aside").innerText.toLowerCase().includes("administrasi")', false)
                ->assertMissing('aside a[href="'.route('admin.pengguna.index').'"]')
                ->assertMissing('aside a[href="'.route('admin.data-master').'"]');
            $this->evidence($browser);
        });
    }

    #[TestWith(['H1'])]
    #[TestWith(['H2'])]
    #[Group('TS06-01')]
    #[Group('TC06-02')]
    public function test_tc06_02_admin_and_super_admin_see_administrative_navigation(string $alias): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser) use ($alias): void {
            $this->login($browser, $alias);
            $browser->assertScript('document.querySelector("aside").innerText.toLowerCase().includes("administrasi")')
                ->assertPresent('aside a[href="'.route('admin.pengguna.index').'"]')
                ->assertPresent('aside a[href="'.route('admin.data-master').'"]');
            $this->evidence($browser);
        });
    }

    #[DataProvider('adminRolePages')]
    #[Group('TS06-02')]
    #[Group('TC06-03')]
    public function test_tc06_03_admin_roles_receive_200_on_administrative_pages(string $alias, string $name): void
    {
        $this->fixture();
        $area = WorkArea::factory()->create();
        $this->browse(function (Browser $browser) use ($alias, $area, $name): void {
            $this->login($browser, $alias);
            $url = route($name, $name === 'admin.work-areas.show' ? [$area] : [], false);
            $browser->visit($url)->assertAuthenticatedAs($this->fixtureUser($alias));
            $this->evidence($browser, $name);
            $this->assertSame(200, $this->request($browser, 'GET', $url, json: false)['status'], $name);
        });
    }

    #[TestWith(['H1'])]
    #[TestWith(['H2'])]
    #[TestWith(['K1'])]
    #[TestWith(['KHSE'])]
    #[Group('TS06-02')]
    #[Group('TC06-04')]
    public function test_tc06_04_roles_can_open_shared_pages(string $alias): void
    {
        $this->fixture();
        $report = HazardReport::factory()->pending()->create(['reporter_id' => $this->fixtureUser($alias)->id]);
        $this->browse(function (Browser $browser) use ($alias, $report): void {
            $this->login($browser, $alias);
            $sapRoute = $this->fixtureUser($alias)->isAdmin() ? 'sap.index' : 'sap.mine';
            $browser->assertPresent('aside a[href="'.route($sapRoute).'"]');
            $this->assertSame(200, $this->request($browser, 'GET', route($sapRoute, [], false), json: false)['status']);

            foreach (['dashboard', 'profile.edit', 'hazards.index', 'hazards.mine', 'daily-inspections.index', 'notifications.index'] as $name) {
                $url = route($name, [], false);
                $this->assertSame(200, $this->request($browser, 'GET', $url, json: false)['status'], $name);
                $browser->visit($url)->assertAuthenticatedAs($this->fixtureUser($alias));
                $this->pauseForObservation($browser);
            }
            $url = route('hazards.show', $report, false);
            $this->assertSame(200, $this->request($browser, 'GET', $url, json: false)['status']);
            $browser->visit($url)->assertSee($report->title);
            $this->evidence($browser);
        });
    }

    #[DataProvider('employeeAdministrativePages')]
    #[Group('TS06-03')]
    #[Group('TC06-05')]
    public function test_tc06_05_direct_admin_urls_return_403_for_both_employee_personas(string $alias, string $name): void
    {
        $this->fixture();
        $area = WorkArea::factory()->create();
        $url = route($name, $name === 'admin.work-areas.show' ? [$area] : [], false);
        $this->browse(function (Browser $browser) use ($alias, $url): void {
            $this->login($browser, $alias);
            $this->assertSame(403, $this->request($browser, 'GET', $url, json: false)['status']);
            $browser->visit($url)->assertSee('403')->assertSee('Akses ditolak')
                ->assertSeeIn('#access-denied-card', $alias === 'KHSE' ? 'Karyawan HSE' : 'Karyawan');
            $this->evidence($browser);
        });
    }

    #[TestWith(['K1'])]
    #[TestWith(['KHSE'])]
    #[Group('TS06-03')]
    #[Group('TC06-06')]
    public function test_tc06_06_admin_mutations_are_forbidden_and_leave_data_unchanged(string $alias): void
    {
        $this->fixture();
        $area = WorkArea::factory()->create();
        $question = InspectionQuestion::factory()->for($area)->create();
        $shift = DB::table('shift')->insertGetId(['code' => 'PBI07', 'name' => 'Shift PBI07', 'starts_at' => '07:00', 'ends_at' => '15:00']);
        $employee = $this->fixtureUser('K3');
        $admin = $this->fixtureUser('H1');
        $departmentId = $admin->department_id;
        $inspection = DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $employee->id,
            'department_id' => $employee->department_id,
            'work_area_id' => $area->id,
            'shift_id' => $shift,
            'inspection_date' => today()->toDateString(),
            'status' => 'submitted',
        ]);
        $report = HazardReport::factory()->pending()->create(['reporter_id' => $employee->id]);
        $archivedReport = HazardReport::factory()->pending()->archived()->create(['reporter_id' => $employee->id]);
        $reward = Reward::create(['name' => 'Reward ST-8', 'required_points' => 10, 'is_active' => true]);
        $target = AturanKonversiPoin::factory()->hseTarget()->create();
        $parameters = [
            'pengguna' => $employee->id, 'user' => $employee->id, 'department' => $departmentId,
            'workArea' => $area->id, 'work_area' => $area->id, 'question' => $question->id, 'shift' => $shift,
            'dailyInspection' => $inspection->id, 'hazardReport' => $report->id,
            'reward' => $reward->id, 'targetHse' => $target->id,
        ];
        $payloads = [
            'shifts.store' => [
                'name' => 'Shift Uji ST-8', 'code' => 'ST8-UJI', 'starts_at' => '07:00', 'ends_at' => '15:00',
                'admin_name' => $admin->name, 'action_reason' => 'Penambahan shift untuk jadwal pengujian.',
            ],
            'admin.pengguna.update' => [
                'department_id' => $departmentId, 'employment_status_id' => $employee->employeeRegistry->employment_status_id,
                'is_active' => true,
            ],
            'daily-inspections.review.update' => [
                'department_id' => $departmentId, 'review_notes' => 'Inspeksi sudah diperiksa.',
            ],
            'admin.pengguna.status' => ['is_active' => false],
            'hazards.destroy' => ['deletion_reason' => 'Laporan duplikat sudah diperiksa.'],
            'admin.user-roles.update' => ['role' => 'admin'],
        ];
        $before = $this->snapshot();
        $this->browse(function (Browser $browser) use ($alias, $parameters, $payloads, $archivedReport): void {
            $this->login($browser, $alias);
            foreach (Route::getRoutes() as $route) {
                if (! $this->isAdministrative($route->gatherMiddleware())) {
                    continue;
                }
                foreach (array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) as $method) {
                    $name = $route->getName();
                    $routeParameters = $name === 'hazards.restore' ? ['hazardReport' => $archivedReport->id] : $parameters;
                    $url = route($name, array_intersect_key($routeParameters, array_flip($route->parameterNames())), false);
                    $response = $this->request($browser, $method, $url, $payloads[$name] ?? []);
                    $this->assertSame(403, $response['status'], $method.' '.$url);
                }
            }
            $this->evidence($browser, 'all-mutations-denied');
        });
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseMissing('shift', ['code' => 'ST8-UJI']);
    }

    #[Group('TS06-03')]
    #[Group('TC06-07')]
    public function test_tc06_07_json_denial_contains_only_the_safe_message(): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser): void {
            $this->login($browser, 'K1');
            $response = $this->request($browser, 'GET', route('admin.pengguna.index', [], false));
            $this->assertSame(403, $response['status']);
            $this->assertSame(['message' => 'Akses ditolak.'], $response['json']);
            $this->evidence($browser);
        });
    }

    #[Group('TS06-04')]
    #[Group('TC06-08')]
    public function test_tc06_08_guests_cannot_access_protected_pages_and_endpoints(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visit('/login')->assertSee('Masuk ke workspace');
            foreach (['dashboard', 'profile.edit', 'admin.pengguna.index', 'shifts.index'] as $name) {
                $url = route($name, [], false);
                $this->assertSame(401, $this->request($browser, 'GET', $url)['status'], $name);
                $browser->visit($url)->waitForLocation('/login')->assertGuest();
                $this->pauseForObservation($browser);
            }
            $this->evidence($browser);
        });
    }

    #[Group('TS06-04')]
    #[Group('TC06-09')]
    public function test_tc06_09_guests_can_access_public_pages(): void
    {
        $this->fixture();
        $user = $this->fixtureUser('K1');
        $resetUrl = route('password.reset', ['token' => Password::createToken($user), 'email' => $user->email], false);

        $this->browse(function (Browser $browser) use ($resetUrl): void {
            $browser->visit('/login');
            foreach (['login', 'register', 'password.request'] as $name) {
                $url = route($name, [], false);
                $this->assertSame(200, $this->request($browser, 'GET', $url, json: false)['status'], $name);
                $browser->visit($url)->assertGuest();
                if ($name !== 'password.request') {
                    $this->pauseForObservation($browser);
                }
            }

            foreach ([$resetUrl, '/manifest.webmanifest', '/sw.js'] as $url) {
                $this->assertSame(200, $this->request($browser, 'GET', $url, json: false)['status'], $url);
            }
            $browser->visit($resetUrl)->assertGuest()->assertPresent('input[name="password"]');
            $this->evidence($browser);
        });
    }

    #[Group('TS06-05')]
    #[Group('TC06-10')]
    public function test_tc06_10_injected_profile_role_cannot_escalate_privileges(): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser): void {
            $this->login($browser, 'K1');
            $browser->visitRoute('profile.edit')->waitFor('#btnSaveProfile');
            $name = 'Budi Hartono Uji Profil ST-8';
            $browser->type('name', $name);
            $browser->script(<<<'JS'
                const field = document.createElement('input');
                field.type = 'hidden'; field.name = 'role'; field.value = 'admin';
                document.querySelector('#btnSaveProfile').closest('form').appendChild(field);
                JS);
            $this->pauseForObservation($browser, self::SUBMIT_PAUSE_MS);
            $browser->click('#btnSaveProfile')->waitForText('Profil berhasil diperbarui.');
            $this->pauseForObservation($browser);
            $employee = $this->fixtureUser('K1');
            $this->assertSame($name, $employee->name);
            $this->assertSame('employee', $employee->role);
            $browser->visitRoute('admin.pengguna.index')->assertSee('403');
            $this->evidence($browser);
        });
    }

    #[Group('TS06-05')]
    #[Group('TC06-11')]
    public function test_tc06_11_forged_query_headers_and_browser_storage_do_not_grant_admin_access(): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser): void {
            $this->login($browser, 'K1');
            $adminUrl = route('admin.pengguna.index', [], false);
            $queryUrl = route('admin.pengguna.index', ['role' => 'admin'], false);
            $headers = ['X-Role' => 'admin', 'Role' => 'super_admin'];
            $this->assertSame(403, $this->request($browser, 'GET', $queryUrl)['status']);
            $this->assertSame(403, $this->request($browser, 'GET', $adminUrl, headers: $headers)['status']);

            $browser->script('localStorage.setItem("role", "admin");');
            try {
                $this->assertSame(403, $this->request($browser, 'GET', $adminUrl)['status']);
                $browser->script('localStorage.removeItem("role"); sessionStorage.setItem("role", "super_admin");');
                $this->assertSame(403, $this->request($browser, 'GET', $adminUrl)['status']);
                $browser->script('localStorage.setItem("role", "admin");');
                $response = $this->request($browser, 'GET', $queryUrl, headers: $headers);
                $this->assertSame(403, $response['status']);
                $browser->visitRoute('admin.pengguna.index', ['role' => 'admin'])->assertSee('403');
                $browser->assertAuthenticatedAs($this->fixtureUser('K1'));
                $this->evidence($browser);
            } finally {
                $browser->script('localStorage.removeItem("role"); sessionStorage.removeItem("role");');
            }
        });
    }

    #[Group('TS06-06')]
    #[Group('TC06-12')]
    public function test_tc06_12_employee_report_detail_does_not_render_admin_action_controls(): void
    {
        $this->fixture();
        $report = HazardReport::factory()->open()->create(['reporter_id' => $this->fixtureUser('K1')->id]);
        $resolution = $this->pendingResolutionFor($report);
        $statusLink = 'a[href="'.route('hazards.show', [$report, 'ubah-status' => 1]).'#ubah-status"]';

        $this->browse(function (Browser $employeeBrowser, Browser $adminBrowser) use ($report, $resolution, $statusLink): void {
            $this->login($employeeBrowser, 'K1');
            $employeeBrowser->visitRoute('hazards.show', $report)->assertSee($report->title)
                ->assertNotPresent($statusLink)
                ->assertNotPresent('@verify-resolution-'.$resolution->id);
            $employeeBrowser->visitRoute('hazards.index')
                ->assertPresent('@report-detail-'.$report->id)
                ->assertNotPresent('@delete-report-'.$report->id);
            $this->evidence($employeeBrowser, 'employee');

            $this->login($adminBrowser, 'H1');
            $adminBrowser->visitRoute('hazards.show', $report)
                ->assertPresent($statusLink)
                ->assertPresent('@verify-resolution-'.$resolution->id);
            $adminBrowser->visitRoute('hazards.index')->assertPresent('@delete-report-'.$report->id);
            $this->evidence($adminBrowser, 'admin');
        });
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_tc06_13_inactive_account_ends_existing_session(): void
    {
        $this->assertAccountStatusEndsSession('inactive');
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_tc06_13_admin_deactivation_revokes_the_employee_browser_session(): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K1');
        $updateUrl = route('admin.pengguna.status', $employee, false);

        $this->browse(function (Browser $employeeBrowser, Browser $adminBrowser) use ($employee, $updateUrl): void {
            $this->login($employeeBrowser, 'K1');
            $sessionId = DB::table('user_sessions')->where('user_id', $employee->id)->value('id');
            $this->assertNotNull($sessionId);

            $this->login($adminBrowser, 'H1');
            $adminBrowser->visitRoute('admin.pengguna.index');
            $response = $this->request($adminBrowser, 'PATCH', $updateUrl, ['is_active' => false]);
            $this->assertSame(200, $response['status']);
            $this->assertFalse($response['json']['is_active']);
            $this->assertFalse($employee->refresh()->is_active);
            $this->assertDatabaseMissing('user_sessions', ['id' => $sessionId]);

            $employeeBrowser->visitRoute('dashboard')->waitForLocation('/login')->assertGuest();
            $adminBrowser->assertAuthenticatedAs($this->fixtureUser('H1'));
            $this->evidence($employeeBrowser, 'deactivated-by-admin');
        });
    }

    #[Group('TS06-07')]
    #[Group('TC06-14')]
    public function test_tc06_14_deleted_account_ends_existing_session(): void
    {
        $this->assertAccountStatusEndsSession('deleted');
    }

    private function assertAccountStatusEndsSession(string $change): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser) use ($change): void {
            $this->login($browser, 'K1');
            $this->evidence($browser, 'before-account-change');
            $this->pauseForObservation($browser);
            $user = $this->fixtureUser('K1');
            $sessionId = DB::table('user_sessions')->where('user_id', $user->id)->value('id');
            $this->assertNotNull($sessionId);
            if ($change === 'inactive') {
                $user->update(['is_active' => false]);
            } else {
                $user->delete();
            }
            $browser->visitRoute('dashboard')->waitForLocation('/login')->assertGuest();
            $browser->visitRoute('admin.pengguna.index')->waitForLocation('/login')->assertGuest();
            $this->assertDatabaseHas('user_sessions', ['id' => $sessionId, 'user_id' => $user->id, 'is_active' => false]);
            $this->assertNotNull(DB::table('user_sessions')->where('id', $sessionId)->value('logout_at'));
            $this->evidence($browser, 'session-ended');
        });
    }

    #[Group('TS06-08')]
    #[Group('TC06-15')]
    public function test_tc06_15_role_demotion_takes_effect_without_logging_in_again(): void
    {
        $this->fixture();
        $admin = $this->fixtureUser('H1');
        $superAdmin = $this->fixtureUser('H2');

        $this->browse(function (Browser $adminBrowser, Browser $superAdminBrowser) use ($admin, $superAdmin): void {
            $this->login($adminBrowser, 'H1');
            $adminBrowser->visitRoute('admin.pengguna.index')->waitFor('#userTableBody');
            $this->login($superAdminBrowser, 'H2');
            $superAdminBrowser->visitRoute('admin.user-roles.index')
                ->assertSeeIn('tbody', $superAdmin->username)
                ->assertSeeIn('tbody', 'Admin (Super Admin)')
                ->type('search', $admin->username)
                ->click('form[role="search"] button[type="submit"]')
                ->waitUntilMissing('form[action="'.route('admin.user-roles.update', $this->fixtureUser('K1')).'"]')
                ->assertSeeIn('tbody', $admin->username);
            $superAdminBrowser->select('form[action="'.route('admin.user-roles.update', $admin).'"] select[name="role"]', 'employee')
                ->click('form[action="'.route('admin.user-roles.update', $admin).'"] button[type="submit"]')
                ->waitForText('Role pengguna berhasil disimpan.')
                ->assertInputValue('search', $admin->username)
                ->assertSelected('role', 'employee');

            $adminBrowser->visitRoute('admin.pengguna.index')->assertSeeIn('#access-denied-card', 'Akses ditolak');
            $adminBrowser->visitRoute('dashboard')->assertAuthenticatedAs($admin)
                ->assertScript('document.querySelector("aside").innerText.toLowerCase().includes("administrasi")', false);
            $this->assertSame('employee', $admin->refresh()->role);
            $this->assertDatabaseHas('audit_logs', [
                'actor_id' => $superAdmin->id, 'action' => 'update_role', 'entity_type' => 'user', 'entity_id' => $admin->id,
            ]);
            $this->evidence($adminBrowser);
        });
    }

    #[Group('TS06-09')]
    #[Group('TC06-16')]
    public function test_tc06_16_403_page_is_safe_and_keeps_employee_navigation(): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser): void {
            $this->login($browser, 'K1');
            $response = $this->request($browser, 'GET', route('admin.pengguna.index', [], false), json: false);
            $this->assertSame(403, $response['status']);
            $this->assertStringNotContainsString(base_path(), $response['body']);
            $this->assertStringNotContainsString('Stack trace', $response['body']);
            $browser->visitRoute('admin.pengguna.index')->assertSee('Akses ditolak')
                ->assertPresent('aside')->assertScript('document.querySelector("aside").innerText.toLowerCase().includes("administrasi")', false)
                ->assertSeeLink('Kembali ke Ringkasan')->assertSeeLink('Lihat Laporan Saya');
            $this->pauseForObservation($browser);
            $browser->clickLink('Kembali ke Ringkasan')->waitForLocation('/dashboard');
            $this->pauseForObservation($browser);
            $browser->visitRoute('admin.pengguna.index')->waitFor('#access-denied-card');
            $this->pauseForObservation($browser);
            $browser->clickLink('Lihat Laporan Saya')->waitForLocation('/laporan-saya');
            $this->pauseForObservation($browser);
            $browser->visitRoute('admin.pengguna.index')->waitFor('#access-denied-card');
            $this->evidence($browser);
        });
    }

    #[Group('TS06-05')]
    public function test_dev_login_cannot_replace_employee_identity_with_admin(): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser): void {
            $this->login($browser, 'K1');
            $this->assertSame(403, $this->request($browser, 'GET', route('dev.login', [], false))['status']);
            $browser->visitRoute('dashboard')->assertAuthenticatedAs($this->fixtureUser('K1'))
                ->assertScript('document.querySelector("aside").innerText.toLowerCase().includes("administrasi")', false);
            $this->evidence($browser);
        });
    }

    #[Group('TS06-10')]
    #[Group('TC06-17')]
    public function test_tc06_17_every_nonpublic_route_requires_auth_and_administration_requires_a_guard(): void
    {
        $public = ['login', 'login.submit', 'register', 'register.store', 'password.request', 'password.email', 'password.reset', 'password.update', 'demo.login', 'api.login'];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), trim(config('dusk.path', '_dusk'), '/').'/')
                && str_starts_with($route->getActionName(), 'Laravel\\Dusk\\Http\\Controllers\\')) {
                continue;
            }
            if (in_array($route->getName(), $public, true) || in_array($route->uri(), ['/', 'up', 'sanctum/csrf-cookie', 'storage/{path}'], true)) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            $authenticated = collect($middleware)->contains(fn (string $name): bool => $name === 'auth' || str_starts_with($name, 'auth:'));
            $this->assertTrue($authenticated, 'Route tanpa autentikasi: '.$route->uri());
            $name = $route->getName() ?? '';
            if (! in_array($name, ['logout', 'api.logout', 'dev.login'], true)) {
                $this->assertContains('can:access-application', $middleware, 'Route tanpa gate akses aplikasi: '.$route->uri());
            }
            if ($name === 'sap.mine') {
                $this->assertFalse($this->isAdministrative($middleware), 'SAP pribadi tersedia untuk karyawan.');
            }
            if (str_starts_with($route->uri(), 'admin/')
                || str_starts_with($name, 'audit.')
                || (str_starts_with($name, 'sap.') && $name !== 'sap.mine')
                || in_array($name, ['admin.data-master', 'daily-inspections.review.update', 'hazards.destroy', 'hazards.restore'], true)) {
                $this->assertTrue($this->isAdministrative($middleware), 'Route tanpa guard admin: '.$route->uri());
            }
            if (str_starts_with($name, 'admin.user-roles.')) {
                $this->assertContains('can:manage-user-roles', $middleware);
            }
        }
    }

    #[TestWith(['K1'])]
    #[TestWith(['KHSE'])]
    #[TestWith(['H1'])]
    #[Group('TS06-11')]
    #[Group('TC06-18')]
    public function test_tc06_18_non_super_admin_cannot_open_role_management_or_change_roles(string $alias): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K3');
        $indexUrl = route('admin.user-roles.index', [], false);
        $updateUrl = route('admin.user-roles.update', $employee, false);

        $this->browse(function (Browser $browser) use ($alias, $indexUrl, $updateUrl): void {
            $this->login($browser, $alias);
            $this->assertSame(403, $this->request($browser, 'GET', $indexUrl, json: false)['status']);
            $browser->visit($indexUrl)->waitFor('#access-denied-card')->assertSee('Akses ditolak');
            $this->assertSame(403, $this->request($browser, 'PATCH', $updateUrl, ['role' => 'admin'])['status']);
            $this->evidence($browser);
        });

        $this->assertSame('employee', $employee->refresh()->role);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'update_role', 'entity_type' => 'user', 'entity_id' => $employee->id]);
    }

    #[TestWith(['K1'])]
    #[TestWith(['KHSE'])]
    #[Group('TS06-11')]
    #[Group('TC06-19')]
    public function test_tc06_19_non_admin_cannot_update_hazard_status_or_verify_resolution(string $alias): void
    {
        $this->fixture();
        $report = HazardReport::factory()->open()->create(['reporter_id' => $this->fixtureUser('K1')->id]);
        $resolution = $this->pendingResolutionFor($report);
        $statusUrl = route('hazards.status.update', $report, false);
        $verifyUrl = route('hazards.resolutions.verify', [$report, $resolution], false);

        $this->browse(function (Browser $browser) use ($alias, $report, $resolution, $statusUrl, $verifyUrl): void {
            $this->login($browser, $alias);
            $browser->visitRoute('hazards.show', $report)
                ->assertSee($report->title)
                ->assertNotPresent('@verify-resolution-'.$resolution->id);

            $this->assertSame(403, $this->request($browser, 'PATCH', $statusUrl, [
                'status' => HazardReport::STATUS_IN_PROGRESS,
            ])['status']);
            $this->assertSame(403, $this->request($browser, 'PATCH', $verifyUrl, [
                'decision' => HazardResolution::STATUS_ACCEPTED, 'review_notes' => 'Bukti penyelesaian telah diperiksa.',
            ])['status']);
            $this->evidence($browser);
        });

        $this->assertDatabaseHas('hazard_reports', ['id' => $report->id, 'status' => HazardReport::STATUS_OPEN, 'assigned_admin_id' => null]);
        $this->assertDatabaseHas('penyelesaian', ['id' => $resolution->id, 'status' => HazardResolution::STATUS_PENDING, 'reviewed_by' => null]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'hazard_report', 'entity_id' => $report->id]);
    }

    #[Group('TS06-11')]
    #[Group('TC06-19')]
    public function test_tc06_19_super_admin_can_change_status_but_cannot_verify_resolution(): void
    {
        $this->fixture();
        $report = HazardReport::factory()->open()->create([
            'reporter_id' => $this->fixtureUser('K1')->id,
            'assigned_admin_id' => $this->fixtureUser('H1')->id,
        ]);
        $resolution = $this->pendingResolutionFor($report);

        $this->browse(function (Browser $browser) use ($report, $resolution): void {
            $this->login($browser, 'H2');
            $browser->visitRoute('hazards.show', $report)
                ->assertSeeLink('Ubah Status')
                ->assertNotPresent('@verify-resolution-'.$resolution->id);
            $this->assertSame(403, $this->request($browser, 'PATCH', route('hazards.resolutions.verify', [$report, $resolution], false), [
                'decision' => HazardResolution::STATUS_ACCEPTED, 'review_notes' => 'Bukti penyelesaian telah diperiksa.',
            ])['status']);
            $browser->clickLink('Ubah Status')->waitFor('#ubah-status select')
                ->select('status', HazardReport::STATUS_IN_PROGRESS)
                ->click('#ubah-status button[type="submit"]')
                ->waitForText('Status laporan berhasil diperbarui.');
            $this->evidence($browser);
        });

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => HazardReport::STATUS_IN_PROGRESS, 'assigned_admin_id' => $this->fixtureUser('H1')->id,
        ]);
        $this->assertDatabaseHas('penyelesaian', ['id' => $resolution->id, 'status' => HazardResolution::STATUS_PENDING]);
    }

    #[TestWith(['H1', 'K1'])]
    #[TestWith(['H2', 'KHSE'])]
    #[Group('TS06-12')]
    #[Group('TC06-20')]
    public function test_tc06_20_admin_roles_cannot_open_or_submit_employee_inspections(string $adminAlias, string $employeeAlias): void
    {
        $this->fixture();
        $question = InspectionQuestion::factory()->create();
        $shift = Shift::create(['code' => 'ST8-INS', 'name' => 'Shift Uji ST-8', 'starts_at' => '07:00', 'ends_at' => '15:00', 'is_active' => true]);
        $employee = $this->fixtureUser($employeeAlias);
        $payload = [
            'client_request_id' => (string) Str::uuid(),
            'work_area_id' => $question->work_area_id,
            'shift_id' => $shift->id,
            'pic_department_id' => $employee->department_id,
            'inspection_date' => today()->toDateString(),
            'answers' => [['question_id' => $question->id, 'answer' => 'yes']],
        ];
        $createUrl = route('daily-inspections.create', [], false);
        $storeUrl = route('daily-inspections.store', [], false);

        $this->browse(function (Browser $adminBrowser, Browser $employeeBrowser) use ($adminAlias, $employeeAlias, $employee, $payload, $createUrl, $storeUrl): void {
            $this->login($adminBrowser, $adminAlias);
            $adminBrowser->visitRoute('daily-inspections.index')->assertSee('Inspeksi Harian');
            $this->assertSame(403, $this->request($adminBrowser, 'GET', $createUrl, json: false)['status']);
            $adminBrowser->visit($createUrl)->waitFor('#access-denied-card')->assertSee('Akses ditolak');
            $this->assertSame(403, $this->request($adminBrowser, 'POST', $storeUrl, $payload)['status']);
            $this->assertDatabaseMissing('daily_inspection', ['client_request_id' => $payload['client_request_id']]);
            $this->evidence($adminBrowser, 'admin-ditolak');

            $this->login($employeeBrowser, $employeeAlias);
            $this->assertSame(200, $this->request($employeeBrowser, 'GET', $createUrl, json: false)['status']);
            $employeeBrowser->visit($createUrl)->assertSee('Inspeksi Harian');
            $this->evidence($employeeBrowser, 'karyawan-diizinkan');
            $this->assertSame(200, $this->request($employeeBrowser, 'POST', $storeUrl, $payload)['status']);
            $this->assertDatabaseHas('daily_inspection', ['client_request_id' => $payload['client_request_id'], 'inspector_id' => $employee->id]);
        });
    }

    #[Group('TS06-04')]
    public function test_demo_login_is_hidden_and_returns_404_when_disabled(): void
    {
        if (config('app.demo_login', false) === true) {
            $this->markTestSkipped('Set DEMO_LOGIN=false pada environment server Dusk untuk skenario ini.');
        }
        $this->browse(function (Browser $browser): void {
            $browser->visit('/login')->assertDontSee('atau jelajahi dengan akun demo');
            $response = $this->request($browser, 'POST', route('demo.login', 'admin', false));
            $this->assertSame(404, $response['status']);
            $browser->assertGuest();
            $this->evidence($browser);
        });
    }

    #[Group('TS06-13')]
    #[Group('TC06-21')]
    public function test_tc06_21_invalid_persisted_role_denies_an_existing_browser_session(): void
    {
        $this->fixture();
        $employee = $this->fixtureUser('K1');

        $this->browse(function (Browser $browser) use ($employee): void {
            $this->login($browser, 'K1');

            // MySQL menyimpan sentinel ENUM kosong saat nilai role yang tidak sah diabaikan.
            DB::update('UPDATE IGNORE users SET role = ? WHERE id = ?', ['invalid-role', $employee->id]);
            $this->assertSame('', $employee->refresh()->role);

            foreach (['dashboard', 'profile.edit', 'admin.pengguna.index'] as $name) {
                $response = $this->request($browser, 'GET', route($name, [], false));
                $this->assertSame(403, $response['status'], $name);
                $this->assertSame(['message' => 'Akses ditolak.'], $response['json']);
            }

            $response = $this->request($browser, 'PUT', route('profile.update', [], false), [
                'name' => 'Nama yang tidak boleh tersimpan',
                'email' => $employee->email,
                'role' => 'admin',
            ]);
            $this->assertSame(403, $response['status']);
            $browser->visitRoute('dashboard')->waitFor('#access-denied-card')
                ->assertSeeIn('#access-denied-card', 'Role akun Anda tidak dikenali oleh SafeTrack.');
            $this->evidence($browser, 'invalid-role-denied');
        });

        $this->assertDatabaseHas('users', ['id' => $employee->id, 'role' => '', 'name' => $employee->name]);
    }

    private function fixture(): void
    {
        $this->seed(Pbi9EmployeeFixtureSeeder::class);
        foreach (self::PRIMARY_ACCOUNTS as $alias => $attributes) {
            $user = User::where('username', strtolower($alias))->firstOrFail();
            $user->forceFill($attributes)->save();
            $user->employeeRegistry->forceFill(['full_name' => $attributes['name']])->save();
        }
        $hse = User::factory()->create([
            'username' => 'khse', 'email' => 'khse-pbi07@example.test', 'name' => 'Karyawan HSE PBI07',
            'role' => 'employee', 'is_active' => true, 'password' => Pbi9EmployeeFixtureSeeder::PASSWORD,
            'department_id' => DB::table('departments')->where('code', 'HSE')->value('id'),
        ]);
        $hse->employeeRegistry->forceFill(['department_id' => $hse->department_id])->save();
    }

    private function fixtureUser(string $alias): User
    {
        if (isset(self::PRIMARY_ACCOUNTS[$alias])) {
            return User::withTrashed()->where('email', self::PRIMARY_ACCOUNTS[$alias]['email'])->firstOrFail();
        }

        return User::withTrashed()->where('username', strtolower($alias))->firstOrFail();
    }

    private function pendingResolutionFor(HazardReport $report): HazardResolution
    {
        $submitter = $this->fixtureUser('K3');

        return $report->resolutions()->create([
            'submitted_by' => $submitter->id,
            'department_id' => $submitter->department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => 'Penghalang sudah dipindahkan dari jalur pejalan kaki.',
            'status' => HazardResolution::STATUS_PENDING,
            'submitted_at' => now(),
        ]);
    }

    #[TestWith(['K1'])]
    #[TestWith(['H1'])]
    #[Group('TS06-01')]
    public function test_primary_accounts_can_login_using_username(string $alias): void
    {
        $this->fixture();
        $this->browse(function (Browser $browser) use ($alias): void {
            $this->login($browser, $alias, useEmail: false);
            $browser->assertSee($this->fixtureUser($alias)->name);
            $this->evidence($browser, 'login-username');
        });
    }

    private function login(Browser $browser, string $alias, bool $useEmail = true): void
    {
        $user = $this->fixtureUser($alias);
        $browser->visit('/login')->waitFor('#login')->type('login', $useEmail ? $user->email : $user->username);
        $this->pauseForObservation($browser, self::FIELD_PAUSE_MS);
        $browser->type('password', Pbi9EmployeeFixtureSeeder::PASSWORD);
        $this->pauseForObservation($browser, self::SUBMIT_PAUSE_MS);
        $browser->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard')->assertAuthenticatedAs($user);
    }

    private function pauseForObservation(Browser $browser, int $milliseconds = self::READ_PAUSE_MS): void
    {
        if (! config('dusk.headless', false)) {
            $browser->pause($milliseconds);
        }
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['users', 'nik', 'departments', 'area_kerja', 'inspection_questions', 'shift', 'daily_inspection', 'hazard_reports',
            'rewards', 'aturan_konversi_poin', 'audit_logs', 'history_sap', 'pencapaian'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $snapshot;
    }

    /** @param array<int, string> $middleware */
    private function isAdministrative(array $middleware): bool
    {
        return collect($middleware)->contains(fn (string $name): bool => $name === 'admin' || str_starts_with($name, 'role:'));
    }

    /**
     * Request HTTP dari browser yang sedang login, memakai cookie dan CSRF asli.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, json: mixed, error?: string}
     */
    private function request(Browser $browser, string $method, string $url, array $data = [], bool $json = true, array $headers = []): array
    {
        $arguments = json_encode(compact('method', 'url', 'data', 'json', 'headers'), JSON_THROW_ON_ERROR);
        $browser->script(<<<JS
            window.__pbi07Response = null;
            (async () => {
                try {
                    const args = {$arguments};
                    const token = document.querySelector('meta[name="csrf-token"]')?.content
                        || document.querySelector('input[name="_token"]')?.value;
                    const headers = { Accept: args.json ? 'application/json' : 'text/html', ...args.headers };
                    const options = { method: args.method, credentials: 'same-origin', headers };
                    if (!['GET', 'HEAD'].includes(args.method)) {
                        if (!token) throw new Error('CSRF token tidak ditemukan pada halaman browser.');
                        headers['X-CSRF-TOKEN'] = token;
                        headers['Content-Type'] = 'application/json';
                        options.body = JSON.stringify(args.data);
                    }
                    const response = await fetch(args.url, options);
                    const body = await response.text();
                    let json = null;
                    try { json = JSON.parse(body); } catch (_) {}
                    window.__pbi07Response = { status: response.status, body, json };
                } catch (error) {
                    window.__pbi07Response = { status: 0, body: '', json: null, error: String(error) };
                }
            })();
            JS);
        $browser->waitUntil('window.__pbi07Response !== null', 20);
        $response = $browser->script('return window.__pbi07Response;')[0];
        $this->assertArrayNotHasKey('error', $response, $response['error'] ?? '');

        return $response;
    }
}
