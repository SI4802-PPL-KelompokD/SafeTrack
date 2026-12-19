<?php

namespace Tests\Browser;

use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Concerns\UsesXamppTestTables;
use Tests\DuskTestCase;

class LoginLogoutTest extends DuskTestCase
{
    use UsesXamppTestTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createIsolatedXamppTables();
        $this->seed(DemoSeeder::class);
    }

    private function visitLoginPage(Browser $browser): Browser
    {
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit('/login')
            ->waitFor('#login', 10)
            ->waitFor('#password', 10)->pause($this->demoMilliseconds(12));

        return $browser;
    }

    private function submitLogin(Browser $browser, string $login, string $password): Browser
    {
        $browser->clear('login')
            ->type('login', $login)->pause($this->demoMilliseconds(13))
            ->clear('password')
            ->type('password', $password)->pause($this->demoMilliseconds(15))
            ->press('Masuk ke workspace');

        return $browser;
    }

    private function loginAs(Browser $browser, string $username, string $password = 'DemoOnly!2026'): Browser
    {
        $this->visitLoginPage($browser);
        $this->submitLogin($browser, $username, $password);
        $browser->waitForLocation('/dashboard', 15)->pause($this->demoMilliseconds(18));

        return $browser;
    }

    public function test_tc01_login_page_can_be_rendered(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $browser->assertSee('SAFETY MANAGEMENT');

            $browser->assertSee('Mulai langkah aman Anda.');

            $browser->assertVisible('#login')
                ->assertVisible('#password')
                ->assertSee('Masuk ke workspace');

            if (config('app.demo_login')) {
                $browser->assertSee('Karyawan')->assertSee('Admin / HSE');
            } else {
                $browser->assertMissing('.btn-demo-pill');
            }
            $browser->assertSee('Lupa password?')
                ->screenshot('TC-01-login-page-rendered');
        });
    }

    public function test_tc01_admin_can_login_using_username(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $this->submitLogin($browser, 'admin', 'DemoOnly!2026');

            $browser->waitForLocation('/dashboard', 15)
                ->assertPathIs('/dashboard')
                ->assertSee('Selamat datang di SafeTrack');

            $browser->assertSee('Ringkasan')
                ->screenshot('TC-01-admin-login-username');
        });
    }

    public function test_tc02_user_can_login_using_email(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $this->submitLogin($browser, 'hse@safetrack.test', 'DemoOnly!2026');

            $browser->waitForLocation('/dashboard', 15)
                ->assertPathIs('/dashboard')
                ->assertSee('Workspace')->assertSee('Petugas HSE')
                ->screenshot('TC-02-login-via-email');
        });
    }

    public function test_tc02_employee_redirected_to_dashboard(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $this->submitLogin($browser, 'karyawan', 'DemoOnly!2026');

            $browser->waitForLocation('/dashboard', 20)
                ->assertPathIs('/dashboard')
                ->assertSee('Selamat datang di SafeTrack');

            $browser->assertDontSee('Akses Cepat Admin/HSE')
                ->screenshot('TC-02-employee-to-dashboard');
        });
    }

    public function test_tc01_authenticated_user_can_access_dashboard(): void
    {
        $this->browse(function (Browser $browser): void {

            $this->loginAs($browser, 'admin');
            $browser->assertPathIs('/dashboard');

            $browser->visit('/dashboard')
                ->assertPathIs('/dashboard')
                ->assertDontSee('Mulai langkah aman Anda.')
                ->screenshot('TC-01-session-active-dashboard');
        });
    }

    public function test_tc01_authenticated_user_redirected_from_login_page(): void
    {
        $this->browse(function (Browser $browser): void {

            $this->loginAs($browser, 'admin');

            $browser->visit('/login')
                ->waitForLocation('/dashboard', 10)
                ->assertPathIs('/dashboard')
                ->screenshot('TC-01-redirect-from-login');
        });
    }

    public function test_tc07_login_fails_with_invalid_password(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $this->submitLogin($browser, 'admin', 'PasswordSalah123');

            $browser->assertPathIs('/login')
                ->waitForText('Username/email atau password salah.', 10)
                ->assertSee('Username/email atau password salah.')
                ->assertInputValue('login', 'admin')->assertInputValue('password', '')->screenshot('TC-07-wrong-password');
        });
    }

    public function test_tc08_login_fails_with_nonexistent_user(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $this->submitLogin($browser, 'tidak_ada_user', 'PasswordSalah123');

            $browser->assertPathIs('/login')
                ->waitForText('Username/email atau password salah.', 10)
                ->assertSee('Username/email atau password salah.')
                ->screenshot('TC-08-nonexistent-user');
        });
    }

    public function test_tc09_inactive_account_cannot_login(): void
    {

        DB::table('users')->where('username', 'karyawan')->update(['is_active' => false]);

        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $this->submitLogin($browser, 'karyawan', 'DemoOnly!2026');

            $browser->assertPathIs('/login')
                ->waitForText('Akun Anda berstatus nonaktif', 10)
                ->assertSee('Akun Anda berstatus nonaktif. Silakan hubungi Administrator atau tim HSE.')
                ->screenshot('TC-09-inactive-account-rejected');
        });

        $this->assertDatabaseHas('users', ['username' => 'karyawan', 'is_active' => false]);
    }

    public function test_tc06_login_field_required(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $browser->clear('login')
                ->type('password', 'DemoOnly!2026')
                ->press('Masuk ke workspace');

            $browser->assertPathIs('/login')
                ->assertScript("document.getElementById('login').validity.valueMissing")->screenshot('TC-06-login-field-required');
        });
    }

    public function test_tc06_password_field_required(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);

            $browser->type('login', 'admin')
                ->clear('password')
                ->press('Masuk ke workspace');

            $browser->assertPathIs('/login')
                ->assertScript("document.getElementById('password').validity.valueMissing")->screenshot('TC-06-password-field-required');
        });
    }

    public function test_tc12_employee_cannot_access_admin_shifts(): void
    {
        $this->browse(function (Browser $browser): void {

            $this->loginAs($browser, 'karyawan');

            $browser->visit('/admin/shifts')
                ->assertSee('403')
                ->screenshot('TC-12-employee-forbidden-admin');
        });
    }

    public function test_tc01_admin_can_access_shifts(): void
    {
        $this->browse(function (Browser $browser): void {

            $this->loginAs($browser, 'admin');

            $browser->visit('/admin/shifts')
                ->assertSee('Shift kerja')
                ->screenshot('TC-01-admin-access-shifts');
        });
    }

    public function test_tc11_unauthenticated_user_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser): void {

            $browser->driver->manage()->deleteAllCookies();

            $browser->visit('/dashboard')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->assertSee('Mulai langkah aman Anda.')
                ->screenshot('TC-11-guest-redirect-to-login');
        });
    }

    public function test_tc03_user_can_logout(): void
    {
        $this->browse(function (Browser $browser): void {

            $this->loginAs($browser, 'admin');

            $browser->click('button[title="Keluar / Logout"]')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->assertSee('Anda telah berhasil keluar dari sistem.')
                ->screenshot('TC-03-logout-success');
        });
    }

    public function test_tc04_cannot_access_dashboard_after_logout(): void
    {
        $this->browse(function (Browser $browser): void {

            $this->loginAs($browser, 'admin');
            $browser->click('button[title="Keluar / Logout"]')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login');

            $browser->visit('/dashboard')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->screenshot('TC-04-no-access-after-logout');
        });
    }

    public function test_tc10_inactive_employee_with_wrong_password_sees_generic_error(): void
    {
        DB::table('users')->where('username', 'karyawan')->update(['is_active' => false]);
        $this->browse(function (Browser $browser): void {
            $this->visitLoginPage($browser);
            $this->submitLogin($browser, 'karyawan', 'PasswordSalah123')
                ->waitForText('Username/email atau password salah.')
                ->assertDontSee('Akun Anda berstatus nonaktif')
                ->assertInputValue('login', 'karyawan')->assertInputValue('password', '')->screenshot('TC-10')->pause($this->demoMilliseconds(25))
                ->visitRoute('dashboard')->waitForLocation('/login');
        });
        $this->assertDatabaseHas('users', ['username' => 'karyawan', 'is_active' => false]);
    }
}
