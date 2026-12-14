<?php

namespace Tests\Feature;

use App\Jobs\CalculateSapForUserJob;
use App\Models\HazardReport;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class Pbi14HazardConcurrencyTest extends TestCase
{
    public function test_ts14_05_tc14_12_only_one_admin_claims_with_concurrent_patch_requests(): void
    {
        Bus::fake([CalculateSapForUserJob::class]);
        $admins = User::factory()->count(2)->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $users = $admins->push($report->reporter);
        $workers = [];
        $connection = DB::connection();
        $workerCode = <<<'WORKER'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            if (!$app->environment('testing') || config('database.connections.mysql.database') !== 'safetrack_test') {
                throw new \RuntimeException('Expected safetrack_test.');
            }
            \Illuminate\Support\Facades\Bus::fake([\App\Jobs\CalculateSapForUserJob::class]);
            $request = \Illuminate\Http\Request::create('/laporan-bahaya/'.$argv[2].'/status', 'PATCH', [
                'status' => 'in_progress',
            ], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $app->instance('request', $request);
            \Illuminate\Support\Facades\Auth::setUser(\App\Models\User::findOrFail($argv[1]));
            $response = $kernel->handle($request);
            echo $response->getStatusCode();
            $kernel->terminate($request, $response);
            WORKER;

        try {
            $connection->beginTransaction();
            HazardReport::query()->lockForUpdate()->findOrFail($report->id);

            foreach ($users->take(2) as $admin) {
                $worker = new Process([PHP_BINARY, '-r', $workerCode, (string) $admin->id, (string) $report->id], base_path(), [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'mysql',
                    'DB_DATABASE' => 'safetrack_test',
                    'DB_URL' => '',
                    'SESSION_DRIVER' => 'array',
                ], timeout: 20);
                $worker->start();
                $workers[$admin->id] = $worker;
            }

            $deadline = microtime(true) + 8;
            do {
                $waiting = collect($connection->select('SHOW FULL PROCESSLIST'))->filter(fn (object $process): bool => $process->db === 'safetrack_test'
                    && str_contains(strtolower($process->Info ?? ''), 'from `hazard_reports`')
                    && str_contains(strtolower($process->Info ?? ''), 'for update'))->count();
                if ($waiting >= 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);

            $diagnostics = array_map(
                fn (Process $worker): string => trim($worker->getOutput().' '.$worker->getErrorOutput()),
                $workers,
            );
            $this->assertSame(2, $waiting, 'Both HTTP requests must reach the MySQL row lock before it is released. '.implode(' | ', $diagnostics));
            $connection->rollBack();

            $statuses = [];
            foreach ($workers as $adminId => $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $statuses[$adminId] = trim($worker->getOutput());
            }

            $this->assertEqualsCanonicalizing(['302', '403'], array_values($statuses));
            $winner = array_search('302', $statuses, true);
            $this->assertSame($winner, $report->refresh()->assigned_admin_id);
            $this->assertSame('in_progress', $report->status);
            $this->assertSame(1, $report->histories()->count());
            $this->assertSame($winner, $report->histories()->sole()->actor_id);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
            $report->histories()->delete();
            DB::table('audit_logs')->where('entity_type', 'hazard_report')->where('entity_id', $report->id)->delete();
            $report->forceDelete();
            foreach ($users as $user) {
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }
        }
    }
}
