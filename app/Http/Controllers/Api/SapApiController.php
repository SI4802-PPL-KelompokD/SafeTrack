<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SapApiController extends Controller
{
    public function __construct(protected SapCalculationService $sapService) {}

    /**
     * Mobile API Ringkasan SAP Personal Karyawan (GET /api/sap/summary)
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => 'nullable|integer|min:2024|max:2100',
            'month' => 'nullable|integer|min:1|max:12',
        ]);

        $user = $request->user()->load('department');

        $now = Carbon::now(IdFormat::TZ);
        $selectedYear = (int) ($validated['year'] ?? $now->year);
        $selectedMonth = (int) ($validated['month'] ?? $now->month);

        $periodCarbon = Carbon::createFromDate($selectedYear, $selectedMonth, 1, IdFormat::TZ)->startOfMonth();
        $periodDate = $periodCarbon->format('Y-m-01');

        // Ambil summary atau hitung otomatis jika belum ada
        $summary = SapMonthlySummary::with(['eligibleReward', 'conversions.aturanKonversi'])
            ->where('user_id', $user->id)
            ->where('period', $periodDate)
            ->first();

        if (! $summary) {
            $summary = $this->sapService->calculateForUser($user, $periodCarbon);
            $summary->load(['eligibleReward', 'conversions.aturanKonversi']);
        }

        $isHse = (bool) ($user->department?->is_hse ?? $summary->is_hse_snapshot);
        $conversions = $summary->conversionsForCategory($isHse);

        $targetMet = $isHse
            ? ($conversions->isNotEmpty() ? true : $summary->target_met)
            : null;
        $rewardEligible = ! $isHse && ($conversions->isNotEmpty() || (bool) $summary->reward_eligible);

        $primaryConversion = $conversions->sortByDesc('ambang_saat_konversi')->first();
        $primaryReward = null;
        if (! $isHse && $primaryConversion instanceof KonversiPoinSap) {
            $primaryReward = [
                'id' => $primaryConversion->aturan_konversi_id,
                'name' => $primaryConversion->keterangan,
                'required_points' => (int) $primaryConversion->ambang_saat_konversi,
                'description' => null,
            ];
        } elseif (! $isHse && $summary->reward_eligible && $summary->eligibleReward) {
            $primaryReward = [
                'id' => $summary->eligibleReward->id,
                'name' => $summary->eligibleReward->name,
                'required_points' => (int) $summary->eligibleReward->required_points,
                'description' => $summary->eligibleReward->description,
            ];
        }

        $targetMetLabel = null;
        if ($isHse) {
            $targetMetLabel = match ($targetMet) {
                true => 'Target bulanan terpenuhi',
                false => 'Target Belum Terpenuhi',
                default => 'Aturan Belum Ditetapkan',
            };
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => $periodDate,
                'period_formatted' => $periodCarbon->translatedFormat('F Y'),
                'is_hse' => $isHse,
                'stats' => [
                    'hazard_count' => (int) $summary->hazard_count,
                    'inspection_count' => (int) $summary->inspection_count,
                    'safety_talk_count' => (int) $summary->safety_talk_count,
                    'resolution_count' => (int) $summary->resolution_count,
                    'total_points' => (int) $summary->total_points,
                ],
                'conversion' => [
                    'type' => $isHse ? 'hse_target' : 'reward',
                    'target_met' => $targetMet,
                    'target_met_label' => $targetMetLabel,
                    'reward_eligible' => $rewardEligible,
                    'reward' => $primaryReward,
                    'items' => $conversions->map(fn (KonversiPoinSap $conversion): array => [
                        'id' => $conversion->id,
                        'aturan_konversi_id' => $conversion->aturan_konversi_id,
                        'kategori' => $conversion->aturanKonversi?->kategori ?? ($isHse ? 'HSE' : 'NON_HSE'),
                        'poin_saat_konversi' => (int) $conversion->poin_saat_konversi,
                        'ambang_saat_konversi' => (int) $conversion->ambang_saat_konversi,
                        'keterangan' => $conversion->keterangan,
                        'dikonversi_at' => $conversion->dikonversi_at?->toIso8601String(),
                    ])->values()->all(),
                ],
                'calculated_at' => $summary->calculated_at ? $summary->calculated_at->toIso8601String() : null,
            ],
        ], 200);
    }
}
