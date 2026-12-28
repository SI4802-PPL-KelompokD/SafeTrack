<?php

namespace Tests\Browser;

use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use RuntimeException;
use Tests\DuskTestCase;

class Pbi29HazardAuditBrowserTest extends DuskTestCase
{
    /** @var list<User> */
    private array $users = [];

    private ?string $photo = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_file(base_path('.env.dusk'))
            || ! app()->environment('testing')
            || ! preg_match('~^http://127\.0\.0\.1:\d+$~D', (string) config('app.url'))
            || DB::getDefaultConnection() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'safetrack_dusk'
            || filled(config('database.connections.mysql.url'))) {
            throw new RuntimeException('PBI-29 Dusk memerlukan aplikasi lokal dengan database safetrack_dusk.');
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->photo !== null && is_file($this->photo)) {
                unlink($this->photo);
            }

            foreach ($this->users as $user) {
                DB::table('audit_logs')->where('actor_id', $user->id)->delete();
                foreach (HazardReport::withTrashed()->where('reporter_id', $user->id)->get() as $report) {
                    foreach ($report->photos as $photo) {
                        Storage::disk($photo->disk)->delete($photo->path);
                    }
                    $report->photos()->delete();
                    $report->histories()->delete();
                    $report->forceDelete();
                }
            }

            foreach ($this->users as $user) {
                $user->notifications()->delete();
                DB::table('user_sessions')->where('user_id', $user->id)->delete();
                $user->sapEntries()->delete();
                $user->sapMonthlySummaries()->delete();
                DB::table('sap_log_perhitungan')->where('user_id', $user->id)->delete();
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | TC-01: Audit Saat Laporan Dibuat
    |--------------------------------------------------------------------------
    */

    public function test_tc01_report_creation_records_one_entry_with_actor_and_server_time(): void
    {
        $employee = $this->fixtureUser('employee');
        $admin = $this->fixtureUser('admin');
        $category = HazardCategory::query()->where('is_active', true)->firstOrFail();
        $title = 'Laporan audit '.Str::uuid();
        $this->photo = sys_get_temp_dir().'/pbi29-'.Str::uuid().'.png';
        file_put_contents($this->photo, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII='));

        $this->browse(function (Browser $browser) use ($employee, $admin, $category, $title): void {
            $this->login($browser, $employee);
            $browser->visitRoute('hazards.create')
                ->type('title', $title)
                ->type('location', 'Area produksi')
                ->type('description', 'Kabel terbuka di area produksi.')
                ->select('category_id', (string) $category->id)
                ->select('risk_level', 'high')
                ->type('immediate_action', 'Pasang tanda peringatan.')
                ->attach('photos[]', $this->photo);

            $started = now()->toDateTimeString();
            $browser->click('#hazardSubmit')->waitForText('Laporan terkirim dan menunggu verifikasi HSE.');
            $report = HazardReport::query()->where('title', $title)->firstOrFail();
            $entry = DB::table('audit_logs')->where('actor_id', $employee->id)->where('entity_id', $report->id)
                ->where('entity_type', 'hazard_report')->where('action', 'hazard.create')->sole();
            $this->assertGreaterThanOrEqual($started, (string) $entry->created_at);
            $this->assertLessThanOrEqual(now()->toDateTimeString(), (string) $entry->created_at);

            $this->assertAuditRow($browser, $admin, $employee, $report, 'Tambah');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-02: Audit Saat Status Diubah
    |--------------------------------------------------------------------------
    */

    public function test_tc02_status_change_records_old_and_new_status(): void
    {
        $admin = $this->fixtureUser('admin');
        $report = HazardReport::factory()->open()->create(['reporter_id' => $this->fixtureUser('employee')->id]);

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visitRoute('hazards.show', $report)->waitForLink('Ubah Status')
                ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                ->waitFor('#ubah-status select')->select('status', 'in_progress')
                ->waitForReload(fn (Browser $page) => $page->script('document.querySelector("#ubah-status form").requestSubmit();'))
                ->waitForText('Status laporan berhasil diperbarui.');

            $entry = DB::table('audit_logs')->where('actor_id', $admin->id)
                ->where('entity_type', 'hazard_report')->where('entity_id', $report->id)->where('action', 'ubah')->sole();
            $this->assertSame('open', json_decode($entry->before_values, true)['status']);
            $this->assertSame('in_progress', json_decode($entry->after_values, true)['status']);
            $this->assertAuditRow($browser, $admin, $admin, $report, 'Ubah');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-03: Audit Saat Soft Delete
    |--------------------------------------------------------------------------
    */

    public function test_tc03_soft_delete_records_deletion(): void
    {
        $admin = $this->fixtureUser('admin');
        $report = HazardReport::factory()->inProgress()->create(['reporter_id' => $this->fixtureUser('employee')->id]);

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $browser->loginAs($admin)->visit('/laporan-bahaya?q=HZ-'.$report->id)
                ->waitFor('@delete-report-'.$report->id)->click('@delete-report-'.$report->id)
                ->waitFor('#deleteModal')->type('#deleteReason', 'Laporan ini dibuat untuk pengujian jejak audit.')
                ->click('@confirm-delete')->waitForText('Laporan bahaya berhasil dihapus.');

            $this->assertSoftDeleted($report);
            $this->assertAuditRow($browser, $admin, $admin, $report, 'Hapus');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-04: Audit Saat Laporan Dipulihkan
    |--------------------------------------------------------------------------
    */

    public function test_tc04_restore_records_one_entry_with_actor_and_server_time(): void
    {
        $admin = $this->fixtureUser('admin');
        $report = HazardReport::factory()->archived()->create([
            'reporter_id' => $this->fixtureUser('employee')->id,
            'deleted_by' => $admin->id,
        ]);

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $browser->loginAs($admin)->visitRoute('hazards.index')
                ->clickLink('Arsip')->waitFor('@restore-report-'.$report->id)
                ->click('@restore-report-'.$report->id)->waitFor('#restoreModal');

            $started = now()->toDateTimeString();
            $browser->click('@confirm-restore')->waitForText('Laporan bahaya berhasil dipulihkan.');

            $this->assertNotSoftDeleted($report);
            $entry = DB::table('audit_logs')->where('entity_type', 'hazard_report')
                ->where('entity_id', $report->id)->where('action', 'pulihkan')->sole();
            $this->assertSame($admin->id, (int) $entry->actor_id);
            $this->assertGreaterThanOrEqual($started, (string) $entry->created_at);
            $this->assertLessThanOrEqual(now()->toDateTimeString(), (string) $entry->created_at);
            $this->assertAuditRow($browser, $admin, $admin, $report, 'Pulihkan');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-05: Admin Melihat Daftar
    |--------------------------------------------------------------------------
    */

    public function test_tc05_admin_sees_columns_and_newest_entries_first(): void
    {
        $admin = $this->fixtureUser('admin');
        $latest = $this->audit($admin, 401, 'ubah', now()->addMinute()->toDateTimeString());
        $older = $this->audit($admin, 402, 'tambah', now()->toDateTimeString());

        $this->browse(function (Browser $browser) use ($admin, $latest, $older): void {
            $this->login($browser, $admin);
            $browser->clickLink('Jejak Audit')->waitForLocation('/jejak-audit')->waitFor('thead')
                ->assertSeeIn('thead', 'Waktu', true)->assertSeeIn('thead', 'Pelaku', true)
                ->assertSeeIn('thead', 'Aktivitas', true)->assertSeeIn('thead', 'Data terdampak', true)
                ->assertAttribute('tbody tr:first-child a', 'href', route('audit.show', $latest))
                ->assertAttribute('tbody tr:nth-child(2) a', 'href', route('audit.show', $older));
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-06: Lihat Detail
    |--------------------------------------------------------------------------
    */

    public function test_tc06_detail_shows_before_and_after_values(): void
    {
        $admin = $this->fixtureUser('admin');
        $id = $this->audit($admin, 501, 'ubah', now()->toDateTimeString());
        DB::table('audit_logs')->where('id', $id)->update([
            'before_values' => json_encode(['status' => 'open']),
            'after_values' => json_encode(['status' => 'in_progress']),
        ]);

        $this->browse(function (Browser $browser) use ($admin, $id): void {
            $browser->loginAs($admin)->visitRoute('audit.index')
                ->click('tbody a[href="'.route('audit.show', $id).'"]')
                ->waitForText('Detail Jejak Audit')
                ->assertSeeIn('thead', 'Sebelum', true)->assertSeeIn('thead', 'Sesudah', true)
                ->assertSeeIn('tbody th', 'Status', true)
                ->assertSeeIn('tbody td:first-of-type', 'Open')
                ->assertSeeIn('tbody td:last-of-type', 'Proses');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-07: Pencarian
    |--------------------------------------------------------------------------
    */

    public function test_tc07_search_by_actor_name_or_entity_id(): void
    {
        $this->withAuditList(function (Browser $browser, User $admin, int $base, string $date): void {
            $this->filter($browser, ['q' => $admin->name]);
            $this->assertRows($browser, [$base, $base + 2, $base + 3]);
            $this->filter($browser, ['q' => (string) ($base + 1)]);
            $this->assertRows($browser, [$base + 1]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-08: Filter Aktivitas
    |--------------------------------------------------------------------------
    */

    public function test_tc08_filter_by_activity(): void
    {
        $this->withAuditList(function (Browser $browser, User $admin, int $base, string $date): void {
            $this->filter($browser, ['action' => 'hapus']);
            $this->assertRows($browser, [$base, $base + 1, $base + 3]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-09: Filter Tanggal
    |--------------------------------------------------------------------------
    */

    public function test_tc09_filter_by_date(): void
    {
        $this->withAuditList(function (Browser $browser, User $admin, int $base, string $date): void {
            $this->filter($browser, ['date' => $date]);
            $this->assertRows($browser, [$base, $base + 1, $base + 2]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-10: Kombinasi Pencarian dan Filter
    |--------------------------------------------------------------------------
    */

    public function test_tc10_combined_search_activity_and_date(): void
    {
        $this->withAuditList(function (Browser $browser, User $admin, int $base, string $date): void {
            $this->filter($browser, ['q' => $admin->name, 'action' => 'hapus', 'date' => $date]);
            $this->assertRows($browser, [$base]);

        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-11: Reset Filter
    |--------------------------------------------------------------------------
    */

    public function test_tc11_reset_restores_all_entries(): void
    {
        $this->withAuditList(function (Browser $browser, User $admin, int $base, string $date): void {
            $this->filter($browser, ['q' => $admin->name, 'action' => 'hapus', 'date' => $date]);
            $this->assertRows($browser, [$base]);
            $browser->waitForReload(fn (Browser $page) => $page->clickLink('Reset'))
                ->assertInputValue('q', '')->assertSelected('action', '')->assertInputValue('date', '');
            $this->assertRows($browser, [$base, $base + 1, $base + 2, $base + 3]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-12: Paginasi
    |--------------------------------------------------------------------------
    */

    public function test_tc12_pagination_preserves_filters(): void
    {
        $admin = $this->fixtureUser('admin');
        $time = now()->subDay()->startOfHour();
        $date = $time->copy()->timezone(IdFormat::TZ)->toDateString();
        $base = random_int(1000000000, 2000000000);
        foreach (range($base, $base + 15) as $id) {
            $this->audit($admin, $id, 'arsip', $time->toDateTimeString());
        }

        $this->browse(function (Browser $browser) use ($admin, $date, $base): void {
            $browser->loginAs($admin)->visitRoute('audit.index');
            $this->filter($browser, ['q' => $admin->name, 'action' => 'hapus', 'date' => $date]);
            $this->assertRows($browser, range($base + 1, $base + 15));
            $browser->waitForReload(fn (Browser $page) => $page->clickLink('Berikutnya'))
                ->assertInputValue('q', $admin->name)->assertSelected('action', 'hapus')->assertInputValue('date', $date);
            $this->assertRows($browser, [$base]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-13: Hasil Tidak Ditemukan
    |--------------------------------------------------------------------------
    */

    public function test_tc13_unknown_keyword_returns_no_results(): void
    {
        $admin = $this->fixtureUser('admin');
        $this->audit($admin, 1201, 'tambah', now()->toDateTimeString());
        $this->browse(function (Browser $browser) use ($admin): void {
            $browser->loginAs($admin)->visitRoute('audit.index');
            $this->filter($browser, ['q' => (string) Str::uuid()]);
            $browser->assertSeeIn('tbody', 'Data tidak ditemukan.')->assertMissing('tbody a');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-14: Daftar Kosong
    |--------------------------------------------------------------------------
    */

    public function test_tc14_admin_sees_empty_list_when_no_audit_exists(): void
    {
        if (DB::table('audit_logs')->where('entity_type', 'hazard_report')
            ->whereIn('action', ['tambah', 'hazard.create', 'ubah', 'arsip', 'hapus', 'pulihkan'])->exists()) {
            $this->markTestSkipped('TC-14 memerlukan database Dusk tanpa catatan audit laporan bahaya.');
        }

        $admin = $this->fixtureUser('admin');
        $this->browse(function (Browser $browser) use ($admin): void {
            $this->login($browser, $admin);
            $browser->visitRoute('audit.index')->assertSeeIn('tbody', 'Belum ada catatan audit.');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-15: Akses oleh Karyawan
    |--------------------------------------------------------------------------
    */

    public function test_tc15_employee_cannot_see_menu_or_access_audit(): void
    {
        $this->assertAccessDenied($this->fixtureUser('employee'));
    }

    /*
    |--------------------------------------------------------------------------
    | TC-16: Akses Tanpa Login
    |--------------------------------------------------------------------------
    */

    public function test_tc16_guest_is_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visitRoute('audit.index')->waitForLocation('/login')->assertPathIs('/login');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-17: Akses oleh Karyawan HSE
    |--------------------------------------------------------------------------
    */

    public function test_tc17_hse_employee_cannot_access_audit(): void
    {
        $this->assertAccessDenied($this->fixtureUser('employee', true));
    }

    /*
    |--------------------------------------------------------------------------
    | TC-18: Detail ID Tidak Ada
    |--------------------------------------------------------------------------
    */

    public function test_tc18_missing_audit_detail_returns_404(): void
    {
        $admin = $this->fixtureUser('admin');
        $missing = ((int) DB::table('audit_logs')->max('id')) + 1;
        $this->browse(function (Browser $browser) use ($admin, $missing): void {
            $browser->loginAs($admin);
            $this->assertErrorPage($browser, route('audit.show', $missing), 404);
        });
    }

    private function assertAccessDenied(User $employee): void
    {
        $this->browse(function (Browser $browser) use ($employee): void {
            $this->login($browser, $employee);
            $browser->assertDontSeeLink('Jejak Audit');
            $this->assertErrorPage($browser, route('audit.index'), 403);
        });
    }

    private function assertErrorPage(Browser $browser, string $url, int $status): void
    {
        $browser->visit($url)->assertSee((string) $status)
            ->waitUntil('performance.getEntriesByType("navigation")[0].responseStatus === '.$status);
    }

    private function assertAuditRow(Browser $browser, User $admin, User $actor, HazardReport $report, string $action): void
    {
        $browser->loginAs($admin)->visitRoute('audit.index');
        $this->filter($browser, ['q' => (string) $report->id]);
        $this->assertRows($browser, [$report->id]);
        $browser->assertSeeIn('tbody td:nth-child(2)', $actor->name)
            ->assertSeeIn('tbody td:nth-child(3)', $action);
    }

    private function withAuditList(callable $check): void
    {
        $admin = $this->fixtureUser('admin');
        $other = $this->fixtureUser('admin');
        $time = now()->subDay()->startOfHour();
        $date = $time->copy()->timezone(IdFormat::TZ)->toDateString();
        $base = random_int(1000000000, 2000000000);
        $this->audit($admin, $base, 'arsip', $time->toDateTimeString());
        $this->audit($other, $base + 1, 'arsip', $time->toDateTimeString());
        $this->audit($admin, $base + 2, 'tambah', $time->toDateTimeString());
        $this->audit($admin, $base + 3, 'arsip', $time->copy()->subDay()->toDateTimeString());

        $this->browse(function (Browser $browser) use ($admin, $base, $date, $check): void {
            $browser->loginAs($admin)->visitRoute('audit.index');
            $check($browser, $admin, $base, $date);
        });
    }

    /** @param list<int> $ids */
    private function assertRows(Browser $browser, array $ids): void
    {
        $actual = $browser->script('return Array.from(document.querySelectorAll("tbody td:nth-child(4)"), cell => cell.textContent.trim())')[0];
        $this->assertEqualsCanonicalizing(array_map(fn (int $id): string => 'Laporan Bahaya #'.$id, $ids), $actual);
    }

    private function fixtureUser(string $role, bool $hse = false): User
    {
        $department = Department::query()->where('is_hse', $hse)->where('is_active', true)->firstOrFail();
        $username = 'pbi29_'.Str::lower(Str::random(12));
        $user = User::factory()->create([
            'username' => $username, 'name' => 'Audit '.$username, 'role' => $role,
            'department_id' => $department->id,
        ]);
        $this->users[] = $user;

        return $user;
    }

    private function login(Browser $browser, User $user): void
    {
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit('/login')->waitFor('input[name="login"]')
            ->type('login', $user->username)->type('password', 'password')
            ->click('button[type="submit"]')->waitForLocation('/dashboard');
    }

    /** @param array{q?: string, action?: string, date?: string} $filters */
    private function filter(Browser $browser, array $filters): void
    {
        $browser->type('q', $filters['q'] ?? '')->select('action', $filters['action'] ?? '')
            ->value('input[name="date"]', $filters['date'] ?? '')
            ->waitForReload(fn (Browser $page) => $page->press('Terapkan'));
    }

    private function audit(User $actor, int $entityId, string $action, string $time): int
    {
        return DB::table('audit_logs')->insertGetId([
            'actor_id' => $actor->id, 'entity_type' => 'hazard_report', 'entity_id' => $entityId,
            'action' => $action, 'created_at' => $time, 'updated_at' => $time,
        ]);
    }
}
