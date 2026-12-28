@extends('layouts.safetrack', [
    'title' => 'Ekspor Laporan',
    'pageTitle' => 'Ekspor Laporan',
    'inlineValidationErrors' => true,
])

@section('content')
@php
    $activeTypeMeta = $types[$selectedType];
@endphp

<style>
    .exp-page {
        max-width: 1240px;
        margin: 0 auto;
        font-family: 'Plus Jakarta Sans', 'Segoe UI', system-ui, -apple-system, sans-serif;
    }
    .exp-header {
        margin-bottom: 22px;
    }
    .exp-eyebrow {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.1em;
        text-transform: uppercase;
        color: #64748b;
        margin-bottom: 4px;
    }
    .exp-title {
        font-size: 28px;
        font-weight: 800;
        color: #0f172a;
        letter-spacing: -0.02em;
        margin: 0 0 6px;
        line-height: 1.2;
    }
    .exp-subtitle {
        font-size: 14px;
        color: #64748b;
        margin: 0;
    }

    /* 3-Step Indicator */
    .exp-steps {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 16px;
        margin-bottom: 22px;
    }
    .exp-step {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 10px 4px 12px;
        border-bottom: 1.5px solid #e2e8f0;
        font-size: 13px;
        font-weight: 500;
        color: #64748b;
    }
    .exp-step-num {
        width: 24px;
        height: 24px;
        border-radius: 999px;
        background: #f1f5f9;
        color: #475569;
        font-size: 12px;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .exp-step.active {
        color: #0f172a;
        font-weight: 600;
        border-bottom-color: #cbd5e1;
    }

    /* Alerts */
    .exp-alert {
        border-radius: 10px;
        padding: 13px 16px;
        margin-bottom: 18px;
        font-size: 13.5px;
        line-height: 1.5;
    }
    .exp-alert strong {
        display: block;
        font-size: 14px;
        margin-bottom: 2px;
    }
    .exp-alert.warning {
        background: #fffbeb;
        border: 1px solid #fcd34d;
        color: #92400e;
    }
    .exp-alert.danger {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #991b1b;
    }

    /* Cards */
    .exp-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        margin-bottom: 20px;
        overflow: hidden;
    }
    .exp-card-body {
        padding: 24px 26px;
    }
    .exp-card-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 22px;
    }
    .exp-card-title {
        font-size: 17px;
        font-weight: 700;
        color: #0f172a;
        margin: 0 0 3px;
    }
    .exp-card-sub {
        font-size: 12.5px;
        color: #64748b;
        margin: 0;
    }
    .exp-format-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 11px;
        border-radius: 6px;
        background: #fef3c7;
        color: #b45309;
        font-size: 11.5px;
        font-weight: 700;
        white-space: nowrap;
    }
    .exp-format-pill::before {
        content: '';
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #d97706;
    }

    /* Form Grid */
    .exp-form-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px 20px;
    }
    .exp-field {
        display: flex;
        flex-direction: column;
        gap: 7px;
    }
    .exp-label {
        font-size: 12.5px;
        font-weight: 600;
        color: #334155;
    }
    .exp-control {
        width: 100%;
        height: 44px;
        padding: 0 14px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        font-family: inherit;
        font-size: 14px;
        color: #0f172a;
        background: #ffffff;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .exp-control:focus {
        outline: none;
        border-color: #0f2a4a;
        box-shadow: 0 0 0 3px rgba(15, 42, 74, 0.1);
    }

    /* Form Footer */
    .exp-form-footer {
        margin-top: 22px;
        padding-top: 16px;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }
    .exp-footnote {
        font-size: 12px;
        color: #94a3b8;
    }
    .exp-actions {
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .exp-btn-download {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 11px 22px;
        border: none;
        border-radius: 8px;
        background: #0f2a4a;
        color: #ffffff;
        font-family: inherit;
        font-size: 13.5px;
        font-weight: 700;
        cursor: pointer;
        transition: background 0.15s ease;
    }
    .exp-btn-download:hover:not(:disabled) {
        background: #1a3b63;
    }
    .exp-btn-download:disabled {
        background: #94a3b8;
        cursor: not-allowed;
        opacity: 0.78;
    }
    .exp-btn-reset {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 10px 15px;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        background: #ffffff;
        color: #475569;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        transition: background 0.15s ease, color 0.15s ease;
    }
    .exp-btn-reset:hover {
        background: #f8fafc;
        color: #0f172a;
    }

    /* Preview Table */
    .exp-preview-head {
        padding: 20px 26px 14px;
    }
    .exp-table-wrap {
        width: 100%;
        overflow-x: auto;
    }
    .exp-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }
    .exp-table th {
        text-align: left;
        padding: 11px 16px;
        background: #f8fafc;
        border-top: 1px solid #f1f5f9;
        border-bottom: 1px solid #e2e8f0;
        font-size: 12px;
        font-weight: 600;
        color: #64748b;
        white-space: nowrap;
    }
    .exp-table th:first-child,
    .exp-table td:first-child {
        padding-left: 26px;
    }
    .exp-table th:last-child,
    .exp-table td:last-child {
        padding-right: 26px;
    }
    .exp-table td {
        padding: 13px 16px;
        border-bottom: 1px solid #f1f5f9;
        color: #334155;
        vertical-align: top;
        max-width: 240px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .exp-table tbody tr:last-child td {
        border-bottom: none;
    }
    .exp-table tbody tr:hover td {
        background: #f8fafc;
    }
    .exp-empty {
        padding: 20px 26px 24px;
        font-size: 13.5px;
        color: #64748b;
    }

    @media (max-width: 768px) {
        .exp-steps,
        .exp-form-grid {
            grid-template-columns: 1fr;
        }
        .exp-card-body {
            padding: 18px;
        }
    }
</style>

<div class="exp-page">
    <header class="exp-header">
        <div class="exp-eyebrow">Laporan &amp; Data</div>
        <h1 class="exp-title">Ekspor laporan</h1>
        <p class="exp-subtitle">Unduh rekap sesuai periode dan kebutuhan tim dalam format Excel.</p>
    </header>

    {{-- 3-Step Indicator --}}
    <div class="exp-steps" aria-label="Langkah ekspor laporan">
        <div class="exp-step active">
            <span class="exp-step-num">1</span>
            <span>Pilih data</span>
        </div>
        <div class="exp-step active">
            <span class="exp-step-num">2</span>
            <span>Tentukan filter</span>
        </div>
        <div class="exp-step active">
            <span class="exp-step-num">3</span>
            <span>Periksa &amp; unduh</span>
        </div>
    </div>

    @php
        $hasFilterError = $errors->any() || ! empty($dateError);
        $isEmptyResult = ! $hasFilterError && $matchingCount === 0;
        $cannotExport = $hasFilterError || $matchingCount === 0;
    @endphp

    {{-- Validasi Input Filter (Format Filter Salah / Tanggal Terbalik) --}}
    @if ($hasFilterError)
        <div class="exp-alert danger" role="alert" data-export-validation-error>
            <strong>Peringatan: Format Filter Tidak Valid</strong>
            <span>{{ $dateError ?? $errors->first() }} Perbaiki filter terlebih dahulu sebelum mengunduh file Excel (.xlsx).</span>
        </div>
    @endif

    {{-- Alur Alternatif 4': Pemberitahuan Data Kosong (0 Baris) --}}
    @if (session('export_empty') || $isEmptyResult)
        <div class="exp-alert warning" role="alert" data-export-empty>
            <strong>Peringatan: Tidak Ada Data Sesuai Filter (0 Baris)</strong>
            <span>{{ session('export_empty') ?? 'Tidak ada data yang sesuai dengan filter yang dipilih (0 baris). File Excel (.xlsx) tidak dapat diekspor.' }}</span>
        </div>
    @endif

    {{-- Alur Alternatif 5': Pesan Kesalahan Pembuatan File / Sistem --}}
    @if (session('export_error'))
        <div class="exp-alert danger" role="alert" data-export-error>
            <strong>Gagal Membuat File Excel</strong>
            <span>{{ session('export_error') }}</span>
        </div>
    @endif

    {{-- Card Utama: Siapkan laporan Anda --}}
    <section class="exp-card">
        <div class="exp-card-body">
            <div class="exp-card-head">
                <div>
                    <h2 class="exp-card-title">Siapkan laporan Anda</h2>
                    <p class="exp-card-sub">Filter diterapkan pada pratinjau dan file yang diunduh.</p>
                </div>
                <span class="exp-format-pill">Format .xlsx</span>
            </div>

            <form id="exportForm" method="POST" action="{{ route('admin.exports.download') }}">
                @csrf
                <div class="exp-form-grid">
                    <div class="exp-field">
                        <label for="data_type" class="exp-label">Jenis data</label>
                        <select id="data_type" name="data_type" class="exp-control">
                            @foreach ($types as $typeKey => $meta)
                                <option value="{{ $typeKey }}" @selected(old('data_type', $selectedType) === $typeKey)>
                                    {{ $meta['short_label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="exp-field">
                        <label for="department_id" class="exp-label">Departemen</label>
                        <select id="department_id" name="department_id" class="exp-control">
                            <option value="">Semua departemen</option>
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}" @selected((string) old('department_id', $filters['department_id']) === (string) $department->id)>
                                    {{ $department->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="exp-field">
                        <label for="start_date" class="exp-label">Dari tanggal</label>
                        <input type="date"
                               id="start_date"
                               name="start_date"
                               value="{{ old('start_date', $filters['start_date']) }}"
                               class="exp-control">
                    </div>

                    <div class="exp-field">
                        <label for="end_date" class="exp-label">Sampai tanggal</label>
                        <input type="date"
                               id="end_date"
                               name="end_date"
                               value="{{ old('end_date', $filters['end_date']) }}"
                               class="exp-control">
                    </div>

                    <div class="exp-field">
                        <label for="status" class="exp-label">Status</label>
                        <select id="status" name="status" class="exp-control">
                            <option value="">Semua status</option>
                            @foreach ($activeTypeMeta['statuses'] as $statusKey => $statusLabel)
                                <option value="{{ $statusKey }}" @selected((string) old('status', $filters['status']) === (string) $statusKey)>
                                    {{ $statusLabel }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="exp-form-footer">
                    <span class="exp-footnote">Data yang diarsipkan tidak disertakan dalam ekspor.</span>
                    <div class="exp-actions">
                        @if ($filters['start_date'] || $filters['end_date'] || $filters['department_id'] || $filters['status'])
                            <a href="{{ route('admin.exports.index', ['data_type' => $selectedType]) }}" id="btnResetFilter" class="exp-btn-reset">
                                Reset filter
                            </a>
                        @endif
                        <button type="submit"
                                id="btnExportXlsx"
                                class="exp-btn-download"
                                @disabled($cannotExport)
                                aria-disabled="{{ $cannotExport ? 'true' : 'false' }}"
                                @if ($cannotExport)
                                    title="Ekspor tidak dapat dilakukan karena format filter tidak valid atau data berjumlah 0 baris."
                                @endif>
                            Unduh Excel &middot; <span data-matching-count>{{ $matchingCount }}</span> baris
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </section>

    {{-- Card Pratinjau (maksimal 5 baris) --}}
    <section class="exp-card" data-export-preview>
        <div class="exp-preview-head">
            <h2 class="exp-card-title">Pratinjau {{ $activeTypeMeta['short_label'] }}</h2>
            <p class="exp-card-sub">{{ $matchingCount }} baris sesuai filter &middot; ditampilkan maksimal 5 baris</p>
        </div>

        <div class="exp-table-wrap">
            <table class="exp-table">
                @if (! empty($previewHeaders))
                    <thead>
                        <tr>
                            @foreach ($previewHeaders as $header)
                                <th>{{ $header }}</th>
                            @endforeach
                        </tr>
                    </thead>
                @endif
                <tbody>
                    @forelse ($previewRows as $row)
                        <tr>
                            @foreach ($row as $cell)
                                <td title="{{ $cell }}">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ max(1, count($previewHeaders)) }}" class="exp-empty" style="white-space:normal;max-width:none;">
                                Tidak ada data sesuai filter. Coba ubah periode, departemen, atau status.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const EXPORT_INDEX_URL = @json(route('admin.exports.index'));

    function refreshPreview(resetStatus = false) {
        const params = new URLSearchParams();
        ['data_type', 'start_date', 'end_date', 'department_id', 'status'].forEach((id) => {
            if (resetStatus && id === 'status') return;
            const el = document.getElementById(id);
            if (el && el.value !== '') {
                params.set(id, el.value);
            }
        });
        window.location.href = EXPORT_INDEX_URL + (params.toString() ? '?' + params.toString() : '');
    }

    document.getElementById('data_type')?.addEventListener('change', () => refreshPreview(true));
    document.getElementById('department_id')?.addEventListener('change', () => refreshPreview(false));
    document.getElementById('start_date')?.addEventListener('change', () => refreshPreview(false));
    document.getElementById('end_date')?.addEventListener('change', () => refreshPreview(false));
    document.getElementById('status')?.addEventListener('change', () => refreshPreview(false));
})();
</script>
@endpush
