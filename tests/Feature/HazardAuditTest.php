<?php

namespace Tests\Feature;

use App\Exceptions\HazardAuditWriteException;
use App\Jobs\CalculateSapForUserJob;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class HazardAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_pages_are_read_only_and_restricted_to_admin_roles(): void
    {
        $this->withoutVite();
        $this->get(route('audit.index'))->assertRedirect(route('login'));
        $this->get(route('audit.show', 1))->assertRedirect(route('login'));

        $hseDepartment = DB::table('departments')->insertGetId(['code' => 'HSE', 'name' => 'HSE']);
        $employee = User::factory()->create(['role' => 'employee']);
        $hseEmployee = User::factory()->create(['role' => 'employee', 'department_id' => $hseDepartment]);

        foreach ([$employee, $hseEmployee] as $user) {
            $this->actingAs($user)->get(route('audit.index'))->assertForbidden();
            $this->get(route('audit.show', 1))->assertForbidden();
            $this->get(route('hazards.index'))->assertOk()->assertDontSee('Jejak Audit');
        }

        foreach (['admin', 'super_admin'] as $role) {
            $admin = User::factory()->create(['role' => $role]);
            $this->actingAs($admin)->get(route('audit.index'))
                ->assertOk()->assertSee('Belum ada catatan audit.')->assertSee(route('audit.index'));
            $this->get(route('audit.show', 1))->assertNotFound();
            $this->put(route('audit.show', 1))->assertMethodNotAllowed();
            $this->delete(route('audit.show', 1))->assertMethodNotAllowed();
        }
    }

    public function test_audit_combines_filters_and_paginates_newest_first(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Dewi Auditor']);
        $other = User::factory()->create(['role' => 'admin', 'name' => 'Budi Admin']);
        $base = [
            'actor_id' => $admin->id,
            'action' => 'arsip',
            'entity_type' => 'hazard_report',
            'created_at' => '2026-12-10 17:00:00',
            'before_values' => '{"deleted_at":null}',
            'after_values' => '{"deleted_at":"2026-12-10 17:00:00"}',
        ];

        foreach (range(101, 116) as $id) {
            DB::table('audit_logs')->insert(['entity_id' => $id] + $base);
        }

        $this->insertAudit($base, 201, ['created_at' => '2026-12-10 16:59:59']);
        $this->insertAudit($base, 202, ['action' => 'tambah']);
        $this->insertAudit($base, 203, ['actor_id' => $other->id]);
        $hiddenId = $this->insertAudit($base, 204, ['entity_type' => 'daily_inspection']);

        $filters = ['q' => 'Dewi', 'action' => 'hapus', 'date' => '2026-12-11'];
        $this->actingAs($admin)->get(route('audit.index', $filters))->assertOk()
            ->assertViewHas('logs', fn ($logs) => $logs->pluck('entity_id')->map(fn ($id) => (int) $id)->all() === range(116, 102))
            ->assertSee('Berikutnya')->assertSee('Hapus');
        $this->get(route('audit.index', $filters + ['page' => 2]))->assertOk()
            ->assertSee('Laporan Bahaya #101')->assertDontSee('Laporan Bahaya #102')->assertSee('action=hapus', false);
        $this->get(route('audit.index', ['q' => 'Hapus']))->assertOk()->assertSee('Laporan Bahaya #116');
        $this->get(route('audit.index', ['q' => '116']))->assertOk()
            ->assertSee('Laporan Bahaya #116')->assertDontSee('Laporan Bahaya #115');
        $this->get(route('audit.index', ['q' => 'Tidak ada']))->assertOk()->assertSee('Data tidak ditemukan.');
        $this->get(route('audit.show', $hiddenId))->assertNotFound();
    }

    public function test_status_change_records_actor_and_values_once(): void
    {
        $this->withoutVite();
        Bus::fake([CalculateSapForUserJob::class]);
        $this->freezeTime();
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();

        $this->actingAs($admin);
        $report->update(['status' => HazardReport::STATUS_IN_PROGRESS]);
        $report->update(['status' => HazardReport::STATUS_IN_PROGRESS]);

        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'entity_type' => 'hazard_report',
            'entity_id' => $report->id,
            'action' => 'ubah',
            'created_at' => now()->toDateTimeString(),
        ]);

        $this->get(route('audit.show', DB::table('audit_logs')->value('id')))
            ->assertOk()->assertSeeInOrder(['Sebelum', 'Sesudah', 'Open', 'Proses']);
    }

    public function test_failed_audit_insert_rolls_back_status_and_soft_delete(): void
    {
        Bus::fake([CalculateSapForUserJob::class]);
        $admin = User::factory()->create(['role' => 'admin']);
        $report = HazardReport::factory()->open()->create();
        $this->actingAs($admin);
        $this->failAuditQueries('insert');

        try {
            $report->update(['status' => HazardReport::STATUS_IN_PROGRESS]);
            $this->fail('Perubahan status seharusnya gagal saat audit gagal disimpan.');
        } catch (HazardAuditWriteException) {
            $this->assertSame(HazardReport::STATUS_OPEN, $report->fresh()->status);
        }

        $this->delete(route('hazards.destroy', $report), ['deletion_reason' => 'Laporan bahaya merupakan duplikat.'])
            ->assertInternalServerError()->assertSee('Aktivitas laporan bahaya gagal disimpan.')
            ->assertDontSee('Simulasi kegagalan audit');
        $this->assertNotSoftDeleted($report);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_audit_load_failure_shows_a_generic_message(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->failAuditQueries('select');

        $this->get(route('audit.index'))->assertInternalServerError()
            ->assertSee('Jejak audit gagal dimuat.')->assertDontSee('Simulasi kegagalan audit');
        $this->get(route('audit.show', 1))->assertInternalServerError()
            ->assertSee('Jejak audit gagal dimuat.')->assertDontSee('Simulasi kegagalan audit');
    }

    public function test_failed_audit_insert_rolls_back_report_creation_and_cleans_up_the_photo(): void
    {
        $this->seed(DemoSeeder::class);
        Storage::fake('local');
        Bus::fake([CalculateSapForUserJob::class]);
        $employee = User::query()->where('username', 'karyawan')->firstOrFail();
        $department = Department::query()->where('is_active', true)->firstOrFail();
        $category = HazardCategory::query()->firstOrFail();
        $requestId = (string) Str::uuid();
        $this->failAuditQueries('insert');

        $this->actingAs($employee)->post(route('hazards.store'), [
            'client_request_id' => $requestId,
            'title' => 'Lantai licin di area produksi',
            'location' => 'Area Produksi A',
            'description' => 'Lantai basah berpotensi menyebabkan kecelakaan.',
            'category_id' => $category->id,
            'reporter_department_id' => $employee->department_id,
            'repair_department_id' => $department->id,
            'immediate_action' => 'Memasang tanda peringatan.',
            'risk_level' => 'high',
            'photos' => [UploadedFile::fake()->image('foto.jpg')],
        ])->assertInternalServerError()->assertSee('Aktivitas laporan bahaya gagal disimpan.');

        $this->assertDatabaseMissing('hazard_reports', ['client_request_id' => $requestId]);
        $this->assertDatabaseCount('hazard_photos', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function insertAudit(array $base, int $id, array $overrides): int
    {
        return DB::table('audit_logs')->insertGetId($overrides + ['entity_id' => $id] + $base);
    }

    private function failAuditQueries(string $operation): void
    {
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($operation): void {
            if (str_starts_with(strtolower($query), $operation) && str_contains($query, 'audit_logs')) {
                throw new QueryException(DB::connection()->getName(), $query, $bindings, new RuntimeException('Simulasi kegagalan audit'));
            }
        });
    }
}
