<?php

namespace Tests\Concerns;

use App\Models\HazardReport;
use App\Models\SafetyTalk;
use App\Models\SapCalculationLog;
use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\User;
use App\Services\SapActivityCollector;
use App\Services\SapCalculationService;
use Database\Seeders\DemoSeeder;
use Database\Seeders\Pbi23SapSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

trait BuildsSapFixtures
{
    private const DECEMBER = Pbi23SapSeeder::MONTH;

    private const NOVEMBER = '2026-11-01';

    private const OCTOBER = '2026-10-01';

    private const ORIGINAL_TIME = '2026-12-14 21:31:00';

    private const DISPLAY_TIME = '15/12/2026 04:31';

    private const SUCCESS = 'Rekap pencapaian SAP berhasil diperbarui. (8 karyawan diproses).';

    private const FAILURE = 'Rekap pencapaian SAP gagal diperbarui. Data tidak berubah, silakan coba lagi.';

    private const READ_ERROR = 'Sumber aktivitas ST-27 tidak dapat dibaca.';

    private const COUNTS = ['hazard_count', 'inspection_count', 'safety_talk_count', 'resolution_count', 'total_points'];

    private Pbi23SapSeeder $fixtures;

    private User $admin;

    private User $budi;

    private User $sari;

    private User $andi;

    private function prepareEmployees(): void
    {
        $this->seed(DemoSeeder::class);
        $this->fixtures = new Pbi23SapSeeder;
        $this->admin = User::where('username', 'admin')->sole();
        $this->budi = $this->fixtures->employee('budi', 'Budi Santoso');
        $this->sari = $this->fixtures->employee('sari', 'Sari Utami');
        $this->andi = $this->fixtures->employee('andi', 'Andi Pratama');
        User::factory()->count(3)->create();
    }

    private function fourActivities(): SapMonthlySummary
    {
        Model::withoutEvents(fn () => $this->fixtures->fourSources($this->budi, $this->admin));

        return $this->calculate($this->budi);
    }

    private function calculate(User $user, string $month = self::DECEMBER): SapMonthlySummary
    {
        return app(SapCalculationService::class)->calculateForUser($user, $month);
    }

    private function summary(User $user, string $month = self::DECEMBER): SapMonthlySummary
    {
        return SapMonthlySummary::where('user_id', $user->id)->where('period', $month)->sole();
    }

    private function assertFourSources(): void
    {
        $this->assertSame([1, 1, 1, 1, 4], array_values($this->summary($this->budi)->only(self::COUNTS)));
        $this->assertDatabaseCount('history_sap', 1);
        $this->assertDatabaseCount('pencapaian', 4);
        $this->assertEqualsCanonicalizing([
            'hazard_verified', 'inspection_reviewed', SafetyTalk::ACTIVITY_SAP, 'resolution_accepted',
        ], SapEntry::where('user_id', $this->budi->id)->where('period', self::DECEMBER)
            ->where('is_void', false)->where('points', 1)->pluck('activity')->all());
    }

    private function assertZero(User $employee): void
    {
        $this->assertSame([0, 0, 0, 0, 0], array_values($this->summary($employee)->only(self::COUNTS)));
    }

    private function missedInspection(): int
    {
        $summary = $this->fourActivities();
        Model::withoutEvents(fn () => $this->fixtures->inspection($this->budi, '2026-12-09'));
        $this->assertFourSources();

        return $summary->id;
    }

    private function draftTalk(): void
    {
        SafetyTalk::factory()->byUser($this->budi)->heldOn('2026-12-05')->create();
        $this->assertDatabaseHas('safety_talk', ['status' => 'draft', 'verified_at' => null]);
    }

    private function reviewSubmissions(): int
    {
        $report = $this->fixtures->report($this->sari, '2026-11-10 04:00:00');
        $review = ['reviewed_by' => $this->admin->id, 'reviewed_at' => '2026-12-01 01:00:00'];
        $first = $this->fixtures->submission($report, $this->budi, '2026-11-15 04:00:00');
        $second = $this->fixtures->submission($report, $this->budi, '2026-11-30 16:59:59');
        $first->update(['status' => 'rejected'] + $review);
        $second->update(['status' => 'accepted'] + $review);

        return $second->id;
    }

    private function assertNovemberResolution(int $sourceId): void
    {
        $this->assertSame(1, $this->summary($this->budi, self::NOVEMBER)->resolution_count);
        $entry = SapEntry::where('user_id', $this->budi->id)->sole();
        $this->assertSame('resolution_accepted', $entry->activity);
        $this->assertSame($sourceId, $entry->source_id);
        $this->assertSame(self::NOVEMBER, $entry->getRawOriginal('period'));
        $this->assertSame(1, $this->summary($this->budi, self::NOVEMBER)->total_points);
    }

    private function prepareRollback(): void
    {
        Model::withoutEvents(fn () => HazardReport::factory()->open()->count(91)->create([
            'reporter_id' => $this->budi->id, 'reported_at' => '2026-12-05 03:00:00',
            'verified_at' => '2026-12-05 04:00:00',
        ]));
        $this->calculate($this->budi)->update(['calculated_at' => self::ORIGINAL_TIME]);
        $this->assertSame(91, $this->summary($this->budi)->total_points);
        $this->assertDatabaseCount('pencapaian', 91);
        $this->calculate($this->sari)->update(['calculated_at' => self::ORIGINAL_TIME]);
        Model::withoutEvents(fn () => $this->fixtures->inspection($this->budi, '2026-12-09'));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $rows = [];
        foreach (['history_sap', 'pencapaian', 'konversi_poin_sap'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    private function failAutomaticCalculation(): HazardReport
    {
        $collector = $this->createStub(SapActivityCollector::class);
        $collector->method('collectForUser')->willThrowException(new RuntimeException(self::READ_ERROR));
        $this->app->instance(SapActivityCollector::class, $collector);

        return $this->fixtures->report($this->budi, '2026-12-10 05:00:00');
    }

    private function assertAutomaticFailure(HazardReport $report): void
    {
        $this->assertModelExists($report);
        $this->assertDatabaseHas('sap_log_perhitungan', [
            'user_id' => $this->budi->id, 'trigger_type' => 'auto_hazard', 'period' => self::DECEMBER,
            'status' => 'failed', 'error_message' => self::READ_ERROR,
        ]);
    }

    private function assertManualLog(string $status = 'success'): void
    {
        $log = SapCalculationLog::where('trigger_type', 'manual_refresh')->sole();
        $this->assertSame($status, $log->status);
        $this->assertSame($this->admin->id, $log->triggered_by);
        $this->assertSame(self::DECEMBER, $log->period->toDateString());
        if ($status === 'success') {
            $this->assertSame(8, $log->processed_count);
        } else {
            $this->assertStringContainsString('ST27 rollback', $log->error_message);
        }
    }
}
