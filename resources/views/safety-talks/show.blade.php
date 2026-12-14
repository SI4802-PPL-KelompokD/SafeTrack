@extends('layouts.safetrack')

@section('title', 'Detail Safety Talk')

@section('content')
    <a class="back-link" href="{{ route('safety-talks.index') }}">&larr; Kembali ke daftar</a>

    <div class="page-head">
        <div>
            <div class="kicker">{{ $talk->code() }}</div>
            <h1>{{ $talk->topic }}</h1>
            <p><span class="badge badge-{{ $talk->statusBadge() }}">{{ $talk->statusLabel() }}</span></p>
        </div>
    </div>

    @if ($talk->trashed())
        <div class="alert-box error">
            <strong>Safety Talk ini diarsipkan</strong>
            @if ($talk->deleter) oleh {{ $talk->deleter->name }}@endif.
            Alasan: {{ $talk->deletion_reason ?: '—' }}. Kegiatan tidak dihitung dalam SAP selama diarsipkan.
        </div>
    @endif

    <section class="panel">
        <h2>Informasi kegiatan</h2>
        <dl class="detail-grid">
            <div class="detail-item"><dt>Pelaksana</dt><dd>{{ $talk->creator?->name ?? '—' }}</dd></div>
            <div class="detail-item"><dt>Departemen</dt><dd>{{ $talk->department?->name ?? '—' }}</dd></div>
            <div class="detail-item"><dt>Tanggal pelaksanaan</dt><dd>{{ \App\Support\IdFormat::date($talk->held_at) }}</dd></div>
            <div class="detail-item"><dt>Jumlah peserta</dt><dd>{{ $talk->participants_count }} peserta</dd></div>
            <div class="detail-item"><dt>Dicatat pada</dt><dd>{{ \App\Support\IdFormat::dateTime($talk->created_at) }}</dd></div>
            @if ($talk->isVerified())
                <div class="detail-item"><dt>Diverifikasi oleh</dt><dd>{{ $talk->verifier?->name ?? '—' }}</dd></div>
                <div class="detail-item"><dt>Tanggal verifikasi</dt><dd>{{ \App\Support\IdFormat::dateTime($talk->verified_at) }}</dd></div>
                <div class="detail-item"><dt>Catatan verifikasi</dt><dd>{{ $talk->verification_note ?: '—' }}</dd></div>
            @endif
        </dl>
    </section>

    <section class="panel">
        <h2>Catatan / materi</h2>
        <p class="prose">{{ $talk->content }}</p>
    </section>

    @if ($isAdmin)
        <section class="panel" id="verifikasi">
            <h2>Kelola</h2>

            @if ($talk->isPending())
                <details class="action-box" open>
                    <summary>Verifikasi kegiatan</summary>
                    <form method="POST" action="{{ route('safety-talks.verify', $talk) }}">
                        @csrf
                        <p class="hint">Verifikasi menambahkan satu kegiatan pada realisasi safety talk di bulan pelaksanaannya.</p>
                        <div class="field">
                            <label for="note">Catatan verifikasi</label>
                            <textarea class="textarea" id="note" name="note" maxlength="1000" style="min-height:80px;" placeholder="Catatan untuk pelaksana (opsional)">{{ old('note') }}</textarea>
                        </div>
                        <div><button class="btn btn-primary" type="submit">Verifikasi</button></div>
                    </form>
                </details>
            @endif

            @if (! $talk->trashed())
                <details class="action-box">
                    <summary>Arsipkan</summary>
                    <form method="POST" action="{{ route('safety-talks.archive', $talk) }}">
                        @csrf
                        @method('DELETE')
                        <p class="hint">{{ $talk->topic }} akan dipindahkan ke arsip. Kegiatan tidak dihitung dalam SAP selama diarsipkan, dan dapat dipulihkan kapan saja.</p>
                        <div class="field">
                            <label for="reason">Alasan pengarsipan *</label>
                            <textarea class="textarea" id="reason" name="reason" maxlength="500" required style="min-height:80px;" placeholder="Contoh: Pencatatan kegiatan duplikat">{{ old('reason') }}</textarea>
                        </div>
                        <div><button class="btn btn-danger" type="submit">Arsipkan</button></div>
                    </form>
                </details>
            @else
                <div class="action-box">
                    <form method="POST" action="{{ route('safety-talks.restore', $talk) }}">
                        @csrf
                        <p class="hint" style="margin-bottom:10px;">Memulihkan mengembalikan kegiatan ke daftar aktif dengan status semula.</p>
                        <button class="btn btn-primary" type="submit">Pulihkan</button>
                    </form>
                </div>
            @endif
        </section>
    @endif
@endsection
