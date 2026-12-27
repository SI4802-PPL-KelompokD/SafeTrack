<?php

namespace App\Services;

use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\SafetyTalk;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class SapActivityCollector
{
    private const TALK_ID = 'safety_talk.id';

    /**
     * Mengumpulkan aktivitas valid milik karyawan pada bulan terpilih beserta jumlahnya.
     *
     * @return array{
     *     counts: array{hazard_count: int, inspection_count: int, safety_talk_count: int, resolution_count: int},
     *     entries: array<string, list<array{source_id: int, earned_at: Carbon}>>
     * }
     */
    public function collectForUser(int $userId, Carbon $startOfMonth): array
    {
        $startOfMonth = $startOfMonth->copy()->timezone(IdFormat::TZ)->startOfMonth();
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
     * @return list<array{source_id: int, earned_at: Carbon}>
     */
    private function collectHazards(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return HazardReport::where('reporter_id', $userId)
            ->whereBetween('reported_at', [$startOfMonth->copy()->utc(), $endOfMonth->utc()])
            ->whereIn('status', HazardReport::PUBLIC_STATUSES)
            ->whereNotNull('verified_at')
            ->get()
            ->map(static fn (HazardReport $hazard): array => [
                'source_id' => $hazard->id,
                'earned_at' => $hazard->verified_at ?? $hazard->reported_at,
            ])
            ->all();
    }

    /**
     * @return list<array{source_id: int, earned_at: Carbon}>
     */
    private function collectInspections(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return DailyInspection::where('inspector_id', $userId)
            ->whereBetween('inspection_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
            ->whereIn('status', DailyInspection::SAP_STATUSES)
            ->get()
            ->map(static fn (DailyInspection $inspection): array => [
                'source_id' => $inspection->id,
                'earned_at' => $inspection->reviewed_at ?? Carbon::parse($inspection->inspection_date),
            ])
            ->all();
    }

    /**
     * @return list<array{source_id: int, earned_at: Carbon}>
     */
    private function collectSafetyTalks(int $userId, Carbon $startOfMonth): array
    {
        // Satu kegiatan hanya mendapat satu tanggal perolehan, meski peserta juga membacanya.
        $grammar = DB::connection()->getQueryGrammar();
        $talk = $grammar->wrapTable('safety_talk');
        $attendee = $grammar->wrapTable('attendee');
        $reader = $grammar->wrapTable('reader');
        $date = "CASE WHEN {$talk}.created_by = ? OR {$attendee}.id IS NOT NULL
            THEN COALESCE({$talk}.held_at, {$talk}.published_at, {$talk}.created_at)
            ELSE {$reader}.read_at END";

        return SafetyTalk::query()->verified()
            ->leftJoin('safety_talk_attendees as attendee', function (JoinClause $join) use ($userId): void {
                $join->on('attendee.safety_talk_id', '=', self::TALK_ID)->where('attendee.user_id', $userId);
            })
            ->leftJoin('safety_talk_reads as reader', function (JoinClause $join) use ($userId): void {
                $join->on('reader.safety_talk_id', '=', self::TALK_ID)->where('reader.user_id', $userId);
            })
            ->select(self::TALK_ID)
            ->selectRaw("{$date} AS earned_at", [$userId])
            ->whereRaw("{$date} BETWEEN ? AND ?", [
                $userId,
                $startOfMonth->copy()->utc(),
                $startOfMonth->copy()->endOfMonth()->utc(),
            ])
            ->get()
            ->map(static fn (SafetyTalk $talk): array => [
                'source_id' => $talk->id,
                'earned_at' => Carbon::parse($talk->earned_at),
            ])
            ->all();
    }

    /**
     * @return list<array{source_id: int, earned_at: Carbon}>
     */
    private function collectResolutions(int $userId, Carbon $startOfMonth): array
    {
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        return HazardResolution::where('submitted_by', $userId)
            ->where('status', HazardResolution::STATUS_ACCEPTED)
            ->whereNotNull('reviewed_by')
            ->whereNotNull('reviewed_at')
            ->whereHas('report', fn (Builder $query) => $query->where('reporter_id', '!=', $userId))
            ->whereBetween(DB::raw('COALESCE(submitted_at, created_at)'), [$startOfMonth->copy()->utc(), $endOfMonth->utc()])
            ->get()
            ->map(static fn (HazardResolution $resolution): array => [
                'source_id' => $resolution->id,
                'earned_at' => $resolution->reviewed_at ?? $resolution->submitted_at ?? $resolution->created_at,
            ])
            ->all();
    }
}
