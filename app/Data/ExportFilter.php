<?php

namespace App\Data;

use Carbon\Carbon;

final readonly class ExportFilter
{
    public string $type;
    public ?string $startDate;
    public ?string $endDate;
    public ?int $departmentId;
    public ?string $status;

    /**
     * @param  array<string, mixed>  $criteria
     */
    public function __construct(string $type, array $criteria = [])
    {
        $this->type = $type;
        $this->startDate = self::stringOrNull($criteria, 'start_date');
        $this->endDate = self::stringOrNull($criteria, 'end_date');
        $dept = self::stringOrNull($criteria, 'department_id');
        $this->departmentId = $dept !== null ? (int) $dept : null;
        $this->status = self::stringOrNull($criteria, 'status');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $type, array $data): self
    {
        return new self($type, $data);
    }

    public function startCarbon(): ?Carbon
    {
        return $this->startDate ? Carbon::parse($this->startDate)->startOfDay() : null;
    }

    public function endCarbon(): ?Carbon
    {
        return $this->endDate ? Carbon::parse($this->endDate)->endOfDay() : null;
    }

    public function hasInvertedDateRange(): bool
    {
        return $this->startDate !== null
            && $this->endDate !== null
            && $this->endDate < $this->startDate;
    }

    /**
     * @return array<string, mixed>
     */
    public function toQueryParams(): array
    {
        return array_filter([
            'data_type' => $this->type,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'department_id' => $this->departmentId,
            'status' => $this->status,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toViewArray(): array
    {
        return [
            'start_date' => $this->startDate ?? '',
            'end_date' => $this->endDate ?? '',
            'department_id' => $this->departmentId !== null ? (string) $this->departmentId : '',
            'status' => $this->status ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toAuditFilters(): array
    {
        return [
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'department_id' => $this->departmentId,
            'status' => $this->status,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function stringOrNull(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return ($value !== null && $value !== '') ? (string) $value : null;
    }
}
