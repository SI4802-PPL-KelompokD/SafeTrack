<?php

namespace Tests\Feature;

use App\Models\DailyInspection;
use App\Models\Shift;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInspectionFixtures;
use Tests\TestCase;

class DailyInspectionReadTest extends TestCase
{
    use BuildsInspectionFixtures;
    use RefreshDatabase;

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

    private function inspection(): DailyInspection
    {
        return $this->createInspection(
            'PIT/Front Loading',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no']
        );
    }

    // DETAIL INSPEKSI

    public function test_admin_can_view_inspection_detail(): void
    {
        $inspection = $this->inspection();

        $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.show', $inspection))
            ->assertOk()
            ->assertSee('PIT/Front Loading')
            ->assertSee('Jalur evakuasi di area front loading tertutup tumpukan material.');
    }

    public function test_inspector_can_view_own_inspection_detail(): void
    {
        $inspection = $this->inspection();

        $this->actingAs($this->userByUsername('hse'))
            ->get(route('daily-inspections.show', $inspection))
            ->assertOk()
            ->assertSee('PIT/Front Loading');
    }

    public function test_employee_can_view_own_inspection_detail(): void
    {
        $inspection = $this->inspection();

        $inspection->update([
            'inspector_id' => $this->userByUsername('karyawan')->id,
        ]);

        $this->actingAs($this->userByUsername('karyawan'))
            ->get(route('daily-inspections.show', $inspection))
            ->assertOk()
            ->assertSee('PIT/Front Loading');
    }

    public function test_user_cannot_view_another_users_inspection_detail(): void
    {
        $inspection = $this->inspection();

        $this->actingAs($this->userByUsername('karyawan'))
            ->get(route('daily-inspections.show', $inspection))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login_when_opening_detail(): void
    {
        $inspection = $this->inspection();

        $this->get(route('daily-inspections.show', $inspection))
            ->assertRedirect(route('login'));
    }

    public function test_nonexistent_inspection_detail_returns_404(): void
    {
        $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.show', 999999))
            ->assertNotFound();
    }

    // FILTER INSPEKSI

    public function test_admin_can_filter_inspections_by_work_area_and_status(): void
    {
        $departmentId = $this->operationalDepartmentId();

        $pitInspection = $this->createInspection(
            'PIT/Front Loading',
            $departmentId,
            ['yes', 'no', 'no'],
            ['status' => 'submitted']
        );

        $this->createInspection(
            'Jalan',
            $departmentId,
            ['yes', 'yes', 'yes'],
            ['status' => 'closed']
        );

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'work_area_id' => $pitInspection->work_area_id,
                'status' => 'submitted',
            ]))
            ->assertOk();

        $this->assertSame(
            [$pitInspection->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_admin_can_filter_inspections_by_date_range(): void
    {
        $first = $this->inspection();
        $second = $this->inspection();
        $third = $this->inspection();

        $first->update(['inspection_date' => '2026-12-01']);
        $second->update(['inspection_date' => '2026-12-05']);
        $third->update(['inspection_date' => '2026-12-10']);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'date_from' => '2026-12-05',
                'date_to' => '2026-12-10',
            ]))
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$second->id, $third->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_admin_can_filter_inspections_by_shift(): void
    {
        $morning = $this->inspection();

        $otherShift = Shift::create([
            'code' => 'MALAM',
            'name' => 'Shift Malam',
            'starts_at' => '19:00:00',
            'ends_at' => '07:00:00',
            'is_active' => true,
        ]);

        $other = $this->inspection();
        $other->update(['shift_id' => $otherShift->id]);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'shift_id' => $morning->shift_id,
            ]))
            ->assertOk();

        $this->assertSame(
            [$morning->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_admin_can_apply_combined_inspection_filters(): void
    {
        $target = $this->createInspection(
            'PIT/Front Loading',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no'],
            ['status' => 'submitted']
        );

        $target->update([
            'inspection_date' => '2026-12-10',
        ]);

        // Tidak cocok karena status berbeda.
        $differentStatus = $this->createInspection(
            'PIT/Front Loading',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no'],
            ['status' => 'closed']
        );

        $differentStatus->update([
            'inspection_date' => '2026-12-10',
        ]);

        // Tidak cocok karena area berbeda.
        $differentArea = $this->createInspection(
            'Jalan',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no'],
            ['status' => 'submitted']
        );

        $differentArea->update([
            'inspection_date' => '2026-12-10',
        ]);

        // Tidak cocok karena tanggal di luar rentang.
        $differentDate = $this->createInspection(
            'PIT/Front Loading',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no'],
            ['status' => 'submitted']
        );

        $differentDate->update([
            'inspection_date' => '2026-12-01',
        ]);

        // Tidak cocok karena shift berbeda.
        $otherShift = Shift::create([
            'code' => 'MALAM',
            'name' => 'Shift Malam',
            'starts_at' => '19:00:00',
            'ends_at' => '07:00:00',
            'is_active' => true,
        ]);

        $differentShift = $this->createInspection(
            'PIT/Front Loading',
            $this->operationalDepartmentId(),
            ['yes', 'no', 'no'],
            ['status' => 'submitted']
        );

        $differentShift->update([
            'inspection_date' => '2026-12-10',
            'shift_id' => $otherShift->id,
        ]);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'work_area_id' => $target->work_area_id,
                'shift_id' => $target->shift_id,
                'status' => 'submitted',
                'date_from' => '2026-12-05',
                'date_to' => '2026-12-10',
            ]))
            ->assertOk();

        $this->assertSame(
            [$target->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_admin_can_filter_inspections_using_only_start_date(): void
    {
        $before = $this->inspection();
        $before->update(['inspection_date' => '2026-12-01']);

        $onDate = $this->inspection();
        $onDate->update(['inspection_date' => '2026-12-05']);

        $after = $this->inspection();
        $after->update(['inspection_date' => '2026-12-10']);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'date_from' => '2026-12-05',
            ]))
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$onDate->id, $after->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_admin_can_filter_inspections_using_only_end_date(): void
    {
        $before = $this->inspection();
        $before->update(['inspection_date' => '2026-12-01']);

        $onDate = $this->inspection();
        $onDate->update(['inspection_date' => '2026-12-05']);

        $after = $this->inspection();
        $after->update(['inspection_date' => '2026-12-10']);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'date_to' => '2026-12-05',
            ]))
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$before->id, $onDate->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    // RINGKASAN DAN DAFTAR INSPEKSI

    public function test_summary_cards_are_not_affected_by_filters(): void
    {
        $departmentId = $this->operationalDepartmentId();

        $this->createInspection(
            'PIT/Front Loading',
            $departmentId,
            ['yes', 'no', 'no'],
            ['status' => 'submitted']
        );

        $this->createInspection(
            'Jalan',
            $departmentId,
            ['yes', 'yes', 'yes'],
            ['status' => 'reviewed']
        );

        $this->createInspection(
            'Jalan',
            $departmentId,
            ['yes', 'yes', 'yes'],
            ['status' => 'closed']
        );

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'status' => 'submitted',
            ]))
            ->assertOk();

        $this->assertSame([
            'total' => 3,
            'submitted' => 1,
            'reviewed' => 1,
            'closed' => 1,
        ], $response->viewData('summary'));

        $response->assertSee('id="summary-cards"', false)
            ->assertSee('Total inspeksi')
            ->assertSee('Menunggu review')
            ->assertSee('Direview')
            ->assertSee('Selesai')
            ->assertSee('1 inspeksi');
    }

    public function test_invalid_date_range_shows_error_and_unfiltered_list(): void
    {
        $first = $this->inspection();
        $second = $this->inspection();

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'date_from' => '2026-12-10',
                'date_to' => '2026-12-01',
            ]))
            ->assertOk()
            ->assertSee('Tanggal akhir tidak boleh lebih awal dari tanggal awal.');

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );

        $this->assertSame([], $response->viewData('filters'));
    }

    public function test_admin_can_view_empty_inspection_list(): void
    {
        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $inspections = $response->viewData('inspections');

        $this->assertSame(0, $inspections->total());
        $this->assertCount(0, $inspections->items());
    }

    public function test_filter_with_no_matching_data_shows_empty_result(): void
    {
        $this->inspection();

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'status' => 'closed',
            ]))
            ->assertOk();

        $inspections = $response->viewData('inspections');

        $this->assertSame(0, $inspections->total());
        $this->assertCount(0, $inspections->items());

        $response->assertSee('Data tidak ditemukan.');
    }

    public function test_admin_can_reset_inspection_filters(): void
    {
        $inspection = $this->inspection();

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index', [
                'status' => 'closed',
            ]))
            ->assertOk();

        $this->assertSame(
            0,
            $response->viewData('inspections')->total()
        );

        $resetResponse = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $this->assertSame(
            [$inspection->id],
            collect($resetResponse->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_inspection_list_is_paginated_to_ten_items(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->inspection();
        }

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $inspections = $response->viewData('inspections');

        $this->assertSame(10, $inspections->perPage());
        $this->assertSame(12, $inspections->total());
        $this->assertCount(10, $inspections->items());
    }

    public function test_inspection_list_is_ordered_by_latest_date_and_id(): void
    {
        $older = $this->inspection();
        $newer = $this->inspection();

        $older->update(['inspection_date' => '2026-12-01']);
        $newer->update(['inspection_date' => '2026-12-10']);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $ids = collect($response->viewData('inspections')->items())
            ->pluck('id')
            ->all();

        $this->assertSame(
            [$newer->id, $older->id],
            array_slice($ids, 0, 2)
        );
    }

    // HAK AKSES DAFTAR INSPEKSI

    public function test_employee_can_only_see_own_inspections(): void
    {
        $ownInspection = $this->inspection();

        $ownInspection->update([
            'inspector_id' => $this->userByUsername('karyawan')->id,
        ]);

        $this->inspection();

        $response = $this->actingAs($this->userByUsername('karyawan'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $this->assertSame(
            [$ownInspection->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_hse_employee_can_only_see_own_inspections(): void
    {
        $ownInspection = $this->inspection();

        $otherInspection = $this->inspection();

        $otherInspection->update([
            'inspector_id' => $this->userByUsername('karyawan')->id,
        ]);

        $response = $this->actingAs($this->userByUsername('hse'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $this->assertSame(
            [$ownInspection->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }

    public function test_admin_can_see_all_inspections(): void
    {
        $first = $this->inspection();

        $second = $this->inspection();

        $second->update([
            'inspector_id' => $this->userByUsername('karyawan')->id,
        ]);

        $response = $this->actingAs($this->userByUsername('admin'))
            ->get(route('daily-inspections.index'))
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            collect($response->viewData('inspections')->items())
                ->pluck('id')
                ->all()
        );
    }
}
