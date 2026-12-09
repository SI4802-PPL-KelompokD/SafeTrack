<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InspectionFinding extends Model
{
    public const STATUS_LABELS = [
        'open' => 'Open',
        'in_progress' => 'Proses',
        'closed' => 'Selesai',
    ];

    protected $table = 'detail_daily_inspection';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'due_date' => 'date',
        ];
    }

    public function answer(): BelongsTo
    {
        return $this->belongsTo(InspectionAnswer::class, 'inspection_answer_id');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /**
     * Temuan hanya boleh ditindaklanjuti karyawan (bukan Admin) dari departemen PIC yang ditugaskan pada inspeksi.
     */
    public function isAssignedToDepartmentOf(User $user): bool
    {
        $departmentId = $this->answer?->dailyInspection?->department_id;

        return ! $user->isAdmin()
            && $departmentId !== null
            && (int) $user->department_id === (int) $departmentId;
    }
}
