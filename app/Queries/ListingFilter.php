<?php

namespace App\Queries;

use App\Support\IdFormat;
use Illuminate\Database\Eloquent\Builder;

/** Pencarian kata kunci, kode, dan rentang tanggal yang dipakai daftar Laporan Bahaya dan Safety Talk. */
abstract class ListingFilter
{
    /** @var list<string> Kolom yang dicari dengan kata kunci. */
    protected array $searchColumns;

    /** Relasi yang namanya ikut dicari. */
    protected string $personRelation;

    /** Awalan kode, mis. "HZ" untuk HZ-2026-0012. */
    protected string $codePrefix;

    /** Kolom waktu untuk filter rentang tanggal. */
    protected string $dateColumn;

    /** @param array<string, mixed> $filters */
    public function apply(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['q'] ?? null, fn (Builder $q, string $term) => $this->search($q, $term))
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->where($this->dateColumn, '>=', IdFormat::startOfDayUtc($from)))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->where($this->dateColumn, '<=', IdFormat::endOfDayUtc($to)));
    }

    private function search(Builder $query, string $term): void
    {
        $like = '%'.IdFormat::escapeLike($term).'%';

        $query->where(function (Builder $matches) use ($like, $term) {
            foreach ($this->searchColumns as $column) {
                $matches->orWhere($column, 'like', $like);
            }

            $matches->orWhereHas($this->personRelation, fn (Builder $person) => $person->where('name', 'like', $like));

            // Pencarian kode: "HZ-2026-0012" atau "HZ-12" -> id 12
            if (preg_match('/^'.$this->codePrefix.'-(?:\d{4}-)?0*(\d+)$/i', trim($term), $code)) {
                $matches->orWhere('id', (int) $code[1]);
            }
        });
    }
}
