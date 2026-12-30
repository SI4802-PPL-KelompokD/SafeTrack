<?php

namespace Tests\Concerns;

use App\Jobs\CalculateSapForUserJob;
use App\Models\HazardReport;
use App\Models\SafetyTalk;
use App\Models\SapCalculationLog;
use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\SapPointRule;
use App\Models\User;
use App\Services\SapActivityCollector;
use App\Services\SapCalculationService;
use Database\Seeders\DemoSeeder;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Database\Seeders\Pbi23SapSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

trait BuildsSapFixtures
{
    use SubmitsSapActivities;

    private const OIL_REPORT = [
        'title' => 'Tumpahan oli di area produksi',
        'location' => 'Area Produksi Line A',
        'description' => 'Tumpahan oli di dekat jalur pejalan kaki berisiko terpeleset.',
        'action' => 'Memasang rambu peringatan sementara.',
    ];

    private const CABLE_REPORT = [
        'title' => 'Kabel terkelupas di area produksi',
        'location' => 'Gedung A lantai 1',
        'description' => 'Kabel mesin press terkelupas dekat jalur pejalan kaki.',
        'action' => 'Memasang garis pembatas.',
    ];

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
        foreach (['qa_tc04' => 'Siti Rahma (TC-04)', 'qa_tc06' => 'Andi Wijaya (TC-06)', 'qa_tc07' => 'Rina Kusuma (TC-07/09)'] as $key => $name) {
            $this->fixtures->employee($key, $name);
        }
    }

    private function assertSingleReportPoint(HazardReport $report, string $status, int $entryId): void
    {
        $this->assertSame($status, $report->refresh()->status);
        $this->assertNotNull($report->verified_at);
        $this->assertSame(1, $report->histories()->where('to_status', $status)->count());
        $entry = $this->budi->sapEntries()->where('activity', SapCalculationService::ACTIVITY_HAZARD)->sole();
        $this->assertSame($entryId, $entry->id);
        $this->assertSame($report->id, $entry->source_id);
        $this->assertSame(1, $entry->points);
        $this->assertFalse($entry->is_void);
        $this->assertSame([1, 0, 0, 0, 1], array_values($this->summary($this->budi)->only(self::COUNTS)));
    }

    private function verifiedReportAt(string $time = '2026-12-05 03:00:00'): HazardReport
    {
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();

        return Carbon::withTestNow($time, fn () => $this->openReportThroughForm($this->budi, $verifier));
    }

    private function fourActivities(): SapMonthlySummary
    {
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        Carbon::withTestNow('2026-12-06 03:00:00', function () use ($verifier): void {
            $report = $this->openReportThroughForm($this->budi, $verifier);
            $inspection = $this->submitSapInspection($this->budi, '2026-12-05');
            $talk = $this->submitPendingSapTalk($this->budi, '2026-12-05');
            $this->verifySapTalk($talk, $verifier);
            $repair = $this->resolveEarlierReport($this->sari, $this->budi, $verifier, 1);
            $this->assertSame($this->sari->id, $repair->report->reporter_id);
            foreach ([
                SapCalculationService::ACTIVITY_HAZARD => $report->id,
                SapCalculationService::ACTIVITY_INSPECTION => $inspection->id,
                SapCalculationService::ACTIVITY_SAFETY_TALK => $talk->id,
                SapCalculationService::ACTIVITY_RESOLUTION => $repair->id,
            ] as $activity => $sourceId) {
                $this->assertDatabaseHas('pencapaian', [
                    'user_id' => $this->budi->id,
                    'period' => self::DECEMBER,
                    'activity' => $activity,
                    'source_id' => $sourceId,
                    'points' => 1,
                    'is_void' => false,
                ]);
            }
        });
        $this->assertFourSources();

        return $this->summary($this->budi);
    }

    private function calculate(User $user, string $month = self::DECEMBER): SapMonthlySummary
    {
        return app(SapCalculationService::class)->calculateForUser($user, $month);
    }

    private function summary(User $user, string $month = self::DECEMBER): SapMonthlySummary
    {
        return SapMonthlySummary::where('user_id', $user->id)->where('period', $month)->sole();
    }

    /** @return array<string, SapPointRule> */
    private function setDecemberPointWeights(): array
    {
        $rules = [];
        foreach ([
            SapCalculationService::ACTIVITY_HAZARD => 3,
            SapCalculationService::ACTIVITY_INSPECTION => 2,
            SapCalculationService::ACTIVITY_SAFETY_TALK => 2,
            SapCalculationService::ACTIVITY_RESOLUTION => 5,
        ] as $activity => $points) {
            $rules[$activity] = SapPointRule::updateOrCreate(
                ['activity' => $activity, 'effective_from' => self::DECEMBER],
                ['effective_until' => '2026-12-31', 'points' => $points],
            );
        }

        return $rules;
    }

    /** @return array{rules: array<int, int>, entry: array<string, mixed>, total: int} */
    private function novemberPointState(): array
    {
        $entry = $this->sari->sapEntries()->where('period', self::NOVEMBER)->sole();
        $this->assertSame(1, $entry->points);
        $this->assertSame(1, $entry->rule->points);

        return [
            'rules' => SapPointRule::where('effective_from', '<', self::DECEMBER)->orderBy('id')->pluck('points', 'id')->all(),
            'entry' => $entry->getAttributes(),
            'total' => $this->summary($this->sari, self::NOVEMBER)->total_points,
        ];
    }

    private function assertFourSources(): void
    {
        $this->assertSame([1, 1, 1, 1, 4], array_values($this->summary($this->budi)->only(self::COUNTS)));
        $this->assertSame(1, SapMonthlySummary::where('period', self::DECEMBER)->count());
        $this->assertSame(4, SapEntry::where('period', self::DECEMBER)->count());
        $this->assertEqualsCanonicalizing([
            'hazard_verified', 'inspection_reviewed', SafetyTalk::ACTIVITY_SAP, 'resolution_accepted',
        ], SapEntry::where('user_id', $this->budi->id)->where('period', self::DECEMBER)
            ->where('is_void', false)->where('points', 1)->pluck('activity')->all());
    }

    private function assertZero(User $employee): void
    {
        $this->assertSame([0, 0, 0, 0, 0], array_values($this->summary($employee)->only(self::COUNTS)));
    }

    private function assertBudiStartsWithoutReports(): void
    {
        $this->assertDatabaseMissing('hazard_reports', ['reporter_id' => $this->budi->id]);
        $this->assertDatabaseMissing('history_sap', ['user_id' => $this->budi->id, 'period' => self::DECEMBER]);
        $this->assertDatabaseMissing('pencapaian', ['user_id' => $this->budi->id, 'period' => self::DECEMBER]);
    }

    private function missedInspection(): int
    {
        $summary = $this->fourActivities();
        Queue::fakeFor(fn () => $this->submitSapInspection($this->budi, '2026-12-09'), [CalculateSapForUserJob::class]);
        $this->assertFourSources();

        return $summary->id;
    }

    private function assertPendingTalkWithoutPoints(SafetyTalk $talk): void
    {
        $this->assertSame($this->budi->id, $talk->created_by);
        $this->assertSame(SafetyTalk::STATUS_PENDING, $talk->status);
        $this->assertNull($talk->verified_at);
        $this->assertDatabaseMissing('pencapaian', [
            'activity' => SafetyTalk::ACTIVITY_SAP,
            'source_id' => $talk->id,
        ]);
    }

    private function reviewSubmissions(): int
    {
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $report = Carbon::withTestNow('2026-11-10 04:00:00', fn () => $this->openReportThroughForm($this->sari, $verifier));
        $url = route('hazards.resolutions.store', $report);
        $this->actingAs($this->sari)->post($url, ['photo' => UploadedFile::fake()->image('bukti.jpg')])->assertForbidden();
        $this->assertSame(0, $report->resolutions()->count());
        $first = Carbon::withTestNow('2026-11-15 04:00:00', fn () => $this->submitRepair($report, $this->budi, 'bukti-awal.jpg'));
        $this->actingAs($this->budi)->post($url, ['client_request_id' => (string) Str::uuid(), 'photo' => UploadedFile::fake()->image('bukti.jpg')])->assertForbidden();
        $this->assertSame(1, $report->resolutions()->count());
        Carbon::withTestNow('2026-11-16 04:00:00', fn () => $this->reviewRepair($first, $verifier, false));
        $this->assertSame(0, $this->budi->sapEntries()->count());
        $second = Carbon::withTestNow('2026-11-30 16:59:59', fn () => $this->submitRepair($report, $this->budi, 'bukti-baru.jpg'));
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(0, $this->budi->sapEntries()->count());
        Carbon::withTestNow('2026-12-01 01:00:00', fn () => $this->reviewRepair($second, $verifier, true));
        $this->assertSame(2, $report->resolutions()->count());
        $this->assertSame('rejected', $first->refresh()->status);
        $this->assertSame('2026-12-01', $second->reviewed_at->toDateString());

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
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        Carbon::withTestNow('2026-12-05 03:00:00', function () use ($verifier): void {
            for ($i = 1; $i <= 91; $i++) {
                $this->openReportThroughForm($this->budi, $verifier, $i);
            }
        });
        $this->assertSame(91, $this->summary($this->budi)->total_points);
        $this->calculate($this->budi)->update(['calculated_at' => self::ORIGINAL_TIME]);
        $this->assertSame(91, $this->summary($this->budi)->total_points);
        $this->assertDatabaseCount('pencapaian', 91);
        $this->calculate($this->sari)->update(['calculated_at' => self::ORIGINAL_TIME]);
        Queue::fakeFor(fn () => $this->submitSapInspection($this->budi, '2026-12-09'), [CalculateSapForUserJob::class]);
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

        return Carbon::withTestNow('2026-12-10 05:00:00', fn () => $this->openReportThroughForm($this->budi, app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin(), 2));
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
