<?php

namespace Tests\Feature;

use App\Events\HazardStatusUpdated;
use App\Models\HazardReport;
use App\Models\HazardStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class Pbi14HazardStatusTest extends TestCase
{
    use DatabaseTransactions;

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
            'status' => 'closed', 'reason' => 'Perbaikan selesai.',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'in_progress', 'assigned_admin_id' => null, 'closed_at' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_04_tc14_09_employee_cannot_update_status(): void
    {
        $employee = User::factory()->create();
        $report = HazardReport::factory()->open()->create(['reporter_id' => $employee->id]);

        $this->actingAs($employee)->patchJson(route('hazards.status.update', $report), [
            'status' => 'in_progress', 'reason' => 'Perbaikan dimulai.',
        ])->assertForbidden();

        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_04_tc14_10_guest_cannot_view_form_or_update_status(): void
    {
        $report = HazardReport::factory()->open()->create();

        $this->get(route('hazards.show', [$report, 'ubah-status' => 1]))->assertRedirect(route('login'));
        $this->patch(route('hazards.status.update', $report), [
            'status' => 'in_progress', 'reason' => 'Perbaikan dimulai.',
        ])->assertRedirect(route('login'));

        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_04_tc14_11_unavailable_and_archived_reports_cannot_be_updated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->archived()->create();
        $payload = ['status' => 'in_progress', 'reason' => 'Perbaikan dimulai.'];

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
            'status' => 'in_progress', 'reason' => 'Perbaikan dimulai.',
        ])->assertRedirect(route('hazards.show', $report));

        $history = $report->histories()->sole();
        $this->assertCount(1, $events);
        $this->assertSame($report->id, $events[0]->reportId);
        $this->assertSame($report->reporter_id, $events[0]->reporterId);
        $this->assertSame($history->id, $events[0]->historyId);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'hazard_report', 'entity_id' => $report->id,
            'actor_id' => $admin->id, 'action' => 'update_status',
        ]);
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
            'status' => 'in_progress', 'reason' => 'Perbaikan dimulai.',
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
            'reason' => '  Perbaikan dimulai.  ',
        ])->assertRedirect(route('hazards.show', $report));

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'in_progress', 'assigned_admin_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id,
            'from_status' => 'open',
            'to_status' => 'in_progress',
            'actor_id' => $admin->id,
            'reason' => 'Perbaikan dimulai.',
            'created_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'update_status',
        ]);
        Event::assertDispatched(HazardStatusUpdated::class, fn (HazardStatusUpdated $event): bool => $event->reportId === $report->id
            && $event->reporterId === $report->reporter_id);

        $this->get(route('hazards.show', $report))
            ->assertOk()
            ->assertSeeText('Status laporan berhasil diperbarui.')
            ->assertSeeText('Riwayat status')
            ->assertSeeText('Perbaikan dimulai.')
            ->assertSeeText($admin->name);
    }

    public function test_ts14_03_tc14_05_other_admin_can_read_but_cannot_update_claimed_report(): void
    {
        $owner = User::factory()->create(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create(['assigned_admin_id' => $owner->id]);

        $this->actingAs($otherAdmin)->get(route('hazards.show', [$report, 'ubah-status' => 1]))
            ->assertOk()
            ->assertSeeText($owner->name)
            ->assertDontSeeText('Ubah Status')
            ->assertDontSeeHtml('name="reason"');
        $this->patchJson(route('hazards.status.update', $report), [
            'status' => 'in_progress',
            'reason' => 'Perbaikan dimulai.',
        ])->assertForbidden();

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => $owner->id,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_06_tc14_15_status_form_shows_validation_and_can_be_cancelled_without_claiming_report(): void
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
            ->assertDontSeeHtml('value="closed"')
            ->assertSeeHtml('href="'.$detailUrl.'">Batal</a>');

        $this->from($formUrl)->patch($updateUrl, ['status' => 'in_progress', 'reason' => '   '])
            ->assertRedirect($formUrl)
            ->assertSessionHasErrors(['reason' => 'Alasan perubahan status wajib diisi.']);
        $this->withCookie(config('session.cookie'), session()->getId())->get($formUrl)
            ->assertOk()
            ->assertSeeText('Alasan perubahan status wajib diisi.')
            ->assertSeeHtml('name="reason"');
        $this->get($detailUrl)->assertOk()->assertDontSeeHtml('name="reason"');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_03_tc14_06_tc14_07_invalid_attempts_leave_open_report_unclaimed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $url = route('hazards.status.update', $report);

        $this->actingAs($admin)->patchJson($url, [
            'status' => 'in_progress', 'reason' => '   ',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson($url, [
            'status' => 'rejected', 'reason' => 'Tidak valid.',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($url, [
            'status' => 'open', 'reason' => 'Status sama.',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
    }

    public function test_ts14_02_tc14_04_owner_can_close_with_accepted_evidence_once_the_file_exists(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->inProgress()->create(['assigned_admin_id' => $admin->id]);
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
        $payload = ['status' => 'closed', 'reason' => 'Perbaikan terverifikasi.'];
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
        $this->assertDatabaseHas('hazard_history_status', [
            'hazard_report_id' => $report->id, 'from_status' => 'in_progress', 'to_status' => 'closed',
        ]);
    }

    public function test_ts14_05_tc14_13_failed_history_write_rolls_back_status_claim_and_audit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        Event::listen('eloquent.creating: '.HazardStatusHistory::class, fn (): bool => false);

        $this->actingAs($admin)->patchJson(route('hazards.status.update', $report), [
            'status' => 'in_progress', 'reason' => 'Perbaikan dimulai.',
        ])->assertServerError();

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $report->id, 'status' => 'open', 'assigned_admin_id' => null,
        ]);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'hazard_report', 'entity_id' => $report->id]);
    }
}
