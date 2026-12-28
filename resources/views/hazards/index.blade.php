@extends('layouts.safetrack')

@php
    $isMine = $mode === 'mine';
    $pageTitle = $isMine ? 'Laporan Saya' : 'Laporan Bahaya';
    $formAction = $isMine ? route('hazards.mine') : route('hazards.index');
@endphp

@section('title', $pageTitle)

@section('content')
    <div class="page-head">
        <div>
            <div class="kicker">{{ $isMine ? 'Pelaporan Saya' : 'Pelaporan & Tindak Lanjut' }}</div>
            <h1>{{ $pageTitle }}</h1>
            <p>
                @if ($isMine)
                    Semua laporan bahaya yang Anda kirim beserta statusnya, termasuk yang masih menunggu verifikasi atau ditolak.
                @elseif ($isAdmin)
                    Verifikasi laporan dan bukti perbaikan sebelum menutup temuan.
                @else
                    Semua laporan terverifikasi dapat dilihat dan ditangani bersama.
                @endif
            </p>
        </div>
        @can('create', \App\Models\HazardReport::class)
            <a class="btn btn-primary" href="{{ route('hazards.create') }}">+ Buat laporan</a>
        @endcan
    </div>

    <section class="panel">
        @if (! $isMine && $isAdmin)
            <div class="tabs">
                <a class="tab {{ ! $archive ? 'active' : '' }}" href="{{ route('hazards.index') }}">Laporan aktif</a>
                <a class="tab {{ $archive ? 'active' : '' }}" href="{{ route('hazards.index', ['archive' => 1]) }}">Arsip</a>
            </div>
        @endif

        <form method="GET" action="{{ $formAction }}" class="toolbar">
            @if ($archive)
                <input type="hidden" name="archive" value="1">
            @endif
            <div class="field grow">
                <label for="q">Cari</label>
                <input class="input" id="q" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Cari laporan...">
            </div>
            <div class="field">
                <label for="status">Status</label>
                <select class="select" id="status" name="status">
                    <option value="">Semua status</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? null) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @unless ($isMine)
                <div class="field">
                    <label for="department_id">Departemen</label>
                    <select class="select" id="department_id" name="department_id">
                        <option value="">Semua departemen</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}" @selected((string) ($filters['department_id'] ?? '') === (string) $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endunless
            <div class="field">
                <label for="from">Dari tanggal</label>
                <input class="input" id="from" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
            </div>
            <div class="field">
                <label for="to">Sampai tanggal</label>
                <input class="input" id="to" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
            </div>
            <div style="display:flex;gap:8px;">
                <button class="btn btn-primary" type="submit">Terapkan</button>
                <a class="btn btn-ghost" href="{{ $archive ? route('hazards.index', ['archive' => 1]) : $formAction }}">Reset</a>
            </div>
        </form>

        @if ($reports->isEmpty())
            <div class="empty">
                @if ($isMine)
                    <strong>Anda belum membuat laporan</strong>
                    Laporan bahaya yang Anda kirim akan tampil di sini.
                    <div style="margin-top:14px;"><a class="btn btn-primary" href="{{ route('hazards.create') }}">+ Buat laporan</a></div>
                @else
                    <strong>Belum ada laporan</strong>
                    Laporan Hazard Report akan tampil di sini.
                @endif
            </div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Laporan &amp; lokasi</th>
                            @unless ($isMine)
                                <th>Pelapor</th>
                            @endunless
                            <th>Risiko</th>
                            <th>Penanganan</th>
                            <th>Status</th>
                            <th>Tanggal</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reports as $report)
                            <tr>
                                <td>
                                    <a class="cell-title" href="{{ route('hazards.show', $report) }}">{{ $report->title }}</a>
                                    <div class="muted">{{ $report->code() }} · {{ $report->location }}</div>
                                    @if ($isAdmin && ! $isMine && $archive)
                                        <small class="muted">Alasan dihapus: {{ $report->deletion_reason }}</small>
                                    @endif
                                </td>
                                @unless ($isMine)
                                    <td>
                                        {{ $report->reporter?->name ?? '—' }}
                                        <div class="muted">{{ $report->reporterDepartment?->name ?? '—' }}</div>
                                    </td>
                                @endunless
                                <td><span class="badge badge-{{ $report->riskBadge() }}">{{ $report->riskLabel() }}</span></td>
                                <td>{{ $report->repairPic?->name ?? '—' }}</td>
                                <td>
                                    @php($showPendingBadge = $report->has_pending_resolution && ! $isAdmin)
                                    <span class="badge badge-{{ $report->statusBadge($showPendingBadge) }}">{{ $report->statusLabel($showPendingBadge) }}</span>
                                    @if ($report->status === \App\Models\HazardReport::STATUS_REJECTED && $report->verification_notes)
                                        <div class="muted" style="margin-top:4px;">Alasan: {{ \Illuminate\Support\Str::limit($report->verification_notes, 80) }}</div>
                                    @endif
                                </td>
                                <td>{{ \App\Support\IdFormat::date($report->reported_at) }}</td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                        <a class="text-link"
                                           dusk="report-detail-{{ $report->id }}"
                                           href="{{ route('hazards.show', $report) }}"
                                           aria-label="Lihat Detail {{ $report->title }}">
                                            Lihat Detail
                                        </a>

                                        @if ($isAdmin && ! $isMine)
                                            @if (! $archive)
                                                <button
                                                    type="button"
                                                    class="link-button danger"
                                                    dusk="delete-report-{{ $report->id }}"
                                                    data-action="{{ route('hazards.destroy', $report) }}"
                                                    data-title="{{ $report->title }}"
                                                    onclick="openDeleteModal(this)">
                                                    Hapus
                                                </button>
                                            @else
                                                <button
                                                    type="button"
                                                    class="link-button"
                                                    dusk="restore-report-{{ $report->id }}"
                                                    data-action="{{ route('hazards.restore', $report) }}"
                                                    data-title="{{ $report->title }}"
                                                    onclick="openRestoreModal(this)">
                                                    Pulihkan
                                                </button>
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="table-foot">
            <span>
                {{ $reports->total() }} laporan
                @if ($isMine)
                    · hanya laporan Anda
                @elseif ($isAdmin)
                    · {{ $archive ? 'arsip' : 'semua laporan aktif' }}
                @else
                    · laporan Anda dan laporan terverifikasi
                @endif
            </span>
            @include('partials.pager', ['paginator' => $reports])
        </div>
    </section>
@endsection

@push('modals')
    {{-- Modal Hapus Laporan --}}
    <div class="modal-layer" id="deleteModal" style="display: none;">
        <section class="modal" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
            <header>
                <h2 id="deleteModalTitle">Hapus laporan bahaya</h2>
                <button type="button" aria-label="Tutup modal" onclick="closeDeleteModal()">×</button>
            </header>
            <div class="modal-body">
                <p>
                    Anda akan menghapus laporan:
                    <strong id="deleteReportTitle"></strong>
                </p>
                <form id="deleteForm" method="POST">
                    @csrf
                    @method('DELETE')
                    <div>
                        <label for="deleteReason" style="display: block; font-weight: bold; margin-bottom: 8px;">
                            Alasan penghapusan *
                        </label>
                        <textarea
                            name="deletion_reason"
                            id="deleteReason"
                            required
                            maxlength="1000"
                            rows="4"
                            placeholder="Masukkan alasan penghapusan laporan"
                            style="width: 100%; min-height: 90px; padding: 10px; border: 1px solid #ccc; border-radius: 6px; box-sizing: border-box; resize: vertical;"></textarea>
                    </div>
                    <div style="display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px;">
                        <button type="button" class="btn" dusk="cancel-delete" onclick="closeDeleteModal()">
                            Batal
                        </button>
                        <button type="submit" class="btn danger" dusk="confirm-delete">
                            Hapus
                        </button>
                    </div>
                </form>
            </div>
        </section>
    </div>

    {{-- Modal Pulihkan Laporan --}}
    <div class="modal-layer" id="restoreModal" style="display: none;">
        <section class="modal" role="dialog" aria-modal="true" aria-labelledby="restoreModalTitle">
            <header>
                <h2 id="restoreModalTitle">Pulihkan laporan bahaya</h2>
                <button type="button" aria-label="Tutup modal" onclick="closeRestoreModal()">×</button>
            </header>
            <div class="modal-body">
                <p>
                    Anda akan memulihkan laporan:
                    <strong id="restoreReportTitle"></strong>
                </p>
                <p>Laporan akan kembali ke daftar aktif.</p>
                <form id="restoreForm" method="POST">
                    @csrf
                    @method('PATCH')
                    <div style="display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px;">
                        <button type="button" class="btn" dusk="cancel-restore" onclick="closeRestoreModal()">
                            Batal
                        </button>
                        <button type="submit" class="btn primary" dusk="confirm-restore">
                            Pulihkan
                        </button>
                    </div>
                </form>
            </div>
        </section>
    </div>
@endpush

@push('scripts')
    <script>
        function openDeleteModal(button) {
            const modal = document.getElementById('deleteModal');
            const form = document.getElementById('deleteForm');
            const title = document.getElementById('deleteReportTitle');
            const reason = document.getElementById('deleteReason');

            form.action = button.dataset.action;
            title.textContent = button.dataset.title;
            reason.value = '';

            modal.style.display = 'flex';
        }

        function closeDeleteModal() {
            const modal = document.getElementById('deleteModal');
            const form = document.getElementById('deleteForm');
            const reason = document.getElementById('deleteReason');

            modal.style.display = 'none';
            form.action = '';
            reason.value = '';
        }

        function openRestoreModal(button) {
            const modal = document.getElementById('restoreModal');
            const form = document.getElementById('restoreForm');
            const title = document.getElementById('restoreReportTitle');

            form.action = button.dataset.action;
            title.textContent = button.dataset.title;

            modal.style.display = 'flex';
        }

        function closeRestoreModal() {
            const modal = document.getElementById('restoreModal');
            const form = document.getElementById('restoreForm');

            modal.style.display = 'none';
            form.action = '';
        }

        document.getElementById('deleteModal')?.addEventListener('click', function (event) {
            if (event.target === this) {
                closeDeleteModal();
            }
        });

        document.getElementById('restoreModal')?.addEventListener('click', function (event) {
            if (event.target === this) {
                closeRestoreModal();
            }
        });
    </script>
@endpush
