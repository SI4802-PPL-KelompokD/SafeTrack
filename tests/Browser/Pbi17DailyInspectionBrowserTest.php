<?php

namespace Tests\Browser;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\InspectionQuestion;
use App\Models\User;
use App\Models\WorkArea;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DuskTestCase;

class Pbi17DailyInspectionBrowserTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const PASSWORD = 'DemoOnly!2026';

    private const DESKRIPSI = 'Ditemukan kondisi tidak aman pada area kerja.';

    private const JPG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7Pj4+JS5ESUM8SDc9Pjv/2wBDAQoLCw4NDhwQEBw7KCIoOzs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozv/wAARCAAIAAgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDJooorxD7o/9k=';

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

        $this->photoPath = $directory.DIRECTORY_SEPARATOR.'bukti-inspeksi.jpg';
        file_put_contents($this->photoPath, base64_decode(self::JPG_BASE64));

        $this->pdfPath = $directory.DIRECTORY_SEPARATOR.'bukti-inspeksi.pdf';
        file_put_contents(
            $this->pdfPath,
            "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n"
        );
    }

    /* ----------------------------------------------------------------- */
    /* Helper                                                            */
    /* ----------------------------------------------------------------- */

    private function slow(Browser $browser): Browser
    {
        return $browser->pause((int) env('DUSK_SLOWMO', 700));
    }

    private function employee(): User
    {
        return User::where('username', 'karyawan')->firstOrFail();
    }

    private function area(): WorkArea
    {
        return WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();
    }

    private function department(): Department
    {
        return Department::where('code', 'HSE')->firstOrFail();
    }

    private function login(Browser $browser): void
    {
        $browser->visit('/login');

        $this->slow($browser)->type('login', 'karyawan');
        $this->slow($browser)->type('password', self::PASSWORD);

        $this->slow($browser)
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard');
    }

    /**
     * Membuka menu Inspeksi Harian lalu klik tombol + Buat inspeksi.
     */
    private function openForm(Browser $browser): void
    {
        $this->login($browser);

        $browser->visit(route('daily-inspections.index'))
            ->waitForText('Inspeksi Harian');

        $this->slow($browser)
            ->press('+ Buat inspeksi')
            ->waitFor('#inspWorkArea')
            ->waitFor('#inspShift')
            ->waitFor('#inspDepartment');
    }

    /**
     * Mengisi data awal inspeksi.
     */
    private function fillInitialData(Browser $browser): void
    {
        $this->slow($browser)
            ->select('#inspWorkArea', (string) $this->area()->id);

        $this->slow($browser)
            ->select('#inspShift', (string) \App\Models\Shift::where('code', 'PAGI')->firstOrFail()->id);

        $this->slow($browser)
            ->select('#inspDepartment', (string) $this->department()->id);

        $this->slow($browser)
            ->press('Lanjut ke checklist')
            ->waitFor('input[name="answers[0][answer]"]');
    }

    /**
     * Mengisi jawaban semua pertanyaan dengan Ya.
     */
    private function answerAllYes(Browser $browser): void
    {
        $browser->script(<<<'JS'
            document.querySelectorAll('input[name^="answers["][name$="[answer]"]').forEach((input) => {
                if (input.type === 'radio' && input.value === 'yes') {
                    input.checked = true;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                } else if (input.tagName === 'SELECT') {
                    input.value = 'yes';
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        JS);

        $this->slow($browser);
    }

    /**
     * Mengubah jawaban pertama menjadi Tidak dan mengisi deskripsi.
     */
    private function answerFirstNo(Browser $browser): void
    {
        $browser->script(<<<'JS'
            const answer = document.querySelector('[name="answers[0][answer]"][value="no"]');

            if (answer) {
                answer.checked = true;
                answer.dispatchEvent(new Event('change', { bubbles: true }));
            }

            const description = document.querySelector('[name="answers[0][description]"]');

            if (description) {
                description.value = 'Ditemukan kondisi tidak aman pada area kerja.';
                description.dispatchEvent(new Event('input', { bubbles: true }));
                description.dispatchEvent(new Event('change', { bubbles: true }));
            }
        JS);

        $this->slow($browser);
    }

    /**
     * Melanjutkan ke halaman konfirmasi dan mengirim inspeksi.
     */
    private function continueToConfirmation(Browser $browser): void
    {
        $this->slow($browser)
            ->press('Lanjut ke konfirmasi')
            ->waitForText('Konfirmasi');
    }

    private function submit(Browser $browser): Browser
    {
        return $this->slow($browser)->press('Kirim inspeksi');
    }

    private function submitAndWaitSuccess(Browser $browser): void
    {
        $this->submit($browser)
            ->waitForText('Inspeksi harian berhasil disimpan.');
    }

    /**
     * Mengisi form sampai checklist dan menjawab semua pertanyaan Ya.
     */
    private function fillValidInspection(Browser $browser): void
    {
        $this->fillInitialData($browser);
        $this->answerAllYes($browser);
        $this->continueToConfirmation($browser);
    }

    /**
     * Mematikan validasi bawaan browser agar validasi server yang diuji.
     */
    private function disableBrowserValidation(Browser $browser): void
    {
        $browser->script(<<<'JS'
            const form = document.querySelector('form input[name="client_request_id"]')?.closest('form');

            if (form) {
                form.noValidate = true;
            }
        JS);
    }

    /**
     * Mengirim form langsung melalui JavaScript.
     * Tidak menjalankan validasi HTML maupun event submit frontend.
     */
    private function submitDirectly(Browser $browser): void
    {
        $browser->script(<<<'JS'
            const form = document.querySelector('form input[name="client_request_id"]')?.closest('form');

            if (!form) {
                throw new Error('Form inspeksi tidak ditemukan.');
            }

            form.noValidate = true;
            form.submit();
        JS);
    }

    private function clearField(Browser $browser, string $field): void
    {
        $browser->script(
            "const input = document.querySelector('#inspectionForm [name=\"{$field}\"]');"
            ."if (input) { input.value = ''; input.dispatchEvent(new Event('change', { bubbles: true })); }"
        );

        $this->slow($browser);
    }

    private function selectUnregisteredOption(Browser $browser, string $field): void
    {
        $browser->script(
            "const s = document.querySelector('#inspectionForm select[name=\"{$field}\"]');"
            ."const o = document.createElement('option');"
            ."o.value = '99999'; o.text = 'ID 99999 (tidak terdaftar)';"
            ."s.appendChild(o); s.value = '99999';"
            ."s.dispatchEvent(new Event('change', { bubbles: true }));"
        );

        $this->slow($browser);
    }

    /**
     * Menghitung pertanyaan aktif untuk area PIT/Front Loading.
     */
    private function questionCount(): int
    {
        return InspectionQuestion::whereBelongsTo($this->area())
            ->activeOrdered()
            ->count();
    }

    /* ----------------------------------------------------------------- */
    /* TC-01 sampai TC-07: Skenario normal                               */
    /* ----------------------------------------------------------------- */

    /**
     * TC-01: Karyawan dapat membuka form inspeksi harian.
     */
    public function test_tc01_karyawan_membuka_form_inspeksi_harian(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);

            $browser->assertPresent('#inspWorkArea')
                ->assertPresent('#inspShift')
                ->assertPresent('#inspDepartment')
                ->assertPresent('input[name="inspection_date"]')
                ->assertPresent('input[name="client_request_id"]')
                ->assertSee('Lanjut ke checklist');

            $areas = WorkArea::where('is_active', true)->count();
            $shifts = \App\Models\Shift::where('is_active', true)->count();
            $departments = Department::where('is_active', true)->count();

            $browser->assertScript(
                "document.querySelectorAll('#inspWorkArea option[value]:not([value=\"\"])').length",
                $areas
            );

            $browser->assertScript(
                "document.querySelectorAll('#inspShift option[value]:not([value=\"\"])').length",
                $shifts
            );

            $browser->assertScript(
                "document.querySelectorAll('#inspDepartment option[value]:not([value=\"\"])').length",
                $departments
            );

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-02: Pertanyaan yang ditampilkan sesuai dengan area kerja.
     */
    public function test_tc02_pertanyaan_sesuai_area_kerja(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillInitialData($browser);

            $questions = InspectionQuestion::whereBelongsTo($this->area())
                ->activeOrdered()
                ->get();

            foreach ($questions as $question) {
                $browser->assertSee($question->question);
            }

            $browser->assertScript(
                "document.querySelectorAll('input[name$=\"[question_id]\"]').length",
                $questions->count()
            );

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-03: Semua jawaban Ya berhasil disimpan.
     */
    public function test_tc03_semua_jawaban_ya_berhasil_disimpan(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValidInspection($browser);

            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(1, DailyInspection::count());

        $inspection = DailyInspection::firstOrFail();

        $this->assertSame('submitted', $inspection->status);
        $this->assertSame($this->employee()->id, $inspection->inspector_id);
        $this->assertSame($this->area()->id, $inspection->work_area_id);
        $this->assertSame($this->department()->id, $inspection->department_id);
        $this->assertSame($this->questionCount(), $inspection->answers()->count());
    }

    /**
     * TC-04: Jawaban Tidak dengan deskripsi dan foto tercatat sebagai detail.
     */
    public function test_tc04_jawaban_tidak_dengan_deskripsi_dan_foto_disimpan(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillInitialData($browser);

            $this->answerAllYes($browser);
            $this->answerFirstNo($browser);

            $this->slow($browser)->attach(
                'input[name="answers[0][photo]"]',
                $this->photoPath
            );

            $this->continueToConfirmation($browser);
            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser));
        });

        $this->assertDatabaseHas('detail_daily_inspection', [
            'description' => self::DESKRIPSI,
            'status' => 'open',
        ]);

        $this->assertDatabaseCount('inspection_photos', 1);

        $photo = DB::table('inspection_photos')->first();

        $this->assertNotNull($photo);
        $this->assertSame('local', $photo->disk);
        // Server Dusk menyimpan ke disk local asli, jadi dicek di disk asli lalu dibersihkan.
        $this->assertTrue(Storage::disk('local')->exists($photo->path));
        Storage::disk('local')->delete($photo->path);
    }

    /**
     * TC-05: Inspeksi baru tercatat di audit_logs dengan action tambah.
     */
    public function test_tc05_inspeksi_tercatat_di_audit_log(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillValidInspection($browser);
            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser));
        });

        $inspection = DailyInspection::firstOrFail();

        $this->assertSame(1, DB::table('audit_logs')->where([
            'actor_id' => $this->employee()->id,
            'action' => 'tambah',
            'entity_type' => 'daily_inspection',
            'entity_id' => $inspection->id,
        ])->count());
    }

    /**
     * TC-06: Notifikasi temuan dikirim ke PIC setelah admin mereview inspeksi.
     */
    public function test_tc06_notifikasi_temuan_terkirim_ke_pic_setelah_review(): void
    {
        $hse = User::where('username', 'hse')->firstOrFail();
        $admin = User::where('username', 'admin')->firstOrFail();

        $this->assertSame($this->department()->id, $hse->department_id);

        $notificationQuery = DB::table('notifications')
            ->where('notifiable_type', $hse->getMorphClass())
            ->where('notifiable_id', $hse->id)
            ->whereJsonContains('data->title', 'Tindak lanjut temuan inspeksi')
            ->whereJsonContains(
                'data->message',
                'Temuan inspeksi perlu ditindaklanjuti: Jalur evakuasi tertutup palet'
            );

        $this->browse(function (Browser $browser) use (
            $admin,
            $hse,
            $notificationQuery
        ): void {
            // Karyawan membuat inspeksi dengan satu jawaban Tidak.
            $this->openForm($browser);
            $this->fillInitialData($browser);
            $this->answerAllYes($browser);
            $this->answerFirstNo($browser);

            $browser->script(<<<'JS'
                const description = document.querySelector('[name="answers[0][description]"]');

                if (description) {
                    description.value = 'Jalur evakuasi tertutup palet';
                    description.dispatchEvent(new Event('input', { bubbles: true }));
                    description.dispatchEvent(new Event('change', { bubbles: true }));
                }
            JS);

            $this->slow($browser)->attach(
                'input[name="answers[0][photo]"]',
                $this->photoPath
            );

            $this->continueToConfirmation($browser);
            $this->submitAndWaitSuccess($browser);

            $inspection = DailyInspection::latest('id')->firstOrFail();

            // Pastikan notifikasi belum dikirim sebelum review.
            $this->assertFalse((clone $notificationQuery)->exists());

            // Logout dari akun karyawan.
            $browser->script(<<<'JS'
                const token =
                    document.querySelector('meta[name="csrf-token"]')?.content ||
                    document.querySelector('input[name="_token"]')?.value ||
                    '';

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '/logout';

                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = '_token';
                input.value = token;

                form.appendChild(input);
                document.body.appendChild(form);
                form.submit();
            JS);

            $this->slow($browser)->waitForLocation('/login');

            // Login sebagai admin.
            $browser->visit('/login');
            $this->slow($browser)->type('login', 'admin');
            $this->slow($browser)->type('password', self::PASSWORD);
            $this->slow($browser)
                ->click('#btnSubmitLogin')
                ->waitForLocation('/dashboard');

            // Admin membuka detail inspeksi dan melakukan review.
            $browser->visit(route('daily-inspections.show', $inspection))
                ->waitFor('#open-review');

            $this->slow($browser)->click('#open-review');
            $this->slow($browser)->select(
                '#review-department',
                (string) $this->department()->id
            );
            $this->slow($browser)->type(
                '#review-notes',
                'Segera bersihkan jalur evakuasi'
            );
            $this->slow($browser)->click('#review-submit')
                ->waitForText('Review inspeksi berhasil disimpan');

            // Logout dari akun admin.
            $browser->script(<<<'JS'
                const token =
                    document.querySelector('meta[name="csrf-token"]')?.content ||
                    document.querySelector('input[name="_token"]')?.value ||
                    '';

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '/logout';

                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = '_token';
                input.value = token;

                form.appendChild(input);
                document.body.appendChild(form);
                form.submit();
            JS);

            $this->slow($browser)->waitForLocation('/login');

            // Login sebagai karyawan departemen HSE.
            $browser->visit('/login');
            $this->slow($browser)->type('login', 'hse');
            $this->slow($browser)->type('password', self::PASSWORD);
            $this->slow($browser)
                ->click('#btnSubmitLogin')
                ->waitForLocation('/dashboard');

            // Notifikasi temuan sudah diterima oleh HSE setelah review.
            $browser->visit('/notifikasi')
                ->waitForText('Tindak lanjut temuan inspeksi')
                ->assertSee('Tindak lanjut temuan inspeksi')
                ->assertSee(
                    'Temuan inspeksi perlu ditindaklanjuti: Jalur evakuasi tertutup palet'
                );

            $this->evidence($this->slow($browser));
        });

        // Pastikan notifikasi benar-benar tersimpan di database.
        $this->assertTrue($notificationQuery->exists());
    }

    /**
     * TC-07: Pengiriman ulang dengan client_request_id sama tidak membuat data ganda.
     */
    public function test_tc07_pengiriman_dua_kali_dengan_client_request_id_sama(): void
    {
        $uuid = (string) Str::uuid();

        $this->browse(function (Browser $browser) use ($uuid): void {
            $this->openForm($browser);
            $this->fillValidInspection($browser);

            $browser->script(
                "document.querySelector('input[name=\"client_request_id\"]').value = '{$uuid}';"
            );

            $this->submitAndWaitSuccess($browser);

            // Kirim ulang dengan UUID yang sama.
            $browser->visit(route('daily-inspections.index'))
                ->waitForText('Inspeksi Harian');

            $this->slow($browser)
                ->press('+ Buat inspeksi')
                ->waitFor('#inspWorkArea');

            $this->fillValidInspection($browser);

            $browser->script(
                "document.querySelector('input[name=\"client_request_id\"]').value = '{$uuid}';"
            );

            $this->submitAndWaitSuccess($browser);

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(1, DailyInspection::count());
    }

    /* ----------------------------------------------------------------- */
    /* TC-08 sampai TC-10: Field wajib                                   */
    /* ----------------------------------------------------------------- */

    /**
     * TC-08, TC-09, TC-10: Area, shift, dan departemen PIC wajib dipilih.
     */
    #[TestWith(['work_area_id', 'Area kerja wajib dipilih.'])]
    #[TestWith(['shift_id', 'Shift wajib dipilih.'])]
    #[TestWith(['pic_department_id', 'Departemen PIC wajib dipilih.'])]
    public function test_tc08_sampai_tc10_field_wajib_kosong(
        string $field,
        string $message
    ): void {
        $this->browse(function (Browser $browser) use ($field, $message): void {
            $this->openForm($browser);

            // Isi dropdown lain terlebih dahulu.
            $this->slow($browser)
                ->select('#inspWorkArea', (string) $this->area()->id);

            $this->slow($browser)
                ->select('#inspShift', (string) \App\Models\Shift::where('code', 'PAGI')->firstOrFail()->id);

            $this->slow($browser)
                ->select('#inspDepartment', (string) $this->department()->id);

            $this->clearField($browser, $field);
            $this->disableBrowserValidation($browser);
            $this->submitDirectly($browser);

            $browser->waitForText($message);

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, DailyInspection::count());
    }

    /* ----------------------------------------------------------------- */
    /* TC-11 sampai TC-14: Validasi server                               */
    /* ----------------------------------------------------------------- */

    /**
     * TC-11: Ada pertanyaan yang belum dijawab.
     */
    public function test_tc11_ada_pertanyaan_yang_belum_dijawab(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillInitialData($browser);
            $this->answerAllYes($browser);

            // Hapus seluruh input pertanyaan terakhir dari form.
            $lastIndex = $this->questionCount() - 1;

            $browser->script(
                "document.querySelectorAll('[name^=\"answers[{$lastIndex}]\"]').forEach(el => el.remove());"
            );

            $this->disableBrowserValidation($browser);
            $this->submitDirectly($browser);

            $browser->waitForText(
                'Daftar pertanyaan tidak sesuai dengan area kerja yang dipilih.'
            );

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, DailyInspection::count());
    }

    /**
     * TC-12: Jawaban Tidak tanpa deskripsi dan foto ditolak.
     */
    public function test_tc12_jawaban_tidak_tanpa_deskripsi_dan_foto_ditolak(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillInitialData($browser);
            $this->answerAllYes($browser);

            $browser->script(<<<'JS'
                const answer = document.querySelector('[name="answers[0][answer]"][value="no"]');

                if (answer) {
                    answer.checked = true;
                    answer.dispatchEvent(new Event('change', { bubbles: true }));
                }

                const description = document.querySelector('[name="answers[0][description]"]');
                const photo = document.querySelector('[name="answers[0][photo]"]');

                if (description) description.value = '';
                if (photo) photo.value = '';
            JS);

            $this->disableBrowserValidation($browser);
            $this->submitDirectly($browser);

            // Form hanya menampilkan pesan error jawaban yang pertama (deskripsi).
            $browser->waitForText(
                'Deskripsi kondisi wajib diisi untuk jawaban Tidak.'
            );

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, DailyInspection::count());
    }

    /**
     * TC-13: File PDF ditolak sebagai foto inspeksi.
     */
    public function test_tc13_file_pdf_ditolak_sebagai_foto(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillInitialData($browser);
            $this->answerAllYes($browser);
            $this->answerFirstNo($browser);

            $this->slow($browser)->attach(
                'input[name="answers[0][photo]"]',
                $this->pdfPath
            );

            $this->disableBrowserValidation($browser);
            $this->submitDirectly($browser);

            $browser->waitForText('Foto kondisi harus berupa gambar.');

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, DailyInspection::count());
        $this->assertSame(0, DB::table('inspection_photos')->count());
    }

    /**
     * TC-14: Tanggal inspeksi besok ditolak.
     */
    public function test_tc14_tanggal_inspeksi_besok_ditolak(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->openForm($browser);
            $this->fillInitialData($browser);
            $this->answerAllYes($browser);

            $browser->script(
                "document.querySelector('[name=\"inspection_date\"]').value = '".now()->addDay()->toDateString()."';"
            );

            $this->disableBrowserValidation($browser);
            $this->submitDirectly($browser);

            $browser->waitForText(
                'Tanggal inspeksi tidak boleh melewati hari ini.'
            );

            $this->evidence($this->slow($browser));
        });

        $this->assertSame(0, DailyInspection::count());
    }

    /* ----------------------------------------------------------------- */
    /* TC-15 sampai TC-16: Hak akses                                     */
    /* ----------------------------------------------------------------- */

    /**
     * TC-15: Admin tidak boleh membuka form inspeksi harian.
     */
    public function test_tc15_admin_mendapatkan_forbidden(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $this->browse(function (Browser $browser) use ($admin): void {
            $browser->loginAs($admin)
                ->visit(route('daily-inspections.create'))
                ->assertSee('403');

            $this->evidence($this->slow($browser));
        });
    }

    /**
     * TC-16: Pengguna yang belum login diarahkan ke halaman login.
     */
    public function test_tc16_pengguna_belum_login_diarahkan_ke_login(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visit(route('daily-inspections.create'))
                ->waitForLocation('/login')
                ->assertPathIs('/login')
                ->assertGuest();

            $this->evidence($this->slow($browser));
        });
    }
}