<?php

namespace Tests\Feature;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\SafetyTalk;
use App\Models\SapMonthlySummary;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\DataExportService;
use App\Services\XlsxWorkbookWriter;
use Carbon\Carbon;
use Database\Seeders\DemoSeeder;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class DataExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $employeeUser;
    protected Department $opsDept;
    protected Department $hseDept;
    protected HazardCategory $category;
    protected WorkArea $workArea;
    protected Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoSeeder::class);

        $this->adminUser = User::where('username', 'admin')->firstOrFail();
        $this->employeeUser = User::where('username', 'karyawan')->firstOrFail();
        $this->opsDept = Department::where('code', 'OPS')->firstOrFail();
        $this->hseDept = Department::where('code', 'HSE')->firstOrFail();
        $this->category = HazardCategory::first() ?? HazardCategory::create([
            'code' => 'GEN',
            'name' => 'Umum',
            'is_active' => true,
        ]);
        $this->workArea = WorkArea::firstOrFail();
        $this->shift = Shift::firstOrFail();
    }

    /**
     * Helper: Membaca isi teks worksheet sheet1.xml dari BinaryFileResponse (.xlsx).
     */
    private function extractXlsxXml($response): string
    {
        $file = $response->baseResponse->getFile();
        $path = $file->getPathname();

        $zip = new ZipArchive();
        $opened = $zip->open($path);
        $this->assertTrue($opened === true, 'File unduhan harus berupa arsip .xlsx (ZIP) yang valid.');

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $this->assertIsString($sheetXml);

        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($sheetXml), 'Worksheet XML harus well-formed.');

        return $sheetXml;
    }

    /**
     * TC-01: Admin dapat membuka halaman Ekspor Laporan dengan 5 jenis data & filter lengkap.
     */
    public function test_case_01_admin_can_view_export_page(): void
    {
        $response = $this->actingAs($this->adminUser)->get(route('admin.exports.index'));

        $response->assertOk()
            ->assertSee('Ekspor laporan')
            ->assertSee('Siapkan laporan Anda')
            ->assertSee('Hazard Report')
            ->assertSee('Daily Inspection')
            ->assertSee('Safety Talk')
            ->assertSee('Data Karyawan')
            ->assertSee('Data SAP')
            ->assertSee('Unduh Excel');
    }

    /**
     * TC-02: Ekspor Hazard Report ke .xlsx sesuai filter periode, departemen, dan status.
     */
    public function test_case_02_export_hazard_reports_xlsx(): void
    {
        $now = Carbon::now();

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeUser->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Temuan OPS Open Cocok Filter',
            'location' => 'Gudang OPS',
            'description' => 'Harus ikut terekspor.',
            'risk_level' => 'high',
            'status' => HazardReport::STATUS_OPEN,
            'reported_at' => $now,
        ]);

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->adminUser->id,
            'reporter_department_id' => $this->hseDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Temuan HSE Closed Tidak Cocok',
            'location' => 'Kantor HSE',
            'description' => 'Tidak boleh ikut terekspor.',
            'risk_level' => 'low',
            'status' => HazardReport::STATUS_CLOSED,
            'reported_at' => $now,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_HAZARD_REPORTS,
            'start_date' => $now->copy()->subDay()->toDateString(),
            'end_date' => $now->copy()->addDay()->toDateString(),
            'department_id' => $this->opsDept->id,
            'status' => HazardReport::STATUS_OPEN,
        ]);

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('content-disposition'));

        $xml = $this->extractXlsxXml($response);
        $this->assertStringContainsString('Temuan OPS Open Cocok Filter', $xml);
        $this->assertStringNotContainsString('Temuan HSE Closed Tidak Cocok', $xml);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->adminUser->id,
            'action' => 'export_excel',
        ]);
    }

    /**
     * TC-03: Ekspor Daily Inspection ke .xlsx sesuai filter periode, departemen, dan status.
     */
    public function test_case_03_export_daily_inspections_xlsx(): void
    {
        $now = Carbon::now();

        DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $this->employeeUser->id,
            'department_id' => $this->opsDept->id,
            'work_area_id' => $this->workArea->id,
            'shift_id' => $this->shift->id,
            'inspection_date' => $now->toDateString(),
            'status' => 'reviewed',
            'notes' => 'Catatan Inspeksi Reviewed OPS',
        ]);

        DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $this->adminUser->id,
            'department_id' => $this->hseDept->id,
            'work_area_id' => $this->workArea->id,
            'shift_id' => $this->shift->id,
            'inspection_date' => $now->toDateString(),
            'status' => 'submitted',
            'notes' => 'Catatan Inspeksi HSE Tidak Masuk',
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_DAILY_INSPECTIONS,
            'start_date' => $now->toDateString(),
            'end_date' => $now->toDateString(),
            'department_id' => $this->opsDept->id,
            'status' => 'reviewed',
        ]);

        $response->assertOk();
        $xml = $this->extractXlsxXml($response);
        $this->assertStringContainsString('Catatan Inspeksi Reviewed OPS', $xml);
        $this->assertStringNotContainsString('Catatan Inspeksi HSE Tidak Masuk', $xml);
    }

    /**
     * TC-04: Ekspor Safety Talk ke .xlsx sesuai filter periode, departemen, dan status.
     */
    public function test_case_04_export_safety_talks_xlsx(): void
    {
        $now = Carbon::now();

        SafetyTalk::create([
            'client_request_id' => (string) Str::uuid(),
            'created_by' => $this->adminUser->id,
            'department_id' => $this->hseDept->id,
            'topic' => 'Briefing Prosedur LOTO Wajib',
            'content' => 'Materi LOTO.',
            'status' => 'published',
            'held_at' => $now,
            'published_at' => $now,
        ]);

        SafetyTalk::create([
            'client_request_id' => (string) Str::uuid(),
            'created_by' => $this->adminUser->id,
            'department_id' => $this->opsDept->id,
            'topic' => 'Draft Materi Internal OPS',
            'content' => 'Draft.',
            'status' => 'draft',
            'held_at' => $now,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_SAFETY_TALKS,
            'start_date' => $now->copy()->subDay()->toDateString(),
            'end_date' => $now->copy()->addDay()->toDateString(),
            'department_id' => $this->hseDept->id,
            'status' => 'published',
        ]);

        $response->assertOk();
        $xml = $this->extractXlsxXml($response);
        $this->assertStringContainsString('Briefing Prosedur LOTO Wajib', $xml);
        $this->assertStringNotContainsString('Draft Materi Internal OPS', $xml);
    }

    /**
     * TC-05: Ekspor Data Karyawan ke .xlsx sesuai filter departemen dan status aktif.
     */
    public function test_case_05_export_employees_xlsx(): void
    {
        $inactiveUser = User::factory()->create([
            'name' => 'Karyawan Nonaktif OPS',
            'username' => 'nonaktif_ops_exp',
            'email' => 'nonaktif@safetrack.test',
            'department_id' => $this->opsDept->id,
            'role' => 'employee',
            'is_active' => false,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_EMPLOYEES,
            'department_id' => $this->opsDept->id,
            'status' => 'active',
        ]);

        $response->assertOk();
        $xml = $this->extractXlsxXml($response);
        $this->assertStringContainsString($this->employeeUser->name, $xml);
        $this->assertStringNotContainsString($inactiveUser->name, $xml);
    }

    /**
     * TC-06: Ekspor Data SAP ke .xlsx sesuai filter periode, departemen, dan status target.
     */
    public function test_case_06_export_sap_summaries_xlsx(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        SapMonthlySummary::updateOrCreate(
            ['user_id' => $this->employeeUser->id, 'period' => $periodDate],
            [
                'department_id' => $this->opsDept->id,
                'is_hse_snapshot' => false,
                'hazard_count' => 3,
                'inspection_count' => 2,
                'safety_talk_count' => 2,
                'resolution_count' => 1,
                'total_points' => 55,
                'target_met' => null,
                'reward_eligible' => true,
                'calculated_at' => $now,
            ]
        );

        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_SAP_SUMMARIES,
            'start_date' => $now->copy()->startOfMonth()->toDateString(),
            'end_date' => $now->copy()->endOfMonth()->toDateString(),
            'department_id' => $this->opsDept->id,
            'status' => 'reward_eligible',
        ]);

        $response->assertOk();
        $xml = $this->extractXlsxXml($response);
        $this->assertStringContainsString($this->employeeUser->name, $xml);
        $this->assertStringContainsString('55', $xml);
    }

    /**
     * TC-07 (Alur Alternatif 4'): Tidak ada data yang sesuai filter -> tampil warning, tombol export nonaktif & file tidak dibuat.
     */
    public function test_case_07_empty_filter_result_shows_notice_without_file(): void
    {
        // Halaman pratinjau langsung menampilkan warning 0 baris dan menonaktifkan tombol ekspor
        $this->actingAs($this->adminUser)
            ->get(route('admin.exports.index', [
                'data_type' => DataExportService::TYPE_HAZARD_REPORTS,
                'start_date' => '2099-01-01',
                'end_date' => '2099-01-31',
            ]))
            ->assertOk()
            ->assertSee('data-export-empty', false)
            ->assertSee('Peringatan: Tidak Ada Data Sesuai Filter (0 Baris)')
            ->assertSee('aria-disabled="true"', false)
            ->assertSee('disabled', false);

        // Request POST langsung tetap ditolak dan tidak membuat audit_logs
        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_HAZARD_REPORTS,
            'start_date' => '2099-01-01',
            'end_date' => '2099-01-31',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('export_empty');

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'export_excel',
        ]);
    }

    /**
     * TC-08: Format filter salah atau rentang tanggal terbalik -> warning tampil, tombol nonaktif, dan POST ditolak.
     */
    public function test_case_08_invalid_date_range_rejected(): void
    {
        // Format tanggal tidak valid pada GET preview menampilkan warning dan menonaktifkan tombol ekspor
        $this->actingAs($this->adminUser)
            ->get(route('admin.exports.index', [
                'data_type' => DataExportService::TYPE_HAZARD_REPORTS,
                'start_date' => 'bukan-tanggal',
            ]))
            ->assertOk()
            ->assertSee('data-export-validation-error', false)
            ->assertSee('Format filter salah')
            ->assertSee('aria-disabled="true"', false);

        // Rentang tanggal terbalik pada POST ditolak dengan pesan validasi dan tanpa audit_logs
        $response = $this->actingAs($this->adminUser)
            ->from(route('admin.exports.index'))
            ->post(route('admin.exports.download'), [
                'data_type' => DataExportService::TYPE_HAZARD_REPORTS,
                'start_date' => '2026-12-20',
                'end_date' => '2026-12-01',
            ]);

        $response->assertRedirect(route('admin.exports.index'));
        $response->assertSessionHasErrors('end_date');

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'export_excel',
        ]);
    }

    /**
     * TC-09 (Alur Alternatif 5'): Kegagalan pembuatan file .xlsx ditangani dengan pesan kesalahan tanpa crash.
     */
    public function test_case_09_export_generation_failure_shows_error_message(): void
    {
        $mockWriter = Mockery::mock(XlsxWorkbookWriter::class);
        $mockWriter->shouldReceive('write')
            ->once()
            ->andThrow(new RuntimeException('Simulated disk full error'));

        $this->app->instance(XlsxWorkbookWriter::class, $mockWriter);

        $response = $this->actingAs($this->adminUser)->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_EMPLOYEES,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('export_error');
    }

    /**
     * TC-10: Kontrol akses — Guest diarahkan ke /login dan Karyawan non-admin menerima HTTP 403 Forbidden.
     */
    public function test_case_10_non_admin_and_guest_cannot_export_data(): void
    {
        // Guest GET & POST
        $this->get(route('admin.exports.index'))->assertRedirect(route('login'));
        $this->post(route('admin.exports.download'), [
            'data_type' => DataExportService::TYPE_EMPLOYEES,
        ])->assertRedirect(route('login'));

        // Karyawan non-admin GET & POST
        $this->actingAs($this->employeeUser)
            ->get(route('admin.exports.index'))
            ->assertForbidden();

        $this->actingAs($this->employeeUser)
            ->post(route('admin.exports.download'), [
                'data_type' => DataExportService::TYPE_EMPLOYEES,
            ])
            ->assertForbidden();
    }
}
