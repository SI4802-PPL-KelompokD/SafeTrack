<?php

namespace Tests\Browser;

use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DuskTestCase;

class Pbi15HazardResolutionBrowserTest extends DuskTestCase
{
    /** @var list<User> */
    private array $fixtureUsers = [];

    private ?HazardReport $report = null;

    private ?string $uploadPath = null;

    protected function tearDown(): void
    {
        try {
            if ($this->report !== null) {
                foreach ($this->report->resolutions()->with('photos')->get() as $resolution) {
                    foreach ($resolution->photos as $photo) {
                        Storage::disk($photo->disk)->delete($photo->path);
                    }
                    $resolution->photos()->delete();
                    $resolution->delete();
                }

                $this->report->histories()->delete();
                DB::table('audit_logs')->where('entity_type', 'hazard_report')->where('entity_id', $this->report->id)->delete();
                $this->report->forceDelete();
            }

            foreach ($this->fixtureUsers as $user) {
                $user->notifications()->delete();
                DB::table('user_sessions')->where('user_id', $user->id)->delete();
                $user->sapEntries()->delete();
                $user->sapMonthlySummaries()->delete();
                DB::table('sap_log_perhitungan')->where('user_id', $user->id)->delete();
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }
        } finally {
            if ($this->uploadPath !== null) {
                Storage::disk('local')->delete($this->uploadPath);
            }
            parent::tearDown();
        }
    }

    #[TestWith(['jpg', 'image/jpeg'])]
    #[TestWith(['png', 'image/png'])]
    public function test_ts15_01_tc15_01_admin_sees_submission_and_loaded_pbi13_photo(string $extension, string $mime): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $file = $this->evidenceImage($extension);
        $uploadPath = $file->storeAs('dusk-pbi15/uploads', Str::uuid().'.'.$extension, 'local');
        $this->assertIsString($uploadPath);
        $this->uploadPath = $uploadPath;

        $this->browse(function (Browser $browser) use ($admin, $employee, $report, $uploadPath, $mime): void {
            $browser->loginAs($employee)->visitRoute('hazards.show', $report)
                ->waitFor('@open-resolution')->click('@open-resolution')
                ->waitFor('@resolution-form');
            $this->pauseForObservation($browser);
            $browser->select('department_id', (string) $employee->department_id)
                ->attach('#resolution-gallery', Storage::disk('local')->path($uploadPath))
                ->waitFor('#resolution-photo-preview:not([hidden])');
            $this->pauseForObservation($browser);
            $browser->click('@submit-resolution')->waitForText('Pengajuan berhasil dikirim.');
            $this->pauseForObservation($browser);
            $resolution = $report->resolutions()->sole();
            $photo = $resolution->photos()->sole();
            $this->assertSame($mime, $photo->mime_type);

            $card = '#pengajuan-'.$resolution->id;
            $browser->loginAs($admin)->visitRoute('hazards.index')
                ->waitFor('@report-detail-'.$report->id)->click('@report-detail-'.$report->id)
                ->waitFor($card)->scrollIntoView($card.' img')
                ->waitUntil("document.querySelector('$card img').naturalWidth > 0")
                ->assertSeeIn($card, 'Menunggu Verifikasi')
                ->assertSeeIn($card, $employee->name)
                ->assertSeeIn($card, $employee->department->name)
                ->assertSeeIn($card, IdFormat::dateTime($resolution->submitted_at))
                ->assertAttribute($card.' img', 'src', route('hazards.resolution-photos.show', [$report, $photo]))
                ->assertSeeLink('Lihat foto bukti')
                ->assertVisible('@verify-resolution-'.$resolution->id);
            $this->evidence($browser, 'detail-foto');
            $this->pauseForObservation($browser);
        });
    }

    #[TestWith(['accepted', 'Disetujui', 'Bukti perbaikan sesuai.'])]
    #[TestWith(['rejected', 'Ditolak', 'Bukti belum menunjukkan hasil perbaikan.'])]
    public function test_ts15_02_tc15_02_tc15_03_tc15_04_saves_decision_and_shows_result_on_reload(
        string $decision,
        string $label,
        string $notes,
    ): void {
        [$admin, $employee, $report] = $this->fixture();
        $resolution = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($admin, $report, $resolution, $decision, $label, $notes): void {
            $form = $this->openVerificationForm($browser, $admin, $report, $resolution);
            $browser->within($form, function (Browser $form) use ($decision, $notes): void {
                $form->assertSee('Valid')->assertSee('Tidak Valid')->assertSeeLink('Batal')
                    ->select('decision', $decision)->assertSelected('decision', $decision)
                    ->type('review_notes', $notes);
            });
            $this->evidence($browser, 'form');
            $this->pauseForObservation($browser);
            $browser->click($form.' button[type="submit"]')->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.');
            $this->pauseForObservation($browser);

            $result = $resolution->refresh();
            $this->assertSame($decision, $result->status);
            $this->assertSame($notes, $result->review_notes);
            $this->assertSame($admin->id, $result->reviewed_by);
            $this->assertNotNull($result->reviewed_at);

            $card = '#pengajuan-'.$resolution->id;
            $browser->refresh()->waitFor($card)->scrollIntoView($card)
                ->assertSeeIn($card, $label)->assertSeeIn($card, $notes)
                ->assertSeeIn($card, $admin->name)
                ->assertSeeIn($card, IdFormat::dateTime($result->reviewed_at))
                ->assertMissing('@verify-resolution-'.$resolution->id)
                ->assertMissing($form)
                ->assertSeeIn('.page-head', 'Open')->assertSeeLink('Ubah Status');
            $this->evidence($browser, 'hasil-muat-ulang');
            $this->pauseForObservation($browser);
        });

        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->closed_at);
        $this->assertSame(0, $report->histories()->count());
    }

    #[TestWith(['accepted'])]
    #[TestWith(['rejected'])]
    public function test_ts15_03_tc15_05_empty_reason_shows_server_validation_and_keeps_pending(string $decision): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $resolution = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($admin, $report, $resolution, $decision): void {
            $form = $this->openVerificationForm($browser, $admin, $report, $resolution);
            $browser->within($form, fn (Browser $form) => $form->select('decision', $decision)->type('review_notes', '   '));
            $this->pauseForObservation($browser);
            $browser->click($form.' button[type="submit"]')
                ->waitForTextIn($form, 'Alasan verifikasi wajib diisi.')
                ->assertAttribute($form.' textarea', 'aria-invalid', 'true')
                ->within($form, fn (Browser $form) => $form->assertSelected('decision', $decision));
            $this->evidence($browser, 'pesan-validasi');
            $this->pauseForObservation($browser);
        });

        $this->assertSame('pending', $resolution->refresh()->status);
        $this->assertNull($resolution->reviewed_by);
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    public function test_ts15_06_tc15_16_cancel_discards_form_input(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $resolution = $this->pendingSubmission($report, $employee);
        $reportBefore = $report->refresh()->getRawOriginal();
        $submissionBefore = $resolution->refresh()->getRawOriginal();

        $this->browse(function (Browser $browser) use ($admin, $report, $resolution): void {
            $form = $this->openVerificationForm($browser, $admin, $report, $resolution);
            $browser->within($form, function (Browser $form): void {
                $form->select('decision', 'accepted')->type('review_notes', 'Keputusan belum disimpan.');
            });
            $this->evidence($browser, 'sebelum-batal');
            $this->pauseForObservation($browser);

            $browser->within($form, fn (Browser $form) => $form->clickLink('Batal'))
                ->waitUntilMissing($form)->assertPathIs(route('hazards.show', $report, absolute: false))
                ->assertSeeIn('#pengajuan-'.$resolution->id, 'Menunggu Verifikasi')
                ->assertVisible('@verify-resolution-'.$resolution->id)
                ->assertDontSee('Hasil verifikasi penyelesaian berhasil disimpan.');
            $this->evidence($browser, 'sesudah-batal');
            $this->pauseForObservation($browser);
        });

        $this->assertSame($submissionBefore, $resolution->refresh()->getRawOriginal());
        $this->assertSame($reportBefore, $report->refresh()->getRawOriginal());
    }

    private function openVerificationForm(Browser $browser, User $admin, HazardReport $report, HazardResolution $resolution): string
    {
        $form = '@verification-form-'.$resolution->id;
        $browser->loginAs($admin)->visitRoute('hazards.show', $report)
            ->waitFor('@verify-resolution-'.$resolution->id);
        $this->pauseForObservation($browser);
        $browser->click('@verify-resolution-'.$resolution->id)
            ->waitFor($form)->scrollIntoView($form);
        $this->pauseForObservation($browser);

        return $form;
    }

    private function pauseForObservation(Browser $browser): void
    {
        $milliseconds = (int) env('DUSK_PBI15_STEP_MS', config('dusk.headless') ? 0 : 1500);

        $browser->pauseIf($milliseconds > 0, $milliseconds);
    }

    /** @return array{User, User, HazardReport} */
    private function fixture(): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Pemeriksa PBI-15']);
        $employee = User::factory()->create(['role' => 'employee', 'name' => 'Karyawan Penyelesai PBI-15']);
        $reporter = User::factory()->create();
        $this->fixtureUsers = [$admin, $employee, $reporter];
        $this->report = HazardReport::factory()->open()->create([
            'reporter_id' => $reporter->id,
            'title' => 'Pelindung mesin produksi perlu diperbaiki',
            'location' => 'Area Produksi A',
        ]);

        return [$admin, $employee, $this->report];
    }

    private function pendingSubmission(HazardReport $report, User $employee): HazardResolution
    {
        $resolution = $report->resolutions()->create([
            'submitted_by' => $employee->id,
            'department_id' => $employee->department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => '',
            'status' => HazardResolution::STATUS_PENDING,
            'submitted_at' => now(),
        ]);
        $file = $this->evidenceImage('png');
        $path = $file->store('dusk-pbi15', 'local');
        $this->assertIsString($path);
        $resolution->photos()->create([
            'uploaded_by' => $employee->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
        ]);

        return $resolution;
    }

    private function evidenceImage(string $extension): UploadedFile
    {
        $image = imagecreatetruecolor(240, 180);
        $background = imagecolorallocate($image, 226, 232, 240);
        $ink = imagecolorallocate($image, 15, 42, 74);
        imagefill($image, 0, 0, $background);
        imagerectangle($image, 14, 14, 225, 165, $ink);
        imagestring($image, 5, 39, 62, 'BUKTI UJI PBI-15', $ink);
        imagestring($image, 4, 32, 102, 'Foto fixture '.strtoupper($extension), $ink);

        ob_start();
        if ($extension === 'png') {
            imagepng($image);
        } else {
            imagejpeg($image);
        }
        $content = ob_get_clean();
        $this->assertIsString($content);

        return UploadedFile::fake()->createWithContent('bukti-perbaikan.'.$extension, $content);
    }
}
