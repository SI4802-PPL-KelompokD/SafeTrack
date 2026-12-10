<?php

namespace Tests\Feature;

use App\Models\DailyInspection;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInspectionFixtures;
use Tests\TestCase;

class InspectionReviewTest extends TestCase
{
    use BuildsInspectionFixtures;
    use RefreshDatabase;

    private const REVIEW_NOTES = 'Temuan sudah dikoordinasikan dengan departemen Operasional.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(DemoSeeder::class);
    }

    private function operationalDepartmentId(): int
    {
        return (int) $this->userByUsername('karyawan')->department_id;
    }

    private function pitInspection(): DailyInspection
    {
        return $this->createInspection('PIT/Front Loading', $this->operationalDepartmentId(), ['yes', 'no', 'no']);
    }

    public function test_admin_can_open_detail_with_review_button_from_inspection_menu(): void
    {
        $inspection = $this->pitInspection();
        $admin = $this->userByUsername('admin');

        $this->actingAs($admin)
            ->get(route('daily-inspections.index'))
            ->assertOk()
            ->assertSee(route('daily-inspections.show', $inspection), false);

        $this->actingAs($admin)
            ->get(route('daily-inspections.show', $inspection))
            ->assertOk()
            ->assertSee('PIT/Front Loading')
            ->assertSee('Review inspeksi')
            ->assertSee('Jalur evakuasi di area front loading tertutup tumpukan material.');
    }

    public function test_detail_page_survives_soft_deleted_work_area(): void
    {
        $inspection = $this->pitInspection();
        $inspection->workArea()->delete();

        $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.show', $inspection))
            ->assertOk();
    }

    public function test_missing_photo_file_returns_404_instead_of_server_error(): void
    {
        $inspection = $this->createInspection('PIT/Front Loading', $this->operationalDepartmentId(), ['yes', 'no', 'no'], ['withPhotos' => true]);
        $photoId = (int) DB::table('inspection_photos')->value('id');

        $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.photos.show', [$inspection, $photoId]))
            ->assertNotFound();
    }

    public function test_inspector_can_view_detail_without_review_button(): void
    {
        $inspection = $this->pitInspection();

        $this->actingAs($this->userByUsername('hse'))
            ->get(route('daily-inspections.show', $inspection))
            ->assertOk()
            ->assertDontSee('Review inspeksi');
    }

    public function test_other_employee_cannot_open_detail_or_review(): void
    {
        $inspection = $this->pitInspection();
        $employee = $this->userByUsername('karyawan');

        $this->actingAs($employee)->get(route('daily-inspections.show', $inspection))->assertForbidden();
        $this->actingAs($employee)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->operationalDepartmentId(),
                'review_notes' => self::REVIEW_NOTES,
            ])
            ->assertForbidden();

        $this->assertSame('submitted', $inspection->fresh()->status);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $inspection = $this->pitInspection();

        $this->get(route('daily-inspections.show', $inspection))->assertRedirect(route('login'));
    }

    public function test_review_assigns_pic_and_moves_open_findings_to_in_progress(): void
    {
        $admin = $this->userByUsername('admin');
        $inspection = $this->pitInspection();

        $this->actingAs($admin)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->operationalDepartmentId(),
                'review_notes' => self::REVIEW_NOTES,
            ])
            ->assertRedirect(route('daily-inspections.show', $inspection))
            ->assertSessionHas('success', 'Review inspeksi berhasil disimpan. Status inspeksi menjadi Direview.');

        $inspection->refresh();
        $this->assertSame('reviewed', $inspection->status);
        $this->assertSame(self::REVIEW_NOTES, $inspection->review_notes);
        $this->assertSame($admin->id, (int) $inspection->reviewed_by);
        $this->assertNotNull($inspection->reviewed_at);
        $this->assertSame(['in_progress', 'in_progress'], $this->findingsOf($inspection)->pluck('status')->all());

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'ubah',
            'entity_type' => 'daily_inspection',
            'entity_id' => $inspection->id,
        ]);
    }

    public function test_review_requires_notes_and_valid_department(): void
    {
        $admin = $this->userByUsername('admin');
        $inspection = $this->pitInspection();

        $this->actingAs($admin)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->operationalDepartmentId(),
                'review_notes' => '',
            ])
            ->assertSessionHasErrors(['review_notes' => 'Catatan review wajib diisi.']);

        $this->actingAs($admin)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => 999999,
                'review_notes' => self::REVIEW_NOTES,
            ])
            ->assertSessionHasErrors(['department_id' => 'Departemen PIC tidak valid.']);

        $this->assertSame('submitted', $inspection->fresh()->status);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_review_notes_longer_than_1000_characters_is_rejected(): void
    {
        $inspection = $this->pitInspection();

        $this->actingAs($this->userByUsername('admin'))
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->operationalDepartmentId(),
                'review_notes' => str_repeat('a', 1001),
            ])
            ->assertSessionHasErrors(['review_notes' => 'Catatan review maksimal 1000 karakter.']);

        $this->assertSame('submitted', $inspection->fresh()->status);
    }

    public function test_inspection_without_findings_becomes_closed_after_review(): void
    {
        $inspection = $this->createInspection('Jalan', $this->operationalDepartmentId(), ['yes', 'yes', 'yes']);

        $this->actingAs($this->userByUsername('admin'))
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->operationalDepartmentId(),
                'review_notes' => 'Seluruh kondisi area sesuai standar.',
            ])
            ->assertSessionHas('success', 'Review inspeksi berhasil disimpan. Status inspeksi menjadi Selesai.');

        $this->assertSame('closed', $inspection->fresh()->status);
    }

    public function test_reviewed_inspection_can_change_pic_department(): void
    {
        $inspection = $this->createInspection(
            'PIT/Front Loading',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no'],
            ['status' => 'reviewed', 'findingStatus' => 'in_progress']
        );
        $maintenanceId = $this->maintenanceDepartmentId();
        $admin = $this->userByUsername('admin');

        $this->actingAs($admin)
            ->get(route('daily-inspections.show', $inspection))
            ->assertSee('Ubah penugasan PIC');

        $this->actingAs($admin)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $maintenanceId,
                'review_notes' => 'Perbaikan dialihkan ke departemen Maintenance.',
            ])
            ->assertSessionHas('success');

        $inspection->refresh();
        $this->assertSame($maintenanceId, (int) $inspection->department_id);
        $this->assertSame('reviewed', $inspection->status);
        $this->assertSame(['in_progress', 'in_progress'], $this->findingsOf($inspection)->pluck('status')->all());

        $audit = DB::table('audit_logs')->where('entity_id', $inspection->id)->first();
        $this->assertSame($this->operationalDepartmentId(), json_decode($audit->before_values, true)['department_id']);
        $this->assertSame($maintenanceId, json_decode($audit->after_values, true)['department_id']);
    }

    public function test_closed_inspection_cannot_be_reviewed_again(): void
    {
        $inspection = $this->createInspection(
            'Jalan',
            $this->operationalDepartmentId(),
            ['yes', 'yes', 'yes'],
            ['status' => 'closed']
        );
        $admin = $this->userByUsername('admin');

        $this->actingAs($admin)
            ->get(route('daily-inspections.show', $inspection))
            ->assertDontSee('Review inspeksi');

        $this->actingAs($admin)
            ->patch(route('daily-inspections.review.update', $inspection), [
                'department_id' => $this->operationalDepartmentId(),
                'review_notes' => self::REVIEW_NOTES,
            ])
            ->assertSessionHas('error', 'Inspeksi yang sudah selesai tidak dapat direview lagi.');

        $this->assertDatabaseCount('audit_logs', 0);
    }
}
