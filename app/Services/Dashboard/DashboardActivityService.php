<?php

namespace App\Services\Dashboard;

use App\Data\DashboardContext;
use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\SafetyTalk;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardActivityService
{
    /**
     * @return array{total: int, pending: int, open: int, in_progress: int, closed: int}
     */
    public function getMonthlyHazardStats(DashboardContext $ctx): array
    {
        $query = HazardReport::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->whereBetween('reported_at', [$ctx->startOfMonth, $ctx->endOfMonth])
            ->groupBy('status');

        if (! $ctx->isAdmin) {
            $query->where('reporter_id', $ctx->user->id);
        }

        $rows = $query->pluck('aggregate', 'status');

        return [
            'total' => (int) $rows->sum(),
            'pending' => (int) ($rows[HazardReport::STATUS_PENDING] ?? 0),
            'open' => (int) ($rows[HazardReport::STATUS_OPEN] ?? 0),
            'in_progress' => (int) ($rows[HazardReport::STATUS_IN_PROGRESS] ?? 0),
            'closed' => (int) ($rows[HazardReport::STATUS_CLOSED] ?? 0),
        ];
    }

    public function getMonthlyInspectionCount(DashboardContext $ctx): int
    {
        $query = DailyInspection::query()->whereBetween('inspection_date', [
            $ctx->startOfMonth->toDateString(),
            $ctx->endOfMonth->toDateString(),
        ]);

        if (! $ctx->isAdmin) {
            $query->where('inspector_id', $ctx->user->id);
        }

        return $query->count();
    }

    public function getMonthlySafetyTalkCount(DashboardContext $ctx): int
    {
        $dateExpr = DB::raw('COALESCE(held_at, published_at, created_at)');
        if ($ctx->isAdmin) {
            return SafetyTalk::query()
                ->whereBetween($dateExpr, [$ctx->startOfMonth, $ctx->endOfMonth])
                ->count();
        }

        $rows = $this->collectUserSafetyTalkActivity($ctx->user->id, $ctx->startOfMonth, $ctx->endOfMonth);
        $uniqueIds = [];
        foreach ($rows as $row) {
            $uniqueIds[$row['id']] = true;
        }

        return count($uniqueIds);
    }

    /**
     * @return array{days: array<int, array<string, mixed>>, max_total: int, total_7_days: int}
     */
    public function getLast7DaysChart(DashboardContext $ctx): array
    {
        $startDay = $ctx->now->copy()->subDays(6);
        $startDay->startOfDay();
        $endDay = $ctx->now->copy();
        $endDay->endOfDay();

        $hazardByDate = $this->countHazardsByDate($ctx, $startDay, $endDay);
        $inspectionByDate = $this->countInspectionsByDate($ctx, $startDay, $endDay);
        $talkByDate = $this->countSafetyTalksByDate($ctx, $startDay, $endDay);

        return $this->assembleDailySeries($ctx->now, $hazardByDate, $inspectionByDate, $talkByDate);
    }

    /**
     * @return Collection<string, int>
     */
    private function countHazardsByDate(DashboardContext $ctx, Carbon $startDay, Carbon $endDay): Collection
    {
        $query = HazardReport::query()
            ->selectRaw('DATE(reported_at) as activity_date, COUNT(*) as total')
            ->whereBetween('reported_at', [$startDay, $endDay])
            ->groupBy('activity_date');

        if (! $ctx->isAdmin) {
            $query->where('reporter_id', $ctx->user->id);
        }

        return $query->pluck('total', 'activity_date');
    }

    /**
     * @return Collection<string, int>
     */
    private function countInspectionsByDate(DashboardContext $ctx, Carbon $startDay, Carbon $endDay): Collection
    {
        $query = DailyInspection::query()
            ->selectRaw('DATE(inspection_date) as activity_date, COUNT(*) as total')
            ->whereBetween('inspection_date', [$startDay->toDateString(), $endDay->toDateString()])
            ->groupBy('activity_date');

        if (! $ctx->isAdmin) {
            $query->where('inspector_id', $ctx->user->id);
        }

        return $query->pluck('total', 'activity_date');
    }

    /**
     * @return Collection<string, int>
     */
    private function countSafetyTalksByDate(DashboardContext $ctx, Carbon $startDay, Carbon $endDay): Collection
    {
        if ($ctx->isAdmin) {
            $expr = DB::raw('COALESCE(held_at, published_at, created_at)');

            return SafetyTalk::query()
                ->selectRaw('DATE(COALESCE(held_at, published_at, created_at)) as activity_date, COUNT(*) as total')
                ->whereBetween($expr, [$startDay, $endDay])
                ->groupBy('activity_date')
                ->pluck('total', 'activity_date');
        }

        $dateMap = [];
        foreach ($this->collectUserSafetyTalkActivity($ctx->user->id, $startDay, $endDay) as $row) {
            $dateMap[$row['date']][$row['id']] = true;
        }

        return collect(array_map('count', $dateMap));
    }

    /**
     * Menggabungkan aktivitas Safety Talk (dibuat, dihadiri, dibaca) dalam rentang tanggal.
     *
     * @return list<array{id: int, date: string}>
     */
    private function collectUserSafetyTalkActivity(int $userId, Carbon $from, Carbon $to): array
    {
        $items = [];
        $table = DB::connection()->getQueryGrammar()->wrapTable('safety_talk');
        $date = "COALESCE({$table}.held_at, {$table}.published_at, {$table}.created_at)";
        $expr = DB::raw($date);

        $created = SafetyTalk::query()
            ->selectRaw('id, DATE(COALESCE(held_at, published_at, created_at)) as activity_date')
            ->where('created_by', $userId)
            ->whereBetween($expr, [$from, $to])
            ->get();
        foreach ($created as $row) {
            $items[] = ['id' => (int) $row->id, 'date' => (string) $row->activity_date];
        }

        $attended = DB::table('safety_talk_attendees')
            ->join('safety_talk', 'safety_talk_attendees.safety_talk_id', '=', 'safety_talk.id')
            ->select('safety_talk.id')->selectRaw("DATE({$date}) as activity_date")
            ->where('safety_talk_attendees.user_id', $userId)
            ->whereBetween($expr, [$from, $to])
            ->get();
        foreach ($attended as $row) {
            $items[] = ['id' => (int) $row->id, 'date' => (string) $row->activity_date];
        }

        $reads = DB::table('safety_talk_reads')
            ->selectRaw('safety_talk_id as id, DATE(read_at) as activity_date')
            ->where('user_id', $userId)
            ->whereBetween('read_at', [$from, $to])
            ->get();
        foreach ($reads as $row) {
            $items[] = ['id' => (int) $row->id, 'date' => (string) $row->activity_date];
        }

        return $items;
    }

    /**
     * @param  Collection<string, int>  $hazardByDate
     * @param  Collection<string, int>  $inspectionByDate
     * @param  Collection<string, int>  $talkByDate
     * @return array{days: array<int, array<string, mixed>>, max_total: int, total_7_days: int}
     */
    private function assembleDailySeries(
        Carbon $now,
        Collection $hazardByDate,
        Collection $inspectionByDate,
        Collection $talkByDate
    ): array {
        $days = [];
        $maxTotal = 1;
        $total7Days = 0;

        for ($i = 6; $i >= 0; $i--) {
            $date = $now->copy()->subDays($i);
            $key = $date->toDateString();

            $hazards = (int) ($hazardByDate[$key] ?? 0);
            $inspections = (int) ($inspectionByDate[$key] ?? 0);
            $talks = (int) ($talkByDate[$key] ?? 0);
            $dayTotal = $hazards + $inspections + $talks;

            $total7Days += $dayTotal;
            $maxTotal = max($maxTotal, $dayTotal);

            $days[] = [
                'date' => $key,
                'day_label' => DashboardContext::formatIndonesian($date, 'D'),
                'short_date' => $date->format('d/m'),
                'full_label' => DashboardContext::formatIndonesian($date, 'd M Y'),
                'hazards' => $hazards,
                'inspections' => $inspections,
                'safety_talks' => $talks,
                'total' => $dayTotal,
            ];
        }

        return [
            'days' => $days,
            'max_total' => $maxTotal,
            'total_7_days' => $total7Days,
        ];
    }
}
