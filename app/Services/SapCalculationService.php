<?php

namespace App\Services;

use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\SapPointRule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SapCalculationService
{
    /**
     * Standard SAP Activities as defined in SafeTrack system.
     */
    public const ACTIVITY_HAZARD = 'hazard_verified';

    public const ACTIVITY_INSPECTION = 'inspection_reviewed';

    public const ACTIVITY_SAFETY_TALK = 'safety_talk_published';

    public const ACTIVITY_RESOLUTION = 'resolution_accepted';

    protected SapConversionService $sapConversionService;

    protected SapActivityCollector $activityCollector;

    public function __construct(
        ?SapConversionService $sapConversionService = null,
        ?SapActivityCollector $activityCollector = null
    ) {
        $this->sapConversionService = $sapConversionService ?? app(SapConversionService::class);
        $this->activityCollector = $activityCollector ?? app(SapActivityCollector::class);
    }

    /**
     * Hitung poin SAP bulanan untuk seorang karyawan (UC-25).
     *
     * @param  Carbon|string|null  $period
     */
    public function calculateForUser(User $user, $period = null): SapMonthlySummary
    {
        $startOfMonth = $this->normalizePeriod($period);
        $periodDate = $startOfMonth->format('Y-m-01');

        try {
            $summary = DB::transaction(function () use ($user, $startOfMonth, $periodDate): SapMonthlySummary {
                $rules = $this->getActivePointRules($periodDate);
                $collected = $this->activityCollector->collectForUser($user->id, $startOfMonth);

                foreach ($collected['entries'] as $activity => $entries) {
                    $this->awardEntriesForActivity($user->id, $rules[$activity], [
                        'period' => $periodDate,
                        'entries' => $entries,
                    ]);
                }

                return $this->upsertMonthlySummary($user, $periodDate, $collected['counts']);
            });

            // UC-26: Jalankan konversi otomatis setelah rekap SAP tersimpan (terisolasi dari transaksi UC-25).
            $this->sapConversionService->convert($summary);

            return $summary;
        } catch (Throwable $e) {
            Log::error("Kegagalan perhitungan poin SAP untuk pengguna ID {$user->id} periode {$periodDate}: ".$e->getMessage(), [
                'user_id' => $user->id,
                'period' => $periodDate,
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * Hitung ulang rekap SAP bulanan untuk semua karyawan aktif (UC-28).
     *
     * Alur Normal langkah 10: Semua karyawan dihitung dalam satu proses atomic.
     * Alur Alternatif A2: Jika gagal, seluruh refresh dibatalkan (rollback).
     *
     * @param  Carbon|string|null  $period
     * @return int Jumlah karyawan yang berhasil dihitung
     */
    public function recalculateAll($period = null): int
    {
        $periodCarbon = $this->normalizePeriod($period);

        $users = User::where('is_active', true)
            ->whereNotNull('department_id')
            ->whereNull('deleted_at')
            ->get();

        // Wrap dalam satu transaksi besar agar atomic (P3 / A2)
        return DB::transaction(function () use ($users, $periodCarbon): int {
            $processed = 0;
            foreach ($users as $user) {
                $this->calculateForUser($user, $periodCarbon);
                $processed++;
            }

            return $processed;
        });
    }

    /**
     * Memastikan ledger sap_entries hanya mencatat satu kali per aktivitas & sumber (Idempoten).
     *
     * @param  array{source_id: int, earned_at: mixed, period: string}  $entry
     */
    protected function awardEntryIfNew(int $userId, SapPointRule $rule, array $entry): SapEntry
    {
        return SapEntry::firstOrCreate(
            [
                'activity' => $rule->activity,
                'source_id' => $entry['source_id'],
                'user_id' => $userId,
            ],
            [
                'point_rule_id' => $rule->id,
                'points' => $rule->points,
                'earned_at' => $entry['earned_at'],
                'period' => $entry['period'],
                'is_void' => false,
            ]
        );
    }

    /**
     * Mengambil atau membuat aturan poin default untuk periode tersebut.
     *
     * @return array<string, SapPointRule>
     */
    protected function getActivePointRules(string $periodDate): array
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
                ?? $this->resolveDefaultRule($activity);
        }

        return $rules;
    }

    /**
     * @param  array{period: string, entries: list<array{source_id: int, earned_at: mixed}>}  $batch
     */
    private function awardEntriesForActivity(int $userId, SapPointRule $rule, array $batch): void
    {
        foreach ($batch['entries'] as $entry) {
            $this->awardEntryIfNew($userId, $rule, [
                'source_id' => $entry['source_id'],
                'earned_at' => $entry['earned_at'],
                'period' => $batch['period'],
            ]);
        }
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

    private function resolveDefaultRule(string $activity): SapPointRule
    {
        return SapPointRule::firstOrCreate(
            [
                'activity' => $activity,
                'effective_from' => '2020-01-01',
            ],
            [
                'points' => 1,
                'effective_until' => null,
            ]
        );
    }

    /**
     * @param  Carbon|string|null  $period
     */
    private function normalizePeriod($period): Carbon
    {
        return $period ? Carbon::parse($period)->startOfMonth() : Carbon::now()->startOfMonth();
    }
}
