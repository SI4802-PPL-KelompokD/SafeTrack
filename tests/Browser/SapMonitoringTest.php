<?php

namespace Tests\Browser;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\SapCalculationService;
use Laravel\Dusk\Browser;
use RuntimeException;
use Tests\DuskTestCase;

class SapMonitoringTest extends DuskTestCase
{
    private const PASSWORD = 'DemoOnly!2026';

    private int $adminId;
    private int $opsDeptId;
    private int $hseDeptId;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! is_file(base_path('.env.dusk'))
            || ! app()->environment('testing')
            || config('app.url') !== 'http://127.0.0.1:8019'
            || DB::getDefaultConnection() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'safetrack_dusk'
            || filled(config('database.connections.mysql.url'))
        ) {
            throw new RuntimeException(
                'Tes SAP Browser memerlukan aplikasi Dusk lokal dengan database safetrack_dusk.'
            );
        }

        // Hapus data turunan terlebih dahulu agar foreign key tetap aman.
        if (Schema::hasTable('konversi_poin_sap')) {
            DB::table('konversi_poin_sap')->delete();
        }

        if (Schema::hasTable('sap_log_perhitungan')) {
            DB::table('sap_log_perhitungan')->delete();
        }

        DB::table('history_sap')->delete();
        DB::table('target_safety_talks')->delete();

        $this->adminId = $this->ensureUser(
            'admin',
            'Admin SafeTrack',
            'admin@safetrack.test',
            'super_admin',
            $this->ensureDepartment('ADM', 'Administrasi', false)
        );

        $this->opsDeptId = $this->ensureDepartment(
            'OPS',
            'Operasional',
            false
        );

        $this->hseDeptId = $this->ensureDepartment(
            'HSE',
            'Health Safety Environment',
            true
        );

        $this->ensureUser(
            'karyawan',
            'Karyawan Demo',
            'karyawan@safetrack.test',
            'employee',
            $this->opsDeptId
        );
    }

    private function ensureDepartment(
        string $code,
        string $name,
        bool $isHse
    ): int {
        $id = DB::table('departments')
            ->where('code', $code)
            ->value('id');

        if ($id) {
            DB::table('departments')
                ->where('id', $id)
                ->update([
                    'name' => $name,
                    'is_hse' => $isHse,
                    'updated_at' => now(),
                ]);

            return (int) $id;
        }

        return (int) DB::table('departments')->insertGetId([
            'code' => $code,
            'name' => $name,
            'is_hse' => $isHse,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }


private function ensureUser(
    string $username,
    string $name,
    string $email,
    string $role,
    int $departmentId
): int {
    $id = DB::table('users')
        ->where('username', $username)
        ->value('id');

    $attributes = [
        'name' => $name,
        'email' => $email,
        'role' => $role,
        'department_id' => $departmentId,
        'is_active' => true,
        'updated_at' => now(),
    ];

    if ($id) {
        DB::table('users')
            ->where('id', $id)
            ->update($attributes);

        return (int) $id;
    }

    // Ambil status karyawan tetap dari master data.
    $statusTable = Schema::hasTable('status_karyawan')
        ? 'status_karyawan'
        : 'employment_statuses';

    $nikTable = Schema::hasTable('nik')
        ? 'nik'
        : 'employee_registry';

    $employmentStatusId = DB::table($statusTable)
        ->where('code', 'permanent')
        ->value('id');

    if (! $employmentStatusId) {
        throw new \RuntimeException(
            'Status employment permanent tidak ditemukan.'
        );
    }

    // Buat data registry untuk user test.
    $registryId = DB::table($nikTable)->insertGetId([
        'nik' => 'TEST-SAP-' . strtoupper($username),
        'full_name' => $name,
        'department_id' => $departmentId,
        'employment_status_id' => $employmentStatusId,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (int) DB::table('users')->insertGetId([
        ...$attributes,
        'employee_registry_id' => $registryId,
        'username' => $username,
        'password' => bcrypt(self::PASSWORD),
        'created_at' => now(),
    ]);
}


    private function employee(
        string $username,
        string $name,
        bool $isHse = false
    ): int {
        $departmentId = $isHse
            ? $this->hseDeptId
            : $this->opsDeptId;

        return $this->ensureUser(
            $username,
            $name,
            $username.'@safetrack.test',
            'employee',
            $departmentId
        );
    }

    private function seedSummary(
        int $userId,
        bool $isHse,
        array $counts = [],
        ?Carbon $period = null,
        ?int $totalPoints = null
    ): void {
        $period ??= now()->startOfMonth();

        $hazard = $counts['hazard'] ?? 0;
        $inspection = $counts['inspection'] ?? 0;
        $safetyTalk = $counts['safety_talk'] ?? 0;
        $resolution = $counts['resolution'] ?? 0;

        DB::table('history_sap')->insert([
            'user_id' => $userId,
            'period' => $period->copy()->startOfMonth()->toDateString(),
            'department_id' => $isHse
                ? $this->hseDeptId
                : $this->opsDeptId,
            'is_hse_snapshot' => $isHse,
            'hazard_count' => $hazard,
            'inspection_count' => $inspection,
            'resolution_count' => $resolution,
            'safety_talk_count' => $safetyTalk,
            'total_points' => $totalPoints ?? (
                $hazard + $inspection + $safetyTalk + $resolution
            ),
            'target_met' => false,
            'calculated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedTarget(
        int $userId,
        string $activity,
        int $targetCount,
        ?Carbon $period = null
    ): void {
        $period ??= now()->startOfMonth();

        DB::table('target_safety_talks')->insert([
            'user_id' => $userId,
            'period' => $period->copy()->startOfMonth()->toDateString(),
            'activity' => $activity,
            'target_count' => $targetCount,
            'created_by' => $this->adminId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedHseTargets(
        int $userId,
        ?Carbon $period = null
    ): void {
        $this->seedTarget(
            $userId,
            SapCalculationService::ACTIVITY_HAZARD,
            4,
            $period
        );

        $this->seedTarget(
            $userId,
            SapCalculationService::ACTIVITY_INSPECTION,
            3,
            $period
        );

        $this->seedTarget(
            $userId,
            SapCalculationService::ACTIVITY_SAFETY_TALK,
            1,
            $period
        );
    }

    private function login(
        Browser $browser,
        string $username
    ): Browser {
        $browser->driver->manage()->deleteAllCookies();

        return $browser->visit('/login')
            ->waitFor('#login', 10)
            ->type('login', $username)
            ->type('password', self::PASSWORD)
            ->press('Masuk ke workspace')
            ->waitForLocation('/dashboard', 15);
    }

    private function loginAsAdmin(Browser $browser): Browser
    {
        return $this->login($browser, 'admin');
    }

    private function openAdminPage(Browser $browser): Browser
    {
        return $this->loginAsAdmin($browser)
            ->visit('/sap')
            ->waitFor('.page-title', 10);
    }

    private function openEmployeePage(
        Browser $browser,
        string $username
    ): Browser {
        return $this->login($browser, $username)
            ->visit('/pencapaian-sap');
    }

    // =====================================================
    // NORMAL CASE
    // =====================================================

    // TC-01: Admin membuka halaman monitoring SAP.
    public function test_tc01_admin_can_open_sap_monitoring_page(): void
    {
        $hseId = $this->employee(
            'pbi10_hse_01',
            'HSE Monitoring One',
            true
        );

        $nonHseId = DB::table('users')
            ->where('username', 'karyawan')
            ->value('id');

        $this->seedSummary($hseId, true, [
            'hazard' => 2,
            'inspection' => 1,
        ]);

        $this->seedHseTargets($hseId);

        $this->seedSummary($nonHseId, false, [
            'hazard' => 2,
        ], null, 2);

        $this->browse(function (Browser $browser) {
            $this->openAdminPage($browser);

            $browser->assertSee('Pencapaian SAP Karyawan')
                ->assertPresent('#top3NonHseTable')
                ->assertPresent('#hseAchievementTable')
                ->assertSee('Top 3 Karyawan Non-HSE')
                ->assertSee('Pencapaian HSE')
                ->screenshot('PBI10-TC01-admin-monitoring');
        });
    }

    // TC-02: Data aktual dan target HSE ditampilkan dengan benar.
    public function test_tc02_admin_sees_correct_hse_actual_and_target(): void
    {
        $hseId = $this->employee(
            'pbi10_hse_02',
            'HSE Target Test',
            true
        );

        $this->seedSummary($hseId, true, [
            'hazard' => 2,
            'inspection' => 1,
            'safety_talk' => 0,
        ]);

        $this->seedHseTargets($hseId);

        $this->browse(function (Browser $browser) {
            $this->openAdminPage($browser);

            $browser->assertSeeIn('#hseAchievementTable', 'HSE Target Test')
                ->assertSeeIn('#hseAchievementTable', '2 / 4')
                ->assertSeeIn('#hseAchievementTable', '1 / 3')
                ->assertSeeIn('#hseAchievementTable', '0 / 1')
                ->screenshot('PBI10-TC02-hse-target');
        });
    }

    // TC-03: Top 3 Non-HSE diurutkan berdasarkan kontribusi.
    public function test_tc03_admin_sees_top_three_non_hse_in_correct_order(): void
    {
        $users = [
            [
                'username' => 'pbi10_top_1',
                'name' => 'Top Employee One',
                'count' => 5,
                'points' => 5,
            ],
            [
                'username' => 'pbi10_top_2',
                'name' => 'Top Employee Two',
                'count' => 4,
                'points' => 4,
            ],
            [
                'username' => 'pbi10_top_3',
                'name' => 'Top Employee Three',
                'count' => 3,
                'points' => 3,
            ],
            [
                'username' => 'pbi10_top_4',
                'name' => 'Top Employee Four',
                'count' => 1,
                'points' => 1,
            ],
        ];

        foreach ($users as $user) {
            $id = $this->employee(
                $user['username'],
                $user['name']
            );

            $this->seedSummary($id, false, [
                'hazard' => $user['count'],
            ], null, $user['points']);
        }

        $this->browse(function (Browser $browser) {
            $this->openAdminPage($browser);

            $browser->assertPresent('#top3NonHseTable')
                ->assertSeeIn('#top3NonHseTable', 'Top Employee One')
                ->assertSeeIn('#top3NonHseTable', 'Top Employee Two')
                ->assertSeeIn('#top3NonHseTable', 'Top Employee Three')
                ->assertDontSeeIn('#top3NonHseTable', 'Top Employee Four');

            $tableText = $browser->text('#top3NonHseTable tbody');

            $first = strpos($tableText, 'Top Employee One');
            $second = strpos($tableText, 'Top Employee Two');
            $third = strpos($tableText, 'Top Employee Three');

            $this->assertNotFalse($first);
            $this->assertNotFalse($second);
            $this->assertNotFalse($third);
            $this->assertTrue($first < $second && $second < $third);

            $browser->screenshot('PBI10-TC03-top-three-order');
        });
    }

    // TC-04: Karyawan HSE hanya melihat pencapaian miliknya.
    public function test_tc04_hse_employee_only_sees_own_achievement(): void
    {
        $hseA = $this->employee(
            'pbi10_hse_a',
            'HSE Employee A',
            true
        );

        $hseB = $this->employee(
            'pbi10_hse_b',
            'HSE Employee B',
            true
        );

        $this->seedSummary($hseA, true, [
            'hazard' => 2,
            'inspection' => 1,
        ]);

        $this->seedSummary($hseB, true, [
            'hazard' => 9,
            'inspection' => 8,
        ]);

        $this->seedHseTargets($hseA);
        $this->seedHseTargets($hseB);

        $this->browse(function (Browser $browser) {
            $this->openEmployeePage($browser, 'pbi10_hse_a');

            $browser->assertSee('Target bulanan HSE')
                ->assertSee('2')
                ->assertSee('1')
                ->assertDontSee('HSE Employee B')
                ->screenshot('PBI10-TC04-hse-own-data');
        });
    }

    // TC-05: Karyawan Non-HSE melihat total poin miliknya.
    public function test_tc05_non_hse_employee_sees_own_points(): void
    {
        $employeeId = DB::table('users')
            ->where('username', 'karyawan')
            ->value('id');

        $this->seedSummary(
            $employeeId,
            false,
            ['hazard' => 3, 'inspection' => 2],
            null,
            7
        );

        $this->browse(function (Browser $browser) {
            $this->openEmployeePage($browser, 'karyawan');

            $browser->assertSee('Kontribusi keselamatan')
                ->assertSeeIn('#employeeSapPoints', '7 poin')
                ->screenshot('PBI10-TC05-non-hse-own-points');
        });
    }

    // TC-06: Karyawan Non-HSE tanpa kontribusi melihat 0 poin.
    public function test_tc06_non_hse_employee_without_contribution_sees_zero_points(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openEmployeePage($browser, 'karyawan');

            $browser->assertSee('Kontribusi keselamatan')
                ->assertSeeIn('#employeeSapPoints', '0 poin')
                ->screenshot('PBI10-TC06-zero-points');
        });
    }

    // TC-07: Karyawan dapat mengganti periode pencapaian.
    public function test_tc07_employee_can_change_monitoring_period(): void
    {
        $employeeId = DB::table('users')
            ->where('username', 'karyawan')
            ->value('id');

        $previousMonth = now()->subMonth()->startOfMonth();

        $this->seedSummary(
            $employeeId,
            false,
            ['hazard' => 3],
            $previousMonth,
            12
        );

        $this->browse(function (Browser $browser) use ($previousMonth) {
            $this->openEmployeePage($browser, 'karyawan');

            $browser->select('#selectMonth', (string) $previousMonth->month)
                ->select('#selectYear', (string) $previousMonth->year)
                ->press('Tampilkan')
                ->waitFor('#employeeSapPoints', 10)
                ->assertSeeIn('#employeeSapPoints', '12 poin')
                ->screenshot('PBI10-TC07-change-period');
        });
    }

    // TC-08: Periode default adalah bulan dan tahun berjalan.
    public function test_tc08_employee_sees_current_period_by_default(): void
    {
        $employeeId = DB::table('users')
            ->where('username', 'karyawan')
            ->value('id');

        $this->seedSummary(
            $employeeId,
            false,
            ['hazard' => 2],
            now(),
            7
        );

        $this->browse(function (Browser $browser) {
            $this->openEmployeePage($browser, 'karyawan');

            $browser->assertSelected(
                '#selectMonth',
                (string) now()->month
            )->assertSelected(
                '#selectYear',
                (string) now()->year
            )->assertSeeIn('#employeeSapPoints', '7 poin')
                ->screenshot('PBI10-TC08-default-period');
        });
    }

    // =====================================================
    // EXCEPTION CASE
    // =====================================================

    // TC-09: Guest tidak dapat mengakses halaman SAP.
    public function test_tc09_guest_is_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->driver->manage()->deleteAllCookies();

            $browser->visit('/sap')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->assertSee('Masuk ke workspace');

            $browser->visit('/pencapaian-sap')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->screenshot('PBI10-TC09-guest-redirect');
        });
    }

    // TC-10: Admin melihat pesan ketika target HSE belum tersedia.
    public function test_tc10_admin_sees_message_when_hse_targets_are_missing(): void
    {
        $this->employee(
            'pbi10_hse_no_target',
            'HSE Without Target',
            true
        );

        $this->browse(function (Browser $browser) {
            $this->openAdminPage($browser);

            $browser->assertPresent('#sapTargetsEmpty')
                ->assertSeeIn(
                    '#sapTargetsEmpty',
                    'Belum terdapat data pencapaian untuk periode ini'
                )
                ->screenshot('PBI10-TC10-no-target');
        });
    }

    // TC-11: Karyawan HSE tanpa data pencapaian melihat empty state.
    public function test_tc11_hse_employee_without_achievement_sees_empty_state(): void
    {
        $hseId = $this->employee(
            'pbi10_hse_empty',
            'HSE Empty Employee',
            true
        );

        $this->seedHseTargets($hseId);

        $this->browse(function (Browser $browser) {
            $this->openEmployeePage($browser, 'pbi10_hse_empty');

            $browser->assertPresent('#employeeSapEmpty')
                ->assertSeeIn(
                    '#employeeSapEmpty',
                    'Belum terdapat data pencapaian'
                )
                ->screenshot('PBI10-TC11-hse-empty');
        });
    }

    // TC-12: Non-HSE tidak dapat melihat data karyawan lain melalui user_id.
    public function test_tc12_non_hse_cannot_access_another_employee_data(): void
    {
        $ownId = DB::table('users')
            ->where('username', 'karyawan')
            ->value('id');

        $otherId = $this->employee(
            'pbi10_nonhse_other',
            'Other Non HSE'
        );

        $this->seedSummary(
            $ownId,
            false,
            ['hazard' => 2],
            null,
            7
        );

        $this->seedSummary(
            $otherId,
            false,
            ['hazard' => 9],
            null,
            99
        );

        $this->browse(function (Browser $browser) use ($otherId) {
            $this->openEmployeePage($browser, 'karyawan');

            $browser->visit('/pencapaian-sap?user_id='.$otherId)
                ->assertSeeIn('#employeeSapPoints', '7 poin')
                ->assertDontSee('99 poin')
                ->assertDontSee('Other Non HSE')
                ->screenshot('PBI10-TC12-prevent-user-tampering');
        });
    }

    // TC-13: HSE tidak dapat melihat pencapaian HSE lain melalui user_id.
    public function test_tc13_hse_cannot_access_another_hse_data(): void
    {
        $ownId = $this->employee(
            'pbi10_hse_own',
            'HSE Own Employee',
            true
        );

        $otherId = $this->employee(
            'pbi10_hse_other',
            'HSE Other Employee',
            true
        );

        $this->seedSummary($ownId, true, [
            'hazard' => 2,
            'inspection' => 1,
        ]);

        $this->seedSummary($otherId, true, [
            'hazard' => 9,
            'inspection' => 8,
        ]);

        $this->seedHseTargets($ownId);
        $this->seedHseTargets($otherId);

        $this->browse(function (Browser $browser) use ($otherId) {
            $this->openEmployeePage($browser, 'pbi10_hse_own');

            $browser->visit('/pencapaian-sap?user_id='.$otherId)
                ->assertSee('Target bulanan HSE')
                ->assertSee('2')
                ->assertSee('1')
                ->assertDontSee('HSE Other Employee')
                ->screenshot('PBI10-TC13-prevent-hse-tampering');
        });
    }

    // TC-14: Periode tidak valid tidak menyebabkan server error.
    public function test_tc14_invalid_period_is_rejected_without_server_error(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openEmployeePage($browser, 'karyawan');

            $browser->visit('/pencapaian-sap?month=13&year=2026')
                ->pause(1000)
                ->assertDontSee('Internal Server Error')
                ->assertDontSee('Whoops')
                ->screenshot('PBI10-TC14-invalid-period');
        });
    }

    // TC-15: Kegagalan membaca data SAP ditangani oleh fallback controller.
    public function test_tc15_system_error_displays_monitoring_error_message(): void
    {
        $backupTable = 'history_sap_pbi10_backup';

        if (Schema::hasTable($backupTable)) {
            throw new RuntimeException(
                'Tabel backup pengujian masih ada. Periksa database Dusk terlebih dahulu.'
            );
        }

        DB::statement(
            "RENAME TABLE history_sap TO {$backupTable}"
        );

        try {
            $this->browse(function (Browser $browser) {
                $this->openAdminPage($browser);

                $browser->assertSee(
                    'Data pencapaian SAP tidak dapat ditampilkan. Silakan coba lagi nanti.'
                )->assertDontSee('Karyawan Demo')
                    ->screenshot('PBI10-TC15-system-error');
            });
        } finally {
            DB::statement(
                "RENAME TABLE {$backupTable} TO history_sap"
            );
        }
    }

    // TC-16: Top 3 tetap dapat ditampilkan jika kontributor kurang dari tiga.
    public function test_tc16_top_three_handles_fewer_than_three_contributors(): void
    {
        $employeeId = DB::table('users')
            ->where('username', 'karyawan')
            ->value('id');

        $this->seedSummary(
            $employeeId,
            false,
            ['hazard' => 2],
            null,
            2
        );

        $this->browse(function (Browser $browser) {
            $this->openAdminPage($browser);

            $browser->assertPresent('#top3NonHseTable')
                ->assertSeeIn('#top3NonHseTable', 'Karyawan Demo');

            $rowCount = $browser->script(
                "return document.querySelectorAll('#top3NonHseTable tbody tr').length;"
            )[0];

            $this->assertSame(1, (int) $rowCount);

            $browser->screenshot('PBI10-TC16-fewer-than-three');
        });
    }
}
