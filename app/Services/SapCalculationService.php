<?php

namespace App\Services;

use App\Models\SafetyTalk;
use App\Models\SapCalculationLog;
use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\SapPointRule;
use App\Models\User;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class SapCalculationService
{
    /**
     * Standard SAP Activities as defined in SafeTrack system.
     */
    public const ACTIVITY_HAZARD = 'hazard_verified';

    public const ACTIVITY_INSPECTION = 'inspection_reviewed';

    public const ACTIVITY_SAFETY_TALK = SafetyTalk::ACTIVITY_SAP;

    public const ACTIVITY_RESOLUTION = 'resolution_accepted';

    private const LEGACY_TALK_ARCHIVE_PREFIX = 'Safety Talk diarsipkan: ';

    private const INVALID_SOURCE = 'Aktivitas tidak lagi memenuhi syarat SAP.';

    public function __construct(
        private readonly SapConversionService $sapConversionService,
        private readonly SapActivityCollector $activityCollector,
    ) {}

    public function calculateForUser(User $user, Carbon|string|null $period = null): SapMonthlySummary
    {
        $month = $this->normalizePeriod($period);

        return DB::transaction(function () use ($user, $month): SapMonthlySummary {
            $employee = User::query()->lockForUpdate()->findOrFail($user->id);

            return $this->calculateMonthlySummary($employee, $month, $this->getActivePointRules($month->toDateString()));
        });
    }

    /** UC-28 menyimpan seluruh rekap dalam satu transaksi, termasuk karyawan tanpa aktivitas. */
    public function recalculateAll(Carbon|string|null $period = null, ?int $adminId = null): int
    {
        $month = $this->normalizePeriod($period);

        return DB::transaction(function () use ($month, $adminId): int {
            $employees = User::query()->with('department')
                ->where('role', 'employee')
                ->where('is_active', true)
                ->whereNotNull('department_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $rules = $this->getActivePointRules($month->toDateString());
            foreach ($employees as $employee) {
                $this->calculateMonthlySummary($employee, $month, $rules);
            }

            SapCalculationLog::create([
                'trigger_type' => SapCalculationLog::MANUAL_REFRESH,
                'triggered_by' => $adminId,
                'period' => $month->toDateString(),
                'status' => 'success',
                'processed_count' => $employees->count(),
            ]);

            return $employees->count();
        });
    }

    /** @param array<string, SapPointRule> $rules */
    private function calculateMonthlySummary(User $user, Carbon $month, array $rules): SapMonthlySummary
    {
        $period = $month->toDateString();
        $activities = $this->activityCollector->collectForUser($user->id, $month);

        foreach ($activities['entries'] as $activity => $entries) {
            $this->syncEntries($user->id, $period, $rules[$activity], $entries);
        }

        $summary = $this->upsertMonthlySummary($user, $period, $activities['counts']);
        $this->sapConversionService->convert($summary);

        return $summary;
    }

    /**
     * Hanya pulihkan poin yang dibatalkan oleh sinkronisasi ini.
     * Pembatalan dengan alasan lain tetap dikelola oleh modul asal.
     *
     * @param  list<array{source_id: int, earned_at: Carbon}>  $entries
     */
    private function syncEntries(int $userId, string $period, SapPointRule $rule, array $entries): void
    {
        $sourceIds = array_column($entries, 'source_id');
        $ledger = SapEntry::query()->where('user_id', $userId)->where('activity', $rule->activity);

        (clone $ledger)->where('period', $period)
            ->where('is_void', false)
            ->whereIntegerNotInRaw('source_id', $sourceIds)
            ->update(['is_void' => true, 'void_reason' => self::INVALID_SOURCE]);

        if ($entries === []) {
            return;
        }

        $existing = $ledger->whereIntegerInRaw('source_id', $sourceIds)->get()->keyBy('source_id');
        foreach ($entries as $entry) {
            $record = $existing->get($entry['source_id']) ?? new SapEntry([
                'user_id' => $userId,
                'activity' => $rule->activity,
                'source_id' => $entry['source_id'],
            ]);

            if ($record->is_void && ! $this->canRestoreEntry($record)) {
                continue;
            }

            $record->fill([
                'point_rule_id' => $rule->id,
                'points' => $rule->points,
                'earned_at' => $entry['earned_at'],
                'period' => $period,
                'is_void' => false,
                'void_reason' => null,
            ]);
            if ($record->isDirty()) {
                $record->save();
            }
        }
    }

    private function canRestoreEntry(SapEntry $record): bool
    {
        return $record->void_reason === self::INVALID_SOURCE
            || ($record->activity === self::ACTIVITY_SAFETY_TALK
                && str_starts_with((string) $record->void_reason, self::LEGACY_TALK_ARCHIVE_PREFIX));
    }

    /**
     * Mengambil atau membuat aturan poin default untuk periode tersebut.
     *
     * @return array<string, SapPointRule>
     */
    private function getActivePointRules(string $periodDate): array
    {
        $activities = [
            self::ACTIVITY_HAZARD,
            self::ACTIVITY_INSPECTION,
            self::ACTIVITY_SAFETY_TALK,
            self::ACTIVITY_RESOLUTION,
        ];

        $matchedRules = SapPointRule::whereIn('activity', $activities)
            ->where('effective_from', '<=', $periodDate)
            ->where(function (Builder $query) use ($periodDate): void {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $periodDate);
            })
            ->orderByDesc('effective_from')
            ->get()
            ->groupBy('activity');

        $rules = [];
        foreach ($activities as $activity) {
            $rules[$activity] = $matchedRules->get($activity)?->first()
                ?? $this->resolveDefaultRule($activity, $periodDate);
        }

        return $rules;
    }

    /**
     * @param  array{hazard_count: int, inspection_count: int, safety_talk_count: int, resolution_count: int}  $counts
     */
    private function upsertMonthlySummary(User $user, string $periodDate, array $counts): SapMonthlySummary
    {
        $totalPoints = (int) SapEntry::where('user_id', $user->id)
            ->where('period', $periodDate)
            ->where('is_void', false)
            ->sum('points');

        return SapMonthlySummary::updateOrCreate(
            [
                'user_id' => $user->id,
                'period' => $periodDate,
            ],
            [
                'department_id' => $user->department_id,
                'is_hse_snapshot' => (bool) ($user->department?->is_hse ?? false),
                'hazard_count' => $counts['hazard_count'],
                'inspection_count' => $counts['inspection_count'],
                'resolution_count' => $counts['resolution_count'],
                'safety_talk_count' => $counts['safety_talk_count'],
                'total_points' => $totalPoints,
                'calculated_at' => Carbon::now(),
            ]
        );
    }

    /** Bobot bawaan hanya mengisi bulan yang tidak memiliki aturan aktif. */
    private function resolveDefaultRule(string $activity, string $periodDate): SapPointRule
    {
        return SapPointRule::firstOrCreate(
            [
                'activity' => $activity,
                'effective_from' => $periodDate,
            ],
            [
                'points' => 1,
                'effective_until' => Carbon::parse($periodDate)->endOfMonth()->toDateString(),
            ]
        );
    }

    private function normalizePeriod(Carbon|string|null $period): Carbon
    {
        return Carbon::parse($period, IdFormat::TZ)->timezone(IdFormat::TZ)->startOfMonth();
    }
}
