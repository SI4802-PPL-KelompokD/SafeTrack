<?php

namespace Tests\Browser;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\ResolutionPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsAutomaticNotificationFixtures;
use Tests\Concerns\BuildsInspectionFixtures;
use Tests\DuskTestCase;

class Pbi26AutomaticNotificationBrowserTest extends DuskTestCase
{
    use BuildsAutomaticNotificationFixtures;
    use BuildsInspectionFixtures;
    use DatabaseTruncation;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareNotificationUsers();
    }

    protected function tearDown(): void
    {
        try {
            $this->removeNotificationFailureTriggers();
            foreach ([HazardPhoto::all(), ResolutionPhoto::all()] as $photos) {
                foreach ($photos as $photo) {
                    Storage::disk($photo->disk)->delete($photo->path);
                }
            }
            File::delete($this->files);
        } finally {
            parent::tearDown();
        }
    }

    public function test_tc26_01_new_report_notifies_only_active_administrators(): void
    {
        $payload = $this->notificationReportPayload();

        $this->browse(function (Browser $browser) use ($payload): void {
            $this->createReport($browser, $payload);
            $report = HazardReport::where('client_request_id', $payload['client_request_id'])->sole();
            $this->assertGeneratedNotifications('hazard_created', $report->id,
                [$this->administrator->id, $this->secondAdministrator->id], $payload['title']);
            $this->assertDatabaseCount('notifications', 2);
            $this->assertNotificationVisible($browser, $this->administrator, 'hazard_created', $payload['title']);
            $this->assertNotificationVisible($browser, $this->secondAdministrator, 'hazard_created', $payload['title']);
            $this->assertEmptyInbox($browser, $this->unrelated);
            $this->assertEmptyInbox($browser, $this->reporter);
        });
    }

    #[TestWith([true], 'changed')]
    #[TestWith([false], 'unchanged')]
    public function test_tc26_02_only_saved_status_changes_notify_the_reporter(bool $changed): void
    {
        $report = $this->notificationReport();

        $this->browse(function (Browser $browser) use ($report, $changed): void {
            $this->changeStatus($browser, $report, $changed);
            $this->assertSame($changed ? HazardReport::STATUS_IN_PROGRESS : HazardReport::STATUS_OPEN, $report->refresh()->status);
            $this->assertGeneratedNotifications('hazard_status_changed', $report->id,
                $changed ? [$this->reporter->id] : [], 'Proses');
            $this->assertDatabaseCount('notifications', $changed ? 1 : 0);
            if ($changed) {
                $this->assertNotificationVisible($browser, $this->reporter, 'hazard_status_changed', 'Proses');
            } else {
                $this->assertEmptyInbox($browser, $this->reporter);
            }
            $this->assertEmptyInbox($browser, $this->unrelated);
        });
    }

    public function test_tc26_03_submission_notifies_reporter_and_administrators(): void
    {
        $report = $this->notificationReport();
        $file = $this->photo();

        $this->browse(function (Browser $browser) use ($report, $file): void {
            $this->observe($browser)->loginAs($this->resolver)->visitRoute('hazards.show', $report)
                ->waitFor('@open-resolution');
            $this->observe($browser)->click('@open-resolution')->waitFor('@resolution-form');
            $this->observe($browser)->select('department_id', (string) $this->resolver->department_id)
                ->attach('#resolution-gallery', $file)
                ->waitFor('#resolution-photo-preview:not([hidden])');
            $this->observe($browser)->click('@submit-resolution')->waitForText('Pengajuan berhasil dikirim.');
            $resolution = $report->resolutions()->sole();
            $this->assertGeneratedNotifications('resolution_submitted', $resolution->id,
                [$this->reporter->id, $this->administrator->id, $this->secondAdministrator->id], 'menunggu verifikasi');
            $this->assertDatabaseCount('notifications', 3);
            foreach ([$this->reporter, $this->administrator, $this->secondAdministrator] as $recipient) {
                $this->assertNotificationVisible($browser, $recipient, 'resolution_submitted', $report->title);
            }
            $this->assertEmptyInbox($browser, $this->resolver);
            $this->assertEmptyInbox($browser, $this->unrelated);
        });
    }

    #[TestWith(['accepted', 'Valid (Disetujui)'])]
    #[TestWith(['rejected', 'Tidak Valid (Ditolak)'])]
    public function test_tc26_04_verification_notifies_reporter_and_submitter(string $decision, string $message): void
    {
        $report = $this->notificationReport();
        $resolution = $this->notificationResolution($report);

        $this->browse(function (Browser $browser) use ($report, $resolution, $decision, $message): void {
            $this->observe($browser)->loginAs($this->administrator)
                ->visitRoute('hazards.show', [$report, 'verifikasi' => $resolution->id])
                ->waitFor('@verification-form-'.$resolution->id);
            $this->observe($browser)->select('decision', $decision);
            $this->observe($browser)->type('review_notes', 'Hasil pemeriksaan bukti penyelesaian.');
            $this->observe($browser)->click('[dusk="verification-form-'.$resolution->id.'"] button[type="submit"]')
                ->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.');
            $this->assertSame($decision, $resolution->refresh()->status);
            $this->assertGeneratedNotifications('resolution_verified', $resolution->id,
                [$this->reporter->id, $this->resolver->id], $message);
            $this->assertDatabaseCount('notifications', 2);
            $this->assertNotificationVisible($browser, $this->reporter, 'resolution_verified', $message);
            $this->assertNotificationVisible($browser, $this->resolver, 'resolution_verified', $message);
            $this->assertEmptyInbox($browser, $this->administrator);
            $this->assertEmptyInbox($browser, $this->unrelated);
        });
    }

    #[TestWith([true], 'follow-up')]
    #[TestWith([false], 'no finding')]
    public function test_tc26_05_review_notifies_assigned_pic_only_when_follow_up_is_needed(bool $needsFollowUp): void
    {
        $departmentId = $this->maintenanceDepartmentId();
        $this->resolver->update(['department_id' => $departmentId]);
        $inspection = $this->createInspection('PIT/Front Loading', $this->reporter->department_id,
            ['yes', $needsFollowUp ? 'no' : 'yes', 'yes']);

        $this->browse(function (Browser $browser) use ($inspection, $departmentId, $needsFollowUp): void {
            $this->observe($browser)->loginAs($this->administrator)->visitRoute('daily-inspections.show', $inspection)
                ->waitFor('#open-review');
            $this->observe($browser)->click('#open-review')->waitFor('#review-form');
            $this->observe($browser)->select('department_id', (string) $departmentId);
            $this->observe($browser)->type('review_notes', 'Periksa dan tindak lanjuti temuan.');
            $this->observe($browser)->click('#review-submit')->waitForText('Review inspeksi berhasil disimpan.');
            $finding = $this->findingsOf($inspection)->first();
            if ($needsFollowUp) {
                $this->assertGeneratedNotifications('inspection_follow_up', $finding->id, [$this->resolver->id], $finding->description);
                $this->assertNotificationVisible($browser, $this->resolver, 'inspection_follow_up', $finding->description);
            } else {
                $this->assertEmptyInbox($browser, $this->resolver);
            }
            $this->assertDatabaseCount('notifications', $needsFollowUp ? 1 : 0);
            $this->assertEmptyInbox($browser, $this->unrelated);
        });
    }

    public function test_tc26_06_source_rollback_does_not_create_notifications(): void
    {
        $payload = $this->notificationReportPayload();
        $this->failSourceAudit();

        $this->browse(function (Browser $browser) use ($payload): void {
            $this->createReport($browser, $payload, false);
            $browser->waitForText('Aktivitas laporan bahaya gagal disimpan. Silakan coba lagi.');
            $this->assertDatabaseMissing('hazard_reports', ['client_request_id' => $payload['client_request_id']]);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertEmptyInbox($browser, $this->administrator);
        });
    }

    public function test_tc26_07_missing_recipients_are_logged_without_rolling_back_report(): void
    {
        $this->administrator->update(['is_active' => false]);
        $this->secondAdministrator->update(['is_active' => false]);
        $payload = $this->notificationReportPayload();
        $offset = $this->logOffset();

        $this->browse(function (Browser $browser) use ($payload, $offset): void {
            $this->createReport($browser, $payload);
            $report = HazardReport::where('client_request_id', $payload['client_request_id'])->sole();
            $this->assertDatabaseCount('notifications', 0);
            $this->assertLogContains($offset, 'Penerima notifikasi otomatis tidak ditemukan.', $report->id);
            $this->assertEmptyInbox($browser, $this->reporter);
            $this->assertEmptyInbox($browser, $this->unrelated);
        });
    }

    public function test_tc26_08_notification_write_failure_preserves_saved_status_and_is_logged(): void
    {
        $report = $this->notificationReport();
        $this->failNotificationInsert();
        $offset = $this->logOffset();

        $this->browse(function (Browser $browser) use ($report, $offset): void {
            $this->changeStatus($browser, $report, true);
            $this->assertSame(HazardReport::STATUS_IN_PROGRESS, $report->refresh()->status);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertLogContains($offset, 'Penyimpanan notifikasi otomatis gagal.', $report->id);
            $this->assertEmptyInbox($browser, $this->reporter);
        });
    }

    /** @param array<string, mixed> $payload */
    private function createReport(Browser $browser, array $payload, bool $successful = true): void
    {
        $file = $this->photo();
        $this->observe($browser)->loginAs($this->reporter)->visitRoute('hazards.create')->waitFor('input[name="title"]');
        $this->observe($browser)->type('title', $payload['title']);
        $this->observe($browser)->type('location', $payload['location']);
        $this->observe($browser)->type('description', $payload['description']);
        $this->observe($browser)->type('immediate_action', $payload['immediate_action']);
        $this->observe($browser)->select('category_id', (string) $payload['category_id']);
        $this->observe($browser)->select('risk_level', $payload['risk_level']);
        $this->observe($browser)->attach('input[name="photos[]"]', $file);
        $browser->driver->executeScript('document.querySelector(\'input[name="client_request_id"]\').value = arguments[0];', [$payload['client_request_id']]);
        $this->observe($browser)->press('#hazardSubmit');
        if ($successful) {
            $this->observe($browser)->waitForText('Laporan terkirim dan menunggu verifikasi HSE.');
        }
    }

    private function changeStatus(Browser $browser, HazardReport $report, bool $changed): void
    {
        $this->observe($browser)->loginAs($this->administrator)->visitRoute('hazards.show', [$report, 'ubah-status' => 1])
            ->waitFor('#ubah-status select[name="status"]');
        if ($changed) {
            $this->observe($browser)->select('status', HazardReport::STATUS_IN_PROGRESS);
        } else {
            $browser->script('document.querySelector(\'select[name="status"]\').add(new Option("Open", "open"));');
            $this->observe($browser)->select('status', HazardReport::STATUS_OPEN);
        }
        $this->observe($browser)->click('#ubah-status button[type="submit"]');
        if ($changed) {
            $this->observe($browser)->waitForText('Status laporan berhasil diperbarui.');
        } else {
            $this->observe($browser)->waitFor('#status-error')->assertSeeIn('#status-error', 'Perubahan status ini tidak diizinkan.');
        }
    }

    private function assertNotificationVisible(Browser $browser, User $recipient, string $type, string $message): void
    {
        $notification = $recipient->notifications()->where('type', $type)->sole();
        $this->observe($browser)->logout()->loginAs($recipient)->visitRoute('notifications.index')
            ->waitFor('@notification-'.$notification->id)
            ->assertSeeIn('@notification-'.$notification->id, $message)
            ->assertSeeIn('@notification-'.$notification->id, 'Baru');
        $this->evidence($browser, $type.'-'.$recipient->id);
        $this->observe($browser);
    }

    private function assertEmptyInbox(Browser $browser, User $recipient): void
    {
        $this->observe($browser)->logout()->loginAs($recipient)->visitRoute('notifications.index')
            ->waitForText('Belum ada notifikasi.');
        $this->observe($browser);
    }

    private function observe(Browser $browser): Browser
    {
        return $browser->pause(max(0, (int) env('DUSK_SLOWMO', 700)));
    }

    private function photo(): string
    {
        $file = UploadedFile::fake()->image('pbi26.jpg');
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.Str::uuid().'.jpg';
        File::copy($file->getPathname(), $path);
        $this->files[] = $path;

        return $path;
    }

    private function logOffset(): int
    {
        clearstatcache();

        return is_file(storage_path('logs/laravel.log')) ? filesize(storage_path('logs/laravel.log')) : 0;
    }

    private function assertLogContains(int $offset, string $message, int $entityId): void
    {
        $handle = fopen(storage_path('logs/laravel.log'), 'r');
        fseek($handle, $offset);
        $newLines = stream_get_contents($handle);
        fclose($handle);
        $this->assertStringContainsString($message, $newLines);
        $this->assertStringContainsString('"related_entity_id":'.$entityId, $newLines);
    }
}
