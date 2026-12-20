<?php

namespace Tests\Browser;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\InspectionFinding;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use RuntimeException;
use Tests\DuskTestCase;

class Pbi18DailyInspectionReadBrowserTest extends DuskTestCase
{
    private const BADGE = 'section:has(> #inspection-filter) > .panel-head > .badge';

    private const DATE = '2040-12-15';

    /** @var list<User> */
    private array $users = [];

    /** @var list<int> */
    private array $inspectionIds = [];

    /** @var list<WorkArea> */
    private array $areas = [];

    private ?Shift $alternateShift = null;

    /** @var list<string> */
    private array $photoPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_file(base_path('.env.dusk'))
            || ! app()->environment('testing')
            || config('app.url') !== 'http://127.0.0.1:8019'
            || DB::getDefaultConnection() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'safetrack_dusk'
            || filled(config('database.connections.mysql.url'))) {
            throw new RuntimeException('PBI-18 Dusk memerlukan aplikasi lokal dengan database safetrack_dusk.');
        }
    }

    protected function tearDown(): void
    {
        try {
            $answers = DB::table('inspection_answer')->whereIn('daily_inspection_id', $this->inspectionIds)->pluck('id');
            $findings = InspectionFinding::query()->whereIn('inspection_answer_id', $answers)->pluck('id');
            DB::table('finding_photos')->whereIn('inspection_finding_id', $findings)->delete();
            DB::table('inspection_photos')->whereIn('inspection_answer_id', $answers)->delete();
            InspectionFinding::query()->whereIn('id', $findings)->delete();
            DB::table('inspection_answer')->whereIn('id', $answers)->delete();
            DB::table('daily_inspection')->whereIn('id', $this->inspectionIds)->delete();

            if ($this->photoPaths !== []) {
                Storage::disk('local')->delete($this->photoPaths);
            }

            $this->alternateShift?->delete();

            foreach ($this->areas as $area) {
                $area->questions()->withTrashed()->forceDelete();
                $area->forceDelete();
            }

            foreach ($this->users as $user) {
                DB::table('user_sessions')->where('user_id', $user->id)->delete();
                $user->forceDelete();
                DB::table('nik')->where('id', $user->employee_registry_id)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | TC-01: Karyawan Melihat Daftar
    |--------------------------------------------------------------------------
    */

    public function test_tc01_employees_see_only_their_own_inspections(): void
    {
        $employee = $this->fixtureUser();
        $other = $this->fixtureUser('employee', true);
        $area = $this->area();
        $shift = Shift::query()->firstOrFail();
        $own = $this->inspection($employee, $area, $shift);
        $foreign = $this->inspection($other, $area, $shift);

        $this->browse(function (Browser $browser) use ($employee, $own, $foreign): void {
            $this->login($browser, $employee);
            $browser->clickLink('Inspeksi Harian')->waitFor('#inspection-filter')
                ->assertSee('Riwayat inspeksi yang Anda kirim.')
                ->assertPresent($this->detailLink($own))->assertMissing($this->detailLink($foreign));
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-02: Admin Melihat Daftar
    |--------------------------------------------------------------------------
    */

    public function test_tc02_admin_sees_inspections_from_all_users(): void
    {
        $admin = $this->fixtureUser('admin');
        $area = $this->area();
        $shift = Shift::query()->firstOrFail();
        $first = $this->inspection($this->fixtureUser(), $area, $shift);
        $second = $this->inspection($this->fixtureUser('employee', true), $area, $shift);

        $this->browse(function (Browser $browser) use ($admin, $first, $second): void {
            $this->login($browser, $admin);
            $browser->clickLink('Inspeksi Harian')->waitFor('#inspection-filter')
                ->assertSee('Riwayat seluruh inspeksi.')
                ->assertPresent($this->detailLink($first))
                ->assertPresent($this->detailLink($second));
            $this->assertSame(DailyInspection::count().' inspeksi', $browser->text(self::BADGE));
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-03: Filter Area Kerja
    |--------------------------------------------------------------------------
    */

    public function test_tc03_filter_by_work_area(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $this->filter($browser, ['work_area_id' => (string) $reports['match']->work_area_id]);
            $this->assertList($browser, $reports, ['area']);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-04: Filter Shift
    |--------------------------------------------------------------------------
    */

    public function test_tc04_filter_by_shift(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $this->filter($browser, ['shift_id' => (string) $reports['match']->shift_id]);
            $this->assertList($browser, $reports, ['shift']);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-05: Filter Status
    |--------------------------------------------------------------------------
    */

    public function test_tc05_filter_by_status(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $this->filter($browser, ['status' => 'submitted']);
            $this->assertList($browser, $reports, ['status']);
            $browser->assertSeeIn('tbody', 'Menunggu Review');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-06: Filter Rentang Tanggal
    |--------------------------------------------------------------------------
    */

    public function test_tc06_filter_by_inclusive_date_range(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $this->filter($browser, ['date_from' => '2040-12-14', 'date_to' => '2040-12-16']);
            $this->assertList($browser, $reports, ['before', 'after']);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-07: Kombinasi Filter
    |--------------------------------------------------------------------------
    */

    public function test_tc07_combined_filters_require_all_conditions(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $this->filter($browser, $this->combinedFilters($reports['match']));
            $this->assertList($browser, $reports, ['area', 'shift', 'status', 'start', 'end', 'before', 'after']);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-08: Reset Filter
    |--------------------------------------------------------------------------
    */

    public function test_tc08_reset_clears_all_filters_and_restores_list(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $this->filter($browser, $this->combinedFilters($reports['match']));
            $this->assertList($browser, $reports, ['area', 'shift', 'status', 'start', 'end', 'before', 'after']);
            $browser->waitForReload(fn (Browser $page) => $page->clickLink('Reset'))
                ->assertSelected('#inspection-filter select[name="work_area_id"]', '')
                ->assertSelected('#inspection-filter select[name="shift_id"]', '')
                ->assertSelected('#inspection-filter select[name="status"]', '')
                ->assertInputValue('#inspection-filter input[name="date_from"]', '')
                ->assertInputValue('#inspection-filter input[name="date_to"]', '');
            $this->assertList($browser, $reports);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-09: Detail Inspeksi
    |--------------------------------------------------------------------------
    */

    public function test_tc09_detail_shows_inspection_answers_notes_and_initial_photo(): void
    {
        $this->withFinding(function (Browser $browser, DailyInspection $report, string $initialUrl): void {
            $browser->assertSeeIn('#inspection-summary', $report->workArea->name)
                ->assertSeeIn('#inspection-summary', $report->inspector->name)
                ->assertSeeIn('#inspection-summary', $report->shift->name)
                ->assertSeeIn('#inspection-summary', Carbon::parse(self::DATE)->translatedFormat('d M Y'))
                ->assertSeeIn('#inspection-summary', 'Selesai')
                ->assertSeeIn('#inspection-summary', 'Catatan umum PBI-18')
                ->assertSeeIn('#inspection-answers', 'Apakah jalur evakuasi bebas hambatan?')
                ->assertSeeIn('#inspection-answers', 'Tidak Berlaku')
                ->assertSeeIn('#inspection-answers', 'Catatan temuan PBI-18')
                ->assertSeeIn('#inspection-findings a[href="'.$initialUrl.'"]', 'kondisi-awal.png');
            $this->assertHttpStatus($browser, $initialUrl, 200);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-10: Detail dengan Tindak Lanjut PIC
    |--------------------------------------------------------------------------
    */

    public function test_tc10_detail_shows_pic_and_completed_follow_up(): void
    {
        $this->withFinding(function (Browser $browser, DailyInspection $report, string $initialUrl, string $resolutionUrl): void {
            $browser->assertSeeIn('#inspection-findings', 'PIC: '.$report->department->name)
                ->assertSeeIn('#inspection-findings [data-finding-id] .badge', 'Selesai')
                ->assertSeeIn('#inspection-findings', 'Perbaikan selesai')
                ->assertSeeIn('#inspection-findings', 'Material sudah dipindahkan.')
                ->assertSeeIn('#inspection-findings', Carbon::parse('2040-12-15 10:30')->translatedFormat('d M Y H:i'))
                ->assertSeeIn('#inspection-findings a[href="'.$resolutionUrl.'"]', 'bukti-perbaikan.png');
            $this->assertHttpStatus($browser, $resolutionUrl, 200);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-11: Detail tanpa Temuan
    |--------------------------------------------------------------------------
    */

    public function test_tc11_all_yes_answers_show_no_findings(): void
    {
        $employee = $this->fixtureUser();
        $report = $this->inspection($employee, $this->area(), Shift::query()->firstOrFail());
        $this->answer($report, 'yes', 'Apakah jalur evakuasi bersih?');

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $browser->loginAs($employee)->visitRoute('daily-inspections.index');
            $this->openDetail($browser, $report);
            $browser->assertSeeIn('#inspection-summary', $employee->name)
                ->assertSeeIn('#inspection-answers', 'Apakah jalur evakuasi bersih?')
                ->assertSeeIn('#inspection-answers td strong', 'Ya')
                ->assertSeeIn('#inspection-findings', 'Tidak ditemukan kondisi tidak aman pada inspeksi ini.')
                ->assertMissing('#inspection-findings [data-finding-id]');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-12: Kartu Tidak Berubah Saat Filter
    |--------------------------------------------------------------------------
    */

    public function test_tc12_filter_changes_list_badge_but_not_summary_cards(): void
    {
        $this->withInspectionList(function (Browser $browser, array $reports): void {
            $cards = $this->cards($browser);
            $this->assertSame(['8', '7', '1', '0'], $cards);
            $this->assertSame('8 inspeksi', $browser->text(self::BADGE));
            $this->filter($browser, ['status' => 'reviewed']);
            $this->assertSame('1 inspeksi', $browser->text(self::BADGE));
            $browser->assertPresent($this->detailLink($reports['status']));
            $this->assertSame($cards, $this->cards($browser));
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-13: Catatan Review
    |--------------------------------------------------------------------------
    */

    public function test_tc13_review_notes_reviewer_and_time_are_visible(): void
    {
        $admin = $this->fixtureUser('admin');
        $employee = $this->fixtureUser();
        $report = $this->inspection($employee, $this->area(), Shift::query()->firstOrFail(), 'reviewed');
        $timestamp = '2040-12-15 09:15:00';
        $report->forceFill(['reviewed_by' => $admin->id, 'reviewed_at' => $timestamp, 'review_notes' => 'Periksa kembali jalur evakuasi.'])->save();

        $this->browse(function (Browser $browser) use ($employee, $report, $admin, $timestamp): void {
            $browser->loginAs($employee)->visitRoute('daily-inspections.show', $report)
                ->assertSeeIn('#review-result', 'Periksa kembali jalur evakuasi.')
                ->assertSeeIn('#review-result', $admin->name)
                ->assertSeeIn('#review-result', Carbon::parse($timestamp)->translatedFormat('d M Y H:i'));
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-14: Akses Detail Milik Orang Lain
    |--------------------------------------------------------------------------
    */

    public function test_tc14_foreign_inspection_is_forbidden(): void
    {
        $employee = $this->fixtureUser();
        $foreign = $this->inspection($this->fixtureUser(), $this->area(), Shift::query()->firstOrFail());
        $this->browse(function (Browser $browser) use ($employee, $foreign): void {
            $url = route('daily-inspections.show', $foreign);
            $browser->loginAs($employee)->visit($url)->assertSee('403')->assertSee('Akses ditolak');
            $this->assertHttpStatus($browser, $url, 403);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-15: Akses Tanpa Login
    |--------------------------------------------------------------------------
    */

    public function test_tc15_guest_is_redirected_from_inspection_list(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visitRoute('daily-inspections.index')
                ->waitForLocation('/login')->assertPathIs('/login');
        });
    }

    /*
    |--------------------------------------------------------------------------
    | TC-16: Detail ID Tidak Ada
    |--------------------------------------------------------------------------
    */

    public function test_tc16_missing_inspection_returns_not_found(): void
    {
        $admin = $this->fixtureUser('admin');
        $url = route('daily-inspections.show', DailyInspection::max('id') + 1);
        $this->browse(function (Browser $browser) use ($admin, $url): void {
            $browser->loginAs($admin)->visit($url)->assertSee('404');
            $this->assertHttpStatus($browser, $url, 404);
        });
    }

    private function withInspectionList(callable $check): void
    {
        $employee = $this->fixtureUser();
        $area = $this->area(false);
        $shift = Shift::query()->firstOrFail();
        $otherShift = $this->alternateShift = Shift::create([
            'code' => 'P18'.Str::upper(Str::random(8)), 'name' => 'Shift PBI-18',
            'starts_at' => '15:00', 'ends_at' => '23:00', 'is_active' => true,
        ]);
        $reports = [
            'match' => $this->inspection($employee, $area, $shift),
            'area' => $this->inspection($employee, $this->area(), $shift),
            'shift' => $this->inspection($employee, $area, $otherShift),
            'status' => $this->inspection($employee, $area, $shift, 'reviewed'),
            'before' => $this->inspection($employee, $area, $shift, date: '2040-12-13'),
            'start' => $this->inspection($employee, $area, $shift, date: '2040-12-14'),
            'end' => $this->inspection($employee, $area, $shift, date: '2040-12-16'),
            'after' => $this->inspection($employee, $area, $shift, date: '2040-12-17'),
        ];

        $this->browse(function (Browser $browser) use ($employee, $reports, $check): void {
            $browser->loginAs($employee)->visitRoute('daily-inspections.index')->waitFor('#inspection-filter');
            $check($browser, $reports);
        });
    }

    /**
     * @param  array<string, DailyInspection>  $reports
     * @param  list<string>  $excluded
     */
    private function assertList(Browser $browser, array $reports, array $excluded = []): void
    {
        $this->assertSame((count($reports) - count($excluded)).' inspeksi', $browser->text(self::BADGE));
        foreach ($reports as $key => $report) {
            if (in_array($key, $excluded, true)) {
                $browser->assertMissing($this->detailLink($report));
            } else {
                $browser->assertPresent($this->detailLink($report));
            }
        }
    }

    /** @return array<string, string> */
    private function combinedFilters(DailyInspection $report): array
    {
        return [
            'work_area_id' => (string) $report->work_area_id,
            'shift_id' => (string) $report->shift_id,
            'status' => 'submitted',
            'date_from' => self::DATE,
            'date_to' => self::DATE,
        ];
    }

    private function withFinding(callable $check): void
    {
        $admin = $this->fixtureUser('admin', true);
        $employee = $this->fixtureUser();
        $area = $this->area();
        $shift = Shift::query()->firstOrFail();
        $report = $this->inspection($employee, $area, $shift, 'closed');
        $timestamp = '2040-12-15 10:30:00';
        DB::table('daily_inspection')->where('id', $report->id)->update([
            'reviewed_by' => $admin->id, 'reviewed_at' => $timestamp, 'review_notes' => 'Periksa kembali jalur evakuasi.',
        ]);
        $answer = $this->answer($report, 'no', 'Apakah jalur evakuasi bebas hambatan?');
        $this->answer($report, 'na', 'Apakah alat angkat digunakan?');
        $finding = InspectionFinding::forceCreate([
            'inspection_answer_id' => $answer, 'pic_id' => $employee->id, 'status' => 'closed',
            'description' => 'Jalur evakuasi tertutup.', 'corrective_action' => 'Material sudah dipindahkan.',
            'closed_by' => $employee->id, 'closed_at' => $timestamp,
        ]);
        $initialPhoto = $this->photo($employee, 'inspection_photos', 'inspection_answer_id', $answer, 'kondisi-awal.png');
        $resolutionPhoto = $this->photo($employee, 'finding_photos', 'inspection_finding_id', $finding->id, 'bukti-perbaikan.png');
        $initialUrl = route('daily-inspections.photos.show', [$report, $initialPhoto]);
        $resolutionUrl = route('daily-inspections.findings.photos.show', [$report, $finding, $resolutionPhoto]);

        $this->browse(function (Browser $browser) use ($admin, $report, $area, $initialUrl, $resolutionUrl, $check): void {
            $this->login($browser, $admin);
            $browser->visitRoute('daily-inspections.index')->waitFor('#inspection-filter');
            $this->filter($browser, ['work_area_id' => (string) $area->id]);
            $this->openDetail($browser, $report);
            $check($browser, $report, $initialUrl, $resolutionUrl);
        });
    }

    private function fixtureUser(string $role = 'employee', bool $hse = false): User
    {
        $department = Department::query()->where('is_hse', $hse)->where('is_active', true)->firstOrFail();
        $user = User::factory()->create([
            'name' => 'PBI18 '.Str::random(10),
            'role' => $role,
            'department_id' => $department->id,
        ]);
        $this->users[] = $user;

        return $user;
    }

    private function area(bool $active = true): WorkArea
    {
        $area = WorkArea::factory()->create(['name' => 'PBI18 '.Str::random(10), 'is_active' => $active]);
        $this->areas[] = $area;

        return $area;
    }

    private function inspection(User $inspector, WorkArea $area, Shift $shift, string $status = 'submitted', string $date = self::DATE): DailyInspection
    {
        $id = DB::table('daily_inspection')->insertGetId([
            'client_request_id' => Str::uuid()->toString(), 'inspector_id' => $inspector->id,
            'department_id' => $inspector->department_id, 'work_area_id' => $area->id, 'shift_id' => $shift->id,
            'inspection_date' => $date, 'status' => $status, 'notes' => 'Catatan umum PBI-18',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->inspectionIds[] = $id;

        return DailyInspection::query()->findOrFail($id);
    }

    private function answer(DailyInspection $inspection, string $answer, string $text): int
    {
        $question = $inspection->workArea->questions()->create([
            'question' => $text, 'sort_order' => $inspection->answers()->count() + 1, 'is_active' => true,
        ]);

        return $inspection->answers()->create([
            'inspection_question_id' => $question->id, 'question_snapshot' => $text,
            'answer' => $answer, 'notes' => 'Catatan temuan PBI-18',
        ])->id;
    }

    private function photo(User $user, string $table, string $foreignKey, int $id, string $name): int
    {
        $path = 'pbi18-dusk/'.Str::uuid().'.png';
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=');
        Storage::disk('local')->put($path, $image);
        $this->photoPaths[] = $path;

        return DB::table($table)->insertGetId([
            $foreignKey => $id, 'uploaded_by' => $user->id, 'disk' => 'local', 'path' => $path,
            'original_name' => $name, 'mime_type' => 'image/png', 'size_bytes' => strlen($image),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function login(Browser $browser, User $user): void
    {
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit('/login')->waitFor('input[name="login"]')
            ->type('login', $user->username)->type('password', 'password')
            ->click('button[type="submit"]')->waitForLocation('/dashboard');
    }

    /** @param array<string, string> $filters */
    private function filter(Browser $browser, array $filters): void
    {
        $browser->waitForReload(function (Browser $page) use ($filters): void {
            $page->driver->executeScript(<<<'JS'
                const form = document.querySelector('#inspection-filter');
                for (const [name, value] of Object.entries(arguments[0])) {
                    form.elements.namedItem(name).value = value;
                }
                form.requestSubmit(form.querySelector('button[type="submit"]'));
                JS, [$filters + array_fill_keys(['work_area_id', 'shift_id', 'status', 'date_from', 'date_to'], '')]);
        });
    }

    /** @return list<string> */
    private function cards(Browser $browser): array
    {
        return $browser->script('return Array.from(document.querySelectorAll("#summary-cards strong"), card => card.textContent.trim())')[0];
    }

    private function openDetail(Browser $browser, DailyInspection $inspection): void
    {
        $browser->waitFor($this->detailLink($inspection));
        $browser->driver->executeScript('document.querySelector(arguments[0]).click()', [$this->detailLink($inspection)]);
        $browser->waitForLocation('/daily-inspections/'.$inspection->id)->waitFor('#inspection-summary');
    }

    private function detailLink(DailyInspection $inspection): string
    {
        return 'a[href$="/daily-inspections/'.$inspection->id.'"]';
    }

    private function assertHttpStatus(Browser $browser, string $url, int $status): void
    {
        $browser->driver->executeScript(<<<'JS'
            window.pbi18Status = null;
            fetch(arguments[0], {cache: 'no-store'}).then(response => window.pbi18Status = response.status)
                .catch(() => window.pbi18Status = -1);
            JS, [$url]);
        $browser->waitUntil('window.pbi18Status !== null');
        $this->assertSame($status, $browser->script('return window.pbi18Status')[0]);
    }
}
