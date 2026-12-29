<?php

namespace Tests\Browser;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\ResolutionPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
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

    private ?int $loggedInUserId = null;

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
            $this->loginViaForm($browser, $this->resolver);
            $this->observe($browser)->visitRoute('hazards.show', $report)
                ->waitFor('@open-resolution');
            $this->observe($browser)->click('@open-resolution')->waitFor('@resolution-form');
            $this->observe($browser)->select('department_id', (string) $this->resolver->department_id)
                ->attach('#resolution-gallery', $file)
                ->waitFor('#resolution-photo-preview:not([hidden])');
            $this->evidence($this->observe($browser), 'pratinjau-bukti');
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
        $file = $this->photo();
        $path = 'hazard-resolutions/'.Str::uuid().'.jpg';
        Storage::disk('local')->put($path, File::get($file));
        $resolution->photos()->create([
            'uploaded_by' => $this->resolver->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'pelindung-mesin-setelah-perbaikan.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => File::size($file),
        ]);

        $this->browse(function (Browser $browser) use ($report, $resolution, $decision, $message): void {
            $this->loginViaForm($browser, $this->administrator);
            $this->observe($browser)->visitRoute('hazards.show', $report)
                ->waitFor('@verify-resolution-'.$resolution->id);
            $this->observe($browser)->click('@verify-resolution-'.$resolution->id)
                ->waitFor('@verification-form-'.$resolution->id);
            $this->observe($browser)->select('decision', $decision);
            $this->observe($browser)->type('review_notes', $decision === 'accepted'
                ? 'Pelindung mesin sudah terpasang kuat dan menutup seluruh bagian pisau.'
                : 'Foto belum memperlihatkan pelindung pisau terpasang. Mohon unggah bukti perbaikan yang jelas.');
            $this->evidence($this->observe($browser), 'keputusan-'.$decision);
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
        $this->resolver->employeeRegistry->forceFill(['department_id' => $departmentId])->save();
        $this->unrelated->update(['department_id' => $this->reporter->department_id]);
        $inspection = $this->createInspection('PIT/Front Loading', $this->reporter->department_id,
            ['yes', $needsFollowUp ? 'no' : 'yes', 'yes']);

        $this->browse(function (Browser $browser) use ($inspection, $departmentId, $needsFollowUp): void {
            $this->loginViaForm($browser, $this->administrator);
            $this->observe($browser)->visitRoute('daily-inspections.show', $inspection)
                ->waitFor('#open-review');
            $this->observe($browser)->click('#open-review')->waitFor('#review-form');
            $this->observe($browser)->select('department_id', (string) $departmentId);
            $this->observe($browser)->type('review_notes', 'Tim Maintenance diminta memindahkan material dari jalur evakuasi dan memastikan jalur dapat dilalui.');
            $this->evidence($this->observe($browser), 'penugasan-departemen-pic');
            $this->observe($browser)->click('#review-submit')->waitForText('Review inspeksi berhasil disimpan.');
            $browser->assertSeeIn('#inspection-department', 'Maintenance');
            $this->evidence($this->observe($browser), 'hasil-review-inspeksi');
            $finding = $this->findingsOf($inspection)->first();
            if ($needsFollowUp) {
                $this->assertGeneratedNotifications('inspection_follow_up', $finding->id, [$this->resolver->id], $finding->description);
                $this->assertNotificationVisible($browser, $this->resolver, 'inspection_follow_up', $finding->description);
                $notification = $this->resolver->notifications()->where('type', 'inspection_follow_up')->sole();
                $this->observe($browser)->click('@notification-'.$notification->id.' a')
                    ->waitForLocation(route('daily-inspections.index', absolute: false))
                    ->waitForText($finding->description);
                $this->evidence($this->observe($browser), 'pic-melihat-temuan');
            } else {
                $this->assertEmptyInbox($browser, $this->resolver);
            }
            $this->assertDatabaseCount('notifications', $needsFollowUp ? 1 : 0);
            $this->assertEmptyInbox($browser, $this->unrelated);
        });
    }

    public function test_tc26_06_revoked_administrator_stops_receiving_new_report_notifications(): void
    {
        $this->resolver->update(['role' => 'admin']);
        $previousPayload = $this->notificationReportPayload();
        $payload = $this->notificationReportPayload();
        $payload['title'] = 'Kabel listrik terkelupas di dekat panel konveyor cadangan';

        $this->browse(function (Browser $browser) use ($previousPayload, $payload): void {
            $this->createReport($browser, $previousPayload);
            $previousNotification = $this->administrator->notifications()->sole();
            $this->assertNotificationVisible($browser, $this->administrator, 'hazard_created', $previousPayload['title']);

            $this->loginViaForm($browser, $this->secondAdministrator);
            $this->observe($browser)->visitRoute('admin.user-roles.index')->waitFor('input[name="search"]');
            $this->observe($browser)->type('search', $this->administrator->username)->press('Cari');
            $form = 'form[action="'.route('admin.user-roles.update', $this->administrator).'"]';
            $browser->waitFor($form);
            $this->observe($browser)->select($form.' select[name="role"]', 'employee');
            $this->evidence($this->observe($browser), 'role-admin-diubah-ke-karyawan');
            $this->observe($browser)->click($form.' button[type="submit"]')->waitForText('Role pengguna berhasil disimpan.');
            $this->assertSame('employee', $this->administrator->refresh()->role);

            $this->createReport($browser, $payload);
            $report = HazardReport::where('client_request_id', $payload['client_request_id'])->sole();
            $this->assertGeneratedNotifications('hazard_created', $report->id,
                [$this->resolver->id, $this->secondAdministrator->id], $payload['title']);
            $this->assertSame([$previousNotification->id], $this->administrator->notifications()->pluck('id')->all());
            $this->loginViaForm($browser, $this->administrator);
            $this->observe($browser)->clickLink('Notifikasi')->waitFor('@notification-'.$previousNotification->id)
                ->assertSee($previousPayload['title'])->assertDontSee($payload['title'])
                ->assertCount('[dusk^="notification-"]:not([dusk="notification-count"])', 1);
            $this->evidence($this->observe($browser), 'mantan-admin-hanya-memiliki-notifikasi-lama');

            $notification = $this->resolver->notifications()->get()->sole(fn ($item): bool => $item->data['related_entity_id'] === $report->id);
            $this->loginViaForm($browser, $this->resolver);
            $this->observe($browser)->clickLink('Notifikasi')->waitFor('@notification-'.$notification->id)
                ->assertSeeIn('@notification-'.$notification->id, $payload['title'])
                ->assertSeeIn('@notification-'.$notification->id, 'Baru');
            $this->evidence($this->observe($browser), 'admin-aktif-menerima-notifikasi-baru');
            $this->assertDatabaseCount('notifications', 5);
        });
    }

    public function test_tc26_07_two_status_changes_preserve_separate_notifications(): void
    {
        $report = $this->notificationReport();
        HazardReport::withoutEvents(fn () => $report->update(['status' => HazardReport::STATUS_PENDING, 'verified_at' => null]));

        $this->browse(function (Browser $browser) use ($report): void {
            $this->loginViaForm($browser, $this->administrator);
            $this->openReport($browser, $report);
            $firstNotification = $this->reporter->notifications()->sole();
            $this->assertNotificationVisible($browser, $this->reporter, 'hazard_status_changed', 'menjadi Open.');

            $this->changeStatus($browser, $report, true);
            $this->assertSame(HazardReport::STATUS_IN_PROGRESS, $report->refresh()->status);
            $this->assertGeneratedNotifications('hazard_status_changed', $report->id,
                [$this->reporter->id, $this->reporter->id], $report->title);
            $notifications = $this->reporter->notifications()->get();
            $this->assertSame($firstNotification->data, $notifications->firstWhere('id', $firstNotification->id)->data);
            $secondNotification = $notifications->sole(fn ($item): bool => $item->data['status'] === HazardReport::STATUS_IN_PROGRESS);
            $this->loginViaForm($browser, $this->reporter);
            $this->observe($browser)->clickLink('Notifikasi')->waitFor('@notification-'.$secondNotification->id)
                ->assertSeeIn('@notification-'.$firstNotification->id, 'menjadi Open.')
                ->assertSeeIn('@notification-'.$firstNotification->id, 'Baru');
            $this->evidence($this->observe($browser), 'notifikasi-open-tetap-tersimpan');
            $this->observe($browser)->assertSeeIn('@notification-'.$secondNotification->id, 'menjadi Proses.')
                ->assertSeeIn('@notification-'.$secondNotification->id, 'Baru')
                ->assertCount('[dusk^="notification-"]:not([dusk="notification-count"])', 2);
            $this->evidence($this->observe($browser), 'dua-perubahan-dua-notifikasi');
            $this->assertDatabaseCount('notifications', 2);
        });
    }

    private function openReport(Browser $browser, HazardReport $report): void
    {
        $this->observe($browser)->visitRoute('hazards.show', $report)->waitForLink('Verifikasi Laporan');
        $this->observe($browser)->clickLink('Verifikasi Laporan')->waitFor('#ubah-status select[name="status"]');
        $this->observe($browser)->select('status', HazardReport::STATUS_OPEN);
        $this->observe($browser)->click('#ubah-status button[type="submit"]')
            ->waitForText('Status laporan berhasil diperbarui.')
            ->assertSeeIn('@report-resolution-status', 'Open');
        $this->evidence($this->observe($browser), 'laporan-diverifikasi-open');
    }

    /** @param array<string, mixed> $payload */
    private function createReport(Browser $browser, array $payload): void
    {
        $file = $this->photo();
        if ($this->loggedInUserId !== $this->reporter->id) {
            $this->loginViaForm($browser, $this->reporter);
        }
        $this->observe($browser)->visitRoute('hazards.create')->waitFor('input[name="title"]');
        $this->observe($browser)->type('title', $payload['title']);
        $this->observe($browser)->type('location', $payload['location']);
        $this->observe($browser)->type('description', $payload['description']);
        $this->observe($browser)->type('immediate_action', $payload['immediate_action']);
        $this->observe($browser)->select('category_id', (string) $payload['category_id']);
        $this->observe($browser)->select('risk_level', $payload['risk_level']);
        $this->observe($browser)->attach('input[name="photos[]"]', $file);
        $browser->driver->executeScript('document.querySelector(\'input[name="client_request_id"]\').value = arguments[0];', [$payload['client_request_id']]);
        $this->evidence($this->observe($browser), 'form-laporan');
        $this->observe($browser)->press('#hazardSubmit');
        $this->observe($browser)->waitForText('Laporan terkirim dan menunggu verifikasi HSE.');
    }

    private function changeStatus(Browser $browser, HazardReport $report, bool $changed): void
    {
        $this->loginViaForm($browser, $this->administrator);
        $this->observe($browser)->visitRoute('hazards.show', $report)->waitForLink('Ubah Status');
        $this->observe($browser)->clickLink('Ubah Status')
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
        $this->evidence($this->observe($browser), $changed ? 'status-berubah' : 'status-sama-ditolak');
    }

    private function assertNotificationVisible(Browser $browser, User $recipient, string $type, string $message): void
    {
        $notification = $recipient->notifications()->where('type', $type)->sole();
        $this->loginViaForm($browser, $recipient);
        $this->observe($browser)->clickLink('Notifikasi')
            ->waitFor('@notification-'.$notification->id)
            ->assertSeeIn('@notification-'.$notification->id, $message)
            ->assertSeeIn('@notification-'.$notification->id, 'Baru');
        $this->evidence($browser, $type.'-'.$recipient->id);
        $this->observe($browser);
    }

    private function assertEmptyInbox(Browser $browser, User $recipient): void
    {
        $this->loginViaForm($browser, $recipient);
        $this->observe($browser)->clickLink('Notifikasi')
            ->waitForText('Belum ada notifikasi.');
        $this->evidence($this->observe($browser), 'kotak-kosong-'.$recipient->username);
        $this->observe($browser);
    }

    private function observe(Browser $browser): Browser
    {
        return $browser->pause(max(0, (int) env('DUSK_SLOWMO', 1500)));
    }

    private function loginViaForm(Browser $browser, User $user): void
    {
        if ($this->loggedInUserId !== null) {
            $browser->visitRoute('dashboard')->waitFor('form[action$="/logout"] button');
            $this->observe($browser)->click('form[action$="/logout"] button')->waitForLocation('/login');
        } else {
            $browser->visit('/login')->waitFor('#login');
        }
        $this->observe($browser)->type('login', $user->username);
        $this->observe($browser)->type('password', self::NOTIFICATION_TEST_PASSWORD);
        $this->observe($browser)->click('#btnSubmitLogin')->waitForLocation('/dashboard');
        $this->loggedInUserId = $user->id;
        $this->evidence($this->observe($browser), 'login-'.$user->username);
    }

    private function photo(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.Str::uuid().'-bukti-perbaikan.jpg';
        $image = imagecreatetruecolor(480, 240);
        $background = imagecolorallocate($image, 226, 232, 240);
        $ink = imagecolorallocate($image, 15, 42, 74);
        imagefill($image, 0, 0, $background);
        imagestring($image, 5, 20, 80, 'PELINDUNG MESIN SETELAH PERBAIKAN', $ink);
        imagejpeg($image, $path);
        imagedestroy($image);
        $this->files[] = $path;

        return $path;
    }
}
