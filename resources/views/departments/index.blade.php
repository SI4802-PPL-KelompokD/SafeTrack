@extends('layouts.safetrack', ['title' => 'Kelola Departemen', 'pageTitle' => 'Data Master'])

@php
    $editingId = old('_edit_id');
    $reopen = old('_modal');
@endphp

@push('styles')
<style>
    .work-area-content { --border: #e2e8f0; --navy: #0f2a4a; --muted: #64748b; }
    .work-area-content .page-head { display: flex; justify-content: space-between; align-items: center; gap: 24px; margin-bottom: 24px; }
    .work-area-content .eyebrow { font-size: 10px; letter-spacing: .1em; color: #64748b; font-weight: 700; text-transform: uppercase; }
    .work-area-content .page-head h1 { font-size: 26px; color: #0f172a; margin: 6px 0; font-weight: 700; }
    .work-area-content .page-head p { color: #64748b; font-size: 14px; margin: 0; }
    .work-area-content .actions { display: flex; gap: 12px; }
    .work-area-content .panel { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; overflow: hidden; margin-bottom: 24px; box-shadow: 0 1px 3px #0f172a0d; }
    .work-area-content .table-wrap { overflow-x: auto; }
    .work-area-content table { width: 100%; border-collapse: collapse; }
    .work-area-content th { background: #f8fafc; color: #94a3b8; font-size: 12px; font-weight: 600; text-align: left; text-transform: none; letter-spacing: normal; }
    .work-area-content th, .work-area-content td { padding: 20px 28px; border-bottom: 1px solid #e2e8f0; }
    .work-area-content td { font-size: 13px; color: #334155; }
    .work-area-content .empty { padding: 30px; text-align: center; color: #64748b; }
    .work-area-content .btn, .wa-dialog .btn {
        display: inline-flex; align-items: center; justify-content: center;
        min-height: 38px; padding: 8px 14px;
        border: 1px solid #e2e8f0; border-radius: 7px;
        background: #fff; color: #334155;
        font-size: 13px; font-weight: 600;
        text-decoration: none; cursor: pointer;
    }
    .work-area-content .btn.primary, .wa-dialog .btn.primary { background: #0f2a4a; border-color: #0f2a4a; color: #fff; }
    .work-area-content .btn.ghost, .wa-dialog .btn.ghost { background: #fff; color: #334155; }
    .wa-dialog .btn:disabled { opacity: .55; cursor: wait; }
    .field-error, .master-error { color: #b42318; font-size: 12px; line-height: 1.6; min-height: 18px; }
    .wa-search { display: flex; align-items: center; gap: 12px; padding: 18px 22px; border-bottom: 1px solid #e2e8f0; margin: 0; }
    .wa-search label { display: flex; align-items: center; gap: 10px; padding: 0 13px; border: 1px solid #dce3eb; border-radius: 7px; width: min(440px, 100%); background: #fff; margin: 0; }
    .wa-search input { border: 0; outline: none; width: 100%; padding: 12px 0; background: transparent; font-size: 13px; color: #334155; }
    .wa-search label:focus-within { outline: 2px solid #93b4db; }
    .wa-actions { display: flex; align-items: center; justify-content: flex-end; gap: 24px; white-space: nowrap; }
    .wa-actions form { margin: 0; }
    .wa-action-heading { text-align: right !important; }
    .wa-edit { border: 0; background: none; color: #17375e; font-weight: 700; font-size: 13px; text-decoration: none; padding: 8px 0; cursor: pointer; }
    .wa-edit:hover { text-decoration: underline; }
    .wa-switch {
        position: relative; display: inline-flex; align-items: center; justify-content: center;
        width: 54px; height: 26px; flex-shrink: 0;
        border: 0; border-radius: 20px;
        background: #64748b; color: white;
        padding: 0 5px 0 25px;
        font-size: 9px; font-weight: 750; cursor: pointer;
    }
    .wa-switch.is-on { background: #15803d; padding: 0 25px 0 5px; }
    .wa-switch i {
        position: absolute; left: 3px; top: 3px;
        width: 20px; height: 20px;
        background: #fff; border-radius: 50%;
        transition: transform .15s;
    }
    .wa-switch.is-on i { transform: translateX(28px); }
    .wa-switch:focus-visible, .wa-edit:focus-visible { outline: 3px solid #93b4db; outline-offset: 3px; }
    .wa-pagination { padding: 16px 20px; }
    .wa-pager { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
    .wa-pager-summary { margin: 0; font-size: 12px; color: #64748b; }
    .wa-pager-buttons { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .wa-page {
        display: inline-flex; align-items: center; justify-content: center;
        min-width: 36px; height: 36px; padding: 0 10px;
        border: 1px solid #e2e8f0; border-radius: 7px;
        background: #fff; color: #334155;
        font-size: 13px; font-weight: 600; text-decoration: none; line-height: 1;
    }
    .wa-page.current { background: #0f2a4a; color: #fff; border-color: #0f2a4a; }
    .wa-page.disabled { background: #f8fafc; color: #94a3b8; }
    .wa-page[href]:hover { background: #eff6ff; border-color: #93b4db; }
    .wa-dialog {
        position: fixed; inset: 0; margin: auto;
        padding: 0; width: min(600px, calc(100vw - 32px));
        max-height: min(90dvh, calc(100dvh - 32px));
        border: 0; border-radius: 14px;
        background: #fff; color: #334155;
        box-shadow: 0 24px 70px #0f172a40; overflow: auto;
    }
    .wa-dialog::backdrop { background: #0f172a99; backdrop-filter: blur(3px); }
    .wa-dialog header { padding: 20px 24px; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
    .wa-dialog h2 { margin: 0; font-size: 18px; color: #0f172a; font-weight: 700; }
    .wa-dialog header button { width: 38px; height: 38px; border: 1px solid #cbd5e1; border-radius: 8px; background: white; color: #64748b; font-size: 22px; cursor: pointer; }
    .wa-dialog-body { padding: 24px; }
    .wa-dialog label { display: flex; flex-direction: column; gap: 8px; margin-bottom: 18px; font-size: 12px; font-weight: 600; color: #475569; }
    .wa-dialog label > span { color: #b42318; }
    .wa-dialog input, .wa-dialog textarea { width: 100%; padding: 11px 12px; border: 1px solid #cbd5e1; border-radius: 7px; color: #334155; background: #fff; font-weight: 400; font-size: 13px; }
    .wa-dialog input[readonly] { background: #f4f6f8; color: #6d7b83; cursor: not-allowed; }
    .wa-dialog textarea { resize: vertical; min-height: 76px; }
    .wa-dialog footer { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 18px 24px; border-top: 1px solid #e2e8f0; }
    .wa-confirm { width: min(540px, calc(100vw - 32px)); }
    .wa-footer { margin-top: 28px; padding-top: 20px; border-top: 1px solid #e2e8f0; font-size: 11px; color: #64748b; display: flex; justify-content: space-between; align-items: center; }
    #toast {
        position: fixed; bottom: 26px; left: 50%; width: max-content;
        transform: translate(-50%, 20px); background: #23364e; color: white;
        padding: 13px 23px; border-radius: 10px; box-shadow: 0 8px 30px #10203325;
        font-size: 12px; opacity: 0; pointer-events: none; transition: .2s;
        z-index: 100; max-width: calc(100% - 30px); line-height: 1.5;
    }
    #toast.visible { opacity: 1; transform: translate(-50%, 0); }
    @media (max-width: 760px) {
        .work-area-content .page-head { flex-direction: column; align-items: stretch; gap: 16px; }
        .work-area-content th, .work-area-content td { padding: 14px 16px; }
        .wa-search { flex-wrap: wrap; }
        .wa-search label { width: 100%; }
    }
</style>
@endpush

@section('content')
<div class="work-area-content" aria-label="Kelola departemen">
    <div class="page-head">
        <div class="page-header-text">
            <div class="eyebrow kicker">Administrasi</div>
            <h1 class="page-main-title">Data master</h1>
            <p class="page-desc-text">Kelola referensi data keselamatan kerja.</p>
        </div>
        <button type="button" class="btn primary" id="btnAdd" data-open-dialog="addModal">+ Tambah departemen</button>
    </div>

    <div class="master-tabs-bar master-tabs">
        <span class="master-tab-item btn btn-primary active" aria-current="page">Departemen</span>
        <a class="master-tab-item btn" href="{{ route('shifts.index') }}">Shift kerja</a>
        <a class="master-tab-item btn" href="{{ route('admin.work-areas.index') }}">Area &amp; pertanyaan</a>
    </div>

    <section class="panel">
        <form class="wa-search master-searchbar" method="GET" action="{{ route('admin.departments.index') }}">
            <label>
                <span aria-hidden="true">⌕</span>
                <input class="master-search" name="search" value="{{ request('search') }}" placeholder="Cari nama departemen..." aria-label="Cari nama departemen">
            </label>
            <button class="btn" type="submit">Cari</button>
            <a class="btn ghost" href="{{ route('admin.departments.index') }}">Reset</a>
        </form>

        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Nama</th>
                        <th>Diperbarui</th>
                        <th class="wa-action-heading">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($departments as $dept)
                        <tr data-department-id="{{ $dept->id }}" data-active="{{ (int) $dept->is_active }}">
                            <td><strong>{{ $dept->name }}</strong></td>
                            <td>{{ optional($dept->updated_at)->locale('id')->translatedFormat('d M Y') }}</td>
                            <td>
                                <div class="wa-actions master-actions">
                                    <button type="button" class="wa-edit text-action js-edit"
                                        data-name="{{ $dept->name }}"
                                        data-url="{{ route('admin.departments.update', $dept->id) }}"
                                        data-id="{{ $dept->id }}"
                                        data-locked="{{ $dept->is_referenced ? '1' : '0' }}">Ubah</button>

                                    <form method="POST" action="{{ route('admin.departments.toggle-status', $dept) }}"
                                        data-admin-action
                                        data-confirm-title="{{ $dept->is_active ? 'Nonaktifkan' : 'Aktifkan' }} departemen?"
                                        data-confirm-label="{{ $dept->is_active ? 'Nonaktifkan' : 'Aktifkan' }} departemen">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="is_active" value="{{ $dept->is_active ? 0 : 1 }}">
                                        <button class="wa-switch {{ $dept->is_active ? 'is-on' : '' }}"
                                            type="submit"
                                            role="switch"
                                            aria-checked="{{ $dept->is_active ? 'true' : 'false' }}"
                                            aria-label="{{ $dept->is_active ? 'Nonaktifkan' : 'Aktifkan' }} departemen {{ $dept->name }}">
                                            <span aria-hidden="true">{{ $dept->is_active ? 'ON' : 'OFF' }}</span>
                                            <i aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="empty">Tidak ada data yang sesuai.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($departments->total() > 0)
            <div class="wa-pagination table-footer">
                <div class="wa-pager">
                    <span class="wa-pager-summary">Menampilkan {{ $departments->firstItem() }}–{{ $departments->lastItem() }} dari {{ $departments->total() }} departemen</span>
                    @if ($departments->hasPages())
                        {{ $departments->links('work-areas.pagination') }}
                    @endif
                </div>
            </div>
        @endif
    </section>

    <footer class="wa-footer">
        <span>&copy; {{ date('Y') }} SafeTrack. Setiap kepedulian berarti.</span>
        <span>Sistem aktif &middot; Data tersimpan otomatis</span>
    </footer>
</div>

{{-- Modal Tambah Departemen --}}
<dialog id="addModal" class="wa-dialog" aria-labelledby="addTitle" @if($errors->any() && $reopen === 'add') data-reopen @endif>
    <header class="modal-head">
        <h2 id="addTitle">Tambah departemen</h2>
        <button type="button" data-close-dialog aria-label="Tutup">×</button>
    </header>
    <form method="POST" action="{{ route('admin.departments.store') }}" id="addForm"
        novalidate
        data-admin-action
        data-confirm-title="Konfirmasi tambah departemen"
        data-confirm-label="Simpan departemen">
        @csrf
        <input type="hidden" name="_modal" value="add">
        <div class="wa-dialog-body modal-body">
            <label>
                Nama <span>*</span>
                <input name="name" id="addName" required maxlength="90" value="{{ $reopen === 'add' ? old('name') : '' }}" placeholder="Contoh: Logistik dan Gudang">
                <div class="master-error field-error">{{ $reopen === 'add' ? $errors->first('name') : '' }}</div>
            </label>
        </div>
        <footer class="form-actions">
            <button type="button" class="btn ghost" data-close-dialog data-close>Batal</button>
            <button type="submit" class="btn primary btn-primary">Simpan</button>
        </footer>
    </form>
</dialog>

{{-- Modal Ubah Departemen --}}
<dialog id="editModal" class="wa-dialog" aria-labelledby="editTitle" @if($errors->any() && $reopen === 'edit') data-reopen @endif>
    <header class="modal-head">
        <h2 id="editTitle">Ubah departemen</h2>
        <button type="button" data-close-dialog aria-label="Tutup">×</button>
    </header>
    <form method="POST" id="editForm"
        novalidate
        data-admin-action
        data-confirm-title="Konfirmasi ubah departemen"
        data-confirm-label="Simpan perubahan">
        @csrf
        @method('PUT')
        <input type="hidden" name="_modal" value="edit">
        <input type="hidden" name="_edit_id" id="editId" value="{{ $reopen === 'edit' ? $editingId : '' }}">
        <div class="wa-dialog-body modal-body">
            <label>
                Nama <span>*</span>
                <input name="name" id="editName" required maxlength="90" value="{{ $reopen === 'edit' ? old('name') : '' }}" placeholder="Nama departemen">
                <small id="editLocked" style="display:none; color:#64748b; font-weight:400;">Nama dikunci karena sudah digunakan pada data lain.</small>
                <div class="master-error field-error">{{ $reopen === 'edit' ? $errors->first('name') : '' }}</div>
            </label>
        </div>
        <footer class="form-actions">
            <button type="button" class="btn ghost" data-close-dialog data-close>Batal</button>
            <button type="submit" class="btn primary btn-primary">Simpan</button>
        </footer>
    </form>
</dialog>

<div id="toast" role="status" aria-live="polite"></div>
@endsection

@push('modals')
{{-- Modal Konfirmasi Tindakan Admin (Create, Update, Toggle ON/OFF) --}}
<dialog id="admin-confirm" class="wa-dialog wa-confirm" aria-labelledby="confirm-title">
    <header class="modal-head">
        <h2 id="confirm-title">Konfirmasi simpan perubahan</h2>
        <button type="button" data-close-dialog aria-label="Tutup">×</button>
    </header>
    <form id="admin-confirm-form" novalidate>
        <div class="wa-dialog-body modal-body">
            <label>
                Nama petugas Admin <span>*</span>
                <input name="admin_name" required minlength="3" maxlength="100" autocomplete="name" placeholder="Ketik nama petugas Admin">
            </label>
            <label>
                Alasan perubahan <span>*</span>
                <textarea name="action_reason" required minlength="10" maxlength="1000" rows="3" placeholder="Jelaskan alasan perubahan, minimal 10 karakter"></textarea>
            </label>
            <p id="identity-error" class="field-error" role="alert"></p>
        </div>
        <footer class="form-actions">
            <button type="button" class="btn ghost" data-close-dialog data-close>Batal</button>
            <button class="btn primary btn-primary" id="confirm-submit">Simpan perubahan</button>
        </footer>
    </form>
</dialog>
@endpush

@push('scripts')
<script>
(function () {
    const confirmDialog = document.getElementById('admin-confirm');
    const identityForm = document.getElementById('admin-confirm-form');
    const addModal = document.getElementById('addModal');
    const editModal = document.getElementById('editModal');
    const editForm = document.getElementById('editForm');
    const editName = document.getElementById('editName');
    const editLocked = document.getElementById('editLocked');
    const toastEl = document.getElementById('toast');
    let toastTimer = null;
    let pendingForm = null;
    let submitter = null;

    function toast(message) {
        if (!toastEl) return;
        toastEl.textContent = message;
        toastEl.classList.add('visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('visible'), 4200);
    }

    function clearErrors(modal) {
        modal?.querySelectorAll('.master-error').forEach(el => { el.textContent = ''; });
    }

    // Buka dialog Tambah Departemen
    document.getElementById('btnAdd')?.addEventListener('click', () => {
        const addName = document.getElementById('addName');
        if (addName) addName.value = '';
        clearErrors(addModal);
        addModal.showModal();
        addName?.focus();
    });

    // Buka dialog Ubah Departemen
    document.querySelectorAll('.js-edit').forEach(btn => {
        btn.addEventListener('click', () => {
            const locked = btn.dataset.locked === '1';
            editForm.action = btn.dataset.url;
            document.getElementById('editId').value = btn.dataset.id;
            editName.value = btn.dataset.name;
            editName.readOnly = locked;
            editLocked.style.display = locked ? 'block' : 'none';
            clearErrors(editModal);
            editModal.showModal();
            if (!locked) editName.focus();
        });
    });

    // Tutup dialog saat klik tombol [data-close-dialog] atau klik backdrop
    document.addEventListener('click', event => {
        const close = event.target.closest('[data-close-dialog]');
        if (close) {
            close.closest('dialog')?.close();
        }
    });

    document.querySelectorAll('dialog').forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
    });

    // Intersepsi setiap form dengan [data-admin-action] (Tambah, Ubah, Toggle ON/OFF)
    document.addEventListener('submit', event => {
        const form = event.target.closest('[data-admin-action]');
        if (!form) return;

        event.preventDefault();
        if (!form.noValidate && !form.reportValidity()) return;

        pendingForm = form;
        submitter = event.submitter;

        identityForm.reset();
        document.getElementById('identity-error').textContent = '';
        document.getElementById('confirm-title').textContent = form.dataset.confirmTitle || 'Konfirmasi simpan perubahan';
        document.getElementById('confirm-submit').textContent = form.dataset.confirmLabel || 'Simpan perubahan';
        document.getElementById('confirm-submit').disabled = false;

        confirmDialog.showModal();
        identityForm.elements.namedItem('admin_name')?.focus();
    });

    // Submit Konfirmasi Tindakan Admin
    identityForm?.addEventListener('submit', event => {
        event.preventDefault();
        if (!pendingForm) return;

        const name = identityForm.elements.namedItem('admin_name').value.trim();
        const reason = identityForm.elements.namedItem('action_reason').value.trim();

        if (name.length < 3 || reason.length < 10) {
            document.getElementById('identity-error').textContent = 'Isi nama Admin minimal 3 karakter dan alasan minimal 10 karakter.';
            return;
        }

        if (!identityForm.noValidate && !identityForm.reportValidity()) return;

        for (const [key, value] of Object.entries({ admin_name: name, action_reason: reason })) {
            let input = pendingForm.querySelector(`[name="${key}"]`);
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = key;
                input.dataset.identityValue = '';
                pendingForm.append(input);
            }
            input.value = value;
        }

        document.getElementById('confirm-submit').disabled = true;
        if (submitter) submitter.disabled = true;
        HTMLFormElement.prototype.submit.call(pendingForm);
    });

    confirmDialog?.addEventListener('close', () => {
        pendingForm = null;
        submitter?.focus();
    });

    @if (session('success'))
        toast(@json(session('success')));
    @elseif (session('error'))
        toast(@json(session('error')));
    @elseif ($errors->any())
        toast(@json($errors->first()));
    @endif

    @if ($errors->any() && $reopen === 'add')
        addModal?.showModal();
    @elseif ($errors->any() && $reopen === 'edit' && $editingId)
        (function () {
            const src = document.querySelector('.js-edit[data-id="{{ $editingId }}"]');
            if (src) {
                editForm.action = src.dataset.url;
                const locked = src.dataset.locked === '1';
                editName.readOnly = locked;
                editLocked.style.display = locked ? 'block' : 'none';
            }
            editModal?.showModal();
        })();
    @endif
})();
</script>
@endpush
