<div class="modal-backdrop" id="modalCreateEmployee" role="dialog" aria-modal="true" aria-labelledby="createEmployeeTitle">
    <div class="modal-card employee-dialog-card">
        <div class="modal-header"><h2 class="modal-title" id="createEmployeeTitle">Tambah Data Karyawan</h2></div>
        <form id="formCreateEmployee" novalidate>
            <div class="modal-body">
                <div id="createEmployeeError" class="employee-import-errors" role="alert"></div>
                <div class="form-group"><label for="createFullName" class="form-label">Nama</label><input class="form-input-text" id="createFullName" name="full_name" maxlength="255" required></div>
                <div class="form-group"><label for="createNik" class="form-label">NIK</label><input class="form-input-text" id="createNik" value="Dibuat otomatis setelah disimpan (EMP-...)" readonly aria-describedby="employeeAutoNikHelp"><p id="employeeAutoNikHelp" class="employee-import-help">Nomor urut diberikan oleh sistem dan tidak dapat diisi manual.</p></div>
                <div class="modal-grid-row">
                    <div class="form-group">
                        <label for="createDepartment" class="form-label">Departemen</label>
                        <select class="form-select-control" id="createDepartment" name="department_id">
                            <option value="">Belum diatur</option>
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}">{{ $department->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="createEmploymentStatus" class="form-label">Status Kepegawaian</label>
                        <select class="form-select-control" id="createEmploymentStatus" name="employment_status_id">
                            <option value="">Belum diatur</option>
                            @foreach ($employmentStatuses as $employmentStatus)
                                <option value="{{ $employmentStatus->id }}">{{ $employmentStatus->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="form-group"><label for="createAccountStatus" class="form-label">Status Akun</label><select class="form-select-control" id="createAccountStatus" name="is_active" required><option value="1">Aktif</option><option value="0">Nonaktif</option></select></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-modal-cancel" onclick="closeRegistryDialogs()">Batal</button>
                <button type="submit" class="btn-modal-save" id="btnSaveEmployee">Simpan</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="modalUploadEmployees" role="dialog" aria-modal="true" aria-labelledby="uploadEmployeesTitle">
    <div class="modal-card employee-dialog-card">
        <div class="modal-header"><h2 class="modal-title" id="uploadEmployeesTitle">Upload Data</h2></div>
        <div class="modal-body">
            <div class="employee-upload-area" id="employeeUploadDropzone" aria-describedby="employeeUploadLimits">
                <div class="employee-upload-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4m-4 4 4-4 4 4M4 16v4h16v-4"/></svg></div>
                <h3 class="employee-upload-heading"><span class="employee-upload-default">Tarik file ke sini</span><span class="employee-upload-hover">Lepaskan file untuk mengunggah</span></h3>
                <p class="employee-upload-subtitle">atau pilih file dari perangkat Anda</p>
                <input type="file" id="employeeImportFile" accept=".xlsx,.csv" aria-label="Pilih file Excel atau CSV" hidden>
                <button type="button" class="btn-modal-save employee-upload-button" id="btnChooseEmployeeImportFile" onclick="changeEmployeeImportFile()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7h7l2 2h9v11H3V7Zm0 0V4h7l2 3"/></svg> Pilih File</button>
                <p id="employeeUploadLimits" class="employee-upload-limits">Excel (.xlsx) atau CSV &middot; Maks. 5 MB &middot; 5000 baris</p>
                <span id="employeeDropFeedback" class="employee-sr-only" role="status" aria-live="polite"></span>
            </div>
            <div id="employeeUploadError" class="employee-import-errors" role="alert"></div>
            <div class="employee-upload-guide">
                <h3>Siapkan file Anda</h3>
                <p>Sertakan kolom berikut untuk data karyawan baru:</p>
                <div class="employee-import-column-tags"><span>NIK</span><span>Nama</span><span>Departemen</span><span>Status Kepegawaian</span><span>Status Akun</span></div>
                <ul><li><strong>Data baru:</strong> kosongkan isi kolom NIK. Sistem membuat EMP-001, EMP-002, dan seterusnya.</li><li><strong>Pembaruan:</strong> isi NIK yang sudah terdaftar sesuai hasil Export All.</li><li>Gunakan nama atau kode departemen dan status kepegawaian dari data master.</li><li>Isi Status Akun dengan <strong>Aktif</strong> atau <strong>Nonaktif</strong>, dan simpan NIK sebagai teks.</li></ul>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn-modal-cancel" onclick="closeRegistryDialogs()">Batal</button></div>
    </div>
</div>

<div class="modal-backdrop" id="modalImportEmployees" role="dialog" aria-modal="true" aria-labelledby="importEmployeesTitle">
    <div class="modal-card employee-dialog-card">
        <div class="modal-header">
            <h2 class="modal-title" id="importEmployeesTitle">Import Data Karyawan</h2>
            <div class="employee-import-toolbar">
                <button type="button" class="btn-modal-cancel" id="btnTestEmployeeImport">Test</button>
                <button type="button" class="btn-modal-save" id="btnConfirmEmployeeImport" disabled>Import</button>
                <button type="button" class="btn-modal-cancel" id="btnChangeEmployeeImportFile" onclick="changeEmployeeImportFile()">Ganti File</button>
                <button type="button" class="btn-modal-cancel" id="btnCancelEmployeeImport" onclick="closeRegistryDialogs()">Batal</button>
            </div>
        </div>
        <div class="modal-body employee-import-layout">
            <aside class="employee-file-panel">
                <h3>File terpilih</h3>
                <div class="employee-import-file"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H5v18h14V8l-5-5Zm0 0v5h5M8 12h8M8 16h6"/></svg><p id="employeeImportFilename"></p></div>
                <section class="employee-import-guide-section">
                    <h3>Langkah impor</h3>
                    <ol class="employee-import-steps"><li><strong>Test</strong><span>Periksa file dan perbaiki kesalahan. Data belum disimpan.</span></li><li><strong>Import</strong><span>Simpan seluruh baris setelah file lolos validasi.</span></li></ol>
                </section>
                <section class="employee-import-guide-section">
                    <h3>Penambahan &amp; pembaruan</h3>
                    <ul class="employee-import-guide-list"><li><strong>Data baru:</strong> sertakan kelima kolom, kosongkan NIK. Nomor EMP diberikan saat Import.</li><li><strong>Pembaruan:</strong> isi NIK karyawan yang sudah terdaftar dan kolom yang ingin diperbarui.</li></ul>
                    <p class="employee-import-guide-note">Departemen dan status kepegawaian boleh kosong jika belum diatur.</p>
                </section>
            </aside>
            <div>
                <ul id="importEmployeeError" class="employee-import-errors" role="alert"></ul>
                <p id="employeeImportResult" class="employee-import-result" role="status"></p>
                <div id="employeePreviewPlaceholder" class="employee-preview-placeholder">Klik Test untuk memvalidasi file dan melihat data yang akan ditambahkan atau diperbarui.</div>
                <div id="employeeImportPreview" class="employee-preview-scroll" hidden>
                    <table class="safetrack-table employee-preview-table"><thead><tr><th>Baris</th><th>NIK</th><th>Nama</th><th>Departemen</th><th>Status Kepegawaian</th><th>Status Akun</th><th>Tindakan</th></tr></thead><tbody id="employeeImportRows"></tbody></table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="modalExportEmployees" role="dialog" aria-modal="true" aria-labelledby="exportEmployeesTitle">
    <div class="modal-card employee-dialog-card">
        <div class="modal-header"><h2 class="modal-title" id="exportEmployeesTitle">Export Data</h2></div>
        <div class="modal-body">
            <p class="employee-import-help">Pilih kolom untuk karyawan terpilih. NIK selalu disertakan sebagai teks agar file dapat digunakan untuk pembaruan data.</p>
            <div id="employeeExportError" class="employee-import-errors" role="alert"></div>
            <div class="employee-export-fields">
                @foreach (\App\Services\EmployeeRegistryService::EXPORT_COLUMNS as $key => $label)
                    <label class="employee-export-field"><input type="checkbox" class="employee-export-column" value="{{ $key }}" checked @disabled($key === 'nik')> {{ $label }} @if ($key === 'nik')<small>(wajib)</small>@endif</label>
                @endforeach
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-modal-cancel" onclick="closeRegistryDialogs()">Batal</button>
            <button type="button" class="btn-modal-save" id="btnDownloadEmployeeExport">Export XLSX</button>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="modalEmployeeStatus" role="dialog" aria-modal="true" aria-labelledby="employeeStatusTitle">
    <div class="modal-card">
        <div class="modal-header"><h2 class="modal-title" id="employeeStatusTitle">Konfirmasi Perubahan Status</h2></div>
        <div class="modal-body"><p id="employeeStatusDescription"></p><div id="employeeStatusError" class="employee-import-errors" role="alert"></div></div>
        <div class="modal-footer">
            <button type="button" class="btn-modal-cancel" onclick="closeRegistryDialogs()">Batal</button>
            <button type="button" class="btn-modal-save" id="btnConfirmEmployeeStatus">Nonaktifkan</button>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="modalEmployeeSuccess" role="dialog" aria-modal="true" aria-labelledby="employeeSuccessMessage">
    <div class="modal-card">
        <div class="employee-success-body"><div class="employee-success-icon" aria-hidden="true"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 4 4L19 6"/></svg></div><h2 id="employeeSuccessMessage"></h2><p id="employeeSuccessDetail"></p></div>
        <div class="modal-footer"><button type="button" class="btn-modal-save" onclick="closeRegistryDialogs()">OK</button></div>
    </div>
</div>

<script>
    const registryUrls = {{ Illuminate\Support\Js::from([
        'store' => route('admin.pengguna.store'),
        'preview' => route('admin.pengguna.import.preview'),
        'confirm' => route('admin.pengguna.import.confirm'),
        'cancel' => route('admin.pengguna.import.cancel'),
        'export' => route('admin.pengguna.export.selected'),
    ]) }};
    let pendingEmployeeStatus = null;
    let registryBusy = false;
    let selectedEmployeeFile = null;
    let testedEmployeeToken = null;
    const registryDialogIds = ['modalCreateEmployee', 'modalUploadEmployees', 'modalImportEmployees', 'modalExportEmployees', 'modalEmployeeStatus', 'modalEmployeeSuccess'];

    function registryHeaders() {
        return {'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content};
    }
    async function registryError(response) {
        const data = await response.json().catch(() => ({}));
        const messages = data.errors ? Object.values(data.errors).flat() : [data.message || 'Permintaan gagal. Silakan coba kembali.'];
        const error = new Error(messages.join(' '));
        error.messages = messages;
        return error;
    }
    async function registryRequest(url, method, body) {
        const response = await fetch(url, {
            method,
            headers: {...registryHeaders(), ...(body instanceof FormData ? {} : {'Content-Type': 'application/json'})},
            body: body instanceof FormData ? body : JSON.stringify(body),
        });
        if (!response.ok) throw await registryError(response);
        return await response.json();
    }
    function setRegistryBusy(busy) {
        registryBusy = busy;
        for (const id of ['btnSaveEmployee', 'btnTestEmployeeImport', 'btnChangeEmployeeImportFile', 'btnChooseEmployeeImportFile', 'btnDownloadEmployeeExport', 'btnConfirmEmployeeStatus']) document.getElementById(id).disabled = busy;
        document.getElementById('btnTestEmployeeImport').disabled = busy || !selectedEmployeeFile;
        document.getElementById('btnConfirmEmployeeImport').disabled = busy || !testedEmployeeToken;
    }
    function openRegistryDialog(id) {
        if (registryBusy) return;
        closeEmployeeActions();
        document.getElementById(id).classList.add('open');
        for (const error of ['createEmployeeError', 'employeeUploadError', 'employeeExportError', 'employeeStatusError']) document.getElementById(error).textContent = '';
    }
    function toggleEmployeeActions() {
        const menu = document.getElementById('employeeActionsMenu');
        menu.hidden = !menu.hidden;
        document.getElementById('btnEmployeeActions').setAttribute('aria-expanded', String(!menu.hidden));
        if (!menu.hidden) menu.querySelector('[role="menuitem"]').focus();
    }
    function closeEmployeeActions() {
        document.getElementById('employeeActionsMenu').hidden = true;
        document.getElementById('btnEmployeeActions').setAttribute('aria-expanded', 'false');
    }
    document.addEventListener('click', (event) => {
        if (!event.target.closest('.employee-actions-wrap')) closeEmployeeActions();
    });
    document.addEventListener('keydown', (event) => {
        const menu = document.getElementById('employeeActionsMenu');
        if (menu.hidden) return;
        if (event.key === 'Escape') { closeEmployeeActions(); document.getElementById('btnEmployeeActions').focus(); }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const items = [...menu.querySelectorAll('[role="menuitem"]')];
            const index = items.indexOf(document.activeElement);
            items[(index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
        }
    });

    function clearEmployeePreview() {
        testedEmployeeToken = null;
        document.getElementById('btnConfirmEmployeeImport').disabled = true;
        document.getElementById('employeeImportPreview').hidden = true;
        document.getElementById('employeeImportRows').replaceChildren();
        document.getElementById('importEmployeeError').replaceChildren();
        document.getElementById('employeeImportResult').textContent = '';
        document.getElementById('employeePreviewPlaceholder').hidden = false;
    }
    function openEmployeeUpload() {
        if (registryBusy) return;
        resetEmployeeDropState();
        clearEmployeePreview();
        selectedEmployeeFile = null;
        document.getElementById('employeeImportFile').value = '';
        openRegistryDialog('modalUploadEmployees');
    }
    function changeEmployeeImportFile() {
        if (registryBusy) return;
        document.getElementById('employeeImportFile').value = '';
        document.getElementById('employeeImportFile').click();
    }
    async function chooseEmployeeImportFile(file) {
        if (!file || registryBusy) return;
        const error = document.getElementById('employeeUploadError');
        error.textContent = '';
        if (!/\.(xlsx|csv)$/i.test(file.name) || file.size > 5 * 1024 * 1024) {
            const message = 'Pilih file Excel (.xlsx) atau CSV dengan ukuran maksimal 5 MB.';
            if (document.getElementById('modalImportEmployees').classList.contains('open')) {
                selectedEmployeeFile = null;
                clearEmployeePreview();
                document.getElementById('employeeImportFilename').textContent = file.name;
                setRegistryBusy(false);
                displayEmployeeImportErrors(new Error(message));
            } else {
                error.textContent = message;
            }
            return;
        }
        selectedEmployeeFile = file;
        clearEmployeePreview();
        document.getElementById('employeeImportFilename').textContent = file.name;
        document.getElementById('modalUploadEmployees').classList.remove('open');
        openRegistryDialog('modalImportEmployees');
        setRegistryBusy(true);
        try { await registryRequest(registryUrls.cancel, 'DELETE'); }
        catch (error) { displayEmployeeImportErrors(error); }
        finally { setRegistryBusy(false); }
    }
    document.getElementById('employeeImportFile').addEventListener('change', (event) => {
        chooseEmployeeImportFile(event.target.files[0]);
    });
    const employeeUploadCard = document.querySelector('#modalUploadEmployees .modal-card');
    const employeeDropzone = document.getElementById('employeeUploadDropzone');
    let employeeDragDepth = 0;
    function isEmployeeFileDrag(event) {
        return Array.from(event.dataTransfer?.types || []).includes('Files');
    }
    function resetEmployeeDropState() {
        employeeDragDepth = 0;
        employeeUploadCard.classList.remove('is-dragging');
        employeeDropzone.classList.remove('is-dragging');
        document.getElementById('employeeDropFeedback').textContent = '';
    }
    employeeUploadCard.addEventListener('dragenter', (event) => {
        if (!isEmployeeFileDrag(event)) return;
        event.preventDefault();
        if (registryBusy) return;
        employeeDragDepth++;
        employeeUploadCard.classList.add('is-dragging');
        employeeDropzone.classList.add('is-dragging');
        document.getElementById('employeeDropFeedback').textContent = 'File berada di area unggah. Lepaskan untuk memilih file.';
    });
    employeeUploadCard.addEventListener('dragover', (event) => {
        if (!isEmployeeFileDrag(event)) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = registryBusy ? 'none' : 'copy';
    });
    employeeUploadCard.addEventListener('dragleave', (event) => {
        if (!isEmployeeFileDrag(event)) return;
        employeeDragDepth = Math.max(0, employeeDragDepth - 1);
        if (employeeDragDepth === 0) resetEmployeeDropState();
    });
    document.getElementById('modalUploadEmployees').addEventListener('dragover', (event) => {
        if (!isEmployeeFileDrag(event)) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = employeeUploadCard.contains(event.target) && !registryBusy ? 'copy' : 'none';
    });
    document.addEventListener('dragend', resetEmployeeDropState);
    document.getElementById('modalUploadEmployees').addEventListener('drop', (event) => {
        if (!isEmployeeFileDrag(event)) return;
        event.preventDefault();
        const insideCard = employeeUploadCard.contains(event.target);
        resetEmployeeDropState();
        if (!insideCard || registryBusy) return;
        const files = event.dataTransfer.files;
        if (files.length !== 1) {
            document.getElementById('employeeUploadError').textContent = 'Unggah satu file Excel atau CSV dalam satu waktu.';
            return;
        }
        chooseEmployeeImportFile(files[0]);
    });
    function displayEmployeeImportErrors(error) {
        const list = document.getElementById('importEmployeeError');
        list.replaceChildren();
        for (const message of error.messages || [error.message]) {
            const item = document.createElement('li'); item.textContent = message; list.appendChild(item);
        }
    }
    async function closeRegistryDialogs() {
        if (registryBusy) return;
        if (document.getElementById('modalEmployeeSuccess').classList.contains('open')) { window.location.reload(); return; }
        const importing = ['modalUploadEmployees', 'modalImportEmployees'].some(id => document.getElementById(id).classList.contains('open'));
        if (importing) {
            setRegistryBusy(true);
            try { await registryRequest(registryUrls.cancel, 'DELETE'); }
            catch (error) {
                displayEmployeeImportErrors(error);
                document.getElementById('employeeUploadError').textContent = error.message;
                return;
            } finally { setRegistryBusy(false); }
        }
        for (const id of registryDialogIds) document.getElementById(id).classList.remove('open');
        resetEmployeeDropState();
        document.getElementById('formCreateEmployee').reset();
        document.getElementById('employeeImportFile').value = '';
        selectedEmployeeFile = null;
        clearEmployeePreview();
        pendingEmployeeStatus = null;
    }
    function showEmployeeSuccess(message, detail = '') {
        for (const id of registryDialogIds) document.getElementById(id).classList.remove('open');
        document.getElementById('employeeSuccessMessage').textContent = message;
        document.getElementById('employeeSuccessDetail').textContent = detail;
        document.getElementById('modalEmployeeSuccess').classList.add('open');
    }
    document.getElementById('formCreateEmployee').addEventListener('submit', async (event) => {
        event.preventDefault();
        if (registryBusy) return;
        setRegistryBusy(true);
        document.getElementById('createEmployeeError').textContent = '';
        const payload = Object.fromEntries(new FormData(event.target));
        payload.is_active = payload.is_active === '1';
        try {
            const data = await registryRequest(registryUrls.store, 'POST', payload);
            showEmployeeSuccess(data.message, 'NIK karyawan: ' + data.nik + '. Gunakan NIK ini untuk registrasi akun.');
        } catch (error) { document.getElementById('createEmployeeError').textContent = error.message; }
        finally { setRegistryBusy(false); }
    });
    document.getElementById('btnTestEmployeeImport').addEventListener('click', async () => {
        if (registryBusy || !selectedEmployeeFile) return;
        clearEmployeePreview();
        setRegistryBusy(true);
        const file = new FormData(); file.append('file', selectedEmployeeFile);
        try {
            const data = await registryRequest(registryUrls.preview, 'POST', file);
            const rows = document.getElementById('employeeImportRows');
            for (const employee of data.rows) {
                const row = document.createElement('tr');
                for (const value of [employee.line, employee.nik, employee.full_name, employee.department, employee.employment_status, employee.status, employee.operation]) {
                    const cell = document.createElement('td'); cell.textContent = value; row.appendChild(cell);
                }
                rows.appendChild(row);
            }
            testedEmployeeToken = data.token;
            document.getElementById('employeeImportResult').textContent = 'File valid: ' + data.created + ' data baru, ' + data.updated + ' pembaruan. Belum ada data yang disimpan.';
            document.getElementById('employeePreviewPlaceholder').hidden = true;
            document.getElementById('employeeImportPreview').hidden = false;
        } catch (error) { displayEmployeeImportErrors(error); }
        finally { setRegistryBusy(false); }
    });
    document.getElementById('btnConfirmEmployeeImport').addEventListener('click', async () => {
        if (registryBusy || !testedEmployeeToken) return;
        setRegistryBusy(true);
        try {
            const data = await registryRequest(registryUrls.confirm, 'POST', {token: testedEmployeeToken});
            testedEmployeeToken = null;
            showEmployeeSuccess(data.message, data.created + ' data ditambahkan, ' + data.updated + ' data diperbarui.');
        } catch (error) {
            testedEmployeeToken = null;
            document.getElementById('employeeImportResult').textContent = '';
            displayEmployeeImportErrors(error);
        } finally { setRegistryBusy(false); }
    });

    function selectedEmployeeIds() {
        return [...document.querySelectorAll('.employee-row-checkbox:checked')].map(input => Number(input.value));
    }
    function updateEmployeeSelection() {
        const rows = [...document.querySelectorAll('.employee-row-checkbox')];
        const count = selectedEmployeeIds().length;
        const selectAll = document.getElementById('selectAllEmployees');
        selectAll.checked = rows.length > 0 && count === rows.length;
        selectAll.indeterminate = count > 0 && count < rows.length;
        selectAll.disabled = rows.length === 0;
        document.getElementById('btnExportEmployees').hidden = count === 0;
        document.getElementById('employeeSelectedCount').textContent = '(' + count + ')';
    }
    document.getElementById('selectAllEmployees').addEventListener('change', (event) => {
        for (const input of document.querySelectorAll('.employee-row-checkbox')) input.checked = event.target.checked;
        updateEmployeeSelection();
    });
    for (const input of document.querySelectorAll('.employee-row-checkbox')) input.addEventListener('change', updateEmployeeSelection);
    updateEmployeeSelection();
    function openEmployeeExport() {
        if (!selectedEmployeeIds().length) return;
        openRegistryDialog('modalExportEmployees');
    }
    document.getElementById('btnDownloadEmployeeExport').addEventListener('click', async () => {
        if (registryBusy) return;
        setRegistryBusy(true);
        const columns = [...document.querySelectorAll('.employee-export-column:checked')].map(input => input.value);
        try {
            const response = await fetch(registryUrls.export, {method: 'POST', headers: {...registryHeaders(), 'Content-Type': 'application/json'}, body: JSON.stringify({user_ids: selectedEmployeeIds(), columns})});
            if (!response.ok) throw await registryError(response);
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a'); link.href = url; link.download = 'karyawan-terpilih.xlsx'; document.body.appendChild(link); link.click(); link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            document.getElementById('modalExportEmployees').classList.remove('open');
        } catch (error) { document.getElementById('employeeExportError').textContent = error.message; }
        finally { setRegistryBusy(false); }
    });

    function confirmEmployeeStatus(input, id) {
        const active = input.checked;
        input.checked = !active;
        if (registryBusy) return;
        const row = document.getElementById('user-row-' + id);
        pendingEmployeeStatus = {url: row.dataset.statusUrl, active};
        document.getElementById('employeeStatusDescription').textContent = 'Apakah Anda yakin ingin ' + (active ? 'mengaktifkan' : 'menonaktifkan') + ' akun karyawan atas nama ' + row.dataset.name + '?';
        document.getElementById('btnConfirmEmployeeStatus').textContent = active ? 'Aktifkan' : 'Nonaktifkan';
        openRegistryDialog('modalEmployeeStatus');
    }
    document.getElementById('btnConfirmEmployeeStatus').addEventListener('click', async () => {
        if (registryBusy || !pendingEmployeeStatus) return;
        setRegistryBusy(true);
        try {
            await registryRequest(pendingEmployeeStatus.url, 'PATCH', {is_active: pendingEmployeeStatus.active});
            window.location.reload();
        } catch (error) { document.getElementById('employeeStatusError').textContent = error.message; setRegistryBusy(false); }
    });
</script>
