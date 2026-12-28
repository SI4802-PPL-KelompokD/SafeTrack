<?php

namespace App\Queries;

use Illuminate\Database\Eloquent\Builder;

/** Filter daftar Safety Talk (PBI-20). */
class SafetyTalkFilter extends ListingFilter
{
    protected array $searchColumns = ['topic'];

    protected string $personRelation = 'creator';

    protected string $codePrefix = 'ST';

    protected string $dateColumn = 'held_at';

    public function apply(Builder $query, array $filters): Builder
    {
        return parent::apply($query, $filters)
            ->when(($filters['status'] ?? null) === 'verified', fn (Builder $q) => $q->verified())
            ->when(($filters['status'] ?? null) === 'pending', fn (Builder $q) => $q->pending());
    }
}
