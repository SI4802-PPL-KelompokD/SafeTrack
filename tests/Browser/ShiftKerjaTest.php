<?php

namespace Tests\Browser;

use App\Models\Shift;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsShiftFixtures;
use Tests\Concerns\UsesXamppTestTables;
use Tests\DuskTestCase;

class ShiftKerjaTest extends DuskTestCase
{
    use BuildsShiftFixtures, UsesXamppTestTables;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createIsolatedXamppTables();
        $this->seed(DemoSeeder::class);
        $this->admin = User::where('username', 'admin')->sole();
    }

    private function page(Browser $browser): Browser
    {
        return $browser->loginAs($this->admin)->visitRoute('shifts.index')->waitFor('.shift-content')->pause($this->demoMilliseconds(10));
    }

    private function createDialog(Browser $browser): Browser
    {
        return $browser->click('[data-open-dialog="create-shift"]')->waitFor('#create-shift[open]')->pause($this->demoMilliseconds(6));
    }

    private function chooseHour(Browser $browser, string $picker, string $hour): void
    {
        $list = "#{$picker}_h_list";
        $browser->click("#{$picker}_display")->waitFor($list)
            ->click($list." [data-hour='{$hour}']")
            ->assertInputValue("#{$picker}_display", $hour.':00')->pause($this->demoMilliseconds(4));
    }

    private function identity(Browser $browser, string $dialog, string $reason): Browser
    {
        return $browser->type($dialog.' input[name="admin_name"]', self::OFFICER)
            ->type($dialog.' textarea[name="action_reason"]', $reason)->pause($this->demoMilliseconds(8));
    }

    private function fill(Browser $browser, string $name = 'Malam', string $start = '19', string $end = '21', bool $edit = false): Browser
    {
        $prefix = $edit ? 'edit' : 'add';
        $browser->type($edit ? '#edit-name' : '#add_name', $name);
        $this->chooseHour($browser, $prefix.'_start', $start);
        $this->chooseHour($browser, $prefix.'_end', $end);

        return $this->identity($browser, $edit ? '#edit-shift' : '#create-shift', $name === 'Malam' ? self::ADD_REASON : self::REASON);
    }

    private function save(Browser $browser, bool $edit = false): Browser
    {
        $dialog = $edit ? '#edit-shift' : '#create-shift';

        return $browser->waitForReload(function (Browser $page) use ($dialog): void {
            $page->click($dialog.' button[type="submit"]');
        });
    }

    private function edit(Browser $browser, int $id): Browser
    {
        return $browser->click("[data-edit-shift][data-id='{$id}']")->waitFor('#edit-shift[open]')->pause($this->demoMilliseconds(6));
    }

    private function toggle(Browser $browser, int $id, bool $activate): Browser
    {
        $switch = "tr[data-shift-id='{$id}'] .shift-switch";
        $browser->click($switch)->waitFor('#admin-confirm[open]')
            ->assertSeeIn('#confirm-title', $activate ? 'Aktifkan shift kerja?' : 'Nonaktifkan shift kerja?');
        $this->identity($browser, '#admin-confirm', self::REASON);

        return $browser->waitForReload(function (Browser $page): void {
            $page->click('#confirm-submit');
        })->assertSee('Status shift kerja berhasil diperbarui.')
            ->assertAttribute($switch, 'aria-checked', $activate ? 'true' : 'false');
    }

    public function test_tc01_admin_can_view_shifts_page(): void
    {
        $this->sevenShifts();
        $this->browse(function (Browser $browser): void {
            $this->page($browser)->assertSee('Data master')->assertSee('Shift kerja')->assertSee('+ Tambah shift')
                ->assertVisible('table')->assertSee('Shift Pagi')->assertSee('Sistem aktif')
                ->assertCount('tr[data-shift-id]', 5)->assertCount('tr[data-active="1"]', 5)
                ->screenshot('TC-01a')->pause($this->demoMilliseconds(27))->click('a[rel="next"]')->waitForText('6–7 dari 7 data')
                ->assertCount('tr[data-shift-id]', 2)->assertCount('tr[data-active="0"]', 2)->screenshot('TC-01b');
        });
    }

    public function test_tc02_admin_can_search_shift_by_name(): void
    {
        $this->sevenShifts();
        $this->browse(function (Browser $browser): void {
            $this->page($browser)->type('search', 'malam')->press('Cari')->waitForText('Shift Malam Reguler')
                ->assertCount('tr[data-shift-id]', 1)->assertDontSeeIn('tbody', 'Shift Pagi')->screenshot('TC-02a')->pause($this->demoMilliseconds(21))
                ->type('search', 'zz-kosong')->press('Cari')->waitForText('Tidak ada shift yang sesuai')
                ->screenshot('TC-02b')->pause($this->demoMilliseconds(21))->clickLink('Reset')->waitForText('Shift Pagi')->assertCount('tr[data-shift-id]', 5);
        });
    }

    public function test_tc03_admin_can_create_valid_shift(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fill($this->createDialog($this->page($browser)));
            $this->save($browser)->assertSee('Shift kerja berhasil ditambahkan.')
                ->type('search', 'Malam')->press('Cari')->waitForText('19:00 – 21:00')
                ->assertSeeIn('tbody', 'Malam')->assertCount('tr[data-active="1"]', 1)->screenshot('TC-03');
        });
        $this->assertDatabaseHas('shift', ['code' => 'malam', 'name' => 'Malam', 'is_active' => true]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.created']);
    }

    public function test_tc04_admin_can_create_an_overnight_shift(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fill($this->createDialog($this->page($browser)), 'Malam Panjang', '22', '06');
            $this->save($browser)->assertSee('Shift kerja berhasil ditambahkan.')
                ->assertSeeIn('tbody', 'Malam Panjang')->assertSeeIn('tbody', '22:00 – 06:00')->screenshot('TC-04');
        });
        $this->assertDatabaseHas('shift', ['name' => 'Malam Panjang', 'starts_at' => '22:00:00', 'ends_at' => '06:00:00']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.created']);
    }

    public function test_tc05_admin_can_update_shift(): void
    {
        $shift = $this->shift();
        $this->browse(function (Browser $browser) use ($shift): void {
            $this->edit($this->page($browser), $shift->id)->assertInputValue('#edit-name', 'Malam');
            $this->fill($browser, 'Malam Baru', '20', '04', true);
            $this->save($browser, true)->assertSee('Shift kerja berhasil diperbarui.')
                ->assertSeeIn('tbody', 'Malam Baru')->assertSeeIn('tbody', '20:00 – 04:00')->screenshot('TC-05');
        });
        $this->assertDatabaseHas('shift', ['id' => $shift->id, 'code' => 'malam', 'name' => 'Malam Baru']);
    }

    public function test_tc06_admin_can_deactivate_shift(): void
    {
        $this->checkStatus(false, 'TC-06');
    }

    public function test_tc07_admin_can_activate_shift(): void
    {
        $this->checkStatus(true, 'TC-07');
    }

    private function checkStatus(bool $activate, string $case): void
    {
        $shift = $this->shift(active: ! $activate);
        $this->browse(function (Browser $browser) use ($shift, $activate, $case): void {
            $this->toggle($this->page($browser), $shift->id, $activate)->screenshot($case);
        });
        $this->assertSame($activate, $shift->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $shift->id, 'action' => 'shift.status_changed']);
    }

    public function test_tc08_audit_records_all_four_actions(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fill($this->createDialog($this->page($browser)));
            $this->save($browser)->assertSee('Shift kerja berhasil ditambahkan.');
            $id = Shift::where('name', 'Malam')->sole()->id;
            $this->fill($this->edit($browser, $id), 'Malam Baru', '20', '04', true);
            $this->save($browser, true)->assertSee('Shift kerja berhasil diperbarui.');
            $this->toggle($browser, $id, false);
            $this->toggle($browser, $id, true)->assertSeeIn('tbody', 'Malam Baru')->screenshot('TC-08');
            $this->assertShiftHistory($id, $this->admin->id);
        });
    }

    public function test_tc09_canceling_modal_does_not_change_data(): void
    {
        $shift = $this->shift();
        $this->browse(function (Browser $browser) use ($shift): void {
            $this->createDialog($this->page($browser))->type('#add_name', 'Uji Batal')
                ->click('#create-shift footer [data-close-dialog]')->waitUntilMissing('#create-shift[open]');
            $this->edit($browser, $shift->id)->type('#edit-name', 'Uji Batal')
                ->click('#edit-shift [aria-label="Tutup"]')->waitUntilMissing('#edit-shift[open]')
                ->assertDontSee('Uji Batal')->assertSeeIn('tbody', 'Malam')->screenshot('TC-09');
        });
        $this->assertSame('Malam', $shift->fresh()->name);
        $this->assertDatabaseMissing('shift', ['name' => 'Uji Batal']);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tc10_missing_name_keeps_the_form_open(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->createDialog($this->page($browser))->click('#create-shift button[type="submit"]')
                ->assertScript("document.getElementById('add_name').validity.valueMissing")->assertVisible('#create-shift')->screenshot('TC-10');
        });
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tc11_shift_creation_rejects_duplicate_name(): void
    {
        $this->shift();
        $this->browse(function (Browser $browser): void {
            $this->fill($this->createDialog($this->page($browser)));
            $this->save($browser)->waitFor('#create-shift[open]')->assertSeeIn('#create-shift', 'Nama shift sudah ada.')
                ->assertInputValue('#add_name', 'Malam')->screenshot('TC-11');
        });
        $this->assertSame(1, Shift::where('name', 'Malam')->count());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tc12_equal_times_are_rejected(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fill($this->createDialog($this->page($browser)), 'Malam', '08', '08');
            $this->save($browser)->waitFor('#create-shift[open]')
                ->assertSeeIn('#create-shift', 'Jam selesai tidak boleh sama dengan jam mulai.')->screenshot('TC-12');
        });
        $this->assertDatabaseMissing('shift', ['name' => 'Malam']);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tc13_browser_limits_name_to_fifty_characters(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->createDialog($this->page($browser))->type('#add_name', str_repeat('A', 51))
                ->assertInputValue('#add_name', str_repeat('A', 50))->screenshot('TC-13');
        });
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tc14_picker_only_offers_valid_hours_and_minutes(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->createDialog($this->page($browser))->click('#add_start_display')->waitFor('#add_start_popover.open')
                ->assertCount('#add_start_h_list [data-hour]', 24)->assertMissing('[data-hour="25"]')
                ->assertCount('#add_start_m_list [data-minute]', 4)->assertPresent('#add_end_display[readonly]')
                ->screenshot('TC-14');
        });
    }

    public function test_tc15_shift_action_requires_minimum_reason_length(): void
    {
        $shift = $this->shift();
        $this->browse(function (Browser $browser) use ($shift): void {
            $this->createDialog($this->page($browser))->type('#add_name', 'Uji alasan');
            $this->shortReason($browser, '#create-shift');
            $this->edit($browser, $shift->id)->type('#edit-name', 'Uji alasan');
            $this->shortReason($browser, '#edit-shift');
            $browser->click("tr[data-shift-id='{$shift->id}'] .shift-switch")->waitFor('#admin-confirm[open]');
            $this->shortReason($browser, '#admin-confirm');
        });
        $this->assertDatabaseMissing('shift', ['name' => 'Uji alasan']);
        $this->assertTrue($shift->fresh()->is_active);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    private function shortReason(Browser $browser, string $dialog): void
    {
        $this->identity($browser, $dialog, '123456789')->click($dialog.' footer .primary')
            ->assertVisible($dialog)->assertPresent($dialog.' textarea:invalid')
            ->screenshot('TC-15-'.substr($dialog, 1))->click($dialog.' footer [data-close-dialog]');
    }

    #[TestWith([false], 'tambah')]
    #[TestWith([true], 'ubah')]
    public function test_tc16_audit_failure_preserves_input_and_allows_retry(bool $edit): void
    {
        $shift = $edit ? $this->shift() : null;
        $name = $edit ? 'Malam Baru' : 'Malam';
        $this->browse(function (Browser $browser) use ($shift, $name, $edit): void {
            $this->page($browser);
            if ($shift) {
                $this->fill($this->edit($browser, $shift->id), $name, '20', '04', true);
            } else {
                $this->fill($this->createDialog($browser));
            }
            $dialog = $edit ? '#edit-shift' : '#create-shift';
            $fields = $edit ? 'edit' : 'add';
            $prefix = DB::connection()->getTablePrefix();
            DB::unprepared("CREATE TRIGGER {$prefix}fail_audit BEFORE INSERT ON {$prefix}audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ST-3 TC-16'");
            try {
                $this->save($browser, $edit)->waitFor($dialog.'[open]')->assertSeeIn($dialog, self::FAILURE)
                    ->assertInputValue($dialog.' input[name="name"]', $name)
                    ->assertInputValue("#{$fields}_start_display", $edit ? '20:00' : '19:00')
                    ->assertInputValue("#{$fields}_end_display", $edit ? '04:00' : '21:00')
                    ->assertInputValue($dialog.' input[name="admin_name"]', self::OFFICER)
                    ->assertInputValue($dialog.' textarea[name="action_reason"]', $edit ? self::REASON : self::ADD_REASON)
                    ->screenshot($edit ? 'TC-16c' : 'TC-16a')->pause($this->demoMilliseconds(25));
                $this->assertDatabaseMissing('shift', ['name' => $name]);
                $this->assertDatabaseCount('audit_logs', 0);
                if ($shift) {
                    $this->assertSame('Malam', $shift->fresh()->name);
                }
            } finally {
                DB::unprepared("DROP TRIGGER {$prefix}fail_audit");
            }

            $this->save($browser, $edit)
                ->assertSee($edit ? 'Shift kerja berhasil diperbarui.' : 'Shift kerja berhasil ditambahkan.')
                ->assertSeeIn('tbody', $name)->screenshot($edit ? 'TC-16d' : 'TC-16b');
        });
        $saved = Shift::where('name', $name)->sole();
        if ($shift) {
            $this->assertSame($shift->id, $saved->id);
        }
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $saved->id, 'action' => $edit ? 'shift.updated' : 'shift.created']);
    }

    public function test_tc17_guests_and_employees_do_not_see_admin_shifts(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visitRoute('shifts.index')->waitForLocation('/login')->screenshot('TC-17a')->pause($this->demoMilliseconds(28))
                ->loginAs(User::where('username', 'karyawan')->sole())->visitRoute('shifts.index')
                ->waitForText('403')->assertMissing('.shift-content')->screenshot('TC-17b');
        });
    }
}
