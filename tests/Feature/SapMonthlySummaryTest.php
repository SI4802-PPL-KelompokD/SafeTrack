<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\SapMonthlySummary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SapMonthlySummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_casts_attributes_to_expected_scalar_and_date_types(): void
    {
        $department = Department::create([
            'code' => 'OPS',
            'name' => 'Operasional',
            'is_hse' => false,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'department_id' => $department->id,
            'role' => 'employee',
            'is_active' => true,
        ]);

        $created = SapMonthlySummary::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'period' => '2026-12-01',
            'is_hse_snapshot' => 0,
            'hazard_count' => '4',
            'inspection_count' => '3',
            'resolution_count' => '2',
            'safety_talk_count' => '1',
            'total_points' => '10',
            'target_met' => 1,
            'reward_eligible' => 1,
            'calculated_at' => '2026-12-15 09:30:00',
        ]);

        $summary = SapMonthlySummary::findOrFail($created->id);

        $this->assertInstanceOf(Carbon::class, $summary->period);
        $this->assertSame('2026-12-01', $summary->period->toDateString());

        $this->assertInstanceOf(Carbon::class, $summary->calculated_at);
        $this->assertSame('2026-12-15 09:30:00', $summary->calculated_at->format('Y-m-d H:i:s'));

        $this->assertSame(4, $summary->hazard_count);
        $this->assertSame(3, $summary->inspection_count);
        $this->assertSame(2, $summary->resolution_count);
        $this->assertSame(1, $summary->safety_talk_count);
        $this->assertSame(10, $summary->total_points);

        $this->assertFalse($summary->is_hse_snapshot);
        $this->assertTrue($summary->target_met);
        $this->assertTrue($summary->reward_eligible);
    }

    public function test_contribution_count_sums_hazard_inspection_and_safety_talk_only(): void
    {
        $summary = new SapMonthlySummary([
            'hazard_count' => '4',
            'inspection_count' => '3',
            'resolution_count' => '5',
            'safety_talk_count' => '2',
            'total_points' => '20',
        ]);

        $this->assertSame(9, $summary->contribution_count);
    }
}
