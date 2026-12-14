<?php

namespace Tests\Browser;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DuskTestCase;

class Pbi13HazardResolutionBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    protected array $additionalBrowserArguments = [
        '--use-fake-device-for-media-stream',
        '--use-fake-ui-for-media-stream',
    ];

    /** @var list<string> */
    private array $fixtures = [];

    /** @var list<int> */
    private array $reportIds = [];

    private ?string $findingPhotoPath = null;

    protected function tearDown(): void
    {
        try {
            if ($this->reportIds !== []) {
                HazardResolution::query()->whereIn('hazard_report_id', $this->reportIds)->with('photos')
                    ->each(function (HazardResolution $resolution): void {
                        foreach ($resolution->photos as $photo) {
                            Storage::disk($photo->disk)->delete($photo->path);
                        }
                    });
            }
        } finally {
            if ($this->findingPhotoPath !== null) {
                Storage::disk('local')->delete($this->findingPhotoPath);
            }
            File::delete($this->fixtures);
            parent::tearDown();
        }
    }

    #[TestWith([false], 'non-HSE')]
    #[TestWith([true], 'HSE')]
    public function test_tc13_01_employee_can_open_form_with_read_only_account_department(bool $isHse): void
    {
        $departmentId = DB::table('departments')->insertGetId([
            'code' => $isHse ? 'HSE' : 'OPS',
            'name' => $isHse ? 'Departemen HSE' : 'Departemen Operasional',
            'is_hse' => $isHse,
            'is_active' => true,
        ]);
        $employee = User::factory()->create(['department_id' => $departmentId]);
        $report = $this->openReport();
        $file = $this->fixture('temuan.jpg');
        $this->findingPhotoPath = 'hazard-reports/'.Str::uuid().'.jpg';
        Storage::disk('local')->put($this->findingPhotoPath, File::get($file));
        $photo = HazardPhoto::create([
            'hazard_report_id' => $report->id,
            'uploaded_by' => $report->reporter_id,
            'disk' => 'local',
            'path' => $this->findingPhotoPath,
            'original_name' => 'temuan.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => File::size($file),
        ]);

        $this->browse(function (Browser $browser) use ($employee, $report, $photo): void {
            $this->openForm($browser, $employee, $report)
                ->assertSeeIn('.hazard-resolution-summary', $report->title)
                ->assertSeeIn('.hazard-resolution-summary', $report->location)
                ->assertAttribute('.hazard-resolution-summary img', 'src', route('hazards.photos.show', [$report, $photo]))
                ->assertSeeIn('@resolution-form', 'Departemen Penyelesai')
                ->assertSeeIn('@resolution-form', 'Ambil Foto')
                ->assertSeeIn('@resolution-form', 'Pilih dari Galeri')
                ->assertMissing('input[name="submitted_by"]')
                ->assertMissing('input[name="submitted_at"]')
                ->assertInputValue('#resolution-department', $employee->department->name)
                ->assertScript('document.querySelector("#resolution-department").readOnly', true)
                ->assertMissing('@resolution-form [name="department_id"]');
        });
    }

    #[TestWith(['jpg', 'image/jpeg'], 'JPG diganti')]
    #[TestWith(['png', 'image/png'], 'PNG')]
    public function test_tc13_02_jpg_or_png_submission_saves_only_the_final_photo(string $extension, string $mime): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();
        $finalFile = $this->fixture('bukti-akhir.'.$extension);
        $originalFile = $extension === 'jpg' ? $this->fixture('bukti-awal.jpg', width: 120) : null;
        $startedAt = now()->startOfSecond();

        $this->browse(function (Browser $browser) use ($employee, $report, $finalFile, $originalFile, $mime, $startedAt): void {
            $this->openForm($browser, $employee, $report);
            $this->assertAccountDepartment($browser, $employee);

            if ($originalFile !== null) {
                $this->attachPhoto($browser, $originalFile);
                $browser->click('#resolution-change-photo')->waitUntilMissing('#resolution-photo-preview:not([hidden])');
            }

            $this->attachPhoto($browser, $finalFile);
            $this->submitForm($browser, $report);
            $this->evidence($browser, 'konfirmasi');

            $resolution = $report->resolutions()->sole();
            $photo = $resolution->photos()->sole();
            $this->assertSame($employee->id, $resolution->submitted_by);
            $this->assertSame($employee->department_id, $resolution->department_id);
            $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
            $this->assertTrue($resolution->submitted_at->betweenIncluded($startedAt, now()));
            $this->assertSame($mime, $photo->mime_type);
            $this->assertStoredPhoto($resolution, $finalFile);

            $browser->refresh();
            $this->assertEvidenceOnDetail($browser, $report, $resolution);
            $browser->assertSeeIn('@resolution-'.$resolution->id, $employee->name)
                ->assertSeeIn('@resolution-'.$resolution->id, $employee->department->name)
                ->assertSeeIn('@resolution-'.$resolution->id, IdFormat::dateTime($resolution->submitted_at));
            $this->evidence($browser, 'detail-setelah-muat-ulang');
        });
    }

    public function test_tc13_03_camera_capture_stops_stream_and_submits_jpg(): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $browser->resize(390, 844);
            $this->openForm($browser, $employee, $report);
            $this->assertAccountDepartment($browser, $employee);
            $browser->click('#resolution-take-photo')->waitUntilEnabled('#resolution-capture');
            $browser->script('window.testCameraTrack = document.querySelector("#resolution-camera-preview video").srcObject.getVideoTracks()[0];');
            $browser->click('#resolution-capture')
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', 'foto-penyelesaian.jpg')
                ->assertScript('window.testCameraTrack.readyState', 'ended')
                ->assertMissing('#resolution-camera-preview:not([hidden])');
            $this->evidence($browser, 'pratinjau-kamera');

            $this->submitForm($browser, $report);
            $resolution = $report->resolutions()->sole();
            $photo = $resolution->photos()->sole();
            $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
            $this->assertSame('foto-penyelesaian.jpg', $photo->original_name);
            $this->assertSame('image/jpeg', $photo->mime_type);
            Storage::disk($photo->disk)->assertExists($photo->path);
            $this->assertEvidenceOnDetail($browser, $report, $resolution);
        });
    }

    public function test_tc13_04_own_report_hides_resolution_form(): void
    {
        $employee = User::factory()->create();
        $report = HazardReport::factory()->open()->create(['reporter_id' => $employee->id]);

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $this->assertFormUnavailable($browser, $employee, $report, 'Pelapor tidak dapat menyelesaikan laporannya sendiri.');
            $browser->pause(4000);
            $this->evidence($browser, 'laporan-sendiri');
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
    }

    public function test_tc13_05_closed_report_hides_resolution_form(): void
    {
        $employee = User::factory()->create();
        $report = HazardReport::factory()->closed()->create();

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $this->assertFormUnavailable($browser, $employee, $report);
            $browser->assertSeeIn('@report-resolution-status', 'Selesai');
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
    }

    public function test_tc13_06_guest_opening_resolution_form_is_redirected_to_login(): void
    {
        $report = $this->openReport();

        $this->browse(function (Browser $browser) use ($report): void {
            $browser->visitRoute('hazards.resolutions.create', $report)
                ->waitForLocation(route('login', absolute: false))
                ->waitFor('input[type="password"]')
                ->assertMissing('@resolution-form');
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
    }

    public function test_tc13_07_inactive_account_department_prevents_opening_the_form(): void
    {
        $report = $this->openReport();
        $departmentId = DB::table('departments')->insertGetId([
            'code' => 'INACTIVE',
            'name' => 'Departemen Nonaktif',
            'is_active' => false,
        ]);
        $employee = User::factory()->create(['department_id' => $departmentId]);

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $browser->loginAs($employee)
                ->visitRoute('hazards.show', $report)
                ->waitFor('.hazard-heading')
                ->assertMissing('@open-resolution')
                ->assertMissing('@resolution-form')
                ->assertSeeIn('.hazard-heading', 'Departemen pada akun Anda tidak tersedia atau tidak aktif.');
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
    }

    #[TestWith([null, 'Foto bukti wajib diunggah.'], 'foto kosong')]
    #[TestWith(['bukti.pdf', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'], 'PDF')]
    #[TestWith(['palsu.jpg', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'], 'JPG palsu')]
    public function test_tc13_08_invalid_upload_displays_photo_error(?string $filename, string $message): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();
        $correctedFile = $this->fixture('bukti-valid.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $filename, $message, $correctedFile): void {
            $this->openForm($browser, $employee, $report);
            $this->assertAccountDepartment($browser, $employee);

            if ($filename !== null) {
                $browser->attach('#resolution-gallery', $this->fixture($filename, "%PDF-1.7\n"))
                    ->waitFor('#photo-error');
            }

            $browser->click('@submit-resolution')
                ->waitFor('#photo-error')
                ->assertPathIs(route('hazards.show', $report, absolute: false))
                ->assertSeeIn('#photo-error', $message);
            $this->evidence($browser, 'validasi-foto');

            $this->attachPhoto($browser, $correctedFile);
            $browser->assertMissing('#photo-error:not([hidden])');
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
    }

    public function test_tc13_09_cancel_clears_photo_and_retains_department_without_saving(): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();
        $file = $this->fixture('bukti.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $file): void {
            $this->openForm($browser, $employee, $report);
            $this->assertAccountDepartment($browser, $employee);
            $this->attachPhoto($browser, $file);
            $browser->click('@cancel-resolution')
                ->waitUntilMissing('#resolution-dialog[open]')
                ->assertPathIs(route('hazards.show', $report, absolute: false))
                ->assertDontSee('Pengajuan berhasil dikirim.');
            $browser->click('@open-resolution')->waitFor('@resolution-form')
                ->assertMissing('#resolution-photo-preview:not([hidden])')
                ->assertInputValue('#resolution-department', $employee->department->name);
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    #[TestWith([HazardResolution::STATUS_PENDING, 'Menunggu Verifikasi'], 'pending')]
    #[TestWith([HazardResolution::STATUS_ACCEPTED, 'Disetujui'], 'accepted')]
    public function test_tc13_10_existing_pending_or_accepted_submission_hides_the_form(string $status, string $label): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();
        $file = $this->fixture('bukti-awal.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $file, $status, $label): void {
            $this->openForm($browser, $employee, $report);
            $this->attachPhoto($browser, $file);
            $this->submitForm($browser, $report);
            $prior = $report->resolutions()->sole();
            $prior->update(['status' => $status]);

            $this->assertFormUnavailable($browser, $employee, $report, 'Anda sudah mengajukan penyelesaian.');
            $browser->waitFor('@resolution-'.$prior->id)
                ->assertSeeIn('@resolution-'.$prior->id, $label);
            $this->assertStoredPhoto($prior, $file);
        });

        $this->assertDatabaseCount('penyelesaian', 1);
        $this->assertDatabaseCount('resolution_photos', 1);
    }

    public function test_tc13_11_employee_can_resubmit_after_rejection(): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();
        $initialFile = $this->fixture('bukti-awal.jpg', width: 120);
        $replacementFile = $this->fixture('bukti-baru.jpg');
        $reviewer = User::factory()->create(['role' => 'admin']);

        $this->browse(function (Browser $browser) use ($employee, $report, $initialFile, $replacementFile, $reviewer): void {
            $this->openForm($browser, $employee, $report);
            $this->attachPhoto($browser, $initialFile);
            $this->submitForm($browser, $report);
            $prior = $report->resolutions()->sole();
            $prior->update([
                'status' => HazardResolution::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
            ]);

            $this->openForm($browser, $employee, $report);
            $this->attachPhoto($browser, $replacementFile);
            $this->submitForm($browser, $report);

            $new = $report->resolutions()->where('status', HazardResolution::STATUS_PENDING)->sole();
            $this->assertEvidenceOnDetail($browser, $report, $new);
            $browser->assertSeeIn('@resolution-'.$prior->id, 'Ditolak');
            $this->assertStoredPhoto($prior, $initialFile);
            $this->assertStoredPhoto($new, $replacementFile);
        });

        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
    }

    public function test_tc13_12_two_employees_can_submit_separate_photos_on_the_same_report(): void
    {
        $first = User::factory()->create(['name' => 'Karyawan Pertama']);
        $second = User::factory()->create(['name' => 'Karyawan Kedua']);
        $report = $this->openReport();
        $firstFile = $this->fixture('bukti-pertama.jpg', width: 120);
        $secondFile = $this->fixture('bukti-kedua.png');

        $this->browse(function (Browser $browser) use ($first, $second, $report, $firstFile, $secondFile): void {
            foreach ([[$first, $firstFile], [$second, $secondFile]] as [$employee, $file]) {
                $this->openForm($browser, $employee, $report);
                $this->attachPhoto($browser, $file);
                $this->submitForm($browser, $report);
                $browser->logout();
            }

            $browser->loginAs($second)->visitRoute('hazards.show', $report);
            foreach ([[$first, $firstFile], [$second, $secondFile]] as [$employee, $file]) {
                $resolution = $report->resolutions()->where('submitted_by', $employee->id)->sole();
                $this->assertEvidenceOnDetail($browser, $report, $resolution);
                $browser->assertSeeIn('@resolution-'.$resolution->id, $employee->name);
                $this->assertStoredPhoto($resolution, $file);
            }
        });

        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
    }

    public function test_tc13_13_pending_submission_does_not_block_another_report(): void
    {
        $employee = User::factory()->create();
        $reportA = $this->openReport();
        $reportB = $this->openReport();
        $fileA = $this->fixture('bukti-laporan-a.jpg', width: 120);
        $fileB = $this->fixture('bukti-laporan-b.png');

        $this->browse(function (Browser $browser) use ($employee, $reportA, $reportB, $fileA, $fileB): void {
            $this->openForm($browser, $employee, $reportA);
            $this->assertAccountDepartment($browser, $employee);
            $this->attachPhoto($browser, $fileA);
            $this->submitForm($browser, $reportA);
            $originalSubmission = $reportA->resolutions()->sole();

            $this->openForm($browser, $employee, $reportB);
            $this->assertAccountDepartment($browser, $employee);
            $this->attachPhoto($browser, $fileB);
            $this->submitForm($browser, $reportB);

            $submissionA = $reportA->resolutions()->sole();
            $submissionB = $reportB->resolutions()->sole();
            $this->assertTrue($submissionA->is($originalSubmission));

            foreach ([[$reportA, $submissionA, $fileA], [$reportB, $submissionB, $fileB]] as [$report, $submission, $file]) {
                $this->assertSame(HazardResolution::STATUS_PENDING, $submission->status);
                $this->assertSame($employee->id, $submission->submitted_by);
                $this->assertStoredPhoto($submission, $file);
                $browser->visitRoute('hazards.show', $report);
                $this->assertEvidenceOnDetail($browser, $report, $submission);
            }
        });
    }

    public function test_tc13_14_pending_badge_and_filter_leave_report_open_in_database(): void
    {
        $employee = User::factory()->create();
        $report = $this->openReport();
        $file = $this->fixture('bukti.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $file): void {
            $this->openForm($browser, $employee, $report);
            $this->assertAccountDepartment($browser, $employee);
            $this->attachPhoto($browser, $file);
            $this->submitForm($browser, $report);
            $browser->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertScript('Array.from(document.querySelectorAll(".hazard-badges .badge")).filter(badge => !badge.textContent.trim().startsWith("Risiko ")).length', 1);

            $rowLink = '@report-detail-'.$report->id;
            $statusBadge = '.hazard-list tbody td:nth-last-child(3) .badge';
            $browser->visitRoute('hazards.index')
                ->waitFor($rowLink)
                ->assertSeeIn($statusBadge, 'Menunggu Verifikasi');

            $browser->click('.hazard-filter-toggle')
                ->select('status', HazardReport::STATUS_PENDING)
                ->click('.hazard-filter-actions button')
                ->waitFor($rowLink)
                ->assertQueryStringHas('status', HazardReport::STATUS_PENDING)
                ->assertSeeIn($statusBadge, 'Menunggu Verifikasi')
                ->assertScript('document.querySelectorAll(".hazard-list tbody td:nth-last-child(3) .badge").length', 1);
            $this->evidence($browser, 'filter-menunggu-verifikasi');

            $browser->click('.hazard-filter-toggle')
                ->select('status', HazardReport::STATUS_OPEN)
                ->click('.hazard-filter-actions button')
                ->waitForText('Belum ada laporan')
                ->assertQueryStringHas('status', HazardReport::STATUS_OPEN)
                ->assertMissing($rowLink);
        });

        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
    }

    private function openReport(): HazardReport
    {
        $report = HazardReport::factory()->open()->create();
        $this->reportIds[] = $report->id;

        return $report;
    }

    private function assertAccountDepartment(Browser $browser, User $employee): void
    {
        $browser->assertInputValue('#resolution-department', $employee->department->name);
    }

    private function assertFormUnavailable(Browser $browser, User $employee, HazardReport $report, ?string $reason = null): void
    {
        $browser->loginAs($employee)
            ->visitRoute('hazards.show', $report)
            ->waitFor('.hazard-heading')
            ->assertMissing('@open-resolution')
            ->assertMissing('@resolution-form');

        if ($reason !== null) {
            $browser->assertSeeIn('.hazard-heading', $reason);
        }
    }

    private function attachPhoto(Browser $browser, string $file): void
    {
        $browser->attach('#resolution-gallery', $file)
            ->waitFor('#resolution-photo-preview')
            ->assertSeeIn('#resolution-photo-preview', basename($file));
    }

    private function submitForm(Browser $browser, HazardReport $report): void
    {
        $browser->click('@submit-resolution')
            ->waitForText('Pengajuan berhasil dikirim.')
            ->assertPathIs(route('hazards.show', $report, absolute: false));
    }

    private function assertStoredPhoto(HazardResolution $resolution, string $file): void
    {
        $photo = $resolution->photos()->sole();

        $this->assertSame(basename($file), $photo->original_name);
        $this->assertSame(hash_file('sha256', $file), hash('sha256', Storage::disk($photo->disk)->get($photo->path)));
    }

    private function assertEvidenceOnDetail(Browser $browser, HazardReport $report, HazardResolution $resolution): void
    {
        $submission = '@resolution-'.$resolution->id;
        $photoUrl = route('hazards.resolution-photos.show', [$report, $resolution->photos()->sole()]);
        $browser->waitFor($submission)
            ->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
            ->assertSeeIn($submission, 'Menunggu Verifikasi')
            ->assertAttribute($submission.' a', 'href', $photoUrl)
            ->assertAttribute($submission.' img', 'src', $photoUrl)
            ->scrollIntoView($submission.' img')
            ->waitUntil('Array.from(document.images).some(image => image.src === '.json_encode($photoUrl).' && image.complete && image.naturalWidth > 0)');
    }

    private function openForm(Browser $browser, User $employee, HazardReport $report): Browser
    {
        return $browser->loginAs($employee)
            ->visitRoute('hazards.index')
            ->waitFor('@report-detail-'.$report->id)
            ->click('@report-detail-'.$report->id)
            ->waitFor('@open-resolution')
            ->click('@open-resolution')
            ->waitFor('@resolution-form')
            ->assertPathIs(route('hazards.show', $report, absolute: false));
    }

    private function fixture(string $name, ?string $content = null, int $width = 240): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.Str::uuid().'-'.$name;
        if ($content === null) {
            $image = UploadedFile::fake()->image($name, $width, 180);
            $content = File::get($image->getPathname());
        }
        File::put($path, $content);
        $this->fixtures[] = $path;

        return $path;
    }
}
