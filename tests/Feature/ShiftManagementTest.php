<?php

namespace Tests\Feature;

use App\Models\Shift;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\BuildsShiftFixtures;
use Tests\Concerns\RefreshesXamppDatabase;
use Tests\TestCase;

class ShiftManagementTest extends TestCase
{
    use BuildsShiftFixtures, RefreshesXamppDatabase;

    private User $adminUser;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoSeeder::class);

        $this->adminUser = User::where('username', 'admin')->firstOrFail();
        $this->employeeUser = User::where('username', 'karyawan')->firstOrFail();
    }

    public function test_tc01_admin_can_access_data_master_shifts_index(): void
    {
        $response = $this->actingAs($this->adminUser)->get(route('shifts.index'));

        $response->assertStatus(200);
        $response->assertSee('Data master');
        $response->assertSee('Shift kerja');
        $response->assertSee('+ Tambah shift');
    }

    public function test_tc17_employee_cannot_access_shifts_index(): void
    {
        $response = $this->actingAs($this->employeeUser)->get(route('shifts.index'));

        $response->assertStatus(403);
    }

    public function test_tc02_index_search_filters_by_name(): void
    {
        $this->sevenShifts();

        $response = $this->actingAs($this->adminUser)->get(route('shifts.index', ['search' => 'malam']));

        $response->assertStatus(200);
        $response->assertSee('Shift Malam Reguler');
        $this->assertSame(['Shift Malam Reguler'], $response->viewData('shifts')->pluck('name')->all());
        $this->get(route('shifts.index', ['search' => 'zz-kosong']))->assertSee('Tidak ada shift yang sesuai');
    }

    public function test_tc01_index_paginates_5_per_page(): void
    {
        $this->sevenShifts();

        $response = $this->actingAs($this->adminUser)->get(route('shifts.index'));
        $response->assertStatus(200);

        $shifts = $response->viewData('shifts');
        $this->assertCount(5, $shifts);

        $responsePage2 = $this->actingAs($this->adminUser)->get(route('shifts.index', ['page' => 2]));
        $responsePage2->assertStatus(200);

        $shiftsPage2 = $responsePage2->viewData('shifts');
        $this->assertCount(2, $shiftsPage2);
    }

    public function test_tc03_admin_can_create_shift(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Malam',
            'starts_at' => '19:00',
            'ends_at' => '21:00',
            'admin_name' => self::OFFICER,
            'action_reason' => self::ADD_REASON,
        ]);

        $response->assertRedirect(route('shifts.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('shift', [
            'name' => 'Malam',
            'code' => 'malam',
            'starts_at' => '19:00:00',
            'ends_at' => '21:00:00',
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'shift.created',
            'entity_type' => Shift::class,
        ]);
    }

    public function test_tc04_admin_can_create_overnight_shift(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Malam Panjang',
            'starts_at' => '22:00',
            'ends_at' => '06:00',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertRedirect(route('shifts.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('shift', [
            'name' => 'Malam Panjang',
            'code' => 'malam-panjang',
            'starts_at' => '22:00:00',
            'ends_at' => '06:00:00',
        ]);
    }

    public function test_tc10_shift_creation_validates_required_fields(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => '',
            'starts_at' => '',
            'ends_at' => '',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertSessionHasErrors(['name' => 'Nama shift wajib diisi.', 'starts_at' => 'Jam mulai wajib diisi.', 'ends_at' => 'Jam selesai wajib diisi.']);
    }

    public function test_tc12_shift_creation_rejects_identical_times(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Malam',
            'starts_at' => '08:00',
            'ends_at' => '08:00',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertSessionHasErrors(['ends_at' => 'Jam selesai tidak boleh sama dengan jam mulai.']);
    }

    public function test_tc11_shift_creation_rejects_duplicate_name(): void
    {
        $this->shift();

        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Malam',
            'starts_at' => '19:00',
            'ends_at' => '21:00',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertSessionHasErrors(['name' => 'Nama shift sudah ada.']);
        $other = $this->shift('Lain');
        $this->put(route('shifts.update', $other), $this->shiftInput())->assertSessionHasErrors(['name' => 'Nama shift sudah ada.']);
        $this->assertSame('Lain', $other->fresh()->name);
        $this->assertSame(1, Shift::where('name', 'Malam')->count());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tc13_shift_name_max_50_chars(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => str_repeat('A', 51),
            'starts_at' => '07:00',
            'ends_at' => '15:00',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertSessionHasErrors(['name' => 'Nama shift maksimal 50 karakter.']);
    }

    public function test_tc05_admin_can_update_shift(): void
    {
        $shift = Shift::create([
            'name' => 'Malam',
            'code' => 'malam',
            'starts_at' => '19:00',
            'ends_at' => '21:00',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->adminUser)->put(route('shifts.update', $shift), [
            'name' => 'Malam Baru',
            'starts_at' => '20:00',
            'ends_at' => '04:00',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertRedirect(route('shifts.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('shift', [
            'id' => $shift->id,
            'name' => 'Malam Baru',
            'starts_at' => '20:00:00',
            'ends_at' => '04:00:00',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'shift.updated',
            'entity_type' => Shift::class,
            'entity_id' => $shift->id,
        ]);
    }

    public function test_tc06_admin_can_toggle_shift_status(): void
    {
        $shift = $this->shift();

        $response = $this->actingAs($this->adminUser)->patch(route('shifts.toggle-status', $shift), [
            'is_active' => false,
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Status shift kerja berhasil diperbarui.');

        $this->assertDatabaseHas('shift', [
            'id' => $shift->id,
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'shift.status_changed',
            'entity_type' => Shift::class,
            'entity_id' => $shift->id,
        ]);
    }

    public function test_tc08_toggle_writes_audit_log(): void
    {
        $shift = Shift::create([
            'name' => 'Shift Audit Log Test',
            'code' => 's-audit',
            'starts_at' => '07:00',
            'ends_at' => '15:00',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminUser)->patch(route('shifts.toggle-status', $shift), [
            'is_active' => false,
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $auditLog = DB::table('audit_logs')
            ->where('action', 'shift.status_changed')
            ->where('entity_id', $shift->id)
            ->first();

        $this->assertNotNull($auditLog);
        $this->assertEquals($this->adminUser->id, $auditLog->actor_id);
        $this->assertEquals(Shift::class, $auditLog->entity_type);

        $afterValues = json_decode($auditLog->after_values, true);
        $this->assertEquals(self::OFFICER, $afterValues['admin_name']);
        $this->assertEquals(self::REASON, $afterValues['action_reason']);

        $beforeValues = json_decode($auditLog->before_values, true);
        $this->assertTrue($beforeValues['is_active']);
    }

    public function test_tc10_store_requires_admin_name_and_action_reason(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Shift Tanpa Identity',
            'starts_at' => '07:00',
            'ends_at' => '15:00',
        ]);

        $response->assertSessionHasErrors(['admin_name' => 'Nama petugas Admin wajib diisi.', 'action_reason' => 'Alasan perubahan wajib diisi.']);
    }

    /**
     * TC-14: Sistem menolak format jam yang tidak valid.
     */
    public function test_tc14_shift_creation_rejects_invalid_time_format(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Malam',
            'starts_at' => '25:00',
            'ends_at' => 'abc',
            'admin_name' => self::OFFICER,
            'action_reason' => self::REASON,
        ]);

        $response->assertSessionHasErrors(['starts_at' => 'Format jam mulai tidak valid (HH:MM).', 'ends_at' => 'Format jam selesai tidak valid (HH:MM).']);
    }

    /**
     * TC-15: Sistem menolak alasan tindakan jika kurang dari 10 karakter.
     */
    public function test_tc15_shift_creation_rejects_short_action_reason(): void
    {
        $response = $this->actingAs($this->adminUser)->post(route('shifts.store'), [
            'name' => 'Shift Alasan Pendek',
            'starts_at' => '07:00',
            'ends_at' => '15:00',
            'admin_name' => self::OFFICER,
            'action_reason' => '123456789',
        ]);

        $response->assertSessionHasErrors(['action_reason' => 'Alasan minimal 10 karakter.']);
        $shift = $this->shift();
        $payload = ['action_reason' => '123456789', 'name' => 'Malam Baru'] + $this->shiftInput();
        $this->put(route('shifts.update', $shift), $payload)->assertSessionHasErrors(['action_reason' => 'Alasan minimal 10 karakter.']);
        $this->patch(route('shifts.toggle-status', $shift), ['is_active' => false] + $payload)->assertSessionHasErrors(['action_reason' => 'Alasan minimal 10 karakter.']);
        $this->assertTrue($shift->fresh()->is_active);
        $this->assertSame('Malam', $shift->fresh()->name);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    /**
     * TC-17: Pengguna belum login (Guest) dialihkan ke halaman login saat akses shifts.
     */
    public function test_tc17_unauthenticated_user_redirected_to_login(): void
    {
        $response = $this->get(route('shifts.index'));

        $response->assertRedirect(route('login'));
    }

    /** @return array{name:string,starts_at:string,ends_at:string,admin_name:string,action_reason:string} */
    private function shiftInput(): array
    {
        return ['name' => 'Malam', 'starts_at' => '19:00', 'ends_at' => '21:00', 'admin_name' => self::OFFICER, 'action_reason' => self::ADD_REASON];
    }

    public function test_tc07_admin_can_reactivate_an_existing_shift(): void
    {
        $shift = $this->shift(active: false);
        $this->actingAs($this->adminUser)->patch(route('shifts.toggle-status', $shift), [
            'admin_name' => self::OFFICER, 'action_reason' => self::REASON, 'is_active' => true,
        ])->assertSessionHas('success', 'Status shift kerja berhasil diperbarui.');
        $this->assertTrue($shift->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.status_changed', 'entity_id' => $shift->id]);
    }

    public function test_tc08_each_successful_change_has_one_audit_for_the_same_shift(): void
    {
        $this->actingAs($this->adminUser)->post(route('shifts.store'), $this->shiftInput())->assertSessionHasNoErrors();
        $shift = Shift::where('name', 'Malam')->sole();
        $identity = ['admin_name' => self::OFFICER, 'action_reason' => self::REASON];
        $this->put(route('shifts.update', $shift), ['name' => 'Malam Baru', 'starts_at' => '20:00', 'ends_at' => '04:00'] + $identity)->assertSessionHasNoErrors();
        foreach ([false, true] as $active) {
            $this->patch(route('shifts.toggle-status', $shift), ['is_active' => $active] + $identity)->assertSessionHasNoErrors();
        }

        $this->assertShiftHistory($shift->id, $this->adminUser->id);
        $this->assertSame('malam', $shift->fresh()->code);
        $this->assertTrue($shift->fresh()->is_active);
    }

    private function failShiftAudit(): void
    {
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'insert into') && str_contains($sql, 'audit_logs')) {
                throw new QueryException('mysql', $sql, [], new PDOException('ST-3 TC-16'));
            }
        });
    }

    public function test_tc16_failed_audit_does_not_leave_an_unaudited_shift(): void
    {
        $this->failShiftAudit();
        $response = $this->actingAs($this->adminUser)->from(route('shifts.index'))
            ->post(route('shifts.store'), ['_form' => 'create', ...$this->shiftInput()]);

        $this->assertDatabaseMissing('shift', ['name' => 'Malam']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'shift.created']);
        $response->assertRedirect(route('shifts.index'))->assertSessionHasErrors(['storage' => self::FAILURE])
            ->assertSessionHasInput('name', 'Malam');
    }

    public function test_tc16_failed_audit_rolls_back_edits_and_status_changes(): void
    {
        $shift = $this->shift();
        $this->failShiftAudit();

        $this->actingAs($this->adminUser)->from(route('shifts.index'))
            ->put(route('shifts.update', $shift), [
                '_form' => 'edit', 'name' => 'Malam Baru', 'starts_at' => '20:00', 'ends_at' => '04:00',
                'admin_name' => self::OFFICER, 'action_reason' => self::REASON,
            ])->assertSessionHasErrors(['storage' => self::FAILURE])->assertSessionHasInput('name', 'Malam Baru');

        $this->assertDatabaseHas('shift', ['id' => $shift->id, 'name' => 'Malam', 'starts_at' => '19:00:00', 'ends_at' => '21:00:00']);
        $this->patch(route('shifts.toggle-status', $shift), [
            'is_active' => false, 'admin_name' => self::OFFICER, 'action_reason' => self::REASON,
        ])->assertSessionHasErrors(['storage' => self::FAILURE]);
        $this->assertTrue($shift->fresh()->is_active);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
