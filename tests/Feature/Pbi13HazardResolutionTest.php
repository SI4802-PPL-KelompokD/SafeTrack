<?php

namespace Tests\Feature;

use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\ResolutionPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class Pbi13HazardResolutionTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['own', 403])]
    #[TestWith(['closed', 403])]
    #[TestWith(['missing', 404])]
    #[TestWith(['archived', 404])]
    #[TestWith(['unverified', 404])]
    #[TestWith(['admin', 403])]
    public function test_tc13_03_to_05_ineligible_target_or_actor_is_denied(string $scenario, int $status): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => $scenario === 'admin' ? 'admin' : 'employee']);
        $factory = HazardReport::factory();
        $report = match ($scenario) {
            'own' => $factory->open()->create(['reporter_id' => $employee->id]),
            'closed' => $factory->closed()->create(),
            'archived' => $factory->open()->archived()->create(),
            'unverified' => $factory->pending()->create(),
            'missing' => 999999,
            default => $factory->open()->create(),
        };

        $this->actingAs($employee);
        if (in_array($scenario, ['own', 'closed', 'admin'], true)) {
            $detail = $this->get(route('hazards.show', [$report, 'pengajuan' => 1]))
                ->assertOk()->assertDontSee('Ajukan Penyelesaian')->assertDontSee('id="resolution-dialog"', false);

            if ($scenario === 'own') {
                $detail->assertSee('Pelapor tidak dapat menyelesaikan laporannya sendiri.');
            }
        }
        $this->get(route('hazards.resolutions.create', $report))->assertStatus($status);
        $this->post(route('hazards.resolutions.store', $report), $this->validInput($employee))->assertStatus($status);
        $this->assertNothingSaved();
    }

    public function test_tc13_06_guest_is_redirected_for_both_form_and_submission(): void
    {
        Storage::fake('local');
        $report = HazardReport::factory()->open()->create();

        $this->get(route('hazards.resolutions.create', $report))->assertRedirectToRoute('login');
        $this->post(route('hazards.resolutions.store', $report), [
            'department_id' => $report->reporter_department_id,
            'photo' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertRedirectToRoute('login');
        $this->assertNothingSaved();
    }

    #[TestWith(['missing_department', 'department_id', 'Departemen penyelesai wajib dipilih.'])]
    #[TestWith(['unknown_department', 'department_id', 'Departemen penyelesai tidak tersedia.'])]
    #[TestWith(['inactive_department', 'department_id', 'Departemen penyelesai tidak tersedia.'])]
    #[TestWith(['missing_photo', 'photo', 'Foto bukti wajib diunggah.'])]
    #[TestWith(['pdf', 'photo', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'])]
    #[TestWith(['renamed_pdf', 'photo', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'])]
    #[TestWith(['gif', 'photo', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'])]
    #[TestWith(['upload_error', 'photo', 'Foto bukti gagal diunggah. Silakan coba lagi.'])]
    public function test_tc13_07_and_08_invalid_input_returns_to_form_with_field_error(string $input, string $field, string $message): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $payload = $this->validInput($employee);
        $payload[$field] = match ($input) {
            'unknown_department' => 999999,
            'inactive_department' => DB::table('departments')->insertGetId([
                'code' => 'INACTIVE', 'name' => 'Departemen Nonaktif', 'is_active' => false,
            ]),
            'pdf' => UploadedFile::fake()->createWithContent('bukti.pdf', "%PDF-1.7\n"),
            'renamed_pdf' => UploadedFile::fake()->createWithContent('bukti.jpg', "%PDF-1.7\n"),
            'gif' => UploadedFile::fake()->image('bukti.gif'),
            'upload_error' => new UploadedFile('', 'bukti.jpg', 'image/jpeg', UPLOAD_ERR_PARTIAL, true),
            default => null,
        };

        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $payload)
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1])
            ->assertSessionHasErrors([$field => $message]);
        $this->assertNothingSaved();
    }

    public function test_tc13_12_stores_session_identity_and_server_time_and_keeps_open_report(): void
    {
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(11, 8, 2));
        $reporter = User::factory()->create(['role' => 'employee']);
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create(['reporter_id' => $reporter->id]);

        $response = $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $this->validInput($employee) + [
            'submitted_by' => $reporter->id,
            'user_id' => $reporter->id,
            'submitted_at' => '2000-01-01 00:00:00',
            'status' => 'accepted',
        ]);

        $resolution = HazardResolution::sole();
        $response->assertRedirectToRoute('hazards.show', $report)
            ->assertSessionHas('success', 'Pengajuan berhasil dikirim.');
        $this->assertDatabaseHas('penyelesaian', [
            'id' => $resolution->id,
            'hazard_report_id' => $report->id,
            'submitted_by' => $employee->id,
            'department_id' => $employee->department_id,
            'submitted_at' => '2026-11-29 11:08:02',
            'status' => 'pending',
        ]);
        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
        $this->assertSame(0, $report->histories()->count());

        $photo = $resolution->photos()->sole();
        Storage::disk('local')->assertExists($photo->path);
        $this->get(route('hazards.resolution-photos.show', [$report, $photo]))
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_replayed_submission_saves_one_resolution_and_leaves_notifications_to_pbi26(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->inProgress()->create();
        $requestId = (string) Str::uuid();

        $this->actingAs($employee);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post(route('hazards.resolutions.store', $report), $this->validInput($employee) + ['client_request_id' => $requestId])
                ->assertSessionHas('success');
        }

        $this->assertDatabaseCount('penyelesaian', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('resolution_photos', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_tc13_10_failed_upload_removes_partial_file_and_allows_retry(): void
    {
        $storage = Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $disk = Mockery::mock($storage);
        $disk->shouldReceive('putFileAs')->once()->andReturnUsing(function (string $directory, UploadedFile $file, string $name) use ($storage): bool {
            $storage->put($directory.'/'.$name, 'partial upload');

            return false;
        });
        Storage::set('local', $disk);

        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $this->validInput($employee))
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1])
            ->assertSessionHas('error', 'Pengajuan gagal disimpan. Pilih kembali foto bukti dan coba lagi.');
        $this->get(route('hazards.show', [$report, 'pengajuan' => 1]))->assertSee('Pengajuan gagal disimpan.');
        $this->assertNothingSaved();

        Storage::set('local', $storage);
        $this->post(route('hazards.resolutions.store', $report), $this->validInput($employee))->assertSessionHas('success');
        $this->assertDatabaseCount('penyelesaian', 1);
    }

    public function test_tc13_10_database_failure_rolls_back_resolution_and_cleans_stored_photo(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        ResolutionPhoto::creating(function (ResolutionPhoto $photo): void {
            $photo->uploaded_by = 999999;
        });

        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $this->validInput($employee))
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1])
            ->assertSessionHas('error', 'Pengajuan gagal disimpan. Pilih kembali foto bukti dan coba lagi.');
        $this->assertNothingSaved();
    }

    /** @return array{department_id: int, photo: UploadedFile} */
    private function validInput(User $employee): array
    {
        return ['department_id' => $employee->department_id, 'photo' => UploadedFile::fake()->image('bukti.jpg')];
    }

    private function assertNothingSaved(): void
    {
        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
