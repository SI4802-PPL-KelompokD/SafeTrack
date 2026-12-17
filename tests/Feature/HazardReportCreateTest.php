<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HazardReportCreateTest extends TestCase
{
    use RefreshDatabase;

    protected User $employee;
    protected Department $department;
    protected HazardCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->seed(DemoSeeder::class);

        $this->department = Department::query()
            ->where('is_active', true)
            ->firstOrFail();

        $this->category = HazardCategory::query()
            ->where('is_active', true)
            ->firstOrFail();

        $this->employee = User::factory()->create([
            'role' => 'employee',
            'department_id' => $this->department->id,
        ]);

        Storage::fake('local');
    }

    /**
     * Data laporan valid yang digunakan oleh beberapa test.
     */
    private function validPayload(): array
    {
        return [
            'client_request_id' => (string) Str::uuid(),
            'title' => 'Lantai licin di area produksi',
            'work_area_id' => null,
            'location' => 'Area Produksi A',
            'description' => 'Ditemukan lantai licin yang berpotensi menyebabkan kecelakaan.',
            'category_id' => $this->category->id,
            'immediate_action' => 'Memberikan tanda peringatan pada area tersebut.',
            'risk_level' => 'medium',
            'photos' => [
                UploadedFile::fake()->image('foto-bahaya.jpg'),
            ],
        ];
    }

    /**
     * Memastikan tidak ada laporan maupun foto yang tersimpan.
     */
    private function assertNoHazardReportCreated(): void
    {
        $this->assertDatabaseCount('hazard_reports', 0);
        $this->assertDatabaseCount('hazard_photos', 0);
    }

    /**
     * TC-01: Karyawan dapat membuka halaman create.
     */
    public function test_tc01_employee_can_open_hazard_report_create_page(): void
    {
        $response = $this->actingAs($this->employee)
            ->get(route('hazards.create'));

        $response->assertOk()
            ->assertViewIs('hazards.create')
            ->assertViewHas('categories')
            ->assertViewHas('areas')
            ->assertViewHas('risks');

        $this->assertNoHazardReportCreated();
    }

    /**
     * TC-02: Laporan valid berhasil disimpan.
     */
    public function test_tc02_employee_can_create_valid_hazard_report(): void
    {
        $payload = $this->validPayload();

        $response = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $report = HazardReport::where(
            'client_request_id',
            $payload['client_request_id']
        )->firstOrFail();

        $response->assertRedirect(route('hazards.show', $report))
            ->assertSessionHas(
                'success',
                'Laporan terkirim dan menunggu verifikasi HSE.'
            );

        $this->assertSame('pending_verification', $report->status);
        $this->assertSame(
            $this->department->id,
            $report->reporter_department_id
        );

        $this->assertDatabaseCount('hazard_reports', 1);
        $this->assertDatabaseCount('hazard_photos', 1);

        $photo = HazardPhoto::where(
            'hazard_report_id',
            $report->id
        )->firstOrFail();

        $this->assertSame('local', $photo->disk);

        Storage::disk('local')->assertExists($photo->path);
    }

    /**
     * TC-03: reported_at menggunakan waktu server
     * dan departemen pelapor diambil dari akun.
     */
    public function test_tc03_report_uses_server_time_and_employee_department(): void
    {
        $serverTime = now()->startOfSecond();

        $this->travelTo($serverTime);

        $payload = $this->validPayload();

        // Client mencoba mengirim tanggal yang berbeda.
        $payload['reported_at'] = '2020-01-01 00:00:00';

        $response = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $report = HazardReport::where(
            'client_request_id',
            $payload['client_request_id']
        )->firstOrFail();

        $response->assertRedirect(route('hazards.show', $report));

        $this->assertEquals(
            $serverTime->toDateTimeString(),
            $report->reported_at->toDateTimeString()
        );

        $this->assertSame(
            $this->employee->department_id,
            $report->reporter_department_id
        );
    }

    /**
     * TC-04: Admin mendapatkan notifikasi laporan baru.
     */
    public function test_tc04_admin_receives_new_hazard_report_notification(): void
    {
        $admin = User::query()
            ->where('username', 'admin')
            ->firstOrFail();

        $payload = $this->validPayload();

        $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload)
            ->assertSessionHas(
                'success',
                'Laporan terkirim dan menunggu verifikasi HSE.'
            );

        $notificationExists = DB::table('notifications')
            ->where('notifiable_id', $admin->id)
            ->where('notifiable_type', $admin->getMorphClass())
            ->whereJsonContains('data->title', 'Laporan bahaya menunggu verifikasi')
            ->exists();

        $this->assertTrue(
            $notificationExists,
            'Notifikasi laporan bahaya tidak ditemukan pada akun admin.'
        );
    }

    /**
     * TC-05: Audit log mencatat action hazard.create.
     */
    public function test_tc05_new_hazard_report_creates_audit_log(): void
    {
        $payload = $this->validPayload();

        $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $report = HazardReport::where(
            'client_request_id',
            $payload['client_request_id']
        )->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->employee->id,
            'action' => 'hazard.create',
            'entity_type' => 'hazard_report',
            'entity_id' => $report->id,
        ]);
    }

    /**
     * TC-06: client_request_id yang sama tidak membuat laporan duplikat.
     */
    public function test_tc06_same_client_request_id_does_not_create_duplicate_report(): void
    {
        $payload = $this->validPayload();

        $firstResponse = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $report = HazardReport::where(
            'client_request_id',
            $payload['client_request_id']
        )->firstOrFail();

        $firstResponse->assertRedirect(route('hazards.show', $report))
            ->assertSessionHas(
                'success',
                'Laporan terkirim dan menunggu verifikasi HSE.'
            );

        $secondResponse = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $secondResponse->assertRedirect(route('hazards.show', $report))
            ->assertSessionHas(
                'success',
                'Laporan ini sudah terkirim sebelumnya.'
            );

        $this->assertDatabaseCount('hazard_reports', 1);
        $this->assertDatabaseCount('hazard_photos', 1);
    }

    /**
     * TC-07 sampai TC-10: Validasi field wajib dan panjang deskripsi.
     */
    public function test_tc07_to_tc10_invalid_required_fields_are_rejected(): void
    {
        $cases = [
            'title kosong' => [
                'title',
                '',
                'Judul laporan wajib diisi.',
            ],
            'location kosong' => [
                'location',
                '',
                'Lokasi wajib diisi.',
            ],
            'description kosong' => [
                'description',
                '',
                'Deskripsi temuan wajib diisi.',
            ],
            'category kosong' => [
                'category_id',
                '',
                'Kategori wajib dipilih.',
            ],
            'risk level kosong' => [
                'risk_level',
                '',
                'Tingkat risiko wajib dipilih.',
            ],
            'description kurang dari 10 karakter' => [
                'description',
                'Pendek',
                'Deskripsi temuan minimal 10 karakter.',
            ],
        ];

        foreach ($cases as $caseName => [$field, $value, $message]) {
            $payload = $this->validPayload();
            $payload[$field] = $value;

            $response = $this->actingAs($this->employee)
                ->post(route('hazards.store'), $payload);

            $response->assertSessionHasErrors([
                $field => $message,
            ]);

            $this->assertNoHazardReportCreated();
        }
    }

    /**
     * TC-11: Kategori dan tingkat risiko tidak valid.
     */
    #[DataProvider('invalidCategoryAndRiskProvider')]
    public function test_tc11_invalid_category_and_risk_are_rejected(
        string $field,
        mixed $value,
        string $message
    ): void {
        $payload = $this->validPayload();
        $payload[$field] = $value;

        $response = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $response->assertSessionHasErrors([
            $field => $message,
        ]);

        $this->assertNoHazardReportCreated();
    }

    public static function invalidCategoryAndRiskProvider(): array
    {
        return [
            'kategori tidak terdaftar' => [
                'category_id',
                999999,
                'Kategori tidak valid.',
            ],
            'tingkat risiko tidak valid' => [
                'risk_level',
                'critical',
                'Tingkat risiko tidak valid.',
            ],
        ];
    }

    /**
     * TC-12: Laporan tanpa foto ditolak.
     */
    public function test_tc12_hazard_report_without_photo_is_rejected(): void
    {
        $payload = $this->validPayload();
        unset($payload['photos']);

        $response = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $response->assertSessionHasErrors([
            'photos' => 'Minimal satu foto temuan wajib diunggah.',
        ]);

        $this->assertNoHazardReportCreated();
    }

    /**
     * TC-13: Format PDF dan jumlah foto lebih dari 3 ditolak.
     */
    #[DataProvider('invalidPhotosProvider')]
    public function test_tc13_invalid_photo_format_and_quantity_are_rejected(
        string $case,
        string $field,
        string $message
    ): void {
        $payload = $this->validPayload();

        if ($case === 'pdf') {
            $payload['photos'] = [
                UploadedFile::fake()->create(
                    'dokumen.pdf',
                    100,
                    'application/pdf'
                ),
            ];
        }

        if ($case === 'too_many') {
            $payload['photos'] = [
                UploadedFile::fake()->image('foto-1.jpg'),
                UploadedFile::fake()->image('foto-2.jpg'),
                UploadedFile::fake()->image('foto-3.jpg'),
                UploadedFile::fake()->image('foto-4.jpg'),
            ];
        }

        $response = $this->actingAs($this->employee)
            ->post(route('hazards.store'), $payload);

        $response->assertSessionHasErrors([
            $field => $message,
        ]);

        $this->assertNoHazardReportCreated();
    }

    public static function invalidPhotosProvider(): array
    {
        return [
            'file PDF ditolak' => [
                'pdf',
                'photos.0',
                'Foto harus berformat JPG atau PNG.',
            ],
            'lebih dari 3 foto ditolak' => [
                'too_many',
                'photos',
                'Maksimal 3 foto temuan.',
            ],
        ];
    }

    /**
     * TC-14: Tamu diarahkan ke halaman login.
     */
    public function test_tc14_guest_is_redirected_to_login_page(): void
    {
        $response = $this->get(route('hazards.create'));

        $response->assertRedirect(route('login'));

        $this->assertNoHazardReportCreated();
    }
}
