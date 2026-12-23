<?php

namespace Database\Seeders;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\SafetyTalk;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\NikCodeService;
use App\Services\SapCalculationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class Pbi23SapSeeder extends Seeder
{
    public const MONTH = '2026-12-01';

    public function run(): void
    {
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'safetrack_dusk'
            || DB::scalar('SELECT DATABASE()') !== 'safetrack_dusk') {
            throw new RuntimeException('Data contoh ST-27 hanya untuk safetrack_dusk.');
        }

        DB::transaction(function (): void {
            if (User::withTrashed()->doesntExist()) {
                $this->call(DemoSeeder::class);
            }
            $admin = User::where('username', 'admin')->firstOrFail();
            $calculator = app(SapCalculationService::class);
            foreach (['budi' => 'Budi Santoso', 'sari' => 'Sari Utami'] as $key => $name) {
                if (User::withTrashed()->where('username', 'st27_'.$key)->exists()) {
                    continue;
                }
                $employee = $this->employee($key, $name);
                Model::withoutEvents(function () use ($key, $employee, $admin): void {
                    if ($key === 'budi') {
                        $this->fourSources($employee, $admin);
                    } else {
                        $this->report($employee);
                    }
                });
                $calculator->calculateForUser($employee, self::MONTH);
            }

            $andi = User::whereIn('username', ['andi_ops', 'st27_andi'])->where('role', 'employee')
                ->where('is_active', true)->first() ?? $this->employee('andi', 'Andi Pratama');
            if (! $andi->sapMonthlySummaries()->where('period', self::MONTH)->exists()
                && ! $andi->sapEntries()->where('period', self::MONTH)->exists()) {
                $calculator->calculateForUser($andi, self::MONTH);
            }
        });
    }

    public function employee(string $key, string $name): User
    {
        $username = 'st27_'.$key;
        $employee = User::factory()->create([
            'username' => $username,
            'name' => $name,
            'email' => $username.'@safetrack.test',
            'department_id' => Department::where('code', 'OPS')->firstOrFail()->id,
            'password' => 'DemoOnly!2026',
        ]);
        DB::table('nik')->where('id', $employee->employee_registry_id)->update([
            'nik' => app(NikCodeService::class)->next('EMP'),
            'full_name' => $name,
        ]);

        return $employee;
    }

    public function report(User $employee, string $time = '2026-12-05 03:00:00'): HazardReport
    {
        return HazardReport::factory()->open()->create([
            'reporter_id' => $employee->id, 'reported_at' => $time, 'verified_at' => $time,
            'title' => 'Jalur evakuasi terhalang material',
            'description' => 'Tumpukan material menghalangi pintu keluar.',
            'immediate_action' => 'Pasang tanda peringatan.',
        ]);
    }

    public function inspection(User $employee, string $date = '2026-12-05', string $status = 'reviewed'): DailyInspection
    {
        return DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $employee->id, 'department_id' => $employee->department_id,
            'work_area_id' => WorkArea::firstOrFail()->id, 'shift_id' => Shift::firstOrFail()->id,
            'inspection_date' => $date,
            'status' => $status,
            'reviewed_at' => in_array($status, ['reviewed', 'closed'], true) ? $date.' 08:00:00' : null,
        ]);
    }

    public function submission(HazardReport $report, User $employee, string $submittedAt): HazardResolution
    {
        return $report->resolutions()->create([
            'submitted_by' => $employee->id, 'department_id' => $employee->department_id,
            'client_request_id' => (string) Str::uuid(), 'status' => HazardResolution::STATUS_PENDING,
            'description' => 'Material sudah dipindahkan dari jalur evakuasi.',
            'submitted_at' => $submittedAt,
        ]);
    }

    public function fourSources(User $employee, User $admin): void
    {
        $report = $this->report($employee);
        $this->inspection($employee);
        SafetyTalk::factory()->byUser($employee)->heldOn('2026-12-05')->verified($admin)->create([
            'topic' => 'Akses jalur evakuasi', 'content' => 'Pastikan jalur evakuasi bebas dari material.',
            'verified_at' => '2026-12-05 06:00:00', 'published_at' => '2026-12-05 06:00:00',
        ]);
        $this->submission($report, $employee, '2026-12-06 03:00:00')->update([
            'status' => HazardResolution::STATUS_ACCEPTED, 'reviewed_by' => $admin->id,
            'reviewed_at' => '2026-12-07 03:00:00',
        ]);
        $report->update(['status' => HazardReport::STATUS_CLOSED, 'closed_at' => '2026-12-07 03:00:00']);
    }
}
