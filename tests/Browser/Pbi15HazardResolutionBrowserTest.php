<?php

namespace Tests\Browser;

use App\Models\Department;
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

    /** @var list<HazardReport> */
    private array $fixtureReports = [];

    private ?Department $fixtureDepartment = null;

    protected function tearDown(): void
    {
        try {
            foreach ($this->fixtureReports as $report) {
                foreach ($report->resolutions()->with('photos')->get() as $resolution) {
                    foreach ($resolution->photos as $photo) {
                        Storage::disk($photo->disk)->delete($photo->path);
                    }
                    $resolution->photos()->delete();
                    $resolution->delete();
                }

                $report->histories()->delete();
                DB::table('audit_logs')->where('entity_type', 'hazard_report')->where('entity_id', $report->id)->delete();
                $report->forceDelete();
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
            $this->fixtureDepartment?->delete();
        } finally {
            parent::tearDown();
        }
    }

    #[TestWith(['jpg', 'image/jpeg'])]
    #[TestWith(['png', 'image/png'])]
    public function test_ts15_01_tc15_01_admin_sees_submission_and_loaded_pbi13_photo(string $extension, string $mime): void
    {
        [$admin, $employee, $report] = $this->fixture('Genangan Oli di Jalur Forklift');

        $this->browse(function (Browser $browser) use ($admin, $employee, $report, $extension, $mime): void {
            $this->submitEvidence($browser, $employee, $report, $extension);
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

    #[TestWith(['accepted', 'Disetujui', 'Bukti perbaikan sesuai dengan temuan.'])]
    #[TestWith(['rejected', 'Ditolak', 'Bukti belum menunjukkan perbaikan yang sesuai.'])]
    public function test_ts15_02_tc15_02_tc15_03_saves_decision_and_shows_result_on_reload(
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

            $browser->refresh();
            $this->assertReviewedCard($browser, $result, $admin, $label, $notes);
            $browser->assertSeeIn('.page-head', 'Open')->assertSeeLink('Ubah Status');
            $this->evidence($browser, 'hasil-muat-ulang');
            $this->pauseForObservation($browser);
        });

        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->closed_at);
        $this->assertSame(0, $report->histories()->count());
    }

    #[TestWith(['accepted', 'Disetujui'])]
    #[TestWith(['rejected', 'Ditolak'])]
    public function test_ts15_02_tc15_04_existing_decision_remains_visible_after_reload(string $decision, string $label): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $resolution = $this->pendingSubmission($report, $employee);
        $notes = 'Hasil pemeriksaan foto bukti sudah dicatat.';
        $resolution->updateQuietly([
            'status' => $decision,
            'review_notes' => $notes,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ]);

        $this->browse(function (Browser $browser) use ($admin, $report, $resolution, $label, $notes): void {
            $browser->loginAs($admin)->visitRoute('hazards.show', $report);
            $this->assertReviewedCard($browser, $resolution, $admin, $label, $notes);
            $this->pauseForObservation($browser);

            $browser->refresh();
            $this->assertReviewedCard($browser, $resolution, $admin, $label, $notes);
            $this->evidence($browser, 'hasil-'.$resolution->status.'-setelah-muat-ulang');
            $this->pauseForObservation($browser);
        });
    }

    public function test_ts15_03_tc15_05_blank_reason_is_blocked_and_leaves_submission_pending(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $resolution = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($admin, $report, $resolution): void {
            $form = $this->openVerificationForm($browser, $admin, $report, $resolution);
            $browser->within($form, fn (Browser $form) => $form->select('decision', 'accepted')->assertInputValue('review_notes', ''));
            $browser->click($form.' button[type="submit"]')
                ->assertFocused($form.' textarea')
                ->assertDontSee('Hasil verifikasi penyelesaian berhasil disimpan.');
            $this->assertTrue($browser->driver->executeScript('return document.activeElement.validity.valueMissing;'));
            $this->evidence($browser, 'alasan-kosong');
            $this->pauseForObservation($browser);
        });

        $this->assertSame('pending', $resolution->refresh()->status);
        $this->assertNull($resolution->reviewed_by);
        $this->assertNull($report->refresh()->assigned_admin_id);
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

    public function test_ts15_03_tc15_06_browser_request_with_invalid_decision_is_rejected(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $submission = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($admin, $report, $submission): void {
            $this->openVerificationForm($browser, $admin, $report, $submission);
            $this->startVerificationRequest($browser, $report, $submission->id, 'invalid');
            $response = $this->assertBrowserResponse($browser, 422, 'keputusan-tidak-valid');
            $this->assertSame('Keputusan verifikasi tidak valid.', $response['body']['errors']['decision'][0]);
        });

        $this->assertSubmissionUnreviewed($report, $submission);
    }

    public function test_ts15_03_tc15_07_other_admin_and_concurrent_verification_are_restricted(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $otherAdmin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Kedua PBI-15']);
        $this->fixtureUsers[] = $otherAdmin;
        $submission = $this->pendingSubmission($report, $employee);
        $report->update(['assigned_admin_id' => $admin->id]);

        $this->browse(function (Browser $first, Browser $second) use ($admin, $otherAdmin, $report, $submission): void {
            $second->loginAs($otherAdmin)->visitRoute('hazards.show', $report)
                ->waitFor('#pengajuan-'.$submission->id)
                ->assertMissing('@verify-resolution-'.$submission->id);
            $this->pauseForObservation($second);
            $this->startVerificationRequest($second, $report, $submission->id, 'rejected');
            $this->assertBrowserResponse($second, 403, 'admin-lain-ditolak');
            $this->assertSame('pending', $submission->refresh()->status);
            $this->assertSame($admin->id, $report->refresh()->assigned_admin_id);

            $report->update(['assigned_admin_id' => null]);
            $this->assertConcurrentDecisions($first, $second, $admin, $otherAdmin, $report, $submission, 403);
        });
    }

    public function test_ts15_04_tc15_08_repeat_and_parallel_requests_cannot_overwrite_decision(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $otherEmployee = $this->secondEmployee($employee);
        $previous = $this->pendingSubmission($report, $employee);
        $pending = $this->pendingSubmission($report, $otherEmployee);

        $this->browse(function (Browser $first, Browser $second) use ($admin, $report, $previous, $pending): void {
            $this->saveBrowserDecision($first, $admin, $report, $previous, 'accepted', 'Bukti pertama sesuai.');
            $original = $previous->refresh()->getRawOriginal();
            $first->assertMissing('@verify-resolution-'.$previous->id);
            $this->startVerificationRequest($first, $report, $previous->id, 'rejected');
            $this->assertBrowserResponse($first, 422, 'keputusan-ulang-ditolak');
            $this->assertSame($original, $previous->refresh()->getRawOriginal());

            $this->assertConcurrentDecisions($first, $second, $admin, $admin, $report, $pending, 422);
        });
    }

    public function test_ts15_04_tc15_09_browser_receives_not_found_for_unavailable_submissions(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $otherReport = HazardReport::factory()->open()->create(['reporter_id' => $report->reporter_id]);
        $this->fixtureReports[] = $otherReport;
        $submission = $this->pendingSubmission($otherReport, $employee);

        $this->browse(function (Browser $browser) use ($admin, $report, $otherReport, $submission): void {
            $browser->loginAs($admin)->visitRoute('hazards.show', $report);
            $this->startVerificationRequest($browser, $report, 0, 'accepted');
            $this->assertBrowserResponse($browser, 404, 'id-tidak-terdaftar');

            $this->startVerificationRequest($browser, $report, $submission->id, 'accepted');
            $this->assertBrowserResponse($browser, 404, 'pengajuan-milik-laporan-lain');

            $otherReport->delete();
            $this->startVerificationRequest($browser, $otherReport, $submission->id, 'accepted');
            $this->assertBrowserResponse($browser, 404, 'laporan-terarsip');
        });

        $this->assertSubmissionUnreviewed($otherReport, $submission);
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    #[TestWith(['employee'])]
    #[TestWith(['super_admin'])]
    public function test_ts15_04_tc15_10_other_roles_receive_forbidden_in_browser(string $role): void
    {
        [, $employee, $report] = $this->fixture();
        $actor = $role === 'employee' ? $employee : User::where('role', 'super_admin')->first();
        if ($actor === null) {
            $actor = User::factory()->create(['role' => $role]);
            $this->fixtureUsers[] = $actor;
        }
        $submission = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($actor, $report, $submission, $role): void {
            $browser->loginAs($actor)->visitRoute('hazards.show', $report)
                ->waitFor('.page-head')->assertMissing('@verify-resolution-'.$submission->id);
            $this->startVerificationRequest($browser, $report, $submission->id, 'accepted');
            $this->assertBrowserResponse($browser, 403, 'akses-'.$role.'-ditolak');
        });

        $this->assertSubmissionUnreviewed($report, $submission);
    }

    public function test_ts15_04_tc15_11_guest_is_sent_to_login_for_detail_and_verification(): void
    {
        [, $employee, $report] = $this->fixture();
        $submission = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($report, $submission): void {
            $browser->logout()->visitRoute('hazards.show', $report)
                ->waitForLocation('/login')->waitFor('input[name="login"]');
            $this->evidence($browser, 'detail-mengarahkan-ke-login');
            $this->pauseForObservation($browser);
            $this->startVerificationRequest($browser, $report, $submission->id, 'accepted', 'text/html');
            $response = $this->assertBrowserResponse($browser, 200, 'verifikasi-mengarahkan-ke-login');
            $this->assertTrue($response['redirected']);
            $this->assertSame(route('login'), $response['url']);
        });

        $this->assertSubmissionUnreviewed($report, $submission);
    }

    public function test_ts15_05_tc15_12_admin_can_close_report_only_after_approving_evidence(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $report->update(['status' => 'in_progress']);
        $notes = 'Foto bukti menunjukkan perbaikan yang sesuai.';

        $this->browse(function (Browser $browser) use ($admin, $employee, $report, $notes): void {
            $this->submitEvidence($browser, $employee, $report, 'png');
            $submission = $report->resolutions()->sole();
            $card = '#pengajuan-'.$submission->id;

            $browser->loginAs($admin)->visitRoute('hazards.show', $report)
                ->waitFor($card)->assertSeeIn($card, 'Menunggu Verifikasi');
            $this->submitClosure($browser);
            $browser->waitFor('#status-error')->assertSeeIn('#status-error', 'Laporan hanya dapat diselesaikan')
                ->assertSeeIn('.page-head', 'Proses');
            $this->evidence($browser, 'penutupan-ditolak-sebelum-verifikasi');
            $this->pauseForObservation($browser);

            $this->assertSame('in_progress', $report->refresh()->status);
            $this->assertSame(0, $report->histories()->count());
            $this->assertSame('pending', $submission->refresh()->status);

            $form = $this->openVerificationForm($browser, $admin, $report, $submission);
            $browser->within($form, fn (Browser $form) => $form->select('decision', 'accepted')->type('review_notes', $notes));
            $this->pauseForObservation($browser);
            $browser->click($form.' button[type="submit"]')->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.')
                ->assertSeeIn($card, 'Disetujui')->assertSeeIn('.page-head', 'Proses');
            $browser->scrollIntoView($card);
            $this->evidence($browser, 'bukti-disetujui-laporan-masih-proses');
            $this->pauseForObservation($browser);
            $this->assertSame('accepted', $submission->refresh()->status);

            $this->submitClosure($browser);
            $browser->waitFor('.hazard-history')->assertSeeIn('.page-head', 'Selesai')
                ->assertSeeIn('.hazard-history', 'Proses → Selesai')
                ->assertSeeIn('.hazard-history', $admin->name)
                ->scrollIntoView('.hazard-history');
            $this->evidence($browser, 'laporan-selesai-dan-riwayat');
            $this->pauseForObservation($browser);
        });

        $this->assertSame('closed', $report->refresh()->status);
        $history = $report->histories()->sole();
        $this->assertSame('in_progress', $history->from_status);
        $this->assertSame('closed', $history->to_status);
        $this->assertSame($admin->id, $history->actor_id);
    }

    public function test_ts15_05_tc15_13_browser_shows_sap_only_for_approved_evidence_in_its_submission_month(): void
    {
        $this->fixtureDepartment = Department::query()->create([
            'code' => 'SAP-'.Str::upper(Str::random(8)),
            'name' => 'Operasional Uji SAP PBI-15',
            'is_hse' => false,
        ]);
        [$admin, $employee, $report] = $this->fixture(employeeDepartment: $this->fixtureDepartment);
        $otherEmployee = $this->secondEmployee($employee);
        $reviewMonth = now(IdFormat::TZ)->startOfMonth();
        $submissionMonth = $reviewMonth->copy()->subMonthNoOverflow();
        $period = $submissionMonth->toDateString();
        $accepted = $this->pendingSubmission($report, $employee);
        $rejected = $this->pendingSubmission($report, $otherEmployee);
        $accepted->updateQuietly(['submitted_at' => $submissionMonth]);
        $rejected->updateQuietly(['submitted_at' => $submissionMonth]);

        $this->browse(function (Browser $browser) use ($admin, $report, $employee, $otherEmployee, $accepted, $rejected, $submissionMonth, $reviewMonth, $period): void {
            $this->saveBrowserDecision($browser, $admin, $report, $accepted, 'accepted', 'Foto menunjukkan hasil perbaikan.');
            $summary = $employee->sapMonthlySummaries()->where('period', $period)->sole();
            $this->assertSame(1, $summary->resolution_count);
            $this->assertGreaterThan(0, $summary->total_points);
            $browser->loginAs($employee)->visitRoute('sap.mine', ['month' => $submissionMonth->month, 'year' => $submissionMonth->year])
                ->waitFor('#employeeSapPoints');
            $this->assertSame($summary->total_points.' poin', $browser->text('#employeeSapPoints'));
            $this->evidence($browser, 'sap-periode-pengajuan-valid');
            $this->pauseForObservation($browser);
            $browser->visitRoute('sap.mine', ['month' => $reviewMonth->month, 'year' => $reviewMonth->year])
                ->waitFor('#employeeSapPoints');
            $this->assertSame('0 poin', $browser->text('#employeeSapPoints'));
            $this->evidence($browser, 'sap-periode-verifikasi-tetap-nol');
            $this->pauseForObservation($browser);

            $this->saveBrowserDecision($browser, $admin, $report, $rejected, 'rejected', 'Foto belum menunjukkan hasil perbaikan.');
            $browser->loginAs($otherEmployee)->visitRoute('sap.mine', ['month' => $submissionMonth->month, 'year' => $submissionMonth->year])
                ->waitFor('#employeeSapPoints');
            $this->assertSame('0 poin', $browser->text('#employeeSapPoints'));
            $this->evidence($browser, 'sap-pengajuan-ditolak-tetap-nol');
            $this->pauseForObservation($browser);
        });

        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $employee->id, 'activity' => 'resolution_accepted', 'source_id' => $accepted->id, 'period' => $period,
        ]);
        $this->assertDatabaseMissing('history_sap', ['user_id' => $otherEmployee->id]);
    }

    #[TestWith(['accepted', 'Valid (Disetujui)'])]
    #[TestWith(['rejected', 'Tidak Valid (Ditolak)'])]
    public function test_ts15_05_tc15_14_reporter_and_submitter_see_notification_in_browser(string $decision, string $message): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $submission = $this->pendingSubmission($report, $employee);

        $this->browse(function (Browser $browser) use ($admin, $employee, $report, $submission, $decision, $message): void {
            $this->saveBrowserDecision($browser, $admin, $report, $submission, $decision, 'Foto bukti sudah diperiksa.');

            foreach (['pelapor' => $report->reporter, 'penyelesai' => $employee] as $recipientType => $recipient) {
                $notification = $recipient->notifications()->where('type', 'resolution_verified')->sole();
                $card = '@notification-'.$notification->id;
                $browser->loginAs($recipient)->visitRoute('notifications.index')
                    ->waitFor($card)->assertSeeIn($card, 'Hasil verifikasi penyelesaian')
                    ->assertSeeIn($card, $report->title)->assertSeeIn($card, $message);
                $this->evidence($browser, 'notifikasi-'.$recipientType.'-'.$decision);
                $this->pauseForObservation($browser);
            }
        });
    }

    public function test_ts15_06_tc15_15_browser_shows_failed_save_and_original_data_is_restored(): void
    {
        [$admin, $employee, $report] = $this->fixture();
        $submission = $this->pendingSubmission($report, $employee);
        $constraint = 'dusk_pbi15_'.Str::lower(Str::random(12));
        $requestId = $submission->client_request_id;

        DB::statement("ALTER TABLE penyelesaian ADD CONSTRAINT `{$constraint}` CHECK (client_request_id <> '{$requestId}' OR status = 'pending')");
        try {
            $this->browse(function (Browser $browser) use ($admin, $report, $submission): void {
                $this->openVerificationForm($browser, $admin, $report, $submission);
                $this->startVerificationRequest($browser, $report, $submission->id, 'accepted');
                $this->assertBrowserResponse($browser, 500, 'penyimpanan-gagal');
                $browser->visitRoute('hazards.show', $report)
                    ->waitFor('#pengajuan-'.$submission->id)
                    ->assertSeeIn('#pengajuan-'.$submission->id, 'Menunggu Verifikasi')
                    ->assertSeeIn('.page-head', 'Open')
                    ->assertSeeIn('[aria-labelledby=report-info-title]', 'Belum ada penanggap');
                $this->evidence($browser, 'data-setelah-rollback');
                $this->pauseForObservation($browser);
            });

            $this->assertSubmissionUnreviewed($report, $submission);
            $this->assertSame('open', $report->refresh()->status);
            $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'hazard_report', 'entity_id' => $report->id]);
            $this->assertDatabaseMissing('pencapaian', ['user_id' => $employee->id]);
            foreach ([$report->reporter, $employee] as $recipient) {
                $this->assertFalse($recipient->notifications()->where('type', 'resolution_verified')->exists());
            }
        } finally {
            DB::statement("ALTER TABLE penyelesaian DROP CHECK `{$constraint}`");
        }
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

    public function test_tc15_17_admin_verifies_two_real_submissions_on_the_same_report_independently(): void
    {
        [$admin, $firstEmployee, $report] = $this->fixture();
        $secondEmployee = User::factory()->create(['role' => 'employee', 'name' => 'Karyawan Penyelesai Kedua']);
        $this->fixtureUsers[] = $secondEmployee;

        $this->browse(function (Browser $browser) use ($admin, $firstEmployee, $secondEmployee, $report): void {
            $this->submitEvidence($browser, $firstEmployee, $report, 'jpg');
            $this->submitEvidence($browser, $secondEmployee, $report, 'png');

            $first = $report->resolutions()->where('submitted_by', $firstEmployee->id)->sole();
            $second = $report->resolutions()->where('submitted_by', $secondEmployee->id)->sole();
            $firstCard = '#pengajuan-'.$first->id;
            $secondCard = '#pengajuan-'.$second->id;

            $browser->loginAs($admin)->visitRoute('hazards.show', $report)
                ->waitFor($firstCard)->assertSeeIn($firstCard, $firstEmployee->name)
                ->assertSeeIn($firstCard, 'Menunggu Verifikasi')
                ->waitFor($secondCard)->assertSeeIn($secondCard, $secondEmployee->name)
                ->assertSeeIn($secondCard, 'Menunggu Verifikasi');
            $browser->scrollIntoView('#resolutions-title');
            $this->evidence($browser, 'dua-pengajuan-menunggu');
            $this->pauseForObservation($browser);

            $firstNotes = 'Foto pertama menunjukkan hasil perbaikan.';
            $secondNotes = 'Foto kedua belum menunjukkan bagian yang diperbaiki.';
            $firstForm = $this->openVerificationForm($browser, $admin, $report, $first);
            $browser->within($firstForm, fn (Browser $form) => $form->select('decision', 'accepted')->type('review_notes', $firstNotes));
            $browser->click($firstForm.' button[type="submit"]')->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.')
                ->assertSeeIn($firstCard, 'Disetujui')->assertSeeIn($secondCard, 'Menunggu Verifikasi');
            $this->assertSame('pending', $second->refresh()->status);
            $this->evidence($browser, 'pengajuan-kedua-tetap-menunggu');
            $this->pauseForObservation($browser);

            $secondForm = $this->openVerificationForm($browser, $admin, $report, $second);
            $browser->within($secondForm, fn (Browser $form) => $form->select('decision', 'rejected')->type('review_notes', $secondNotes));
            $browser->click($secondForm.' button[type="submit"]')->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.')
                ->refresh()->waitFor($secondCard)
                ->assertSeeIn($firstCard, 'Disetujui')->assertSeeIn($firstCard, $firstNotes)
                ->assertSeeIn($secondCard, 'Ditolak')->assertSeeIn($secondCard, $secondNotes);
            $browser->scrollIntoView('#resolutions-title');
            $this->evidence($browser, 'dua-hasil-setelah-muat-ulang');
            $this->pauseForObservation($browser);

            $this->assertSame('accepted', $first->refresh()->status);
            $this->assertSame('rejected', $second->refresh()->status);
            $this->assertSame($admin->id, $first->reviewed_by);
            $this->assertSame($admin->id, $second->reviewed_by);
        });

        $this->assertSame(2, $report->resolutions()->count());
        $this->assertSame('open', $report->refresh()->status);
    }

    private function startVerificationRequest(
        Browser $browser,
        HazardReport $report,
        int $submissionId,
        string $decision,
        string $accept = 'application/json',
    ): void {
        $url = route('hazards.resolutions.verify', [$report, $submissionId], absolute: false);
        $browser->driver->executeScript(<<<'JS'
            window.verificationResponse = null;
            const [url, decision, accept] = arguments;
            const token = document.querySelector('meta[name="csrf-token"]')?.content
                ?? document.querySelector('input[name="_token"]')?.value;
            fetch(url, {
                method: 'POST',
                headers: {'Accept': accept, 'X-CSRF-TOKEN': token},
                body: new URLSearchParams({_method: 'PATCH', decision, review_notes: 'Bukti telah diperiksa.'})
            }).then(async response => {
                const body = response.status !== 500 && response.headers.get('content-type')?.includes('application/json')
                    ? await response.json() : null;
                window.verificationResponse = {status: response.status, redirected: response.redirected, url: response.url, body};
            }).catch(error => {
                window.verificationResponse = {status: 0, redirected: false, url: '', body: {message: String(error)}};
            });
            JS, [$url, $decision, $accept]);
    }

    /** @return array{status: int, redirected: bool, url: string, body: ?array} */
    private function browserResponse(Browser $browser): array
    {
        $browser->waitUntil('window.verificationResponse !== null');

        return $browser->driver->executeScript('return window.verificationResponse;');
    }

    /** @return array{status: int, redirected: bool, url: string, body: ?array} */
    private function assertBrowserResponse(Browser $browser, int $expectedStatus, string $step): array
    {
        $response = $this->browserResponse($browser);
        $this->assertSame($expectedStatus, $response['status']);
        $this->showBrowserResponse($browser, $step);

        return $response;
    }

    private function showBrowserResponse(Browser $browser, string $step): void
    {
        $browser->script(<<<'JS'
            document.getElementById('dusk-verification-response')?.remove();
            const {status, redirected, url, body} = window.verificationResponse;
            const panel = document.createElement('aside');
            panel.id = 'dusk-verification-response';
            panel.style.cssText = 'position:fixed;z-index:10000;bottom:20px;right:20px;max-width:420px;padding:16px;border:1px solid #94a3b8;border-radius:8px;background:#fff;color:#0f172a;white-space:pre-line;box-shadow:0 4px 18px #0f172a33';
            panel.textContent = 'Respons pengujian Dusk · HTTP ' + status
                + (redirected ? '\nDialihkan ke ' + new URL(url).pathname : '')
                + (body?.message && [403, 422].includes(status) ? '\n' + body.message : '');
            document.body.append(panel);
            JS);
        $this->evidence($browser, $step);
        $this->pauseForObservation($browser);
    }

    private function assertSubmissionUnreviewed(HazardReport $report, HazardResolution $submission): void
    {
        $this->assertDatabaseHas('penyelesaian', [
            'id' => $submission->id,
            'status' => 'pending',
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_notes' => null,
        ]);
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    private function assertConcurrentDecisions(
        Browser $first,
        Browser $second,
        User $admin,
        User $otherAdmin,
        HazardReport $report,
        HazardResolution $submission,
        int $rejectedStatus,
    ): void {
        $sessions = [[$first, $second, $admin, 'accepted'], [$second, $first, $otherAdmin, 'rejected']];
        foreach ($sessions as [$browser, $otherBrowser, $actor, $decision]) {
            $this->showSession($browser, $otherBrowser);
            $form = $this->openVerificationForm($browser, $actor, $report, $submission);
            $browser->within($form, fn (Browser $form) => $form->select('decision', $decision)->type('review_notes', 'Bukti telah diperiksa.'));
            $this->pauseForObservation($browser);
        }

        DB::beginTransaction();
        try {
            HazardReport::query()->lockForUpdate()->findOrFail($report->id);
            $this->startVerificationRequest($first, $report, $submission->id, 'accepted');
            $this->startVerificationRequest($second, $report, $submission->id, 'rejected');

            $deadline = microtime(true) + 8;
            do {
                $waiting = collect(DB::select('SHOW FULL PROCESSLIST'))
                    ->filter(fn (object $process): bool => $process->db === 'safetrack_dusk'
                        && str_contains(strtolower($process->Info ?? ''), 'from `hazard_reports`')
                        && str_contains(strtolower($process->Info ?? ''), 'for update'))->count();
                if ($waiting >= 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);

            $this->assertSame(2, $waiting, 'Kedua request verifikasi harus menunggu row lock bersamaan.');
        } finally {
            DB::rollBack();
        }

        $firstResponse = $this->browserResponse($first);
        $secondResponse = $this->browserResponse($second);
        $this->assertEqualsCanonicalizing([200, $rejectedStatus], [$firstResponse['status'], $secondResponse['status']]);
        $firstWon = $firstResponse['status'] === 200;
        $winningResponse = $firstWon ? $firstResponse : $secondResponse;
        $winner = $firstWon ? $admin : $otherAdmin;
        $this->assertTrue($winningResponse['redirected']);
        $this->assertSame(route('hazards.show', $report), $winningResponse['url']);
        $this->assertSame($firstWon ? 'accepted' : 'rejected', $submission->refresh()->status);
        $this->assertSame($winner->id, $submission->reviewed_by);
        $this->assertSame($winner->id, $report->refresh()->assigned_admin_id);
        $this->assertSame(1, DB::table('audit_logs')->where([
            'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'claim',
        ])->count());

        $this->showSession($first, $second);
        $this->showBrowserResponse($first, 'request-pertama');
        $this->showSession($second, $first);
        $this->showBrowserResponse($second, 'request-kedua');
        $card = '#pengajuan-'.$submission->id;
        $second->visitRoute('hazards.show', $report)->waitFor($card)->scrollIntoView($card)
            ->assertSeeIn($card, $firstWon ? 'Disetujui' : 'Ditolak')->assertSeeIn($card, $winner->name);
        $this->evidence($second, 'keputusan-yang-tersimpan');
        $this->pauseForObservation($second);
    }

    private function showSession(Browser $browser, Browser $otherBrowser): void
    {
        if (! config('dusk.headless')) {
            $otherBrowser->driver->manage()->window()->minimize();
            $browser->maximize();
        }
    }

    private function saveBrowserDecision(
        Browser $browser,
        User $admin,
        HazardReport $report,
        HazardResolution $submission,
        string $decision,
        string $notes,
    ): void {
        $form = $this->openVerificationForm($browser, $admin, $report, $submission);
        $browser->within($form, fn (Browser $form) => $form->select('decision', $decision)->type('review_notes', $notes));
        $this->pauseForObservation($browser);
        $browser->click($form.' button[type="submit"]')->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.')
            ->assertSeeIn('#pengajuan-'.$submission->id, $decision === 'accepted' ? 'Disetujui' : 'Ditolak');
        $this->pauseForObservation($browser);
    }

    private function secondEmployee(User $colleague): User
    {
        $employee = User::factory()->create([
            'role' => 'employee',
            'name' => 'Karyawan Penyelesai Kedua',
            'department_id' => $colleague->department_id,
        ]);
        $this->fixtureUsers[] = $employee;

        return $employee;
    }

    private function submitClosure(Browser $browser): void
    {
        $browser->waitForLink('Ubah Status')
            ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
            ->waitFor('#ubah-status select')->select('#ubah-status select', 'closed')
            ->assertSelected('#ubah-status select', 'closed');
        $this->pauseForObservation($browser);
        $browser->waitForReload(fn (Browser $page) => $page->click('#ubah-status button[type="submit"]'));
    }

    private function submitEvidence(Browser $browser, User $employee, HazardReport $report, string $extension): void
    {
        $uploadPath = $this->evidenceImage($extension)->storeAs('dusk-pbi15/uploads', Str::uuid().'.'.$extension, 'local');
        $this->assertIsString($uploadPath);

        try {
            $browser->loginAs($employee)->visitRoute('hazards.show', $report)
                ->waitFor('@open-resolution')->click('@open-resolution')
                ->waitFor('@resolution-form');
            $this->pauseForObservation($browser);
            $browser->attach('#resolution-gallery', Storage::disk('local')->path($uploadPath))
                ->waitFor('#resolution-photo-preview:not([hidden])');
            $this->pauseForObservation($browser);
            $browser->click('@submit-resolution')->waitForText('Pengajuan berhasil dikirim.');
            $this->pauseForObservation($browser);
        } finally {
            Storage::disk('local')->delete($uploadPath);
        }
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

    private function assertReviewedCard(Browser $browser, HazardResolution $resolution, User $admin, string $label, string $notes): void
    {
        $card = '#pengajuan-'.$resolution->id;
        $browser->waitFor($card)->scrollIntoView($card)
            ->assertSeeIn($card, $label)->assertSeeIn($card, $notes)
            ->assertSeeIn($card, $admin->name)
            ->assertSeeIn($card, IdFormat::dateTime($resolution->reviewed_at))
            ->assertMissing('@verify-resolution-'.$resolution->id)
            ->assertMissing('@verification-form-'.$resolution->id);
    }

    private function pauseForObservation(Browser $browser): void
    {
        $milliseconds = (int) env('DUSK_PBI15_STEP_MS', config('dusk.headless') ? 0 : 1500);

        $browser->pauseIf($milliseconds > 0, $milliseconds);
    }

    /** @return array{User, User, HazardReport} */
    private function fixture(string $title = 'Pelindung mesin produksi perlu diperbaiki', ?Department $employeeDepartment = null): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Pemeriksa PBI-15']);
        $this->fixtureUsers[] = $admin;
        $employees = User::factory()->state(['role' => 'employee', 'name' => 'Karyawan Penyelesai PBI-15']);
        if ($employeeDepartment !== null) {
            $employees = $employees->state(['department_id' => $employeeDepartment->id]);
        }
        $employee = $employees->create();
        $this->fixtureUsers[] = $employee;
        $reporter = User::factory()->create();
        $this->fixtureUsers[] = $reporter;
        $report = HazardReport::factory()->open()->create([
            'reporter_id' => $reporter->id,
            'title' => $title,
            'location' => 'Area Produksi A',
        ]);
        $this->fixtureReports[] = $report;

        return [$admin, $employee, $report];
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
