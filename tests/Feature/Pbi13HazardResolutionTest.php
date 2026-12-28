<?php

namespace Tests\Feature;

use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class Pbi13HazardResolutionTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([false], 'non-HSE')]
    #[TestWith([true], 'HSE')]
    public function test_tc13_01_employee_can_access_resolution_form(bool $isHse): void
    {
        $report = HazardReport::factory()->open()->create();
        $departmentName = $isHse ? 'Departemen HSE' : 'Departemen Operasional';
        $departmentId = DB::table('departments')->insertGetId([
            'code' => $isHse ? 'HSE' : 'OPS',
            'name' => $departmentName,
            'is_hse' => $isHse,
            'is_active' => true,
        ]);
        $employee = User::factory()->create(['role' => 'employee', 'department_id' => $departmentId]);

        $this->actingAs($employee)->get(route('hazards.resolutions.create', $report))
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1]);
        $this->get(route('hazards.show', [$report, 'pengajuan' => 1]))
            ->assertOk()
            ->assertSee('dusk="resolution-form"', false)
            ->assertSee($report->title)
            ->assertSee($report->location)
            ->assertSee('name="department_id"', false)
            ->assertSeeText($departmentName)
            ->assertDontSee('id="resolution-department" type="text"', false);
    }

    #[TestWith(['jpg', 'image/jpeg'], 'JPG')]
    #[TestWith(['png', 'image/png'], 'PNG')]
    public function test_tc13_02_final_uploaded_photo_and_metadata_are_persisted(string $extension, string $mime): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $filename = 'bukti-akhir.'.$extension;
        $this->freezeSecond();

        $this->submit($employee, $report, $filename);

        $resolution = $report->resolutions()->sole();
        $photo = $resolution->photos()->sole();
        $this->assertSame($employee->id, $resolution->submitted_by);
        $this->assertSame($employee->department_id, $resolution->department_id);
        $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
        $this->assertTrue($resolution->submitted_at->equalTo(now()));
        $this->assertSame($filename, $photo->original_name);
        $this->assertSame($mime, $photo->mime_type);
        Storage::disk('local')->assertExists($photo->path);
    }

    public function test_tc13_03_captured_jpg_is_saved_and_served_to_the_submitter(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();

        $this->submit($employee, $report, 'foto-penyelesaian.jpg');

        $photo = $report->resolutions()->sole()->photos()->sole();
        $this->assertSame('foto-penyelesaian.jpg', $photo->original_name);
        $this->assertSame('image/jpeg', $photo->mime_type);
        Storage::disk('local')->assertExists($photo->path);
        $this->get(route('hazards.resolution-photos.show', [$report, $photo]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_tc13_04_reporter_cannot_submit_on_own_report(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create(['reporter_id' => $employee->id]);

        $this->assertSubmissionForbidden($employee, $report, 'Pelapor tidak dapat menyelesaikan laporannya sendiri.');
    }

    public function test_tc13_05_closed_report_does_not_accept_submissions(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->closed()->create();

        $this->assertSubmissionForbidden($employee, $report);
    }

    public function test_admin_cannot_submit_resolution_for_an_open_report(): void
    {
        $report = HazardReport::factory()->open()->create();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->assertSubmissionForbidden($admin, $report);
    }

    public function test_tc13_06_guest_is_redirected_for_form_and_submission(): void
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

    #[TestWith(['missing'], 'field omitted')]
    #[TestWith(['unknown'], 'unknown department')]
    #[TestWith(['inactive'], 'inactive department')]
    public function test_tc13_07_invalid_department_returns_a_field_error(string $scenario): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $input = $this->validInput($employee);
        unset($input['department_id']);

        if ($scenario !== 'missing') {
            $input['department_id'] = $scenario === 'unknown'
                ? 999999
                : DB::table('departments')->insertGetId([
                    'code' => 'OTHER',
                    'name' => 'Departemen Lain',
                    'is_active' => false,
                ]);
        }

        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $input)
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1])
            ->assertSessionHasErrors(['department_id' => $scenario === 'missing'
                ? 'Pilih Departemen Penyelesai.'
                : 'Pilih Departemen Penyelesai yang tersedia dan aktif.']);
        $this->assertNothingSaved();
    }

    public function test_tc13_07_active_department_can_differ_from_the_account_department(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $departmentId = DB::table('departments')->insertGetId([
            'code' => 'OTHER', 'name' => 'Departemen Lain', 'is_active' => true,
        ]);
        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), [
            ...$this->validInput($employee), 'department_id' => $departmentId,
        ])->assertRedirectToRoute('hazards.show', $report)->assertSessionHasNoErrors();

        $resolution = $report->resolutions()->sole();
        $this->assertSame($departmentId, $resolution->department_id);
        $this->assertSame($employee->id, $resolution->submitted_by);
        Storage::disk('local')->assertExists($resolution->photos()->sole()->path);
    }

    public function test_inactive_account_department_blocks_submission_even_with_an_active_department_in_payload(): void
    {
        Storage::fake('local');
        $report = HazardReport::factory()->open()->create();
        $inactiveDepartmentId = DB::table('departments')->insertGetId([
            'code' => 'INACTIVE',
            'name' => 'Departemen Nonaktif',
            'is_active' => false,
        ]);
        $employee = User::factory()->create(['role' => 'employee', 'department_id' => $inactiveDepartmentId]);
        $input = $this->validInput($employee);
        $input['department_id'] = $report->reporter_department_id;

        $this->actingAs($employee)->get(route('hazards.resolutions.create', $report))->assertForbidden();
        $this->post(route('hazards.resolutions.store', $report), $input)->assertForbidden();
        $this->assertNothingSaved();
    }

    #[TestWith(['missing', 'Foto bukti wajib diunggah.'])]
    #[TestWith(['jpg', 'Ukuran foto bukti maksimal 5 MB.'])]
    #[TestWith(['png', 'Ukuran foto bukti maksimal 5 MB.'])]
    public function test_tc13_08_invalid_photo_returns_field_error(string $scenario, string $message): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $input = ['department_id' => $employee->department_id];
        if ($scenario !== 'missing') {
            $input['photo'] = UploadedFile::fake()->image('bukti.'.$scenario)->size(5121);
        }

        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $input)
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1])
            ->assertSessionHasErrors(['photo' => $message]);
        $this->assertNothingSaved();
    }

    public function test_tc13_09_returning_to_detail_without_post_does_not_create_submission(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();

        $this->actingAs($employee)->get(route('hazards.show', [$report, 'pengajuan' => 1]))
            ->assertOk()
            ->assertSee('dusk="cancel-resolution" href="'.route('hazards.show', $report).'"', false);
        $this->get(route('hazards.show', $report))
            ->assertOk()
            ->assertDontSee('Pengajuan berhasil dikirim.');

        $this->assertNothingSaved();
    }

    #[TestWith(['pending'])]
    #[TestWith(['accepted'])]
    public function test_tc13_10_new_request_is_forbidden_if_prior_submission_is_unrejected(string $status): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $this->submit($employee, $report, 'bukti-awal.jpg');
        $prior = $report->resolutions()->sole();
        $photo = $prior->photos()->sole();
        $report->resolutions()->whereKey($prior->id)->update(['status' => $status]);

        $this->get(route('hazards.show', $report))->assertOk()
            ->assertDontSee('dusk="open-resolution"', false)
            ->assertDontSee('id="resolution-dialog"', false);
        $input = $this->validInput($employee, 'bukti-baru.jpg');
        $this->assertNotSame($prior->client_request_id, $input['client_request_id']);
        $this->post(route('hazards.resolutions.store', $report), $input)->assertForbidden();

        $this->assertSame($status, $prior->refresh()->status);
        $this->assertDatabaseCount('penyelesaian', 1);
        $this->assertDatabaseCount('resolution_photos', 1);
        Storage::disk('local')->assertExists($photo->path);
    }

    public function test_tc13_11_rejected_submission_allows_new_submission(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $this->submit($employee, $report, 'bukti-awal.jpg');
        $prior = $report->resolutions()->sole();
        $prior->update([
            'status' => HazardResolution::STATUS_REJECTED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
        ]);

        $this->get(route('hazards.show', $report))->assertOk()->assertSee('dusk="open-resolution"', false);
        $this->get(route('hazards.resolutions.create', $report))
            ->assertRedirectToRoute('hazards.show', [$report, 'pengajuan' => 1]);
        $this->submit($employee, $report, 'bukti-baru.jpg');

        $new = $report->resolutions()->where('status', HazardResolution::STATUS_PENDING)->sole();
        $photo = $new->photos()->sole();
        $this->assertSame(HazardResolution::STATUS_REJECTED, $prior->refresh()->status);
        $this->assertNotSame($prior->client_request_id, $new->client_request_id);
        $this->assertNotSame($prior->photos()->sole()->path, $photo->path);
        $this->assertSame($employee->id, $new->submitted_by);
        $this->assertSame('bukti-baru.jpg', $photo->original_name);
        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
        Storage::disk('local')->assertExists($photo->path);
    }

    public function test_tc13_12_two_employees_can_submit_to_same_report(): void
    {
        Storage::fake('local');
        $first = User::factory()->create(['role' => 'employee']);
        $second = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();

        $this->submit($first, $report, 'bukti-pertama.jpg');
        auth()->forgetGuards();
        $this->submit($second, $report, 'bukti-kedua.jpg');

        foreach ([[$first, 'bukti-pertama.jpg'], [$second, 'bukti-kedua.jpg']] as [$employee, $filename]) {
            $resolution = $report->resolutions()->where('submitted_by', $employee->id)->sole();
            $photo = $resolution->photos()->sole();
            $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
            $this->assertSame($employee->id, $photo->uploaded_by);
            $this->assertSame($filename, $photo->original_name);
            Storage::disk('local')->assertExists($photo->path);
        }
        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
    }

    public function test_tc13_13_one_employee_can_have_pending_submissions_on_two_reports(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $firstReport = HazardReport::factory()->open()->create();
        $secondReport = HazardReport::factory()->open()->create();

        $this->submit($employee, $firstReport, 'bukti-pertama.jpg');
        $original = $firstReport->resolutions()->sole();
        $originalPhoto = $original->photos()->sole();
        $this->submit($employee, $secondReport, 'bukti-kedua.png');

        $this->assertSame($original->id, $firstReport->resolutions()->sole()->id);
        $this->assertSame($originalPhoto->id, $original->photos()->sole()->id);
        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
        foreach ([[$firstReport, 'bukti-pertama.jpg'], [$secondReport, 'bukti-kedua.png']] as [$report, $filename]) {
            $resolution = $report->resolutions()->sole();
            $photo = $resolution->photos()->sole();
            $this->assertSame($employee->id, $resolution->submitted_by);
            $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
            $this->assertSame($filename, $photo->original_name);
            Storage::disk('local')->assertExists($photo->path);
        }
    }

    public function test_tc13_14_pending_filter_includes_the_report_while_open_filter_excludes_it(): void
    {
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $pendingReport = HazardReport::factory()->open()->create();
        $openReport = HazardReport::factory()->open()->create();
        $this->submit($employee, $pendingReport, 'bukti.jpg');
        $pendingLink = 'href="'.route('hazards.show', $pendingReport).'"';
        $openLink = 'href="'.route('hazards.show', $openReport).'"';

        $detail = $this->get(route('hazards.show', $pendingReport))->assertOk();
        $this->assertSame(1, substr_count($detail->getContent(), 'Menunggu Verifikasi'));
        $this->get(route('hazards.index', ['status' => HazardReport::STATUS_PENDING]))
            ->assertOk()
            ->assertSee($pendingLink, false)
            ->assertDontSee($openLink, false);
        $this->get(route('hazards.index', ['status' => HazardReport::STATUS_OPEN]))
            ->assertOk()
            ->assertSee($openLink, false)
            ->assertDontSee($pendingLink, false);
        $this->assertSame(HazardReport::STATUS_OPEN, $pendingReport->refresh()->status);
    }

    #[TestWith(['hazards.index', 'employee', true, 'amber', 'Menunggu Verifikasi'])]
    #[TestWith(['hazards.mine', 'employee', true, 'amber', 'Menunggu Verifikasi'])]
    #[TestWith(['hazards.index', 'employee', false, 'teal', 'Open'])]
    #[TestWith(['hazards.mine', 'employee', false, 'teal', 'Open'])]
    #[TestWith(['hazards.index', 'admin', true, 'teal', 'Open'])]
    #[TestWith(['hazards.mine', 'admin', true, 'teal', 'Open'])]
    public function test_report_lists_display_pending_resolution_status_for_employees(
        string $routeName,
        string $role,
        bool $hasPendingResolution,
        string $badgeColor,
        string $statusLabel,
    ): void {
        Storage::fake('local');
        $viewer = User::factory()->create(['role' => $role]);
        $report = HazardReport::factory()->open()->create(['reporter_id' => $viewer->id]);
        if ($hasPendingResolution) {
            $resolver = User::factory()->create(['role' => 'employee']);
            $this->submit($resolver, $report, 'bukti.jpg');
        }

        $this->actingAs($viewer)->get(route($routeName))
            ->assertOk()
            ->assertSee('<span class="badge badge-'.$badgeColor.'">'.$statusLabel.'</span>', false);

        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
    }

    private function assertSubmissionForbidden(User $employee, HazardReport $report, ?string $message = null): void
    {
        Storage::fake('local');
        $this->actingAs($employee);
        $detail = $this->get(route('hazards.show', $report))->assertOk()
            ->assertDontSee('dusk="open-resolution"', false)
            ->assertDontSee('id="resolution-dialog"', false);

        if ($message !== null) {
            $detail->assertSee($message);
        }
        $this->get(route('hazards.resolutions.create', $report))->assertForbidden();
        $this->post(route('hazards.resolutions.store', $report), $this->validInput($employee))->assertForbidden();
        $this->assertNothingSaved();
    }

    private function submit(User $employee, HazardReport $report, string $filename): void
    {
        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), $this->validInput($employee, $filename))
            ->assertRedirectToRoute('hazards.show', $report)
            ->assertSessionHas('success', 'Pengajuan berhasil dikirim.');
    }

    /** @return array{department_id: int, client_request_id: string, photo: UploadedFile} */
    private function validInput(User $employee, string $filename = 'bukti.jpg'): array
    {
        return [
            'department_id' => $employee->department_id,
            'client_request_id' => (string) Str::uuid(),
            'photo' => UploadedFile::fake()->image($filename),
        ];
    }

    private function assertNothingSaved(): void
    {
        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
