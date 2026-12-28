<?php

namespace Tests\Concerns;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\SafetyTalk;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;

trait PrintsSapTestAudit
{
    private const DEMO_PASSWORD = 'DemoOnly!2026';

    /** @var list<string> */
    private array $uploadedHazardPaths = [];

    private ?string $tempPhotoPath = null;

    /** @return \Closure(Browser): void */
    private function exactSapValue(string $selector, string $expected): \Closure
    {
        return function (Browser $browser) use ($selector, $expected): void {
            $this->assertSame($expected, trim($browser->text($selector)), $selector);
        };
    }

    protected function fitSapTablesForScreenshot(Browser $browser): void
    {
        $browser->assertScript(<<<'JS'
            return [...document.querySelectorAll('#top3NonHseTable, #hseAchievementTable, #sapConversionTable')].every(table => {
                const frame = table.parentElement;
                const width = Math.min(frame.clientWidth, window.innerWidth - frame.getBoundingClientRect().left);
                if (width <= 0) return true;
                table.style.zoom = 1;
                if (table.scrollWidth > width) {
                    table.style.zoom = (width - 10) / table.scrollWidth;
                }
                frame.scrollLeft = 0;
                return table.getBoundingClientRect().width <= width + 1;
            });
            JS, true);
    }

    protected function cleanupSapAuditArtifacts(): void
    {
        foreach ($this->uploadedHazardPaths as $path) {
            Storage::disk('local')->delete($path);
        }
        $this->uploadedHazardPaths = [];

        if ($this->tempPhotoPath !== null && is_file($this->tempPhotoPath)) {
            @unlink($this->tempPhotoPath);
            $this->tempPhotoPath = null;
        }
    }

    protected function temporaryHazardPhoto(string $label = 'TEMUAN'): string
    {
        $directory = storage_path('app/dusk-fixtures');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $this->tempPhotoPath = $directory.DIRECTORY_SEPARATOR.'sap-e2e-'.getmypid().'.jpg';
        $image = imagecreatetruecolor(320, 200);
        $background = imagecolorallocate($image, 226, 232, 240);
        $ink = imagecolorallocate($image, 15, 42, 74);
        imagefill($image, 0, 0, $background);
        imagestring($image, 5, 20, 68, 'UJI TEKNIS SAP', $ink);
        imagestring($image, 4, 20, 103, $label, $ink);
        $this->assertTrue(imagejpeg($image, $this->tempPhotoPath));

        return $this->tempPhotoPath;
    }

    private function openSapRefreshDialog(Browser $browser, string $button): void
    {
        $month = $browser->script("return document.querySelector('#selectMonth').selectedOptions[0].text.trim()")[0];
        $year = $browser->value('#selectYear');
        $browser->click($button)->waitForDialog();
        $message = $browser->driver->switchTo()->alert()->getText();
        $this->assertStringStartsWith("Jalankan hitung ulang poin SAP untuk periode {$month} {$year}?", $message);
    }

    private function confirmSapRefresh(Browser $browser, string $button): void
    {
        $this->openSapRefreshDialog($browser, $button);
        $browser->pause($this->demoMilliseconds(6))->acceptDialog();
    }

    /**
     * Keluar dari sesi aktif secara visual melalui tombol Logout pada sidebar hingga kembali ke /login.
     */
    protected function logoutViaUi(Browser $browser): Browser
    {
        $clickLogoutIfPresent = static function (Browser $page): bool {
            $hasButton = (bool) $page->driver->executeScript(
                'return Boolean(document.querySelector(\'form[action$="/logout"] button[type="submit"]\'));'
            );

            if (! $hasButton) {
                return false;
            }

            $page->driver->executeScript(
                'document.querySelector(\'form[action$="/logout"] button[type="submit"]\')?.scrollIntoView({block: "center", behavior: "instant"});'
            );
            $page->click('form[action$="/logout"] button[type="submit"]')
                ->waitForLocation('/login', 15)
                ->waitFor('#login');

            return true;
        };

        if ($clickLogoutIfPresent($browser)) {
            return $browser->pause($this->demoMilliseconds(3));
        }

        $browser->visit('/login');
        if ($clickLogoutIfPresent($browser)) {
            return $browser->pause($this->demoMilliseconds(3));
        }

        return $browser->waitFor('#login');
    }

    /**
     * Masuk secara visual lewat halaman /login (otomatis logout dulu jika sesi lain sedang aktif).
     */
    protected function loginViaForm(Browser $browser, string $username, string $password = self::DEMO_PASSWORD): Browser
    {
        $this->logoutViaUi($browser)
            ->clear('#login')->type('#login', $username)
            ->clear('#password')->type('#password', $password)
            ->pause($this->demoMilliseconds(3))
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard', 15)
            ->pause($this->demoMilliseconds(3));

        return $browser;
    }

    /**
     * Mengisi dan mengirim laporan bahaya lewat form asli PBI-11 (/laporan-bahaya/create).
     */
    protected function submitHazardViaPbi11Form(
        Browser $browser,
        string $title,
        string $location = 'Area Produksi Line A',
        string $description = 'Tumpahan oli di dekat jalur pejalan kaki berisiko terpeleset.',
        string $action = 'Memasang rambu peringatan sementara.',
    ): HazardReport {
        $category = $this->sapHazardCategory();

        $browser->visit('/laporan-bahaya/create')
            ->waitFor('#hazardForm')
            ->pause($this->demoMilliseconds(6))
            ->type('#title', $title)
            ->select('#category_id', (string) $category->id)
            ->assertSelected('category_id', (string) $category->id)
            ->select('#risk_level', 'medium')
            ->type('#location', $location)
            ->type('#description', $description)
            ->type('#immediate_action', $action)
            ->attach('input[name="photos[]"]', $this->temporaryHazardPhoto())
            ->pause($this->demoMilliseconds(8))
            ->click('#hazardSubmit')
            ->waitForText('Laporan terkirim dan menunggu verifikasi HSE.')
            ->pause($this->demoMilliseconds(8));

        $report = HazardReport::query()->where('title', $title)->latest('id')->firstOrFail();
        $this->assertSame($category->id, $report->category_id);
        foreach ($report->photos()->pluck('path') as $path) {
            $this->uploadedHazardPaths[] = $path;
        }

        return $report;
    }

    /**
     * Memverifikasi laporan bahaya (pending_verification -> open) lewat form asli PBI-14.
     */
    protected function verifyHazardViaPbi14Form(Browser $browser, HazardReport $report): void
    {
        $browser->visitRoute('hazards.show', $report)
            ->waitForLink('Verifikasi Laporan')
            ->pause($this->demoMilliseconds(6))
            ->waitForReload(fn (Browser $page) => $page->clickLink('Verifikasi Laporan'))
            ->waitFor('#ubah-status select')
            ->scrollIntoView('#ubah-status select')->select('#ubah-status select', HazardReport::STATUS_OPEN)
            ->assertSelected('status', HazardReport::STATUS_OPEN)
            ->pause($this->demoMilliseconds(6))
            ->waitForReload(fn (Browser $page) => $page->click('#ubah-status button[type="submit"]'))
            ->waitForText('Status laporan berhasil diperbarui.')
            ->assertSeeIn('.page-head', 'Open')
            ->pause($this->demoMilliseconds(8));
    }

    /**
     * Mengisi dan mengirim Inspeksi Harian lewat form asli PBI-17 (/daily-inspections/create).
     */
    protected function submitDailyInspectionViaPbi17Form(Browser $browser): DailyInspection
    {
        $area = WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();
        $shift = Shift::where('code', 'PAGI')->firstOrFail();
        $department = Department::where('code', 'HSE')->firstOrFail();

        $browser->visit(route('daily-inspections.index'))
            ->waitForText('Inspeksi Harian')
            ->press('+ Buat inspeksi')
            ->waitFor('#inspWorkArea')
            ->select('#inspWorkArea', (string) $area->id)
            ->select('#inspShift', (string) $shift->id)
            ->select('#inspDepartment', (string) $department->id)
            ->pause($this->demoMilliseconds(4))
            ->press('Lanjut ke checklist')
            ->waitFor('input[name="answers[0][answer]"]');

        $browser->assertCount('input[type="radio"][value="yes"]', 5);
        for ($index = 0; $index < 5; $index++) {
            $field = "answers[{$index}][answer]";
            $selector = 'input[name="'.$field.'"][value="yes"]';
            $browser->scrollIntoView($selector)->click($selector)
                ->assertRadioSelected($field, 'yes')->pause($this->demoMilliseconds(1));
        }

        $browser->pause($this->demoMilliseconds(4))
            ->press('Lanjut ke konfirmasi')
            ->waitForText('Konfirmasi')
            ->pause($this->demoMilliseconds(4))
            ->press('Kirim inspeksi')
            ->waitForText('Inspeksi harian berhasil disimpan.')
            ->pause($this->demoMilliseconds(5));

        return DailyInspection::query()->latest('id')->firstOrFail();
    }

    /**
     * Mereview Inspeksi Harian (submitted -> reviewed/closed) lewat modal asli PBI-25.
     */
    protected function reviewDailyInspectionViaPbi25Modal(
        Browser $browser,
        DailyInspection $inspection,
        string $notes = 'Hasil inspeksi harian telah direview dan dinyatakan sesuai standar K3.',
    ): DailyInspection {
        $browser->visitRoute('daily-inspections.show', $inspection)
            ->waitFor('#open-review')
            ->assertSeeIn('#inspection-status', 'Menunggu Review')
            ->pause($this->demoMilliseconds(4))
            ->click('#open-review')
            ->waitFor('#review-notes')
            ->type('#review-notes', $notes)
            ->pause($this->demoMilliseconds(4))
            ->click('#review-submit')
            ->waitForText('Review inspeksi berhasil disimpan.')
            ->pause($this->demoMilliseconds(5));

        return $inspection->fresh();
    }

    private function submitSafetyTalkViaPbi20(Browser $browser, User $employee, string $topic): SafetyTalk
    {
        $this->loginViaForm($browser, $employee->username)
            ->visitRoute('safety-talks.create')
            ->waitFor('#talkForm')
            ->pause($this->demoMilliseconds(4))
            ->type('#topic', $topic)
            ->type('#participants_count', '12')
            ->type('#content', self::TALK_CONTENT)
            ->pause($this->demoMilliseconds(4))
            ->click('#talkSubmit')
            ->waitForText('Safety Talk dicatat dan menunggu verifikasi HSE.')
            ->pause($this->demoMilliseconds(4));

        $talk = SafetyTalk::where('created_by', $employee->id)->where('topic', $topic)->latest('id')->firstOrFail();
        $browser->assertRouteIs('safety-talks.show', [$talk])->assertSee($topic)->assertSee('Belum Diverifikasi');

        return $talk;
    }

    protected function submitAndVerifySafetyTalkViaPbi20And21(
        Browser $browser,
        User $employee,
        User $admin,
        string $topic,
        ?\Closure $onPending = null,
    ): SafetyTalk {
        $talk = $this->submitSafetyTalkViaPbi20($browser, $employee, $topic);
        if ($onPending !== null) {
            $onPending($talk);
        }

        $this->loginViaForm($browser, $admin->username)
            ->visitRoute('safety-talks.show', $talk)
            ->waitFor('#verifikasi')
            ->pause($this->demoMilliseconds(4))
            ->type('#note', 'Materi sesuai')
            ->click('#verifikasi form[action$="/verifikasi"] button[type="submit"]')
            ->waitForText('Kegiatan terverifikasi. Pencapaian SAP diperbarui.')
            ->pause($this->demoMilliseconds(5));

        return $talk->fresh();
    }

    /**
     * Menghapus (mengarsipkan) laporan bahaya lewat modal asli PBI-16 di halaman /laporan-bahaya.
     */
    protected function deleteHazardViaPbi16Modal(Browser $browser, HazardReport $report, string $reason): void
    {
        $browser->visit('/laporan-bahaya')
            ->waitFor('@delete-report-'.$report->id)
            ->pause($this->demoMilliseconds(4))
            ->click('@delete-report-'.$report->id)
            ->waitFor('#deleteModal')
            ->assertVisible('#deleteModal')
            ->type('#deleteReason', $reason)
            ->pause($this->demoMilliseconds(4))
            ->click('@confirm-delete')
            ->waitForText('Laporan bahaya berhasil dihapus.')
            ->pause($this->demoMilliseconds(6));
    }

    /**
     * Memotret ringkasan kondisi database saat ini (untuk perbandingan BEFORE vs AFTER).
     *
     * @param  list<string>  $tables
     * @return array<string, array{count: int, rows: list<string>}>
     */
    protected function captureSapAuditState(array $tables, ?string $period = null): array
    {
        $snapshot = [];
        foreach ($tables as $table) {
            $snapshot[$table] = $this->formatAuditTableRows($table, $period);
        }

        return $snapshot;
    }

    /**
     * Catat kondisi awal, tahapan penting dan hasil akhir untuk satu kasus SAP.
     *
     * @param  array<string, array{count: int, rows: list<string>}>  $before
     * @param  array<string, array{count: int, rows: list<string>}>  $after
     * @param  array<string, array<string, array{count: int, rows: list<string>}>>  $checkpoints
     */
    protected function printSapAuditComparison(string $caseTitle, array $before, array $after, array $checkpoints = []): void
    {
        $database = (string) DB::connection()->getDatabaseName();
        $prefix = (string) DB::connection()->getTablePrefix();

        $lines = [
            '',
            str_repeat('=', 74),
            "[AUDIT BEFORE -> AFTER] {$caseTitle}",
            "Database : {$database} | Prefix tabel: ".($prefix !== '' ? $prefix : '(tanpa prefix)'),
        ];

        $stages = ['BEFORE (Kondisi Awal / Input)' => $before, ...$checkpoints, 'AFTER (Kondisi Akhir / Output)' => $after];
        foreach ($stages as $label => $snapshot) {
            $lines[] = str_repeat('-', 74);
            $lines[] = $label.':';
            foreach ($snapshot as $table => $entry) {
                $lines[] = "  * {$prefix}{$table} ({$entry['count']} baris):";
                foreach ($entry['rows'] === [] ? ['(kosong)'] : $entry['rows'] as $row) {
                    $lines[] = "      {$row}";
                }
            }
        }

        $lines[] = str_repeat('-', 74);
        $lines[] = 'Data uji terisolasi. Tabel sementara dibersihkan setelah tes selesai.';
        $lines[] = str_repeat('=', 74);
        $lines[] = '';

        fwrite(STDERR, implode(PHP_EOL, $lines));
    }

    /**
     * @return array{count: int, rows: list<string>}
     */
    private function formatAuditTableRows(string $table, ?string $period): array
    {
        $totalCount = match ($table) {
            'pencapaian', 'history_sap' => DB::table($table)->when($period !== null, fn ($q) => $q->where('period', $period))->count(),
            default => DB::table($table)->count(),
        };

        $rows = match ($table) {
            'sap_point_rules' => DB::table('sap_point_rules')
                ->orderBy('activity')->orderByDesc('effective_from')->get()
                ->map(fn (object $r): string => "id={$r->id} | {$r->activity} | points={$r->points} | from={$r->effective_from}")
                ->all(),

            'aturan_konversi_poin' => DB::table('aturan_konversi_poin')
                ->orderBy('kategori')->orderBy('ambang_poin')->orderBy('id')->get()
                ->map(fn (object $r): string => "id={$r->id} | {$r->kategori} | ambang={$r->ambang_poin} | reward=".($r->nama_reward ?? 'Target HSE')." | aktif={$r->aktif} | reward_id=".($r->reward_id ?? 'NULL'))
                ->all(),

            'rewards' => DB::table('rewards')
                ->orderBy('required_points')->orderBy('id')->get()
                ->map(fn (object $r): string => "id={$r->id} | name={$r->name} | required_points={$r->required_points} | is_active={$r->is_active}")
                ->all(),

            'hazard_reports' => DB::table('hazard_reports')
                ->orderByDesc('id')->get()
                ->map(fn (object $r): string => "id={$r->id} | reporter_id={$r->reporter_id} | status={$r->status} | verified_by=".($r->verified_by ?? 'NULL').' | verified_at='.($r->verified_at ?? 'NULL').' | deleted_at='.($r->deleted_at ?? 'NULL'))
                ->all(),

            'daily_inspection' => DB::table('daily_inspection')
                ->orderByDesc('id')->get()
                ->map(fn (object $r): string => "id={$r->id} | inspector_id={$r->inspector_id} | date={$r->inspection_date} | status={$r->status} | reviewed_at=".($r->reviewed_at ?? 'NULL'))
                ->all(),

            'pencapaian' => DB::table('pencapaian')
                ->when($period !== null, fn ($q) => $q->where('period', $period))
                ->orderBy('id')->get()
                ->map(fn (object $r): string => "id={$r->id} | user_id={$r->user_id} | {$r->activity} (#{$r->source_id}) | period={$r->period} | point_rule_id={$r->point_rule_id} | points={$r->points} | is_void={$r->is_void}")
                ->all(),

            'history_sap' => DB::table('history_sap')
                ->join('users', 'users.id', '=', 'history_sap.user_id')
                ->when($period !== null, fn ($q) => $q->where('history_sap.period', $period))
                ->select(
                    'history_sap.id', 'users.name', 'history_sap.period',
                    'history_sap.hazard_count', 'history_sap.inspection_count',
                    'history_sap.safety_talk_count', 'history_sap.resolution_count',
                    'history_sap.total_points', 'history_sap.reward_eligible', 'history_sap.target_met'
                )
                ->orderByDesc('history_sap.total_points')->orderBy('history_sap.id')->get()
                ->map(fn (object $r): string => "id={$r->id} | {$r->name} | {$r->period} | H={$r->hazard_count},I={$r->inspection_count},ST={$r->safety_talk_count},R={$r->resolution_count} | total={$r->total_points} | reward_eligible={$r->reward_eligible} | target_met=".($r->target_met ?? 'NULL'))
                ->all(),

            'konversi_poin_sap' => DB::table('konversi_poin_sap')
                ->join('history_sap', 'history_sap.id', '=', 'konversi_poin_sap.rekap_sap_id')
                ->join('users', 'users.id', '=', 'history_sap.user_id')
                ->select(
                    'konversi_poin_sap.id', 'users.name', 'konversi_poin_sap.rekap_sap_id',
                    'konversi_poin_sap.aturan_konversi_id', 'konversi_poin_sap.poin_saat_konversi',
                    'konversi_poin_sap.ambang_saat_konversi', 'konversi_poin_sap.keterangan'
                )
                ->orderBy('konversi_poin_sap.id')->get()
                ->map(fn (object $r): string => "id={$r->id} | {$r->name} | rekap_id={$r->rekap_sap_id} | aturan_id={$r->aturan_konversi_id} | poin={$r->poin_saat_konversi} | ambang={$r->ambang_saat_konversi} | {$r->keterangan}")
                ->all(),

            'sap_log_perhitungan' => DB::table('sap_log_perhitungan')
                ->orderBy('id')->get()
                ->map(fn (object $r): string => "id={$r->id} | {$r->trigger_type} | status={$r->status} | processed={$r->processed_count} | period={$r->period}")
                ->all(),

            default => [],
        };

        return ['count' => $totalCount, 'rows' => $rows];
    }
}
