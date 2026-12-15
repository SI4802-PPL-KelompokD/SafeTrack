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
use PHPUnit\Framework\Attributes\TestWith;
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

    public function test_tc01_tc02_tc03_tc04_tc05_tc07_tc09_tc10_tc22_report_lifecycle_is_visible_in_audit(): void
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
                ->type('location', 'Area produksi')
                ->type('description', 'Kabel terbuka di area produksi.')
                ->select('category_id', (string) $category->id)
                ->select('risk_level', 'high')
                ->type('immediate_action', 'Pasang tanda peringatan.')
                ->attach('photos[]', $this->photo);

            $browser->waitForReload(fn (Browser $page) => $page->script('document.querySelector("form:has(input[name=title])").noValidate = true; document.querySelector("form:has(input[name=title])").requestSubmit();'))
                ->assertSee('Judul laporan wajib diisi.');
            $this->assertDatabaseMissing('audit_logs', ['actor_id' => $employee->id, 'action' => 'hazard.create']);

            $started = now()->toDateTimeString();
            $browser->type('title', $title)
                ->attach('photos[]', $this->photo)
                ->script('Date.now = () => 0;');
            $browser->click('#hazardSubmit')->waitForText('Laporan terkirim dan menunggu verifikasi HSE.');
            $report = HazardReport::query()->where('title', $title)->firstOrFail();
            $entry = DB::table('audit_logs')->where('actor_id', $employee->id)->where('entity_id', $report->id)
                ->where('entity_type', 'hazard_report')->where('action', 'hazard.create')->sole();
            $this->assertGreaterThanOrEqual($started, (string) $entry->created_at);
            $this->assertLessThanOrEqual(now()->toDateTimeString(), (string) $entry->created_at);

            // Verifikasi awal belum tersedia di UI. Siapkan prasyarat PBI-14 tanpa membuat entri Ubah tambahan.
            $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
            DB::table('hazard_reports')->where('id', $report->id)->update(['status' => HazardReport::STATUS_OPEN]);

            $this->login($browser, $admin);
            $browser->visitRoute('hazards.show', $report)->waitForLink('Ubah Status')
                ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                ->waitFor('#ubah-status select')->select('status', 'in_progress')
                ->waitForReload(fn (Browser $page) => $page->script('document.querySelector("#ubah-status form").requestSubmit();'))
                ->waitForText('Status laporan berhasil diperbarui.');

            $browser->visit('/laporan-bahaya?q=HZ-'.$report->id)
                ->waitFor('@delete-report-'.$report->id)->click('@delete-report-'.$report->id)
                ->waitFor('#deleteModal')->click('@cancel-delete');
            $this->assertDatabaseMissing('audit_logs', [
                'entity_type' => 'hazard_report', 'entity_id' => $report->id, 'action' => 'arsip',
            ]);

            $browser->click('@delete-report-'.$report->id)->waitFor('#deleteModal')
                ->type('#deleteReason', 'Laporan ini dibuat untuk pengujian jejak audit.')
                ->click('@confirm-delete')->waitForText('Laporan bahaya berhasil dihapus.')
                ->visit('/laporan-bahaya?archive=1&q=HZ-'.$report->id)
                ->waitFor('@restore-report-'.$report->id)->click('@restore-report-'.$report->id)
                ->waitFor('#restoreModal')->click('@confirm-restore')->waitForText('Laporan bahaya berhasil dipulihkan.');

            $browser->clickLink('Jejak Audit')->waitForLocation('/jejak-audit')->waitFor('thead')
                ->assertSeeIn('thead', 'Waktu', true)->assertSeeIn('thead', 'Pelaku', true)
                ->assertSeeIn('thead', 'Aktivitas', true)->assertSeeIn('thead', 'Data terdampak', true);
            $this->filter($browser, ['q' => (string) $report->id]);
            $browser->assertSeeIn('tbody tr:nth-child(1)', 'Pulihkan')
                ->assertSeeIn('tbody tr:nth-child(2)', 'Hapus')
                ->assertSeeIn('tbody tr:nth-child(3)', 'Ubah')
                ->assertSeeIn('tbody tr:nth-child(4)', 'Tambah')
                ->assertSeeIn('tbody tr:nth-child(4)', $employee->name)
                ->assertSeeIn('tbody tr:nth-child(3)', $admin->name)
                ->assertMissing('tbody tr:nth-child(5)')
                ->click('tbody tr:nth-child(3) a')
                ->waitForText('Detail Jejak Audit')
                ->assertSeeIn('tbody', 'Open')->assertSeeIn('tbody', 'Proses');
        });
    }

    public function test_tc06_tc11_to_tc16_tc25_filters_reset_and_pagination(): void
    {
        $admin = $this->fixtureUser('admin');
        $other = $this->fixtureUser('admin');
        $now = now()->subDay()->startOfHour();
        $date = $now->copy()->timezone(IdFormat::TZ)->toDateString();
        $firstId = random_int(1000000000, 2000000000);

        foreach (range($firstId, $firstId + 15) as $id) {
            $this->audit($admin, $id, 'arsip', $now->toDateTimeString());
        }
        $this->audit($other, $firstId + 16, 'arsip', $now->toDateTimeString());
        $this->audit($admin, $firstId + 17, 'tambah', $now->toDateTimeString());
        $this->audit($admin, $firstId + 18, 'arsip', $now->copy()->subDay()->toDateTimeString());

        $this->browse(function (Browser $browser) use ($admin, $other, $date, $firstId): void {
            $this->login($browser, $admin);
            $browser->visitRoute('audit.index');

            $this->filter($browser, ['q' => (string) ($firstId + 16)]);
            $browser->assertSeeIn('tbody', $other->name)->assertMissing('tbody tr:nth-child(2)');
            $this->filter($browser, ['q' => 'Hapus']);
            $browser->assertSeeIn('tbody', 'Hapus')->assertDontSeeIn('tbody', 'Tambah');

            $this->filter($browser, ['q' => $admin->username, 'action' => 'hapus', 'date' => $date]);
            $browser->assertSeeIn('tbody tr:first-child', 'Laporan Bahaya #'.($firstId + 15))
                ->assertPresent('tbody tr:nth-child(15)')->assertMissing('tbody tr:nth-child(16)')
                ->assertDontSeeIn('tbody', $other->name)
                ->waitForReload(fn (Browser $page) => $page->clickLink('Berikutnya'))
                ->assertInputValue('q', $admin->username)->assertSelected('action', 'hapus')
                ->assertInputValue('date', $date)
                ->assertSeeIn('tbody', 'Laporan Bahaya #'.$firstId)->assertMissing('tbody tr:nth-child(2)')
                ->waitForReload(fn (Browser $page) => $page->clickLink('Reset'))
                ->assertInputValue('q', '')->assertSelected('action', '')->assertInputValue('date', '');

            $this->filter($browser, ['q' => (string) Str::uuid()]);
            $browser->assertSeeIn('tbody', 'Data tidak ditemukan.');
        });
    }

    public function test_tc17_admin_sees_empty_list_when_no_audit_exists(): void
    {
        if (DB::table('audit_logs')->where('entity_type', 'hazard_report')
            ->whereIn('action', ['tambah', 'hazard.create', 'ubah', 'arsip', 'hapus', 'pulihkan'])->exists()) {
            $this->markTestSkipped('TC-17 memerlukan database Dusk tanpa catatan audit laporan bahaya.');
        }

        $admin = $this->fixtureUser('admin');
        $this->browse(function (Browser $browser) use ($admin): void {
            $this->login($browser, $admin);
            $browser->visitRoute('audit.index')->assertSeeIn('tbody', 'Belum ada catatan audit.');
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_tc18_tc23_employees_cannot_open_list_or_detail(bool $hse): void
    {
        $employee = $this->fixtureUser('employee', $hse);
        $admin = $this->fixtureUser('admin');
        $id = $this->audit($admin, 123, 'tambah', now()->toDateTimeString());

        $this->browse(function (Browser $browser) use ($employee, $id): void {
            $this->login($browser, $employee);
            $browser->assertDontSeeLink('Jejak Audit');
            $this->assertHttpStatus($browser, '/jejak-audit', 403);
            $this->assertHttpStatus($browser, '/jejak-audit/'.$id, 403);
        });
    }

    public function test_tc19_guest_is_redirected_from_list_and_detail(): void
    {
        $this->browse(function (Browser $browser): void {
            foreach (['/jejak-audit', '/jejak-audit/1'] as $path) {
                $browser->visit($path)->waitForLocation('/login')->assertPathIs('/login');
            }
        });
    }

    public function test_tc20_tc24_audit_is_read_only_and_missing_detail_returns_404(): void
    {
        $admin = $this->fixtureUser('admin');
        $id = $this->audit($admin, 456, 'tambah', now()->toDateTimeString());
        $missing = ((int) DB::table('audit_logs')->max('id')) + 1;

        $this->browse(function (Browser $browser) use ($admin, $id, $missing): void {
            $this->login($browser, $admin);
            $browser->visitRoute('audit.show', $id)->assertSee('Detail Jejak Audit')
                ->assertDontSeeLink('Ubah')->assertDontSeeLink('Hapus');
            $this->assertHttpStatus($browser, '/jejak-audit/'.$id, 405, 'PUT');
            $this->assertHttpStatus($browser, '/jejak-audit/'.$id, 405, 'DELETE');
            $this->assertHttpStatus($browser, '/jejak-audit/'.$missing, 404);
        });

        $this->assertDatabaseHas('audit_logs', ['id' => $id, 'action' => 'tambah']);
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

    /** @param array{q: string, action?: string, date?: string} $filters */
    private function filter(Browser $browser, array $filters): void
    {
        $browser->type('q', $filters['q'])->select('action', $filters['action'] ?? '')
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

    private function assertHttpStatus(Browser $browser, string $path, int $status, string $method = 'GET'): void
    {
        $browser->driver->executeScript(<<<'JS'
            window.pbi29Status = null;
            const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
            fetch(arguments[0], {method: arguments[1], headers: {'X-CSRF-TOKEN': token}})
                .then(response => window.pbi29Status = response.status)
                .catch(() => window.pbi29Status = -1);
            JS, [$path, $method]);

        $browser->waitUntil('window.pbi29Status !== null');
        $this->assertSame($status, $browser->script('return window.pbi29Status')[0]);
    }
}
