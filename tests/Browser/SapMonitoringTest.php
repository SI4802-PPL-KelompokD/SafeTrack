<?php

namespace Tests\Browser;

use App\Models\Department;
use App\Models\SapMonthlySummary;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * PBI-10: Monitoring Pencapaian SAP (UC-24) - browser test.
 *
 * CATATAN:
 * - Dusk menjalankan aplikasi di proses terpisah, jadi travelTo()/Carbon::setTestNow
 *   TIDAK berpengaruh. Data uji memakai bulan berjalan yang sebenarnya.
 * - Factory dan kolom User/Department adalah asumsi. Sesuaikan makeUser().
 * - Jalankan dengan database khusus testing (.env.dusk.local), karena
 *   DatabaseMigrations mereset seluruh isi database.
 */
class SapMonitoringBrowserTest extends DuskTestCase
{
    use DatabaseMigrations;

    private Department $hseDept;

    private Department $nonHseDept;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hseDept = Department::factory()->create(['name' => 'HSE', 'is_hse' => true]);
        $this->nonHseDept = Department::factory()->create(['name' => 'Produksi', 'is_hse' => false]);
    }

    // ── Helper ────────────────────────────────────────────────

    private function makeUser(string $role, ?Department $dept = null, string $name = 'User'): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => $role,
            'department_id' => $dept?->id,
            'is_active' => true,
        ]);
    }

    private function summary(User $user, int $hazard, int $inspection, int $talk, bool $hse, ?string $period = null): void
    {
        SapMonthlySummary::create([
            'user_id' => $user->id,
            'department_id' => $user->department_id,
            'period' => $period ?? now()->startOfMonth()->format('Y-m-01'),
            'is_hse_snapshot' => $hse,
            'hazard_count' => $hazard,
            'inspection_count' => $inspection,
            'safety_talk_count' => $talk,
        ]);
    }

    private function rowCount(Browser $browser, string $tableId): int
    {
        return (int) $browser->script(
            "return document.querySelectorAll('#{$tableId} tbody tr').length;"
        )[0];
    }

    // ── Admin ─────────────────────────────────────────────────

    public function test_admin_melihat_tabel_hse_dan_top3_non_hse(): void
    {
        $admin = $this->makeUser('admin');
        $hse = $this->makeUser('employee', $this->hseDept, 'Hasan HSE');
        $n1 = $this->makeUser('employee', $this->nonHseDept, 'Nina Satu');
        $n2 = $this->makeUser('employee', $this->nonHseDept, 'Nono Dua');
        $n3 = $this->makeUser('employee', $this->nonHseDept, 'Nita Tiga');
        $n4 = $this->makeUser('employee', $this->nonHseDept, 'Nari Empat');

        $this->summary($hse, 2, 1, 1, true);
        $this->summary($n1, 5, 3, 2, false); // 10
        $this->summary($n2, 4, 2, 1, false); // 7
        $this->summary($n3, 3, 1, 1, false); // 5
        $this->summary($n4, 1, 0, 0, false); // 1, di luar Top 3

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)
                ->visit(route('sap.index'))
                ->assertSee('Pencapaian Karyawan HSE')
                ->assertSeeIn('#hseAchievementTable', 'Hasan HSE')
                ->assertSeeIn('#hseAchievementTable', '2 / 4')
                ->assertSeeIn('#hseAchievementTable', '1 / 3')
                ->assertSeeIn('#hseAchievementTable', '50.0%')
                ->assertSeeIn('#top3NonHseTable', 'Nina Satu')
                ->assertSeeIn('#top3NonHseTable', 'Nono Dua')
                ->assertSeeIn('#top3NonHseTable', 'Nita Tiga')
                ->assertDontSeeIn('#top3NonHseTable', 'Nari Empat')
                ->assertSeeIn('#top3NonHseTable tr[data-rank="1"]', 'Nina Satu')
                ->assertSeeIn('#top3NonHseTable tr[data-rank="1"]', '10');

            $this->assertSame(3, $this->rowCount($browser, 'top3NonHseTable'));
        });
    }

    public function test_admin_tidak_melihat_fitur_pbi_23_dan_24(): void
    {
        $admin = $this->makeUser('admin');

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)
                ->visit(route('sap.index'))
                ->assertDontSee('Hitung Ulang')
                ->assertDontSee('Refresh')
                ->assertDontSee('Total Poin SAP')
                ->assertDontSee('Status Konversi');
        });
    }

    public function test_admin_ganti_periode_ke_bulan_tanpa_data(): void
    {
        $admin = $this->makeUser('admin');
        $non = $this->makeUser('employee', $this->nonHseDept, 'Nina Satu');
        $this->summary($non, 3, 1, 1, false); // bulan ini saja

        $lastMonth = now()->subMonthNoOverflow();

        $this->browse(function (Browser $browser) use ($admin, $lastMonth) {
            $browser->loginAs($admin)
                ->visit(route('sap.index'))
                ->assertSeeIn('#top3NonHseTable', 'Nina Satu')
                ->select('#selectMonth', (string) $lastMonth->month)
                ->select('#selectYear', (string) $lastMonth->year)
                ->press('#btnFilterSubmit')
                ->assertSee('Belum ada kontribusi Non-HSE')
                ->assertSee('Belum terdapat data pencapaian HSE')
                ->assertMissing('#top3NonHseTable');
        });
    }

    public function test_admin_pencarian_dan_reset(): void
    {
        $admin = $this->makeUser('admin');
        $a = $this->makeUser('employee', $this->nonHseDept, 'Budi Santoso');
        $b = $this->makeUser('employee', $this->nonHseDept, 'Citra Dewi');
        $this->summary($a, 3, 1, 1, false);
        $this->summary($b, 4, 2, 1, false);

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)
                ->visit(route('sap.index'))
                ->type('#inputSearch', 'Budi')
                ->press('#btnFilterSubmit')
                ->assertSeeIn('#top3NonHseTable', 'Budi Santoso')
                ->assertDontSeeIn('#top3NonHseTable', 'Citra Dewi')
                ->clickLink('Reset')
                ->assertSeeIn('#top3NonHseTable', 'Budi Santoso')
                ->assertSeeIn('#top3NonHseTable', 'Citra Dewi')
                ->assertInputValue('#inputSearch', '');
        });
    }

    public function test_admin_pencarian_tanpa_hasil_menampilkan_pesan_kosong(): void
    {
        $admin = $this->makeUser('admin');
        $a = $this->makeUser('employee', $this->nonHseDept, 'Budi Santoso');
        $this->summary($a, 3, 1, 1, false);

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)
                ->visit(route('sap.index'))
                ->type('#inputSearch', 'zzzzzz')
                ->press('#btnFilterSubmit')
                ->assertSee('Belum ada kontribusi Non-HSE')
                ->assertMissing('#top3NonHseTable');
        });
    }

    public function test_tabel_hse_dipaginasi_15_per_halaman(): void
    {
        $admin = $this->makeUser('admin');

        for ($i = 1; $i <= 16; $i++) {
            $hse = $this->makeUser('employee', $this->hseDept, "HSE {$i}");
            $this->summary($hse, 1, 1, 0, true);
        }

        $this->browse(function (Browser $browser) use ($admin) {
            $browser->loginAs($admin)->visit(route('sap.index'));
            $this->assertSame(15, $this->rowCount($browser, 'hseAchievementTable'));

            $browser->visit(route('sap.index', ['page' => 2]));
            $this->assertSame(1, $this->rowCount($browser, 'hseAchievementTable'));
        });
    }

    // ── Karyawan HSE ──────────────────────────────────────────

    public function test_karyawan_hse_melihat_target_miliknya(): void
    {
        $hse = $this->makeUser('employee', $this->hseDept, 'Hasan HSE');
        $other = $this->makeUser('employee', $this->hseDept, 'Rekan HSE');
        $this->summary($hse, 2, 1, 1, true);
        $this->summary($other, 4, 3, 0, true);

        $this->browse(function (Browser $browser) use ($hse) {
            $browser->loginAs($hse)
                ->visit(route('sap.index'))
                ->assertSee('Target Bulanan HSE')
                ->assertSee('50.0%')
                ->assertSee('33.3%')
                ->assertSee('sisa 2')
                ->assertMissing('#employeeSapEmpty')
                ->assertDontSee('Rekan HSE')
                ->assertMissing('#top3NonHseTable')
                ->assertMissing('#hseAchievementTable');
        });
    }

    public function test_karyawan_hse_melebihi_target_tampil_maksimal_100_persen(): void
    {
        $hse = $this->makeUser('employee', $this->hseDept, 'Hasan HSE');
        $this->summary($hse, 5, 3, 0, true);

        $this->browse(function (Browser $browser) use ($hse) {
            $browser->loginAs($hse)
                ->visit(route('sap.index'))
                ->assertSee('100.0%')
                ->assertSee('sisa 0')
                ->assertDontSee('125.0%');
        });
    }

    public function test_karyawan_hse_tanpa_data_melihat_pesan_belum_ada(): void
    {
        $hse = $this->makeUser('employee', $this->hseDept, 'Hasan HSE');

        $this->browse(function (Browser $browser) use ($hse) {
            $browser->loginAs($hse)
                ->visit(route('sap.index'))
                ->assertPresent('#employeeSapEmpty')
                ->assertSee('Belum terdapat data pencapaian');
        });
    }

    // ── Karyawan Non-HSE ──────────────────────────────────────

    public function test_karyawan_non_hse_melihat_total_kontribusi(): void
    {
        $non = $this->makeUser('employee', $this->nonHseDept, 'Nina Satu');
        $this->summary($non, 5, 3, 2, false);

        $this->browse(function (Browser $browser) use ($non) {
            $browser->loginAs($non)
                ->visit(route('sap.index'))
                ->assertSee('Kontribusi Keselamatan')
                ->assertSee('Total Kontribusi / Bulan')
                ->assertDontSee('sisa')
                ->assertDontSee('%')
                ->assertMissing('#top3NonHseTable')
                ->assertMissing('#hseAchievementTable');
        });
    }

    public function test_karyawan_non_hse_tanpa_kontribusi_menampilkan_nol(): void
    {
        $non = $this->makeUser('employee', $this->nonHseDept, 'Nono Kosong');

        $this->browse(function (Browser $browser) use ($non) {
            $browser->loginAs($non)
                ->visit(route('sap.index'))
                ->assertSee('Total Kontribusi / Bulan')
                ->assertSeeIn('.employee-sap-grid', '0')
                ->assertDontSee('Data pencapaian SAP tidak dapat ditampilkan');
        });
    }

    // ── Akses ─────────────────────────────────────────────────

    public function test_guest_diarahkan_ke_halaman_login(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit(route('sap.index'))
                ->assertPathIs('/login');
        });
    }

    public function test_karyawan_tanpa_departemen_mendapat_403(): void
    {
        $user = $this->makeUser('employee', null, 'Tanpa Dept');

        $this->browse(function (Browser $browser) use ($user) {
            $browser->loginAs($user)
                ->visit(route('sap.index'))
                ->assertSee('403');
        });
    }
}