<?php

namespace Tests\Feature;

use App\Jobs\CalculateSapForUserJob;
use App\Models\HazardReport;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class Pbi15HazardResolutionConcurrencyTest extends TestCase
{
    public function test_ts15_03_tc15_07_concurrent_verification_by_another_admin_is_forbidden(): void
    {
        $this->assertOnlyOneConcurrentRequestCanVerify(true, '403');
    }

    public function test_ts15_04_tc15_08_concurrent_verification_by_same_admin_cannot_overwrite_decision(): void
    {
        $this->assertOnlyOneConcurrentRequestCanVerify(false, '422');
    }

    private function assertOnlyOneConcurrentRequestCanVerify(bool $differentAdmins, string $loserStatus): void
    {
        Bus::fake([CalculateSapForUserJob::class]);
        $firstAdmin = User::factory()->create(['role' => 'admin']);
        $secondAdmin = $differentAdmins ? User::factory()->create(['role' => 'admin']) : $firstAdmin;
        $submitter = User::factory()->create(['role' => 'employee']);
        $report = HazardReport::factory()->open()->create();
        $resolution = $report->resolutions()->create([
            'submitted_by' => $submitter->id,
            'department_id' => $submitter->department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => '',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
        $workers = [];
        $connection = DB::connection();

        try {
            $connection->beginTransaction();
            HazardReport::query()->lockForUpdate()->findOrFail($report->id);

            $actors = ['accepted' => $firstAdmin, 'rejected' => $secondAdmin];
            foreach ($actors as $decision => $admin) {
                $workers[$decision] = $this->startRequest(
                    $admin->id,
                    route('hazards.resolutions.verify', [$report, $resolution], false),
                    $decision,
                );
            }

            $deadline = microtime(true) + 8;
            do {
                $waiting = collect($connection->select('SHOW FULL PROCESSLIST'))
                    ->filter(fn (object $process): bool => $process->db === 'safetrack_test'
                        && str_contains(strtolower($process->Info ?? ''), 'from `hazard_reports`')
                        && str_contains(strtolower($process->Info ?? ''), 'for update'))
                    ->count();
                if ($waiting >= 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);

            $this->assertSame(2, $waiting, 'Both verification requests must reach the MySQL row lock.');
            $connection->rollBack();

            $statuses = [];
            foreach ($workers as $decision => $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $statuses[$decision] = trim($worker->getOutput());
            }

            $this->assertEqualsCanonicalizing(['302', $loserStatus], array_values($statuses));
            $winningDecision = array_search('302', $statuses, true);
            $winner = $actors[$winningDecision];
            $this->assertSame($winningDecision, $resolution->refresh()->status);
            $this->assertSame($winningDecision, $resolution->review_notes);
            $this->assertSame($winner->id, $resolution->reviewed_by);
            $this->assertSame($winner->id, $report->refresh()->assigned_admin_id);
            $this->assertSame('open', $report->status);
            $this->assertSame(1, DB::table('audit_logs')->where([
                'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'claim',
            ])->count());
            $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => $report->id]);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
            DB::table('audit_logs')->where('entity_type', 'hazard_report')->where('entity_id', $report->id)->delete();
            $resolution->delete();
            $report->forceDelete();
            foreach (collect([$firstAdmin, $secondAdmin, $submitter, $report->reporter])->unique('id') as $user) {
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }
        }
    }

    private function startRequest(int $adminId, string $path, string $decision): Process
    {
        $workerCode = <<<'WORKER'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            if (!$app->environment('testing') || config('database.connections.mysql.database') !== 'safetrack_test') {
                throw new \RuntimeException('Expected safetrack_test.');
            }
            \Illuminate\Support\Facades\Bus::fake([\App\Jobs\CalculateSapForUserJob::class]);
            $request = \Illuminate\Http\Request::create($argv[2], 'PATCH', [
                'decision' => $argv[3],
                'review_notes' => $argv[3],
            ], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $app->instance('request', $request);
            \Illuminate\Support\Facades\Auth::setUser(\App\Models\User::findOrFail($argv[1]));
            $response = $kernel->handle($request);
            echo $response->getStatusCode();
            $kernel->terminate($request, $response);
            WORKER;

        $process = new Process([PHP_BINARY, '-r', $workerCode, (string) $adminId, $path, $decision], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'safetrack_test',
            'DB_URL' => '',
            'SESSION_DRIVER' => 'array',
        ], timeout: 20);
        $process->start();

        return $process;
    }
}
