<?php

namespace Tests\Browser;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class KonversiPoinSapTest extends DuskTestCase
{
    private const STEP_PAUSE_MS = 1000;

    private const READ_PAUSE_MS = 2000;

    private const SECTION_PAUSE_MS = 2500;

    protected function setUp(): void
    {
        parent::setUp();

        // Bersihkan seluruh data uji SAP, aktivitas sumber poin, & konversi sebelum tiap skenario
        DB::table('konversi_poin_sap')->delete();
        DB::table('aturan_konversi_poin')->delete();
        DB::table('sap_log_perhitungan')->delete();
        DB::table('pencapaian')->delete();
        DB::table('history_sap')->delete();
        DB::table('target_safety_talks')->delete();
        DB::table('penyelesaian')->delete();
        DB::table('daily_inspection')->delete();
        DB::table('safety_talk_attendees')->delete();
        DB::table('safety_talk_reads')->delete();
        DB::table('safety_talk')->delete();
        DB::table('hazard_reports')->delete();

        $this->ensureDefaultPointRule();
    }

    private function ensureDefaultPointRule(): void
    {
        DB::table('sap_point_rules')->updateOrInsert(
            ['activity' => 'hazard_verified', 'effective_from' => '2020-01-01'],
            ['points' => 1, 'effective_until' => null, 'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function seedHazardReportsForUser(int $userId, int $departmentId, int $count, string $prefixTitle = 'Hazard PBI-24'): void
    {
        $now = Carbon::now();
        $categoryId = DB::table('kategori_temuan')->value('id')
            ?? DB::table('kategori_temuan')->insertGetId([
                'code' => 'GEN',
                'name' => 'Umum',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        $areaId = DB::table('area_kerja')->value('id')
            ?? DB::table('area_kerja')->insertGetId([
                'name' => 'Area Produksi',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        for ($i = 1; $i <= $count; $i++) {
            DB::table('hazard_reports')->insert([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $userId,
                'reporter_department_id' => $departmentId,
                'category_id' => $categoryId,
                'work_area_id' => $areaId,
                'title' => "{$prefixTitle} #{$i}",
                'location' => 'Area Uji',
                'description' => "Deskripsi hazard uji #{$i}",
                'risk_level' => 'low',
                'status' => 'open',
                'verified_at' => $now,
                'reported_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function seedHseActivityTargets(int $userId, int $adminId): void
    {
        $period = Carbon::now()->startOfMonth()->format('Y-m-01');
        foreach (['hazard_verified' => 2, 'inspection_reviewed' => 1, 'safety_talk_published' => 1] as $activity => $targetCount) {
            DB::table('target_safety_talks')->updateOrInsert(
                ['user_id' => $userId, 'period' => $period, 'activity' => $activity],
                ['target_count' => $targetCount, 'created_by' => $adminId, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    private function loginAs(Browser $browser, string $username): Browser
    {
        $browser->driver->manage()->deleteAllCookies();

        return $browser->visit('/login')
            ->waitFor('#login', 10)
            ->pause(self::STEP_PAUSE_MS)
            ->clear('login')->pause(300)
            ->type('login', $username)->pause(500)
            ->clear('password')->pause(300)
            ->type('password', 'DemoOnly!2026')->pause(500)
            ->press('Masuk ke workspace')
            ->waitForLocation('/dashboard', 15)
            ->pause(self::READ_PAUSE_MS);
    }

    // ──────────────────────────────────────────────────────
    // TC-13a: Status konversi Non-HSE (multi-reward) tampil pada rekap SAP & dashboard karyawan
    // ──────────────────────────────────────────────────────
    public function test_tc13a_non_hse_conversion_rewards_display_on_sap_and_employee_dashboard(): void
    {
        $karyawan = DB::table('users')->where('username', 'karyawan')->first();
        $this->assertNotNull($karyawan);

        // Siapkan 2 hazard valid (2 poin) & 2 aturan reward Non-HSE aktif
        $this->seedHazardReportsForUser($karyawan->id, $karyawan->department_id, 2, 'Hazard Non-HSE');

        DB::table('aturan_konversi_poin')->insert([
            [
                'kategori' => 'NON_HSE',
                'ambang_poin' => 1,
                'nama_reward' => 'Sepeda',
                'aktif' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'kategori' => 'NON_HSE',
                'ambang_poin' => 2,
                'nama_reward' => 'Reward Lanjutan Helm',
                'aktif' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->browse(function (Browser $browser): void {
            // Admin memicu hitung ulang agar konversi otomatis tercatat
            $this->loginAs($browser, 'admin')
                ->visit('/sap')
                ->waitFor('#btnRecalculateSap', 10)
                ->pause(self::STEP_PAUSE_MS)
                ->press('#btnRecalculateSap')
                ->pause(800)
                ->waitForDialog()
                ->acceptDialog()
                ->waitForText('Rekap pencapaian SAP berhasil diperbarui', 15)
                ->pause(self::READ_PAUSE_MS);

            // Kedua reward tampil di Top 3 Non-HSE dan tabel Hasil Konversi Poin SAP
            $browser->assertSee('Karyawan Demo')
                ->assertSee('Sepeda')
                ->assertSee('Reward Lanjutan Helm')
                ->assertPresent('#sapConversionTable')
                ->assertSeeIn('#sapConversionTable', 'Sepeda')
                ->assertSeeIn('#sapConversionTable', 'Reward Lanjutan Helm')
                ->pause(self::SECTION_PAUSE_MS)
                ->screenshot('PBI24-TC13a-admin-sap-non-hse-rewards');

            // Karyawan Non-HSE melihat reward miliknya pada halaman Dashboard tanpa tautan Admin /sap di sidebar & tanpa emoji
            $this->loginAs($browser, 'karyawan')
                ->assertSee('Hak Reward K3')
                ->assertSee('Sepeda (1 pts)')
                ->assertSee('Reward Lanjutan Helm (2 pts)')
                ->assertDontSee('🎁')
                ->assertDontSee('Khusus admin')
                ->assertDontSee('Aturan Konversi Poin dan Reward')
                ->assertMissing('#dashboardSidebar a[href="'.route('sap.index').'"]')
                ->assertPresent('#dashboardSidebar a[href="'.route('sap.mine').'"]')
                ->pause(self::SECTION_PAUSE_MS)
                ->screenshot('PBI24-TC13a-employee-dashboard-rewards');
        });
    }

    // ──────────────────────────────────────────────────────
    // TC-13b: Status konversi HSE (target bulanan terpenuhi) tampil pada rekap SAP & dashboard HSE
    // ──────────────────────────────────────────────────────
    public function test_tc13b_hse_conversion_target_displays_on_sap_and_hse_dashboard(): void
    {
        $admin = DB::table('users')->where('username', 'admin')->first();
        $hseUser = DB::table('users')->where('username', 'hse')->first();
        $this->assertNotNull($admin);
        $this->assertNotNull($hseUser);

        $this->seedHazardReportsForUser($hseUser->id, $hseUser->department_id, 2, 'Hazard HSE');
        $this->seedHseActivityTargets($hseUser->id, $admin->id);

        DB::table('aturan_konversi_poin')->insert([
            'kategori' => 'HSE',
            'ambang_poin' => 2,
            'nama_reward' => null,
            'aktif' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->browse(function (Browser $browser): void {
            $this->loginAs($browser, 'admin')
                ->visit('/sap')
                ->waitFor('#btnRecalculateSap', 10)
                ->pause(self::STEP_PAUSE_MS)
                ->press('#btnRecalculateSap')
                ->pause(800)
                ->waitForDialog()
                ->acceptDialog()
                ->waitForText('Rekap pencapaian SAP berhasil diperbarui', 15)
                ->pause(self::READ_PAUSE_MS);

            // Tabel Pencapaian HSE dan tabel Konversi menampilkan status target bulanan terpenuhi
            $browser->assertPresent('#hseAchievementTable')
                ->assertSeeIn('#hseAchievementTable', 'Petugas HSE')
                ->assertSeeIn('#hseAchievementTable', 'Target bulanan terpenuhi')
                ->assertPresent('#sapConversionTable')
                ->assertSeeIn('#sapConversionTable', 'Petugas HSE')
                ->assertSeeIn('#sapConversionTable', 'Target bulanan terpenuhi')
                ->pause(self::SECTION_PAUSE_MS)
                ->screenshot('PBI24-TC13b-admin-sap-hse-target');

            // Karyawan HSE melihat target terpenuhi di Dashboard
            $this->loginAs($browser, 'hse')
                ->assertSee('Target K3 (HSE)')
                ->assertSee('Target bulanan terpenuhi')
                ->pause(self::SECTION_PAUSE_MS)
                ->screenshot('PBI24-TC13b-hse-dashboard-target');
        });
    }

    // ──────────────────────────────────────────────────────
    // TC-13c (A5/TC-06 UI): Poin turun di bawah ambang mencabut konversi di UI
    // ──────────────────────────────────────────────────────
    public function test_tc13c_revoked_conversion_updates_ui_when_points_drop_below_threshold(): void
    {
        $karyawan = DB::table('users')->where('username', 'karyawan')->first();
        $this->assertNotNull($karyawan);

        $this->seedHazardReportsForUser($karyawan->id, $karyawan->department_id, 2, 'Hazard Turun');

        DB::table('aturan_konversi_poin')->insert([
            'kategori' => 'NON_HSE',
            'ambang_poin' => 2,
            'nama_reward' => 'Sepeda',
            'aktif' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->browse(function (Browser $browser) use ($karyawan): void {
            // Tahap 1: poin = 2 -> reward Sepeda tampil
            $this->loginAs($browser, 'admin')
                ->visit('/sap')
                ->waitFor('#btnRecalculateSap', 10)
                ->press('#btnRecalculateSap')
                ->pause(800)
                ->waitForDialog()
                ->acceptDialog()
                ->waitForText('Rekap pencapaian SAP berhasil diperbarui', 15)
                ->assertSeeIn('#sapConversionTable', 'Sepeda')
                ->pause(self::STEP_PAUSE_MS);

            // Tahap 2: void 1 entry pada ledger pencapaian sehingga poin valid menjadi 1 (< ambang 2)
            $entryToVoid = DB::table('pencapaian')
                ->where('user_id', $karyawan->id)
                ->orderByDesc('id')
                ->first();
            $this->assertNotNull($entryToVoid);

            DB::table('pencapaian')
                ->where('id', $entryToVoid->id)
                ->update(['is_void' => true, 'void_reason' => 'Simulasi koreksi poin TC-06']);

            // Hitung ulang kembali via tombol GUI
            $browser->press('#btnRecalculateSap')
                ->pause(800)
                ->waitForDialog()
                ->acceptDialog()
                ->waitForText('Rekap pencapaian SAP berhasil diperbarui', 15)
                ->pause(self::READ_PAUSE_MS);

            // Status Sepeda dicabut dari UI dan berubah menjadi Belum Mencapai Ambang
            $browser->assertSee('Belum Mencapai Ambang')
                ->assertPresent('#sapConversionsEmpty')
                ->assertSee('Belum ada hasil konversi poin SAP pada periode ini')
                ->pause(self::SECTION_PAUSE_MS)
                ->screenshot('PBI24-TC13c-revoked-after-recalculate');
        });
    }

    // ──────────────────────────────────────────────────────
    // TC-14: Pembatasan akses guest & lintas karyawan
    // ──────────────────────────────────────────────────────
    public function test_tc14_guest_redirected_and_employee_isolated_to_own_conversion(): void
    {
        $karyawan = DB::table('users')->where('username', 'karyawan')->first();
        $hseUser = DB::table('users')->where('username', 'hse')->first();
        $this->assertNotNull($karyawan);
        $this->assertNotNull($hseUser);

        $this->seedHazardReportsForUser($karyawan->id, $karyawan->department_id, 1, 'Hazard Isolasi');
        $this->seedHazardReportsForUser($hseUser->id, $hseUser->department_id, 1, 'Hazard HSE Isolasi');

        DB::table('aturan_konversi_poin')->insert([
            [
                'kategori' => 'NON_HSE',
                'ambang_poin' => 1,
                'nama_reward' => 'Sepeda Pribadi',
                'aktif' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'kategori' => 'HSE',
                'ambang_poin' => 1,
                'nama_reward' => null,
                'aktif' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->browse(function (Browser $browser): void {
            // Hitung poin & konversi lewat Admin
            $this->loginAs($browser, 'admin')
                ->visit('/sap')
                ->waitFor('#btnRecalculateSap', 10)
                ->press('#btnRecalculateSap')
                ->pause(800)
                ->waitForDialog()
                ->acceptDialog()
                ->waitForText('Rekap pencapaian SAP berhasil diperbarui', 15)
                ->pause(self::STEP_PAUSE_MS);

            // Logout dengan clear cookies -> guest akses /sap dan /dashboard diredirect ke /login
            $browser->driver->manage()->deleteAllCookies();
            $browser->visit('/sap')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->pause(self::STEP_PAUSE_MS);

            // Karyawan Non-HSE hanya melihat miliknya di /dashboard tanpa tautan Admin /sap di sidebar, dan ditolak saat membuka /sap
            $this->loginAs($browser, 'karyawan')
                ->assertSee('Sepeda Pribadi')
                ->assertDontSee('Target bulanan terpenuhi')
                ->assertDontSee('Aturan Konversi Poin dan Reward')
                ->assertMissing('#dashboardSidebar a[href="'.route('sap.index').'"]')
                ->assertPresent('#dashboardSidebar a[href="'.route('sap.mine').'"]')
                ->assertDontSee('Khusus admin')
                ->pause(self::STEP_PAUSE_MS)
                ->visit('/sap')
                ->pause(self::READ_PAUSE_MS)
                ->assertDontSee('Pencapaian SAP Karyawan')
                ->pause(self::SECTION_PAUSE_MS)
                ->screenshot('PBI24-TC14-access-control-karyawan');
        });
    }
}
