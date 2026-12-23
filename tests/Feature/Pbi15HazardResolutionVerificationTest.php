<?php

namespace Tests\Feature;

use App\Events\HazardResolutionVerified;
use App\Jobs\CalculateSapForUserJob;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class Pbi15HazardResolutionVerificationTest extends TestCase
{
    use DatabaseTransactions;

    #[TestWith(['accepted'])]
    #[TestWith(['rejected'])]
    public function test_ts15_02_tc15_02_tc15_03_tc15_04_saves_and_displays_decision_after_commit(string $decision): void
    {
        $this->freezeSecond();
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission($report);
        Bus::fake([CalculateSapForUserJob::class]);
        $verifiedEvents = [];
        Event::listen(HazardResolutionVerified::class, function (HazardResolutionVerified $event) use (&$verifiedEvents): void {
            $verifiedEvents[] = $event;
        });

        DB::transaction(function () use ($admin, $report, $resolution, $decision, &$verifiedEvents): void {
            $this->actingAs($admin)->patch($this->url($resolution), [
                'decision' => $decision,
                'review_notes' => '  Catatan hasil pemeriksaan.  ',
                'reviewed_by' => $report->reporter_id,
                'reviewed_at' => now()->subDay()->toDateTimeString(),
            ])->assertRedirectToRoute('hazards.show', $report)->assertSessionHas('success');

            $this->assertSame([], $verifiedEvents);
            Bus::assertNotDispatched(CalculateSapForUserJob::class);
        });

        $this->assertDatabaseHas('penyelesaian', [
            'id' => $resolution->id,
            'status' => $decision,
            'review_notes' => 'Catatan hasil pemeriksaan.',
            'reviewed_by' => $admin->id,
            'reviewed_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'closed_at' => null, 'assigned_admin_id' => $admin->id,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'actor_id' => $admin->id, 'action' => 'claim',
        ]);
        $this->get(route('hazards.show', [$report, 'verifikasi' => $resolution->id]))->assertOk()
            ->assertSeeText($decision === 'accepted' ? 'Disetujui' : 'Ditolak')
            ->assertSeeTextInOrder(['Admin pemeriksa', $admin->name, 'Waktu verifikasi', 'Alasan verifikasi', 'Catatan hasil pemeriksaan.'])
            ->assertSeeText('Ubah Status')
            ->assertDontSee('dusk="verify-resolution-'.$resolution->id.'"', false)
            ->assertDontSee('dusk="verification-form-'.$resolution->id.'"', false);

        $this->assertCount(1, $verifiedEvents);
        $this->assertSame($report->id, $verifiedEvents[0]->reportId);
        $this->assertSame($resolution->id, $verifiedEvents[0]->resolutionId);
        $this->assertSame($report->reporter_id, $verifiedEvents[0]->reporterId);
        $this->assertSame($resolution->submitted_by, $verifiedEvents[0]->submitterId);
        $this->assertSame($decision, $verifiedEvents[0]->decision);
        Bus::assertDispatchedTimes(CalculateSapForUserJob::class, $decision === 'accepted' ? 1 : 0);
    }

    #[TestWith(['accepted', '', 'review_notes', 'Alasan verifikasi wajib diisi.'])]
    #[TestWith(['rejected', '   ', 'review_notes', 'Alasan verifikasi wajib diisi.'])]
    #[TestWith(['invalid', 'Bukti telah diperiksa.', 'decision', 'Keputusan verifikasi tidak valid.'])]
    public function test_ts15_03_tc15_05_tc15_06_invalid_input_keeps_submission_pending(
        string $decision,
        string $notes,
        string $field,
        string $message,
    ): void {
        $admin = User::factory()->create(['role' => 'admin']);
        $resolution = $this->submission(HazardReport::factory()->open()->create());

        $this->actingAs($admin)->patchJson($this->url($resolution), [
            'decision' => $decision, 'review_notes' => $notes,
        ])->assertUnprocessable()->assertJsonPath('errors.'.$field.'.0', $message);

        $this->assertPendingAndUnclaimed($resolution);
    }

    public function test_ts15_03_tc15_07_another_admin_cannot_verify_a_claimed_report(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->inProgress()->create(['assigned_admin_id' => $admin->id]);
        $resolution = $this->submission($report);

        $this->actingAs($otherAdmin)->get(route('hazards.show', [$report, 'verifikasi' => $resolution->id]))->assertOk()
            ->assertDontSee('dusk="verify-resolution-'.$resolution->id.'"', false)
            ->assertDontSee('dusk="verification-form-'.$resolution->id.'"', false);
        $this->patchJson($this->url($resolution), $this->decision('accepted'))->assertForbidden();

        $this->assertSame('pending', $resolution->refresh()->status);
        $this->assertSame($admin->id, $report->refresh()->assigned_admin_id);
    }

    public function test_ts15_03_tc15_05_validation_reopens_only_the_target_form_and_returning_to_detail_keeps_submissions_pending(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $target = $this->submission($report);
        $other = $this->submission($report);
        $detail = route('hazards.show', $report);

        $this->actingAs($admin)->get(route('hazards.show', [$report, 'verifikasi' => $target->id]))
            ->assertOk()->assertSee('dusk="verification-form-'.$target->id.'"', false)
            ->assertSee('href="'.$detail.'#pengajuan-'.$target->id.'"', false);

        $this->followingRedirects()->patch($this->url($target), [
            'verification_resolution_id' => (string) $target->id,
            'decision' => 'rejected',
            'review_notes' => '   ',
        ])->assertOk()->assertSee('dusk="verification-form-'.$target->id.'"', false)
            ->assertDontSee('dusk="verification-form-'.$other->id.'"', false)
            ->assertSee('value="rejected" selected', false)
            ->assertSeeText('Alasan verifikasi wajib diisi.');

        $this->get($detail)->assertOk()
            ->assertSee('dusk="verify-resolution-'.$target->id.'"', false)
            ->assertDontSee('dusk="verification-form-'.$target->id.'"', false);
        $this->assertPendingAndUnclaimed($target);
        $this->assertPendingAndUnclaimed($other);
    }

    #[TestWith(['accepted', 'rejected'])]
    #[TestWith(['rejected', 'accepted'])]
    public function test_ts15_04_tc15_08_repeat_request_cannot_replace_saved_review(string $firstDecision, string $secondDecision): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->inProgress()->create(['assigned_admin_id' => $admin->id]);
        $resolution = $this->submission($report);
        Bus::fake([CalculateSapForUserJob::class]);
        Event::fake([HazardResolutionVerified::class]);
        $this->actingAs($admin)->patch($this->url($resolution), $this->decision($firstDecision))->assertRedirect();
        $original = $resolution->refresh()->getRawOriginal();

        $this->get(route('hazards.show', $report))->assertOk()
            ->assertSeeText($firstDecision === 'accepted' ? 'Disetujui' : 'Ditolak')
            ->assertDontSee('dusk="verify-resolution-'.$resolution->id.'"', false);
        $this->patchJson($this->url($resolution), [
            'decision' => $secondDecision, 'review_notes' => 'Mengganti hasil sebelumnya.',
        ])->assertUnprocessable()->assertJsonValidationErrors('resolution');

        $this->assertSame($original, $resolution->refresh()->getRawOriginal());
        Event::assertDispatchedTimes(HazardResolutionVerified::class, 1);
        Bus::assertDispatchedTimes(CalculateSapForUserJob::class, $firstDecision === 'accepted' ? 1 : 0);
    }

    public function test_ts15_04_tc15_09_missing_or_mismatched_submission_returns_not_found(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission(HazardReport::factory()->open()->create());

        $this->actingAs($admin);
        $this->patchJson(route('hazards.resolutions.verify', [$report, 0]), $this->decision('accepted'))->assertNotFound();
        $this->patchJson(route('hazards.resolutions.verify', [$report, $resolution]), $this->decision('accepted'))->assertNotFound();

        $this->assertPendingAndUnclaimed($resolution);
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    #[TestWith(['employee'])]
    #[TestWith(['super_admin'])]
    public function test_ts15_04_tc15_10_roles_other_than_admin_cannot_verify(string $role): void
    {
        $user = ($role === 'super_admin' ? User::where('role', $role)->first() : null)
            ?? User::factory()->create(['role' => $role]);
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission($report);

        $this->actingAs($user)->get(route('hazards.show', $report))->assertOk()
            ->assertDontSee('dusk="verify-resolution-'.$resolution->id.'"', false);
        $this->patchJson($this->url($resolution), $this->decision('accepted'))->assertForbidden();

        $this->assertPendingAndUnclaimed($resolution);
    }

    public function test_ts15_04_tc15_11_guest_is_redirected_to_login(): void
    {
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission($report);

        $this->get(route('hazards.show', $report))->assertRedirectToRoute('login');
        $this->patch($this->url($resolution), $this->decision('accepted'))->assertRedirectToRoute('login');

        $this->assertPendingAndUnclaimed($resolution);
    }

    public function test_ts15_04_tc15_09_archived_report_rejects_a_pending_verification(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->archived()->create();
        $resolution = $this->submission($report);

        $this->actingAs($admin)->patchJson($this->url($resolution), $this->decision('accepted'))
            ->assertNotFound();

        $this->assertPendingAndUnclaimed($resolution);
    }

    public function test_ts15_05_tc15_12_evidence_submitted_through_pbi13_can_close_report_through_pbi14_after_approval(): void
    {
        Bus::fake([CalculateSapForUserJob::class]);
        Storage::fake('local');
        $employee = User::factory()->create(['role' => 'employee']);
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->inProgress()->create();

        $this->actingAs($employee)->post(route('hazards.resolutions.store', $report), [
            'photo' => UploadedFile::fake()->image('perbaikan.png'),
        ])->assertSessionHas('success');
        $resolution = $report->resolutions()->sole();
        $statusUrl = route('hazards.status.update', $report);
        $this->actingAs($admin)->patchJson($statusUrl, ['status' => 'closed'])->assertUnprocessable();

        $this->patch($this->url($resolution), $this->decision('accepted'))->assertSessionHas('success');
        $this->assertSame('in_progress', $report->refresh()->status);
        $this->patch($statusUrl, ['status' => 'closed'])->assertSessionHas('success');

        $this->assertSame('closed', $report->refresh()->status);
        $history = $report->histories()->sole();
        $this->assertSame('in_progress', $history->from_status);
        $this->assertSame('closed', $history->to_status);
        $this->assertSame($admin->id, $history->actor_id);
    }

    public function test_ts15_05_tc15_13_only_accepted_submission_earns_sap_in_its_submission_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 2)->startOfDay());
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $accepted = $this->submission($report, $employee, '2026-11-28 14:00:00');
        $rejected = $this->submission($report, $employee, '2026-11-29 14:00:00');

        $this->actingAs($admin)->patch($this->url($rejected), $this->decision('rejected'))->assertSessionHas('success');
        $this->assertDatabaseMissing('history_sap', ['user_id' => $employee->id]);
        $this->patch($this->url($accepted), $this->decision('accepted'))->assertSessionHas('success');

        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $employee->id, 'activity' => 'resolution_accepted', 'source_id' => $accepted->id, 'period' => '2026-11-01',
        ]);
        $this->assertDatabaseMissing('pencapaian', [
            'user_id' => $employee->id, 'activity' => 'resolution_accepted', 'source_id' => $rejected->id,
        ]);
        $this->assertDatabaseHas('history_sap', ['user_id' => $employee->id, 'period' => '2026-11-01', 'resolution_count' => 1]);
    }

    #[TestWith(['accepted'])]
    #[TestWith(['rejected'])]
    public function test_ts15_05_tc15_14_event_exposes_committed_decision_and_both_recipients(string $decision): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission($report);
        $deliveries = [];
        Event::listen(HazardResolutionVerified::class, function (HazardResolutionVerified $event) use (&$deliveries): void {
            $deliveries[] = [
                $event->reportId,
                $event->resolutionId,
                $event->reporterId,
                $event->submitterId,
                $event->decision,
                HazardResolution::findOrFail($event->resolutionId)->status,
            ];
        });

        DB::transaction(function () use ($admin, $resolution, $decision, &$deliveries): void {
            $this->actingAs($admin)->patch($this->url($resolution), $this->decision($decision))->assertSessionHas('success');
            $this->assertSame([], $deliveries);
        });

        $this->assertSame([[
            $report->id, $resolution->id, $report->reporter_id, $resolution->submitted_by, $decision, $decision,
        ]], $deliveries);
    }

    #[TestWith(['accepted', '/\\b(?:accepted|disetujui|diterima)\\b/i'])]
    #[TestWith(['rejected', '/\\b(?:rejected|ditolak|tidak valid)\\b/i'])]
    public function test_ts15_05_tc15_14_pbi26_delivers_decision_to_reporter_and_submitter(string $decision, string $expectedResult): void
    {
        if (! Event::hasListeners(HazardResolutionVerified::class)) {
            $this->markTestSkipped('PBI-26 belum mendaftarkan listener HazardResolutionVerified.');
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission($report);

        $this->actingAs($admin)->patch($this->url($resolution), $this->decision($decision))->assertSessionHas('success');

        foreach ([$report->reporter, $resolution->submitter] as $recipient) {
            $notification = $recipient->notifications()->where('type', 'resolution_verified')->sole();
            $this->assertMatchesRegularExpression($expectedResult, json_encode($notification->data, JSON_THROW_ON_ERROR));
        }
    }

    public function test_ts15_06_tc15_15_failed_save_rolls_back_claim_and_emits_no_integrations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $resolution = $this->submission($report);
        $reporterNotificationCount = $report->reporter->notifications()->count();
        $submitterNotificationCount = $resolution->submitter->notifications()->count();
        Bus::fake([CalculateSapForUserJob::class]);
        Event::fake([HazardResolutionVerified::class]);
        Event::listen('eloquent.updating: '.HazardResolution::class, fn (): bool => false);

        $this->actingAs($admin)->patchJson($this->url($resolution), $this->decision('accepted'))->assertServerError();

        $this->assertPendingAndUnclaimed($resolution);
        $this->assertSame('open', $report->refresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'hazard_report', 'entity_id' => $report->id]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
        $this->assertSame($reporterNotificationCount, $report->reporter->notifications()->count());
        $this->assertSame($submitterNotificationCount, $resolution->submitter->notifications()->count());
        Event::assertNotDispatched(HazardResolutionVerified::class);
        Bus::assertNotDispatched(CalculateSapForUserJob::class);
    }

    public function test_ts15_06_tc15_15_outer_rollback_discards_integrations_already_scheduled(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $resolution = $this->submission(HazardReport::factory()->open()->create());
        Bus::fake([CalculateSapForUserJob::class]);
        Event::fake([HazardResolutionVerified::class]);

        DB::beginTransaction();
        try {
            $this->actingAs($admin)->patch($this->url($resolution), $this->decision('accepted'))->assertSessionHas('success');
        } finally {
            DB::rollBack();
        }

        $this->assertPendingAndUnclaimed($resolution);
        Event::assertNotDispatched(HazardResolutionVerified::class);
        Bus::assertNotDispatched(CalculateSapForUserJob::class);
    }

    private function submission(HazardReport $report, ?User $submitter = null, ?string $submittedAt = null): HazardResolution
    {
        $submitter ??= User::factory()->create(['role' => 'employee']);

        return $report->resolutions()->create([
            'submitted_by' => $submitter->id,
            'department_id' => $submitter->department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => '',
            'status' => 'pending',
            'submitted_at' => $submittedAt ?? now(),
        ]);
    }

    /** @return array{decision: string, review_notes: string} */
    private function decision(string $status): array
    {
        return ['decision' => $status, 'review_notes' => 'Foto bukti sudah diperiksa.'];
    }

    private function url(HazardResolution $resolution): string
    {
        return route('hazards.resolutions.verify', [$resolution->hazard_report_id, $resolution]);
    }

    private function assertPendingAndUnclaimed(HazardResolution $resolution): void
    {
        $this->assertDatabaseHas('penyelesaian', [
            'id' => $resolution->id, 'status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_notes' => null,
        ]);
        $this->assertDatabaseHas('hazard_reports', ['id' => $resolution->hazard_report_id, 'assigned_admin_id' => null]);
    }
}
