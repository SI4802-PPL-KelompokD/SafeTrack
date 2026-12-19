<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Throwable;

class SapCalculationLog extends Model
{
    public const MANUAL_REFRESH = 'manual_refresh';

    protected $table = 'sap_log_perhitungan';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'processed_count' => 'integer',
        ];
    }

    /** @param array{trigger_type: string, period: string, user_id?: int, triggered_by?: int} $context */
    public static function recordFailure(array $context, Throwable $exception): void
    {
        Log::error('Perhitungan SAP gagal.', $context + ['exception' => $exception]);

        rescue(static fn (): self => self::create($context + [
            'status' => 'failed',
            'error_message' => mb_substr($exception->getMessage(), 0, 1000),
        ]));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
