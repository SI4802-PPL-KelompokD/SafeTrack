<?php

namespace Tests\Feature;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PBI-13 — Buat laporan bahaya.
 */
class HazardReportSubmissionTest extends TestCase
{
    use DatabaseTruncation;

    /** PNG 1x1 valid, agar tes tidak bergantung pada ekstensi GD. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private User $admin;

    private User $alice;

    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->alice = User::factory()->create();
        $this->categoryId = DB::table('kategori_temuan')->insertGetId([
            'code' => 'unsafe_condition', 'name' => 'Kondisi Tidak Aman', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function png(string $name = 'temuan.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'client_request_id' => (string) Str::uuid(),
            'title' => 'Kabel panel terkelupas',
            'category_id' => $this->categoryId,
            'location' => 'Workshop Utama',
            'description' => 'Kabel panel terkelupas dan berbahaya bagi operator.',
            'immediate_action' => 'Area diberi pembatas sementara.',
            'risk_level' => 'high',
            'photos' => [$this->png()],
        ], $overrides);
    }

    public function test_any_logged_in_user_can_open_the_form(): void
    {
        foreach ([$this->alice, $this->admin] as $user) {
            $this->actingAs($user)->get(route('hazards.create'))
                ->assertOk()
                ->assertSee('Buat laporan bahaya')
                ->assertSee($user->name)
                ->assertSee('Kondisi Tidak Aman')
                ->assertSee('name="client_request_id"', false)
                ->assertSee('enctype="multipart/form-data"', false);
        }
    }

    public function test_list_pages_show_the_create_button(): void
    {
        $this->actingAs($this->alice)->get(route('hazards.mine'))->assertSee('+ Buat laporan');
        $this->actingAs($this->alice)->get(route('hazards.index'))->assertSee('+ Buat laporan');
    }

    public function test_store_creates_a_pending_report_owned_by_the_logged_in_user(): void
    {
        $area = WorkArea::factory()->create();

        $response = $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload([
            'work_area_id' => $area->id,
            // upaya manipulasi: tidak boleh berpengaruh
            'reporter_id' => $this->admin->id,
            'reporter_department_id' => $this->admin->department_id,
            'status' => 'open',
            'verified_by' => $this->admin->id,
            'repair_pic_id' => $this->admin->id,
        ]));

        $report = HazardReport::firstOrFail();

        $response->assertRedirect(route('hazards.show', $report));
        $response->assertSessionHas('success', 'Laporan terkirim dan menunggu verifikasi HSE.');

        $this->assertSame($this->alice->id, $report->reporter_id);
        $this->assertSame($this->alice->department_id, $report->reporter_department_id);
        $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
        $this->assertNull($report->verified_by);
        $this->assertNull($report->repair_pic_id);
        $this->assertSame('high', $report->risk_level);
        $this->assertSame($area->id, $report->work_area_id);
        $this->assertSame($this->categoryId, $report->category_id);
        $this->assertNotNull($report->reported_at);
        $this->assertSame('Menunggu Verifikasi', $report->statusLabel());
    }

    public function test_photos_are_stored_privately_with_server_generated_names(): void
    {
        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload([
            'photos' => [$this->png('../../etc/passwd.png'), $this->png('kedua.png')],
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('hazard_photos', 2);

        foreach (HazardPhoto::all() as $photo) {
            $this->assertSame('local', $photo->disk);
            $this->assertStringStartsWith('hazards/', $photo->path);
            $this->assertMatchesRegularExpression('#^hazards/\d{4}/\d{2}/[0-9a-f-]{36}\.png$#', $photo->path);
            $this->assertSame('image/png', $photo->mime_type);
            $this->assertSame($this->alice->id, $photo->uploaded_by);
            $this->assertGreaterThan(0, $photo->size_bytes);
            $this->assertStringNotContainsString('..', $photo->original_name);
            Storage::disk('local')->assertExists($photo->path);
        }
    }

    public function test_history_audit_and_notifications_are_recorded(): void
    {
        $otherAdmin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload());

        $report = HazardReport::firstOrFail();

        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id,
            'from_status' => null,
            'to_status' => 'pending_verification',
            'actor_id' => $this->alice->id,
            'reason' => 'Laporan dikirim',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'hazard.create',
            'entity_type' => 'hazard_report',
            'entity_id' => $report->id,
            'actor_id' => $this->alice->id,
        ]);

        foreach ([$this->admin, $otherAdmin] as $admin) {
            $this->assertCount(1, $admin->notifications);
            $this->assertSame('Laporan bahaya menunggu verifikasi', $admin->notifications->first()->data['title']);
        }
        $this->assertCount(0, $this->alice->notifications);
    }

    public function test_new_report_appears_in_my_reports_but_is_hidden_from_other_employees(): void
    {
        $bob = User::factory()->create();

        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload(['title' => 'Temuan Rahasia Alice']));
        $report = HazardReport::firstOrFail();

        $this->actingAs($this->alice)->get(route('hazards.mine'))->assertSee('Temuan Rahasia Alice');
        $this->actingAs($bob)->get(route('hazards.index'))->assertDontSee('Temuan Rahasia Alice');
        $this->actingAs($bob)->get(route('hazards.show', $report))->assertNotFound();
        $this->actingAs($this->admin)->get(route('hazards.show', $report))->assertOk();

        // pemilik dapat membuka fotonya lewat route privat
        $photo = HazardPhoto::firstOrFail();
        $this->actingAs($this->alice)->get(route('hazards.photos.show', [$report, $photo]))->assertOk();
        $this->actingAs($bob)->get(route('hazards.photos.show', [$report, $photo]))->assertNotFound();
    }

    public function test_admin_can_also_create_a_report(): void
    {
        $this->actingAs($this->admin)->post(route('hazards.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertSame($this->admin->id, HazardReport::firstOrFail()->reporter_id);
        $this->assertCount(0, $this->admin->notifications); // pelapor tidak menerima notifikasi dirinya sendiri
    }

    public function test_optional_fields_may_be_omitted(): void
    {
        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload([
            'immediate_action' => null,
            'work_area_id' => null,
        ]))->assertSessionHasNoErrors();

        $report = HazardReport::firstOrFail();
        $this->assertNull($report->immediate_action);
        $this->assertNull($report->work_area_id);
    }

    public function test_validation_rejects_invalid_input_and_stores_nothing(): void
    {
        $inactiveArea = WorkArea::factory()->inactive()->create();

        $cases = [
            'title' => ['title' => ''],
            'category_id' => ['category_id' => 999999],
            'work_area_id' => ['work_area_id' => $inactiveArea->id],
            'location' => ['location' => ''],
            'description' => ['description' => 'pendek'],
            'risk_level' => ['risk_level' => 'critical'],
            'photos' => ['photos' => []],
            'photos.0' => ['photos' => [UploadedFile::fake()->create('dokumen.pdf', 10, 'application/pdf')]],
            'photos.0 ' => ['photos' => [UploadedFile::fake()->create('besar.png', 3000, 'image/png')]],
            'client_request_id' => ['client_request_id' => 'bukan-uuid'],
        ];

        foreach ($cases as $field => $override) {
            $this->actingAs($this->alice)
                ->post(route('hazards.store'), $this->payload($override))
                ->assertSessionHasErrors(trim($field));
        }

        $this->actingAs($this->alice)
            ->post(route('hazards.store'), $this->payload([
                'photos' => [$this->png('1.png'), $this->png('2.png'), $this->png('3.png'), $this->png('4.png')],
            ]))
            ->assertSessionHasErrors('photos');

        $this->assertDatabaseCount('hazard_reports', 0);
        $this->assertDatabaseCount('hazard_photos', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_double_submit_with_same_request_id_creates_one_report_and_one_set_of_files(): void
    {
        $id = (string) Str::uuid();

        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload(['client_request_id' => $id]));
        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload(['client_request_id' => $id]))
            ->assertSessionHas('success', 'Laporan ini sudah terkirim sebelumnya.');

        $this->assertDatabaseCount('hazard_reports', 1);
        $this->assertDatabaseCount('hazard_photos', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertCount(1, $this->admin->notifications); // notifikasi tidak dobel
    }

    public function test_request_id_of_another_user_is_rejected(): void
    {
        $bob = User::factory()->create();
        $id = (string) Str::uuid();

        $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload(['client_request_id' => $id]));
        $this->actingAs($bob)->post(route('hazards.store'), $this->payload(['client_request_id' => $id]))
            ->assertSessionHasErrors('client_request_id');

        $this->assertDatabaseCount('hazard_reports', 1);
    }

    public function test_uploaded_files_are_removed_when_the_database_transaction_fails(): void
    {
        $this->mock(AuditLogger::class, function ($mock) {
            $mock->shouldReceive('log')->andThrow(new \RuntimeException('audit gagal'));
        });

        $this->withoutExceptionHandling();
        $this->expectException(\RuntimeException::class);

        try {
            $this->actingAs($this->alice)->post(route('hazards.store'), $this->payload());
        } finally {
            $this->assertDatabaseCount('hazard_reports', 0);
            $this->assertDatabaseCount('hazard_photos', 0);
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('hazards.create'))->assertRedirect(route('login'));
        $this->post(route('hazards.store'), $this->payload())->assertRedirect(route('login'));
    }
}
