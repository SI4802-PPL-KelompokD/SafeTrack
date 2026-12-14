@extends('layouts.safetrack', [
    'title' => 'Aturan Konversi Poin dan Reward',
    'pageTitle' => 'Aturan Konversi Poin dan Reward',
])

@push('styles')
    <style>
        .conversion-rules [hidden], .conversion-dialog [hidden] { display: none !important; }
        .conversion-rules .panel-head { flex-wrap: wrap; }
        .conversion-rules .rule-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .conversion-rules .rule-list-message { padding: 22px; text-align: center; color: var(--muted); }
        .conversion-rules .rule-list-message p { margin: 0 0 10px; }
        .conversion-dialog { margin: auto; padding: 0; border: 0; width: min(500px, calc(100% - 32px)); }
        .conversion-dialog::backdrop { background: #0f172a99; backdrop-filter: blur(3px); }
        .conversion-dialog .rule-field { display: grid; gap: 6px; margin-bottom: 16px; font-weight: 600; }
        .conversion-dialog input { width: 100%; padding: 10px 12px; border: 1px solid var(--border); border-radius: 7px; }
        .conversion-dialog input[aria-invalid="true"] { border-color: #b42318; }
        .conversion-dialog .field-error { font-weight: 500; }
    </style>
@endpush

@section('content')
<div class="conversion-rules" dusk="aturan-konversi-page">
    <div class="page-head">
        <h1>Aturan Konversi Poin dan Reward</h1>
    </div>

    <div class="alert success" role="status" data-rule-success dusk="aturan-konversi-success" hidden></div>
    <noscript>
        <p class="alert error">Aktifkan JavaScript untuk mengelola aturan konversi.</p>
    </noscript>

    @foreach ([
        'reward' => ['title' => 'Reward Non-HSE', 'threshold' => 'Ambang Poin Reward'],
        'target-hse' => ['title' => 'Target HSE', 'threshold' => 'Ambang Pemenuhan Target'],
    ] as $type => $section)
        <section class="panel" aria-labelledby="{{ $type }}-heading" aria-busy="true"
            data-rule-section="{{ $type }}" data-endpoint="{{ route('sap.aturan-konversi.'.$type.'.index') }}"
            data-title="{{ $section['title'] }}" data-threshold-label="{{ $section['threshold'] }}">
            <div class="panel-head">
                <h2 id="{{ $type }}-heading">{{ $section['title'] }}</h2>
                <button type="button" class="btn primary" data-add-rule dusk="{{ $type }}-add" disabled>
                    Tambah {{ $section['title'] }}
                </button>
            </div>

            <div class="table-wrap">
                <table dusk="{{ $type }}-table" aria-labelledby="{{ $type }}-heading">
                    <thead>
                        <tr>
                            @if ($type === 'reward')
                                <th scope="col">Nama Reward</th>
                            @endif
                            <th scope="col">{{ $section['threshold'] }}</th>
                            <th scope="col">Status</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody data-rule-rows></tbody>
                </table>
            </div>

            <div class="rule-list-message" data-list-message>
                <p role="status" data-list-status dusk="{{ $type }}-list-status">Memuat aturan…</p>
                <button type="button" class="btn secondary" data-retry-list hidden>Muat ulang</button>
            </div>

            <template data-rule-row>
                <tr>
                    @if ($type === 'reward')
                        <td><strong data-rule-name></strong></td>
                    @endif
                    <td data-rule-points></td>
                    <td><span class="badge" data-rule-status></span></td>
                    <td>
                        <div class="rule-actions">
                            <button type="button" class="btn secondary" data-edit-rule dusk="{{ $type }}-edit">Ubah</button>
                            <button type="button" class="btn danger" data-delete-rule dusk="{{ $type }}-delete">Hapus</button>
                        </div>
                    </td>
                </tr>
            </template>
        </section>
    @endforeach
</div>
@endsection

@push('modals')
<dialog class="modal conversion-dialog" id="rule-editor" aria-labelledby="rule-editor-title" dusk="rule-editor">
    <header>
        <h2 id="rule-editor-title"></h2>
        <button type="button" data-close-dialog aria-label="Tutup">×</button>
    </header>
    <form method="POST" novalidate dusk="rule-form">
        <div class="modal-body">
            <p class="alert error" role="alert" data-form-message dusk="rule-form-error" hidden></p>
            <label class="rule-field" data-reward-name-field>
                <span>Nama Reward</span>
                <input name="name" maxlength="100" required aria-describedby="rule-name-error" dusk="rule-name">
                <small id="rule-name-error" class="field-error" role="alert" dusk="rule-name-error" hidden></small>
            </label>
            <label class="rule-field">
                <span data-threshold-label></span>
                <input name="required_points" inputmode="numeric" required aria-describedby="rule-points-error" data-rule-threshold dusk="rule-threshold">
                <small id="rule-points-error" class="field-error" role="alert" dusk="rule-threshold-error" hidden></small>
            </label>
            <div class="confirm-dialog-actions">
                <button type="button" class="btn secondary" data-close-dialog dusk="rule-cancel">Batal</button>
                <button type="submit" class="btn primary" dusk="rule-save">Simpan</button>
            </div>
        </div>
    </form>
</dialog>

<dialog class="modal conversion-dialog" id="rule-delete" aria-labelledby="rule-delete-title" dusk="rule-delete-dialog">
    <header>
        <h2 id="rule-delete-title">Hapus aturan?</h2>
        <button type="button" data-close-dialog aria-label="Tutup">×</button>
    </header>
    <form method="POST">
        <div class="modal-body">
            <div class="confirm-dialog-copy">
                <span class="confirm-dialog-icon" aria-hidden="true">!</span>
                <div>
                    <p>Aturan berikut akan dihapus.</p>
                    <strong data-delete-label></strong>
                </div>
            </div>
            <p class="alert error" role="alert" data-form-message dusk="rule-delete-error" hidden></p>
            <div class="confirm-dialog-actions">
                <button type="button" class="btn secondary" data-close-dialog autofocus dusk="rule-delete-cancel">Batal</button>
                <button type="submit" class="btn danger" dusk="rule-delete-confirm">Konfirmasi Hapus</button>
            </div>
        </div>
    </form>
</dialog>
@endpush

@push('scripts')
    @vite('resources/js/aturan-konversi.js')
@endpush
