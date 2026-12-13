<?php

namespace Tests\Feature;

use App\Models\AturanKonversiPoin;
use App\Models\Reward;
use App\Models\SapMonthlySummary;
use App\Models\User;
use App\Services\SapConversionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class RewardNonHseControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_can_create_read_update_and_delete_reward_and_conversion_rule(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $reward = $this->createReward();
        $rule = $reward->aturanKonversi()->firstOrFail();

        $this->assertDatabaseHas('aturan_konversi_poin', [
            'id' => $rule->id, 'reward_id' => $reward->id, 'kategori' => 'NON_HSE',
            'nama_reward' => 'Sepeda', 'ambang_poin' => 10, 'aktif' => true,
        ]);
        $this->getJson(route('sap.aturan-konversi.reward.index'))->assertOk()->assertJsonPath('data.0.id', $reward->id);
        $this->getJson(route('sap.aturan-konversi.reward.show', $reward))->assertOk()->assertJsonPath('data.id', $reward->id);

        $this->putJson(route('sap.aturan-konversi.reward.update', $reward), [
            'name' => 'Sepeda Lipat', 'required_points' => 15,
        ])->assertOk()->assertJsonPath('data.required_points', 15);
        $this->assertDatabaseHas('rewards', ['id' => $reward->id, 'name' => 'Sepeda Lipat', 'required_points' => 15]);
        $this->assertDatabaseHas('aturan_konversi_poin', [
            'id' => $rule->id, 'reward_id' => $reward->id, 'nama_reward' => 'Sepeda Lipat', 'ambang_poin' => 15,
        ]);

        $deleteUrl = route('sap.aturan-konversi.reward.destroy', $reward);
        $this->deleteJson($deleteUrl)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->assertModelExists($reward);
        $this->assertModelExists($rule);

        $this->deleteJson($deleteUrl, ['confirmed' => true])->assertNoContent();
        $this->assertModelMissing($reward);
        $this->assertModelMissing($rule);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reward', 'entity_id' => $reward->id, 'actor_id' => $admin->id, 'action' => 'reward.deleted',
        ]);
    }

    public function test_updating_legacy_reward_does_not_claim_an_unlinked_rule_with_the_same_name(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $reward = Reward::query()->create(['name' => 'Sepeda', 'required_points' => 10, 'is_active' => false]);
        $legacyRule = AturanKonversiPoin::factory()->nonHseReward()->create();

        $this->putJson(route('sap.aturan-konversi.reward.update', $reward), [
            'name' => 'Sepeda', 'required_points' => 15,
        ])->assertOk();

        $this->assertDatabaseHas('aturan_konversi_poin', ['id' => $legacyRule->id, 'reward_id' => null, 'ambang_poin' => 10]);
        $this->assertDatabaseHas('aturan_konversi_poin', ['reward_id' => $reward->id, 'ambang_poin' => 15, 'aktif' => false]);
    }

    #[TestWith(['required_points', null])]
    #[TestWith(['required_points', -5])]
    #[TestWith(['required_points', 'abc'])]
    #[TestWith(['required_points', 1.5])]
    #[TestWith(['required_points', true])]
    #[TestWith(['required_points', 2147483648])]
    #[TestWith(['name', '   '])]
    #[TestWith(['name', 42])]
    public function test_invalid_reward_input_keeps_both_tables_empty(string $field, mixed $value): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $payload = ['name' => 'Sepeda', 'required_points' => 10];
        $payload[$field] = $value;

        $this->postJson(route('sap.aturan-konversi.reward.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseEmpty('rewards');
        $this->assertDatabaseEmpty('aturan_konversi_poin');
    }

    #[TestWith(['reward_redemptions'])]
    #[TestWith(['history_sap'])]
    #[TestWith(['konversi_poin_sap'])]
    public function test_reward_deletion_returns_conflict_and_preserves_references(string $referenceTable): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $reward = $this->createReward();
        $rule = $reward->aturanKonversi()->firstOrFail();

        $reference = match ($referenceTable) {
            'reward_redemptions' => [
                'id' => DB::table('reward_redemptions')->insertGetId([
                    'user_id' => $admin->id, 'reward_id' => $reward->id, 'points_spent' => 10,
                ]),
                'reward_id' => $reward->id,
            ],
            'history_sap' => [
                'id' => $this->summary($admin, 10, $reward->id)->id,
                'eligible_reward_id' => $reward->id,
            ],
            'konversi_poin_sap' => [
                'id' => app(SapConversionService::class)->convert($this->summary($admin, 10))->sole()->id,
                'aturan_konversi_id' => $rule->id,
            ],
        };

        $this->deleteJson(route('sap.aturan-konversi.reward.destroy', $reward), ['confirmed' => true])->assertConflict();

        $this->assertModelExists($reward);
        $this->assertModelExists($rule);
        $this->assertDatabaseHas($referenceTable, $reference);
    }

    #[Group('TC22-15')]
    public function test_pbi24_reads_reward_threshold_updated_via_admin_endpoint(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $employee = User::factory()->create(['role' => 'employee']);
        $reward = $this->createReward();
        $this->putJson(route('sap.aturan-konversi.reward.update', $reward), [
            'name' => 'Sepeda Lipat', 'required_points' => 15,
        ])->assertOk();
        $summary = $this->summary($employee, 14);
        $conversionService = app(SapConversionService::class);

        $this->assertCount(0, $conversionService->convert($summary));
        $summary->update(['total_points' => 15]);
        $conversion = $conversionService->convert($summary)->sole();

        $this->assertSame('Sepeda Lipat', $conversion->keterangan);
        $this->assertSame(15, $conversion->ambang_saat_konversi);
        $this->assertSame($reward->id, $conversion->aturanKonversi->reward_id);
        $this->assertTrue($summary->fresh()->reward_eligible);
    }

    #[Group('TC22-16')]
    public function test_audit_failure_rolls_back_reward_and_conversion_rule(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'insert into `audit_logs`')) {
                throw new RuntimeException('Simulasi kegagalan penyimpanan audit.');
            }
        });

        $this->postJson(route('sap.aturan-konversi.reward.store'), ['name' => 'Sepeda', 'required_points' => 10])
            ->assertServerError();

        $this->assertDatabaseEmpty('rewards');
        $this->assertDatabaseEmpty('aturan_konversi_poin');
    }

    #[Group('TC22-12')]
    public function test_admin_cannot_update_or_delete_missing_reward(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->putJson(route('sap.aturan-konversi.reward.update', 999999), ['name' => 'Sepeda', 'required_points' => 10])
            ->assertNotFound();
        $this->deleteJson(route('sap.aturan-konversi.reward.destroy', 999999), ['confirmed' => true])->assertNotFound();
    }

    private function createReward(): Reward
    {
        $rewardId = $this->postJson(route('sap.aturan-konversi.reward.store'), [
            'name' => '  Sepeda  ', 'required_points' => '10',
        ])->assertCreated()->assertJsonPath('data.name', 'Sepeda')
            ->assertJsonPath('data.required_points', 10)->json('data.id');

        return Reward::query()->findOrFail($rewardId);
    }

    private function summary(User $user, int $points, ?int $rewardId = null): SapMonthlySummary
    {
        return SapMonthlySummary::query()->create([
            'user_id' => $user->id,
            'department_id' => $user->department_id,
            'period' => '2026-12-01',
            'is_hse_snapshot' => false,
            'total_points' => $points,
            'eligible_reward_id' => $rewardId,
            'calculated_at' => now(),
        ]);
    }
}
