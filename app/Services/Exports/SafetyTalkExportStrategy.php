<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\SafetyTalk;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class SafetyTalkExportStrategy implements ExportStrategyInterface
{
    public function key(): string
    {
        return 'safety_talks';
    }

    public function metadata(): array
    {
        return [
            'label' => 'Safety Talk',
            'short_label' => 'Safety Talk',
            'description' => 'Data kegiatan dan materi Safety Talk beserta departemen, jadwal pelaksanaan, pembuat, dan status.',
            'statuses' => [
                'draft' => 'Draft',
                'published' => 'Dipublikasikan (Published)',
                'archived' => 'Diarsipkan (Archived)',
            ],
        ];
    }

    public function query(ExportFilter $filter): Builder
    {
        $query = SafetyTalk::query();
        $dateExpr = DB::raw('COALESCE(held_at, published_at, created_at)');

        if ($start = $filter->startCarbon()) {
            $query->where($dateExpr, '>=', $start);
        }
        if ($end = $filter->endCarbon()) {
            $query->where($dateExpr, '<=', $end);
        }
        if ($filter->departmentId !== null) {
            $query->where('department_id', $filter->departmentId);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }

        return $query;
    }

    public function buildDataset(ExportFilter $filter, string $timestamp): array
    {
        $records = $this->query($filter)
            ->orderByDesc(DB::raw('COALESCE(held_at, published_at, created_at)'))
            ->orderByDesc('id')
            ->get();

        $departmentNames = DB::table('departments')->pluck('name', 'id');
        $userNames = DB::table('users')->pluck('name', 'id');
        $attendeeCounts = DB::table('safety_talk_attendees')
            ->selectRaw('safety_talk_id, COUNT(*) as total')
            ->groupBy('safety_talk_id')
            ->pluck('total', 'safety_talk_id');

        $rows = [];
        foreach ($records as $index => $talk) {
            $heldDate = $talk->held_at ?? $talk->published_at ?? $talk->created_at;
            $statusLabel = match ((string) $talk->status) {
                'draft' => 'Draft',
                'published' => 'Dipublikasikan',
                'archived' => 'Diarsipkan',
                default => ucfirst((string) $talk->status),
            };

            $rows[] = [
                $index + 1,
                $heldDate ? Carbon::parse($heldDate)->format('Y-m-d H:i') : '-',
                $talk->topic ?? '-',
                $departmentNames[$talk->department_id] ?? '-',
                $userNames[$talk->created_by] ?? '-',
                (int) ($attendeeCounts[$talk->id] ?? 0),
                $statusLabel,
            ];
        }

        return [
            'sheet_name' => 'Safety Talk',
            'filename' => "safetrack_safety_talks_{$timestamp}.xlsx",
            'headers' => [
                'No', 'Tanggal Pelaksanaan', 'Topik Safety Talk',
                'Departemen', 'Dibuat Oleh', 'Jumlah Peserta', 'Status',
            ],
            'rows' => $rows,
        ];
    }
}
