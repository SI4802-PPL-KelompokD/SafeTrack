<?php

namespace Tests\Browser;

use App\Models\HazardCategory;
use App\Models\HazardPhoto;
use App\Models\HazardReport;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DuskTestCase;

class Pbi11HazardReportBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const PASSWORD = 'DemoOnly!2026';

    private const JUDUL = 'Kabel terkelupas di area produksi';

    private const LOKASI = 'Gedung A lantai 1';

    private const DESKRIPSI = 'Kabel mesin press terkelupas dekat jalur pejalan kaki';

    private const TINDAKAN = 'Memasang garis pembatas';

    /** Gambar JPEG kecil yang valid, disimpan sebagai rak-rusak.jpg. */
    private const JPG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7Pj4+JS5ESUM8SDc9Pjv/2wBDAQoLCw4NDhwQEBw7KCIoOzs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozv/wAARCAAIAAgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fbn/9oADAMBAAIRAxEAPwDJooorxD7o/9k=';

    private string $photoPath;

    private string $pdfPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DemoSeeder::class);

        $directory = storage_path('app/dusk-fixtures');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $this->photoPath = $directory.DIRECTORY_SEPARATOR.'rak-rusak.jpg';
        file_put_contents($this->photoPath, base64_decode(self::JPG_BASE64));

        $this->pdfPath = $directory.DIRECTORY_SEPARATOR.'dokumen.pdf';
        file_put_contents(
            $this->pdfPath,
            "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n"
        );
    }

    /* ----------------------------------------------------------------- */
    /* Helper                                                            */
    /* ----------------------------------------------------------------- */

    /** Jeda slow motion antar langkah. */
    private function slow(Browser $browser): Browser
    {
        return $browser->pause((int) env('DUSK_SLOWMO', 700));
    }

    private function employee(): User
    {
        return User::where('username', 'karyawan')->firstOrFail();
    }

    private function loginAs(Browser $browser, string $username): void
    {
        $browser->visit('/login');

        $this->slow($browser)->type('login', $username);
        $this->slow($browser)->type('password', self::PASSWORD);
        $this->slow($browser)
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard');
    }

    private function login(Browser $browser): void
    {
        $this->loginAs($browser, 'karyawan');
    }

    private function logout(Browser $browser): void
    {
        $browser->script(
            "const token = document.querySelector('meta[name=\"csrf-token\"]')?.content;"
            ."const form = document.createElement('form');"
            ."form.method = 'POST';"
            ."form.action = '/logout';"
            ."const input = document.createElement('input');"
            ."input.type = 'hidden';"
            ."input.name = '_token';"
            ."input.value = token || '';"
            ."form.appendChild(input);"
            ."document.body.appendChild(form);"
            ."form.submit();"
        );

        $this->slow($browser)->waitForLocation('/login');
    }

    /** Membuka form lewat tombol "+ Buat Laporan" di menu Laporan Bahaya. */
    private function openForm(Browser $browser): void
    {
        $this->login($browser);

        $browser->visit('/laporan-bahaya')
            ->waitFor('a[href$="/laporan-bahaya/create"]');

        $this->slow($browser)->click('a[href$="/laporan-bahaya/create"]')
            ->waitForLocation('/laporan-bahaya/create')
            ->waitForText('Buat laporan bahaya');
    }

    /** Mengisi semua isian dengan data valid TC-02. */
    private function fillValid(Browser $browser, bool $withPhoto = true): void
    {
        $category = HazardCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->firstOrFail();

        $this->slow($browser)->type('#title', self::JUDUL);
        $this->slow($browser)->select('#category_id', (string) $category->id);
        $this->slow($browser)->select('#risk_level', 'medium');
        $this->slow($browser)->type('#location', self::LOKASI);
        $this->slow($browser)->type('#description', self::DESKRIPSI);
        $this->slow($browser)->type('#immediate_action', self::TINDAKAN);

        if ($withPhoto) {
            $this->slow($browser)->attach('input[name="photos[]"]', $this->photoPath);
        }
    }

    private function submit(Browser $browser): Browser
    {
        return $this->slow($browser)->click('#hazardSubmit');
    }

    private function submitAndWaitSuccess(Browser $browser): void
    {
        $this->submit($browser)
            ->waitForText('Laporan terkirim dan menunggu verifikasi HSE.');
    }

    /**
     * Mematikan validasi bawaan browser agar data dikirim ke server
     * dan validasi backend dapat diuji.
     */
    private function disableBrowserValidation(Browser $browser): void
    {
        $browser->script(
            "document.getElementById('hazardForm').noValidate = true;"
        );
    }

    /** Mengosongkan satu isian berdasarkan ID elemen. */
    private function clearField(Browser $browser, string $field): void
    {
        $browser->script(
            "document.getElementById('{$field}').value = '';"
        );

        $this->slow($browser);
    }

    /** Memilih nilai yang tidak valid pada sebuah dropdown. */
    private function selectInvalidOption(
        Browser $browser,
        string $field,
        string $value
    ): void {
        $browser->script(
            "const select = document.getElementById('{$field}');"
            ."const option = document.createElement('option');"
            ."option.value = '{$value}';"
            ."option.text = '{$value}';"
            ."select.appendChild(option);"
            ."select.value = '{$value}';"
        );

        $this->slow($browser);
    }

    /* ----------------------------------------------------------------- */
    /* Skenario normal                                                   */
    /* ----------------------------------------------------------------- */

    /** TC-01: Karyawan membuka form laporan bahaya. */
    public function test_tc01_karyawan_membuka_form_laporan_bahaya(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);

            $browser->assertPathIs('/laporan-bahaya/create')
                ->assertPresent('#hazardForm')
                ->assertPresent('#title')
                ->assertPresent('#category_id')
                ->assertPresent('#risk_level')
                ->assertPresent('#work_area_id')
                ->assertPresent('#location')
                ->assertPresent('#description')
                ->assertPresent('#immediate_action')
                ->assertPresent('input[name="photos[]"]')
                ->assertPresent('#hazardSubmit')
                ->assertSee('Kirim laporan');

            $categories = HazardCategory::query()
                ->where('is_active', true)
                ->count();

            $this->assertGreaterThan(0, $categories);

            $browser->assertScript(
                "document.querySelectorAll('#category_id option[value]:not([value=\"\"])').length",
                $categories
            );

            $browser->assertScript(
                "['low', 'medium', 'high'].every(value => "
                ."Array.from(document.getElementById('risk_level').options)"
                .".some(option => option.value === value))",
                true
            );

            $this->evidence($this->slow($browser));
        });
    }

    /** TC-02: Karyawan mengirim laporan valid dengan foto bukti. */
    public function test_tc02_karyawan_mengirim_laporan_valid_dengan_foto_bukti(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);

            $this->evidence($browser, 'terisi');

            $this->submitAndWaitSuccess($browser);

            $browser->assertPathIs('/laporan-bahaya/'.HazardReport::firstOrFail()->id)
                ->assertSee('Laporan terkirim dan menunggu verifikasi HSE.')
                ->assertSee('Menunggu Verifikasi');

            $this->evidence($this->slow($browser), 'berhasil');
        });

        $this->assertSame(1, HazardReport::count());

        $report = HazardReport::firstOrFail();

        $this->assertSame('pending_verification', $report->status);
        $this->assertSame($this->employee()->id, $report->reporter_id);
        $this->assertSame(self::JUDUL, $report->title);

        $photo = HazardPhoto::where('hazard_report_id', $report->id)
            ->firstOrFail();

        $this->assertSame('rak-rusak.jpg', $photo->original_name);
        $this->assertTrue(Storage::disk('local')->exists($photo->path));
    }

    /** TC-03: Waktu laporan memakai waktu server dan departemen dari akun. */
    public function test_tc03_waktu_laporan_memakai_waktu_server_dan_departemen_akun(): void
    {
        $start = now()->subSecond();

        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);

            // Client mencoba mengirim waktu laporan sendiri.
            $browser->script(
                "const form = document.getElementById('hazardForm');"
                ."const input = document.createElement('input');"
                ."input.type = 'hidden';"
                ."input.name = 'reported_at';"
                ."input.value = '2020-01-01 00:00:00';"
                ."form.appendChild(input);"
            );

            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser));
        });

        $report = HazardReport::firstOrFail();

        $this->assertNotSame('2020-01-01', $report->reported_at->toDateString());

        $this->assertGreaterThanOrEqual(
            $start->timestamp,
            $report->reported_at->timestamp
        );

        $this->assertLessThanOrEqual(
            now()->addSecond()->timestamp,
            $report->reported_at->timestamp
        );

        $this->assertSame(
            $this->employee()->department_id,
            $report->reporter_department_id
        );
    }

    /** TC-04: Notifikasi laporan baru muncul pada halaman notifikasi Admin. */
    public function test_tc04_notifikasi_laporan_baru_muncul_di_halaman_admin(): void
    {
        $this->browse(function (Browser $browser): void {
            // Karyawan mengirim laporan terlebih dahulu.
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser), 'laporan-karyawan');

            // Logout dari akun karyawan, kemudian login sebagai admin.
            $this->logout($browser);
            $this->loginAs($browser, 'admin');

            $browser->visit('/notifikasi')
                ->waitForText('Laporan bahaya menunggu verifikasi')
                ->assertSee('Laporan bahaya menunggu verifikasi');

            $this->evidence($this->slow($browser), 'notifikasi-admin');
        });
    }

    /** TC-05: Penambahan laporan tercatat di audit log. */
    public function test_tc05_penambahan_laporan_tercatat_di_audit_log(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser));
        });

        $report = HazardReport::firstOrFail();

        $this->assertSame(1, DB::table('audit_logs')->where([
            'actor_id' => $this->employee()->id,
            'action' => 'hazard.create',
            'entity_type' => 'hazard_report',
            'entity_id' => $report->id,
        ])->count());
    }

    /** TC-06: Pengiriman ulang dengan client_request_id sama tidak membuat data ganda. */
    public function test_tc06_pengiriman_ulang_tidak_membuat_data_ganda(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->submitAndWaitSuccess($browser);

            $this->evidence($browser, 'kiriman-pertama');

            $report = HazardReport::firstOrFail();
            $uuid = $report->client_request_id;

            // Kirim ulang laporan menggunakan client_request_id yang sama.
            $browser->visit('/laporan-bahaya/create')
                ->waitForText('Buat laporan bahaya');

            $this->fillValid($browser);

            $browser->script(
                "const input = document.querySelector('[name=\"client_request_id\"]');"
                ."input.value = '{$uuid}';"
            );

            $this->submit($browser)
                ->waitForText('Laporan ini sudah terkirim sebelumnya.');

            $browser->assertSee('Laporan ini sudah terkirim sebelumnya.')
                ->assertPathIs('/laporan-bahaya/'.$report->id);

            $this->evidence($this->slow($browser), 'kiriman-ulang');
        });

        $this->assertSame(1, HazardReport::count());
        $this->assertSame(1, HazardPhoto::count());
    }

    /* ----------------------------------------------------------------- */
    /* Skenario exception                                                */
    /* ----------------------------------------------------------------- */

    /** TC-07: Judul kosong. */
    public function test_tc07_judul_kosong(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->disableBrowserValidation($browser);
            $this->clearField($browser, 'title');

            $this->submit($browser)
                ->waitForText('Judul laporan wajib diisi.');

            $browser->assertPathIs('/laporan-bahaya/create');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-08: Lokasi, deskripsi, dan kategori kosong. */
    public function test_tc08_lokasi_deskripsi_dan_kategori_kosong(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->disableBrowserValidation($browser);

            $this->clearField($browser, 'location');
            $this->clearField($browser, 'description');
            $this->clearField($browser, 'category_id');

            $this->submit($browser)
                ->waitForText('Lokasi wajib diisi.');

            $browser->assertSee('Deskripsi temuan wajib diisi.')
                ->assertSee('Kategori wajib dipilih.')
                ->assertPathIs('/laporan-bahaya/create');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-09: Tingkat risiko kosong. */
    public function test_tc09_tingkat_risiko_kosong(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->disableBrowserValidation($browser);
            $this->clearField($browser, 'risk_level');

            $this->submit($browser)
                ->waitForText('Tingkat risiko wajib dipilih.');

            $browser->assertPathIs('/laporan-bahaya/create');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-10: Deskripsi kurang dari 10 karakter. */
    public function test_tc10_deskripsi_kurang_dari_10_karakter(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser);
            $this->disableBrowserValidation($browser);
            $this->clearField($browser, 'description');

            $this->slow($browser)->type('#description', 'Rusak');

            $this->submit($browser)
                ->waitForText('Deskripsi temuan minimal 10 karakter.');

            $browser->assertPathIs('/laporan-bahaya/create');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-11: Kategori atau tingkat risiko tidak valid. */
    #[TestWith(['category_id', '99999', 'Kategori tidak valid.'])]
    #[TestWith(['risk_level', 'critical', 'Tingkat risiko tidak valid.'])]
    public function test_tc11_kategori_atau_tingkat_risiko_tidak_valid(
        string $field,
        string $value,
        string $message
    ): void {
        $this->browse(function (Browser $browser) use ($field, $value, $message): void {
            $this->openForm($browser);
            $this->fillValid($browser);

            $this->selectInvalidOption($browser, $field, $value);

            $this->submit($browser)->waitForText($message);

            $browser->assertPathIs('/laporan-bahaya/create');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-12: Laporan tanpa foto bukti. */
    public function test_tc12_laporan_tanpa_foto_bukti(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser, withPhoto: false);
            $this->disableBrowserValidation($browser);

            $this->submit($browser)
                ->waitForText('Minimal satu foto temuan wajib diunggah.');

            $browser->assertPathIs('/laporan-bahaya/create');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-13: File foto bukti bukan gambar (dokumen.pdf). */
    public function test_tc13_file_foto_bukti_bukan_gambar(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValid($browser, withPhoto: false);

            $this->slow($browser)->attach(
                'input[name="photos[]"]',
                $this->pdfPath
            );

            $this->submit($browser)
                ->waitForText('Foto harus berformat JPG atau PNG.');

            $browser->assertPathIs('/laporan-bahaya/create')
                ->assertPresent('input[name="photos[]"]');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }

    /** TC-14: Pengguna belum login membuka form dan mencoba mengirim data. */
    public function test_tc14_pengguna_belum_login(): void
    {
        $this->browse(function (Browser $browser): void {
            // Membuka form tanpa login harus diarahkan ke halaman login.
            $this->slow($browser)
                ->visit('/laporan-bahaya/create')
                ->waitForLocation('/login');

            $browser->assertPathIs('/login')
                ->assertGuest();

            $this->evidence($browser, 'buka-form');

            // Mengirim data laporan tanpa login juga harus diarahkan ke login.
            $browser->script(
                "const form = document.createElement('form');"
                ."form.method = 'POST';"
                ."form.action = '/laporan-bahaya';"
                ."const token = document.querySelector('input[name=\"_token\"]')?.value || '';"
                ."const fields = ["
                ."['_token', token],"
                ."['client_request_id', '00000000-0000-4000-8000-000000000001'],"
                ."['title', 'Kabel terkelupas di area produksi']"
                ."];"
                ."fields.forEach(([name, value]) => {"
                ."const input = document.createElement('input');"
                ."input.type = 'hidden';"
                ."input.name = name;"
                ."input.value = value;"
                ."form.appendChild(input);"
                ."});"
                ."document.body.appendChild(form);"
                ."form.submit();"
            );

            $this->slow($browser)
                ->waitForLocation('/login');

            $browser->assertPathIs('/login')
                ->assertGuest();

            $this->evidence($this->slow($browser), 'kirim-data');
        });

        $this->assertSame(0, HazardReport::count());
        $this->assertSame(0, HazardPhoto::count());
    }
}
