<?php

namespace App\Services\Dashboard;

use App\Data\DashboardContext;
use App\Models\AturanKonversiPoin;
use App\Models\Reward;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Services\SapCalculationService;

class DashboardSapService
{
    private const ACTIVITY_LABELS = [
        SapCalculationService::ACTIVITY_HAZARD => 'Laporan Bahaya',
        SapCalculationService::ACTIVITY_INSPECTION => 'Inspeksi Harian',
        SapCalculationService::ACTIVITY_SAFETY_TALK => 'Safety Talk',
        SapCalculationService::ACTIVITY_RESOLUTION => 'Penyelesaian Temuan',
    ];

    /**
     * @param  array{hazards: int, inspections: int, safety_talks: int}  $liveCounts
     * @return array<string, mixed>
     */
    public function buildSection(DashboardContext $ctx, array $liveCounts): array
    {
        if ($ctx->isAdmin) {
            return $this->buildAdminSection($ctx->periodDate);
        }

        return $this->buildPersonalSection($ctx, $liveCounts);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAdminSection(string $periodDate): array
    {
        $base = SapMonthlySummary::query()->where('period', $periodDate);
        $totalPoints = (int) (clone $base)->sum('total_points');
        $totalRecapped = (int) (clone $base)->count();

        $leaderboard = SapMonthlySummary::query()
            ->with(['user:id,name', 'department:id,name'])
            ->where('period', $periodDate)
            ->orderByDesc('total_points')
            ->limit(5)
            ->get();

        return [
            'summary' => null,
            'total_points' => $totalPoints,
            'average_points' => $totalRecapped > 0 ? round($totalPoints / $totalRecapped, 1) : 0,
            'participating_employees' => (int) (clone $base)->where('total_points', '>', 0)->count(),
            'total_recapped' => $totalRecapped,
            'target_met_count' => (int) (clone $base)->hseTargetMet()->count(),
            'reward_eligible_count' => (int) (clone $base)->rewardEligible()->count(),
            'leaderboard' => $leaderboard,
            'targets' => [],
            'conversions' => collect(),
            'next_reward' => null,
        ];
    }

    /**
     * @param  array{hazards: int, inspections: int, safety_talks: int}  $liveCounts
     * @return array<string, mixed>
     */
    private function buildPersonalSection(DashboardContext $ctx, array $liveCounts): array
    {
        $summary = SapMonthlySummary::with(['eligibleReward', 'conversions.aturanKonversi'])
            ->where('user_id', $ctx->user->id)
            ->where('period', $ctx->periodDate)
            ->first();

        $conversions = $summary?->conversions ?? collect();
        $totalPoints = (int) ($summary?->total_points ?? 0);
        $actualByActivity = [
            SapCalculationService::ACTIVITY_HAZARD => (int) ($summary?->hazard_count ?? $liveCounts['hazards']),
            SapCalculationService::ACTIVITY_INSPECTION => (int) ($summary?->inspection_count ?? $liveCounts['inspections']),
            SapCalculationService::ACTIVITY_SAFETY_TALK => (int) ($summary?->safety_talk_count ?? $liveCounts['safety_talks']),
            SapCalculationService::ACTIVITY_RESOLUTION => (int) ($summary?->resolution_count ?? 0),
        ];

        $hseProgress = $ctx->isHseEmployee
            ? $this->buildHseTargetProgress($ctx, $actualByActivity, $conversions->isNotEmpty() ? true : $summary?->target_met)
            : ['items' => [], 'target_met' => $summary?->target_met];

        return [
            'summary' => $summary,
            'total_points' => $totalPoints,
            'hazard_count' => $actualByActivity[SapCalculationService::ACTIVITY_HAZARD],
            'inspection_count' => $actualByActivity[SapCalculationService::ACTIVITY_INSPECTION],
            'safety_talk_count' => $actualByActivity[SapCalculationService::ACTIVITY_SAFETY_TALK],
            'resolution_count' => $actualByActivity[SapCalculationService::ACTIVITY_RESOLUTION],
            'target_met' => $hseProgress['target_met'],
            'targets' => $hseProgress['items'],
            'conversions' => $conversions,
            'reward_eligible' => (bool) ($summary?->reward_eligible ?? false) || (! $ctx->isHseEmployee && $conversions->isNotEmpty()),
            'eligible_reward' => $summary?->eligibleReward,
            'next_reward' => $ctx->isHseEmployee ? null : $this->findNextReward($totalPoints),
            'leaderboard' => collect(),
        ];
    }

    /**
     * @param  array<string, int>  $actualByActivity
     * @return array{items: array<int, array<string, mixed>>, target_met: ?bool}
     */
    private function buildHseTargetProgress(
        DashboardContext $ctx,
        array $actualByActivity,
        ?bool $currentTargetMet
    ): array {
        $targets = SapTarget::query()
            ->where('user_id', $ctx->user->id)
            ->where('period', $ctx->periodDate)
            ->orderBy('activity')
            ->get();

        if ($targets->isEmpty()) {
            return ['items' => [], 'target_met' => $currentTargetMet];
        }

        $items = [];
        $allMet = true;

        foreach ($targets as $target) {
            $actual = $actualByActivity[$target->activity] ?? 0;
            $required = max(0, (int) $target->target_count);
            $met = $actual >= $required;
            $allMet = $allMet && $met;

            $items[] = [
                'activity' => $target->activity,
                'label' => self::ACTIVITY_LABELS[$target->activity] ?? ucfirst(str_replace('_', ' ', $target->activity)),
                'actual' => $actual,
                'target' => $required,
                'percent' => $required > 0 ? min(100, (int) round(($actual / $required) * 100)) : 100,
                'met' => $met,
            ];
        }

        return [
            'items' => $items,
            'target_met' => $currentTargetMet ?? $allMet,
        ];
    }

    /**
     * @return array{name: string, required_points: int, remaining_points: int, percent: int}|null
     */
    private function findNextReward(int $totalPoints): ?array
    {
        $nextRule = AturanKonversiPoin::query()
            ->where('kategori', AturanKonversiPoin::KATEGORI_NON_HSE)
            ->where('aktif', true)
            ->where('ambang_poin', '>', $totalPoints)
            ->orderBy('ambang_poin')
            ->orderBy('id')
            ->first();

        if ($nextRule) {
            return $this->formatNextReward(
                $nextRule->nama_reward ?: 'Reward',
                (int) $nextRule->ambang_poin,
                $totalPoints
            );
        }

        $nextReward = Reward::query()
            ->where('is_active', true)
            ->where('required_points', '>', $totalPoints)
            ->orderBy('required_points')
            ->first();

        if (! $nextReward) {
            return null;
        }

        return $this->formatNextReward($nextReward->name, (int) $nextReward->required_points, $totalPoints);
    }

    /**
     * @return array{name: string, required_points: int, remaining_points: int, percent: int}
     */
    private function formatNextReward(string $name, int $requiredPoints, int $totalPoints): array
    {
        $required = max(1, $requiredPoints);

        return [
            'name' => $name,
            'required_points' => $required,
            'remaining_points' => max(0, $required - $totalPoints),
            'percent' => min(100, (int) round(($totalPoints / $required) * 100)),
        ];
    }
}
