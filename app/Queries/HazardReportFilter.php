<?php

namespace App\Queries;

use App\Models\HazardReport;
use Illuminate\Database\Eloquent\Builder;

/** Filter daftar Laporan Bahaya (PBI-12). */
class HazardReportFilter extends ListingFilter
{
    protected array $searchColumns = ['title', 'location'];

    protected string $personRelation = 'reporter';

    protected string $codePrefix = 'HZ';

    protected string $dateColumn = 'reported_at';

    public function apply(Builder $query, array $filters): Builder
    {
        return parent::apply($query, $filters)
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $this->whereDisplayStatus($q, $status))
            ->when($filters['department_id'] ?? null, fn (Builder $q, $id) => $q->where('reporter_department_id', $id));
    }

    /** Laporan dengan pengajuan penyelesaian tertunda ditampilkan sebagai "Menunggu Verifikasi". */
    private function whereDisplayStatus(Builder $query, string $status): void
    {
        if ($status === HazardReport::STATUS_PENDING) {
            $query->where(fn (Builder $reports) => $reports->where('status', $status)
                ->orWhere(fn (Builder $awaitingReview) => $awaitingReview
                    ->whereIn('status', HazardReport::RESOLVABLE_STATUSES)
                    ->whereNull('deleted_at')
                    ->whereHas('pendingResolutions')));

            return;
        }

        $query->where('status', $status)
            ->when(in_array($status, HazardReport::RESOLVABLE_STATUSES, true), fn (Builder $reports) => $reports
                ->where(fn (Builder $matching) => $matching
                    ->whereNotNull('deleted_at')
                    ->orWhereDoesntHave('pendingResolutions')));
    }
}
