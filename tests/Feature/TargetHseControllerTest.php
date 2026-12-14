<?php

namespace Tests\Feature;

use App\Models\AturanKonversiPoin;
use App\Models\Department;
use App\Models\SapMonthlySummary;
use App\Models\User;
use App\Services\SapConversionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class TargetHseControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_create_read_update_and_delete_hse_threshold(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $nonHseRule = AturanKonversiPoin::factory()->nonHseReward()->create();

        $targetId = $this->postJson(route('sap.aturan-konversi.target-hse.store'), [
            'ambang_poin' => '10', 'kategori' => 'NON_HSE', 'nama_reward' => 'Sepeda',
        ])->assertCreated()->assertJsonPath('data.kategori', 'HSE')
            ->assertJsonPath('data.ambang_poin', 10)->json('data.id');

        $this->getJson(route('sap.aturan-konversi.target-hse.index'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $targetId);
        $this->getJson(route('sap.aturan-konversi.target-hse.show', $targetId))
            ->assertOk()->assertJsonPath('data.id', $targetId);
        $this->putJson(route('sap.aturan-konversi.target-hse.update', $targetId), ['ambang_poin' => 20])
            ->assertOk()->assertJsonPath('data.ambang_poin', 20);
        $this->assertDatabaseHas('aturan_konversi_poin', [
            'id' => $targetId, 'kategori' => 'HSE', 'ambang_poin' => 20, 'nama_reward' => null, 'reward_id' => null,
        ]);

        $deleteUrl = route('sap.aturan-konversi.target-hse.destroy', $targetId);
        $this->deleteJson($deleteUrl, ['confirmed' => false])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->assertDatabaseHas('aturan_konversi_poin', ['id' => $targetId, 'ambang_poin' => 20]);

        $this->deleteJson($deleteUrl, ['confirmed' => true])->assertNoContent();
        $this->assertDatabaseMissing('aturan_konversi_poin', ['id' => $targetId]);
        $this->assertModelExists($nonHseRule);
    }

    #[TestWith([null])]
    #[TestWith([-5])]
    #[TestWith(['abc'])]
    public function test_admin_cannot_save_invalid_hse_threshold(mixed $threshold): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson(route('sap.aturan-konversi.target-hse.store'), ['ambang_poin' => $threshold])
            ->assertUnprocessable()->assertJsonValidationErrors('ambang_poin');

        $this->assertDatabaseEmpty('aturan_konversi_poin');
    }

    #[Group('TC22-12')]
    public function test_admin_cannot_update_or_delete_missing_or_non_hse_rule_at_hse_endpoint(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $rewardRule = AturanKonversiPoin::factory()->nonHseReward()->create();

        foreach ([$rewardRule->id, 999999] as $id) {
            $this->putJson(route('sap.aturan-konversi.target-hse.update', $id), ['ambang_poin' => 20])->assertNotFound();
            $this->deleteJson(route('sap.aturan-konversi.target-hse.destroy', $id), ['confirmed' => true])->assertNotFound();
        }

        $this->assertDatabaseHas('aturan_konversi_poin', ['id' => $rewardRule->id, 'kategori' => 'NON_HSE', 'ambang_poin' => 10]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[Group('TC22-13')]
    public function test_employees_cannot_read_or_modify_conversion_rules(bool $isHse): void
    {
        $department = Department::query()->create(['code' => 'PBI22', 'name' => 'Departemen uji', 'is_hse' => $isHse]);
        $employee = User::factory()->create(['role' => 'employee', 'department_id' => $department->id]);
        $this->actingAs($employee);

        $this->getJson(route('sap.aturan-konversi.target-hse.index'))->assertForbidden();
        $this->getJson(route('sap.aturan-konversi.reward.index'))->assertForbidden();
        $this->postJson(route('sap.aturan-konversi.target-hse.store'), ['ambang_poin' => 10])->assertForbidden();
        $this->postJson(route('sap.aturan-konversi.reward.store'), ['name' => 'Sepeda', 'required_points' => 10])->assertForbidden();

        $this->assertDatabaseEmpty('aturan_konversi_poin');
        $this->assertDatabaseEmpty('rewards');
    }

    #[Group('TC22-14')]
    public function test_guests_are_redirected_to_login_for_rule_management(): void
    {
        $this->get(route('sap.aturan-konversi.target-hse.index'))->assertRedirectToRoute('login');
        $this->post(route('sap.aturan-konversi.reward.store'), ['name' => 'Sepeda', 'required_points' => 10])
            ->assertRedirectToRoute('login');

        $this->assertDatabaseEmpty('aturan_konversi_poin');
        $this->assertDatabaseEmpty('rewards');
    }

    #[Group('TC22-15')]
    public function test_pbi24_reads_hse_threshold_and_its_conversion_prevents_deletion(): void
    {
        $department = Department::query()->create(['code' => 'PBI22', 'name' => 'HSE uji', 'is_hse' => true]);
        $employee = User::factory()->create(['role' => 'employee', 'department_id' => $department->id]);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $targetId = $this->postJson(route('sap.aturan-konversi.target-hse.store'), ['ambang_poin' => 10])
            ->assertCreated()->json('data.id');
        $summary = SapMonthlySummary::query()->create([
            'user_id' => $employee->id,
            'department_id' => $department->id,
            'period' => '2026-12-01',
            'is_hse_snapshot' => true,
            'total_points' => 10,
            'calculated_at' => now(),
        ]);

        $conversion = app(SapConversionService::class)->convert($summary)->sole();

        $this->assertSame($targetId, $conversion->aturan_konversi_id);
        $this->assertSame(10, $conversion->ambang_saat_konversi);
        $this->assertTrue($summary->fresh()->target_met);

        $this->deleteJson(route('sap.aturan-konversi.target-hse.destroy', $targetId), ['confirmed' => true])
            ->assertConflict();
        $this->assertDatabaseHas('aturan_konversi_poin', ['id' => $targetId]);
        $this->assertModelExists($conversion);
    }

    #[Group('TC22-16')]
    public function test_audit_failure_rolls_back_hse_threshold_update(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $target = AturanKonversiPoin::factory()->hseTarget()->create();
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'insert into `audit_logs`')) {
                throw new RuntimeException('Simulasi kegagalan penyimpanan audit.');
            }
        });

        $this->patchJson(route('sap.aturan-konversi.target-hse.update', $target), ['ambang_poin' => 20])
            ->assertServerError();

        $this->assertDatabaseHas('aturan_konversi_poin', ['id' => $target->id, 'ambang_poin' => 10]);
    }
}
