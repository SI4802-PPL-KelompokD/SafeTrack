<?php

namespace Tests\Browser;

use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use App\Support\IdFormat;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\DuskTestCase;

/**
 * PBI-13 Pengajuan Penyelesaian Laporan (Jira ST-17) — Browser Testing (Laravel Dusk).
 *
 * Setiap test case pada Jira (TC13-01 s.d. TC13-14)
 * dipetakan 1:1 menjadi satu method agar mudah ditelusuri, dengan jeda antar-step
 * dan seluruh data uji berbahasa Indonesia.
 */
class Pbi13HazardResolutionBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** Password default user factory untuk pengujian login melalui UI. */
    private const PASSWORD = 'password';

    /** Gambar JPEG minimal yang valid untuk simulasi request langsung via fetch. */
    private const TINY_JPG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7Pj4+JS5ESUM8SDc9Pjv/2wBDAQoLCw4NDhwQEBw7KCIoOzs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozv/wAARCAAIAAgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDJooorxD7o/9k=';

    protected array $additionalBrowserArguments = [
        '--use-fake-device-for-media-stream',
        '--use-fake-ui-for-media-stream',
    ];

    /** @var list<string> */
    private array $fixtures = [];

    /** @var list<int> */
    private array $reportIdsForCleanup = [];

    /** @var list<string> */
    private array $findingPhotoPaths = [];

    /** @var list<string> */
    private array $initialStoredFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initialStoredFiles = Storage::disk('local')->files('hazard-resolutions');
    }

    protected function tearDown(): void
    {
        try {
            DB::unprepared('DROP TRIGGER IF EXISTS dusk_fail_resolution_photo');

            $resolutionDir = storage_path('app/private/hazard-resolutions');
            if (is_file($resolutionDir)) {
                @unlink($resolutionDir);
            }

            if ($this->reportIdsForCleanup !== []) {
                HazardResolution::query()
                    ->whereIn('hazard_report_id', $this->reportIdsForCleanup)
                    ->with('photos')
                    ->each(function (HazardResolution $resolution): void {
                        foreach ($resolution->photos as $photo) {
                            Storage::disk($photo->disk)->delete($photo->path);
                        }
                    });
            }
        } finally {
            foreach ($this->findingPhotoPaths as $path) {
                Storage::disk('local')->delete($path);
            }

            File::delete($this->fixtures);
            parent::tearDown();
        }
    }

    /**
     * Memberikan jeda antar-step agar alur pengujian browser dapat diikuti mata manusia.
     */
    private function slow(Browser $browser, int $defaultDelayMs = 700): Browser
    {
        return $browser->pause((int) env('DUSK_SLOWMO', $defaultDelayMs));
    }

    /**
     * TC13-01 (Normal): Karyawan Operasional dan HSE dapat membuka pop-up pengajuan
     * dengan ringkasan laporan, foto temuan, kontrol unggah, dan pilihan departemen aktif.
     */
    public function test_tc13_01_operational_and_hse_employees_can_open_resolution_modal(): void
    {
        $operationalDeptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $hseDeptId = $this->createDepartment('HSE', 'Departemen HSE', true);

        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $operationalDeptId);
        $operationalEmployee = $this->createIndonesianUser('Karyawan Operasional', 'employee', $operationalDeptId);
        $hseEmployee = $this->createIndonesianUser('Karyawan HSE', 'employee', $hseDeptId);

        $report = $this->createIndonesianReport(
            $reporter,
            'open',
            'Palang akses kendaraan rusak',
            'Gerbang Tambang Utara'
        );
        $this->reportIdsForCleanup[] = $report->id;
        $findingPhoto = $this->createFindingPhoto($report, $reporter, 'jpg', 'image/jpeg');

        $this->browse(function (Browser $browser) use ($operationalEmployee, $hseEmployee, $report, $findingPhoto, $operationalDeptId, $hseDeptId): void {
            foreach (['operasional' => $operationalEmployee, 'hse' => $hseEmployee] as $label => $employee) {
                $this->loginViaForm($browser, $employee);
                $this->openFormFromList($browser, $report);
                $this->slow($browser)
                    ->assertPresent('#resolution-dialog[open]')
                    ->assertSeeIn('#resolution-dialog h2', 'Ajukan Penyelesaian')
                    ->assertSeeIn('.hazard-resolution-summary', $report->title)
                    ->assertSeeIn('.hazard-resolution-summary', $report->location)
                    ->assertAttribute('.hazard-resolution-summary img', 'src', route('hazards.photos.show', [$report, $findingPhoto]))
                    ->assertSeeIn('@resolution-form', 'Departemen Penyelesai')
                    ->assertSelectHasOptions('department_id', [(string) $operationalDeptId, (string) $hseDeptId])
                    ->assertSelected('department_id', '')
                    ->assertSeeIn('@resolution-form', 'Foto Bukti Penyelesaian')
                    ->assertSeeIn('@resolution-form', 'Ambil Foto')
                    ->assertSeeIn('@resolution-form', 'Pilih dari Galeri')
                    ->assertPresent('#resolution-take-photo')
                    ->assertPresent('#resolution-pick-photo')
                    ->assertAttribute('#resolution-camera', 'capture', 'environment')
                    ->assertMissing('input[name="submitted_by"]')
                    ->assertMissing('input[name="submitted_at"]');

                $this->selectDepartment($browser, $employee->department_id);
                $this->evidence($this->slow($browser, 1800), $label);
                $browser->clickLink('Batal')
                    ->waitUntilMissing('#resolution-dialog[open]');
                $this->slow($browser)->click('form[action$="/logout"] button')->waitForLocation('/login');
            }
        }, finalPauseMs: 1000);

        $this->assertNothingSaved();
    }

    /**
     * TC13-02 (Normal): Karyawan mengunggah JPG (dengan ganti foto setelah pratinjau)
     * dan PNG secara terpisah, lalu melihat konfirmasi dan data pengajuan setelah muat ulang.
     */
    public function test_tc13_02_employee_submits_jpg_with_replacement_and_png_and_sees_detail_after_reload(): void
    {
        $departmentId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $departmentId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $departmentId);

        $jpgReport = $this->createIndonesianReport($reporter, 'open', 'Kabel terkelupas di area produksi', 'Gedung Produksi A');
        $pngReport = $this->createIndonesianReport($reporter, 'open', 'Lantai licin dekat pintu gudang', 'Gudang Logistik B');
        $this->reportIdsForCleanup = [$jpgReport->id, $pngReport->id];

        $initialJpg = $this->fixture('bukti-awal.jpg');
        $replacementJpg = $this->fixture('bukti-pengganti.jpg');
        $validPng = $this->fixture('bukti.png');

        $this->browse(function (Browser $browser) use ($employee, $jpgReport, $pngReport, $initialJpg, $replacementJpg, $validPng): void {
            $jpgStartedAt = now()->startOfSecond();
            $this->openForm($browser, $employee, $jpgReport);
            $this->slow($browser)->attach('#resolution-gallery', $initialJpg)
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', basename($initialJpg));
            $this->evidence($this->slow($browser, 1800), 'jpg-awal');
            $this->slow($browser)->click('#resolution-change-photo')
                ->waitUntilMissing('#resolution-photo-preview:not([hidden])');
            $this->slow($browser)->attach('#resolution-gallery', $replacementJpg)
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', basename($replacementJpg));
            $this->evidence($this->slow($browser, 1800), 'jpg-pengganti');
            $browser->waitForReload(fn (Browser $page) => $page->click('@submit-resolution'))
                ->waitForText('Pengajuan berhasil dikirim.')
                ->assertPathIs(route('hazards.show', $jpgReport, absolute: false));

            $jpgResolution = $jpgReport->resolutions()->sole();
            $jpgPhoto = $jpgResolution->photos()->sole();
            $this->assertSame(basename($replacementJpg), $jpgPhoto->original_name);
            $this->assertSame('image/jpeg', $jpgPhoto->mime_type);
            $this->assertSame(File::get($replacementJpg), Storage::disk('local')->get($jpgPhoto->path));
            $this->assertTrue($jpgResolution->submitted_at->betweenIncluded($jpgStartedAt, now()));
            Storage::disk('local')->assertExists($jpgPhoto->path);

            $jpgCard = '@resolution-'.$jpgResolution->id;
            $this->slow($browser)->refresh()->waitFor($jpgCard)
                ->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertSeeIn($jpgCard, $employee->name)
                ->assertSeeIn($jpgCard, $employee->department->name)
                ->assertSeeIn($jpgCard, IdFormat::dateTime($jpgResolution->submitted_at))
                ->assertSeeIn($jpgCard, 'Lihat foto bukti')
                ->assertAttribute($jpgCard.' a', 'href', route('hazards.resolution-photos.show', [$jpgReport, $jpgPhoto]));
            $this->evidence($this->slow($browser), 'jpg-detail');

            $pngStartedAt = now()->startOfSecond();
            $this->openFormFromList($browser, $pngReport);
            $this->selectDepartment($browser, $employee->department_id);
            $this->slow($browser)->attach('#resolution-gallery', $validPng)
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', basename($validPng));
            $this->evidence($this->slow($browser, 1800), 'png-pratinjau');
            $browser->waitForReload(fn (Browser $page) => $page->click('@submit-resolution'))
                ->waitForText('Pengajuan berhasil dikirim.')
                ->assertPathIs(route('hazards.show', $pngReport, absolute: false));

            $pngResolution = $pngReport->resolutions()->sole();
            $pngPhoto = $pngResolution->photos()->sole();
            $this->assertSame(basename($validPng), $pngPhoto->original_name);
            $this->assertSame('image/png', $pngPhoto->mime_type);
            $this->assertSame(File::get($validPng), Storage::disk('local')->get($pngPhoto->path));
            $this->assertTrue($pngResolution->submitted_at->betweenIncluded($pngStartedAt, now()));
            Storage::disk('local')->assertExists($pngPhoto->path);

            $pngCard = '@resolution-'.$pngResolution->id;
            $browser->refresh()->waitFor($pngCard)
                ->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertSeeIn($pngCard, $employee->name)
                ->assertSeeIn($pngCard, $employee->department->name)
                ->assertSeeIn($pngCard, IdFormat::dateTime($pngResolution->submitted_at))
                ->assertSeeIn($pngCard, 'Lihat foto bukti')
                ->assertAttribute($pngCard.' a', 'href', route('hazards.resolution-photos.show', [$pngReport, $pngPhoto]));
            $this->evidence($this->slow($browser, 1800), 'png-detail');
        }, finalPauseMs: 1000);
    }

    /**
     * TC13-04 (Exception): Pelapor tidak dapat mengajukan penyelesaian pada laporannya sendiri.
     */
    public function test_tc13_04_reporter_cannot_submit_resolution_for_own_report(): void
    {
        $departmentId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Andi Pratama', 'employee', $departmentId);
        $ownReport = $this->createIndonesianReport($reporter, 'open', 'Pagar pengaman tangga longgar', 'Area Produksi A');
        $this->reportIdsForCleanup[] = $ownReport->id;

        $this->browse(function (Browser $browser) use ($reporter, $ownReport): void {
            $this->loginViaForm($browser, $reporter);
            $this->slow($browser)->click('article[aria-label="Laporan bahaya terbaru"] .panel-link')
                ->waitForLocation('/laporan-saya')
                ->waitFor('@report-detail-'.$ownReport->id)
                ->assertSee($ownReport->title)
                ->assertSee($ownReport->code())
                ->assertSee('Open');
            $this->evidence($this->slow($browser), 'laporan-saya');

            $this->slow($browser)->click('@report-detail-'.$ownReport->id)
                ->waitForLocation(route('hazards.show', $ownReport, absolute: false))
                ->waitForText($ownReport->title)
                ->assertSeeIn('@report-resolution-status', 'Open')
                ->assertMissing('@open-resolution')
                ->assertMissing('#resolution-dialog')
                ->assertSee('Pelapor tidak dapat menyelesaikan laporannya sendiri.');
            $this->evidence($this->slow($browser), 'detail');

            $this->slow($browser)->visitRoute('hazards.resolutions.create', $ownReport)
                ->assertPathIs(route('hazards.resolutions.create', $ownReport, absolute: false))
                ->waitFor('#access-denied-card')
                ->assertSeeIn('#access-denied-card', 'ERROR 403')
                ->assertSeeIn('#access-denied-title', 'Akses ditolak')
                ->assertMissing('@resolution-form');
            $this->evidence($this->slow($browser), '403');

            $this->assertSame(403, $this->fetchStatus($browser, 'GET', route('hazards.resolutions.create', $ownReport)));
            $this->assertSame(403, $this->fetchStatus($browser, 'POST', route('hazards.resolutions.store', $ownReport), 'bukti.jpg', [
                'department_id' => (string) $reporter->department_id,
            ]));
        });

        $this->assertNothingSaved();
    }

    /**
     * TC13-05 (Exception): Karyawan tidak dapat mengajukan penyelesaian pada laporan berstatus Selesai.
     */
    public function test_tc13_05_employee_cannot_submit_resolution_for_closed_report(): void
    {
        $departmentId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $departmentId);
        $employee = $this->createIndonesianUser('Siti Rahmawati', 'employee', $departmentId);
        $closedReport = $this->createIndonesianReport($reporter, 'closed', 'Lampu penerangan jalur evakuasi mati', 'Lorong Gudang Timur');
        $this->reportIdsForCleanup[] = $closedReport->id;

        $this->browse(function (Browser $browser) use ($employee, $closedReport): void {
            $this->loginViaForm($browser, $employee, 1500);
            $this->slow($browser, 2000)->clickLink('Laporan Bahaya')
                ->waitForLocation('/laporan-bahaya')
                ->waitFor('@report-detail-'.$closedReport->id)
                ->assertSeeIn('tbody', $closedReport->title)
                ->assertSeeIn('tbody', 'Selesai');
            $this->evidence($this->slow($browser, 2500), 'daftar-selesai');

            $browser->waitForReload(fn (Browser $page) => $page->clickLink('Lihat Detail'))
                ->assertPathIs(route('hazards.show', $closedReport, absolute: false))
                ->waitForText($closedReport->title)
                ->assertSeeIn('@report-resolution-status', 'Selesai')
                ->assertMissing('@open-resolution')
                ->assertMissing('#resolution-dialog');
            $this->evidence($this->slow($browser, 3500), 'detail');

            $browser->visitRoute('hazards.resolutions.create', $closedReport)
                ->waitFor('#access-denied-card')
                ->assertPathIs(route('hazards.resolutions.create', $closedReport, absolute: false))
                ->assertSeeIn('#access-denied-card', 'ERROR 403')
                ->assertSeeIn('#access-denied-title', 'Akses ditolak')
                ->assertMissing('@resolution-form');
            $this->evidence($this->slow($browser, 3500), '403');

            $this->assertSame(403, $this->fetchStatus($browser, 'GET', route('hazards.resolutions.create', $closedReport)));
            $this->assertSame(403, $this->fetchStatus($browser, 'POST', route('hazards.resolutions.store', $closedReport), 'bukti.jpg', [
                'department_id' => (string) $employee->department_id,
            ]));
        });

        $this->assertNothingSaved();
    }

    /**
     * TC13-05b (Exception): Karyawan mendapat 404 untuk laporan yang tidak dapat diakses.
     */
    public function test_tc13_05b_employee_cannot_access_unavailable_reports(): void
    {
        $opsDeptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $opsDeptId);
        $employee = $this->createIndonesianUser('Dedi Kurniawan', 'employee', $opsDeptId);

        $archivedReport = $this->createIndonesianReport($reporter, 'archived', 'Laporan arsip tumpahan oli', 'Bengkel Utama');
        $unverifiedReport = $this->createIndonesianReport($reporter, 'pending', 'Laporan baru belum diverifikasi', 'Area Parkir Barat');
        $this->reportIdsForCleanup = [$archivedReport->id, $unverifiedReport->id];

        $this->browse(function (Browser $browser) use ($employee, $archivedReport, $unverifiedReport): void {
            $this->loginViaForm($browser, $employee, 1500);
            $this->slow($browser, 2000)->clickLink('Laporan Bahaya')
                ->waitForLocation('/laporan-bahaya')
                ->assertDontSee($archivedReport->title)
                ->assertDontSee($unverifiedReport->title);
            $this->evidence($this->slow($browser, 2500), 'daftar');

            foreach (['tidak-ada' => 999999, 'arsip' => $archivedReport->id, 'belum-diverifikasi' => $unverifiedReport->id] as $label => $targetId) {
                $browser->visitRoute('hazards.resolutions.create', $targetId)
                    ->assertPathIs(route('hazards.resolutions.create', $targetId, absolute: false))
                    ->assertSee('404');
                $this->evidence($this->slow($browser, 2500), '404-'.$label);
                $browser->back()->waitForLocation('/laporan-bahaya');
                $this->assertSame(404, $this->fetchStatus($browser, 'GET', route('hazards.resolutions.create', $targetId)));
                $this->assertSame(404, $this->fetchStatus($browser, 'POST', route('hazards.resolutions.store', $targetId), 'bukti.jpg'));
            }
        });

        $this->assertNothingSaved();
    }

    /**
     * TC13-06 (Exception): Pengunjung membuka URL form secara langsung dan diarahkan ke login.
     */
    public function test_tc13_06_guest_is_blocked_and_redirected_to_login(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Pipa bocor di ruang pompa', 'Ruang Pompa 1');
        $this->reportIdsForCleanup[] = $report->id;
        $this->browse(function (Browser $browser) use ($report): void {
            $this->openFormUrlFromAddressBar($browser, route('hazards.resolutions.create', $report));
            $browser->waitForLocation('/login')
                ->waitFor('#login')
                ->assertPathIs('/login')
                ->assertVisible('#btnSubmitLogin')
                ->assertMissing('@resolution-form');
            $this->evidence($browser, 'get-login');
        }, finalPauseMs: 3000);

        $this->assertNothingSaved();
    }

    /**
     * Tambahan: Karyawan dengan departemen akun nonaktif melihat alasan di detail dan ditolak 403.
     */
    public function test_employee_with_inactive_account_department_is_denied(): void
    {
        $opsDeptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $inactiveDeptId = $this->createDepartment('NONAKTIF', 'Departemen Nonaktif', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $opsDeptId);
        $employee = $this->createIndonesianUser('Rina Wijaya', 'employee', $inactiveDeptId);
        DB::table('departments')->where('id', $inactiveDeptId)->update(['is_active' => false]);

        $report = $this->createIndonesianReport($reporter, 'open', 'Tangga darurat terhalang barang', 'Gedung Kantor Lantai 2');
        $this->reportIdsForCleanup[] = $report->id;

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $this->slow($browser)->loginAs($employee)
                ->visitRoute('hazards.show', $report)
                ->waitForText($report->title)
                ->assertMissing('@open-resolution')
                ->assertMissing('#resolution-dialog')
                ->assertSee('Departemen pada akun Anda tidak tersedia atau tidak aktif.');
            $this->evidence($this->slow($browser), 'detail');

            $this->assertSame(403, $this->fetchStatus($browser, 'GET', route('hazards.resolutions.create', $report)));
            $this->assertSame(403, $this->fetchStatus($browser, 'POST', route('hazards.resolutions.store', $report), 'bukti.jpg'));

            $this->slow($browser)->visitRoute('hazards.resolutions.create', $report)->assertSee('403');
            $this->evidence($this->slow($browser), '403');
        });

        $this->assertNothingSaved();
    }

    public function test_tc13_07_requires_an_existing_active_department(): void
    {
        $ops = $this->createDepartment('OPS', 'Operasional', false);
        $active = $this->createDepartment('HSE', 'HSE', true);
        $inactive = $this->createDepartment('OFF', 'Departemen Nonaktif', false);
        DB::table('departments')->where('id', $inactive)->update(['is_active' => false]);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $ops);
        $employee = $this->createIndonesianUser('Rina Wijaya', 'employee', $ops);
        $report = $this->createIndonesianReport($reporter, 'open', 'Tangga darurat terhalang', 'Gedung Kantor');
        $this->reportIdsForCleanup[] = $report->id;
        $photo = $this->fixture('bukti-valid.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $photo, $active, $inactive): void {
            $this->loginViaForm($browser, $employee, 1000);
            $this->openFormFromList($browser, $report);
            $browser->assertSelected('department_id', '')
                ->assertSelectMissingOption('department_id', (string) $inactive);
            $this->slow($browser, 1200)->attach('#resolution-gallery', $photo)
                ->waitFor('#resolution-photo-preview:not([hidden])');
            $this->evidence($this->slow($browser, 1600), '01-foto-tanpa-departemen');
            $browser->click('@submit-resolution')->waitFor('#department-error')
                ->assertSeeIn('#department-error', 'Pilih Departemen Penyelesai.')
                ->assertVisible('#resolution-photo-preview');
            $this->evidence($this->slow($browser, 2000), '02-validasi-browser');
            $this->assertNothingSaved();

            foreach (['kosong' => null, 'tidak-terdaftar' => 999999, 'nonaktif' => $inactive] as $label => $departmentId) {
                $this->submitDirectPost($browser, route('hazards.resolutions.store', $report), $photo, $departmentId);
                $browser->waitFor('#resolution-dialog[open]')->waitFor('#department-error')
                    ->assertSeeIn('#department-error', $departmentId === null
                        ? 'Pilih Departemen Penyelesai.'
                        : 'Pilih Departemen Penyelesai yang tersedia dan aktif.')
                    ->assertSelected('department_id', '')
                    ->assertMissing('#photo-error:not([hidden])');
                $this->evidence($this->slow($browser, 2000), 'server-'.$label);
                $this->assertNothingSaved();
            }

            $this->selectDepartment($browser, $active);
            $browser->assertMissing('#department-error:not([hidden])')->attach('#resolution-gallery', $photo)
                ->waitFor('#resolution-photo-preview:not([hidden])')
                ->assertEnabled('@submit-resolution');
            $this->evidence($this->slow($browser, 2500), 'siap-mencoba-lagi');
        }, finalPauseMs: 1000);

        $this->assertNothingSaved();
    }

    /**
     * TC13-08 (Exception): Foto wajib dipilih dan ukuran JPG/PNG maksimal 5 MB.
     */
    public function test_tc13_08_rejects_missing_and_oversized_photos(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'APAR kedaluwarsa di koridor', 'Koridor Utama');
        $this->reportIdsForCleanup[] = $report->id;

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $this->openForm($browser, $employee, $report);
            $this->slow($browser, 1500)->assertInputValue('#resolution-gallery', '')
                ->click('@submit-resolution')
                ->waitFor('#photo-error')->assertSeeIn('#photo-error', 'Foto bukti wajib diunggah.')
                ->assertMissing('#resolution-photo-preview:not([hidden])');
            $this->evidence($this->slow($browser, 2000), '01-tanpa-foto');
            $this->assertNothingSaved();

            foreach (['jpg', 'png'] as $extension) {
                $filePath = $this->oversizedPhoto($extension);
                $this->assertGreaterThan(5 * 1024 * 1024, File::size($filePath));
                $this->assertSame('image/'.($extension === 'jpg' ? 'jpeg' : 'png'), mime_content_type($filePath));

                $this->slow($browser, 1500)->attach('#resolution-gallery', $filePath)
                    ->waitForTextIn('#photo-error', 'Ukuran foto bukti maksimal 5 MB.')
                    ->assertInputValue('#resolution-gallery', '')
                    ->assertMissing('#resolution-photo-preview:not([hidden])')
                    ->assertSelected('department_id', (string) $employee->department_id)
                    ->assertMissing('#department-error:not([hidden])');
                $this->evidence($this->slow($browser, 2500), $extension.'-lebih-5mb');
                $this->assertNothingSaved();
            }
        }, finalPauseMs: 1000);

        $this->assertNothingSaved();
    }

    /**
     * TC13-09 (Normal): Klik Batal menutup pop-up, tetap di detail, mengosongkan pratinjau
     * saat dibuka kembali, mempertahankan departemen, dan tidak menyimpan pengajuan.
     */
    public function test_tc13_09_cancel_clears_preview_keeps_department_and_does_not_save(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Tumpahan oli di jalur forklift', 'Area Produksi A');
        $this->reportIdsForCleanup[] = $report->id;
        $validJpg = $this->fixture('bukti.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $validJpg): void {
            $this->openForm($browser, $employee, $report);
            $this->slow($browser, 1200)->attach('#resolution-gallery', $validJpg)
                ->waitFor('#resolution-photo-preview:not([hidden])')
                ->assertSeeIn('#resolution-photo-preview', basename($validJpg));
            $this->evidence($this->slow($browser, 2000), '01-pratinjau');
            $browser->click('@cancel-resolution')
                ->waitUntilMissing('#resolution-dialog[open]')
                ->assertPathIs(route('hazards.show', $report, absolute: false))
                ->assertDontSee('Pengajuan berhasil dikirim.');

            $this->evidence($this->slow($browser, 1800), '02-kembali-ke-detail');
            $browser->clickLink('Ajukan Penyelesaian')
                ->waitFor('#resolution-dialog[open]')
                ->assertSelected('department_id', (string) $employee->department_id)
                ->assertMissing('#resolution-photo-preview:not([hidden])')
                ->assertInputValue('#resolution-gallery', '')
                ->assertMissing('#resolution-photo-preview img[src]');
            $this->evidence($this->slow($browser, 2000), '03-buka-ulang');
        }, finalPauseMs: 1000);

        $this->assertNothingSaved();
    }

    /**
     * Tambahan AC13-08: Kegagalan unggah dan kegagalan database setelah foto ditulis
     * menampilkan pesan gagal, membersihkan data parsial/foto yatim, dan berhasil saat dikirim ulang.
     */
    public function test_upload_and_database_failures_cleanup_and_allow_retry(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Panel listrik tidak terkunci', 'Ruang Panel B');
        $this->reportIdsForCleanup[] = $report->id;
        $validJpg = $this->fixture('bukti.jpg');

        $resolutionDir = storage_path('app/private/hazard-resolutions');
        $backupDir = storage_path('app/private/hazard-resolutions-backup-'.Str::uuid());

        $this->browse(function (Browser $browser) use ($employee, $report, $validJpg, $resolutionDir, $backupDir): void {
            $this->openForm($browser, $employee, $report);

            if (is_dir($resolutionDir)) {
                File::moveDirectory($resolutionDir, $backupDir);
            }
            File::ensureDirectoryExists(dirname($resolutionDir));
            File::put($resolutionDir, 'simulate-upload-failure');

            try {
                $this->slow($browser)->attach('#resolution-gallery', $validJpg)
                    ->waitFor('#resolution-photo-preview');
                $this->slow($browser)->click('@submit-resolution')
                    ->waitForText('Pengajuan gagal disimpan. Pilih kembali foto bukti dan coba lagi.')
                    ->assertPresent('#resolution-dialog[open]');
                $this->evidence($this->slow($browser), 'upload-failure');
            } finally {
                if (is_file($resolutionDir)) {
                    File::delete($resolutionDir);
                }
                if (is_dir($backupDir)) {
                    File::moveDirectory($backupDir, $resolutionDir);
                }
            }

            $this->assertNothingSaved();

            DB::unprepared('DROP TRIGGER IF EXISTS dusk_fail_resolution_photo');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dusk_fail_resolution_photo
                BEFORE INSERT ON resolution_photos
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated DB failure';
                END
            SQL);

            try {
                $this->slow($browser)->attach('#resolution-gallery', $validJpg)
                    ->waitFor('#resolution-photo-preview');
                $this->slow($browser)->click('@submit-resolution')
                    ->waitForText('Pengajuan gagal disimpan. Pilih kembali foto bukti dan coba lagi.')
                    ->assertPresent('#resolution-dialog[open]');
                $this->evidence($this->slow($browser), 'db-failure');
            } finally {
                DB::unprepared('DROP TRIGGER IF EXISTS dusk_fail_resolution_photo');
            }

            $this->assertNothingSaved();

            $this->slow($browser)->attach('#resolution-gallery', $validJpg)
                ->waitFor('#resolution-photo-preview');
            $this->slow($browser)->click('@submit-resolution')
                ->waitForText('Pengajuan berhasil dikirim.')
                ->assertPathIs(route('hazards.show', $report, absolute: false));
            $this->evidence($this->slow($browser), 'retry-success');
        });

        $resolution = HazardResolution::sole();
        $photo = $resolution->photos()->sole();
        $this->assertDatabaseCount('penyelesaian', 1);
        $this->assertDatabaseCount('resolution_photos', 1);
        Storage::disk('local')->assertExists($photo->path);
    }

    /**
     * Tambahan AC13-05: Server mengabaikan manipulasi penyelesai, waktu, dan status
     * dari klien serta mempertahankan status laporan induk tetap open.
     */
    public function test_ignores_tampered_metadata_and_keeps_open_report_status(): void
    {
        $operationalDeptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $hseDeptId = $this->createDepartment('HSE', 'Departemen HSE', true);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $operationalDeptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $operationalDeptId);
        $otherEmployee = $this->createIndonesianUser('Karyawan Lain', 'employee', $hseDeptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Pagar pembatas mesin lepas', 'Area Mesin Press');
        $this->reportIdsForCleanup[] = $report->id;
        $validJpg = $this->fixture('bukti.jpg');
        $startedAt = now()->startOfSecond();

        $this->browse(function (Browser $browser) use ($employee, $otherEmployee, $report, $validJpg): void {
            $this->openForm($browser, $employee, $report);
            $this->slow($browser)->attach('#resolution-gallery', $validJpg)
                ->waitFor('#resolution-photo-preview');

            $browser->driver->executeScript(
                <<<'JS'
                    const form = document.querySelector('#resolution-dialog form');
                    const fields = {
                        submitted_by: String(arguments[0]),
                        user_id: String(arguments[0]),
                        submitted_at: '2000-01-01 00:00:00',
                        status: 'accepted',
                    };
                    Object.entries(fields).forEach(([name, value]) => {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = name;
                        input.value = value;
                        form.appendChild(input);
                    });
                JS,
                [$otherEmployee->id]
            );

            $this->slow($browser)->click('@submit-resolution')
                ->waitForText('Pengajuan berhasil dikirim.')
                ->assertPathIs(route('hazards.show', $report, absolute: false));
            $this->evidence($this->slow($browser));
        });

        $resolution = HazardResolution::sole();
        $this->assertSame($employee->id, $resolution->submitted_by);
        $this->assertSame($operationalDeptId, $resolution->department_id);
        $this->assertSame(HazardResolution::STATUS_PENDING, $resolution->status);
        $this->assertTrue($resolution->submitted_at->betweenIncluded($startedAt, now()));
        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
        $this->assertSame(0, $report->histories()->count());
    }

    /**
     * TC13-03 (Normal): Pengambilan foto dari kamera simulasi menampilkan pratinjau,
     * menghentikan aliran kamera, dan menyimpan hasil jepretan sebagai JPG.
     */
    public function test_tc13_03_camera_capture_previews_saves_jpg_and_stops_camera(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Rambu peringatan rusak', 'Area Bongkar Muat');
        $this->reportIdsForCleanup[] = $report->id;

        $this->browse(function (Browser $browser) use ($employee, $report): void {
            $this->openForm($browser, $employee, $report);
            $this->slow($browser, 1500)->click('#resolution-take-photo')
                ->waitUntilEnabled('#resolution-capture');

            $browser->script('window.testCameraTrack = document.querySelector("#resolution-camera-preview video").srcObject.getVideoTracks()[0];');

            $this->evidence($this->slow($browser, 1800), 'kamera');
            $this->slow($browser)->click('#resolution-capture')
                ->waitFor('#resolution-photo-preview')
                ->assertSeeIn('#resolution-photo-preview', 'foto-penyelesaian.jpg')
                ->assertScript('window.testCameraTrack.readyState', 'ended')
                ->assertMissing('#resolution-camera-preview:not([hidden])');
            $this->evidence($this->slow($browser), 'preview');

            $this->slow($browser, 1500)->waitForReload(fn (Browser $page) => $page->click('@submit-resolution'))
                ->waitForText('Pengajuan berhasil dikirim.')
                ->assertPathIs(route('hazards.show', $report, absolute: false));
            $browser->assertSeeLink('Lihat foto bukti');
            $this->evidence($this->slow($browser, 1800), 'terkirim');
            $photo = $report->resolutions()->sole()->photos()->sole();
            $browser->visitRoute('hazards.resolution-photos.show', [$report, $photo])
                ->waitFor('img')->waitUntil('document.querySelector("img").naturalWidth > 0');
            $this->evidence($this->slow($browser, 1800), 'foto-jpg');
        }, finalPauseMs: 1000);

        $photo = HazardResolution::sole()->photos()->sole();
        $this->assertSame('foto-penyelesaian.jpg', $photo->original_name);
        $this->assertSame('image/jpeg', $photo->mime_type);
        Storage::disk('local')->assertExists($photo->path);
    }

    /**
     * TC13-10 (Exception): Pengajuan dengan status pending atau accepted pada laporan yang sama
     * menyembunyikan form dan menolak permintaan baru dengan 403.
     */
    #[TestWith([HazardResolution::STATUS_PENDING], 'pending')]
    #[TestWith([HazardResolution::STATUS_ACCEPTED], 'accepted')]
    public function test_tc13_10_blocks_duplicate_submission_when_pending_or_accepted_exists(string $status): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $reviewer = $status === HazardResolution::STATUS_ACCEPTED
            ? $this->createIndonesianUser('Admin HSE', 'admin', $this->createDepartment('HSE', 'HSE', true))
            : null;
        $report = $this->createIndonesianReport($reporter, 'open', 'Selang hidran bocor', 'Gedung B Sisi Selatan');
        $this->reportIdsForCleanup[] = $report->id;
        $resolution = $this->seedResolutionWithPhoto($report, $employee, $status, $reviewer);
        $photo = $resolution->photos()->sole();
        $notificationIds = DB::table('notifications')->orderBy('id')->pluck('id')->all();
        $before = Storage::disk('local')->files('hazard-resolutions');

        $this->browse(function (Browser $browser) use ($employee, $report, $resolution, $status): void {
            $this->loginViaForm($browser, $employee, 1000);
            $this->openReportFromList($browser, $report);
            $browser->assertMissing('@open-resolution')
                ->assertMissing('#resolution-dialog')
                ->assertSee('Anda sudah mengajukan penyelesaian.')
                ->assertSeeIn('@resolution-'.$resolution->id, $employee->name)
                ->assertSeeIn('@report-resolution-status', $status === HazardResolution::STATUS_PENDING ? 'Menunggu Verifikasi' : 'Open');
            if ($status === HazardResolution::STATUS_ACCEPTED) {
                $browser->assertSeeIn('@resolution-'.$resolution->id, 'Disetujui');
            }
            $this->evidence($this->slow($browser, 2500), '01-detail');
            $this->assertSame(403, $this->fetchStatus(
                $browser,
                'POST',
                route('hazards.resolutions.store', $report),
                'bukti-baru.jpg',
                ['client_request_id' => (string) Str::uuid(), 'department_id' => (string) $employee->department_id]
            ));
            $browser->visitRoute('hazards.resolutions.create', $report)
                ->waitFor('#access-denied-card')->assertSeeIn('#access-denied-card', 'ERROR 403');
            $this->evidence($this->slow($browser, 2500), '02-form-ditolak');
        }, finalPauseMs: 1000);

        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
        $this->assertSame($status, $report->resolutions()->sole()->status);
        $this->assertSame($resolution->id, $report->resolutions()->sole()->id);
        $this->assertSame($photo->id, $resolution->photos()->sole()->id);
        $this->assertSame($before, Storage::disk('local')->files('hazard-resolutions'));
        $this->assertSame($notificationIds, DB::table('notifications')->orderBy('id')->pluck('id')->all());
    }

    /**
     * TC13-11 (Normal): Setelah pengajuan sebelumnya berstatus rejected, form tersedia kembali
     * dan pengajuan baru tersimpan sebagai pending tanpa mengubah record lama.
     */
    public function test_tc13_11_allows_new_submission_after_previous_was_rejected(): void
    {
        $opsDeptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $hseDeptId = $this->createDepartment('HSE', 'Departemen HSE', true);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $opsDeptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $opsDeptId);
        $reviewer = $this->createIndonesianUser('Admin HSE', 'admin', $hseDeptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Kaca jendela ruang kontrol retak', 'Ruang Kontrol Utama');
        $this->reportIdsForCleanup[] = $report->id;

        $previous = $this->seedResolutionWithPhoto($report, $employee, HazardResolution::STATUS_REJECTED, $reviewer);
        $validJpg = $this->fixture('bukti-ulang.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $validJpg, $previous): void {
            $this->loginViaForm($browser, $employee, 1000);
            $this->openReportFromList($browser, $report);
            $browser->assertSeeIn('@resolution-'.$previous->id, 'Ditolak')->assertSeeLink('Ajukan Penyelesaian');
            $this->evidence($this->slow($browser, 2200), '01-ditolak');
            $browser->clickLink('Ajukan Penyelesaian')->waitFor('#resolution-dialog[open]');
            $this->selectDepartment($browser, $employee->department_id);
            $this->submitVisiblePhoto($browser, $report, $employee, $validJpg, 'ulang');
            $browser->assertSeeIn('@resolution-'.$previous->id, 'Ditolak');
            $this->evidence($this->slow($browser, 2200), '04-dua-pengajuan');
        }, finalPauseMs: 1000);

        $this->assertSame(HazardResolution::STATUS_REJECTED, $previous->refresh()->status);
        $new = $report->resolutions()->where('status', HazardResolution::STATUS_PENDING)->sole();
        $this->assertNotSame($previous->client_request_id, $new->client_request_id);
        $this->assertNotSame($previous->photos()->sole()->path, $new->photos()->sole()->path);
        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
    }

    /**
     * Tambahan: Pengiriman ulang permintaan dengan client_request_id yang sama
     * bersifat idempoten sehingga hanya menyimpan satu pengajuan dan satu foto.
     */
    public function test_replayed_request_with_same_client_request_id_saves_once(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'in_progress', 'Penutup mesin gerinda terlepas', 'Bengkel Fabrikasi');
        $this->reportIdsForCleanup[] = $report->id;
        $validJpg = $this->fixture('bukti.jpg');

        $this->browse(function (Browser $browser) use ($employee, $report, $validJpg): void {
            $this->openForm($browser, $employee, $report);
            $clientRequestId = (string) $browser->value('#resolution-dialog input[name="client_request_id"]');

            $this->slow($browser)->attach('#resolution-gallery', $validJpg)
                ->waitFor('#resolution-photo-preview');
            $this->slow($browser)->click('@submit-resolution')
                ->waitForText('Pengajuan berhasil dikirim.');

            $replayStatus = $this->fetchStatus(
                $browser,
                'POST',
                route('hazards.resolutions.store', $report),
                'bukti.jpg',
                ['client_request_id' => $clientRequestId, 'department_id' => (string) $employee->department_id]
            );
            $this->assertSame(200, $replayStatus);
            $this->evidence($this->slow($browser));
        });

        $this->assertDatabaseCount('penyelesaian', 1);
        $this->assertDatabaseCount('resolution_photos', 1);
        $this->assertCount(count($this->initialStoredFiles) + 1, Storage::disk('local')->files('hazard-resolutions'));
    }

    /**
     * TC13-12 (Normal): Dua karyawan berbeda pada sesi terpisah dapat mengirim pengajuan
     * pada laporan aktif yang sama dan tersimpan dengan identitas akun masing-masing.
     */
    public function test_tc13_12_two_different_employees_can_submit_for_same_report(): void
    {
        $firstDeptId = $this->createDepartment('OPS1', 'Operasional Satu', false);
        $secondDeptId = $this->createDepartment('OPS2', 'Operasional Dua', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $firstDeptId);
        $firstEmployee = $this->createIndonesianUser('Karyawan Satu', 'employee', $firstDeptId);
        $secondEmployee = $this->createIndonesianUser('Karyawan Dua', 'employee', $secondDeptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Penerangan area bongkar redup', 'Dermaga Logistik');
        $this->reportIdsForCleanup[] = $report->id;

        $firstPhoto = $this->fixture('bukti-karyawan-1.jpg');
        $secondPhoto = $this->fixture('bukti-karyawan-2.png');

        $this->browse(function (Browser $firstBrowser, Browser $secondBrowser) use ($firstEmployee, $secondEmployee, $report, $firstPhoto, $secondPhoto): void {
            $this->openForm($firstBrowser, $firstEmployee, $report);
            $this->submitVisiblePhoto($firstBrowser, $report, $firstEmployee, $firstPhoto, 'karyawan-1');

            $this->openForm($secondBrowser, $secondEmployee, $report);
            $this->submitVisiblePhoto($secondBrowser, $report, $secondEmployee, $secondPhoto, 'karyawan-2');
            $secondBrowser->assertSeeIn('#resolutions-title', 'Pengajuan Penyelesaian')
                ->assertSeeIn('.hazard-stack', $firstEmployee->name)
                ->assertSeeIn('.hazard-stack', $secondEmployee->name);
            $this->evidence($this->slow($secondBrowser, 2200), 'dua-pengaju');
        }, finalPauseMs: 1000);

        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
        $this->assertSame(2, $report->resolutions()->where('status', HazardResolution::STATUS_PENDING)->count());
    }

    public function test_tc13_13_one_employee_can_submit_on_another_report_with_a_pending_submission(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $first = $this->createIndonesianReport($reporter, 'open', 'Laporan A - Pagar longgar', 'Gudang A');
        $second = $this->createIndonesianReport($reporter, 'open', 'Laporan B - Tangga rusak', 'Gudang B');
        $this->reportIdsForCleanup = [$first->id, $second->id];

        $original = $this->seedResolutionWithPhoto($first, $employee, HazardResolution::STATUS_PENDING);
        $photoA = $original->photos()->sole();
        $photoB = $this->fixture('bukti-laporan-B.png');
        $this->assertNotSame(Storage::disk('local')->get($photoA->path), File::get($photoB));
        $firstPhotoUrl = route('hazards.resolution-photos.show', [$first, $photoA]);

        $this->browse(function (Browser $browser) use ($employee, $first, $second, $original, $firstPhotoUrl, $photoB): void {
            $this->loginViaForm($browser, $employee, 1000);
            $this->openReportFromList($browser, $first);
            $browser->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertAttribute('@resolution-'.$original->id.' img', 'src', $firstPhotoUrl)
                ->assertMissing('@open-resolution');
            $this->evidence($this->slow($browser, 2000), '01-laporan-A');

            $this->openFormFromList($browser, $second);
            $this->selectDepartment($browser, $employee->department_id);
            $this->submitVisiblePhoto($browser, $second, $employee, $photoB, '02-laporan-B');
            $new = $second->resolutions()->sole();
            $secondPhotoUrl = route('hazards.resolution-photos.show', [$second, $new->photos()->sole()]);

            $this->openReportFromList($browser, $first);
            $browser->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertAttribute('@resolution-'.$original->id.' img', 'src', $firstPhotoUrl)
                ->assertMissing('@resolution-'.$new->id);
            $this->evidence($this->slow($browser, 2000), '03-cek-ulang-A');

            $this->openReportFromList($browser, $second);
            $browser->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertAttribute('@resolution-'.$new->id.' img', 'src', $secondPhotoUrl)
                ->assertMissing('@resolution-'.$original->id);
            $this->evidence($this->slow($browser, 2000), '04-cek-ulang-B');
        }, finalPauseMs: 1000);

        $this->assertSame($original->id, $first->resolutions()->sole()->id);
        $this->assertSame($photoA->id, $original->photos()->sole()->id);
        $this->assertSame(HazardResolution::STATUS_PENDING, $original->refresh()->status);
        $this->assertDatabaseCount('penyelesaian', 2);
        $this->assertDatabaseCount('resolution_photos', 2);
    }

    public function test_tc13_14_displays_awaiting_verification_tag_and_filters_correctly(): void
    {
        $deptId = $this->createDepartment('OPS', 'Departemen Operasional', false);
        $reporter = $this->createIndonesianUser('Pelapor K3', 'employee', $deptId);
        $employee = $this->createIndonesianUser('Budi Santoso', 'employee', $deptId);
        $report = $this->createIndonesianReport($reporter, 'open', 'Jalur pejalan kaki tergenang air', 'Area Parkir Timur');
        $open = $this->createIndonesianReport($reporter, 'open', 'Pagar pembatas rusak', 'Area Parkir Barat');
        $this->reportIdsForCleanup = [$report->id, $open->id];
        $this->seedResolutionWithPhoto($report, $employee, HazardResolution::STATUS_PENDING);

        $this->browse(function (Browser $browser) use ($employee, $report, $open): void {
            $this->loginViaForm($browser, $employee, 1000);
            $this->slow($browser, 1200)->clickLink('Laporan Bahaya')->waitFor('@report-detail-'.$report->id)
                ->assertSeeIn('tbody', 'Menunggu Verifikasi')->assertSeeIn('tbody', 'Open');
            $this->assertSame(1, substr_count($browser->text('tbody'), 'Menunggu Verifikasi'));
            $this->evidence($this->slow($browser, 2000), '01-daftar');

            $browser->waitForReload(fn (Browser $page) => $page->clickLink($report->title))
                ->waitFor('@report-resolution-status')
                ->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi')
                ->assertDontSeeIn('.hazard-heading .hazard-badges', 'Open');
            $this->assertSame(1, substr_count($browser->text('.hazard-detail'), 'Menunggu Verifikasi'));
            $this->evidence($this->slow($browser, 2000), '02-detail');

            $browser->clickLink('Laporan Bahaya')->waitFor('@report-detail-'.$report->id);
            foreach ([HazardReport::STATUS_PENDING, HazardReport::STATUS_OPEN] as $status) {
                $this->slow($browser, 1200)->select('status', $status)->assertSelected('status', $status);
                $this->slow($browser, 1300)->waitForReload(fn (Browser $page) => $page->press('Terapkan'))
                    ->assertQueryStringHas('status', $status);
                $expected = $status === HazardReport::STATUS_PENDING ? $report : $open;
                $excluded = $status === HazardReport::STATUS_PENDING ? $open : $report;
                $browser->waitFor('@report-detail-'.$expected->id)->assertMissing('@report-detail-'.$excluded->id)
                    ->assertSeeIn('tbody', $expected->title)->assertDontSeeIn('tbody', $excluded->title);
                $this->evidence($this->slow($browser, 2000), 'filter-'.$status);
            }
        }, finalPauseMs: 1000);

        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
        $this->assertSame(HazardResolution::STATUS_PENDING, $report->resolutions()->sole()->status);
    }

    private function submitVisiblePhoto(Browser $browser, HazardReport $report, User $employee, string $file, string $label): void
    {
        $requestId = $browser->value('input[name="client_request_id"]');
        $this->slow($browser, 1200)->attach('#resolution-gallery', $file)
            ->waitFor('#resolution-photo-preview:not([hidden])')
            ->assertSeeIn('#resolution-photo-preview', basename($file));
        $this->evidence($this->slow($browser, 2000), $label.'-pratinjau');
        $browser->waitForReload(fn (Browser $page) => $page->click('@submit-resolution'))
            ->waitForText('Pengajuan berhasil dikirim.')
            ->assertPathIs(route('hazards.show', $report, absolute: false))
            ->assertSeeIn('@report-resolution-status', 'Menunggu Verifikasi');

        $resolution = $report->resolutions()->where('submitted_by', $employee->id)
            ->where('status', HazardResolution::STATUS_PENDING)->sole();
        $photo = $resolution->photos()->sole();
        $this->assertSame($requestId, $resolution->client_request_id);
        $this->assertSame($employee->department_id, $resolution->department_id);
        $this->assertSame($employee->id, $photo->uploaded_by);
        $this->assertSame(basename($file), $photo->original_name);
        $this->assertSame(File::get($file), Storage::disk('local')->get($photo->path));
        $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);
        $card = '@resolution-'.$resolution->id;
        $browser->assertSeeIn($card, $employee->name)
            ->assertSeeIn($card, $employee->department->name)
            ->assertAttribute($card.' img', 'src', route('hazards.resolution-photos.show', [$report, $photo]));
        $this->evidence($this->slow($browser, 2000), $label.'-terkirim');
    }

    private function openFormUrlFromAddressBar(Browser $browser, string $url): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || config('dusk.headless') || config('dusk.browser') !== 'chrome') {
            $browser->visit($url);

            return;
        }

        $browser->blank();

        $script = <<<'POWERSHELL'
            $ErrorActionPreference = 'Stop'
            Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes
            Add-Type -Namespace SafeTrack -Name ChromeWindow -MemberDefinition @'
            [System.Runtime.InteropServices.DllImport("user32.dll")]
            public static extern bool PostMessage(IntPtr window, uint message, IntPtr key, IntPtr flags);
            '@
            $chrome = Get-Process -Id $env:SAFETRACK_CHROME_PID
            $deadline = [DateTime]::UtcNow.AddSeconds(5)
            while ($chrome.MainWindowHandle -eq [IntPtr]::Zero) {
                if ([DateTime]::UtcNow -ge $deadline) { throw 'Jendela Chrome TC13-06 tidak ditemukan.' }
                Start-Sleep -Milliseconds 100
                $chrome.Refresh()
            }
            $window = [System.Windows.Automation.AutomationElement]::FromHandle($chrome.MainWindowHandle)
            $edit = [System.Windows.Automation.PropertyCondition]::new(
                [System.Windows.Automation.AutomationElement]::ControlTypeProperty,
                [System.Windows.Automation.ControlType]::Edit)
            $field = $window.FindFirst([System.Windows.Automation.TreeScope]::Descendants, $edit)
            if (-not $field) { throw 'Bilah alamat Chrome TC13-06 tidak ditemukan.' }
            $field.SetFocus()
            $value = $field.GetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern)
            $value.SetValue($env:SAFETRACK_TEST_URL)
            Start-Sleep -Milliseconds 1000
            if ($value.Current.Value -ne $env:SAFETRACK_TEST_URL) { throw 'URL di bilah alamat Chrome tidak sesuai.' }
            [SafeTrack.ChromeWindow]::PostMessage($chrome.MainWindowHandle, 0x100, 13, 0x1c0001)
            [SafeTrack.ChromeWindow]::PostMessage($chrome.MainWindowHandle, 0x101, 13, 0xC01C0001L)
            POWERSHELL;
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script], null, [
            'SAFETRACK_CHROME_PID' => (string) $browser->driver->getCapabilities()->getCapability('goog:processID'),
            'SAFETRACK_TEST_URL' => $url,
        ]);
        $process->mustRun();
    }

    private function loginViaForm(Browser $browser, User $employee, int $defaultDelayMs = 700): Browser
    {
        $this->slow($browser, $defaultDelayMs)->visit('/login')
            ->waitFor('input[name="login"]');
        $this->slow($browser, $defaultDelayMs)->type('login', $employee->username);
        $this->slow($browser, $defaultDelayMs)->type('password', self::PASSWORD);
        $this->slow($browser, $defaultDelayMs)->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard');

        return $browser;
    }

    private function openReportFromList(Browser $browser, HazardReport $report): void
    {
        $this->slow($browser, 1200)->clickLink('Laporan Bahaya')
            ->waitForLocation('/laporan-bahaya')
            ->waitFor('@report-detail-'.$report->id);
        $this->slow($browser, 1500)->waitForReload(fn (Browser $page) => $page->clickLink($report->title))
            ->assertPathIs(route('hazards.show', $report, absolute: false))
            ->waitForText($report->title);
    }

    private function openFormFromList(Browser $browser, HazardReport $report): Browser
    {
        $this->openReportFromList($browser, $report);
        $this->slow($browser, 1500)->clickLink('Ajukan Penyelesaian')
            ->waitFor('#resolution-dialog[open]')
            ->assertPathIs(route('hazards.show', $report, absolute: false));

        return $browser;
    }

    private function selectDepartment(Browser $browser, int $departmentId): void
    {
        $this->slow($browser, 1200)->select('department_id', (string) $departmentId)
            ->assertSelected('department_id', (string) $departmentId);
    }

    private function openForm(Browser $browser, User $employee, HazardReport $report): Browser
    {
        $this->loginViaForm($browser, $employee, 1000);
        $this->openFormFromList($browser, $report);
        $this->selectDepartment($browser, $employee->department_id);

        return $browser;
    }

    private function createDepartment(string $code, string $name, bool $isHse): int
    {
        return DB::table('departments')->insertGetId([
            'code' => $code.'-'.Str::upper(Str::random(4)),
            'name' => $name,
            'is_hse' => $isHse,
            'is_active' => true,
        ]);
    }

    private function createIndonesianUser(string $name, string $role, int $departmentId): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => $role,
            'department_id' => $departmentId,
        ]);
    }

    private function createIndonesianReport(User $reporter, string $status, string $title, string $location): HazardReport
    {
        $factory = HazardReport::factory();

        $factory = match ($status) {
            'in_progress' => $factory->inProgress(),
            'closed' => $factory->closed(),
            'pending' => $factory->pending(),
            'archived' => $factory->open()->archived(),
            default => $factory->open(),
        };

        return $factory->create([
            'reporter_id' => $reporter->id,
            'title' => $title,
            'location' => $location,
            'description' => 'Ditemukan potensi bahaya di '.$location.' yang perlu segera ditindaklanjuti.',
            'immediate_action' => 'Memasang garis pembatas sementara dan mengamankan area sekitar.',
        ]);
    }

    private function createFindingPhoto(HazardReport $report, User $uploader, string $extension, string $mime): HazardPhoto
    {
        $file = $this->fixture('temuan.'.$extension);
        $path = 'hazard-reports/'.Str::uuid().'.'.$extension;
        Storage::disk('local')->put($path, File::get($file));
        $this->findingPhotoPaths[] = $path;

        return HazardPhoto::create([
            'hazard_report_id' => $report->id,
            'uploaded_by' => $uploader->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'temuan.'.$extension,
            'mime_type' => $mime,
            'size_bytes' => File::size($file),
        ]);
    }

    private function seedResolutionWithPhoto(
        HazardReport $report,
        User $employee,
        string $status,
        ?User $reviewer = null
    ): HazardResolution {
        $file = $this->fixture('seed-bukti.jpg');
        $path = 'hazard-resolutions/'.Str::uuid().'.jpg';
        Storage::disk('local')->put($path, File::get($file));

        $resolution = $report->resolutions()->create([
            'submitted_by' => $employee->id,
            'department_id' => $employee->department_id,
            'client_request_id' => (string) Str::uuid(),
            'description' => '',
            'status' => $status,
            'submitted_at' => now(),
            'reviewed_by' => $reviewer?->id,
            'reviewed_at' => $reviewer ? now() : null,
        ]);

        $resolution->photos()->create([
            'uploaded_by' => $employee->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'seed-bukti.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => File::size($file),
        ]);

        return $resolution;
    }

    /**
     * Mengirim permintaan GET atau POST langsung dari sesi browser melalui fetch()
     * untuk memverifikasi status HTTP server (mis. 403 atau 404).
     *
     * @param  array<string, string>  $fields
     */
    private function fetchStatus(
        Browser $browser,
        string $method,
        string $url,
        ?string $fileName = null,
        array $fields = []
    ): int {
        $status = $browser->driver->executeAsyncScript(
            <<<'JS'
                const method = arguments[0];
                const url = arguments[1];
                const fileName = arguments[2];
                const fields = arguments[3];
                const jpgBase64 = arguments[4];
                const callback = arguments[arguments.length - 1];

                (async () => {
                    try {
                        const token =
                            document.querySelector('meta[name="csrf-token"]')?.content
                            || document.querySelector('input[name="_token"]')?.value
                            || '';
                        const options = {
                            method,
                            credentials: 'same-origin',
                            headers: { 'Accept': 'text/html' },
                        };

                        if (method !== 'GET') {
                            const formData = new FormData();
                            formData.append('_token', token);
                            Object.entries(fields).forEach(([key, value]) => {
                                formData.append(key, value);
                            });
                            if (fileName) {
                                const binary = atob(jpgBase64);
                                const bytes = new Uint8Array(binary.length);
                                for (let i = 0; i < binary.length; i++) {
                                    bytes[i] = binary.charCodeAt(i);
                                }
                                formData.append('photo', new File([bytes], fileName, { type: 'image/jpeg' }));
                            }
                            options.body = formData;
                        }

                        const response = await fetch(url, options);
                        callback(response.status);
                    } catch (error) {
                        callback(-1);
                    }
                })();
            JS,
            [$method, $url, $fileName, (object) $fields, self::TINY_JPG_BASE64]
        );

        return (int) $status;
    }

    /**
     * Mengirim form multipart HTML secara langsung (melewati validasi JavaScript modal)
     * agar validasi server dan pengalihan sesi dapat diamati di browser.
     */
    private function submitDirectPost(Browser $browser, string $action, string $filePath, ?int $departmentId): void
    {
        $inputId = 'dusk-direct-photo-'.Str::lower(Str::random(6));
        $formId = 'dusk-direct-form-'.Str::lower(Str::random(6));

        $browser->driver->executeScript(
            <<<'JS'
                const formId = arguments[0];
                const inputId = arguments[1];
                const action = arguments[2];
                const departmentId = arguments[3];

                const token =
                    document.querySelector('meta[name="csrf-token"]')?.content
                    || document.querySelector('input[name="_token"]')?.value
                    || '';

                const form = document.createElement('form');
                form.id = formId;
                form.method = 'POST';
                form.action = action;
                form.enctype = 'multipart/form-data';

                const tokenInput = document.createElement('input');
                tokenInput.type = 'hidden';
                tokenInput.name = '_token';
                tokenInput.value = token;
                form.appendChild(tokenInput);

                const department = document.createElement('input');
                department.type = 'hidden';
                department.name = 'department_id';
                department.value = departmentId ?? '';
                form.appendChild(department);

                const fileInput = document.createElement('input');
                fileInput.id = inputId;
                fileInput.type = 'file';
                fileInput.name = 'photo';
                form.appendChild(fileInput);

                document.body.appendChild(form);
            JS,
            [$formId, $inputId, $action, $departmentId]
        );

        $browser->attach('#'.$inputId, $filePath);
        $browser->waitForReload(fn (Browser $page) => $page->driver->executeScript(
            'document.getElementById(arguments[0]).submit();', [$formId]
        ));
    }

    private function fixturePath(string $name): string
    {
        $directory = storage_path('app/dusk-fixtures');
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.Str::uuid().'-'.$name;
        $this->fixtures[] = $path;

        return $path;
    }

    private function fixture(string $name): string
    {
        $path = $this->fixturePath($name);
        $image = imagecreatetruecolor(360, 200);
        $background = imagecolorallocate($image, 226, 232, 240);
        $ink = imagecolorallocate($image, 15, 42, 74);
        imagefill($image, 0, 0, $background);
        imagestring($image, 5, 20, 64, 'SAFETRACK - FOTO UJI', $ink);
        imagestring($image, 5, 20, 104, strtoupper($name), $ink);
        if (str_ends_with($name, '.png')) {
            imagepng($image, $path);
        } else {
            imagejpeg($image, $path);
        }
        imagedestroy($image);

        return $path;
    }

    private function oversizedPhoto(string $extension): string
    {
        $path = $this->fixturePath('lebih-5mb.'.$extension);
        $image = imagecreatetruecolor(2400, 2400);
        for ($y = 0; $y < 2400; $y++) {
            for ($x = 0; $x < 2400; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        if ($extension === 'jpg') {
            imagejpeg($image, $path, 100);
        } else {
            imagepng($image, $path, 0);
        }
        imagedestroy($image);

        return $path;
    }

    private function assertNothingSaved(): void
    {
        $this->assertDatabaseCount('penyelesaian', 0);
        $this->assertDatabaseCount('resolution_photos', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame($this->initialStoredFiles, Storage::disk('local')->files('hazard-resolutions'));
    }
}
