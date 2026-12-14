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
    <section class="stats">
        <div>
            <span>Total Poin SAP</span>
            <strong id="employeeSapPoints">{{ $employeeSap['total_points'] }} poin</strong>
        </div>
    </section>
@endif
@endsection
