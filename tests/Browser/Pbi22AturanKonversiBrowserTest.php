<?php

namespace Tests\Browser;

use App\Models\AturanKonversiPoin;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\DuskTestCase;

class Pbi22AturanKonversiBrowserTest extends DuskTestCase
{
    private ?User $admin = null;

    /** @var list<int> */
    private array $rewardIds = [];

    /** @var list<int> */
    private array $targetIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! app()->environment('testing')
            || config('database.default') !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'safetrack_dusk'
            || filled(config('database.connections.mysql.url'))) {
            throw new RuntimeException('Suite PBI-22 memerlukan database testing safetrack_dusk.');
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->admin === null && $this->rewardIds === [] && $this->targetIds === []) {
                return;
            }

            $rewardIds = $this->rewardIds;
            $targetIds = $this->targetIds;

            if ($this->admin !== null) {
                $audits = DB::table('audit_logs')->where('actor_id', $this->admin->id);
                $rewardIds = [...$rewardIds, ...(clone $audits)->where('action', 'reward.created')->pluck('entity_id')->all()];
                $targetIds = [...$targetIds, ...(clone $audits)->where('action', 'target_hse.created')->pluck('entity_id')->all()];

                $audits->delete();
                DB::table('user_sessions')->where('user_id', $this->admin->id)->delete();
            }

            AturanKonversiPoin::query()->whereIn('reward_id', $rewardIds)->delete();
            AturanKonversiPoin::query()->whereKey($targetIds)->delete();
            Reward::query()->whereKey($rewardIds)->delete();

            if ($this->admin !== null) {
                $registryId = $this->admin->employee_registry_id;
                $this->admin->forceDelete();
                DB::table('nik')->where('id', $registryId)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Group('TC22-01')]
    public function test_tc22_01_admin_opens_menu_and_sees_both_rule_lists(): void
    {
        $reward = $this->reward();
        $target = $this->target();

        $this->browse(function (Browser $browser) use ($reward, $target): void {
            $browser->loginAs($this->admin())->visitRoute('sap.index')
                ->waitFor('@aturan-konversi-menu')->tap($this->pauseForObservation(...))
                ->click('@aturan-konversi-menu')
                ->waitForTextIn('@reward-row-'.$reward->id, 'Sepeda')
                ->waitForTextIn('@target-hse-row-'.$target->id, '10 poin');

            $this->recordResult($browser, 'lists');
        });
    }

    #[Group('TC22-02')]
    public function test_tc22_02_admin_adds_reward_at_ten_points(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openPage($browser)->click('@reward-add')->waitFor('@rule-editor')
                ->tap($this->pauseForObservation(...))
                ->type('@rule-name', 'Sepeda')->type('@rule-threshold', '10')
                ->tap($this->pauseForObservation(...))
                ->click('@rule-save')
                ->waitForTextIn('@aturan-konversi-success', 'Reward Non-HSE berhasil ditambahkan.')
                ->waitForTextIn('@reward-table', 'Sepeda');

            $reward = Reward::query()->where('name', 'Sepeda')->sole();
            $browser->assertSeeIn('@reward-row-'.$reward->id, '10 poin');
            $this->assertSame(10, $reward->aturanKonversi()->sole()->ambang_poin);
            $this->recordResult($browser, 'saved');
        });
    }

    #[Group('TC22-03')]
    public function test_tc22_03_admin_sets_hse_threshold_at_ten_points(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openPage($browser)->click('@target-hse-add')->waitFor('@rule-editor')
                ->tap($this->pauseForObservation(...))
                ->assertMissing('@rule-name')->type('@rule-threshold', '10')
                ->tap($this->pauseForObservation(...))
                ->click('@rule-save')
                ->waitForTextIn('@aturan-konversi-success', 'Target HSE berhasil ditambahkan.')
                ->waitForTextIn('@target-hse-table', '10 poin');

            $this->assertDatabaseHas('aturan_konversi_poin', ['kategori' => 'HSE', 'ambang_poin' => 10]);
            $this->recordResult($browser, 'saved');
        });
    }

    #[Group('TC22-04')]
    public function test_tc22_04_admin_updates_reward_threshold_to_fifteen(): void
    {
        $reward = $this->reward();

        $this->browse(function (Browser $browser) use ($reward): void {
            $row = '@reward-row-'.$reward->id;
            $this->openPage($browser)->waitFor($row)->click($row.' @reward-edit')
                ->waitFor('@rule-editor')->assertInputValue('@rule-threshold', '10')
                ->tap($this->pauseForObservation(...))
                ->type('@rule-threshold', '15')->tap($this->pauseForObservation(...))
                ->click('@rule-save')
                ->waitForTextIn($row, '15 poin');

            $this->assertSame(15, $reward->fresh()->required_points);
            $this->assertSame(15, $reward->aturanKonversi()->sole()->ambang_poin);
            $this->recordResult($browser, 'updated');
        });
    }

    #[Group('TC22-05')]
    public function test_tc22_05_admin_updates_hse_threshold_to_twenty(): void
    {
        $target = $this->target();

        $this->browse(function (Browser $browser) use ($target): void {
            $row = '@target-hse-row-'.$target->id;
            $this->openPage($browser)->waitFor($row)->click($row.' @target-hse-edit')
                ->waitFor('@rule-editor')->assertInputValue('@rule-threshold', '10')
                ->tap($this->pauseForObservation(...))
                ->type('@rule-threshold', '20')->tap($this->pauseForObservation(...))
                ->click('@rule-save')
                ->waitForTextIn($row, '20 poin');

            $this->assertSame(20, $target->fresh()->ambang_poin);
            $this->recordResult($browser, 'updated');
        });
    }

    #[Group('TC22-06')]
    #[TestWith(['reward'])]
    #[TestWith(['target-hse'])]
    public function test_tc22_06_confirming_deletion_removes_rule_and_refreshes_list(string $type): void
    {
        $rule = $this->rule($type);

        $this->browse(function (Browser $browser) use ($type, $rule): void {
            $row = '@'.$type.'-row-'.$rule->id;
            $this->openPage($browser)->waitFor($row)->click($row.' @'.$type.'-delete')
                ->waitFor('@rule-delete-dialog')->tap($this->pauseForObservation(...))
                ->click('@rule-delete-confirm')
                ->waitForTextIn('@aturan-konversi-success', 'berhasil dihapus.')
                ->waitForTextIn('@'.$type.'-list-status', 'Belum ada aturan tersimpan.')
                ->assertNotPresent($row);

            $this->assertModelMissing($rule);
            $this->recordResult($browser, 'deleted');
        });
    }

    #[Group('TC22-07')]
    #[TestWith(['reward'])]
    #[TestWith(['target-hse'])]
    public function test_tc22_07_canceling_deletion_preserves_rule_after_reload(string $type): void
    {
        $rule = $this->rule($type);

        $this->browse(function (Browser $browser) use ($type, $rule): void {
            $row = '@'.$type.'-row-'.$rule->id;
            $this->openPage($browser)->waitFor($row)->click($row.' @'.$type.'-delete')
                ->waitFor('@rule-delete-dialog')->tap($this->pauseForObservation(...))
                ->click('@rule-delete-cancel')
                ->waitUntilMissing('@rule-delete-dialog')->refresh()->waitForTextIn($row, '10 poin');

            $this->assertModelExists($rule);
            $this->recordResult($browser, 'preserved');
        });
    }

    #[Group('TC22-08')]
    public function test_tc22_08_missing_reward_threshold_shows_validation_message(): void
    {
        $this->assertRewardRejected('Sepeda', '', '@rule-threshold-error', 'Ambang poin reward wajib diisi.');
    }

    #[Group('TC22-09')]
    #[TestWith(['-5', 'Ambang poin reward harus antara 0 dan 2147483647 poin.'])]
    #[TestWith(['abc', 'Ambang poin reward harus berupa bilangan bulat.'])]
    public function test_tc22_09_server_rejects_invalid_reward_threshold(string $threshold, string $message): void
    {
        $this->assertRewardRejected('Sepeda', $threshold, '@rule-threshold-error', $message);
    }

    #[Group('TC22-10')]
    public function test_tc22_10_missing_reward_name_shows_validation_message(): void
    {
        $this->assertRewardRejected('', '10', '@rule-name-error', 'Nama reward wajib diisi.');
    }

    #[Group('TC22-11')]
    public function test_tc22_11_missing_hse_threshold_shows_validation_message(): void
    {
        $previousCount = AturanKonversiPoin::query()->count();

        $this->browse(function (Browser $browser) use ($previousCount): void {
            $this->openPage($browser)->click('@target-hse-add')->waitFor('@rule-editor')
                ->tap($this->pauseForObservation(...))->click('@rule-save')
                ->waitForTextIn('@rule-threshold-error', 'Ambang target HSE wajib diisi.');

            $this->assertDatabaseCount('aturan_konversi_poin', $previousCount);
            $this->recordResult($browser, 'validation');
        });
    }

    #[Group('TC22-17')]
    #[TestWith(['reward', false])]
    #[TestWith(['reward', true])]
    #[TestWith(['target-hse', false])]
    #[TestWith(['target-hse', true])]
    public function test_tc22_17_canceling_editor_preserves_saved_data(string $type, bool $editing): void
    {
        $rule = $editing ? $this->rule($type) : null;
        $table = $type === 'reward' ? 'rewards' : 'aturan_konversi_poin';
        $previousCount = DB::table($table)->count();

        $this->browse(function (Browser $browser) use ($type, $rule, $table, $previousCount): void {
            $this->openPage($browser);
            if ($rule !== null) {
                $row = '@'.$type.'-row-'.$rule->id;
                $browser->waitFor($row)->click($row.' @'.$type.'-edit');
            } else {
                $browser->click('@'.$type.'-add');
            }

            $browser->waitFor('@rule-editor')->tap($this->pauseForObservation(...));
            if ($type === 'reward') {
                $browser->type('@rule-name', 'Perubahan dibatalkan');
            }
            $browser->type('@rule-threshold', '20')->tap($this->pauseForObservation(...))
                ->click('@rule-cancel')
                ->waitUntilMissing('@rule-editor')->refresh()->waitFor('@'.$type.'-table');

            $this->assertDatabaseCount($table, $previousCount);
            if ($rule !== null) {
                $browser->waitForTextIn($row, '10 poin')->assertDontSeeIn($row, 'Perubahan dibatalkan');
                $this->assertSame(10, $rule->fresh()->getAttribute($type === 'reward' ? 'required_points' : 'ambang_poin'));
            } else {
                $browser->waitForTextIn('@'.$type.'-list-status', 'Belum ada aturan tersimpan.');
            }
            $this->recordResult($browser, 'canceled');
        });
    }

    private function assertRewardRejected(string $name, string $threshold, string $field, string $message): void
    {
        $previousCount = Reward::query()->count();

        $this->browse(function (Browser $browser) use ($name, $threshold, $field, $message, $previousCount): void {
            $this->openPage($browser)->click('@reward-add')->waitFor('@rule-editor')
                ->tap($this->pauseForObservation(...))
                ->type('@rule-name', $name)->type('@rule-threshold', $threshold)
                ->tap($this->pauseForObservation(...))
                ->click('@rule-save')->waitForTextIn($field, $message);

            $this->assertDatabaseCount('rewards', $previousCount);
            $this->recordResult($browser, 'validation');
        });
    }

    private function openPage(Browser $browser): Browser
    {
        return $browser->loginAs($this->admin())->visitRoute('sap.aturan-konversi.index')
            ->waitFor('@aturan-konversi-page')
            ->waitUntilEnabled('@reward-add')
            ->waitUntilEnabled('@target-hse-add')
            ->tap($this->pauseForObservation(...));
    }

    private function recordResult(Browser $browser, string $step): void
    {
        $this->evidence($browser, $step);
        $this->pauseForObservation($browser);
    }

    private function pauseForObservation(Browser $browser): void
    {
        $milliseconds = (int) env('DUSK_PBI22_STEP_MS', 0);
        $browser->pauseIf($milliseconds > 0, $milliseconds);
    }

    private function admin(): User
    {
        return $this->admin ??= User::factory()->create(['role' => 'admin']);
    }

    private function rule(string $type): Reward|AturanKonversiPoin
    {
        return $type === 'reward' ? $this->reward() : $this->target();
    }

    private function reward(): Reward
    {
        $reward = Reward::query()->create(['name' => 'Sepeda', 'required_points' => 10]);
        $this->rewardIds[] = $reward->id;

        return $reward;
    }

    private function target(): AturanKonversiPoin
    {
        $target = AturanKonversiPoin::factory()->hseTarget()->create();
        $this->targetIds[] = $target->id;

        return $target;
    }
}
