<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DailyInspection;
use App\Models\InspectionQuestion;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DailyInspectionCreateTest extends TestCase
{
    use RefreshDatabase;

    protected User $employee;

    protected WorkArea $area;

    protected Shift $shift;

    protected Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(DemoSeeder::class);

        Storage::fake('local');

        $this->employee = User::where('username', 'karyawan')->firstOrFail();
        $this->area = WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();
        $this->shift = Shift::where('code', 'PAGI')->firstOrFail();
        $this->department = Department::where('code', 'HSE')->firstOrFail();
    }

    public function test_tc_01_karyawan_dapat_membuka_form_inspeksi_harian(): void
    {
        $this->actingAs($this->employee)
            ->get(route('daily-inspections.create'))
            ->assertOk()
            ->assertViewIs('daily-inspections.index')
            ->assertViewHas('openCreateModal', true)
            ->assertViewHas('workAreas', fn ($areas) => $areas->contains('id', $this->area->id))
            ->assertViewHas('shifts', fn ($shifts) => $shifts->contains('id', $this->shift->id))
            ->assertViewHas('departments', fn ($departments) => $departments->contains('id', $this->department->id));
    }

    public function test_tc_02_pertanyaan_yang_muncul_sesuai_dengan_area_kerja(): void
    {
        $questions = InspectionQuestion::whereBelongsTo($this->area)
            ->activeOrdered()
            ->get();

        $this->assertNotEmpty($questions);

        $this->actingAs($this->employee)
            ->get(route('work-areas.active-questions', $this->area->id))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $questions->first()->id,
            ]);
    }

    public function test_tc_03_semua_jawaban_ya_menyimpan_inspeksi_dengan_status_submitted(): void
    {
        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $this->validInspectionPayload())
            ->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success', 'Inspeksi harian berhasil disimpan.');

        $this->assertDatabaseHas('daily_inspection', [
            'inspector_id' => $this->employee->id,
            'work_area_id' => $this->area->id,
            'shift_id' => $this->shift->id,
            'department_id' => $this->department->id,
            'status' => 'submitted',
        ]);
    }

    public function test_tc_04_jawaban_tidak_dengan_deskripsi_dan_foto_dicatat_sebagai_detail_inspeksi(): void
    {
        $payload = $this->validInspectionPayload();

        $payload['answers'][0]['answer'] = 'no';
        $payload['answers'][0]['description'] = 'Ditemukan kondisi tidak aman.';
        $payload['answers'][0]['photo'] = UploadedFile::fake()->image('bukti.jpg');

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success', 'Inspeksi harian berhasil disimpan.');

        $this->assertDatabaseHas('detail_daily_inspection', [
            'description' => 'Ditemukan kondisi tidak aman.',
            'status' => 'open',
        ]);

        $this->assertDatabaseCount('inspection_photos', 1);

        $photo = \DB::table('inspection_photos')->first();

        $this->assertNotNull($photo);
        $this->assertSame('local', $photo->disk);
        Storage::disk('local')->assertExists($photo->path);
    }

    public function test_tc_05_inspeksi_tercatat_di_audit_logs_dengan_action_tambah(): void
    {
        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $this->validInspectionPayload())
            ->assertRedirect(route('daily-inspections.index'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'tambah',
        ]);
    }

    public function test_tc_06_notifikasi_temuan_terkirim_ke_pic_setelah_review(): void
    {
        $hse = User::where('username', 'hse')->firstOrFail();
        $admin = User::where('username', 'admin')->firstOrFail();

        $payload = $this->validInspectionPayload();

        $payload['answers'][0]['answer'] = 'no';
        $payload['answers'][0]['description'] = 'Jalur evakuasi tertutup palet';
        $payload['answers'][0]['photo'] = UploadedFile::fake()->image('bukti.jpg');

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertRedirect(route('daily-inspections.index'))
            ->assertSessionHas('success', 'Inspeksi harian berhasil disimpan.');

        $inspection = DailyInspection::where('inspector_id', $this->employee->id)
            ->latest('id')
            ->firstOrFail();

        $notificationQuery = DB::table('notifications')
            ->where('notifiable_type', $hse->getMorphClass())
            ->where('notifiable_id', $hse->id)
            ->whereJsonContains('data->title', 'Tindak lanjut temuan inspeksi')
            ->whereJsonContains(
                'data->message',
                'Temuan inspeksi perlu ditindaklanjuti: Jalur evakuasi tertutup palet'
            );

        $this->assertFalse((clone $notificationQuery)->exists());

        $this->actingAs($admin)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->department->id,
                'review_notes' => 'Segera bersihkan jalur evakuasi',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue($notificationQuery->exists());
    }

    public function test_tc_07_pengiriman_dua_kali_dengan_client_request_id_yang_sama_hanya_menyimpan_satu_inspeksi(): void
    {
        $payload = $this->validInspectionPayload();
        $payload['client_request_id'] = (string) Str::uuid();

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertRedirect(route('daily-inspections.index'));

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertRedirect(route('daily-inspections.index'));

        $this->assertDatabaseCount('daily_inspection', 1);
    }

    public static function missingRequiredFieldProvider(): array
    {
        return [
            'TC-08 area kerja kosong' => [
                'work_area_id',
                'Area kerja wajib dipilih.',
            ],
            'TC-09 shift kosong' => [
                'shift_id',
                'Shift wajib dipilih.',
            ],
            'TC-10 departemen PIC kosong' => [
                'pic_department_id',
                'Departemen PIC wajib dipilih.',
            ],
        ];
    }

    #[DataProvider('missingRequiredFieldProvider')]
    public function test_tc_08_sampai_tc_10_field_wajib_yang_kosong_ditolak(
        string $field,
        string $message
    ): void {
        $payload = $this->validInspectionPayload();
        $payload[$field] = '';

        $response = $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload);

        $response->assertSessionHasErrors([$field]);
        $response->assertSessionHas('errors', function ($errors) use ($field, $message) {
            return $errors->first($field) === $message;
        });

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_tc_11_pertanyaan_yang_belum_dijawab_ditolak(): void
    {
        $payload = $this->validInspectionPayload();
        array_pop($payload['answers']);

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertSessionHasErrors([
                'answers' => 'Daftar pertanyaan tidak sesuai dengan area kerja yang dipilih.',
            ]);

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_tc_12_jawaban_tidak_tanpa_deskripsi_dan_foto_ditolak(): void
    {
        $payload = $this->validInspectionPayload();
        $payload['answers'][0]['answer'] = 'no';

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertSessionHasErrors([
                'answers.0.description',
                'answers.0.photo',
            ]);

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_tc_13_foto_pdf_ditolak(): void
    {
        $payload = $this->validInspectionPayload();

        $payload['answers'][0]['answer'] = 'no';
        $payload['answers'][0]['description'] = 'Ditemukan kondisi tidak aman.';
        $payload['answers'][0]['photo'] = UploadedFile::fake()->create(
            'bukti.pdf',
            100,
            'application/pdf'
        );

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertSessionHasErrors([
                'answers.0.photo',
            ]);

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_tc_14_tanggal_inspeksi_besok_ditolak(): void
    {
        $payload = $this->validInspectionPayload();
        $payload['inspection_date'] = now()->addDay()->toDateString();

        $this->actingAs($this->employee)
            ->post(route('daily-inspections.store'), $payload)
            ->assertSessionHasErrors([
                'inspection_date' => 'Tanggal inspeksi tidak boleh melewati hari ini.',
            ]);

        $this->assertDatabaseCount('daily_inspection', 0);
    }

    public function test_tc_15_admin_mendapatkan_forbidden_saat_membuka_form(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('daily-inspections.create'))
            ->assertForbidden();
    }

    public function test_tc_16_pengguna_yang_belum_login_diarahkan_ke_halaman_login(): void
    {
        $this->get(route('daily-inspections.create'))
            ->assertRedirect(route('login'));
    }

    private function validInspectionPayload(): array
    {
        $questions = InspectionQuestion::whereBelongsTo($this->area)
            ->activeOrdered()
            ->get();

        return [
            'work_area_id' => $this->area->id,
            'shift_id' => $this->shift->id,
            'pic_department_id' => $this->department->id,
            'inspection_date' => now()->toDateString(),
            'client_request_id' => (string) Str::uuid(),
            'answers' => $questions->map(fn (InspectionQuestion $question): array => [
                'question_id' => (string) $question->id,
                'answer' => 'yes',
            ])->all(),
        ];
    }
}