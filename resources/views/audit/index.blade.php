@extends('layouts.safetrack', ['title' => 'Jejak Audit', 'pageTitle' => 'Jejak Audit'])

@section('content')
    <div class="page-head"><h1>Jejak Audit</h1></div>

    <section class="panel">
        <form class="toolbar filter-toolbar" method="GET" action="{{ route('audit.index') }}" role="search">
            <label class="filter-search">
                <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100"
                    placeholder="Cari pelaku, aktivitas, atau ID" aria-label="Cari pelaku, aktivitas, atau ID">
            </label>
            <select class="filter-select" name="action" aria-label="Jenis aktivitas">
                <option value="">Semua aktivitas</option>
                @foreach ($actions as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['action'] ?? null) === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <input class="filter-select" type="date" name="date" value="{{ $filters['date'] ?? '' }}" aria-label="Tanggal (WIB)">
            <button class="btn primary" type="submit">Terapkan</button>
            <a class="btn" href="{{ route('audit.index') }}">Reset</a>
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Waktu (WIB)</th>
                        <th scope="col">Pelaku</th>
                        <th scope="col">Aktivitas</th>
                        <th scope="col">Data terdampak</th>
                        <th scope="col">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td>{{ \App\Support\IdFormat::dateTime(\Carbon\Carbon::parse($log->created_at, 'UTC')) }}</td>
                            <td>{{ $log->actor_name ?? 'Tidak diketahui' }}</td>
                            <td>{{ $actions[$log->action === 'arsip' ? 'hapus' : $log->action] }}</td>
                            <td>Laporan Bahaya #{{ $log->entity_id }}</td>
                            <td><a class="text-link" href="{{ route('audit.show', $log->id) }}">Detail</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">
                                {{ array_filter($filters, fn ($value) => filled($value)) ? 'Data tidak ditemukan.' : 'Belum ada catatan audit.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($logs->hasPages())
            <nav class="pagination" aria-label="Halaman jejak audit">
                @if ($logs->previousPageUrl())
                    <a href="{{ $logs->previousPageUrl() }}">Sebelumnya</a>
                @endif
                <span>Halaman {{ $logs->currentPage() }} dari {{ $logs->lastPage() }}</span>
                @if ($logs->nextPageUrl())
                    <a href="{{ $logs->nextPageUrl() }}">Berikutnya</a>
                @endif
            </nav>
        @endif
    </section>
@endsection
