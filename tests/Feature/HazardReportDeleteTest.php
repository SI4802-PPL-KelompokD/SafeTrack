<?php

namespace Tests\Feature;

use App\Models\HazardReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HazardReportDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $karyawan;

    private HazardReport $report;

    private string $deletionReason = 'Laporan ganda dengan laporan sebelumnya';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->seed(\Database\Seeders\DemoSeeder::class);

        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->karyawan = User::where('username', 'karyawan')->firstOrFail();

        $this->report = HazardReport::factory()->create([
            'reporter_id' => $this->karyawan->id,
            'title' => 'Kabel terkelupas di area produksi',
        ]);
    }

    /**
     * TC-01 Admin membuka daftar laporan dan melihat tombol hapus.
     */
    public function test_tc01_admin_can_see_delete_button_on_hazard_index(): void
    {
        $this->actingAs($this->admin)
            ->get(route('hazards.index'))
            ->assertOk()
            ->assertSee('delete-report-'.$this->report->id, false);
    }

    /**
     * TC-02 Admin menghapus laporan dan laporan masuk arsip.
     */
    public function test_tc02_admin_can_delete_hazard_report(): void
    {
        $response = $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ]);

        $response->assertRedirect(route('hazards.index'))
            ->assertSessionHas('success', 'Laporan bahaya berhasil dihapus.');

        $this->assertDatabaseMissing('hazard_reports', [
            'id' => $this->report->id,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
        ]);

        $this->assertNotNull(
            HazardReport::onlyTrashed()->find($this->report->id)
        );
    }

    /**
     * TC-03 Data penghapusan tersimpan pada tabel hazard_reports.
     */
    public function test_tc03_deletion_metadata_is_saved(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertRedirect(route('hazards.index'));

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_by' => $this->admin->id,
            'deletion_reason' => $this->deletionReason,
        ]);

        $report = HazardReport::withTrashed()->findOrFail($this->report->id);

        $this->assertNotNull($report->deleted_at);
        $this->assertEquals($this->admin->id, $report->deleted_by);
        $this->assertEquals($this->deletionReason, $report->deletion_reason);
    }

    /**
     * TC-04 Penghapusan dicatat ke audit_logs.
     */
    public function test_tc04_delete_action_is_recorded_in_audit_logs(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertRedirect(route('hazards.index'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'arsip',
            'entity_type' => 'hazard_report',
            'entity_id' => $this->report->id,
            'actor_id' => $this->admin->id,
        ]);
    }

    /**
     * TC-05 Admin batal menghapus laporan.
     */
    public function test_tc05_admin_cancel_delete_keeps_report_active(): void
    {
        $this->actingAs($this->admin)
            ->get(route('hazards.index'))
            ->assertOk()
            ->assertSee('delete-report-'.$this->report->id, false);

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_at' => null,
            'deleted_by' => null,
            'deletion_reason' => null,
        ]);

        $this->assertNotNull(HazardReport::find($this->report->id));
    }

    /**
     * TC-06 Admin memulihkan laporan dari arsip.
     */
    public function test_tc06_admin_can_restore_deleted_hazard_report(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertRedirect(route('hazards.index'));

        $deletedReport = HazardReport::onlyTrashed()
            ->findOrFail($this->report->id);

        $response = $this->actingAs($this->admin)
            ->patch(route('hazards.restore', $deletedReport));

        $response->assertRedirect(route('hazards.index'))
            ->assertSessionHas('success', 'Laporan bahaya berhasil dipulihkan.');

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_at' => null,
            'deleted_by' => null,
            'deletion_reason' => null,
        ]);

        $this->assertNotNull(HazardReport::find($this->report->id));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'pulihkan',
            'entity_type' => 'hazard_report',
            'entity_id' => $this->report->id,
            'actor_id' => $this->admin->id,
        ]);
    }

    /**
     * TC-07 Alasan penghapusan wajib valid.
     */
    #[DataProvider('invalidDeletionReasonProvider')]
    public function test_tc07_invalid_deletion_reason_is_rejected(
        string $reason,
        string $expectedMessage
    ): void {
        $response = $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $reason,
            ]);

        $response->assertRedirect()
            ->assertSessionHasErrors([
                'deletion_reason' => $expectedMessage,
            ]);

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_at' => null,
            'deleted_by' => null,
            'deletion_reason' => null,
        ]);

        $this->assertNotNull(HazardReport::find($this->report->id));
        $this->assertNull(HazardReport::onlyTrashed()->find($this->report->id));
    }

    public static function invalidDeletionReasonProvider(): array
    {
        return [
            'alasan kosong' => [
                '',
                'Alasan penghapusan wajib diisi.',
            ],
            'alasan hanya spasi' => [
                '     ',
                'Alasan penghapusan wajib diisi.',
            ],
            'alasan kurang dari lima karakter' => [
                'abc',
                'Alasan penghapusan minimal 5 karakter.',
            ],
        ];
    }

    /**
     * TC-08 ID tidak ditemukan dan laporan yang sudah dihapus menghasilkan 404.
     */
    public function test_tc08_delete_nonexistent_or_already_deleted_report_returns_404(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', 99999), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertNotFound();

        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertRedirect(route('hazards.index'));

        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report->id), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertNotFound();
    }

    /**
     * TC-09 Karyawan tidak dapat melihat tombol hapus maupun menghapus laporan.
     */
    public function test_tc09_employee_cannot_delete_hazard_report(): void
    {
        $this->actingAs($this->karyawan)
            ->get(route('hazards.index'))
            ->assertOk()
            ->assertDontSee('delete-report-'.$this->report->id, false);

        $this->actingAs($this->karyawan)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_at' => null,
        ]);

        $this->assertNotNull(HazardReport::find($this->report->id));
    }

    /**
     * TC-10 Karyawan tidak dapat memulihkan laporan.
     */
    public function test_tc10_employee_cannot_restore_deleted_hazard_report(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('hazards.destroy', $this->report), [
                'deletion_reason' => $this->deletionReason,
            ])
            ->assertRedirect(route('hazards.index'));

        $deletedReport = HazardReport::onlyTrashed()
            ->findOrFail($this->report->id);

        $this->actingAs($this->karyawan)
            ->patch(route('hazards.restore', $deletedReport))
            ->assertForbidden();

        $this->assertNotNull(
            HazardReport::onlyTrashed()->find($this->report->id)
        );

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_by' => $this->admin->id,
            'deletion_reason' => $this->deletionReason,
        ]);
    }

    /**
     * TC-11 Pengguna belum login diarahkan ke halaman login.
     */
    public function test_tc11_guest_is_redirected_to_login_when_deleting_report(): void
    {
        $this->delete(route('hazards.destroy', $this->report), [
            'deletion_reason' => $this->deletionReason,
        ])
            ->assertRedirect(route('login'));

        $this->assertDatabaseHas('hazard_reports', [
            'id' => $this->report->id,
            'deleted_at' => null,
        ]);

        $this->assertNotNull(HazardReport::find($this->report->id));
    }
}
