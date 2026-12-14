<?php

namespace Tests\Browser;

use App\Models\HazardReport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class Pbi16HazardReportDeleteBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    private User $admin;

    private User $karyawan;

    private HazardReport $report;

    private string $deletionReason = 'Laporan ganda dengan laporan sebelumnya';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\DemoSeeder::class);

        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->karyawan = User::where('username', 'karyawan')->firstOrFail();

        $this->report = HazardReport::factory()->create([
            'reporter_id' => $this->karyawan->id,
            'title' => 'Kabel terkelupas di area produksi',
        ]);
    }

    /**
     * Memberikan jeda antaraksi browser.
     */
    private function slow(Browser $browser): Browser
    {
        return $browser->pause((int) env('DUSK_SLOWMO', 700));
    }

    /**
     * Login melalui halaman login aplikasi.
     */
    private function loginAs(Browser $browser, string $username): void
    {
        $browser->visit('/login')
            ->waitFor('input[name="login"]')
            ->type('login', $username)
            ->type('password', 'DemoOnly!2026')
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard');
    }

    /**
     * Mengirim request menggunakan form HTML melalui JavaScript.
     *
     * Form menggunakan POST dengan method spoofing Laravel.
     * Token CSRF diambil dari meta tag atau input halaman.
     */
    private function submitRequestWithForm(
        Browser $browser,
        string $method,
        string $action,
        array $fields = []
    ): void {
        $browser->driver->executeScript(
            <<<'JS'
                const method = arguments[0];
                const action = arguments[1];
                const fields = arguments[2];

                const token =
                    document.querySelector('meta[name="csrf-token"]')?.content
                    || document.querySelector('input[name="_token"]')?.value;

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = action;

                const addInput = (name, value) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.appendChild(input);
                };

                if (token) {
                    addInput('_token', token);
                }

                addInput('_method', method);

                Object.entries(fields).forEach(([name, value]) => {
                    addInput(name, value);
                });

                document.body.appendChild(form);
                form.submit();
            JS,
            [$method, $action, (object) $fields]
        );
    }

    /**
     * TC-01: Admin dapat melihat tombol hapus pada daftar laporan.
     */
    public function test_tc01_admin_can_see_delete_button(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->waitFor('@delete-report-'.$this->report->id)
                ->assertVisible('@delete-report-'.$this->report->id);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-02: Admin menghapus laporan dan laporan masuk ke tab arsip.
     */
    public function test_tc02_admin_can_delete_report_and_see_it_in_archive(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->waitFor('@delete-report-'.$this->report->id)
                ->click('@delete-report-'.$this->report->id)
                ->waitFor('#deleteModal')
                ->assertVisible('#deleteModal')
                ->type('#deleteReason', $this->deletionReason)
                ->click('@confirm-delete')
                ->waitForText('Laporan bahaya berhasil dihapus.')
                ->assertSee('Laporan bahaya berhasil dihapus.');

            $browser->visit('/laporan-bahaya')
                ->assertDontSee('Kabel terkelupas di area produksi');

            $browser->visit('/laporan-bahaya?archive=1')
                ->assertSee('Kabel terkelupas di area produksi');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-03: Metadata penghapusan tersimpan di database.
     */
    public function test_tc03_deletion_metadata_is_saved(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->waitFor('@delete-report-'.$this->report->id)
                ->click('@delete-report-'.$this->report->id)
                ->waitFor('#deleteModal')
                ->type('#deleteReason', $this->deletionReason)
                ->click('@confirm-delete')
                ->waitForText('Laporan bahaya berhasil dihapus.');

            $report = HazardReport::withTrashed()
                ->findOrFail($this->report->id);

            $this->assertEquals($this->admin->id, $report->deleted_by);
            $this->assertEquals($this->deletionReason, $report->deletion_reason);
            $this->assertNotNull($report->deleted_at);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-04: Penghapusan tercatat di audit_logs.
     */
    public function test_tc04_delete_action_is_recorded_in_audit_logs(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->waitFor('@delete-report-'.$this->report->id)
                ->click('@delete-report-'.$this->report->id)
                ->waitFor('#deleteModal')
                ->type('#deleteReason', $this->deletionReason)
                ->click('@confirm-delete')
                ->waitForText('Laporan bahaya berhasil dihapus.');

            $this->assertDatabaseHas('audit_logs', [
                'action' => 'arsip',
                'entity_type' => 'hazard_report',
                'entity_id' => $this->report->id,
                'actor_id' => $this->admin->id,
            ]);

            $auditCount = DB::table('audit_logs')
                ->where('action', 'arsip')
                ->where('entity_type', 'hazard_report')
                ->where('entity_id', $this->report->id)
                ->count();

            $this->assertEquals(1, $auditCount);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-05: Admin membatalkan penghapusan.
     */
    public function test_tc05_admin_can_cancel_delete(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->waitFor('@delete-report-'.$this->report->id)
                ->click('@delete-report-'.$this->report->id)
                ->waitFor('#deleteModal')
                ->assertVisible('#deleteModal')
                ->click('@cancel-delete')
                ->waitUntilMissing('#deleteModal')
                ->assertVisible('@delete-report-'.$this->report->id)
                ->assertSee('Kabel terkelupas di area produksi');

            $this->assertNotNull(
                HazardReport::find($this->report->id)
            );

            $this->assertDatabaseHas('hazard_reports', [
                'id' => $this->report->id,
                'deleted_at' => null,
            ]);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-06: Admin dapat memulihkan laporan dari tab arsip.
     */
    public function test_tc06_admin_can_restore_deleted_report(): void
    {
        $this->report->delete();

        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya?archive=1')
                ->waitFor('@restore-report-'.$this->report->id)
                ->click('@restore-report-'.$this->report->id)
                ->waitFor('#restoreModal')
                ->assertVisible('#restoreModal')
                ->click('@confirm-restore')
                ->waitForText('Laporan bahaya berhasil dipulihkan.')
                ->assertSee('Laporan bahaya berhasil dipulihkan.');

            $browser->visit('/laporan-bahaya')
                ->assertSee('Kabel terkelupas di area produksi');

            $this->assertDatabaseHas('hazard_reports', [
                'id' => $this->report->id,
                'deleted_at' => null,
                'deleted_by' => null,
                'deletion_reason' => null,
            ]);

            $this->assertDatabaseHas('audit_logs', [
                'action' => 'pulihkan',
                'entity_type' => 'hazard_report',
                'entity_id' => $this->report->id,
                'actor_id' => $this->admin->id,
            ]);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-07: Alasan penghapusan kosong ditolak oleh validasi server.
     */
    public function test_tc07_empty_deletion_reason_is_rejected(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->waitFor('@delete-report-'.$this->report->id)
                ->click('@delete-report-'.$this->report->id)
                ->waitFor('#deleteModal')
                ->assertVisible('#deleteModal');

            $browser->driver->executeScript(
                <<<'JS'
                    const form = document.querySelector('#deleteForm');

                    if (form) {
                        form.noValidate = true;
                    }

                    const reason = document.querySelector('#deleteReason');

                    if (reason) {
                        reason.value = '';
                    }
                JS
            );

            $browser->click('@confirm-delete')
                ->waitForText('Alasan penghapusan wajib diisi.')
                ->assertSee('Alasan penghapusan wajib diisi.');

            $this->assertNotNull(
                HazardReport::find($this->report->id)
            );

            $this->assertDatabaseHas('hazard_reports', [
                'id' => $this->report->id,
                'deleted_at' => null,
            ]);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-08: Menghapus laporan yang tidak ditemukan menghasilkan 404.
     */
    public function test_tc08_deleting_nonexistent_report_returns_404(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'admin');

            $browser->visit('/laporan-bahaya')
                ->assertPathIs('/laporan-bahaya');

            $this->submitRequestWithForm(
                $browser,
                'DELETE',
                '/laporan-bahaya/99999',
                [
                    'deletion_reason' => $this->deletionReason,
                ]
            );

            $browser->waitForText('404')
                ->assertSee('404');

            $this->assertNotNull(
                HazardReport::find($this->report->id)
            );

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-09: Karyawan tidak dapat menghapus laporan.
     */
    public function test_tc09_employee_cannot_delete_report(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/laporan-bahaya')
                ->assertMissing('@delete-report-'.$this->report->id);

            $this->submitRequestWithForm(
                $browser,
                'DELETE',
                '/laporan-bahaya/'.$this->report->id,
                [
                    'deletion_reason' => $this->deletionReason,
                ]
            );

            $browser->waitForText('403')
                ->assertSee('403');

            $this->assertNotNull(
                HazardReport::find($this->report->id)
            );

            $this->assertDatabaseHas('hazard_reports', [
                'id' => $this->report->id,
                'deleted_at' => null,
            ]);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-10: Karyawan tidak dapat memulihkan laporan yang diarsipkan.
     */
    public function test_tc10_employee_cannot_restore_archived_report(): void
    {
        DB::table('hazard_reports')
            ->where('id', $this->report->id)
            ->update([
                'deleted_at' => now(),
                'deleted_by' => $this->admin->id,
                'deletion_reason' => $this->deletionReason,
                'updated_at' => now(),
            ]);

        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, 'karyawan');

            $browser->visit('/laporan-bahaya');

            $this->submitRequestWithForm(
                $browser,
                'PATCH',
                '/laporan-bahaya/'.$this->report->id.'/pulihkan'
            );

            $browser->waitForText('403')
                ->assertSee('403');

            $this->assertNotNull(
                HazardReport::onlyTrashed()->find($this->report->id)
            );

            $this->assertDatabaseHas('hazard_reports', [
                'id' => $this->report->id,
                'deleted_by' => $this->admin->id,
                'deletion_reason' => $this->deletionReason,
            ]);

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-11: Guest diarahkan ke login dan tidak dapat menghapus laporan.
     */
    public function test_tc11_guest_is_redirected_to_login_and_cannot_delete_report(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/laporan-bahaya')
                ->waitForLocation('/login')
                ->assertPathIs('/login');

            $this->submitRequestWithForm(
                $browser,
                'DELETE',
                '/laporan-bahaya/'.$this->report->id,
                [
                    'deletion_reason' => $this->deletionReason,
                ]
            );

            $browser->waitForLocation('/login')
                ->assertPathIs('/login');

            $this->assertNotNull(
                HazardReport::find($this->report->id)
            );

            $this->assertDatabaseHas('hazard_reports', [
                'id' => $this->report->id,
                'deleted_at' => null,
            ]);

            $this->evidence($this->slow($browser));
        });
    }
}