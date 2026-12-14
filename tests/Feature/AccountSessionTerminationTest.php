<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('ST-8-Integration')]
class AccountSessionTerminationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['session.driver' => 'database', 'session.table' => 'user_sessions']);
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_tc06_13_inactive_account_redirects_to_login_and_records_session_end(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'employee']);
        $sessionId = $this->login($user);
        $user->update(['is_active' => false]);
        Auth::forgetGuards();

        $this->withCookie(config('session.cookie'), $sessionId)->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertEndedSession($sessionId, $user);
    }

    #[Group('TS06-07')]
    #[Group('TC06-14')]
    public function test_tc06_14_soft_deleted_account_redirects_to_login_and_records_session_end(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'employee']);
        $sessionId = $this->login($user);
        $user->delete();
        Auth::forgetGuards();

        $this->withCookie(config('session.cookie'), $sessionId)->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertEndedSession($sessionId, $user);
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_inactive_account_ends_other_active_sessions_without_changing_other_users_or_history(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'employee']);
        $otherUser = User::factory()->create(['role' => 'employee']);
        $sessionId = $this->login($user);
        foreach (['other-device' => $user->id, 'other-user' => $otherUser->id, 'historical' => $user->id] as $id => $userId) {
            DB::table('user_sessions')->insert([
                'id' => $id, 'user_id' => $userId, 'payload' => 'old-payload',
                'last_activity' => now()->timestamp, 'is_active' => $id !== 'historical',
                'logout_at' => $id === 'historical' ? now()->subDay() : null,
            ]);
        }
        $user->update(['is_active' => false]);
        Auth::forgetGuards();

        $this->withCookie(config('session.cookie'), $sessionId)->get('/dashboard')->assertRedirect(route('login'));

        $this->assertEndedSession('other-device', $user);
        $this->assertDatabaseHas('user_sessions', ['id' => 'other-user', 'is_active' => true, 'logout_at' => null, 'payload' => 'old-payload']);
        $this->assertDatabaseHas('user_sessions', ['id' => 'historical', 'logout_at' => now()->subDay()->toDateTimeString()]);
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_replaying_ended_session_after_reactivation_keeps_user_logged_out_and_preserves_audit(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['role' => 'employee']);
        $sessionId = $this->login($user);
        $user->update(['is_active' => false]);
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $sessionId)->get('/dashboard')->assertRedirect(route('login'));
        $user->update(['is_active' => true]);
        Auth::forgetGuards();

        $this->withCookie(config('session.cookie'), $sessionId)->get('/dashboard')->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertEndedSession($sessionId, $user);
    }

    #[Group('TS06-07')]
    #[Group('TC06-13')]
    public function test_active_account_keeps_session_and_normal_logout_still_removes_it(): void
    {
        $user = User::factory()->create(['role' => 'employee']);
        $sessionId = $this->login($user);
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $sessionId)->get('/dashboard')->assertOk();
        $this->assertDatabaseHas('user_sessions', ['id' => $sessionId, 'is_active' => true, 'logout_at' => null]);

        $this->withCookie(config('session.cookie'), $sessionId)->post('/logout')->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('user_sessions', ['id' => $sessionId]);
    }

    private function login(User $user): string
    {
        $this->post('/login', ['login' => $user->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $sessionId = session()->getId();
        $this->assertDatabaseHas('user_sessions', ['id' => $sessionId, 'user_id' => $user->id, 'is_active' => true]);

        return $sessionId;
    }

    private function assertEndedSession(string $sessionId, User $user): void
    {
        $this->assertDatabaseHas('user_sessions', [
            'id' => $sessionId, 'user_id' => $user->id, 'is_active' => false,
            'logout_at' => now()->toDateTimeString(), 'payload' => '',
        ]);
    }
}
