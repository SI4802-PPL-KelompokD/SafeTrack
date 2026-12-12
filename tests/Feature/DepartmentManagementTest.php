<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DepartmentManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoSeeder::class);
    }

    private function identity(array $data = []): array
    {
        return [
            ...$data,
            'admin_name' => 'Petugas Admin Test',
            'action_reason' => 'Penyesuaian referensi departemen keselamatan kerja.',
        ];
    }

    public function test_admin_can_open_department_management_page_without_delete_buttons(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('admin.departments.index'));

        $response->assertOk()
            ->assertViewIs('departments.index')
            ->assertViewHas('departments')
            ->assertViewHas('counts')
            ->assertSee('role="switch"', false)
            ->assertDontSee('Hapus departemen?');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('admin.departments.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_non_admin_cannot_open_department_management_page(): void
    {
        $nonAdmin = User::where('username', 'karyawan')->firstOrFail();

        $response = $this->actingAs($nonAdmin)->get(route('admin.departments.index'));

        $response->assertForbidden();
    }

    public function test_admin_can_create_valid_department_with_identity_and_reason(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $response = $this->actingAs($admin)->post(
            route('admin.departments.store'),
            $this->identity(['name' => 'Logistik dan Gudang'])
        );

        $response->assertRedirect(route('admin.departments.index'))
            ->assertSessionHas('success', 'Data master berhasil disimpan.');

        $dept = Department::where('name', 'Logistik dan Gudang')->firstOrFail();
        $this->assertFalse($dept->is_hse);
        $this->assertTrue($dept->is_active);
        $this->assertNotEmpty($dept->code);

        $this->assertAudit($admin->id, 'department.created', $dept->id);
    }

    public function test_empty_or_duplicate_name_is_rejected(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $existing = Department::firstOrFail();

        // Empty name
        $response1 = $this->actingAs($admin)->post(
            route('admin.departments.store'),
            $this->identity(['name' => ''])
        );
        $response1->assertSessionHasErrors(['name']);

        // Duplicate case-insensitive name
        $response2 = $this->actingAs($admin)->post(
            route('admin.departments.store'),
            $this->identity(['name' => Str::lower($existing->name)])
        );
        $response2->assertSessionHasErrors(['name']);
        $this->assertSame(
            'Nama wajib diisi dan tidak boleh sama dengan data yang ada.',
            session('errors')->first('name')
        );
    }

    public function test_missing_or_short_admin_identity_and_reason_are_rejected(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        foreach ([
            ['admin_name' => '', 'action_reason' => 'Alasan lengkap perubahan departemen.'],
            ['admin_name' => 'ab', 'action_reason' => 'Alasan lengkap perubahan departemen.'],
            ['admin_name' => 'Admin Test', 'action_reason' => ''],
            ['admin_name' => 'Admin Test', 'action_reason' => 'pendek'],
        ] as $invalidIdentity) {
            $this->actingAs($admin)
                ->post(route('admin.departments.store'), [
                    ...$invalidIdentity,
                    'name' => 'Departemen Tidak Tersimpan',
                ])
                ->assertSessionHasErrors();
        }

        $this->assertDatabaseMissing('departments', ['name' => 'Departemen Tidak Tersimpan']);
    }

    public function test_admin_can_update_unreferenced_department_name(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $dept = Department::create([
            'code' => 'TESTUNREF',
            'name' => 'Departemen Bebas',
            'is_hse' => false,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(
            route('admin.departments.update', $dept),
            $this->identity(['name' => 'Departemen Diubah'])
        );

        $response->assertRedirect(route('admin.departments.index'))
            ->assertSessionHas('success', 'Data master berhasil disimpan.');

        $this->assertSame('Departemen Diubah', $dept->fresh()->name);
        $this->assertAudit($admin->id, 'department.updated', $dept->id);
    }

    public function test_updating_referenced_department_rejects_name_change(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $ops = Department::where('code', 'OPS')->firstOrFail();
        $this->assertTrue($ops->isReferenced());

        $response = $this->actingAs($admin)->put(
            route('admin.departments.update', $ops),
            $this->identity(['name' => 'Operasional Tambang Baru'])
        );

        $response->assertSessionHasErrors(['name']);
        $this->assertSame(
            'Nama tidak dapat diubah karena sudah digunakan.',
            session('errors')->first('name')
        );
        $this->assertSame('Operasional', $ops->fresh()->name);
    }

    public function test_admin_can_toggle_department_status_on_and_off(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $ops = Department::where('code', 'OPS')->firstOrFail();

        foreach ([false, true] as $enabled) {
            $response = $this->actingAs($admin)->patch(
                route('admin.departments.toggle-status', $ops),
                $this->identity(['is_active' => $enabled])
            );

            $response->assertSessionHas('success', 'Status departemen berhasil diperbarui.');
            $this->assertSame($enabled, $ops->fresh()->is_active);
            $this->assertAudit($admin->id, 'department.status_changed', $ops->id);
        }
    }

    public function test_inactive_department_cannot_be_used_by_child_tables(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $employee = User::where('username', 'karyawan')->firstOrFail();

        $inactiveDept = Department::create([
            'code' => 'NONAKTIF',
            'name' => 'Departemen Nonaktif',
            'is_hse' => false,
            'is_active' => false,
        ]);

        $statusTable = \Illuminate\Support\Facades\Schema::hasTable('status_karyawan') ? 'status_karyawan' : 'employment_statuses';
        $statusId = DB::table($statusTable)->value('id');

        // 1. Kelola Karyawan (child table users & nik) menolak penggunaan departemen OFF
        $this->actingAs($admin)
            ->put(route('admin.pengguna.update', $employee), [
                'department_id' => $inactiveDept->id,
                'employment_status_id' => $statusId,
                'is_active' => true,
            ])
            ->assertSessionHasErrors('department_id');

        $this->assertNotEquals($inactiveDept->id, $employee->fresh()->department_id);

        // 2. Registrasi Karyawan (child table users dari nik) menolak jika departemen pada NIK sedang OFF
        $nikTable = \Illuminate\Support\Facades\Schema::hasTable('nik') ? 'nik' : 'employee_registry';
        DB::table($nikTable)->insert([
            'nik' => 'EMP-OFF-001',
            'full_name' => 'Karyawan Dept Nonaktif',
            'department_id' => $inactiveDept->id,
            'employment_status_id' => $statusId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('register.store'), [
            'nik' => 'EMP-OFF-001',
            'username' => 'user.dept.off',
            'email' => 'dept.off@safetrack.test',
            'password' => 'Password123!',
        ])->assertSessionHasErrors('nik');

        $this->assertDatabaseMissing('users', ['username' => 'user.dept.off']);
    }

    public function test_delete_endpoint_is_unavailable_and_record_remains(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $dept = Department::create([
            'code' => 'NODELETE',
            'name' => 'Departemen Permanen',
            'is_hse' => false,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->delete('/admin/departments/' . $dept->id, $this->identity())
            ->assertStatus(405);

        $this->assertDatabaseHas('departments', ['id' => $dept->id]);
    }

    public function test_audit_failure_rolls_back_department_creation(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        DB::listen(function ($query) {
            if (str_contains($query->sql, 'audit_logs') && str_contains($query->sql, 'insert')) {
                throw new \Exception('Simulated audit logging failure');
            }
        });

        try {
            $this->actingAs($admin)->post(
                route('admin.departments.store'),
                $this->identity(['name' => 'Departemen Rollback Test'])
            );
        } catch (\Throwable $e) {
            // Expected simulated exception
        }

        $this->assertDatabaseMissing('departments', ['name' => 'Departemen Rollback Test']);
    }

    private function assertAudit(int $actorId, string $action, int $id): void
    {
        $audit = DB::table('audit_logs')
            ->where('action', $action)
            ->where('entity_type', Department::class)
            ->where('entity_id', $id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertEquals($actorId, $audit->actor_id);

        $values = json_decode($audit->after_values, true);
        $this->assertSame('Petugas Admin Test', $values['admin_name']);
        $this->assertSame('Penyesuaian referensi departemen keselamatan kerja.', $values['action_reason']);
    }
}
