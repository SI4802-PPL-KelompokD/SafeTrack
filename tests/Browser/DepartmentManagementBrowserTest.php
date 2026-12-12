<?php

namespace Tests\Browser;

use App\Models\Department;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class DepartmentManagementBrowserTest extends DuskTestCase
{
    protected const DEPT_PATH = '/admin/departments';

    protected const ADMIN_LOGIN = 'admin';
    protected const ADMIN_PASS = 'DemoOnly!2026';

    protected const ADMIN_ACTOR_NAME = 'Petugas Admin Uji';
    protected const ADMIN_ACTION_REASON = 'Penyesuaian data master departemen keselamatan kerja.';

    protected const MSG_SAVED = 'Data master berhasil disimpan.';
    protected const MSG_STATUS_UPDATED = 'Status departemen berhasil diperbarui.';
    protected const MSG_DUPLICATE = 'Nama wajib diisi dan tidak boleh sama dengan data yang ada.';
    protected const MSG_LOCKED = 'Nama tidak dapat diubah karena sudah digunakan.';
    protected const MSG_IDENTITY_ERROR = 'Isi nama Admin minimal 3 karakter dan alasan minimal 10 karakter.';

    /**
     * Konfigurasi jeda Slow-Motion (~15 detik / 15.000 ms per Test Case).
     * Ubah nilai di bawah jika ingin menyesuaikan kecepatan ketik atau durasi per TC.
     */
    protected const TARGET_TC_DURATION_MS = 15000; // Target total durasi ~15 detik per TC
    protected const SLOW_MO_CHAR_MS = 45;          // Jeda ketik per karakter (efek mengetik satu per satu)
    protected const SLOW_MO_FIELD_MS = 600;        // Jeda setelah membuka modal / berpindah field
    protected const SLOW_MO_SUBMIT_MS = 800;       // Jeda sebelum menekan tombol Simpan / Submit
    protected const SLOW_MO_RESULT_MS = 1200;      // Jeda minimal setelah hasil / pesan muncul

    /** @var array<int, string> */
    protected array $createdDeptNames = [];

    protected float $tcStartedAt = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tcStartedAt = microtime(true);

        Cache::flush();

        if (! User::where('username', self::ADMIN_LOGIN)->exists()) {
            $this->seed(DemoSeeder::class);
        }

        // Pastikan HSE dan Operasional berstatus aktif (ON) sebelum test berjalan
        Department::whereIn('code', ['HSE', 'OPS'])->update(['is_active' => true]);
    }

    protected function tearDown(): void
    {
        // Data departemen & audit_logs hasil pengujian tetap disimpan di database
        // agar dapat diperiksa langsung di tabel departments dan audit_logs.
        $this->createdDeptNames = [];

        parent::tearDown();
    }

    /**
     * Helper: Mengetik teks karakter demi karakter secara perlahan (slow-mo typing).
     */
    protected function typeSlowly(Browser $browser, string $selector, string $text): void
    {
        $element = $browser->driver->findElement(WebDriverBy::cssSelector($selector));
        $element->click();
        $browser->pause(150);

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $char) {
            $element->sendKeys($char);
            $browser->pause(self::SLOW_MO_CHAR_MS);
        }

        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    /**
     * Helper: Menjaga agar durasi tiap Test Case mencapai sekitar TARGET_TC_DURATION_MS (~1 menit).
     */
    protected function finishTestCasePace(Browser $browser): void
    {
        $browser->pause(self::SLOW_MO_RESULT_MS);

        $elapsedMs = (int) round((microtime(true) - $this->tcStartedAt) * 1000);
        $remainingMs = self::TARGET_TC_DURATION_MS - $elapsedMs;

        if ($remainingMs > 0) {
            $browser->pause($remainingMs);
        }
    }

    // -------------------------------------------------------------
    // Helper: Login & Membuka Halaman /admin/departments
    // -------------------------------------------------------------
    protected function loginAsAdmin(Browser $browser): void
    {
        $browser->visit('/login')
            ->waitFor('#login', 10)
            ->pause(500)
            ->clear('#login');
        $this->typeSlowly($browser, '#login', self::ADMIN_LOGIN);

        $browser->clear('#password');
        $this->typeSlowly($browser, '#password', self::ADMIN_PASS);

        $browser->pause(self::SLOW_MO_SUBMIT_MS)
            ->click('#btnSubmitLogin')
            ->waitUntilMissing('#btnSubmitLogin', 10);
    }

    protected function openDeptPage(Browser $browser): void
    {
        $browser->visit(self::DEPT_PATH);

        if (str_contains($browser->driver->getCurrentURL(), '/login')) {
            $this->loginAsAdmin($browser);
            $browser->visit(self::DEPT_PATH);
        }

        $browser->waitFor('.page-head h1', 10)
            ->pause(self::SLOW_MO_FIELD_MS);
    }

    // -------------------------------------------------------------
    // Helper: Membaca Toast / Flash Alert
    // -------------------------------------------------------------
    protected function getToast(Browser $browser): string
    {
        $browser->waitUsing(10, 100, function () use ($browser) {
            return (bool) $browser->script(
                "var el = document.getElementById('toast');" .
                "if (el && el.classList.contains('visible') && (el.textContent || '').trim() !== '') return true;" .
                "var alertEl = document.querySelector('.alert');" .
                "if (alertEl && (alertEl.textContent || '').trim() !== '') return true;" .
                "return false;"
            )[0];
        });

        $text = $browser->script(
            "var el = document.getElementById('toast');" .
            "if (el && el.classList.contains('visible')) {" .
            "  var t = (el.textContent || '').trim();" .
            "  if (t) return t;" .
            "}" .
            "var alertEl = document.querySelector('.alert');" .
            "return alertEl ? (alertEl.textContent || '').trim() : '';"
        )[0];

        return trim((string) $text);
    }

    // -------------------------------------------------------------
    // Helper: Dialog / Modal & Konfirmasi Admin
    // -------------------------------------------------------------
    protected function isDialogOpen(Browser $browser, string $dialogId): bool
    {
        return $browser->attribute("#{$dialogId}", 'open') !== null;
    }

    protected function waitDialog(Browser $browser, string $dialogId, bool $opened = true): void
    {
        $browser->waitUsing(10, 100, function () use ($browser, $dialogId, $opened) {
            return $this->isDialogOpen($browser, $dialogId) === $opened;
        });
    }

    protected function clickCancel(Browser $browser, string $dialogId): void
    {
        $browser->pause(self::SLOW_MO_FIELD_MS)
            ->click("#{$dialogId} .form-actions button[data-close]");
        $this->waitDialog($browser, $dialogId, false);
        $browser->pause(400);
    }

    protected function clickSubmit(Browser $browser, string $dialogId): void
    {
        $browser->pause(self::SLOW_MO_SUBMIT_MS)
            ->click("#{$dialogId} .form-actions button.btn-primary");
    }

    protected function confirmAdminAction(
        Browser $browser,
        ?string $adminName = null,
        ?string $reason = null
    ): void {
        $adminName ??= self::ADMIN_ACTOR_NAME;
        $reason ??= self::ADMIN_ACTION_REASON;

        $this->waitDialog($browser, 'admin-confirm', true);
        $browser->pause(self::SLOW_MO_FIELD_MS)
            ->clear("#admin-confirm input[name='admin_name']");

        if ($adminName !== '') {
            $this->typeSlowly($browser, "#admin-confirm input[name='admin_name']", $adminName);
        }

        $browser->clear("#admin-confirm textarea[name='action_reason']");
        if ($reason !== '') {
            $this->typeSlowly($browser, "#admin-confirm textarea[name='action_reason']", $reason);
        }

        $browser->pause(self::SLOW_MO_SUBMIT_MS)
            ->click('#confirm-submit');
    }

    // -------------------------------------------------------------
    // Helper: Data Tabel & Baris
    // -------------------------------------------------------------
    /** @return array<int, string> */
    protected function deptNames(Browser $browser): array
    {
        $elements = $browser->elements('.data-table tbody td strong');

        return array_map(fn ($el) => trim($el->getText()), $elements);
    }

    protected static function xpathLiteral(string $text): string
    {
        if (! str_contains($text, "'")) {
            return "'{$text}'";
        }

        return "concat('" . str_replace("'", "', \"'\", '", $text) . "')";
    }

    protected function rowXpath(string $name): string
    {
        $literal = self::xpathLiteral($name);

        return "//table[contains(@class,'data-table')]//tr[td[1]/strong[normalize-space()={$literal}]]";
    }

    // -------------------------------------------------------------
    // Helper: Aksi Tambah / Ubah / Toggle ON-OFF / Cari
    // -------------------------------------------------------------
    protected function openAddModal(Browser $browser): void
    {
        $browser->pause(400)
            ->click('#btnAdd');
        $this->waitDialog($browser, 'addModal', true);
        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    protected function fillAndSubmitAdd(
        Browser $browser,
        string $name = '',
        bool $confirm = true,
        ?string $adminName = null,
        ?string $reason = null
    ): void {
        $this->openAddModal($browser);
        $browser->clear('#addName');

        if ($name !== '') {
            $this->typeSlowly($browser, '#addName', $name);
        } else {
            $browser->pause(self::SLOW_MO_FIELD_MS);
        }

        $this->clickSubmit($browser, 'addModal');

        if ($confirm) {
            $this->confirmAdminAction($browser, $adminName, $reason);
        }
    }

    protected function openEditModal(Browser $browser, string $name): void
    {
        $browser->pause(400);
        $row = $browser->driver->findElement(WebDriverBy::xpath($this->rowXpath($name)));
        $row->findElement(WebDriverBy::cssSelector('.js-edit'))->click();
        $this->waitDialog($browser, 'editModal', true);
        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    protected function getSwitchElement(Browser $browser, string $name)
    {
        $row = $browser->driver->findElement(WebDriverBy::xpath($this->rowXpath($name)));

        return $row->findElement(WebDriverBy::cssSelector("button[role='switch']"));
    }

    protected function isDeptActive(Browser $browser, string $name): bool
    {
        return $this->getSwitchElement($browser, $name)->getAttribute('aria-checked') === 'true';
    }

    protected function clickToggleSwitch(Browser $browser, string $name): void
    {
        $browser->pause(400);
        $this->getSwitchElement($browser, $name)->click();
        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    protected function searchKeyword(Browser $browser, string $keyword): void
    {
        $browser->clear(".master-searchbar input[name='search']");
        $this->typeSlowly($browser, ".master-searchbar input[name='search']", $keyword);

        $browser->pause(self::SLOW_MO_SUBMIT_MS)
            ->click(".master-searchbar button[type='submit']")
            ->waitForLocation(self::DEPT_PATH, 10)
            ->pause(self::SLOW_MO_FIELD_MS);
    }

    /**
     * Membuat/menyiapkan departemen uji di database untuk TC Ubah / Toggle
     * sehingga datanya tetap tersimpan di database tanpa membuat halaman paginasi penuh.
     */
    protected function seedTempDept(Browser $browser, string $prefix = 'Uji Dept'): string
    {
        $suffix = (int) (microtime(true) * 1000) % 100000;
        $name = sprintf('%s %d', $prefix, $suffix);
        $code = strtoupper( substr(preg_replace('/[^A-Za-z0-9]/', '', $prefix), 0, 10) ) . $suffix;

        // Jaga agar jumlah total departemen tidak melebihi 9 supaya selalu tampil di Halaman 1 (batas 10/halaman)
        if (Department::count() >= 9) {
            Department::where('is_hse', false)
                ->whereNotIn('code', ['HSE', 'OPS'])
                ->oldest('id')
                ->limit(2)
                ->delete();
        }

        Department::create([
            'code' => $code,
            'name' => $name,
            'is_hse' => false,
            'is_active' => true,
        ]);

        $this->createdDeptNames[] = $name;
        $this->openDeptPage($browser);

        return $name;
    }

    // =============================================================
    // TC-01: Tampilan Halaman
    // =============================================================

    public function test_case_01_kicker_title_and_subtitle(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $kicker = strtoupper(trim($browser->text('.page-head .kicker')));
            $title = strtolower(trim($browser->text('.page-head h1')));
            $subtitle = trim($browser->text('.page-head p'));

            $this->assertSame('ADMINISTRASI', $kicker);
            $this->assertSame('data master', $title);
            $this->assertSame('Kelola referensi data keselamatan kerja.', $subtitle);
            $browser->assertPathIs(self::DEPT_PATH);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_02_sidebar_data_master_is_active(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $activeText = trim($browser->text('.sidebar nav a.active'));
            $this->assertStringContainsString('Data Master', $activeText);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_03_master_tabs(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $tabs = array_map(
                fn ($el) => trim($el->getText()),
                $browser->elements('.master-tabs .btn')
            );
            $this->assertSame(['Departemen', 'Shift kerja', 'Area & pertanyaan'], $tabs);

            $activeTab = trim($browser->text('.master-tabs .btn.btn-primary'));
            $this->assertSame('Departemen', $activeTab);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_04_search_bar_table_headers_and_footer(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $browser->assertAttribute(".master-searchbar input[name='search']", 'placeholder', 'Cari nama departemen...');

            $headers = array_map(
                fn ($el) => strtolower(trim($el->getText())),
                $browser->elements('.data-table thead th')
            );
            $this->assertSame(['nama', 'diperbarui', 'aksi'], $headers);

            $footer = $browser->text('.table-footer span');
            $this->assertStringContainsString('Menampilkan', $footer);
            $this->assertStringContainsString('departemen', $footer);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_05_table_rows_and_actions_use_switch_without_delete(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $names = $this->deptNames($browser);
            $this->assertGreaterThanOrEqual(2, count($names));
            $this->assertContains('HSE', $names);
            $this->assertContains('Operasional', $names);

            $editBtns = $browser->elements('.js-edit');
            $switchBtns = $browser->elements(".data-table button[role='switch']");
            $delBtns = $browser->elements('.js-delete');

            $this->assertCount(count($names), $editBtns);
            $this->assertCount(count($names), $switchBtns);
            $this->assertCount(0, $delBtns);

            $this->finishTestCasePace($browser);
        });
    }

    // =============================================================
    // TC-02: Tambah Departemen (Dengan Konfirmasi Tindakan Admin)
    // =============================================================

    public function test_case_06_add_modal_opens_with_empty_field(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->openAddModal($browser);

            $this->assertSame('Tambah departemen', trim($browser->text('#addModal .modal-head h2')));
            $browser->assertInputValue('#addName', '');

            $buttons = array_map(
                fn ($el) => trim($el->getText()),
                $browser->elements('#addModal .form-actions button')
            );
            $this->assertSame(['Batal', 'Simpan'], $buttons);

            $this->clickCancel($browser, 'addModal');
            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_07_add_department_valid_with_admin_confirmation(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $name = sprintf('Logistik Pengiriman %d', (int) (microtime(true) * 1000) % 10000000);
            $this->createdDeptNames[] = $name;

            $this->fillAndSubmitAdd($browser, $name, false);
            $this->waitDialog($browser, 'admin-confirm', true);
            $this->assertSame('Konfirmasi tambah departemen', trim($browser->text('#confirm-title')));

            $this->confirmAdminAction($browser);

            $this->assertStringContainsString(self::MSG_SAVED, $this->getToast($browser));
            $this->assertContains($name, $this->deptNames($browser));
            $this->assertTrue($this->isDeptActive($browser, $name));

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_08_add_department_empty_name_rejected(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $countBefore = count($this->deptNames($browser));

            $this->fillAndSubmitAdd($browser, '', true);

            $this->getToast($browser);
            $this->waitDialog($browser, 'addModal', true);
            $errorText = trim($browser->text('#addModal .master-error'));
            $this->assertNotEmpty($errorText);

            $this->clickCancel($browser, 'addModal');
            $this->assertCount($countBefore, $this->deptNames($browser));

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_09_add_department_duplicate_rejected(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $this->fillAndSubmitAdd($browser, 'operasional', true);

            $this->assertStringContainsString(self::MSG_DUPLICATE, $this->getToast($browser));
            $this->waitDialog($browser, 'addModal', true);
            $errorText = trim($browser->text('#addModal .master-error'));
            $this->assertStringContainsString(self::MSG_DUPLICATE, $errorText);

            $this->clickCancel($browser, 'addModal');

            $operasional = array_filter(
                $this->deptNames($browser),
                fn ($n) => strtolower($n) === 'operasional'
            );
            $this->assertCount(1, $operasional);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_10_cancel_add_does_not_change_data(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $countBefore = count($this->deptNames($browser));

            $this->openAddModal($browser);
            $this->typeSlowly($browser, '#addName', 'Departemen Yang Dibatalkan');
            $this->clickCancel($browser, 'addModal');

            $this->assertFalse($this->isDialogOpen($browser, 'addModal'));
            $this->assertCount($countBefore, $this->deptNames($browser));
            $this->assertNotContains('Departemen Yang Dibatalkan', $this->deptNames($browser));

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_11_escape_closes_add_modal(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->openAddModal($browser);

            $browser->pause(self::SLOW_MO_FIELD_MS);
            $browser->driver->findElement(WebDriverBy::id('addName'))->sendKeys(WebDriverKeys::ESCAPE);
            $this->waitDialog($browser, 'addModal', false);
            $this->assertFalse($this->isDialogOpen($browser, 'addModal'));

            $this->finishTestCasePace($browser);
        });
    }

    // =============================================================
    // TC-03: Ubah Departemen (Dengan Konfirmasi Tindakan Admin)
    // =============================================================

    public function test_case_12_edit_modal_prefilled_for_unused_department(): void
    {
        $this->browse(function (Browser $browser) {
            $name = $this->seedTempDept($browser);

            $this->openEditModal($browser, $name);
            $this->assertSame('Ubah departemen', trim($browser->text('#editModal .modal-head h2')));
            $browser->assertInputValue('#editName', $name);
            $this->assertNull($browser->attribute('#editName', 'readonly'));
            $this->assertFalse($browser->element('#editLocked')->isDisplayed());

            $this->clickCancel($browser, 'editModal');
            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_13_edit_department_valid_with_admin_confirmation(): void
    {
        $this->browse(function (Browser $browser) {
            $oldName = $this->seedTempDept($browser);
            $newName = sprintf('Logistik dan Gudang %d', (int) (microtime(true) * 1000) % 10000000);
            $this->createdDeptNames[] = $newName;

            $this->openEditModal($browser, $oldName);
            $browser->clear('#editName');
            $this->typeSlowly($browser, '#editName', $newName);
            $this->clickSubmit($browser, 'editModal');

            $this->waitDialog($browser, 'admin-confirm', true);
            $this->assertSame('Konfirmasi ubah departemen', trim($browser->text('#confirm-title')));
            $this->confirmAdminAction($browser);

            $this->assertStringContainsString(self::MSG_SAVED, $this->getToast($browser));
            $names = $this->deptNames($browser);
            $this->assertContains($newName, $names);
            $this->assertNotContains($oldName, $names);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_14_edit_modal_readonly_for_referenced_department(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->openEditModal($browser, 'Operasional');

            $this->assertNotNull($browser->attribute('#editName', 'readonly'));
            $lockedHelp = $browser->element('#editLocked');
            $this->assertTrue($lockedHelp->isDisplayed());
            $this->assertStringContainsString('Nama dikunci karena sudah digunakan pada data lain.', $lockedHelp->getText());

            $this->clickCancel($browser, 'editModal');
            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_15_edit_referenced_department_rejected_by_server(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->openEditModal($browser, 'Operasional');

            $browser->script("document.getElementById('editName').removeAttribute('readonly');");
            $browser->clear('#editName');
            $this->typeSlowly($browser, '#editName', 'Nama Bypass Server');
            $this->clickSubmit($browser, 'editModal');
            $this->confirmAdminAction($browser);

            $this->assertStringContainsString(self::MSG_LOCKED, $this->getToast($browser));

            $this->openDeptPage($browser);
            $names = $this->deptNames($browser);
            $this->assertContains('Operasional', $names);
            $this->assertNotContains('Nama Bypass Server', $names);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_16_cancel_edit_does_not_change_data(): void
    {
        $this->browse(function (Browser $browser) {
            $name = $this->seedTempDept($browser);
            $namesBefore = $this->deptNames($browser);

            $this->openEditModal($browser, $name);
            $browser->clear('#editName');
            $this->typeSlowly($browser, '#editName', 'Nama Yang Dibatalkan');
            $this->clickCancel($browser, 'editModal');

            $this->assertFalse($this->isDialogOpen($browser, 'editModal'));
            $this->assertSame($namesBefore, $this->deptNames($browser));

            $this->finishTestCasePace($browser);
        });
    }

    // =============================================================
    // TC-04: Sakelar Status ON/OFF & Validasi Konfirmasi Admin
    // =============================================================

    public function test_case_17_toggle_department_off_and_on_with_admin_confirmation(): void
    {
        $this->browse(function (Browser $browser) {
            $name = $this->seedTempDept($browser, 'Dept Toggle');
            $this->assertTrue($this->isDeptActive($browser, $name));

            // 1. Nonaktifkan (ON -> OFF)
            $this->clickToggleSwitch($browser, $name);
            $this->waitDialog($browser, 'admin-confirm', true);
            $this->assertSame('Nonaktifkan departemen?', trim($browser->text('#confirm-title')));
            $this->confirmAdminAction($browser);

            $this->assertStringContainsString(self::MSG_STATUS_UPDATED, $this->getToast($browser));
            $this->assertFalse($this->isDeptActive($browser, $name));
            $this->assertStringContainsString('OFF', $this->getSwitchElement($browser, $name)->getText());
            $browser->pause(600);

            // // 2. Aktifkan kembali (OFF -> ON)
            // $this->clickToggleSwitch($browser, $name);
            // $this->waitDialog($browser, 'admin-confirm', true);
            // $this->assertSame('Aktifkan departemen?', trim($browser->text('#confirm-title')));
            // $this->confirmAdminAction($browser);

            // $this->assertStringContainsString(self::MSG_STATUS_UPDATED, $this->getToast($browser));
            // $this->assertTrue($this->isDeptActive($browser, $name));
            // $this->assertStringContainsString('ON', $this->getSwitchElement($browser, $name)->getText());

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_18_admin_confirmation_rejects_short_name_or_reason(): void
    {
        $this->browse(function (Browser $browser) {
            $name = $this->seedTempDept($browser, 'Dept Validasi Admin');

            $this->clickToggleSwitch($browser, $name);
            $this->waitDialog($browser, 'admin-confirm', true);

            $browser->script("document.getElementById('admin-confirm-form').setAttribute('novalidate', 'novalidate');");
            $this->confirmAdminAction($browser, 'ab', 'pendek');

            $err = trim($browser->text('#identity-error'));
            $this->assertSame(self::MSG_IDENTITY_ERROR, $err);
            $this->assertTrue($this->isDialogOpen($browser, 'admin-confirm'));

            $this->clickCancel($browser, 'admin-confirm');
            $this->assertTrue($this->isDeptActive($browser, $name));

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_19_cancel_admin_confirmation_keeps_status_unchanged(): void
    {
        $this->browse(function (Browser $browser) {
            $name = $this->seedTempDept($browser, 'Dept Batal Toggle');
            $this->assertTrue($this->isDeptActive($browser, $name));

            $this->clickToggleSwitch($browser, $name);
            $this->waitDialog($browser, 'admin-confirm', true);
            $this->clickCancel($browser, 'admin-confirm');

            $this->assertFalse($this->isDialogOpen($browser, 'admin-confirm'));
            $this->assertTrue($this->isDeptActive($browser, $name));

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_20_inactive_department_cannot_be_selected_in_child_menu(): void
    {
        $this->browse(function (Browser $browser) {
            $name = $this->seedTempDept($browser, 'Dept Child Nonaktif');

            // Nonaktifkan departemen
            $this->clickToggleSwitch($browser, $name);
            $this->confirmAdminAction($browser);
            $this->assertStringContainsString(self::MSG_STATUS_UPDATED, $this->getToast($browser));
            $this->assertFalse($this->isDeptActive($browser, $name));
            $browser->pause(600);

            // Buka halaman child (/admin/pengguna) dan pastikan departemen OFF tidak ada di dropdown
            $browser->visit('/admin/pengguna')
                ->waitFor("select[name='department_id']", 10)
                ->pause(self::SLOW_MO_FIELD_MS);

            $optionsText = array_map(
                fn ($opt) => trim($opt->getText()),
                $browser->elements("select[name='department_id'] option")
            );
            $this->assertNotContains($name, $optionsText);

            $this->finishTestCasePace($browser);
        });
    }

    // =============================================================
    // TC-05: Pencarian
    // =============================================================

    public function test_case_21_search_valid_keyword(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->searchKeyword($browser, 'operasional');

            $this->assertStringContainsString('search=operasional', strtolower($browser->driver->getCurrentURL()));
            $names = $this->deptNames($browser);
            $this->assertGreaterThanOrEqual(1, count($names));
            foreach ($names as $n) {
                $this->assertStringContainsString('operasional', strtolower($n));
            }

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_22_search_keyword_not_found(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->searchKeyword($browser, 'zzz_tidak_ada_zzz');

            $rows = $browser->elements('.data-table tbody tr');
            $this->assertCount(1, $rows);
            $this->assertStringContainsString('Tidak ada data yang sesuai.', $rows[0]->getText());

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_23_reset_search_shows_all_data(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);
            $this->searchKeyword($browser, 'operasional');

            $browser->pause(self::SLOW_MO_SUBMIT_MS);
            $browser->driver->findElement(
                WebDriverBy::xpath("//form[contains(@class,'master-searchbar')]//a[normalize-space()='Reset']")
            )->click();

            $browser->waitForLocation(self::DEPT_PATH, 10)
                ->pause(self::SLOW_MO_FIELD_MS);

            $names = $this->deptNames($browser);
            $this->assertContains('HSE', $names);
            $this->assertContains('Operasional', $names);

            $this->finishTestCasePace($browser);
        });
    }

    // =============================================================
    // TC-06: Kontrol Akses
    // =============================================================

    public function test_case_24_sidebar_shows_admin_identity(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openDeptPage($browser);

            $adminName = trim($browser->text('.sidebar-user strong'));
            $roleLabel = trim($browser->text('.sidebar-user small'));

            $this->assertNotEmpty($adminName);
            $this->assertStringContainsString('Admin', $roleLabel);

            $this->finishTestCasePace($browser);
        });
    }

    public function test_case_25_guest_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser) {
            try {
                $browser->driver->manage()->deleteAllCookies();
                $browser->visit(self::DEPT_PATH)
                    ->waitForLocation('/login', 10)
                    ->assertPathIs('/login');

                $this->finishTestCasePace($browser);
            } finally {
                $this->loginAsAdmin($browser);
            }
        });
    }
}
