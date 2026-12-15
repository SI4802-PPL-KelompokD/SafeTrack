<?php

namespace App\Services;

use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\SafetyTalk;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class SapActivityCollector
{
    /**
     * Mengumpulkan aktivitas valid milik karyawan pada bulan berjalan beserta jumlahnya.
     *
     * @return array{
     *     counts: array{hazard_count: int, inspection_count: int, safety_talk_count: int, resolution_count: int},
     *     entries: array<string, list<array{source_id: int, earned_at: mixed}>>
     * }
     */
    public function collectForUser(int $userId, Carbon $startOfMonth): array
    {
        $hazards = $this->collectHazards($userId, $startOfMonth);
        $inspections = $this->collectInspections($userId, $startOfMonth);
        $safetyTalks = $this->collectSafetyTalks($userId, $startOfMonth);
        $resolutions = $this->collectResolutions($userId, $startOfMonth);

        return [
            'counts' => [
                'hazard_count' => count($hazards),
                'inspection_count' => count($inspections),
                'safety_talk_count' => count($safetyTalks),
                'resolution_count' => count($resolutions),
            ],
            'entries' => [
                SapCalculationService::ACTIVITY_HAZARD => $hazards,
                SapCalculationService::ACTIVITY_INSPECTION => $inspections,
                SapCalculationService::ACTIVITY_SAFETY_TALK => $safetyTalks,
                SapCalculationService::ACTIVITY_RESOLUTION => $resolutions,
            ],
        ];
    }

    /**
     * @return list<array{source_id: int, earned_at: mixed}>
     */
    private function collectHazards(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return HazardReport::where('reporter_id', $userId)
            ->whereBetween('reported_at', [$startOfMonth, $endOfMonth])
            ->whereNull('deleted_at')
            ->where(function (Builder $query): void {
                $query->whereNotNull('verified_at')
                    ->orWhereIn('status', ['open', 'in_progress', 'closed']);
            })
            ->get()
            ->map(static fn (HazardReport $hazard): array => [
                'source_id' => $hazard->id,
                'earned_at' => $hazard->verified_at ?? $hazard->reported_at,
            ])
            ->all();
    }

    /**
     * @return list<array{source_id: int, earned_at: mixed}>
     */
    private function collectInspections(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return DailyInspection::where('inspector_id', $userId)
            ->whereBetween('inspection_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
            ->whereIn('status', ['submitted', 'reviewed', 'closed'])
            ->get()
            ->map(static fn (DailyInspection $inspection): array => [
                'source_id' => $inspection->id,
                'earned_at' => $inspection->reviewed_at ?? Carbon::parse($inspection->inspection_date),
            ])
            ->all();
    }

    /**
     * @return list<array{source_id: int, earned_at: mixed}>
     */
    private function collectSafetyTalks(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();
        $dateExpression = DB::raw('COALESCE(safety_talk.held_at, safety_talk.published_at, safety_talk.created_at)');

        $pivotSources = [
            'safety_talk_attendees' => $dateExpression,
            'safety_talk_reads' => 'safety_talk_reads.read_at',
        ];

        $collectedIds = [];
        foreach ($pivotSources as $pivotTable => $dateColumn) {
            $collectedIds[] = $this->fetchPivotSafetyTalkIds($pivotTable, $dateColumn, [
                'user_id' => $userId,
                'start' => $startOfMonth,
                'end' => $endOfMonth,
            ]);
        }

        $collectedIds[] = SafetyTalk::query()
            ->where('created_by', $userId)
            ->where(fn (Builder $query) => $this->applyPublishedTalkFilter($query))
            ->whereBetween($dateExpression, [$startOfMonth, $endOfMonth])
            ->pluck('id')
            ->all();

        $uniqueTalkIds = array_unique(array_merge(...$collectedIds));

        return array_values(array_map(static fn (int|string $talkId): array => [
            'source_id' => (int) $talkId,
            'earned_at' => $startOfMonth,
        ], $uniqueTalkIds));
    }

    /**
     * @param  array{user_id: int, start: Carbon, end: Carbon}  $criteria
     * @return list<int|string>
     */
    private function fetchPivotSafetyTalkIds(string $pivotTable, mixed $dateColumn, array $criteria): array
    {
        return DB::table($pivotTable)
            ->join('safety_talk', "{$pivotTable}.safety_talk_id", '=', 'safety_talk.id')
            ->where("{$pivotTable}.user_id", $criteria['user_id'])
            ->where(fn (QueryBuilder $query) => $this->applyPublishedTalkFilter($query, 'safety_talk.'))
            ->whereBetween($dateColumn, [$criteria['start'], $criteria['end']])
            ->pluck('safety_talk.id')
            ->all();
    }

    private function applyPublishedTalkFilter(Builder|QueryBuilder $query, string $prefix = ''): void
    {
        $query->where("{$prefix}status", 'published')
            ->orWhereNotNull("{$prefix}verified_at");
    }

    /**
     * @return list<array{source_id: int, earned_at: mixed}>
     */
    private function collectResolutions(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return HazardResolution::where('submitted_by', $userId)
            ->where('status', 'accepted')
            ->whereBetween(DB::raw('COALESCE(submitted_at, created_at)'), [$startOfMonth, $endOfMonth])
            ->get()
            ->map(static fn (HazardResolution $resolution): array => [
                'source_id' => $resolution->id,
                'earned_at' => $resolution->reviewed_at ?? $resolution->submitted_at ?? $resolution->created_at,
            ])
            ->all();
    }
}
