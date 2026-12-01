<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\SapMonthlySummary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * PBI-10: Monitoring Pencapaian SAP (UC-24).
 *
 * CATATAN: factory dan kolom User/Department di bawah adalah asumsi.
 * Sesuaikan makeUser() dengan skema aplikasimu (role, is_active, dsb).
 */
class SapMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private string $period = '2026-11-01';

    private Department $hseDept;

    private Department $nonHseDept;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 11, 15));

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

    private function summary(User $user, int $hazard, int $inspection, int $talk, bool $hse): SapMonthlySummary
    {
        return SapMonthlySummary::create([
            'user_id' => $user->id,
            'department_id' => $user->department_id,
            'period' => $this->period,
            'is_hse_snapshot' => $hse,
            'hazard_count' => $hazard,
            'inspection_count' => $inspection,
            'safety_talk_count' => $talk,
        ]);
    }

    // ── A. Akses dan role ────────────────────────────────────

    public function test_guest_diarahkan_ke_login(): void
    {
        $this->get('/sap')->assertRedirect(route('login'));
    }

    public function test_admin_dapat_membuka_halaman(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->get('/sap')
            ->assertOk()
            ->assertViewHas('userIsAdmin', true);
    }

    public function test_karyawan_tanpa_departemen_ditolak(): void
    {
        $user = $this->makeUser('employee', null);

        $this->actingAs($user)->get('/sap')->assertForbidden();
    }

    public function test_karyawan_tidak_bisa_melihat_data_orang_lain(): void
    {
        $a = $this->makeUser('employee', $this->hseDept, 'HSE A');
        $b = $this->makeUser('employee', $this->hseDept, 'HSE B');
        $this->summary($a, 2, 1, 1, true);
        $this->summary($b, 4, 3, 0, true);

        $this->actingAs($a)->get('/sap?user_id='.$b->id)
            ->assertOk()
            ->assertViewHas('employeeSap', fn ($d) => $d['hazard']['actual'] === 2);
    }

    // ── B. Tampilan Admin ────────────────────────────────────

    public function test_admin_melihat_target_dan_pencapaian_hse(): void
    {
        $admin = $this->makeUser('admin');
        $hse = $this->makeUser('employee', $this->hseDept, 'HSE A');
        $this->summary($hse, 2, 1, 1, true);

        $this->actingAs($admin)->get('/sap?month=11&year=2026')
            ->assertOk()
            ->assertViewHas('hseRows', function ($rows) {
                $row = $rows->items()[0];

                return $row['hazard']['actual'] === 2
                    && $row['hazard']['target'] === 4
                    && $row['hazard']['percentage'] === 50.0
                    && $row['hazard']['remaining'] === 2
                    && $row['inspection']['target'] === 3
                    && $row['inspection']['percentage'] === 33.3
                    && $row['safety_talk']['actual'] === 1;
            });
    }

    public function test_persentase_dibatasi_100_dan_sisa_tidak_negatif(): void
    {
        $admin = $this->makeUser('admin');
        $hse = $this->makeUser('employee', $this->hseDept, 'HSE B');
        $this->summary($hse, 5, 3, 0, true);

        $this->actingAs($admin)->get('/sap?month=11&year=2026')
            ->assertViewHas('hseRows', function ($rows) {
                $row = $rows->items()[0];

                return $row['hazard']['percentage'] === 100.0
                    && $row['hazard']['remaining'] === 0;
            });
    }

    public function test_top3_non_hse_urut_berdasarkan_total_kontribusi(): void
    {
        $admin = $this->makeUser('admin');
        $n1 = $this->makeUser('employee', $this->nonHseDept, 'N1');
        $n2 = $this->makeUser('employee', $this->nonHseDept, 'N2');
        $n3 = $this->makeUser('employee', $this->nonHseDept, 'N3');
        $n4 = $this->makeUser('employee', $this->nonHseDept, 'N4');
        $n5 = $this->makeUser('employee', $this->nonHseDept, 'N5');

        $this->summary($n1, 5, 3, 2, false); // 10
        $this->summary($n2, 4, 2, 1, false); // 7
        $this->summary($n3, 3, 1, 1, false); // 5
        $this->summary($n4, 1, 0, 0, false); // 1 (di luar top 3)
        $this->summary($n5, 0, 0, 0, false); // 0 (tidak tampil)

        $this->actingAs($admin)->get('/sap?month=11&year=2026')
            ->assertViewHas('summaries', fn ($s) => $s->pluck('user_id')->all() === [$n1->id, $n2->id, $n3->id]);
    }

    public function test_tabel_hse_dan_top3_tidak_tercampur(): void
    {
        $admin = $this->makeUser('admin');
        $hse = $this->makeUser('employee', $this->hseDept, 'HSE A');
        $non = $this->makeUser('employee', $this->nonHseDept, 'N1');
        $this->summary($hse, 2, 1, 1, true);
        $this->summary($non, 3, 1, 1, false);

        $this->actingAs($admin)->get('/sap?month=11&year=2026')
            ->assertViewHas('summaries', fn ($s) => $s->pluck('user_id')->all() === [$non->id])
            ->assertViewHas('hseRows', fn ($r) => count($r->items()) === 1);
    }

    // ── C. Filter dan pencarian ──────────────────────────────

    public function test_periode_tanpa_data_menampilkan_kosong(): void
    {
        $admin = $this->makeUser('admin');
        $non = $this->makeUser('employee', $this->nonHseDept, 'N1');
        $this->summary($non, 3, 1, 1, false);

        $this->actingAs($admin)->get('/sap?month=10&year=2026')
            ->assertOk()
            ->assertViewHas('summaries', fn ($s) => $s->isEmpty())
            ->assertSee('Belum ada kontribusi Non-HSE');
    }

    public function test_pencarian_berdasarkan_nama(): void
    {
        $admin = $this->makeUser('admin');
        $a = $this->makeUser('employee', $this->nonHseDept, 'Budi Santoso');
        $b = $this->makeUser('employee', $this->nonHseDept, 'Citra Dewi');
        $this->summary($a, 3, 1, 1, false);
        $this->summary($b, 4, 2, 1, false);

        $this->actingAs($admin)->get('/sap?month=11&year=2026&search=Budi')
            ->assertViewHas('summaries', fn ($s) => $s->pluck('user_id')->all() === [$a->id]);
    }

    public function test_parameter_periode_tidak_valid_ditolak(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->get('/sap?month=13&year=2026')
            ->assertSessionHasErrors('month');
        $this->actingAs($admin)->get('/sap?month=11&year=1999')
            ->assertSessionHasErrors('year');
    }

    // ── D. Tampilan karyawan ─────────────────────────────────

    public function test_karyawan_hse_melihat_target_miliknya(): void
    {
        $hse = $this->makeUser('employee', $this->hseDept, 'HSE A');
        $this->summary($hse, 2, 1, 1, true);

        $this->actingAs($hse)->get('/sap?month=11&year=2026')
            ->assertOk()
            ->assertViewHas('userIsHse', true)
            ->assertViewHas('employeeSap', fn ($d) => $d['hazard']['actual'] === 2
                && $d['hazard']['target'] === 4
                && $d['hazard']['percentage'] === 50.0
                && $d['inspection']['remaining'] === 2
                && $d['safety_talk'] === 1
                && $d['has_data'] === true);
    }

    public function test_karyawan_hse_tanpa_data_menampilkan_pesan_belum_ada(): void
    {
        $hse = $this->makeUser('employee', $this->hseDept, 'HSE C');

        $this->actingAs($hse)->get('/sap?month=11&year=2026')
            ->assertOk()
            ->assertViewHas('employeeSap', fn ($d) => $d['has_data'] === false
                && $d['hazard']['actual'] === 0
                && $d['hazard']['target'] === 4)
            ->assertSee('Belum terdapat data pencapaian');
    }

    public function test_karyawan_non_hse_melihat_total_kontribusi(): void
    {
        $non = $this->makeUser('employee', $this->nonHseDept, 'N1');
        $this->summary($non, 5, 3, 2, false);

        $this->actingAs($non)->get('/sap?month=11&year=2026')
            ->assertOk()
            ->assertViewHas('userIsHse', false)
            ->assertViewHas('employeeSap', fn ($d) => $d['total_contribution'] === 10);
    }

    public function test_karyawan_non_hse_tanpa_kontribusi_menampilkan_nol(): void
    {
        $non = $this->makeUser('employee', $this->nonHseDept, 'N6');

        $this->actingAs($non)->get('/sap?month=11&year=2026')
            ->assertOk()
            ->assertViewHas('dataError', false)
            ->assertViewHas('employeeSap', fn ($d) => $d['total_contribution'] === 0);
    }

    // ── E. Error dan batas scope ─────────────────────────────

    public function test_error_data_menampilkan_pesan_dan_tidak_crash(): void
    {
        $admin = $this->makeUser('admin');
        Schema::drop((new SapMonthlySummary)->getTable());

        $this->actingAs($admin)->get('/sap?month=11&year=2026')
            ->assertOk()
            ->assertViewHas('dataError', true)
            ->assertSee('Data pencapaian SAP tidak dapat ditampilkan');
    }

    public function test_fitur_pbi_23_dan_24_tidak_ada(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->get('/sap')
            ->assertDontSee('Hitung Ulang')
            ->assertDontSee('Refresh')
            ->assertDontSee('Total Poin SAP')
            ->assertDontSee('Status Konversi');

        $this->actingAs($admin)->post('/sap/recalculate')->assertNotFound();
    }
}