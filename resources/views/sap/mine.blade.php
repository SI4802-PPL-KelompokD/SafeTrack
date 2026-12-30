@extends('layouts.safetrack', ['title' => 'Pencapaian SAP Saya', 'pageTitle' => 'Pencapaian SAP'])

@push('styles')
<style>
    .sap-personal-panel { padding: 0; overflow: hidden; max-width: 640px; }
    .sap-personal-head { padding: 18px 22px 14px; border-bottom: 1px solid #f1f5f9; }
    .sap-personal-head h2 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; }
    .sap-personal-head p { margin: 4px 0 0; font-size: 13px; color: #64748b; }
    .sap-personal-body { padding: 18px 22px 22px; }
    .sap-score-hero {
        background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
        border: 1px solid #dbeafe; border-radius: 10px; padding: 16px 18px;
        display: flex; align-items: center; justify-content: space-between; gap: 12px;
        margin-bottom: 16px;
    }
    .sap-score-num { display: block; font-size: 28px; font-weight: 800; color: #0f2a4a; line-height: 1.15; }
    .sap-score-label { font-size: 12.5px; color: #64748b; margin-top: 4px; }
    .sap-pill {
        display: inline-flex; align-items: center; padding: 5px 12px;
        border-radius: 999px; font-size: 12px; font-weight: 700; white-space: nowrap;
    }
    .sap-pill-green { background: #dcfce7; color: #166534; }
    .sap-pill-amber { background: #fef3c7; color: #92400e; }
    .sap-pill-blue { background: #dbeafe; color: #1e40af; }
    .sap-breakdown-grid {
        display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px;
        margin-bottom: 18px;
    }
    .sap-chip {
        background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;
        padding: 11px 14px; display: flex; justify-content: space-between; align-items: center;
    }
    .sap-chip span { font-size: 12.5px; color: #64748b; }
    .sap-chip strong { font-size: 14px; font-weight: 800; color: #0f172a; }
    .sap-reward-title {
        font-size: 12px; font-weight: 700; color: #475569; margin-bottom: 10px;
        text-transform: uppercase; letter-spacing: 0.04em;
    }
    .sap-reward-list { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
    .sap-progress-head {
        display: flex; justify-content: space-between; align-items: center;
        font-size: 12.5px; margin-bottom: 6px;
    }
    .sap-progress-head span { font-weight: 600; color: #334155; }
    .sap-progress-head strong { font-weight: 700; color: #0f172a; }
    .sap-progress-track { width: 100%; height: 8px; background: #e2e8f0; border-radius: 999px; overflow: hidden; margin-bottom: 8px; }
    .sap-progress-fill { height: 100%; border-radius: 999px; background: #0f2a4a; transition: width 0.3s ease; }
    @media (max-width: 640px) {
        .sap-breakdown-grid { grid-template-columns: 1fr; }
    }
</style>
@endpush

@section('content')
<header class="page-head">
    <div>
        <span class="eyebrow">KINERJA KESELAMATAN</span>
        @if ($userIsHse)
            <h1>Target bulanan HSE</h1>
            <p>Pantau realisasi aktivitas keselamatan kerja terhadap target bulanan Anda.</p>
        @else
            <h1>Kontribusi keselamatan</h1>
            <p>Pantau akumulasi poin SAP dari kontribusi keselamatan Anda.</p>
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
            @for ($y = 2050; $y >= 2000; $y--)
                <option value="{{ $y }}" @selected($selectedYear === $y)>{{ $y }}</option>
            @endfor
        </select>
        <button type="submit" class="btn primary">Tampilkan</button>
    </form>
</section>

@if ($dataError)
    <div class="alert error" role="alert">Data pencapaian SAP tidak dapat ditampilkan. Silakan coba lagi nanti.</div>
@elseif ($userIsHse)
    @if (! $employeeSap['has_data'] || ! $employeeSap['has_target'])
        <div class="notice" id="employeeSapEmpty">
            <strong>Belum terdapat data pencapaian untuk periode {{ $periodCarbon->translatedFormat('F Y') }}.</strong>
        </div>
    @endif

    <section class="stats" style="grid-template-columns:repeat(auto-fit,minmax(210px,1fr));">
        @foreach (['hazard' => 'Laporan bahaya', 'inspection' => 'Inspeksi harian', 'safety_talk' => 'Safety Talk'] as $activity => $label)
            <div>
                <span>{{ $label }} / bulan</span>
                <strong>{{ $employeeSap[$activity]['actual'] ?? '-' }} / {{ $employeeSap[$activity]['target'] ?? '-' }}</strong>
                @if ($employeeSap[$activity]['percentage'] !== null)
                    <small>{{ number_format($employeeSap[$activity]['percentage'], 2, ',', '.') }}% &middot; sisa {{ $employeeSap[$activity]['remaining'] }}</small>
                @endif
            </div>
        @endforeach
        <div>
            <span>Pencapaian</span>
            <strong>{{ $employeeSap['percentage'] === null ? '-' : number_format($employeeSap['percentage'], 2, ',', '.') . '%' }}</strong>
            @if ($conversions->isNotEmpty())
                <small>{{ $conversions->pluck('keterangan')->implode(', ') }}</small>
            @elseif ($employeeSap['target_met'] === true)
                <small>Target bulanan terpenuhi</small>
            @elseif ($employeeSap['target_met'] === false)
                <small>Target belum terpenuhi</small>
            @endif
        </div>
    </section>
@else
    @php
        $periodLabel = $periodCarbon->translatedFormat('F Y');
        $nextReward = $employeeSap['next_reward'] ?? null;
    @endphp
    <section class="panel sap-personal-panel" aria-label="Pencapaian SAP Pribadi">
        <div class="sap-personal-head">
            <h2>Pencapaian SAP Pribadi</h2>
            <p>Periode {{ $periodLabel }}</p>
        </div>
        <div class="sap-personal-body">
            <div class="sap-score-hero">
                <div>
                    <strong id="employeeSapPoints" class="sap-score-num">{{ $employeeSap['total_points'] }} poin</strong>
                    <div class="sap-score-label">Total Poin SAP Bulan {{ $periodLabel }}</div>
                </div>
                @if ($conversions->isNotEmpty())
                    <span class="sap-pill sap-pill-green">Hak Reward K3</span>
                @elseif (($employeeSap['reward_eligible'] ?? false) && ! empty($employeeSap['eligible_reward']))
                    <span class="sap-pill sap-pill-green">{{ $employeeSap['eligible_reward']->name }}</span>
                @else
                    <span class="sap-pill sap-pill-blue">Karyawan</span>
                @endif
            </div>

            <div class="sap-breakdown-grid">
                <div class="sap-chip">
                    <span>Laporan Bahaya</span>
                    <strong>{{ $employeeSap['hazard_count'] ?? 0 }}</strong>
                </div>
                <div class="sap-chip">
                    <span>Inspeksi Harian</span>
                    <strong>{{ $employeeSap['inspection_count'] ?? 0 }}</strong>
                </div>
                <div class="sap-chip">
                    <span>Safety Talk</span>
                    <strong>{{ $employeeSap['safety_talk_count'] ?? 0 }}</strong>
                </div>
                <div class="sap-chip">
                    <span>Resolusi Temuan</span>
                    <strong>{{ $employeeSap['resolution_count'] ?? 0 }}</strong>
                </div>
            </div>

            <div class="sap-reward-title">Hak Reward K3 &amp; Progres Reward Keselamatan</div>
            @if ($conversions->isNotEmpty())
                <div class="sap-reward-list" data-sap-conversions>
                    @foreach ($conversions as $conversion)
                        <span class="sap-pill sap-pill-amber">
                            {{ $conversion->keterangan }} ({{ $conversion->ambang_saat_konversi }} pts)
                        </span>
                    @endforeach
                </div>
            @elseif (($employeeSap['reward_eligible'] ?? false) && ! empty($employeeSap['eligible_reward']))
                <div style="padding:12px;border-radius:8px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:12.5px;color:#065f46;margin-bottom:12px;">
                    Selamat! Anda telah memenuhi syarat reward <strong>{{ $employeeSap['eligible_reward']->name }}</strong> pada bulan ini.
                </div>
            @endif

            @if (! empty($nextReward))
                <div class="sap-progress-head">
                    <span>Menuju: {{ $nextReward['name'] }}</span>
                    <strong>{{ $employeeSap['total_points'] }} / {{ $nextReward['required_points'] }} poin</strong>
                </div>
                <div class="sap-progress-track">
                    <div class="sap-progress-fill" style="width: {{ $nextReward['percent'] }}%;"></div>
                </div>
                <div style="font-size:12.5px;color:#64748b;">
                    Butuh <strong>{{ $nextReward['remaining_points'] }} poin</strong> lagi untuk mencapai reward berikutnya.
                </div>
            @elseif ($conversions->isEmpty() && ! (($employeeSap['reward_eligible'] ?? false) && ! empty($employeeSap['eligible_reward'])))
                <div style="font-size:12.5px;color:#64748b;line-height:1.55;">
                    Belum Capai Ambang. Tingkatkan kontribusi laporan bahaya, inspeksi harian, dan safety talk Anda untuk mengumpulkan poin SAP bulanan.
                </div>
            @endif
        </div>
    </section>
@endif
@endsection
