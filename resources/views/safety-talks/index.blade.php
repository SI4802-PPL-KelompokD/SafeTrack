@extends('layouts.safetrack')

@section('title', 'Safety Talk')

@section('content')
    <div class="page-head">
        <div>
            <div class="kicker">Aktivitas Keselamatan</div>
            <h1>Safety Talk</h1>
            <p>
                @if ($isAdmin)
                    Verifikasi catatan Safety Talk karyawan dan kelola arsip kegiatan.
                @else
                    Catat kegiatan Safety Talk yang sudah Anda laksanakan. Kegiatan baru dihitung dalam pencapaian SAP setelah diverifikasi HSE.
                @endif
            </p>
        </div>
        @can('create', \App\Models\SafetyTalk::class)
            <a class="btn btn-primary" href="{{ route('safety-talks.create') }}">+ Catat kegiatan</a>
        @endcan
    </div>

    @if ($stats)
        <div class="stats-row">
            <div class="card-stat"><div class="card-stat-label">Total kegiatan</div><div class="card-stat-val">{{ $stats['total'] }}</div></div>
            <div class="card-stat"><div class="card-stat-label">Terverifikasi</div><div class="card-stat-val">{{ $stats['verified'] }}</div></div>
            <div class="card-stat"><div class="card-stat-label">Menunggu verifikasi</div><div class="card-stat-val">{{ $stats['pending'] }}</div></div>
            <div class="card-stat"><div class="card-stat-label">Bulan ini</div><div class="card-stat-val">{{ $stats['this_month'] }}</div></div>
        </div>
    @endif

    <section class="panel">
        @if ($isAdmin)
            <div class="tabs">
                <a class="tab {{ ! $archive ? 'active' : '' }}" href="{{ route('safety-talks.index') }}">Aktif</a>
                <a class="tab {{ $archive ? 'active' : '' }}" href="{{ route('safety-talks.index', ['archive' => 1]) }}">Arsip</a>
            </div>
        @endif

        <form method="GET" action="{{ route('safety-talks.index') }}" class="toolbar">
            @if ($archive)
                <input type="hidden" name="archive" value="1">
            @endif
            <div class="field grow">
                <label for="q">Cari</label>
                <input class="input" id="q" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Cari topik, pelaksana, atau departemen...">
            </div>
            <div class="field">
                <label for="status">Status</label>
                <select class="select" id="status" name="status">
                    <option value="">Semua status</option>
                    <option value="pending" @selected(($filters['status'] ?? null) === 'pending')>Belum Diverifikasi</option>
                    <option value="verified" @selected(($filters['status'] ?? null) === 'verified')>Terverifikasi</option>
                </select>
            </div>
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
                <a class="btn btn-ghost" href="{{ $archive ? route('safety-talks.index', ['archive' => 1]) : route('safety-talks.index') }}">Reset</a>
            </div>
        </form>

        @if ($talks->isEmpty())
            <div class="empty">
                <strong>{{ $archive ? 'Arsip kosong' : 'Belum ada Safety Talk' }}</strong>
                @if (! $archive && ! $isAdmin)
                    Catat kegiatan Safety Talk pertama Anda.
                @endif
            </div>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Topik</th>
                            @if ($isAdmin)
                                <th>Pelaksana</th>
                                <th>Departemen</th>
                            @endif
                            <th>Tanggal</th>
                            <th>Peserta</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($talks as $talk)
                            <tr>
                                <td>
                                    <a class="cell-title" href="{{ route('safety-talks.show', $talk) }}">{{ $talk->topic }}</a>
                                    <div class="muted">{{ $talk->code() }}</div>
                                </td>
                                @if ($isAdmin)
                                    <td>{{ $talk->creator?->name ?? '—' }}</td>
                                    <td>{{ $talk->department?->name ?? '—' }}</td>
                                @endif
                                <td>{{ \App\Support\IdFormat::date($talk->held_at) }}</td>
                                <td>{{ $talk->participants_count }} peserta</td>
                                <td><span class="badge badge-{{ $talk->statusBadge() }}">{{ $talk->statusLabel() }}</span></td>
                                <td style="text-align:right;">
                                    <a class="btn btn-ghost btn-sm" href="{{ route('safety-talks.show', $talk) }}">
                                        {{ $isAdmin && $talk->isPending() ? 'Tinjau' : 'Detail' }}
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="table-foot">
            <span>{{ $talks->total() }} kegiatan</span>
            @include('partials.pager', ['paginator' => $talks])
        </div>
    </section>
@endsection
