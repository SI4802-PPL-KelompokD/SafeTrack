<?php

namespace Tests\Feature;

use App\Models\AturanKonversiPoin;
use App\Models\Department;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\SapCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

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

        $this->hseDept = Department::create([
            'code' => 'HSE',
            'name' => 'HSE',
            'is_hse' => true,
        ]);

        $this->nonHseDept = Department::create([
            'code' => 'PROD',
            'name' => 'Produksi',
            'is_hse' => false,
        ]);
    }

    private function makeUser(
        string $role,
        ?Department $dept = null,
        string $name = 'User'
    ): User {
        return User::factory()->create([
            'name' => $name,
            'role' => $role,
            'department_id' => ($dept ?? $this->nonHseDept)->id,
            'is_active' => true,
        ]);
    }

    private function summary(
        User $user,
        int $hazard,
        int $inspection,
        int $talk,
        bool $hse
    ): SapMonthlySummary {
        return SapMonthlySummary::create([
            'user_id' => $user->id,
            'department_id' => $user->department_id,
            'period' => $this->period,
            'is_hse_snapshot' => $hse,
            'hazard_count' => $hazard,
            'inspection_count' => $inspection,
            'safety_talk_count' => $talk,
            'calculated_at' => now(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Akses halaman monitoring
    |--------------------------------------------------------------------------
    */

    public function test_guest_diarahkan_ke_login(): void
    {
        $this->get('/sap')
            ->assertRedirect('/login');
        $this->get('/pencapaian-sap')->assertRedirect('/login');
    }

    public function test_admin_dapat_membuka_halaman(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)
            ->get('/sap')
            ->assertOk()
            ->assertViewIs('sap.index');
    }

    public function test_karyawan_tidak_dapat_membuka_halaman_admin(): void
    {
        $employee = $this->makeUser(
            'employee',
            $this->hseDept
        );

        $this->actingAs($employee)
            ->get('/sap')
            ->assertForbidden();
    }

    public function test_karyawan_tanpa_departemen_ditolak(): void
    {
        $employee = $this->makeUser(
            'employee',
            $this->hseDept
        );

        // department_id dibuat null hanya pada instance model,
        // karena kolom database tidak mengizinkan NULL.
        $employee->department_id = null;

        $this->actingAs($employee)
            ->get('/sap')
            ->assertForbidden();
    }

    /*
    |--------------------------------------------------------------------------
    | Data monitoring HSE dan Non-HSE
    |--------------------------------------------------------------------------
    */

    public function test_admin_dapat_melihat_data_pencapaian_hse(): void
    {
        $admin = $this->makeUser('admin');

        $employee = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan HSE'
        );

        $this->summary(
            $employee,
            2,
            1,
            3,
            true
        );

        $response = $this->actingAs($admin)
            ->get('/sap?month=11&year=2026');

        $response->assertOk()
            ->assertViewIs('sap.index')
            ->assertSee('Karyawan HSE');
    }

    public function test_pencapaian_hse_menggunakan_target_hazard_dan_inspection(): void
    {
        $employee = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan HSE'
        );

        $this->summary(
            $employee,
            2,
            1,
            5,
            true
        );

        $response = $this->actingAs($employee)
            ->get('/pencapaian-sap?month=11&year=2026');

        $response->assertOk()
            ->assertViewIs('sap.mine')
            ->assertViewHas('userIsHse', true)
            ->assertViewHas('employeeSap.hazard.actual', 2)
            ->assertViewHas('employeeSap.inspection.actual', 1);
    }

    public function test_pencapaian_hse_dibatasi_maksimal_100_persen(): void
    {
        $employee = $this->makeUser(
            'employee',
            $this->hseDept
        );

        $this->summary(
            $employee,
            10,
            10,
            5,
            true
        );

        $response = $this->actingAs($employee)
            ->get('/pencapaian-sap?month=11&year=2026');

        $response->assertOk()
            ->assertViewHas('userIsHse', true)
            ->assertViewHas('employeeSap.hazard.percentage', 100.0)
            ->assertViewHas('employeeSap.inspection.percentage', 100.0);
    }

    public function test_top3_non_hse_hanya_menampilkan_tiga_karyawan_teratas(): void
    {
        $admin = $this->makeUser('admin');

        $n1 = $this->makeUser('employee', $this->nonHseDept, 'Non HSE 1');
        $n2 = $this->makeUser('employee', $this->nonHseDept, 'Non HSE 2');
        $n3 = $this->makeUser('employee', $this->nonHseDept, 'Non HSE 3');
        $n4 = $this->makeUser('employee', $this->nonHseDept, 'Non HSE 4');
        $n5 = $this->makeUser('employee', $this->nonHseDept, 'Non HSE 5');

        $this->summary($n1, 5, 3, 2, false)->update(['total_points' => 10]);
        $this->summary($n2, 4, 2, 1, false)->update(['total_points' => 7]);
        $this->summary($n3, 3, 1, 1, false)->update(['total_points' => 5]);
        $this->summary($n4, 0, 0, 0, false)->update(['resolution_count' => 1, 'total_points' => 12]);
        $this->summary($n5, 0, 0, 0, false);

        $response = $this->actingAs($admin)
            ->get('/sap?month=11&year=2026');

        $response->assertOk()
            ->assertSeeInOrder(['Non HSE 4', 'Non HSE 1', 'Non HSE 2'])
            ->assertDontSee('Non HSE 3')
            ->assertDontSee('Non HSE 5');
    }

    public function test_tabel_hse_dan_top3_non_hse_tidak_tercampur(): void
    {
        $admin = $this->makeUser('admin');

        $hse = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan HSE'
        );

        $nonHse = $this->makeUser(
            'employee',
            $this->nonHseDept,
            'Karyawan Non HSE'
        );

        $this->summary($hse, 2, 1, 3, true);
        $this->summary($nonHse, 3, 2, 1, false);

        $response = $this->actingAs($admin)
            ->get('/sap?month=11&year=2026');

        $response->assertOk()
            ->assertSee('Karyawan HSE')
            ->assertSee('Karyawan Non HSE');
    }

    /*
    |--------------------------------------------------------------------------
    | Halaman pencapaian SAP milik karyawan
    |--------------------------------------------------------------------------
    */

    public function test_karyawan_hanya_dapat_melihat_data_sap_miliknya(): void
    {
        $employeeA = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan A'
        );

        $employeeB = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan B'
        );

        $this->summary($employeeA, 2, 1, 3, true);
        $this->summary($employeeB, 8, 7, 6, true);

        $response = $this->actingAs($employeeA)
            ->get('/pencapaian-sap?month=11&year=2026&user_id='.$employeeB->id);

        $response->assertOk()
            ->assertViewIs('sap.mine')
            ->assertViewHas('employeeSap.hazard.actual', 2);
    }

    public function test_karyawan_non_hse_hanya_melihat_poin_miliknya(): void
    {
        $employee = $this->makeUser('employee', $this->nonHseDept);
        $other = $this->makeUser('employee', $this->nonHseDept);
        $this->summary($employee, 2, 3, 4, false)->update(['total_points' => 7]);
        $this->summary($other, 1, 2, 3, false)->update(['total_points' => 88]);

        $this->actingAs($employee)
            ->get(route('sap.mine', ['month' => 11, 'year' => 2026, 'user_id' => $other->id]))
            ->assertOk()
            ->assertViewIs('sap.mine')
            ->assertSee('7 poin')
            ->assertDontSee('88 poin')
            ->assertDontSee('Inspeksi harian / bulan')
            ->assertDontSee('Riwayat pencapaian bulan sebelumnya');
    }

    public function test_karyawan_non_hse_tanpa_kontribusi_melihat_nol_poin(): void
    {
        $this->actingAs($this->makeUser('employee', $this->nonHseDept))
            ->get(route('sap.mine'))
            ->assertOk()
            ->assertSee('0 poin')
            ->assertSee('Belum Capai Ambang');
    }

    public function test_karyawan_non_hse_melihat_rincian_aktivitas_hak_reward_dan_progres_di_pencapaian_sap(): void
    {
        $employee = $this->makeUser('employee', $this->nonHseDept);
        $other = $this->makeUser('employee', $this->nonHseDept);

        $bikeRule = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        $voucherRule = AturanKonversiPoin::factory()->nonHseReward(25, 'Voucher Belanja')->create();

        $summary = $this->summary($employee, 10, 2, 1, false);
        $summary->update(['resolution_count' => 0, 'total_points' => 13, 'reward_eligible' => true]);
        KonversiPoinSap::create([
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $bikeRule->id,
            'poin_saat_konversi' => 13,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Sepeda',
            'dikonversi_at' => now(),
        ]);

        $otherSummary = $this->summary($other, 20, 5, 0, false);
        $otherSummary->update(['total_points' => 88, 'reward_eligible' => true]);
        KonversiPoinSap::create([
            'rekap_sap_id' => $otherSummary->id,
            'aturan_konversi_id' => $voucherRule->id,
            'poin_saat_konversi' => 88,
            'ambang_saat_konversi' => 25,
            'keterangan' => 'Motor Mini',
            'dikonversi_at' => now(),
        ]);

        $this->actingAs($employee)
            ->get(route('sap.mine', ['month' => 11, 'year' => 2026]))
            ->assertOk()
            ->assertViewIs('sap.mine')
            ->assertSee('13 poin')
            ->assertSee('Hak Reward K3')
            ->assertSee('Sepeda (10 pts)')
            ->assertSee('Menuju: Voucher Belanja')
            ->assertSee('13 / 25 poin')
            ->assertSee('Laporan Bahaya')
            ->assertSee('Inspeksi Harian')
            ->assertSee('Safety Talk')
            ->assertSee('Resolusi Temuan')
            ->assertDontSee('Motor Mini')
            ->assertDontSee('88 poin');
    }

    public function test_karyawan_tanpa_data_pencapaian_tetap_dapat_membuka_halaman(): void
    {
        $employee = $this->makeUser(
            'employee',
            $this->hseDept
        );

        $this->actingAs($employee)
            ->get('/pencapaian-sap?month=11&year=2026')
            ->assertOk()
            ->assertViewIs('sap.mine')
            ->assertSee('Belum terdapat data pencapaian');
    }

    /*
    |--------------------------------------------------------------------------
    | Filter periode dan pencarian
    |--------------------------------------------------------------------------
    */

    public function test_filter_bulan_menampilkan_data_periode_yang_dipilih(): void
    {
        $admin = $this->makeUser('admin');

        $november = $this->makeUser(
            'employee',
            $this->hseDept,
            'Data November'
        );

        $desember = $this->makeUser(
            'employee',
            $this->hseDept,
            'Data Desember'
        );

        $this->summary($november, 2, 1, 0, true);

        SapMonthlySummary::create([
            'user_id' => $desember->id,
            'department_id' => $desember->department_id,
            'period' => '2026-12-01',
            'is_hse_snapshot' => true,
            'hazard_count' => 3,
            'inspection_count' => 2,
            'safety_talk_count' => 0,
            'calculated_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->get('/sap?month=11&year=2026');

        $response->assertOk()
            ->assertSee('Data November')
            ->assertViewHas('hseRows', fn ($rows) => $rows->getCollection()->firstWhere('name', 'Data Desember')['hazard']['actual'] === null);
    }

    public function test_filter_tahun_menampilkan_data_tahun_yang_dipilih(): void
    {
        $admin = $this->makeUser('admin');

        $data2026 = $this->makeUser(
            'employee',
            $this->hseDept,
            'Data Tahun 2026'
        );

        $data2025 = $this->makeUser(
            'employee',
            $this->hseDept,
            'Data Tahun 2025'
        );

        $this->summary($data2026, 2, 1, 0, true);

        SapMonthlySummary::create([
            'user_id' => $data2025->id,
            'department_id' => $data2025->department_id,
            'period' => '2025-11-01',
            'is_hse_snapshot' => true,
            'hazard_count' => 3,
            'inspection_count' => 2,
            'safety_talk_count' => 0,
            'calculated_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->get('/sap?month=11&year=2026');

        $response->assertOk()
            ->assertSee('Data Tahun 2026')
            ->assertViewHas('hseRows', fn ($rows) => $rows->getCollection()->firstWhere('name', 'Data Tahun 2025')['hazard']['actual'] === null);
    }

    public function test_pencarian_karyawan_dapat_digunakan(): void
    {
        $admin = $this->makeUser('admin');

        $target = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan Dicari'
        );

        $other = $this->makeUser(
            'employee',
            $this->hseDept,
            'Karyawan Lain'
        );

        $this->summary($target, 2, 1, 0, true);
        $this->summary($other, 3, 2, 0, true);

        $response = $this->actingAs($admin)
            ->get('/sap?month=11&year=2026&search=Karyawan%20Dicari');

        $response->assertOk()
            ->assertSee('Karyawan Dicari')
            ->assertDontSee('Karyawan Lain');
    }

    public function test_persentase_tiga_indikator_sama_untuk_admin_dan_karyawan_hse(): void
    {
        $employee = $this->makeUser('employee', $this->hseDept, 'Karyawan HSE A');
        $admin = $this->makeUser('admin', $this->hseDept, 'Admin HSE');
        $this->summary($employee, 2, 1, 0, true);
        $this->summary($admin, 4, 3, 1, true);
        foreach ([
            SapCalculationService::ACTIVITY_HAZARD => 4,
            SapCalculationService::ACTIVITY_INSPECTION => 3,
            SapCalculationService::ACTIVITY_SAFETY_TALK => 1,
        ] as $activity => $target) {
            SapTarget::create([
                'user_id' => $employee->id,
                'created_by' => $admin->id,
                'period' => $this->period,
                'activity' => $activity,
                'target_count' => $target,
            ]);
        }

        $this->actingAs($admin)->get(route('sap.index'))->assertOk()
            ->assertSeeInOrder(['2 / 4', '1 / 3', '0 / 1', '27,78%'])
            ->assertDontSee('data-hse-name="Admin HSE"', false);
        $this->actingAs($employee)->get(route('sap.mine'))->assertOk()
            ->assertSeeInOrder(['2 / 4', '1 / 3', '0 / 1', '27,78%']);
    }

    public function test_hse_nol_realisasi_berbeda_dari_data_kosong_dan_target_nol_dilewati(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeUser('employee', $this->hseDept);
        $summary = $this->summary($employee, 0, 0, 0, true);
        SapTarget::create([
            'user_id' => $employee->id,
            'created_by' => $admin->id,
            'period' => $this->period,
            'activity' => SapCalculationService::ACTIVITY_SAFETY_TALK,
            'target_count' => 0,
        ]);

        $this->actingAs($employee)->get(route('sap.mine'))->assertOk()
            ->assertSee('0,00%')->assertDontSee('Belum terdapat data pencapaian')
            ->assertViewHas('employeeSap.safety_talk.percentage', null);

        $summary->update(['hazard_count' => 8, 'inspection_count' => 0]);
        $this->get(route('sap.mine'))->assertViewHas('employeeSap.percentage', 100.0);
        $summary->update(['hazard_count' => 12]);
        $this->get(route('sap.mine'))->assertViewHas('employeeSap.percentage', 100.0);
    }

    public function test_admin_melihat_pesan_kosong_saat_target_belum_ada(): void
    {
        $employee = $this->makeUser('employee', $this->hseDept);
        $this->summary($employee, 1, 0, 0, true);

        $this->actingAs($this->makeUser('admin'))->get(route('sap.index'))->assertOk()
            ->assertSee('Belum terdapat data pencapaian');
    }

    public function test_periode_default_dan_filter_mengikuti_rekap_pribadi(): void
    {
        $employee = $this->makeUser('employee', $this->nonHseDept);
        $summary = $this->summary($employee, 1, 0, 0, false);
        $summary->update(['total_points' => 7]);
        $previous = $summary->replicate();
        $previous->fill(['period' => '2026-10-01', 'total_points' => 9])->save();

        $this->actingAs($employee)->get(route('sap.mine'))->assertOk()
            ->assertSee('7 poin')->assertDontSee('9 poin');
        $this->get(route('sap.mine', ['month' => 10, 'year' => 2026]))->assertOk()
            ->assertSee('9 poin')->assertDontSee('7 poin');
        $this->getJson(route('sap.mine', ['month' => 13, 'year' => 'abc']))
            ->assertUnprocessable()->assertJsonValidationErrors(['month', 'year']);

        $this->actingAs($this->makeUser('admin'))->getJson(route('sap.index', ['month' => 13]))
            ->assertUnprocessable()->assertJsonValidationErrors('month');
    }

    public function test_gagal_memuat_rekap_tidak_menampilkan_data_parsial(): void
    {
        $admin = $this->makeUser('admin');
        $employee = $this->makeUser('employee', $this->nonHseDept);
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with(strtolower($query), 'select') && str_contains($query, 'history_sap')) {
                throw new RuntimeException('Simulasi query rekap gagal');
            }
        });

        $this->actingAs($admin)->get(route('sap.index'))->assertOk()
            ->assertSee('Data pencapaian SAP tidak dapat ditampilkan.')
            ->assertDontSee('statTotalPoints')->assertDontSee('Simulasi query rekap gagal');
        $this->actingAs($employee)->get(route('sap.mine'))->assertOk()
            ->assertSee('Data pencapaian SAP tidak dapat ditampilkan.')
            ->assertDontSee('0 poin')->assertDontSee('Simulasi query rekap gagal');
    }
}
