<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyInspection extends Model
{
    protected $table = 'daily_inspection';

    protected $guarded = ['id'];

    public function answers()
    {
        return $this->hasMany(InspectionAnswer::class);
    }

    public function inspector()
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function workArea()
    {
        return $this->belongsTo(WorkArea::class, 'work_area_id');
    }

    public const STATUS_LABELS = [
        'submitted' => 'Menunggu Review',
        'reviewed' => 'Direview',
        'closed' => 'Selesai',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }

    
    public function department() {
        return $this->belongsTo(Department::class); }
    public function reviewer()   { return $this->belongsTo(User::class, 'reviewed_by'); 
    }
}
