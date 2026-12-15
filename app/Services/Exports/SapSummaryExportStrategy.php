<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\SapMonthlySummary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SapSummaryExportStrategy extends AbstractExportStrategy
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
            $query->whereDate('period', '>=', $start->copy()->startOfMonth()->toDateString());
        }
        if ($end = $filter->endCarbon()) {
            $query->whereDate('period', '<=', $end->copy()->startOfMonth()->toDateString());
        }

        $this->applyDepartment($query, 'department_id', $filter);

        if ($filter->status === 'target_met') {
            $query->where('target_met', true);
        } elseif ($filter->status === 'target_not_met') {
            $query->where('target_met', false);
        } elseif ($filter->status === 'reward_eligible') {
            $query->where('reward_eligible', true);
        }

        return $query;
    }

    protected function sheetName(): string
    {
        return 'Data SAP';
    }

    protected function headers(): array
    {
        return [
            'No', 'Periode', 'Nama Karyawan', 'Departemen', 'Kategori Unit',
            'Laporan Bahaya', 'Inspeksi Harian', 'Safety Talk', 'Resolusi Temuan',
            'Total Poin SAP', 'Status Target HSE', 'Status Reward',
        ];
    }

    protected function fetchRecords(ExportFilter $filter): Collection
    {
        return $this->query($filter)
            ->with(['user:id,name', 'department:id,name', 'eligibleReward:id,name'])
            ->orderByDesc('period')
            ->orderByDesc('total_points')
            ->get();
    }

    protected function formatRecord(int $number, mixed $record): array
    {
        /** @var SapMonthlySummary $record */
        $targetStatus = match ($record->target_met) {
            true => 'Tercapai',
            false => 'Belum Tercapai',
            default => '-',
        };

        $rewardStatus = $record->reward_eligible
            ? ($record->eligibleReward?->name ?? 'Layak Reward')
            : 'Belum Layak';

        return [
            $number,
            optional($record->period)->format('Y-m') ?? '-',
            $record->user?->name ?? '-',
            $record->department?->name ?? '-',
            $record->is_hse_snapshot ? 'HSE' : 'Non-HSE',
            (int) $record->hazard_count,
            (int) $record->inspection_count,
            (int) $record->safety_talk_count,
            (int) $record->resolution_count,
            (int) $record->total_points,
            $targetStatus,
            $rewardStatus,
        ];
    }
}
