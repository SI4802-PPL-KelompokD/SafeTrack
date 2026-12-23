<?php

namespace Tests\Browser;

use App\Events\HazardStatusUpdated;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class Pbi14HazardStatusBrowserTest extends DuskTestCase
{
    private ?HazardReport $report = null;

    private ?string $evidencePhoto = null;

    private ?Department $warehouse = null;

    /** @var list<User> */
    private array $fixtureUsers = [];

    protected function tearDown(): void
    {
        try {
            if ($this->report !== null) {
                foreach ($this->report->resolutions as $resolution) {
                    $resolution->photos()->delete();
                    $resolution->delete();
                }
                $this->report->histories()->delete();
                DB::table('audit_logs')->where('entity_type', 'hazard_report')->where('entity_id', $this->report->id)->delete();
                $this->report->forceDelete();
            }

            if ($this->evidencePhoto !== null) {
                Storage::disk('local')->delete($this->evidencePhoto);
            }

            foreach ($this->fixtureUsers as $user) {
                $user->notifications()->delete();
                DB::table('user_sessions')->where('user_id', $user->id)->delete();
                $user->sapEntries()->delete();
                $user->sapMonthlySummaries()->delete();
                DB::table('sap_log_perhitungan')->where('user_id', $user->id)->delete();
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }

            $this->warehouse?->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function test_ts14_01_tc14_01_admin_opens_detail_from_report_list(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visit('/laporan-bahaya')->waitForLink($report->title);
            $this->pauseForObservation($browser);
            $browser->clickLink($report->title)
                ->waitForLocation('/laporan-bahaya/'.$report->id)
                ->assertSeeIn('.page-head', 'Open')->assertSeeLink('Ubah Status');
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });
        $this->assertNull($report->refresh()->assigned_admin_id);
    }

    public function test_ts14_02_tc14_02_admin_updates_open_to_in_progress(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $browser->assertMissing('#ubah-status textarea')
                ->assertPresent('#ubah-status option[value="closed"]');
            $this->submitStatus($browser, 'in_progress');
            $browser->assertSee('Status laporan berhasil diperbarui.')
                ->assertSeeIn('.page-head', 'Proses')
                ->assertSeeIn('[aria-labelledby=report-info-title]', $admin->name);
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });

        $this->assertSame('in_progress', $report->refresh()->status);
        $this->assertSame($admin->id, $report->assigned_admin_id);
    }

    public function test_ts14_02_tc14_03_status_history_is_visible_after_reload(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $this->submitStatus($browser, 'in_progress');
            $history = $report->histories()->sole();
            $browser->refresh()->waitFor('.hazard-history')
                ->assertSeeIn('.hazard-history', 'Open → Proses')
                ->assertSeeIn('.hazard-history', $admin->name)
                ->assertSeeIn('.hazard-history', IdFormat::dateTime($history->created_at));
            $this->assertSame($admin->id, $history->actor_id);
            $this->assertNull($history->reason);
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });
    }

    public function test_ts14_02_tc14_04_admin_closes_open_report_with_approved_photo(): void
    {
        [$admin, $report] = $this->fixture();
        $report->update(['assigned_admin_id' => $admin->id]);
        $this->attachAcceptedEvidence($report);

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $this->submitStatus($browser, 'closed');
            $browser->assertSeeIn('.page-head', 'Selesai')
                ->assertSeeIn('.hazard-history', 'Open → Selesai');
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });

        $this->assertSame('closed', $report->refresh()->status);
        $this->assertNotNull($report->closed_at);
        $this->assertSame($admin->id, $report->histories()->sole()->actor_id);
    }

    public function test_ts14_03_tc14_05_other_admin_cannot_see_update_action(): void
    {
        [$owner, $report] = $this->fixture();
        $otherAdmin = $this->admin('Dewi Lestari', 'dewi.hse');
        $report->update(['assigned_admin_id' => $owner->id]);

        $this->browse(function (Browser $browser) use ($owner, $otherAdmin, $report): void {
            $this->login($browser, $otherAdmin);
            $browser->visit('/laporan-bahaya/'.$report->id)
                ->assertSeeIn('[aria-labelledby=report-info-title]', $owner->name)
                ->assertDontSeeLink('Ubah Status');
            $this->pauseForObservation($browser);
            $browser->visit('/laporan-bahaya/'.$report->id.'?ubah-status=1')
                ->assertMissing('#ubah-status');
            $this->startStatusRequest($browser, $report->id, 'in_progress');
            $this->assertSame(403, $this->statusResponse($browser)['status']);
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });

        $this->assertSame('open', $report->refresh()->status);
        $this->assertSame($owner->id, $report->assigned_admin_id);
        $this->assertSame(0, $report->histories()->count());
    }

    public function test_ts14_03_tc14_06_missing_status_is_rejected(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $this->startStatusRequest($browser, $report->id, '');
            $response = $this->statusResponse($browser);
            $this->assertSame(422, $response['status']);
            $this->assertContains('Pilih status baru.', $response['body']['errors']['status']);
        });

        $this->assertOpenAndUnchanged($report);
    }

    public function test_ts14_03_tc14_07_invalid_status_is_rejected(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visitRoute('hazards.show', $report);
            $this->startStatusRequest($browser, $report->id, 'invalid');
            $response = $this->statusResponse($browser);
            $this->assertSame(422, $response['status']);
            $this->assertContains('Status laporan tidak valid.', $response['body']['errors']['status']);
        });

        $this->assertOpenAndUnchanged($report);
    }

    public function test_ts14_04_tc14_08_open_report_shows_error_when_selected_closure_has_no_evidence(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $browser->assertMissing('#ubah-status textarea');
            $this->submitStatus($browser, 'closed');
            $browser->waitFor('#status-error')->assertSeeIn('#status-error', 'Laporan hanya dapat diselesaikan');
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });
        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertNull($report->closed_at);
        $this->assertSame(0, $report->histories()->count());
    }

    public function test_ts14_04_tc14_09_employee_cannot_update_status(): void
    {
        [, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($report): void {
            $this->login($browser, $report->reporter);
            $browser->visitRoute('hazards.show', $report)->assertDontSeeLink('Ubah Status');
            $this->startStatusRequest($browser, $report->id, 'in_progress');
            $this->assertSame(403, $this->statusResponse($browser)['status']);
        });

        $this->assertOpenAndUnchanged($report);
    }

    public function test_ts14_04_tc14_10_guest_cannot_access_form_or_update_status(): void
    {
        [, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($report): void {
            $browser->visit(route('hazards.show', [$report, 'ubah-status' => 1]))
                ->waitForLocation('/login')->assertMissing('#ubah-status');
            $this->startStatusRequest($browser, $report->id, 'in_progress');
            $this->assertSame(401, $this->statusResponse($browser)['status']);
        });

        $this->assertOpenAndUnchanged($report);
    }

    public function test_ts14_04_tc14_11_missing_report_returns_not_found(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $browser->visitRoute('hazards.show', $report);
            $this->startStatusRequest($browser, 0, 'in_progress');
            $this->assertSame(404, $this->statusResponse($browser)['status']);
        });

        $this->assertOpenAndUnchanged($report);
        $this->assertDatabaseMissing('hazard_history_status', ['hazard_report_id' => 0]);
    }

    public function test_ts14_05_tc14_12_only_one_admin_wins_concurrent_browser_requests(): void
    {
        [$firstAdmin, $report] = $this->fixture($this->admin('Admin 1', 'admin1'));
        $secondAdmin = $this->admin('Admin 2', 'admin2');
        $this->assertOpenAndUnchanged($report);

        $this->browse(function (Browser $first, Browser $second) use ($firstAdmin, $secondAdmin, $report): void {
            foreach ([[$first, $second, $firstAdmin], [$second, $first, $secondAdmin]] as $index => [$browser, $otherBrowser, $admin]) {
                $this->showAdminSession($browser, $otherBrowser);
                $this->login($browser, $admin);
                $browser->assertAuthenticatedAs($admin)->visitRoute('hazards.show', $report)
                    ->assertSeeIn('.page-head', $report->title)
                    ->assertSeeIn('.page-head', 'Open');
                $this->evidence($browser, 'admin-'.($index + 1).'-open');
                $this->pauseForObservation($browser, 3500);
                $browser->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                    ->waitFor('#ubah-status select')->select('#ubah-status select', 'in_progress')
                    ->assertSelected('#ubah-status select', 'in_progress');
                $this->evidence($browser, 'admin-'.($index + 1).'-siap-ubah-ke-proses');
                $this->pauseForObservation($browser, 3500);
            }

            $firstStatus = $first->value('#ubah-status select');
            $secondStatus = $second->value('#ubah-status select');
            DB::beginTransaction();
            try {
                HazardReport::query()->lockForUpdate()->findOrFail($report->id);
                $this->startStatusRequest($first, $report->id, $firstStatus);
                $this->startStatusRequest($second, $report->id, $secondStatus);

                $deadline = microtime(true) + 6;
                do {
                    $waiting = collect(DB::select('SHOW FULL PROCESSLIST'))
                        ->filter(fn (object $process): bool => $process->db === 'safetrack_dusk'
                            && str_contains(strtolower($process->Info ?? ''), 'from `hazard_reports`')
                            && str_contains(strtolower($process->Info ?? ''), 'for update'))->count();
                    if ($waiting >= 2) {
                        break;
                    }
                    usleep(20000);
                } while (microtime(true) < $deadline);

                $this->assertSame(2, $waiting, 'Kedua request harus menunggu row lock. Jalankan server dengan PHP_CLI_SERVER_WORKERS=4 dan --no-reload.');
            } finally {
                DB::rollBack();
            }

            $firstResponse = $this->statusResponse($first);
            $secondResponse = $this->statusResponse($second);
            $this->assertEqualsCanonicalizing([200, 403], [$firstResponse['status'], $secondResponse['status']]);

            $firstAdminWon = $firstResponse['status'] === 200;
            $winner = $firstAdminWon ? $firstAdmin : $secondAdmin;
            $winningResponse = $firstAdminWon ? $firstResponse : $secondResponse;
            $losingResponse = $firstAdminWon ? $secondResponse : $firstResponse;
            $this->assertTrue($winningResponse['redirected']);
            $this->assertSame(route('hazards.show', $report), $winningResponse['url']);
            $this->assertFalse($losingResponse['redirected']);

            $this->assertSame($winner->id, $report->refresh()->assigned_admin_id);
            $this->assertSame('in_progress', $report->status);
            $history = $report->histories()->sole();
            $this->assertSame($winner->id, $history->actor_id);
            $this->assertSame('open', $history->from_status);
            $this->assertSame('in_progress', $history->to_status);

            foreach ([[$first, $second, $firstResponse], [$second, $first, $secondResponse]] as $index => [$browser, $otherBrowser, $response]) {
                $this->showAdminSession($browser, $otherBrowser);
                $browser->visitRoute('hazards.show', $report)->waitFor('.hazard-history')
                    ->assertSeeIn('.page-head', 'Proses')
                    ->assertSeeIn('[aria-labelledby=report-info-title]', $winner->name)
                    ->assertSeeIn('.hazard-history', 'Open → Proses');
                if ($response['status'] === 403) {
                    $browser->assertDontSeeLink('Ubah Status');
                }
                $browser->scrollIntoView('.hazard-history');
                $this->evidence($browser, 'admin-'.($index + 1).'-riwayat-http-'.$response['status']);
                $this->pauseForObservation($browser, 3500);
            }
        });
    }

    public function test_ts14_05_tc14_13_history_insert_failure_rolls_back_status_and_claim(): void
    {
        [$admin, $report] = $this->fixture();
        $trigger = 'pbi14_fail_history_'.Str::lower(Str::random(12));
        $reportId = (int) $report->id;
        DB::unprepared("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON hazard_history_status FOR EACH ROW
            BEGIN
                IF NEW.hazard_report_id = {$reportId} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PBI14 Dusk simulated history failure';
                END IF;
            END");

        try {
            $this->browse(function (Browser $browser) use ($admin, $report): void {
                $this->login($browser, $admin);
                $browser->visitRoute('hazards.show', $report);
                $this->startStatusRequest($browser, $report->id, 'in_progress');
                $this->assertSame(500, $this->statusResponse($browser)['status']);
            });
        } finally {
            DB::unprepared("DROP TRIGGER `{$trigger}`");
        }

        $this->assertOpenAndUnchanged($report);
    }

    public function test_ts14_06_tc14_14_status_update_records_audit_and_notifies_reporter_when_available(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $this->submitStatus($browser, 'in_progress');
            $browser->assertSeeIn('.page-head', 'Proses');
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });

        $audit = DB::table('audit_logs')->where('entity_type', 'hazard_report')
            ->where('entity_id', $report->id)
            ->where('action', '!=', 'claim')
            ->sole();
        $this->assertSame('ubah', $audit->action);
        $this->assertSame($admin->id, $audit->actor_id);

        if (! Event::hasListeners(HazardStatusUpdated::class)) {
            $this->markTestSkipped('Audit tercatat. Pengiriman notifikasi menunggu listener PBI-26.');
        }

        $this->assertSame(1, $report->reporter->notifications()->count());
    }

    public function test_ts14_06_tc14_15_cancel_discards_unsaved_changes(): void
    {
        [$admin, $report] = $this->fixture();

        $this->browse(function (Browser $browser) use ($admin, $report): void {
            $this->login($browser, $admin);
            $this->openStatusForm($browser, $report);
            $browser->value('#ubah-status select', 'in_progress')->assertSelected('status', 'in_progress');
            $this->pauseForObservation($browser);
            $browser->clickLink('Batal')
                ->waitUntilMissing('#ubah-status')->assertPathIs('/laporan-bahaya/'.$report->id)
                ->assertSeeIn('.page-head', 'Open')->assertSee('Belum ada riwayat.');
            $this->pauseForObservation($browser);
            $this->evidence($browser);
        });
        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertSame(0, $report->histories()->count());
    }

    private function openStatusForm(Browser $browser, HazardReport $report): void
    {
        $browser->visitRoute('hazards.show', $report)->waitForLink('Ubah Status');
        $this->pauseForObservation($browser);
        $browser->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
            ->waitFor('#ubah-status select');
        $this->pauseForObservation($browser);
    }

    private function submitStatus(Browser $browser, string $status): void
    {
        $browser->value('#ubah-status select', $status)->assertSelected('status', $status);
        $this->pauseForObservation($browser);
        $browser->waitForReload(fn (Browser $page) => $page->script('document.querySelector("#ubah-status form").requestSubmit();'));
    }

    private function startStatusRequest(Browser $browser, int $reportId, string $status): void
    {
        $browser->driver->executeScript(<<<'JS'
            window.pbi14Response = null;
            fetch(arguments[0], {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content
                        ?? document.querySelector('input[name="_token"]').value
                },
                body: new URLSearchParams({_method: 'PATCH', status: arguments[1]})
            }).then(async response => {
                const body = response.headers.get('content-type')?.includes('application/json')
                    ? await response.json() : null;
                window.pbi14Response = {status: response.status, body, redirected: response.redirected, url: response.url};
            }).catch(error => {
                window.pbi14Response = {status: 0, body: String(error), redirected: false, url: ''};
            });
            JS, [route('hazards.status.update', $reportId, absolute: false), $status]);
    }

    /** @return array{status: int, body: mixed, redirected: bool, url: string} */
    private function statusResponse(Browser $browser): array
    {
        $browser->waitUntil('window.pbi14Response !== null');

        return $browser->driver->executeScript('return window.pbi14Response;');
    }

    private function assertOpenAndUnchanged(HazardReport $report): void
    {
        $this->assertSame('open', $report->refresh()->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertSame(0, $report->histories()->count());
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'hazard_report', 'entity_id' => $report->id]);
    }

    private function attachAcceptedEvidence(HazardReport $report): void
    {
        $resolution = $report->resolutions()->create([
            'submitted_by' => $report->reporter_id,
            'department_id' => $report->reporter_department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => 'Tumpahan oli sudah dibersihkan. Kebocoran sudah diperbaiki dan jalur forklift sudah aman untuk digunakan kembali.',
            'status' => 'accepted',
            'submitted_at' => now(),
        ]);
        $this->evidencePhoto = 'dusk-pbi14/'.Str::uuid().'.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $this->assertTrue(Storage::disk('local')->put($this->evidencePhoto, $png));
        $resolution->photos()->create([
            'uploaded_by' => $report->reporter_id,
            'disk' => 'local',
            'path' => $this->evidencePhoto,
            'original_name' => 'jalur-forklift-setelah-dibersihkan.png',
            'mime_type' => 'image/png',
            'size_bytes' => strlen($png),
        ]);
    }

    /** @return array{User, HazardReport} */
    private function fixture(?User $admin = null): array
    {
        $admin ??= $this->admin();
        $this->warehouse = Department::query()->create([
            'code' => 'GDG-'.Str::upper(Str::random(8)),
            'name' => 'Operasional Gudang',
        ]);
        $reporter = User::factory()->create([
            'name' => 'Bima Saputra',
            'username' => 'bima.gudang.'.Str::lower(Str::random(6)),
            'department_id' => $this->warehouse->id,
        ]);
        $this->fixtureUsers[] = $reporter;
        $this->report = HazardReport::factory()->open()->create([
            'reporter_id' => $reporter->id,
            'title' => 'Genangan oli di jalur forklift',
            'location' => 'Gudang Bahan Baku, dekat pintu 2',
            'description' => 'Oli menetes dari forklift yang diparkir dan menggenang di jalur menuju area bongkar muat. Lantai menjadi licin dan pekerja bisa terpeleset.',
            'immediate_action' => 'Petugas gudang memasang rambu lantai licin dan mengalihkan lalu lintas forklift ke jalur lain.',
        ]);

        return [$admin, $this->report];
    }

    private function admin(string $name = 'Rina Pratiwi', string $username = 'rina.hse'): User
    {
        $admin = User::factory()->create([
            'name' => $name,
            'username' => $username.'.'.Str::lower(Str::random(6)),
            'role' => 'admin',
        ]);
        $this->fixtureUsers[] = $admin;

        return $admin;
    }

    private function login(Browser $browser, User $user): void
    {
        $browser->visit('/login')->waitFor('input[name="login"]');
        $this->pauseForObservation($browser);
        $browser->type('login', $user->username)->type('password', 'password');
        $this->pauseForObservation($browser);
        $browser->click('button[type="submit"]')->waitForLocation('/dashboard');
        $this->pauseForObservation($browser);
    }

    private function showAdminSession(Browser $browser, Browser $otherBrowser): void
    {
        if (! config('dusk.headless')) {
            $otherBrowser->driver->manage()->window()->minimize();
            $browser->maximize();
        }
    }

    private function pauseForObservation(Browser $browser, int $defaultMilliseconds = 1500): void
    {
        $milliseconds = (int) env('DUSK_PBI14_STEP_MS', config('dusk.headless') ? 0 : $defaultMilliseconds);

        $browser->pauseIf($milliseconds > 0, $milliseconds);
    }
}
