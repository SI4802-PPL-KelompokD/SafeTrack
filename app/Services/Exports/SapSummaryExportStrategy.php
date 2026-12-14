<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\SapMonthlySummary;
use Illuminate\Database\Eloquent\Builder;

class SapSummaryExportStrategy implements ExportStrategyInterface
{
    public function key(): string
    {
        return 'sap_summaries';
    }

    public function metadata(): array
    {
        return [
            'label' => 'Data SAP (Pencapaian Bulanan)',
            'short_label' => 'Data SAP',
            'description' => 'Rekapitulasi poin SAP bulanan karyawan, jumlah aktivitas, status target HSE, dan kelayakan reward.',
            'statuses' => [
                'target_met' => 'Target HSE Tercapai',
                'target_not_met' => 'Target HSE Belum Tercapai',
                'reward_eligible' => 'Layak Reward',
            ],
        ];
    }

    public function query(ExportFilter $filter): Builder
    {
        $query = SapMonthlySummary::query();

        if ($start = $filter->startCarbon()) {
            $monthStart = $start->copy()->startOfMonth();
            $query->whereDate('period', '>=', $monthStart->toDateString());
        }
        if ($end = $filter->endCarbon()) {
            $monthEnd = $end->copy()->startOfMonth();
            $query->whereDate('period', '<=', $monthEnd->toDateString());
        }
        if ($filter->departmentId !== null) {
            $query->where('department_id', $filter->departmentId);
        }

        if ($filter->status === 'target_met') {
            $query->where('target_met', true);
        } elseif ($filter->status === 'target_not_met') {
            $query->where('target_met', false);
        } elseif ($filter->status === 'reward_eligible') {
            $query->where('reward_eligible', true);
        }

        return $query;
    }

    public function buildDataset(ExportFilter $filter, string $timestamp): array
    {
        $records = $this->query($filter)
            ->with(['user:id,name', 'department:id,name', 'eligibleReward:id,name'])
            ->orderByDesc('period')
            ->orderByDesc('total_points')
            ->get();

        $rows = [];
        foreach ($records as $index => $summary) {
            $rows[] = $this->formatRow($index + 1, $summary);
        }

        return [
            'sheet_name' => 'Data SAP',
            'filename' => "safetrack_sap_summaries_{$timestamp}.xlsx",
            'headers' => [
                'No', 'Periode', 'Nama Karyawan', 'Departemen', 'Kategori Unit',
                'Laporan Bahaya', 'Inspeksi Harian', 'Safety Talk', 'Resolusi Temuan',
                'Total Poin SAP', 'Status Target HSE', 'Status Reward',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function formatRow(int $number, SapMonthlySummary $summary): array
    {
        $targetStatus = match ($summary->target_met) {
            true => 'Tercapai',
            false => 'Belum Tercapai',
            default => '-',
        };

        $rewardStatus = $summary->reward_eligible
            ? ($summary->eligibleReward?->name ?? 'Layak Reward')
            : 'Belum Layak';

        return [
            $number,
            optional($summary->period)->format('Y-m') ?? '-',
            $summary->user?->name ?? '-',
            $summary->department?->name ?? '-',
            $summary->is_hse_snapshot ? 'HSE' : 'Non-HSE',
            (int) $summary->hazard_count,
            (int) $summary->inspection_count,
            (int) $summary->safety_talk_count,
            (int) $summary->resolution_count,
            (int) $summary->total_points,
            $targetStatus,
            $rewardStatus,
        ];
    }
}
