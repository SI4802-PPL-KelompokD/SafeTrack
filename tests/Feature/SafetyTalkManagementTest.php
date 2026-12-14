<?php

namespace Tests\Feature;

use App\Models\SafetyTalk;
use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * PBI-22 — Verifikasi dan kelola (arsip / pulihkan) Safety Talk, termasuk dampaknya ke SAP.
 */
class SafetyTalkManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->alice = User::factory()->create();
    }

    private function talk(array $attrs = []): SafetyTalk
    {
        return SafetyTalk::factory()->byUser($this->alice)->heldOn(IdFormat::today())->create($attrs);
    }

    private function sapCount(): int
    {
        $summary = SapMonthlySummary::where('user_id', $this->alice->id)
            ->where('period', Carbon::parse(IdFormat::today())->format('Y-m-01'))
            ->first();

        return $summary ? (int) $summary->safety_talk_count : 0;
    }

    private function ledger(SafetyTalk $talk)
    {
        return SapEntry::where('user_id', $this->alice->id)
            ->where('activity', 'safety_talk_published')
            ->where('source_id', $talk->id);
    }

    // ----------------------------------------------------------------- akses

    public function test_admin_index_lists_all_talks_with_review_action(): void
    {
        $this->talk(['topic' => 'Talk Menunggu']);
        $this->talk(['topic' => 'Talk Arsip'])->delete();

        $this->actingAs($this->admin)->get(route('safety-talks.index'))
            ->assertOk()
            ->assertSee('Talk Menunggu')
            ->assertSee($this->alice->name)
            ->assertSee('Tinjau')
            ->assertDontSee('Talk Arsip');

        $this->actingAs($this->admin)->get(route('safety-talks.index', ['archive' => 1]))
            ->assertOk()
            ->assertSee('Talk Arsip')
            ->assertDontSee('Talk Menunggu');
    }

    public function test_employees_cannot_verify_archive_or_restore(): void
    {
        $pending = $this->talk();
        $archived = $this->talk();
        $archived->delete();

        $this->actingAs($this->alice);

        $this->post(route('safety-talks.verify', $pending), [])
            ->assertRedirect(route('dashboard'))->assertSessionHas('error');
        $this->delete(route('safety-talks.archive', $pending), ['reason' => 'Coba arsipkan sendiri'])
            ->assertRedirect(route('dashboard'))->assertSessionHas('error');
        $this->post(route('safety-talks.restore', $archived))
            ->assertRedirect(route('dashboard'))->assertSessionHas('error');

        $this->assertTrue($pending->fresh()->isPending());
        $this->assertNotNull(SafetyTalk::onlyTrashed()->find($archived->id));
    }

    public function test_employee_does_not_see_admin_controls(): void
    {
        $talk = $this->talk();

        $this->actingAs($this->alice)->get(route('safety-talks.show', $talk))
            ->assertOk()
            ->assertDontSee('Verifikasi kegiatan')
            ->assertDontSee('Arsipkan');

        $this->actingAs($this->admin)->get(route('safety-talks.show', $talk))
            ->assertOk()
            ->assertSee('Verifikasi kegiatan')
            ->assertSee('Arsipkan');
    }

    // ------------------------------------------------------------ verifikasi

    public function test_admin_verifies_a_pending_talk_and_sap_is_updated(): void
    {
        $talk = $this->talk();

        $this->assertSame(0, $this->sapCount());

        $this->actingAs($this->admin)
            ->post(route('safety-talks.verify', $talk), ['note' => 'Materi sesuai'])
            ->assertRedirect(route('safety-talks.show', $talk))
            ->assertSessionHas('success', 'Kegiatan terverifikasi. Pencapaian SAP diperbarui.');

        $talk->refresh();
        $this->assertSame(SafetyTalk::STATUS_VERIFIED, $talk->status);
        $this->assertSame($this->admin->id, $talk->verified_by);
        $this->assertNotNull($talk->verified_at);
        $this->assertNotNull($talk->published_at);
        $this->assertSame('Materi sesuai', $talk->verification_note);
        $this->assertSame('Terverifikasi', $talk->statusLabel());

        // notifikasi ke pelaksana + audit
        $this->assertSame('Safety talk terverifikasi', $this->alice->notifications()->first()->data['title']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'safety_talk.verify', 'entity_type' => 'safety_talk',
            'entity_id' => $talk->id, 'actor_id' => $this->admin->id,
        ]);

        // SAP: baris ledger aktif + rekap bulan kegiatan bertambah 1
        $this->assertTrue($this->ledger($talk)->where('is_void', false)->exists());
        $this->assertSame(1, $this->sapCount());
    }

    public function test_a_talk_cannot_be_verified_twice(): void
    {
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $talk = $this->talk();

        $this->actingAs($this->admin)->post(route('safety-talks.verify', $talk), ['note' => 'Pertama']);
        $verifiedAt = $talk->fresh()->verified_at;

        $this->actingAs($otherAdmin)->post(route('safety-talks.verify', $talk), ['note' => 'Kedua'])
            ->assertRedirect(route('safety-talks.show', $talk))
            ->assertSessionHas('error', 'Safety Talk sudah diverifikasi atau diarsipkan.');

        $talk->refresh();
        $this->assertSame($this->admin->id, $talk->verified_by);
        $this->assertSame('Pertama', $talk->verification_note);
        $this->assertTrue($verifiedAt->equalTo($talk->verified_at));
        $this->assertSame(1, $this->sapCount());
    }

    public function test_an_archived_talk_cannot_be_verified(): void
    {
        $talk = $this->talk();
        $talk->delete();

        $this->actingAs($this->admin)->post(route('safety-talks.verify', $talk), [])->assertNotFound();

        $this->assertNull(SafetyTalk::withTrashed()->find($talk->id)->verified_at);
    }

    public function test_verification_note_has_a_length_limit(): void
    {
        $talk = $this->talk();

        $this->actingAs($this->admin)
            ->post(route('safety-talks.verify', $talk), ['note' => str_repeat('a', 1001)])
            ->assertSessionHasErrors('note');

        $this->assertTrue($talk->fresh()->isPending());
    }

    // -------------------------------------------------------- arsip & pulihkan

    public function test_archive_requires_a_reason(): void
    {
        $talk = $this->talk();

        $this->actingAs($this->admin)->delete(route('safety-talks.archive', $talk), [])
            ->assertSessionHasErrors('reason');

        $this->assertNull($talk->fresh()->deleted_at);
    }

    public function test_archive_and_restore_keep_status_and_keep_sap_consistent(): void
    {
        $talk = $this->talk();
        $this->actingAs($this->admin)->post(route('safety-talks.verify', $talk), []);
        $this->assertSame(1, $this->sapCount());

        // ---- arsipkan
        $this->actingAs($this->admin)
            ->delete(route('safety-talks.archive', $talk), ['reason' => 'Pencatatan kegiatan duplikat'])
            ->assertRedirect(route('safety-talks.index'))
            ->assertSessionHas('success', 'Safety talk diarsipkan. SAP diperbarui.');

        $archived = SafetyTalk::onlyTrashed()->findOrFail($talk->id);
        $this->assertSame(SafetyTalk::STATUS_VERIFIED, $archived->status); // status asli dipertahankan
        $this->assertSame('Pencatatan kegiatan duplikat', $archived->deletion_reason);
        $this->assertSame($this->admin->id, $archived->deleted_by);
        $this->assertSame('Diarsipkan', $archived->statusLabel());

        $this->assertTrue($this->ledger($talk)->where('is_void', true)->exists());
        $this->assertSame(0, $this->sapCount());
        $this->assertDatabaseHas('audit_logs', ['action' => 'safety_talk.archive', 'entity_id' => $talk->id]);
        $this->assertTrue($this->alice->notifications->contains(
            fn ($n) => $n->data['title'] === 'Safety talk diarsipkan'
        ));

        // karyawan tidak bisa lagi membukanya, admin masih bisa
        $this->actingAs($this->alice)->get(route('safety-talks.show', $talk))->assertNotFound();
        $this->actingAs($this->admin)->get(route('safety-talks.show', $talk))
            ->assertOk()->assertSee('Pencatatan kegiatan duplikat')->assertSee('Pulihkan');

        // ---- pulihkan
        $this->actingAs($this->admin)->post(route('safety-talks.restore', $talk))
            ->assertRedirect(route('safety-talks.show', $talk))
            ->assertSessionHas('success', 'Safety talk dipulihkan. SAP diperbarui.');

        $restored = SafetyTalk::findOrFail($talk->id);
        $this->assertNull($restored->deleted_at);
        $this->assertNull($restored->deletion_reason);
        $this->assertNull($restored->deleted_by);
        $this->assertSame(SafetyTalk::STATUS_VERIFIED, $restored->status);

        $this->assertTrue($this->ledger($talk)->where('is_void', false)->exists());
        $this->assertSame(1, $this->sapCount());
        $this->assertDatabaseHas('audit_logs', ['action' => 'safety_talk.restore', 'entity_id' => $talk->id]);
        $this->assertTrue($this->alice->notifications()->get()->contains(
            fn ($n) => $n->data['title'] === 'Safety talk dipulihkan'
        ));
        $this->actingAs($this->alice)->get(route('safety-talks.show', $talk))->assertOk();
    }

    public function test_archiving_a_pending_talk_keeps_it_pending_after_restore(): void
    {
        $talk = $this->talk();

        $this->actingAs($this->admin)->delete(route('safety-talks.archive', $talk), ['reason' => 'Salah input']);
        $this->actingAs($this->admin)->post(route('safety-talks.restore', $talk));

        $this->assertTrue(SafetyTalk::findOrFail($talk->id)->isPending());
        $this->assertSame(0, $this->sapCount());
    }

    public function test_cannot_archive_twice_or_restore_an_active_talk(): void
    {
        $talk = $this->talk();

        $this->actingAs($this->admin)->post(route('safety-talks.restore', $talk))
            ->assertRedirect(route('safety-talks.show', $talk))
            ->assertSessionHas('error', 'Safety Talk tidak sedang diarsipkan.');

        $this->actingAs($this->admin)->delete(route('safety-talks.archive', $talk), ['reason' => 'Duplikat']);
        $this->actingAs($this->admin)->delete(route('safety-talks.archive', $talk), ['reason' => 'Duplikat lagi'])
            ->assertNotFound();
    }

    public function test_talk_of_another_month_does_not_change_the_current_month_count(): void
    {
        $old = SafetyTalk::factory()->byUser($this->alice)->heldOn('2026-01-15')->create();
        $this->actingAs($this->admin)->post(route('safety-talks.verify', $old), []);

        $this->assertSame(0, $this->sapCount()); // rekap bulan berjalan tidak terpengaruh
        $this->assertSame(1, (int) SapMonthlySummary::where('user_id', $this->alice->id)
            ->where('period', '2026-01-01')->value('safety_talk_count'));
    }
}
