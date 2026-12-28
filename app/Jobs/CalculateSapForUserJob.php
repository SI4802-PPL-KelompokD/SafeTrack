<?php

namespace App\Jobs;

use App\Models\SapCalculationLog;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class CalculateSapForUserJob implements ShouldQueue
{
    use Queueable;

    /**
     * UC-25: Job latar belakang untuk menghitung poin SAP karyawan
     * setelah data sumber (hazard, inspeksi, safety talk, resolusi) berubah.
     *
     * Alur Alternatif A1: Jika perhitungan gagal, kegagalan dicatat
     * pada log perhitungan dan aksi sumber tidak ikut dibatalkan.
     */
    public function __construct(
        public int $userId,
        public string $triggerType,
        public ?string $period = null,
    ) {}

    public function enqueue(): void
    {
        try {
            Bus::dispatch($this);
        } catch (Throwable $exception) {
            SapCalculationLog::recordFailure($this->logContext(), $exception);
        }
    }

    public function handle(SapCalculationService $sapService): void
    {
        $context = $this->logContext();

        try {
            DB::transaction(function () use ($sapService, $context): void {
                $user = User::query()->lockForUpdate()->find($this->userId);
                if (! $user || $user->role !== 'employee' || ! $user->is_active || ! $user->department_id) {
                    return;
                }

                $sapService->calculateForUser($user, $context['period']);

                SapCalculationLog::create($context + [
                    'status' => 'success',
                    'processed_count' => 1,
                ]);
            });
        } catch (Throwable $exception) {
            SapCalculationLog::recordFailure($context, $exception);
        }
    }

    /** @return array{trigger_type: string, user_id: int, period: string} */
    private function logContext(): array
    {
        return [
            'trigger_type' => $this->triggerType,
            'user_id' => $this->userId,
            'period' => $this->period ?? now(IdFormat::TZ)->format('Y-m-01'),
        ];
    }
}
