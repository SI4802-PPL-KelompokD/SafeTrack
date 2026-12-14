<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Department extends Model
{
    protected $table = 'departments';

    protected $fillable = [
        'code',
        'name',
        'is_hse',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_hse' => 'boolean',
            'is_active' => 'boolean',
            'is_referenced' => 'boolean',
        ];
    }

    public function employeeRegistries(): HasMany
    {
        return $this->hasMany(EmployeeRegistry::class, 'department_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'department_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Daftar pasangan [table, column] yang merujuk ke tabel departments.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function getReferencePairs(): array
    {
        return [
            ['users', 'department_id'],
            [self::resolveTable('nik', 'employee_registry'), 'department_id'],
            [self::resolveTable('area_kerja', 'work_areas'), 'department_id'],
            ['hazard_reports', 'reporter_department_id'],
            ['hazard_reports', 'repair_department_id'],
            [self::resolveTable('penyelesaian', 'hazard_resolutions'), 'department_id'],
            [self::resolveTable('daily_inspection', 'daily_inspections'), 'department_id'],
            [self::resolveTable('safety_talk', 'safety_talks'), 'department_id'],
            [self::resolveTable('history_sap', 'sap_monthly_summaries'), 'department_id'],
        ];
    }

    /**
     * Memeriksa apakah departemen sedang dirujuk oleh tabel lain.
     */
    public function isReferenced(): bool
    {
        if (array_key_exists('is_referenced', $this->attributes)) {
            return (bool) $this->attributes['is_referenced'];
        }

        foreach (static::getReferencePairs() as [$table, $column]) {
            if (self::tableHasColumn($table, $column) && DB::table($table)->where($column, $this->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scope untuk menyertakan flag `is_referenced` tanpa N+1 query.
     */
    public function scopeWithIsReferenced(Builder $query): Builder
    {
        $subqueries = [];
        $seen = [];

        foreach (static::getReferencePairs() as [$table, $column]) {
            $key = "{$table}.{$column}";
            if (isset($seen[$key]) || ! self::tableHasColumn($table, $column)) {
                continue;
            }
            $seen[$key] = true;
            $subqueries[] = "EXISTS (SELECT 1 FROM `{$table}` WHERE `{$table}`.`{$column}` = `departments`.`id`)";
        }

        $expression = empty($subqueries)
            ? 'departments.*, false as is_referenced'
            : 'departments.*, (' . implode(' OR ', $subqueries) . ') as is_referenced';

        return $query->selectRaw($expression);
    }

    private static function resolveTable(string $primary, string $fallback): string
    {
        return Schema::hasTable($primary) ? $primary : $fallback;
    }

    private static function tableHasColumn(string $table, string $column): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }
}
