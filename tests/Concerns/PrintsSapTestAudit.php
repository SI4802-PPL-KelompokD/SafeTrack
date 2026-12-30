<?php

namespace Tests\Concerns;

use App\Models\AturanKonversiPoin;
use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\SafetyTalk;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\SapCalculationService;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Database\Seeders\Pbi23SapSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;

trait PrintsSapTestAudit
{
    private const DEMO_PASSWORD = 'DemoOnly!2026';

    /** @var list<string> */
    private array $uploadedHazardPaths = [];

    private ?string $tempPhotoPath = null;

    private bool $buildingHistory = false;

    private function presentingSap(): bool
    {
        return getenv('DUSK_SAP_DEMO') === '1' && (int) getenv('DUSK_CASE_SECONDS') > 0;
    }

    protected function demoMilliseconds(int $percent): int
    {
        $duration = parent::demoMilliseconds($percent);

        if ($percent === 100) {
            return $duration;
        }

        if ($this->presentingSap()) {
            return min($this->buildingHistory ? 230 : 1800, $duration);
        }

        return min($this->buildingHistory ? 100 : 650, $duration);
    }

    private function caseCode(): string
    {
        return preg_match('/^test_tc([0-9]+[abc]?)(?:_|$)/', $this->name(), $match) ? 'TC-'.$match[1] : 'HSE';
    }

    private function assertEmptySapLedger(): void
    {
        foreach (['hazard_reports', 'daily_inspection', 'safety_talk', 'penyelesaian', 'pencapaian', 'history_sap', 'konversi_poin_sap'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->recordSapStage('Awal · belum ada transaksi');
    }

    /** @return \Closure(Browser): void */
    private function sapEvidence(string $name): \Closure
    {
        return function (Browser $browser) use ($name): void {
            $browser->screenshot($name);
            $this->recordSapStage($name, $name.'.png');
            if ($this->presentingSap()) {
                $browser->pause($this->buildingHistory ? 900 : 1400);
            }
        };
    }

    private function recordSapStage(string $stage, ?string $screenshot = null): void
    {
        $rows = ['stage' => $stage, 'screenshot' => $screenshot, 'database' => DB::connection()->getDatabaseName(), 'prefix' => DB::connection()->getTablePrefix()];
        foreach ([
            'hazard_reports' => ['id', 'title', 'reporter_id', 'reported_at', 'status', 'verified_by', 'verified_at', 'deleted_at'],
            'daily_inspection' => ['id', 'inspector_id', 'inspection_date', 'status'],
            'safety_talk' => ['id', 'topic', 'created_by', 'held_at', 'participants_count', 'verified_by', 'verified_at'],
            'penyelesaian' => ['id', 'hazard_report_id', 'submitted_by', 'submitted_at', 'status', 'reviewed_by', 'reviewed_at'],
            'target_safety_talks' => ['id', 'user_id', 'period', 'activity', 'target_count'],
            'sap_point_rules' => ['id', 'activity', 'points', 'effective_from', 'effective_until'],
            'aturan_konversi_poin' => ['id', 'kategori', 'nama_reward', 'ambang_poin', 'aktif'],
            'pencapaian' => ['id', 'user_id', 'activity', 'source_id', 'period', 'point_rule_id', 'points', 'is_void'],
            'history_sap' => ['id', 'user_id', 'period', 'hazard_count', 'inspection_count', 'safety_talk_count', 'resolution_count', 'total_points', 'reward_eligible', 'target_met', 'calculated_at'],
            'konversi_poin_sap' => ['id', 'rekap_sap_id', 'aturan_konversi_id', 'poin_saat_konversi', 'ambang_saat_konversi', 'keterangan'],
            'jobs' => ['id', 'queue', 'attempts'],
            'sap_log_perhitungan' => ['id', 'user_id', 'period', 'trigger_type', 'status', 'processed_count', 'error_message'],
        ] as $table => $fields) {
            $rows[$table] = DB::table($table)->orderBy('id')->get($fields);
        }
        $rows['actors'] = DB::table('users')->orderBy('id')->get(['id', 'username']);
        $file = base_path(config('dusk.artifacts')).'/'.$this->caseCode().'-mysql.jsonl';
        File::append($file, json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL, LOCK_EX);
    }

    private function typeDecemberDate(Browser $browser, string $selector, int $day): void
    {
        $date = sprintf('2026-12-%02d', $day);
        $browser->keys($selector, sprintf('12%02d2026', $day))->assertValue($selector, $date);
    }

    private function withSapClock(string $utc, \Closure $actions): mixed
    {
        $path = storage_path('framework/testing/'.DB::connection()->getTablePrefix().'tc10');
        File::ensureDirectoryExists(dirname($path));
        $previous = File::exists($path) ? File::get($path) : null;
        File::put($path, $utc);
        try {
            return $actions();
        } finally {
            if ($previous === null) {
                File::delete($path);
            } else {
                File::put($path, $previous);
            }
        }
    }

    private function assertSourcePoint(User $employee, string $activity, int $sourceId, int $total, string $period = Pbi23SapSeeder::MONTH): void
    {
        $entry = $employee->sapEntries()->where('activity', $activity)->where('source_id', $sourceId)->sole();
        $this->assertSame($period, $entry->period->toDateString());
        $this->assertFalse($entry->is_void);
        $this->assertSame(1, $entry->points);
        $this->assertDatabaseHas('sap_point_rules', ['id' => $entry->point_rule_id, 'activity' => $activity, 'points' => 1]);
        $summary = $employee->sapMonthlySummaries()->where('period', $period)->sole();
        $this->assertSame($total, $summary->total_points);
        printf("\n%s | %s | %s | %s #%d -> pencapaian #%d | bobot #%d = 1 | history_sap #%d | %d -> %d\n",
            $this->caseCode(), $employee->username, $period, $activity, $sourceId, $entry->id, $entry->point_rule_id, $summary->id, $total - 1, $total);
    }

    /** @return list<HazardReport> */
    private function reportsViaChrome(Browser $browser, User $employee, User $verifier, int $count, string $period = Pbi23SapSeeder::MONTH): array
    {
        $this->ensureLoggedInAs($browser, $employee);
        $reports = [];
        for ($number = 1; $number <= $count; $number++) {
            $report = $number === 1
                ? $this->submitHazardViaPbi11Form($browser, 'Kabel terkelupas di area produksi', 'Gedung A lantai 1', 'Kabel mesin press terkelupas dekat jalur pejalan kaki.', 'Memasang garis pembatas.')
                : $this->submitHazardViaPbi11Form($browser, 'Pemeriksaan jalur evakuasi blok '.$number, 'Area produksi blok '.$number, 'Material menutup akses ke jalur evakuasi.', 'Pasang rambu dan pindahkan material.');
            $this->assertSame($employee->id, $report->reporter_id);
            $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
            $this->assertDatabaseMissing('pencapaian', ['activity' => SapCalculationService::ACTIVITY_HAZARD, 'source_id' => $report->id]);
            if ($number === 1) {
                $browser->tap($this->sapEvidence($this->caseCode().'-'.$employee->username.'-laporan-menunggu'));
            }
            $reports[] = $report;
        }
        $this->assertSame(0, (int) $employee->sapEntries()->where('period', $period)->sum('points'));
        $this->recordSapStage('ST-13 · '.$employee->username.' · menunggu verifikasi');
        $this->ensureLoggedInAs($browser, $verifier);
        foreach ($reports as $index => $report) {
            $this->verifyHazardViaPbi14Form($browser, $report);
            $this->assertSame($verifier->id, $report->refresh()->verified_by);
            $this->assertSame($verifier->id, $report->histories()->where('to_status', HazardReport::STATUS_OPEN)->sole()->actor_id);
            if ($index === 0) {
                $browser->tap($this->sapEvidence($this->caseCode().'-'.$employee->username.'-open'));
            }
            $this->assertSame(HazardReport::STATUS_OPEN, $report->status);
            $this->assertSourcePoint($employee, SapCalculationService::ACTIVITY_HAZARD, $report->id, $index + 1, $period);
        }

        return $reports;
    }

    /** Aktivitas awal menggunakan sesi, formulir dan penyimpanan yang sama dengan aktivitas penentu. */
    private function earnPointsViaChrome(Browser $browser, User $employee, int $hazards, int $inspections = 0, int $talks = 0, int $resolutions = 0, ?User $reporter = null): void
    {
        $this->buildingHistory = true;
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        try {
            $this->assertDatabaseMissing('history_sap', ['user_id' => $employee->id, 'period' => Pbi23SapSeeder::MONTH]);
            $this->ensureLoggedInAs($browser, $employee)->visitRoute('sap.mine');
            if ($employee->username === 'hse') {
                $browser->waitFor('#employeeSapEmpty')->assertPresent('section.stats');
            } else {
                $browser->waitFor('#employeeSapPoints')->tap($this->exactSapValue('#employeeSapPoints', '0 poin'));
            }
            $browser->tap($this->sapEvidence($this->caseCode().'-'.$employee->username.'-awal'));
            $this->reportsViaChrome($browser, $employee, $verifier, $hazards);
            $points = $hazards;
            for ($day = 1; $day <= $inspections; $day++) {
                $this->ensureLoggedInAs($browser, $employee);
                $inspection = $this->submitDailyInspectionViaPbi17Form($browser, $day);
                $this->assertSame($employee->id, $inspection->inspector_id);
                $this->assertSame(5, $inspection->answers()->where('answer', 'yes')->count());
                $this->assertSourcePoint($employee, SapCalculationService::ACTIVITY_INSPECTION, $inspection->id, ++$points);
            }
            for ($day = 1; $day <= $talks; $day++) {
                $talk = $this->submitAndVerifySafetyTalkViaPbi20And21($browser, $employee, $verifier, self::TALK_TOPIC, day: $day);
                $this->assertSame($verifier->id, $talk->verified_by);
                $this->assertSourcePoint($employee, SapCalculationService::ACTIVITY_SAFETY_TALK, $talk->id, ++$points);
            }
            if ($resolutions > 0) {
                $reporter ??= User::where('username', 'hse')->sole();
                $this->logoutViaUi($browser);
                $reports = $this->withSapClock('2026-11-30 03:00:00', function () use ($browser, $reporter, $verifier, $resolutions) {
                    $reports = $this->reportsViaChrome($browser, $reporter, $verifier, $resolutions, '2026-11-01');
                    $this->logoutViaUi($browser);

                    return $reports;
                });
                foreach ($reports as $report) {
                    $submission = $this->submitRepairInBrowser($browser, $report, $employee);
                    $this->verifyRepairInBrowser($browser, $report, $submission, $verifier, true, $this->caseCode().'-ST19-'.$submission->id);
                    $this->assertSourcePoint($employee, SapCalculationService::ACTIVITY_RESOLUTION, $submission->id, ++$points);
                }
            }
            $summary = $employee->sapMonthlySummaries()->where('period', Pbi23SapSeeder::MONTH)->sole();
            $this->assertSame([$hazards, $inspections, $talks, $resolutions], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
            $entries = $employee->sapEntries()->where('period', Pbi23SapSeeder::MONTH)->where('is_void', false);
            $this->assertSame($points, $entries->count());
            $this->assertSame($points, (int) $entries->sum('points'));
            $this->recordSapStage('ST-27 · '.$employee->username.' · '.$points.' poin');
            $this->logoutViaUi($browser);
            $this->currentUsername = null;
        } finally {
            $this->buildingHistory = false;
        }
    }

    private function submitRepairInBrowser(Browser $browser, HazardReport $report, User $employee, bool $resubmitted = false): HazardResolution
    {
        $this->ensureLoggedInAs($browser, $employee)->visitRoute('hazards.show', $report)
            ->waitFor('@open-resolution')->scrollIntoView('@open-resolution')->click('@open-resolution')
            ->waitFor('@resolution-form')->attach('#resolution-gallery', $this->temporaryHazardPhoto($resubmitted ? 'PENGAJUAN ULANG' : 'PENGAJUAN PERTAMA'))
            ->waitFor('#resolution-photo-preview:not([hidden])')->pause($this->demoMilliseconds(4))
            ->click('@submit-resolution')->waitForText('Pengajuan berhasil dikirim.');
        $submission = $report->resolutions()->where('status', HazardResolution::STATUS_PENDING)->sole();
        $this->assertPendingRepair($submission, $employee);

        return $submission;
    }

    private function verifyRepairInBrowser(Browser $browser, HazardReport $report, HazardResolution $submission, User $verifier, bool $valid, string $screenshot): void
    {
        $card = '#pengajuan-'.$submission->id;
        $form = '@verification-form-'.$submission->id;
        $button = '@verify-resolution-'.$submission->id;
        $notes = $valid ? self::ACCEPT_REASON : self::REJECT_REASON;
        $this->ensureLoggedInAs($browser, $verifier)->visitRoute('hazards.show', $report)
            ->waitFor($button)->scrollIntoView($button)->click($button)->waitFor($form)->scrollIntoView($form)
            ->within($form, function (Browser $page) use ($valid, $notes): void {
                $page->select('decision', $valid ? 'accepted' : 'rejected')->type('review_notes', $notes);
            })->pause($this->demoMilliseconds(5))->click($form.' button[type="submit"]')
            ->waitForText('Hasil verifikasi penyelesaian berhasil disimpan.')
            ->waitFor($card)->scrollIntoView($card)->assertSeeIn($card, $notes)
            ->assertSeeIn($card, $valid ? 'Disetujui' : 'Ditolak')
            ->pause($this->demoMilliseconds(5))->tap($this->sapEvidence($screenshot));
        $this->assertRepairDecision($submission, $verifier, $valid);
    }

    private function addHseTargetViaPbi22Form(Browser $browser, int $threshold = 10): AturanKonversiPoin
    {
        $this->openConversionRulesPage($browser)
            ->click('@target-hse-add')->waitFor('@rule-editor')
            ->type('@rule-threshold', (string) $threshold)
            ->pause($this->demoMilliseconds(3))
            ->click('@rule-save')
            ->waitForTextIn('@aturan-konversi-success', 'Target HSE berhasil ditambahkan.')
            ->waitForTextIn('@target-hse-table', $threshold.' poin')
            ->pause($this->demoMilliseconds(3));

        return AturanKonversiPoin::kategori(AturanKonversiPoin::KATEGORI_HSE)
            ->where('ambang_poin', $threshold)->latest('id')->firstOrFail();
    }

    private function openConversionRulesPage(Browser $browser): Browser
    {
        return $this->ensureLoggedInAs($browser, $this->admin)
            ->visitRoute('sap.aturan-konversi.index')
            ->waitFor('@aturan-konversi-page')
            ->waitUntilEnabled('@reward-add')
            ->waitUntilEnabled('@target-hse-add')
            ->pause($this->demoMilliseconds(3));
    }

    public function browse(\Closure $callback): void
    {
        parent::browse($callback);
        $this->recordSapStage('Akhir');
    }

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
        $clickLogoutIfPresent = function (Browser $page): bool {
            $hasButton = (bool) $page->driver->executeScript(
                'return Boolean(document.querySelector(\'form[action$="/logout"] button[type="submit"]\'));'
            );

            if (! $hasButton) {
                return false;
            }

            $page->driver->executeScript(
                'document.querySelector(\'form[action$="/logout"] button[type="submit"]\')?.scrollIntoView({block: "center", behavior: "instant"});'
            );
            if ($this->presentingSap()) {
                $page->pause(400);
            }
            $page->click('form[action$="/logout"] button[type="submit"]')
                ->waitForLocation('/login', 15)
                ->waitFor('#login');

            return true;
        };

        $previous = $this->currentUsername;
        $this->currentUsername = null;
        if ($clickLogoutIfPresent($browser)) {
            printf("\n%s | Logout Chrome | %s\n", $this->caseCode(), $previous);

            return $browser->pause($this->demoMilliseconds(3));
        }

        $browser->visit('/login');
        if ($clickLogoutIfPresent($browser)) {
            printf("\n%s | Logout Chrome | %s\n", $this->caseCode(), $previous);

            return $browser->pause($this->demoMilliseconds(3));
        }

        return $browser->waitFor('#login');
    }

    /**
     * Masuk secara visual lewat halaman /login (otomatis logout dulu jika sesi lain sedang aktif).
     */
    protected function loginViaForm(Browser $browser, string $username, string $password = self::DEMO_PASSWORD): Browser
    {
        $this->logoutViaUi($browser);
        if ($this->presentingSap()) {
            $browser->typeSlowly('#login', $username, 45)
                ->pause(300)
                ->typeSlowly('#password', $password, 40);
        } else {
            $browser->type('#login', $username)->type('#password', $password);
        }
        $browser
            ->pause($this->demoMilliseconds(3))
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard', 15)
            ->pause($this->demoMilliseconds(3));
        $this->currentUsername = $username;
        printf("\n%s | Login Chrome | %s\n", $this->caseCode(), $username);

        return $browser;
    }

    private function typeHazardField(Browser $browser, string $selector, string $value): Browser
    {
        if (! $this->presentingSap()) {
            return $browser->type($selector, $value);
        }

        // Laporan pembentuk saldo tetap diketik, dengan jeda lebih singkat saat langkah berulang.
        $browser->scrollIntoView($selector);

        return $browser->typeSlowly($selector, $value, $this->buildingHistory ? 22 : 40)
            ->pause($this->demoMilliseconds(1));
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
            ->waitFor('#hazardForm');
        $requestId = $browser->attribute('input[name="client_request_id"]', 'value');
        $this->assertNotEmpty($requestId);
        $browser->pause($this->demoMilliseconds(6));
        $this->typeHazardField($browser, '#title', $title)
            ->select('#category_id', (string) $category->id)
            ->assertSelected('category_id', (string) $category->id)
            ->select('#risk_level', 'medium')
            ->pause($this->presentingSap() ? $this->demoMilliseconds(1) : 0);
        $this->typeHazardField($browser, '#location', $location);
        $this->typeHazardField($browser, '#description', $description);
        $this->typeHazardField($browser, '#immediate_action', $action)
            ->attach('input[name="photos[]"]', $this->temporaryHazardPhoto())
            ->pause($this->demoMilliseconds(8))
            ->click('#hazardSubmit')
            ->waitForText('Laporan terkirim dan menunggu verifikasi HSE.')
            ->pause($this->demoMilliseconds(8));

        $report = HazardReport::query()->where('client_request_id', $requestId)->sole();
        $this->assertSame($title, $report->title);
        $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
        $this->assertDatabaseMissing('pencapaian', ['activity' => SapCalculationService::ACTIVITY_HAZARD, 'source_id' => $report->id]);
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
    protected function submitDailyInspectionViaPbi17Form(Browser $browser, ?int $day = null): DailyInspection
    {
        $area = WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();
        $shift = Shift::where('code', 'PAGI')->firstOrFail();
        $department = Department::where('code', 'HSE')->firstOrFail();

        $browser->visit(route('daily-inspections.index'))
            ->waitForText('Inspeksi Harian')
            ->press('+ Buat inspeksi')
            ->waitFor('#inspWorkArea');
        if ($day !== null) {
            $this->typeDecemberDate($browser, 'input[name="inspection_date"]', $day);
        }
        $browser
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

    private function submitSafetyTalkViaPbi20(Browser $browser, User $employee, string $topic, ?int $day = null): SafetyTalk
    {
        $this->ensureLoggedInAs($browser, $employee)
            ->visitRoute('safety-talks.create')
            ->waitFor('#talkForm');
        if ($day !== null) {
            $this->typeDecemberDate($browser, '#held_on', $day);
        }
        $browser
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
        ?int $day = null,
    ): SafetyTalk {
        $talk = $this->submitSafetyTalkViaPbi20($browser, $employee, $topic, $day);
        $this->assertNull($talk->verified_at);
        $this->assertDatabaseMissing('pencapaian', ['activity' => SapCalculationService::ACTIVITY_SAFETY_TALK, 'source_id' => $talk->id]);
        if ($onPending !== null) {
            $onPending($talk);
        }

        $this->ensureLoggedInAs($browser, $admin)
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
