<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RoleBasedAccessTest extends TestCase
{
    use RefreshDatabase;

    #[Group('TS06-10')]
    #[Group('TC06-17')]
    public function test_permission_matrix_uses_only_trusted_role_and_active_status(): void
    {
        foreach (['employee', 'admin', 'super_admin', '', null, 'hse', 'unknown'] as $role) {
            $user = new User;
            $user->forceFill(['id' => 1, 'role' => $role, 'is_active' => true]);
            $gate = Gate::forUser($user);
            $this->assertSame(in_array($role, ['employee', 'admin', 'super_admin'], true), $gate->allows('access-application'));
            $this->assertSame(in_array($role, ['admin', 'super_admin'], true), $gate->allows('manage-administration'));
            $this->assertSame($role === 'employee', $gate->allows('submit-inspections'));
            $this->assertFalse($gate->allows('undefined-permission'));
            $user->is_active = false;
            $this->assertFalse($gate->allows('access-application'));
            $this->assertFalse($gate->allows('manage-administration'));
            $this->assertFalse($gate->allows('submit-inspections'));
        }
    }

    #[Group('TS06-04')]
    #[Group('TC06-08')]
    public function test_guests_receive_401_for_protected_json_requests(): void
    {
        foreach (['/dashboard', '/daily-inspections', '/daily-inspections/create', '/admin/shifts', '/admin/work-areas'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        foreach (['/daily-inspections', '/admin/shifts', '/admin/work-areas'] as $url) {
            $this->postJson($url, [])->assertUnauthorized();
        }
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    #[Group('TS06-05')]
    #[Group('TC06-11')]
    public function test_employees_cannot_open_or_mutate_administration_even_with_forged_role(): void
    {
        $user = new User;
        $user->forceFill(['id' => 1, 'role' => 'employee', 'is_active' => true]);
        $this->actingAs($user);
        foreach (['/admin/shifts', '/admin/work-areas'] as $url) {
            $this->get($url)->assertForbidden();
            $this->getJson($url.'?role=super_admin')->assertForbidden();
            $this->postJson($url, ['role' => 'admin', 'userId' => 2])->assertForbidden();
        }
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['unknown'])]
    #[TestWith(['hse'])]
    #[Group('TS06-13')]
    #[Group('TC06-21')]
    public function test_an_invalid_role_is_denied_before_reading_or_changing_web_data(?string $role): void
    {
        $user = new User;
        $user->forceFill(['role' => $role, 'is_active' => true]);
        $this->actingAs($user);

        foreach (['/dashboard', '/profile', '/notifikasi', '/daily-inspections', '/daily-inspections/create', '/admin/shifts', '/admin/work-areas'] as $url) {
            $this->getJson($url.'?role=super_admin', ['X-Role' => 'admin'])
                ->assertForbidden()->assertExactJson(['message' => 'Akses ditolak.']);
        }

        $this->get('/dashboard')->assertForbidden()
            ->assertSeeText('Akses ditolak')
            ->assertSeeText('Role akun Anda tidak dikenali oleh SafeTrack.');
        $this->putJson('/profile', ['role' => 'admin'])->assertForbidden();
        $this->postJson('/daily-inspections', [])->assertForbidden();
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_inactive_users_are_denied_before_reading_or_changing_web_data(): void
    {
        $user = User::factory()->create(['role' => 'employee', 'is_active' => false]);
        $this->actingAs($user)->getJson('/dashboard')->assertForbidden();
        $this->assertGuest();

        $this->actingAs($user)->postJson('/daily-inspections', [])->assertForbidden();
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_an_existing_mobile_token_cannot_read_data_after_the_account_is_deactivated(): void
    {
        $user = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $token = $user->createToken('access-test')->plainTextToken;
        $user->update(['is_active' => false]);

        foreach (['/api/me', '/api/sap/summary'] as $url) {
            $this->withToken($token)->getJson($url)
                ->assertForbidden()->assertExactJson(['message' => 'Akses ditolak.']);
        }

        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id, 'name' => 'access-test']);
    }

    #[Group('TS06-08')]
    #[Group('TC06-15')]
    public function test_permission_decisions_change_when_role_changes(): void
    {
        $user = new User;
        $user->forceFill(['role' => 'admin', 'is_active' => true]);
        $this->assertTrue($user->can('manage-administration'));
        $user->role = 'employee';
        $this->assertFalse($user->can('manage-administration'));
        $this->assertTrue($user->can('submit-inspections'));
    }
}
