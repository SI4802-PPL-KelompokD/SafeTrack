<?php

namespace App\Observers;

use App\Jobs\CalculateSapForUserJob;
use App\Support\IdFormat;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** @template T of Model */
abstract class SapActivityObserver
{
    protected const SAP_FIELDS = [];

    protected const TRIGGER = '';

    /**
     * @param  T  $source
     * @return array<int, CarbonInterface> Tanggal aktivitas per karyawan.
     */
    abstract protected function recipients(Model $source): array;

    /** @param T $source */
    public function created(Model $source): void
    {
        $this->schedule($source);
    }

    /** @param T $source */
    public function updated(Model $source): void
    {
        if (! $source->wasChanged(static::SAP_FIELDS)) {
            return;
        }

        // Perpindahan bulan atau pemilik juga membatalkan poin pada rekap lama.
        $previous = $source->newInstance()->setRawAttributes($source->getRawOriginal());
        $this->schedule($previous, $source);
    }

    /** @param T $source */
    public function deleted(Model $source): void
    {
        $this->schedule($source);
    }

    /** @param T ...$sources */
    private function schedule(Model ...$sources): void
    {
        $snapshots = array_map(static fn (Model $source): Model => clone $source, $sources);

        DB::afterCommit(function () use ($snapshots): void {
            $jobs = [];
            foreach ($snapshots as $snapshot) {
                $jobs += rescue(fn (): array => $this->jobsFor($snapshot), []);
            }

            foreach ($jobs as $job) {
                $job->enqueue();
            }
        });
    }

    /**
     * @param  T  $snapshot
     * @return array<string, CalculateSapForUserJob>
     */
    private function jobsFor(Model $snapshot): array
    {
        $jobs = [];
        foreach ($this->recipients($snapshot) as $userId => $date) {
            $period = $date->copy()->timezone(IdFormat::TZ)->format('Y-m-01');
            $jobs[$userId.':'.$period] = new CalculateSapForUserJob($userId, static::TRIGGER, $period);
        }

        return $jobs;
    }
}
