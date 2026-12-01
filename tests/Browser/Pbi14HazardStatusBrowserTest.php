<?php

namespace Tests\Browser;

use App\Models\HazardReport;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class Pbi14HazardStatusBrowserTest extends DuskTestCase
{
    private ?HazardReport $report = null;

    /** @var list<User> */
    private array $fixtureUsers = [];

    protected function tearDown(): void
    {
        try {
            if ($this->report !== null) {
                $this->report->histories()->delete();
                DB::table('audit_logs')->where('entity_type', 'hazard_report')->where('entity_id', $this->report->id)->delete();
                $this->report->forceDelete();
            }

            foreach ($this->fixtureUsers as $user) {
                DB::table('user_sessions')->where('user_id', $user->id)->delete();
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_ts14_01_tc14_01_admin_opens_detail_from_report_list(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visit('/laporan-bahaya')->clickLink($report->title)
                ->waitForLocation('/laporan-bahaya/'.$report->id)
                ->assertSeeIn('.page-head', 'Open')->assertSeeLink('Ubah Status');
            $this->evidence($browser);
        });
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    public function test_ts14_02_tc14_02_tc14_03_admin_saves_and_reloads_status_history(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visit('/laporan-bahaya/'.$report->id)
                ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                ->waitFor('#ubah-status')->select('status', 'in_progress')
                ->type('reason', 'Perbaikan dimulai.')->assertInputValue('reason', 'Perbaikan dimulai.')
                ->press('Simpan')
                ->waitForText('Status laporan berhasil diperbarui.')
                ->assertSeeIn('.page-head', 'Proses')->assertSeeIn('.detail-grid', $admin->name)
                ->refresh()->waitFor('.timeline')
                ->assertSeeIn('.timeline', 'Open → Proses')
                ->assertSeeIn('.timeline', $admin->name)
                ->assertSeeIn('.timeline', 'Perbaikan dimulai.')
                ->assertSeeIn('.timeline', IdFormat::dateTime($report->histories()->sole()->created_at));
            $this->evidence($browser);
        });
        $this->assertSame($admin->id, $report->refresh()->assigned_admin_id);
    }

    public function test_ts14_03_tc14_05_other_admin_cannot_see_update_action(): void
    {
        [$owner, $report] = $this->fixture();
        $otherAdmin = $this->admin();
        $report->update(['assigned_admin_id' => $owner->id]);

        $this->browse(function (Browser $browser) use ($owner, $otherAdmin, $report): void {
            $this->login($browser, $otherAdmin);
            $browser->visit('/laporan-bahaya/'.$report->id)
                ->assertSeeIn('.detail-grid', $owner->name)
                ->assertDontSeeLink('Ubah Status')
                ->visit('/laporan-bahaya/'.$report->id.'?ubah-status=1')
                ->assertMissing('#ubah-status');
            $this->evidence($browser);
        });
    }

    public function test_ts14_03_tc14_06_blank_reason_displays_validation_error(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visit('/laporan-bahaya/'.$report->id)
                ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                ->waitFor('#ubah-status')->select('status', 'in_progress')
                ->type('reason', '   ')->assertInputValue('reason', '   ')
                ->press('Simpan')
                ->waitFor('#reason-error')->assertSeeIn('#reason-error', 'Alasan perubahan status wajib diisi.');
            $this->evidence($browser);
        });
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    public function test_ts14_06_tc14_15_cancel_discards_unsaved_changes(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visit('/laporan-bahaya/'.$report->id)
                ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                ->waitFor('#ubah-status')->select('status', 'in_progress')
                ->type('reason', 'Perubahan yang dibatalkan.')->clickLink('Batal')
                ->waitUntilMissing('#ubah-status')->assertPathIs('/laporan-bahaya/'.$report->id)
                ->assertSeeIn('.page-head', 'Open')->assertSee('Belum ada riwayat.');
            $this->evidence($browser);
        });
        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertSame(0, $report->histories()->count());
    }

    /** @return array{User, HazardReport} */
    private function fixture(): array
    {
        $admin = $this->admin();
        $reporter = User::factory()->create();
        $this->fixtureUsers[] = $reporter;
        $this->report = HazardReport::factory()->open()->create(['reporter_id' => $reporter->id]);

        return [$admin, $this->report];
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->fixtureUsers[] = $admin;

        return $admin;
    }

    private function login(Browser $browser, User $admin): void
    {
        $browser->visit('/login')->type('login', $admin->username)
            ->type('password', 'password')->click('button[type="submit"]')
            ->waitForLocation('/dashboard');
    }
}
