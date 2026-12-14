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
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\DuskTestCase;

class Pbi18DailyInspectionReadBrowserTest extends DuskTestCase
{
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_tc01_tc03_tc13_tc15_tc16_tc23_tc24_employees_see_only_their_own_inspections(bool $hse): void
    {
        $employee = $this->fixtureUser('employee', $hse);
        $other = $this->fixtureUser('employee', ! $hse);
        $area = $this->area();
        $shift = Shift::query()->firstOrFail();
        $own = $this->inspection($employee, $area, $shift);
        $foreign = $this->inspection($other, $area, $shift);
        $this->answer($own, 'yes', 'Apakah jalur evakuasi bersih?');

        $this->browse(function (Browser $browser) use ($employee, $area, $own, $foreign): void {
            $this->login($browser, $employee);
            $browser->clickLink('Inspeksi Harian')->waitFor('#inspection-filter')
                ->assertSee('Riwayat inspeksi yang Anda kirim.')
                ->assertPresent($this->detailLink($own))->assertMissing($this->detailLink($foreign));
            $this->assertSame(['1', '1', '0', '0'], $this->cards($browser));

            $this->filter($browser, ['work_area_id' => (string) $area->id]);
            $browser->assertPresent($this->detailLink($own))->assertMissing($this->detailLink($foreign));
            $this->openDetail($browser, $own);
            $browser
                ->assertSeeIn('#inspection-summary', $employee->name)
                ->assertSeeIn('#inspection-answers', 'Apakah jalur evakuasi bersih?')
                ->assertSeeIn('#inspection-findings', 'Tidak ditemukan kondisi tidak aman')
                ->assertMissing('#inspection-findings [data-finding-id]');
            $this->assertHttpStatus($browser, route('daily-inspections.show', $foreign), 403);
        });
    }

    public function test_tc04_tc10_employee_empty_list_and_filter_without_matches(): void
    {
        $employee = $this->fixtureUser();
        $this->browse(function (Browser $browser) use ($employee): void {
            $this->login($browser, $employee);
            $browser->visitRoute('daily-inspections.index')->waitFor('#inspection-filter')
                ->assertSeeIn('tbody', 'Belum ada inspeksi yang dikirim.');
            $this->assertSame(['0', '0', '0', '0'], $this->cards($browser));

            $this->filter($browser, ['status' => 'closed']);
            $browser->assertSeeIn('tbody', 'Data tidak ditemukan.');
            $this->assertSame(['0', '0', '0', '0'], $this->cards($browser));
        });
    }

    public function test_tc02_tc05_to_tc12_tc19_tc20_admin_filters_and_resets_with_unchanged_cards(): void
    {
        $admin = $this->fixtureUser('admin');
        $employee = $this->fixtureUser();
        $other = $this->fixtureUser('employee', true);
        $area = $this->area(false);
        $otherArea = $this->area();
        $shift = Shift::query()->firstOrFail();
        $otherShift = $this->alternateShift = Shift::create([
            'code' => 'P18'.Str::upper(Str::random(8)), 'name' => 'Shift PBI-18',
            'starts_at' => '15:00', 'ends_at' => '23:00', 'is_active' => true,
        ]);
        $match = $this->inspection($employee, $area, $shift);
        $wrongArea = $this->inspection($other, $otherArea, $shift);
        $wrongShift = $this->inspection($other, $area, $otherShift);
        $wrongStatus = $this->inspection($other, $area, $shift, 'reviewed');
        $wrongDate = $this->inspection($other, $area, $shift, 'submitted', '2040-12-14');
        $later = $this->inspection($other, $area, $shift, 'submitted', '2040-12-16');

        $this->browse(function (Browser $browser) use ($admin, $area, $shift, $match, $wrongArea, $wrongShift, $wrongStatus, $wrongDate, $later): void {
            $this->login($browser, $admin);
            $browser->visitRoute('daily-inspections.index')->waitFor('#inspection-filter')
                ->assertSee('Riwayat seluruh inspeksi.')
                ->assertPresent($this->detailLink($match))->assertPresent($this->detailLink($wrongArea));
            $cards = $this->cards($browser);
            $this->assertCount(4, $cards);

            foreach ([
                ['work_area_id' => (string) $area->id],
                ['shift_id' => (string) $shift->id],
                ['status' => 'submitted'],
                ['date_from' => self::DATE, 'date_to' => self::DATE],
                ['date_from' => self::DATE],
                ['date_to' => self::DATE],
            ] as $index => $filters) {
                $this->filter($browser, $filters);
                $browser->assertPresent($this->detailLink($match));
                $excluded = [$wrongArea, $wrongShift, $wrongStatus, $wrongDate, $wrongDate, $later][$index];
                $browser->assertMissing($this->detailLink($excluded));
            }

            $this->filter($browser, [
                'work_area_id' => (string) $area->id, 'shift_id' => (string) $shift->id,
                'status' => 'submitted', 'date_from' => self::DATE, 'date_to' => self::DATE,
            ]);
            $browser->assertPresent($this->detailLink($match))
                ->assertMissing($this->detailLink($wrongArea))->assertMissing($this->detailLink($wrongShift))
                ->assertMissing($this->detailLink($wrongStatus))->assertMissing($this->detailLink($wrongDate))
                ->assertMissing($this->detailLink($later))
                ->assertSeeIn('section:has(> #inspection-filter) > .panel-head > .badge', '1 inspeksi');
            $this->assertSame($cards, $this->cards($browser));

            $browser->waitForReload(fn (Browser $page) => $page->clickLink('Reset'))
                ->assertSelected('#inspection-filter select[name="work_area_id"]', '')
                ->assertSelected('#inspection-filter select[name="shift_id"]', '')
                ->assertSelected('#inspection-filter select[name="status"]', '')
                ->assertInputValue('#inspection-filter input[name="date_from"]', '')
                ->assertInputValue('#inspection-filter input[name="date_to"]', '')
                ->assertPresent($this->detailLink($wrongArea));
            $this->assertSame($cards, $this->cards($browser));

            $this->filter($browser, ['date_from' => '2040-12-16', 'date_to' => '2040-12-14']);
            $browser->assertSee('Tanggal akhir tidak boleh lebih awal dari tanggal awal.')
                ->assertPresent($this->detailLink($match))->assertPresent($this->detailLink($wrongArea));
        });
    }

    public function test_tc13_tc14_tc22_detail_shows_findings_photos_follow_up_and_review(): void
    {
        $admin = $this->fixtureUser('admin', true);
        $employee = $this->fixtureUser();
        $area = $this->area();
        $shift = Shift::query()->firstOrFail();
        $report = $this->inspection($employee, $area, $shift, 'closed');
        $outsider = $this->fixtureUser('employee', true);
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

        $this->browse(function (Browser $browser) use ($admin, $employee, $report, $area, $shift, $timestamp, $initialUrl, $resolutionUrl, $outsider): void {
            $this->login($browser, $admin);
            $browser->visitRoute('daily-inspections.index')->waitFor('#inspection-filter');
            $this->filter($browser, ['work_area_id' => (string) $area->id]);
            $row = 'tr:has('.$this->detailLink($report).')';
            $browser->assertSeeIn($row.' td:nth-child(5)', '1');
            $this->openDetail($browser, $report);
            $browser->assertSeeIn('#inspection-summary', $area->name)
                ->assertSeeIn('#inspection-summary', $employee->name)->assertSeeIn('#inspection-summary', $shift->name)
                ->assertSeeIn('#inspection-summary', Carbon::parse(self::DATE)->translatedFormat('d M Y'))
                ->assertSeeIn('#inspection-summary', 'Selesai')->assertSeeIn('#inspection-summary', 'Catatan umum PBI-18')
                ->assertSeeIn('#inspection-answers', 'Apakah jalur evakuasi bebas hambatan?')
                ->assertSeeIn('#inspection-answers', 'Tidak Berlaku')->assertSeeIn('#inspection-answers', 'Catatan temuan PBI-18')
                ->assertSeeIn('#inspection-findings', 'PIC: '.$employee->department->name)
                ->assertSeeIn('#inspection-findings', 'Perbaikan selesai')
                ->assertSeeIn('#inspection-findings', 'Material sudah dipindahkan.')
                ->assertSeeIn('#inspection-findings', Carbon::parse($timestamp)->translatedFormat('d M Y H:i'))
                ->assertSeeLink('kondisi-awal.png')->assertSeeLink('bukti-perbaikan.png')
                ->assertSeeIn('#review-result', 'Periksa kembali jalur evakuasi.')
                ->assertSeeIn('#review-result', $admin->name)
                ->assertSeeIn('#review-result', Carbon::parse($timestamp)->translatedFormat('d M Y H:i'));
            $this->assertHttpStatus($browser, $initialUrl, 200);
            $this->assertHttpStatus($browser, $resolutionUrl, 200);
            $this->login($browser, $outsider);
            $this->assertHttpStatus($browser, $initialUrl, 403);
            $this->assertHttpStatus($browser, $resolutionUrl, 403);
        });
    }

    public function test_tc17_guest_is_redirected_from_list_and_detail(): void
    {
        $this->browse(function (Browser $browser): void {
            foreach (['daily-inspections.index', 'daily-inspections.show'] as $route) {
                $browser->visitRoute($route, $route === 'daily-inspections.show' ? [1] : [])
                    ->waitForLocation('/login')->assertPathIs('/login');
            }
        });
    }

    public function test_inspection_photos_return_404_for_missing_records_or_files(): void
    {
        $employee = $this->fixtureUser();
        $report = $this->inspection($employee, $this->area(), Shift::query()->firstOrFail());
        $answer = $this->answer($report, 'no', 'Apakah area kerja aman?');
        $finding = InspectionFinding::forceCreate([
            'inspection_answer_id' => $answer,
            'description' => 'Perlu tindak lanjut.',
            'status' => 'open',
        ]);
        $initialPhoto = $this->photo($employee, 'inspection_photos', 'inspection_answer_id', $answer, 'kondisi-awal.png', writeFile: false);
        $resolutionPhoto = $this->photo($employee, 'finding_photos', 'inspection_finding_id', $finding->id, 'bukti-perbaikan.png', writeFile: false);

        $this->browse(function (Browser $browser) use ($employee, $report, $finding, $initialPhoto, $resolutionPhoto): void {
            $this->login($browser, $employee);
            $this->assertHttpStatus($browser, route('daily-inspections.photos.show', [$report, PHP_INT_MAX]), 404);
            $this->assertHttpStatus($browser, route('daily-inspections.findings.photos.show', [$report, $finding, PHP_INT_MAX]), 404);
            $this->assertHttpStatus($browser, route('daily-inspections.photos.show', [$report, $initialPhoto]), 404);
            $this->assertHttpStatus($browser, route('daily-inspections.findings.photos.show', [$report, $finding, $resolutionPhoto]), 404);
        });
    }

    public function test_tc21_tc25_super_admin_sees_all_inspections_and_pagination(): void
    {
        $admin = User::query()->where('role', 'super_admin')->where('username', 'admin')->firstOrFail();
        $first = $this->fixtureUser();
        $second = $this->fixtureUser('employee', true);
        $area = $this->area();
        $shift = Shift::query()->firstOrFail();
        $oldest = $this->inspection($first, $area, $shift, 'submitted', '2040-12-14');

        foreach (range(1, 10) as $number) {
            $this->inspection($number % 2 === 0 ? $first : $second, $area, $shift);
        }

        $this->browse(function (Browser $browser) use ($admin, $first, $second, $area, $oldest): void {
            $this->login($browser, $admin, 'DemoOnly!2026');
            $browser->visitRoute('daily-inspections.index')->waitFor('#inspection-filter');
            $this->filter($browser, ['work_area_id' => (string) $area->id]);
            $browser->assertSeeIn('tbody', $first->name)->assertSeeIn('tbody', $second->name)
                ->assertPresent('tbody tr:nth-child(10)')->assertMissing('tbody tr:nth-child(11)')
                ->assertMissing($this->detailLink($oldest));
            $browser->waitForReload(fn (Browser $page) => $page->click('a[aria-label][href*="page=2"]'))
                ->assertPresent($this->detailLink($oldest))->assertMissing('tbody tr:nth-child(2)');
            $missingId = ((int) DailyInspection::query()->max('id')) + 1;
            $this->assertHttpStatus($browser, route('daily-inspections.show', $missingId), 404);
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

    private function photo(User $user, string $table, string $foreignKey, int $id, string $name, bool $writeFile = true): int
    {
        $path = 'pbi18-dusk/'.Str::uuid().'.png';
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=');
        if ($writeFile) {
            Storage::disk('local')->put($path, $image);
            $this->photoPaths[] = $path;
        }

        return DB::table($table)->insertGetId([
            $foreignKey => $id, 'uploaded_by' => $user->id, 'disk' => 'local', 'path' => $path,
            'original_name' => $name, 'mime_type' => 'image/png', 'size_bytes' => strlen($image),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function login(Browser $browser, User $user, string $password = 'password'): void
    {
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit('/login')->waitFor('input[name="login"]')
            ->type('login', $user->username)->type('password', $password)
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
