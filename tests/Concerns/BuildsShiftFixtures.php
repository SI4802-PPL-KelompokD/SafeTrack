<?php

namespace Tests\Concerns;

use App\Models\Shift;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait BuildsShiftFixtures
{
    private const OFFICER = 'Budi Santoso';

    private const REASON = 'Penyesuaian jadwal kerja';

    private const ADD_REASON = 'Penambahan shift malam baru';

    private const FAILURE = 'Gagal menyimpan data. Silakan coba lagi.';

    private function shift(string $name = 'Malam', string $start = '19:00', string $end = '21:00', bool $active = true): Shift
    {
        return Shift::create([
            'name' => $name, 'code' => Str::slug($name), 'starts_at' => $start, 'ends_at' => $end, 'is_active' => $active,
        ]);
    }

    private function sevenShifts(): void
    {
        $this->shift('Shift Pagi', '07:00', '10:00');
        $this->shift('Shift Siang', '10:00', '14:00');
        $this->shift('Shift Nonaktif Uji', '18:00', '22:00', false);
        $this->shift('Shift Malam Reguler', '22:00', '06:00');
        $this->shift('Shift Sore', '14:00', '18:00');
        $this->shift('Shift Cadangan', '06:00', '08:00', false);
        $this->assertDatabaseCount('shift', 7);
    }

    private function assertShiftHistory(int $id, int $actor): void
    {
        $logs = DB::table('audit_logs')->where('entity_type', Shift::class)
            ->where('entity_id', $id)->orderBy('id')->get();

        $this->assertSame(['shift.created', 'shift.updated', 'shift.status_changed', 'shift.status_changed'], $logs->pluck('action')->all());
        $this->assertNull($logs[0]->before_values);
        foreach ($logs as $index => $log) {
            $this->assertSame($actor, $log->actor_id);
            $this->assertNotNull($log->created_at);
            $after = json_decode($log->after_values, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(self::OFFICER, $after['admin_name']);
            $this->assertSame($index === 0 ? self::ADD_REASON : self::REASON, $after['action_reason']);
            $this->assertSame($index === 0 ? 'Malam' : 'Malam Baru', $after['name']);
            $this->assertSame($index !== 2, $after['is_active']);
            if ($index > 0) {
                $before = json_decode($log->before_values, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($index === 1 ? 'Malam' : 'Malam Baru', $before['name']);
                $this->assertSame($index !== 3, $before['is_active']);
            }
        }
    }
}
