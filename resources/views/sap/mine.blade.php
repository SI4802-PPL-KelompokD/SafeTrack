@extends('layouts.safetrack', ['title' => 'Pencapaian SAP Saya', 'pageTitle' => 'Pencapaian SAP'])

@section('content')
<header class="page-head">
    <div>
        <span class="eyebrow">KINERJA KESELAMATAN</span>
        @if ($userIsHse)
            <h1>Target bulanan HSE</h1>
            <p>Pantau realisasi aktivitas keselamatan kerja terhadap target bulanan Anda.</p>
        @else
            <h1>Kontribusi keselamatan</h1>
            <p>Pantau akumulasi poin SAP dan reward dari kontribusi keselamatan Anda (tanpa target wajib).</p>
        @endif
    </div>
</header>

<section class="panel" style="padding:16px 20px;">
    <form method="GET" action="{{ route('sap.mine') }}" class="toolbar" style="padding:0;border-bottom:0;align-items:center;">
        <label style="font-size:13px;font-weight:600;color:#334155;">Periode:</label>
        <select name="month" class="filter-select" id="selectMonth" aria-label="Bulan">
            @for ($m = 1; $m <= 12; $m++)
                <option value="{{ $m }}" @selected($selectedMonth === $m)>
                    {{ \Carbon\Carbon::create(null, $m, 1)->translatedFormat('F') }}
                </option>
            @endfor
        </select>
        <select name="year" class="filter-select" id="selectYear" aria-label="Tahun">
            @for ($y = \Carbon\Carbon::now()->year + 1; $y >= \Carbon\Carbon::now()->year - 2; $y--)
                <option value="{{ $y }}" @selected($selectedYear === $y)>{{ $y }}</option>
            @endfor
        </select>
        <button type="submit" class="btn primary">Tampilkan</button>
    </form>
</section>

@if ($dataError)
    <div class="alert error" role="alert">Data pencapaian SAP tidak dapat ditampilkan. Silakan coba lagi nanti.</div>
@else
    @if ($userIsHse && ! $employeeSap['has_data'])
        <div class="notice" id="employeeSapEmpty">
            <strong>Belum terdapat data pencapaian untuk periode {{ $periodCarbon->translatedFormat('F Y') }}.</strong>
            <p>Target bulanan Anda tetap ditampilkan sebagai acuan aktivitas.</p>
        </div>
    @endif

    <section class="stats" style="grid-template-columns:repeat(auto-fit,minmax(210px,1fr));">
        @if ($userIsHse)
            <div>
                <span>Laporan bahaya / bulan</span>
                <strong>{{ $employeeSap['hazard']['actual'] }} <small style="font-size:15px;color:#64748b;font-weight:600;">/ {{ $employeeSap['hazard']['target'] }}</small></strong>
                <small>{{ number_format($employeeSap['hazard']['percentage'] ?? 0, 1) }}% &middot; sisa {{ $employeeSap['hazard']['remaining'] }}</small>
            </div>
            <div>
                <span>Inspeksi harian / bulan</span>
                <strong>{{ $employeeSap['inspection']['actual'] }} <small style="font-size:15px;color:#64748b;font-weight:600;">/ {{ $employeeSap['inspection']['target'] }}</small></strong>
                <small>{{ number_format($employeeSap['inspection']['percentage'] ?? 0, 1) }}% &middot; sisa {{ $employeeSap['inspection']['remaining'] }}</small>
            </div>
            <div>
                <span>Safety Talk / bulan</span>
                <strong>{{ $employeeSap['safety_talk'] }}</strong>
                <small>Jumlah Safety Talk tercatat</small>
            </div>
            <div>
                <span>Total Poin SAP</span>
                <strong>{{ $employeeSap['total_points'] }} pts</strong>
                <small>
                    @if ($conversions->isNotEmpty())
                        {{ $conversions->pluck('keterangan')->implode(', ') }}
                    @elseif ($employeeSap['target_met'] === true)
                        Target bulanan terpenuhi
                    @elseif ($employeeSap['target_met'] === false)
                        Target belum terpenuhi
                    @else
                        Status pemenuhan mengikuti aturan aktif
                    @endif
                </small>
            </div>
        @else
            <div>
                <span>Laporan bahaya / bulan</span>
                <strong>{{ $employeeSap['hazard']['actual'] }}</strong>
                <small>Laporan bahaya valid</small>
            </div>
            <div>
                <span>Inspeksi harian / bulan</span>
                <strong>{{ $employeeSap['inspection']['actual'] }}</strong>
                <small>Inspeksi harian tercatat</small>
            </div>
            <div>
                <span>Safety Talk / bulan</span>
                <strong>{{ $employeeSap['safety_talk'] }}</strong>
                <small>Safety Talk tercatat</small>
            </div>
            <div>
                <span>Total Poin SAP</span>
                <strong>{{ $employeeSap['total_points'] }} pts</strong>
                <small>
                    @if ($conversions->isNotEmpty())
                        Reward: {{ $conversions->pluck('keterangan')->implode(', ') }}
                    @elseif ($employeeSap['reward_eligible'])
                        Berhak atas reward
                    @else
                        Total kontribusi: {{ $employeeSap['total_contribution'] }} aktivitas
                    @endif
                </small>
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2>Riwayat pencapaian bulan sebelumnya</h2>
                <p>Rekap pencapaian SAP pribadi pada periode-periode sebelumnya.</p>
            </div>
        </div>

        @if ($historySummaries->isEmpty())
            <div class="empty" id="sapHistoryEmpty">Belum ada riwayat pencapaian pada bulan sebelumnya.</div>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Periode</th>
                            <th>Hazard</th>
                            <th>Inspeksi</th>
                            <th>Safety Talk</th>
                            <th>Resolusi</th>
                            <th>Total Poin</th>
                            <th>{{ $userIsHse ? 'Status Target' : 'Reward' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($historySummaries as $history)
                            <tr>
                                <td><strong>{{ $history->period?->translatedFormat('F Y') ?? '-' }}</strong></td>
                                <td>{{ $history->hazard_count }}</td>
                                <td>{{ $history->inspection_count }}</td>
                                <td>{{ $history->safety_talk_count }}</td>
                                <td>{{ $history->resolution_count }}</td>
                                <td><strong>{{ $history->total_points }} pts</strong></td>
                                <td>
                                    @if ($history->conversions->isNotEmpty())
                                        <span class="badge green">{{ $history->conversions->pluck('keterangan')->implode(', ') }}</span>
                                    @elseif ($userIsHse)
                                        @if ($history->target_met === true)
                                            <span class="badge green">Target Terpenuhi</span>
                                        @elseif ($history->target_met === false)
                                            <span class="badge">Target Belum Terpenuhi</span>
                                        @else
                                            <span class="badge gray">-</span>
                                        @endif
                                    @else
                                        <span class="badge {{ $history->reward_eligible ? 'green' : 'gray' }}">
                                            {{ $history->reward_eligible ? 'Berhak Reward' : 'Belum Mencapai Ambang' }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endif
@endsection
