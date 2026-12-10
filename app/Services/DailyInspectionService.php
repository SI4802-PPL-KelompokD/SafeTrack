<?php

namespace App\Services;

use App\Models\DailyInspection;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class DailyInspectionService
{
    /** Fondasi hak akses: dipakai kartu, daftar, detail, dan foto. */
    public function visibleTo(User $user): Builder
    {
        $query = DailyInspection::query();

        return $user->can('manage-administration')
            ? $query
            : $query->where('inspector_id', $user->id);
    }

    /** 4 kartu. Sengaja tanpa filter (KP-07). */
    public function summary(User $user): array
    {
        $counts = $this->visibleTo($user)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'total'     => (int) $counts->sum(),
            'submitted' => (int) ($counts['submitted'] ?? 0),
            'reviewed'  => (int) ($counts['reviewed'] ?? 0),
            'closed'    => (int) ($counts['closed'] ?? 0),
        ];
    }

    public function paginate(User $user, array $filters = []): LengthAwarePaginator
    {
        return $this->visibleTo($user)
            ->with(['inspector:id,name', 'workArea:id,name', 'shift:id,name'])
            ->withCount(['answers as findings_count' => fn ($q) => $q->where('answer', 'no')])
            ->when($filters['work_area_id'] ?? null, fn ($q, $v) => $q->where('work_area_id', $v))
            ->when($filters['shift_id'] ?? null, fn ($q, $v) => $q->where('shift_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '<=', $v))
            ->latest('inspection_date')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();
    }

    /** findOrFail: milik orang lain dan ID tidak ada sama-sama 404 (A5, A8). */
    public function findForDetail(User $user, int $id): DailyInspection
    {
        return $this->visibleTo($user)
            ->with([
                'inspector:id,name,department_id',
                'department:id,name',
                'workArea:id,name',
                'shift:id,name',
                'reviewer:id,name',
                'answers.photos',
                'answers.findings.pic:id,name',
                'answers.findings.photos',
            ])
            ->findOrFail($id);
    }
}