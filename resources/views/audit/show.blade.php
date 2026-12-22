@extends('layouts.safetrack', ['title' => 'Detail Jejak Audit', 'pageTitle' => 'Detail Jejak Audit'])

@section('content')
    <div class="page-head">
        <h1>Detail Jejak Audit</h1>
        <a class="btn" href="{{ route('audit.index') }}">Kembali</a>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2>{{ $actions[$log->action === 'arsip' ? 'hapus' : $log->action] }} Laporan Bahaya #{{ $log->entity_id }}</h2>
                <p>{{ $log->actor_name ?? 'Tidak diketahui' }} · {{ \App\Support\IdFormat::dateTime(\Carbon\Carbon::parse($log->created_at, 'UTC')) }} WIB</p>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Kolom</th>
                        <th scope="col">Sebelum</th>
                        <th scope="col">Sesudah</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (array_keys($before + $after) as $key)
                        @continue(array_key_exists($key, $before) && array_key_exists($key, $after) && $before[$key] === $after[$key])
                        <tr>
                            <th scope="row">{{ ucfirst(str_replace('_', ' ', $key)) }}</th>
                            @foreach ([$before[$key] ?? null, $after[$key] ?? null] as $value)
                                <td style="white-space: pre-wrap; overflow-wrap: anywhere">{{ match (true) {
                                    $value === null => '—',
                                    $key === 'status' && is_string($value) => \App\Models\HazardReport::STATUS_LABELS[$value] ?? $value,
                                    is_string($value) => $value,
                                    default => json_encode($value, JSON_UNESCAPED_UNICODE),
                                } }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
