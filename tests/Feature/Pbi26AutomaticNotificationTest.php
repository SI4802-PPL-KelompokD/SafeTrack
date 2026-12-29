<?php

namespace Tests\Feature;

use App\Models\HazardReport;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsAutomaticNotificationFixtures;
use Tests\Concerns\BuildsInspectionFixtures;
use Tests\TestCase;

class Pbi26AutomaticNotificationTest extends TestCase
{
    use BuildsAutomaticNotificationFixtures;
    use BuildsInspectionFixtures;
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->prepareNotificationUsers();
    }

    protected function tearDown(): void
    {
        $this->removeNotificationFailureTriggers();
        parent::tearDown();
    }

    public function test_tc26_01_new_report_notifies_only_active_administrators(): void
    {
        $payload = $this->notificationReportPayload();

        $response = $this->actingAs($this->reporter)->post(route('hazards.store'), $payload)
            ->assertSessionHas('success');

        $report = HazardReport::where('client_request_id', $payload['client_request_id'])->sole();
        $response->assertRedirectToRoute('hazards.show', $report);
        $this->assertGeneratedNotifications('hazard_created', $report->id,
            [$this->administrator->id, $this->secondAdministrator->id], $payload['title']);
        $this->assertDatabaseCount('notifications', 2);
    }

    #[TestWith([true], 'changed')]
    #[TestWith([false], 'unchanged')]
    public function test_tc26_02_only_saved_status_changes_notify_the_reporter(bool $changed): void
    {
        $report = $this->notificationReport();
        $status = $changed ? HazardReport::STATUS_IN_PROGRESS : HazardReport::STATUS_OPEN;

        $response = $this->actingAs($this->administrator)->patch(route('hazards.status.update', $report), ['status' => $status]);
        if ($changed) {
            $response->assertRedirect();
        } else {
            $response->assertSessionHasErrors('status');
        }

        $this->assertSame($status, $report->refresh()->status);
        $this->assertGeneratedNotifications('hazard_status_changed', $report->id,
            $changed ? [$this->reporter->id] : [], 'Proses');
        $this->assertDatabaseCount('notifications', $changed ? 1 : 0);
    }

    public function test_tc26_03_submission_notifies_reporter_and_administrators(): void
    {
        $report = $this->notificationReport();

        $this->actingAs($this->resolver)->post(route('hazards.resolutions.store', $report), [
            'department_id' => $this->resolver->department_id,
            'photo' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertRedirectToRoute('hazards.show', $report)->assertSessionHas('success');

        $resolution = $report->resolutions()->sole();
        $this->assertGeneratedNotifications('resolution_submitted', $resolution->id,
            [$this->reporter->id, $this->administrator->id, $this->secondAdministrator->id], 'menunggu verifikasi');
        $this->assertDatabaseCount('notifications', 3);
    }

    #[TestWith(['accepted', 'Valid (Disetujui)'])]
    #[TestWith(['rejected', 'Tidak Valid (Ditolak)'])]
    public function test_tc26_04_verification_notifies_reporter_and_submitter(string $decision, string $message): void
    {
        $report = $this->notificationReport();
        $resolution = $this->notificationResolution($report);

        $this->actingAs($this->administrator)->patch(route('hazards.resolutions.verify', [$report, $resolution]), [
            'decision' => $decision, 'review_notes' => 'Hasil pemeriksaan bukti penyelesaian.',
        ])->assertRedirectToRoute('hazards.show', $report)->assertSessionHas('success');

        $this->assertSame($decision, $resolution->refresh()->status);
        $this->assertGeneratedNotifications('resolution_verified', $resolution->id,
            [$this->reporter->id, $this->resolver->id], $message);
        $this->assertDatabaseCount('notifications', 2);
    }

    #[TestWith([true], 'follow-up')]
    #[TestWith([false], 'no finding')]
    public function test_tc26_05_review_notifies_only_assigned_pic_when_follow_up_is_needed(bool $needsFollowUp): void
    {
        $departmentId = $this->maintenanceDepartmentId();
        $this->resolver->update(['department_id' => $departmentId]);
        $inspection = $this->createInspection('PIT/Front Loading', $this->reporter->department_id,
            ['yes', $needsFollowUp ? 'no' : 'yes', 'yes']);

        $this->actingAs($this->administrator)->patch(route('daily-inspections.review.update', $inspection), [
            'department_id' => $departmentId, 'review_notes' => 'Periksa dan tindak lanjuti temuan.',
        ])->assertSessionHas('success');

        $finding = $this->findingsOf($inspection)->first();
        if ($needsFollowUp) {
            $this->assertGeneratedNotifications('inspection_follow_up', $finding->id, [$this->resolver->id], $finding->description);
        }
        $this->assertDatabaseCount('notifications', $needsFollowUp ? 1 : 0);
    }

    public function test_tc26_06_revoked_administrator_stops_receiving_new_report_notifications(): void
    {
        $this->resolver->update(['role' => 'admin']);
        $previousPayload = $this->notificationReportPayload();
        $this->actingAs($this->reporter)->post(route('hazards.store'), $previousPayload)->assertSessionHas('success');
        $previousNotification = $this->administrator->notifications()->sole();

        $this->actingAs($this->secondAdministrator)->patch(route('admin.user-roles.update', $this->administrator), [
            'role' => 'employee',
        ])->assertSessionHas('success');
        $this->assertSame('employee', $this->administrator->refresh()->role);

        $payload = $this->notificationReportPayload();
        $payload['title'] = 'Kabel listrik terkelupas di dekat panel konveyor cadangan';
        $this->actingAs($this->reporter)->post(route('hazards.store'), $payload)->assertSessionHas('success');
        $report = HazardReport::where('client_request_id', $payload['client_request_id'])->sole();

        $this->assertGeneratedNotifications('hazard_created', $report->id,
            [$this->resolver->id, $this->secondAdministrator->id], $payload['title']);
        $this->assertSame([$previousNotification->id], $this->administrator->notifications()->pluck('id')->all());
        $this->assertDatabaseCount('notifications', 5);
    }

    public function test_tc26_07_two_status_changes_preserve_separate_notifications(): void
    {
        $report = $this->notificationReport();
        HazardReport::withoutEvents(fn () => $report->update(['status' => HazardReport::STATUS_PENDING, 'verified_at' => null]));

        $this->actingAs($this->administrator)->patch(route('hazards.status.update', $report), [
            'status' => HazardReport::STATUS_OPEN,
        ])->assertSessionHas('success');
        $firstNotification = $this->reporter->notifications()->sole();
        $this->assertSame(HazardReport::STATUS_OPEN, $firstNotification->data['status']);

        $this->actingAs($this->administrator)->patch(route('hazards.status.update', $report), [
            'status' => HazardReport::STATUS_IN_PROGRESS,
        ])->assertSessionHas('success');

        $this->assertGeneratedNotifications('hazard_status_changed', $report->id,
            [$this->reporter->id, $this->reporter->id], $report->title);
        $notifications = $this->reporter->notifications()->get();
        $this->assertCount(2, $notifications);
        $this->assertEqualsCanonicalizing([HazardReport::STATUS_OPEN, HazardReport::STATUS_IN_PROGRESS],
            $notifications->map(fn ($notification): string => $notification->data['status'])->all());
        $this->assertSame($firstNotification->data, $notifications->firstWhere('id', $firstNotification->id)->data);
        $this->assertSame(HazardReport::STATUS_IN_PROGRESS, $report->refresh()->status);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_source_rollback_discards_notifications(): void
    {
        $payload = $this->notificationReportPayload();
        $this->failSourceAudit();

        $this->actingAs($this->reporter)->post(route('hazards.store'), $payload)->assertServerError();

        $this->assertDatabaseMissing('hazard_reports', ['client_request_id' => $payload['client_request_id']]);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_missing_recipients_are_logged_without_rolling_back_report(): void
    {
        $this->administrator->update(['is_active' => false]);
        $this->secondAdministrator->update(['is_active' => false]);
        $payload = $this->notificationReportPayload();
        Log::spy();

        $this->actingAs($this->reporter)->post(route('hazards.store'), $payload)->assertSessionHas('success');

        $this->assertDatabaseHas('hazard_reports', ['client_request_id' => $payload['client_request_id']]);
        $this->assertDatabaseCount('notifications', 0);
        Log::shouldHaveReceived('warning')->with('Penerima notifikasi otomatis tidak ditemukan.', \Mockery::on(
            fn ($context) => $context['notification_type'] === 'hazard_created'
        ))->once();
    }

    public function test_notification_write_failure_preserves_saved_status_and_is_logged(): void
    {
        $report = $this->notificationReport();
        $this->failNotificationInsert();
        Log::spy();

        $this->actingAs($this->administrator)->patch(route('hazards.status.update', $report), [
            'status' => HazardReport::STATUS_IN_PROGRESS,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(HazardReport::STATUS_IN_PROGRESS, $report->refresh()->status);
        $this->assertDatabaseCount('notifications', 0);
        Log::shouldHaveReceived('error')->with('Penyimpanan notifikasi otomatis gagal.', \Mockery::on(
            fn ($context) => $context['related_entity_id'] === $report->id && $context['recipient_id'] === $this->reporter->id
        ))->once();
    }

    public function test_notification_failure_for_one_recipient_does_not_block_other_recipients(): void
    {
        $payload = $this->notificationReportPayload();
        $recipientId = (int) $this->administrator->id;
        $table = DB::connection()->getQueryGrammar()->wrapTable('notifications');
        DB::unprepared("CREATE TRIGGER pbi26_fail_notification BEFORE INSERT ON {$table} FOR EACH ROW BEGIN IF NEW.notifiable_id = {$recipientId} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PBI26 controlled recipient failure'; END IF; END");
        Log::spy();

        $this->actingAs($this->reporter)->post(route('hazards.store'), $payload)->assertSessionHas('success');

        $report = HazardReport::where('client_request_id', $payload['client_request_id'])->sole();
        $this->assertGeneratedNotifications('hazard_created', $report->id, [$this->secondAdministrator->id], $payload['title']);
        $this->assertDatabaseCount('notifications', 1);
        Log::shouldHaveReceived('error')->with('Penyimpanan notifikasi otomatis gagal.', \Mockery::on(
            fn (array $context): bool => $context['recipient_id'] === $recipientId
        ))->once();
    }
}
