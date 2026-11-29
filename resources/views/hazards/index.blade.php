@extends('layouts.safetrack')

@php
    $isMine = $mode === 'mine';
    $pageTitle = $isMine ? 'Laporan Saya' : 'Daftar Pelaporan';
    $listRoute = $isMine ? 'hazards.mine' : 'hazards.index';
    $formAction = route($listRoute);
    $searchTerm = $filters['q'] ?? '';
    $filterFields = $isMine ? ['status', 'from', 'to'] : ['status', 'department_id', 'from', 'to'];
    $activeFilters = collect($filters)->only($filterFields)->filter(fn ($value) => filled($value));
    $activeFilterCount = $activeFilters->count();
    $resetFilterUrl = route($listRoute, array_filter(['q' => $searchTerm, 'archive' => $archive ? 1 : null], fn ($value) => filled($value)));
@endphp

@section('title', $pageTitle)

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/hazard-detail.css') }}">
@endpush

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
                    Laporan yang belum selesai dan dapat dilihat sesuai hak akses Anda.
                @endif
                        </p>
        </div>

        <a href="{{ route('hazards.create') }}" class="btn btn-primary">
            + Buat Laporan
        </a>
    </div>

    <section class="panel hazard-list">
        @if (! $isMine && $isAdmin)
            <div class="tabs">
                <a class="tab {{ ! $archive ? 'active' : '' }}" href="{{ route('hazards.index') }}">Laporan aktif</a>
                <a class="tab {{ $archive ? 'active' : '' }}" href="{{ route('hazards.index', ['archive' => 1]) }}">Arsip</a>
            </div>
        @endif

        <div class="hazard-list-controls">
            <form method="GET" action="{{ $formAction }}" class="hazard-report-search" role="search" aria-label="Pencarian laporan">
                @if ($archive)
                    <input type="hidden" name="archive" value="1">
                @endif
                @foreach ($activeFilters as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
                <input id="q" type="search" name="q" value="{{ $searchTerm }}" placeholder="Cari laporan..." aria-label="Cari laporan">
                <button type="submit" aria-label="Cari" title="Cari">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                        <circle cx="10.5" cy="10.5" r="5.5"/><path d="m15 15 4 4"/>
                    </svg>
                </button>
            </form>

            <details class="hazard-filters" @if ($errors->hasAny($filterFields)) open @endif>
                <summary class="btn hazard-filter-toggle" title="Filter laporan"
                         aria-label="{{ $activeFilterCount ? 'Filter laporan, '.$activeFilterCount.' aktif' : 'Filter laporan' }}">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 5h18l-7 8v5l-4 2v-7L3 5z"/>
                    </svg>
                    @if ($activeFilterCount)
                        <span class="hazard-filter-count" aria-hidden="true">{{ $activeFilterCount }}</span>
                    @endif
                </summary>

                <form method="GET" action="{{ $formAction }}" class="hazard-filter-form" aria-label="Filter laporan">
                    @if ($archive)
                        <input type="hidden" name="archive" value="1">
                    @endif
                    @if (filled($searchTerm))
                        <input type="hidden" name="q" value="{{ $searchTerm }}">
                    @endif
                    <div class="hazard-filter-fields">
                        <div class="hazard-filter-field">
                            <label for="status">Status</label>
                            <select id="status" name="status">
                                <option value="">Semua status</option>
                                @foreach ($statuses as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters['status'] ?? null) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @unless ($isMine)
                            <div class="hazard-filter-field">
                                <label for="department_id">Departemen</label>
                                <select id="department_id" name="department_id">
                                    <option value="">Semua departemen</option>
                                    @foreach ($departments as $department)
                                        <option value="{{ $department->id }}" @selected((string) ($filters['department_id'] ?? '') === (string) $department->id)>{{ $department->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endunless
                        <div class="hazard-filter-field">
                            <label for="from">Dari tanggal</label>
                            <input id="from" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
                        </div>
                        <div class="hazard-filter-field">
                            <label for="to">Sampai tanggal</label>
                            <input id="to" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
                        </div>
                    </div>
                    <div class="hazard-filter-actions">
                        <a class="btn" href="{{ $resetFilterUrl }}">Reset</a>
                        <button class="btn primary" type="submit">Terapkan</button>
                    </div>
                </form>
            </details>
        </div>

        @if ($reports->isEmpty())
            <div class="empty">
                @if ($isMine)
                    <strong>Anda belum membuat laporan</strong>
                    Laporan bahaya yang Anda kirim akan tampil di sini.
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
                            <th scope="col">Laporan &amp; lokasi</th>
                            @unless ($isMine)
                                <th scope="col">Pelapor</th>
                            @endunless
                            <th scope="col">Risiko</th>
                            <th scope="col">Penanganan</th>
                            <th scope="col">Status</th>
                            <th scope="col">Tanggal</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reports as $report)
                            <tr>
                                <td>
                                    <a class="cell-title" href="{{ route('hazards.show', $report) }}">{{ $report->title }}</a>
                                    <small>{{ $report->code() }} · {{ $report->location }} · {{ $report->photos_count }} foto</small>
                                    <small>{{ \Illuminate\Support\Str::limit($report->description, 100) }}</small>
                                </td>
                                @unless ($isMine)
                                    <td>
                                        {{ $report->reporter?->name ?? '—' }}
                                        <div class="muted">{{ $report->reporterDepartment?->name ?? '—' }}</div>
                                    </td>
                                @endunless
                                <td><span class="badge {{ $report->riskBadge() }}">{{ $report->riskLabel() }}</span></td>
                                <td>
                                    {{ $report->repairDepartment?->name ?? 'Belum ditetapkan' }}
                                    @if ($report->repairPic)
                                        <small>{{ $report->repairPic->name }}</small>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ $report->statusBadge($report->has_pending_resolution) }}">{{ $report->statusLabel($report->has_pending_resolution) }}</span>
                                    @if ($report->status === \App\Models\HazardReport::STATUS_REJECTED && $report->verification_notes)
                                        <div class="muted" style="margin-top:4px;">Alasan: {{ \Illuminate\Support\Str::limit($report->verification_notes, 80) }}</div>
                                    @endif
                                </td>
                                <td>{{ \App\Support\IdFormat::date($report->reported_at) }}</td>
                                <td><a class="text-link" dusk="report-detail-{{ $report->id }}" href="{{ route('hazards.show', $report) }}" aria-label="Lihat Detail {{ $report->title }}">Lihat Detail</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($reports->total() > 0)
            <footer class="hazard-list-footer">
                <span>{{ $reports->total() }} laporan</span>
                @include('partials.pager', ['paginator' => $reports])
            </footer>
        @endif
    </section>
@endsection 
