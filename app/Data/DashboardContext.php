<?php

namespace App\Data;

use App\Models\User;
use App\Services\DashboardService;
use Carbon\Carbon;

final readonly class DashboardContext
{
    public User $user;
    public string $roleType;
    public bool $isAdmin;
    public bool $isHseEmployee;
    public Carbon $now;
    public Carbon $startOfMonth;
    public Carbon $endOfMonth;
    public string $periodDate;
    public string $periodLabel;

    public function __construct(User $user, string $roleType, ?Carbon $now = null)
    {
        $current = ($now ?? Carbon::now())->copy();
        $startOfMonth = $current->copy()->startOfMonth();

        $this->user = $user;
        $this->roleType = $roleType;
        $this->isAdmin = $roleType === DashboardService::ROLE_ADMIN;
        $this->isHseEmployee = $roleType === DashboardService::ROLE_HSE_EMPLOYEE;
        $this->now = $current;
        $this->startOfMonth = $startOfMonth;
        $this->endOfMonth = $current->copy()->endOfMonth();
        $this->periodDate = $startOfMonth->format('Y-m-01');
        $this->periodLabel = self::formatIndonesian($current, 'F Y');
    }

    public static function create(User $user, string $roleType, ?Carbon $now = null): self
    {
        return new self($user, $roleType, $now);
    }

    public static function formatIndonesian(Carbon $date, string $format): string
    {
        $localized = $date->copy();
        $localized->locale('id');

        return $localized->translatedFormat($format);
    }
}
