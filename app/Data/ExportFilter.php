<?php

namespace App\Data;

use Carbon\Carbon;

final readonly class ExportFilter
{
    public function __construct(
        public string $type,
        public ?string $startDate = null,
        public ?string $endDate = null,
        public ?int $departmentId = null,
        public ?string $status = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $type, array $data): self
    {
        $start = isset($data['start_date']) && $data['start_date'] !== '' ? (string) $data['start_date'] : null;
        $end = isset($data['end_date']) && $data['end_date'] !== '' ? (string) $data['end_date'] : null;
        $dept = isset($data['department_id']) && $data['department_id'] !== '' ? (int) $data['department_id'] : null;
        $status = isset($data['status']) && $data['status'] !== '' ? (string) $data['status'] : null;

        return new self($type, $start, $end, $dept, $status);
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
}
