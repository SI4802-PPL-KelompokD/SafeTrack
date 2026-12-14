<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UserRoleManagementTest extends TestCase
{
    use RefreshDatabase;

    #[Group('TS06-11')]
    #[Group('TC06-18')]
    public function test_super_admin_can_list_promote_and_demote_accounts(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($superAdmin)->get(route('admin.pengguna.index'))
            ->assertOk()->assertSeeText('Kelola Role Pengguna');
        $this->get(route('admin.user-roles.index'))
            ->assertOk()
            ->assertSeeText($employee->username)
            ->assertSeeText($admin->username)
            ->assertDontSeeHtml('action="'.route('admin.user-roles.update', $superAdmin).'"');

        $this->patch(route('admin.user-roles.update', $employee), ['role' => 'admin'])->assertRedirect(route('admin.user-roles.index'));
        $this->patch(route('admin.user-roles.update', $admin), ['role' => 'employee'])->assertRedirect(route('admin.user-roles.index'));

        $this->assertSame('admin', $employee->refresh()->role);
        $this->assertSame('employee', $admin->refresh()->role);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id, 'action' => 'update_role', 'entity_type' => 'user', 'entity_id' => $employee->id,
        ]);
    }

    #[TestWith(['employee'])]
    #[TestWith(['admin'])]
    #[Group('TS06-11')]
    #[Group('TC06-18')]
    public function test_only_super_admin_can_open_role_management_or_change_roles(string $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $employee = User::factory()->create(['role' => 'employee']);

        $this->actingAs($actor)->getJson(route('admin.user-roles.index'))->assertForbidden();
        $this->patchJson(route('admin.user-roles.update', $employee), ['role' => 'admin'])->assertForbidden();

        $this->assertSame('employee', $employee->refresh()->role);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'update_role', 'entity_type' => 'user', 'entity_id' => $employee->id]);
    }

    #[Group('TS06-11')]
    #[Group('TC06-18')]
    public function test_super_admin_role_cannot_be_assigned_or_changed_here(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $employee = User::factory()->create(['role' => 'employee']);

        $this->actingAs($superAdmin)->patchJson(route('admin.user-roles.update', $employee), ['role' => 'super_admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->patchJson(route('admin.user-roles.update', $superAdmin), ['role' => 'employee'])->assertNotFound();

        $this->assertSame('employee', $employee->refresh()->role);
        $this->assertSame('super_admin', $superAdmin->refresh()->role);
    }
}
