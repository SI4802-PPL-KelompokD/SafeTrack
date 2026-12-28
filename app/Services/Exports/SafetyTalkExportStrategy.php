<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\SafetyTalk;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SafetyTalkExportStrategy extends AbstractExportStrategy
{
    /** @var Collection<int, string> */
    private Collection $departmentNames;

    /** @var Collection<int, string> */
    private Collection $userNames;

    /** @var Collection<int, int> */
    private Collection $attendeeCounts;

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
        $this->applyDateRange($query, $dateExpr, $filter);
        $this->applyDepartment($query, 'department_id', $filter);
        $this->applyExactStatus($query, $filter);

        return $query;
    }

    protected function sheetName(): string
    {
        return 'Safety Talk';
    }

    protected function headers(): array
    {
        return [
            'No', 'Tanggal Pelaksanaan', 'Topik Safety Talk',
            'Departemen', 'Dibuat Oleh', 'Jumlah Peserta', 'Status',
        ];
    }

    protected function fetchRecords(ExportFilter $filter): Collection
    {
        $this->departmentNames = DB::table('departments')->pluck('name', 'id');
        $this->userNames = DB::table('users')->pluck('name', 'id');
        $this->attendeeCounts = DB::table('safety_talk_attendees')
            ->selectRaw('safety_talk_id, COUNT(*) as total')
            ->groupBy('safety_talk_id')
            ->pluck('total', 'safety_talk_id');

        return $this->query($filter)
            ->orderByDesc(DB::raw('COALESCE(held_at, published_at, created_at)'))
            ->orderByDesc('id')
            ->get();
    }

    protected function formatRecord(int $number, mixed $record): array
    {
        $heldDate = $record->held_at ?? $record->published_at ?? $record->created_at;
        $statusLabel = match ((string) $record->status) {
            'draft' => 'Draft',
            'published' => 'Dipublikasikan',
            'archived' => 'Diarsipkan',
            default => ucfirst((string) $record->status),
        };

        return [
            $number,
            $heldDate ? Carbon::parse($heldDate)->format('Y-m-d H:i') : '-',
            $record->topic ?? '-',
            $this->departmentNames[$record->department_id] ?? '-',
            $this->userNames[$record->created_by] ?? '-',
            (int) ($this->attendeeCounts[$record->id] ?? 0),
            $statusLabel,
        ];
    }
}
