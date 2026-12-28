<?php

namespace Tests\Feature;

use App\Models\SafetyTalk;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PBI-20 — Pencatatan Safety Talk oleh karyawan.
 */
class SafetyTalkRecordingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $alice;
    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->alice = User::factory()->create();
        $this->bob = User::factory()->create();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'client_request_id' => (string) Str::uuid(),
            'topic' => 'Penggunaan APD sebelum memasuki area kerja',
            'held_on' => IdFormat::today(),
            'participants_count' => 12,
            'content' => 'Materi APD harian untuk tim operasional.',
        ], $overrides);
    }

    public function test_employee_can_open_the_recording_form(): void
    {
        $this->actingAs($this->alice)->get(route('safety-talks.create'))
            ->assertOk()
            ->assertSee('Catat kegiatan Safety Talk')
            ->assertSee($this->alice->name)
            ->assertSee('name="client_request_id"', false);
    }

    public function test_admin_cannot_record_safety_talks(): void
    {
        $this->actingAs($this->admin)->get(route('safety-talks.create'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('safety-talks.store'), $this->payload())->assertForbidden();

        $this->assertDatabaseCount('safety_talk', 0);
    }

    public function test_store_creates_a_pending_talk_owned_by_the_logged_in_user(): void
    {
        $response = $this->actingAs($this->alice)->post(route('safety-talks.store'), $this->payload([
            // upaya manipulasi: tidak boleh berpengaruh
            'created_by' => $this->bob->id,
            'department_id' => $this->bob->department_id,
            'status' => 'published',
            'verified_at' => now()->toDateTimeString(),
            'verified_by' => $this->admin->id,
        ]));

        $talk = SafetyTalk::firstOrFail();

        $response->assertRedirect(route('safety-talks.show', $talk));
        $response->assertSessionHas('success', 'Safety Talk dicatat dan menunggu verifikasi HSE.');

        $this->assertSame($this->alice->id, $talk->created_by);
        $this->assertSame($this->alice->department_id, $talk->department_id);
        $this->assertSame(SafetyTalk::STATUS_PENDING, $talk->status);
        $this->assertNull($talk->verified_at);
        $this->assertNull($talk->verified_by);
        $this->assertSame(12, $talk->participants_count);
        $this->assertSame('Penggunaan APD sebelum memasuki area kerja', $talk->topic);
        $this->assertTrue($talk->isPending());
        $this->assertSame('Belum Diverifikasi', $talk->statusLabel());
    }

    public function test_held_date_is_stored_at_noon_jakarta_time(): void
    {
        $this->actingAs($this->alice)->post(route('safety-talks.store'), $this->payload(['held_on' => '2026-10-01']));

        $talk = SafetyTalk::firstOrFail();

        $this->assertSame('2026-10-01 12:00', $talk->held_at->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame('2026-10-01', $talk->held_at->toDateString()); // tanggal UTC sama => batas bulan SAP aman
    }

    public function test_validation_rejects_invalid_input(): void
    {
        $tomorrow = Carbon::now('Asia/Jakarta')->addDay()->toDateString();

        $cases = [
            'topic' => ['topic' => ''],
            'held_on' => ['held_on' => $tomorrow],
            'participants_count' => ['participants_count' => 0],
            'content' => ['content' => ''],
            'client_request_id' => ['client_request_id' => 'bukan-uuid'],
        ];

        foreach ($cases as $field => $override) {
            $this->actingAs($this->alice)
                ->post(route('safety-talks.store'), $this->payload($override))
                ->assertSessionHasErrors($field);
        }

        $this->assertDatabaseCount('safety_talk', 0);
    }

    public function test_admins_are_notified_and_an_audit_row_is_written(): void
    {
        $otherAdmin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($this->alice)->post(route('safety-talks.store'), $this->payload());

        $talk = SafetyTalk::firstOrFail();

        foreach ([$this->admin, $otherAdmin] as $admin) {
            $this->assertCount(1, $admin->notifications);
            $this->assertSame('Safety talk menunggu verifikasi', $admin->notifications->first()->data['title']);
        }
        $this->assertCount(0, $this->alice->notifications);
        $this->assertCount(0, $this->bob->notifications);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'safety_talk.record',
            'entity_type' => 'safety_talk',
            'entity_id' => $talk->id,
            'actor_id' => $this->alice->id,
        ]);
    }

    public function test_double_submit_with_same_request_id_creates_one_record(): void
    {
        $payload = $this->payload();

        $this->actingAs($this->alice)->post(route('safety-talks.store'), $payload);
        $this->actingAs($this->alice)->post(route('safety-talks.store'), $payload)
            ->assertSessionHas('success', 'Safety Talk ini sudah tercatat sebelumnya.');

        $this->assertDatabaseCount('safety_talk', 1);
        $this->assertCount(1, $this->admin->notifications); // notifikasi tidak dobel
    }

    public function test_request_id_of_another_user_is_rejected(): void
    {
        $payload = $this->payload();

        $this->actingAs($this->alice)->post(route('safety-talks.store'), $payload);
        $this->actingAs($this->bob)->post(route('safety-talks.store'), $payload)
            ->assertSessionHasErrors('client_request_id');

        $this->assertDatabaseCount('safety_talk', 1);
    }

    public function test_employee_only_sees_own_talks(): void
    {
        $mine = SafetyTalk::factory()->byUser($this->alice)->create(['topic' => 'Milik Alice']);
        $theirs = SafetyTalk::factory()->byUser($this->bob)->create(['topic' => 'Milik Bob']);

        $this->actingAs($this->alice)->get(route('safety-talks.index'))
            ->assertOk()
            ->assertSee('Milik Alice')
            ->assertDontSee('Milik Bob');

        $this->actingAs($this->alice)->get(route('safety-talks.show', $mine))->assertOk()->assertSee('Milik Alice');
        $this->actingAs($this->alice)->get(route('safety-talks.show', $theirs))->assertNotFound();

        $this->actingAs($this->admin)->get(route('safety-talks.show', $theirs))->assertOk();
    }

    public function test_index_shows_summary_cards_and_filters(): void
    {
        SafetyTalk::factory()->byUser($this->alice)->create(['topic' => 'Belum Diverifikasi A']);
        SafetyTalk::factory()->byUser($this->alice)->verified($this->admin)->create(['topic' => 'Sudah Verifikasi B']);

        $viewer = $this->actingAs($this->alice);

        $viewer->get(route('safety-talks.index'))
            ->assertOk()
            ->assertSee('Total kegiatan')
            ->assertSee('Menunggu verifikasi');

        $viewer->get(route('safety-talks.index', ['status' => 'pending']))
            ->assertSee('Belum Diverifikasi A')->assertDontSee('Sudah Verifikasi B');

        $viewer->get(route('safety-talks.index', ['status' => 'verified']))
            ->assertSee('Sudah Verifikasi B')->assertDontSee('Belum Diverifikasi A');

        $viewer->get(route('safety-talks.index', ['q' => 'Sudah']))
            ->assertSee('Sudah Verifikasi B')->assertDontSee('Belum Diverifikasi A');

        $viewer->get(route('safety-talks.index', ['from' => '2026-10-10', 'to' => '2026-10-01']))
            ->assertSessionHasErrors('to');
    }

    public function test_pending_talk_is_not_counted_in_sap(): void
    {
        $this->actingAs($this->alice)->post(route('safety-talks.store'), $this->payload());

        $summary = app(SapCalculationService::class)->calculateForUser($this->alice, now());

        $this->assertSame(0, (int) $summary->safety_talk_count);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('safety-talks.index'))->assertRedirect(route('login'));
        $this->get(route('safety-talks.create'))->assertRedirect(route('login'));
        $this->post(route('safety-talks.store'), $this->payload())->assertRedirect(route('login'));
    }
}
