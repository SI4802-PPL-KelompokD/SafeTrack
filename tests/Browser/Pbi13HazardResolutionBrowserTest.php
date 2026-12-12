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

    private ?int $evidenceReportId = null;

    private ?string $findingPhotoPath = null;

    protected function tearDown(): void
    {
        try {
            if ($this->evidenceReportId !== null) {
                HazardResolution::query()->where('hazard_report_id', $this->evidenceReportId)->with('photos')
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

    #[TestWith([false, 'jpg', 'image/jpeg'])]
    #[TestWith([true, 'png', 'image/png'])]
    public function test_tc13_01_and_02_employee_submits_evidence_and_sees_it_after_reload(bool $isHse, string $extension, string $mime): void
    {
        $reporter = User::factory()->create(['name' => 'Pelapor K3']);
        $departmentId = DB::table('departments')->insertGetId([
            'code' => $isHse ? 'HSE' : 'OPS',
            'name' => $isHse ? 'Departemen HSE' : 'Departemen Operasional',
            'is_hse' => $isHse,
        ]);
        $employee = User::factory()->create([
            'name' => $isHse ? 'Karyawan HSE' : 'Karyawan Operasional',
            'department_id' => $departmentId,
        ]);
        $report = HazardReport::factory()->open()->create([
            'title' => 'Palang akses kendaraan rusak',
            'description' => 'Palang rusak dan menghalangi kendaraan yang melintas.',
            'immediate_action' => 'Akses dialihkan ke jalur sebelah.',
            'reporter_id' => $reporter->id,
        ]);
        $this->evidenceReportId = $report->id;
        $file = $this->fixture('bukti.'.$extension);
        $this->findingPhotoPath = 'hazard-reports/'.Str::uuid().'.'.$extension;
        Storage::disk('local')->put($this->findingPhotoPath, File::get($file));
        $findingPhoto = HazardPhoto::create([
            'hazard_report_id' => $report->id, 'uploaded_by' => $reporter->id, 'disk' => 'local',
            'path' => $this->findingPhotoPath, 'original_name' => 'temuan.'.$extension,
            'mime_type' => $mime, 'size_bytes' => File::size($file),
        ]);
        $startedAt = now()->startOfSecond();

        $this->browse(function (Browser $browser) use ($employee, $report, $findingPhoto, $file, $mime, $startedAt, $isHse): void {
            $this->openForm($browser, $employee, $report)
                ->assertSeeIn('#resolution-dialog h2', 'Ajukan Penyelesaian')
                ->assertSeeIn('.hazard-resolution-summary', $report->title)
                ->assertSeeIn('.hazard-resolution-summary', $report->location)
                ->assertAttribute('.hazard-resolution-summary img', 'src', route('hazards.photos.show', [$report, $findingPhoto]))
                ->assertSeeIn('@resolution-form', 'Departemen Penyelesai')
                ->assertSeeIn('@resolution-form', 'Foto Bukti Penyelesaian')
                ->assertSeeIn('@resolution-form', 'Ambil Foto')
                ->assertSeeIn('@resolution-form', 'Pilih dari Galeri')
                ->assertAttribute('#resolution-camera', 'capture', 'environment')
                ->assertMissing('input[name="submitted_by"]')
                ->assertMissing('input[name="submitted_at"]');

            $input = $isHse ? '#resolution-camera' : '#resolution-gallery';
            $browser->select('department_id', (string) $employee->department_id)
                ->attach($input, $file)
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', basename($file));
            $this->evidence($browser, 'form');

            if (! $isHse) {
                $browser->click('#resolution-change-photo')->waitUntilMissing('#resolution-photo-preview:not([hidden])')
                    ->attach($input, $file)->waitFor('#resolution-photo-preview');
            }

            $browser
                ->click('@submit-resolution')
                ->waitForText('Pengajuan berhasil dikirim.')
                ->assertPathIs(route('hazards.show', $report, absolute: false));
            $this->evidence($browser, 'terkirim');

            $resolution = HazardResolution::sole();
            $photo = $resolution->photos()->sole();
            $this->assertSame($report->id, $resolution->hazard_report_id);
            $this->assertSame($employee->id, $resolution->submitted_by);
            $this->assertSame($employee->department_id, $resolution->department_id);
            $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
            $this->assertTrue($resolution->submitted_at->betweenIncluded($startedAt, now()));
            $this->assertSame($mime, $photo->mime_type);
            Storage::disk('local')->assertExists($photo->path);

            $submission = '@resolution-'.$resolution->id;
            $browser->refresh()->waitFor($submission)
                ->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertSeeIn($submission, 'Menunggu Verifikasi')
                ->assertSeeIn($submission, $employee->name)
                ->assertSeeIn($submission, $employee->department->name)
                ->assertSeeIn($submission, IdFormat::dateTime($resolution->submitted_at))
                ->assertSeeIn($submission, 'Lihat foto bukti')
                ->assertAttribute($submission.' a', 'href', route('hazards.resolution-photos.show', [$report, $photo]));
            $browser->script('window.scrollTo(0, 0);');
            $this->evidence($browser, 'detail');

            $browser->visitRoute('hazards.index')
                ->waitFor('@report-detail-'.$report->id)
                ->assertSeeIn('.hazard-list tbody', 'Menunggu Verifikasi');
        });
    }

    #[TestWith(['missing_department', '#department-error', 'Departemen penyelesai wajib dipilih.'])]
    #[TestWith(['unknown_department', '#department-error', 'Departemen penyelesai tidak tersedia.'])]
    #[TestWith(['missing_photo', '#photo-error', 'Foto bukti wajib diunggah.'])]
    #[TestWith(['bukti.pdf', '#photo-error', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'])]
    #[TestWith(['palsu.jpg', '#photo-error', 'Foto bukti harus berupa gambar JPG atau PNG yang valid.'])]
    public function test_tc13_07_and_08_modal_displays_validation(string $scenario, string $selector, string $message): void
    {
        $employee = User::factory()->create();
        $report = HazardReport::factory()->open()->create();

        $this->browse(function (Browser $browser) use ($employee, $report, $scenario, $selector, $message): void {
            $this->openForm($browser, $employee, $report);

            if ($scenario === 'unknown_department') {
                $browser->script('document.querySelector("#department_id").add(new Option("Tidak tersedia", "999999"));');
                $browser->select('department_id', '999999');
            } elseif ($scenario !== 'missing_department') {
                $browser->select('department_id', (string) $employee->department_id);
            }

            if ($scenario !== 'missing_photo') {
                $file = match ($scenario) {
                    'bukti.pdf', 'palsu.jpg' => $this->fixture($scenario, "%PDF-1.7\n"),
                    default => $this->fixture('bukti.jpg'),
                };
                $browser->attach('#resolution-gallery', $file);
                if (in_array($scenario, ['bukti.pdf', 'palsu.jpg'], true)) {
                    $browser->waitFor('#photo-error');
                } else {
                    $browser->waitFor('#resolution-photo-preview');
                }
            }

            $browser->click('@submit-resolution')->waitFor($selector)
                ->assertPathIs(route('hazards.show', $report, absolute: false))
                ->assertSeeIn($selector, $message);
            $this->evidence($browser);
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_tc13_09_cancel_returns_to_detail_without_saving(): void
    {
        $employee = User::factory()->create();
        $report = HazardReport::factory()->open()->create();
        $file = $this->fixture('bukti.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $file): void {
            $this->openForm($browser, $employee, $report)
                ->select('department_id', (string) $employee->department_id)
                ->attach('#resolution-gallery', $file)
                ->waitFor('#resolution-photo-preview')
                ->click('@cancel-resolution')
                ->waitUntilMissing('#resolution-dialog[open]')
                ->assertPathIs(route('hazards.show', $report, absolute: false))
                ->assertDontSee('Pengajuan berhasil dikirim.');
            $browser->click('@open-resolution')->waitFor('@resolution-form')
                ->assertSelected('department_id', '')
                ->assertMissing('#resolution-photo-preview:not([hidden])');
            $browser->click('@cancel-resolution')->waitUntilMissing('#resolution-dialog[open]');
            $this->evidence($browser);
        });

        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_camera_capture_previews_a_jpeg_and_stops_the_camera(): void
    {
        $employee = User::factory()->create();
        $report = HazardReport::factory()->open()->create();

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $browser->resize(390, 844);
            $this->openForm($browser, $employee, $report);
            $browser->click('#resolution-take-photo')
                ->waitUntilEnabled('#resolution-capture');
            $browser->script('window.testCameraTrack = document.querySelector("#resolution-camera-preview video").srcObject.getVideoTracks()[0];');
            $browser->click('#resolution-capture')
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', 'foto-penyelesaian.jpg')
                ->assertScript('window.testCameraTrack.readyState', 'ended')
                ->assertMissing('#resolution-camera-preview:not([hidden])');
            $this->evidence($browser, 'preview-kamera');
            $browser->click('@cancel-resolution')->waitUntilMissing('#resolution-dialog[open]');
        });

        $this->assertDatabaseCount('penyelesaian', 0);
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

    private function fixture(string $name, ?string $content = null): string
    {
        $directory = storage_path('app/dusk-fixtures');
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.Str::uuid().'-'.$name;
        if ($content === null) {
            $image = UploadedFile::fake()->image($name, 240, 180);
            $content = File::get($image->getPathname());
        }
        File::put($path, $content);
        $this->fixtures[] = $path;

        return $path;
    }
}
