<?php

namespace Tests\Feature;

use App\Events\HazardStatusUpdated;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\HazardStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class Pbi14HazardStatusTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_verify_pending_hazard_from_report_detail(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->pending()->create();
        $detailUrl = route('hazards.show', $report);

        $this->actingAs($admin)->get($detailUrl)
            ->assertOk()->assertSeeText('Menunggu Verifikasi')->assertSeeText('Verifikasi Laporan');
        $this->get(route('hazards.show', [$report, 'ubah-status' => 1]))
            ->assertOk()->assertSeeHtml('value="open"')->assertDontSeeHtml('value="in_progress"')->assertDontSeeHtml('value="closed"');
        $this->assertNull($report->refresh()->assigned_admin_id);

        $this->patch(route('hazards.status.update', $report), ['status' => 'open'])->assertRedirect($detailUrl);

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id,
            'status' => 'open',
            'verified_by' => $admin->id,
            'verified_at' => now()->toDateTimeString(),
            'assigned_admin_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id,
            'from_status' => 'pending_verification',
            'to_status' => 'open',
            'actor_id' => $admin->id,
        ]);
        $this->get($detailUrl)->assertOk()->assertSeeText('Ubah Status')->assertSeeText('Menunggu Verifikasi → Open');
    }

    public function test_employee_cannot_verify_own_pending_hazard(): void
    {
        $report = HazardReport::factory()->pending()->create();

        $this->actingAs($report->reporter)->get(route('hazards.show', $report))
            ->assertOk()->assertDontSeeText('Verifikasi Laporan');
        $this->patchJson(route('hazards.status.update', $report), ['status' => 'open'])->assertForbidden();

        $this->assertSame('pending_verification', $report->refresh()->status);
        $this->assertNull($report->verified_at);
        $this->assertNull($report->assigned_admin_id);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    #[TestWith(['in_progress'])]
    #[TestWith(['closed'])]
    public function test_admin_cannot_skip_initial_verification_of_pending_hazard(string $status): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->pending()->create();

        $this->actingAs($admin)->patchJson(route('hazards.status.update', $report), ['status' => $status])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'Perubahan status ini tidak diizinkan.');

        $this->assertSame('pending_verification', $report->refresh()->status);
        $this->assertNull($report->verified_at);
        $this->assertNull($report->assigned_admin_id);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_01_tc14_01_admin_sees_current_status_and_available_action(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();

        $this->actingAs($admin)->get(route('hazards.index'))->assertOk()->assertSeeText($report->title);
        $this->get(route('hazards.show', $report))
            ->assertOk()->assertSeeText($report->title)->assertSeeText('Open')->assertSeeText('Ubah Status');
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    public function test_ts14_04_tc14_08_rejects_closure_without_accepted_submission(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->inProgress()->create();

        $this->actingAs($admin)->patchJson(route('hazards.status.update', $report), [
            'status' => 'closed',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'in_progress', 'assigned_admin_id' => null, 'closed_at' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_04_tc14_09_employee_cannot_update_status(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $employee->department->update(['is_hse' => true]);
        $report = HazardReport::factory()->open()->create(['reporter_id' => $employee->id]);

        $this->actingAs($employee)->get(route('hazards.show', [$report, 'ubah-status' => 1]))
            ->assertOk()->assertDontSeeText('Ubah Status');
        $this->patchJson(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertForbidden();

        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_super_admin_updates_claimed_report_without_replacing_the_assigned_admin(): void
    {
        $superAdmin = User::where('role', 'super_admin')->first() ?? User::factory()->create(['role' => 'super_admin']);
        $owner = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create(['assigned_admin_id' => $owner->id]);

        $this->actingAs($superAdmin)->get(route('hazards.show', $report))
            ->assertOk()->assertSeeText('Ubah Status');
        $this->get(route('hazards.show', [$report, 'ubah-status' => 1]))
            ->assertOk()->assertSeeHtml('value="in_progress"');
        $this->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertRedirect(route('hazards.show', $report));

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'in_progress', 'assigned_admin_id' => $owner->id,
        ]);
        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id, 'from_status' => 'open', 'to_status' => 'in_progress',
            'actor_id' => $superAdmin->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'ubah', 'actor_id' => $superAdmin->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'claim',
        ]);
    }

    public function test_super_admin_can_open_pending_report_without_blocking_admin_follow_up(): void
    {
        $superAdmin = User::where('role', 'super_admin')->first() ?? User::factory()->create(['role' => 'super_admin']);
        $report = HazardReport::factory()->pending()->create();

        $this->actingAs($superAdmin)->patch(route('hazards.status.update', $report), [
            'status' => 'open',
        ])->assertRedirect(route('hazards.show', $report));
        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'verified_by' => $superAdmin->id, 'assigned_admin_id' => null,
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertRedirect(route('hazards.show', $report));
        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'in_progress', 'assigned_admin_id' => $admin->id,
        ]);
    }

    public function test_ts14_04_tc14_10_guest_cannot_view_form_or_update_status(): void
    {
        $report = HazardReport::factory()->open()->create();

        $this->get(route('hazards.show', [$report, 'ubah-status' => 1]))->assertRedirect(route('login'));
        $this->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertRedirect(route('login'));

        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_04_tc14_11_unavailable_and_archived_reports_cannot_be_updated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->archived()->create();
        $payload = ['status' => 'in_progress'];

        $this->actingAs($admin)->patchJson(route('hazards.status.update', 0), $payload)->assertNotFound();
        $this->patchJson(route('hazards.status.update', $report), $payload)->assertNotFound();

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_06_tc14_14_audit_and_notification_event_contract(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $events = [];
        Event::listen(HazardStatusUpdated::class, function (HazardStatusUpdated $event) use (&$events): void {
            $events[] = $event;
        });

        $this->actingAs($admin)->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertRedirect(route('hazards.show', $report));

        $history = $report->histories()->sole();
        $this->assertCount(1, $events);
        $this->assertSame($report->id, $events[0]->reportId);
        $this->assertSame($report->reporter_id, $events[0]->reporterId);
        $this->assertSame($history->id, $events[0]->historyId);
        $audit = DB::table('audit_logs')->where('entity_type', 'hazard_report')
            ->where('entity_id', $report->id)
            ->where('action', '!=', 'claim')
            ->sole();
        $this->assertSame('ubah', $audit->action);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame(['status' => 'open'], json_decode($audit->before_values, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(['status' => 'in_progress'], json_decode($audit->after_values, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_ts14_06_tc14_14_notification_delivery_through_pbi26(): void
    {
        if (! Event::hasListeners(HazardStatusUpdated::class)) {
            $this->markTestSkipped('PBI-26 belum menyediakan listener notifikasi status hazard pada branch Sekar.');
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $notifications = $report->reporter->notifications();

        $this->actingAs($admin)->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertRedirect(route('hazards.show', $report));

        $this->assertSame(1, $notifications->count());
    }

    public function test_ts14_02_tc14_02_tc14_03_first_admin_claims_open_report_and_records_status_history(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        Event::fake([HazardStatusUpdated::class]);

        $this->actingAs($admin)->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress',
            'actor_id' => $report->reporter_id,
            'assigned_admin_id' => $report->reporter_id,
        ])->assertRedirect(route('hazards.show', $report));

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'in_progress', 'assigned_admin_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id,
            'from_status' => 'open',
            'to_status' => 'in_progress',
            'actor_id' => $admin->id,
            'reason' => null,
            'created_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'ubah', 'actor_id' => $admin->id,
        ]);
        Event::assertDispatched(HazardStatusUpdated::class, fn (HazardStatusUpdated $event): bool => $event->reportId === $report->id
            && $event->reporterId === $report->reporter_id);

        $this->get(route('hazards.show', $report))
            ->assertOk()
            ->assertSeeText('Status laporan berhasil diperbarui.')
            ->assertSeeText('Riwayat status')
            ->assertSeeText('Open → Proses')
            ->assertSeeText($admin->name);
    }

    public function test_ts14_03_tc14_05_other_admin_can_read_but_cannot_update_claimed_report(): void
    {
        $department = Department::create(['code' => 'HSE-PBI14', 'name' => 'HSE PBI-14', 'is_hse' => true]);
        [$owner, $otherAdmin] = User::factory()->count(2)->create([
            'department_id' => $department->id,
            'role' => 'admin',
        ]);
        $report = HazardReport::factory()->open()->create(['assigned_admin_id' => $owner->id]);
        $unassignedReport = HazardReport::factory()->open()->create();

        $this->actingAs($otherAdmin)->get(route('hazards.show', [$report, 'ubah-status' => 1]))
            ->assertOk()
            ->assertSeeText($owner->name)
            ->assertDontSeeText('Ubah Status')
            ->assertDontSeeHtml('name="reason"');
        $this->patchJson(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertForbidden();

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => $owner->id,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);

        $this->patch(route('hazards.status.update', $unassignedReport), [
            'status' => 'in_progress',
        ])->assertRedirect(route('hazards.show', $unassignedReport));
        $this->assertSame($otherAdmin->id, $unassignedReport->refresh()->assigned_admin_id);
    }

    public function test_ts14_03_tc14_06_missing_status_shows_validation_and_leaves_report_unclaimed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $detailUrl = route('hazards.show', $report);
        $formUrl = route('hazards.show', [$report, 'ubah-status' => 1]);
        $updateUrl = route('hazards.status.update', $report);

        $this->actingAs($admin)->get($detailUrl)
            ->assertOk()
            ->assertSeeText('Ubah Status')
            ->assertDontSeeHtml('name="reason"');
        $this->get($formUrl)
            ->assertOk()
            ->assertSeeHtml('action="'.$updateUrl.'"')
            ->assertSeeHtml('value="PATCH"')
            ->assertSeeHtml('value="in_progress"')
            ->assertSeeHtml('value="closed"')
            ->assertDontSeeHtml('name="reason"')
            ->assertSeeHtml('href="'.$detailUrl.'">Batal</a>');

        $this->from($formUrl)->patch($updateUrl, ['status' => ''])
            ->assertRedirect($formUrl)
            ->assertSessionHasErrors(['status' => 'Pilih status baru.']);
        $this->withCookie(config('session.cookie'), session()->getId())->get($formUrl)
            ->assertOk()
            ->assertSeeText('Pilih status baru.')
            ->assertSeeHtml('name="status"');
        $this->get($detailUrl)->assertOk()->assertDontSeeHtml('name="status"');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    #[TestWith(['invalid'])]
    #[TestWith(['rejected'])]
    #[TestWith(['open'])]
    public function test_ts14_03_tc14_07_invalid_or_unchanged_status_leaves_report_unclaimed(string $status): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $url = route('hazards.status.update', $report);

        $this->actingAs($admin)->patchJson($url, [
            'status' => $status,
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    #[TestWith(['open'])]
    #[TestWith(['inProgress'])]
    public function test_ts14_02_tc14_04_owner_can_close_with_accepted_evidence_once_the_file_exists(string $state): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->{$state}()->create(['assigned_admin_id' => $admin->id]);
        $initialStatus = $report->status;
        $resolution = $report->resolutions()->create([
            'submitted_by' => $report->reporter_id,
            'department_id' => $report->reporter_department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => 'Perbaikan telah dilakukan.',
            'status' => 'accepted',
            'submitted_at' => now(),
        ]);
        $photo = $resolution->photos()->create([
            'uploaded_by' => $report->reporter_id,
            'disk' => 'local',
            'path' => 'hazard-resolutions/evidence.png',
            'original_name' => 'evidence.png',
            'mime_type' => 'image/png',
            'size_bytes' => 100,
        ]);
        $payload = ['status' => 'closed'];
        $url = route('hazards.status.update', $report);

        $this->actingAs($admin)->patchJson($url, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        Storage::disk('local')->put($photo->path, $png);
        Storage::disk('local')->assertExists($photo->path);

        $this->patch($url, $payload)->assertRedirect(route('hazards.show', $report));

        $this->assertSame('closed', $report->refresh()->status);
        $this->assertNotNull($report->closed_at);
        $this->assertSame($admin->id, $report->assigned_admin_id);
        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id, 'from_status' => $initialStatus, 'to_status' => 'closed',
            'actor_id' => $admin->id, 'reason' => null,
        ]);
    }

    public function test_ts14_05_tc14_13_failed_history_write_rolls_back_status_claim_and_audit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        Event::listen('eloquent.creating: '.HazardStatusHistory::class, fn (): bool => false);

        $this->actingAs($admin)->patchJson(route('hazards.status.update', $report), [
            'status' => 'in_progress',
        ])->assertServerError();

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'hazard_report', 'entity_id' => $report->id]);
    }
}
