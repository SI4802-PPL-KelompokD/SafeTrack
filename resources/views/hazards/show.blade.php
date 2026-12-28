@php
    $canVerifyResolution = auth()->user()->can('verifyResolution', $report);
    $hasVerificationFieldErrors = $errors->hasAny(['decision', 'review_notes']);
    $selectedVerificationId = $hasVerificationFieldErrors
        ? old('verification_resolution_id')
        : request()->query('verifikasi');
    $verificationTarget = $canVerifyResolution
        ? $report->resolutions->first(fn ($resolution) => (string) $resolution->id === $selectedVerificationId
            && $resolution->status === \App\Models\HazardResolution::STATUS_PENDING)
        : null;
@endphp

@extends('layouts.safetrack', [
    'title' => 'Detail Laporan',
    'pageTitle' => 'Detail Laporan',
    'inlineValidationErrors' => $openResolution || ($verificationTarget && $hasVerificationFieldErrors),
])

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/hazard-detail.css') }}">
@endpush

@section('content')
    @php
        $showStatusForm = request()->boolean('ubah-status') || $errors->has('status');
        $statusActionLabel = $report->status === \App\Models\HazardReport::STATUS_PENDING ? 'Verifikasi Laporan' : 'Ubah Status';
        $showPendingBadge = $hasPendingResolution && ! $isAdmin;
    @endphp

    <div class="hazard-detail">
        <a class="hazard-back text-link" href="{{ route($isOwner ? 'hazards.mine' : 'hazards.index') }}">&larr; Kembali ke daftar</a>

        <header class="page-head hazard-heading">
            <div>
                <div class="eyebrow">{{ $report->code() }}</div>
                <h1>{{ $report->title }}</h1>
                <p>{{ $report->location }}</p>
                <div class="hazard-badges">
                    <span class="badge {{ $report->statusBadge($showPendingBadge) }}" dusk="report-resolution-status">{{ $report->statusLabel($showPendingBadge) }}</span>
                    <span class="badge {{ $report->riskBadge() }}">Risiko {{ $report->riskLabel() }}</span>
                    @if ($report->trashed())
                        <span class="badge gray">Diarsipkan</span>
                    @endif
                </div>
            </div>

            @if ($nextStatuses !== [] && ! $showStatusForm)
                @can('updateStatus', $report)
                    <a class="btn primary" href="{{ route('hazards.show', [$report, 'ubah-status' => 1]) }}#ubah-status">{{ $statusActionLabel }}</a>
                @endcan
            @endif

            @if ($canSubmitResolution)
                <a class="btn primary" dusk="open-resolution" id="open-resolution" href="{{ route('hazards.resolutions.create', $report) }}">
                    Ajukan Penyelesaian
                </a>
            @elseif ($isOwner || (! $isAdmin && $report->isOpenForResolution()))
                <p class="hazard-muted">{{ $resolutionDenialMessage }}</p>
            @endif
        </header>

        @if ($report->status === \App\Models\HazardReport::STATUS_REJECTED)
            <div class="alert error" role="alert">
                <strong>Laporan ditolak.</strong>
                {{ $report->verification_notes ?: 'Tidak ada alasan yang dicantumkan.' }}
            </div>
        @endif

        @if ($nextStatuses !== [] && $showStatusForm)
            @can('updateStatus', $report)
                <section class="panel hazard-panel" id="ubah-status" aria-labelledby="ubah-status-title">
                    <h2 id="ubah-status-title">{{ $statusActionLabel }}</h2>
                    <form action="{{ route('hazards.status.update', $report) }}" method="POST">
                        @csrf
                        @method('PATCH')

                        <div class="form-grid">
                            <label class="full">
                                Status Baru *
                                <select name="status" required @error('status') aria-invalid="true" aria-describedby="status-error" @enderror>
                                    <option value="">Pilih status</option>
                                    @foreach ($nextStatuses as $nextStatus)
                                        <option value="{{ $nextStatus }}" @selected(old('status') === $nextStatus)>
                                            {{ \App\Models\HazardReport::STATUS_LABELS[$nextStatus] }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('status')
                                    <small id="status-error" class="field-error">{{ $message }}</small>
                                @enderror
                            </label>
                        </div>

                        <div class="form-actions">
                            <a class="btn" href="{{ route('hazards.show', $report) }}">Batal</a>
                            <button class="btn primary" type="submit">Simpan</button>
                        </div>
                    </form>
                </section>
            @endcan
        @endif

        <div class="hazard-columns">
            <div class="hazard-stack">
                @if ($report->resolutions->isNotEmpty())
                    <section class="panel hazard-panel" aria-labelledby="resolutions-title">
                        <h2 id="resolutions-title">Pengajuan Penyelesaian</h2>
                        @foreach ($report->resolutions as $resolution)
                            @php
                                $isPending = $resolution->status === \App\Models\HazardResolution::STATUS_PENDING;
                                $isApproved = $resolution->status === \App\Models\HazardResolution::STATUS_ACCEPTED;
                            @endphp
                            <article class="hazard-resolution" id="pengajuan-{{ $resolution->id }}" dusk="resolution-{{ $resolution->id }}">
                                @if (! $isPending || ! $showPendingBadge || $report->resolutions->count() > 1)
                                    <span class="badge {{ $resolution->statusBadge() }}">{{ $isApproved ? 'Disetujui' : $resolution->statusLabel() }}</span>
                                @endif
                                <dl class="hazard-facts">
                                    <div><dt>Penyelesai</dt><dd>{{ $resolution->submitter?->name ?? '—' }}</dd></div>
                                    <div><dt>Departemen penyelesai</dt><dd>{{ $resolution->department?->name ?? '—' }}</dd></div>
                                    <div><dt>Waktu pengajuan</dt><dd>{{ \App\Support\IdFormat::dateTime($resolution->submitted_at) }}</dd></div>
                                </dl>
                                @if (filled($resolution->description))
                                    <p class="hazard-copy">{{ $resolution->description }}</p>
                                @endif
                                @if ($resolution->photos->isNotEmpty())
                                    <h3>Bukti perbaikan</h3>
                                    <div class="hazard-photos">
                                        @foreach ($resolution->photos as $photo)
                                            <a class="text-link" href="{{ route('hazards.resolution-photos.show', [$report, $photo]) }}" target="_blank" rel="noopener">
                                                <img src="{{ route('hazards.resolution-photos.show', [$report, $photo]) }}" alt="Foto bukti perbaikan {{ $loop->iteration }}" loading="lazy">
                                                Lihat foto bukti{{ $resolution->photos->count() > 1 ? ' '.$loop->iteration : '' }}
                                            </a>
                                        @endforeach
                                    </div>
                                @endif

                                @if (! $isPending)
                                    <dl class="hazard-facts">
                                        <div><dt>Admin pemeriksa</dt><dd>{{ $resolution->reviewer?->name ?? '—' }}</dd></div>
                                        <div><dt>Waktu verifikasi</dt><dd>{{ \App\Support\IdFormat::dateTime($resolution->reviewed_at) }}</dd></div>
                                        <div class="hazard-review-notes"><dt>Alasan verifikasi</dt><dd>{{ $resolution->review_notes ?? '—' }}</dd></div>
                                    </dl>
                                @elseif ($canVerifyResolution)
                                    @if ($verificationTarget === $resolution)
                                        @include('hazards.verify-resolution', ['resolution' => $resolution])
                                    @else
                                        <div class="hazard-verification">
                                            <a class="btn primary" dusk="verify-resolution-{{ $resolution->id }}"
                                                href="{{ route('hazards.show', [$report, 'verifikasi' => $resolution->id]) }}#pengajuan-{{ $resolution->id }}">
                                                Verifikasi
                                            </a>
                                        </div>
                                    @endif
                                @endif
                            </article>
                        @endforeach
                    </section>
                @endif

                <section class="panel hazard-panel" aria-labelledby="finding-title">
                    <h2 id="finding-title">Deskripsi temuan</h2>
                    <p class="hazard-copy">{{ $report->description }}</p>
                    <h3>Tindakan awal</h3>
                    <p class="hazard-copy">{{ $report->immediate_action ?: 'Tidak ada tindakan awal yang dicatat.' }}</p>
                    <h3>Foto temuan</h3>
                    @if ($report->photos->isEmpty())
                        <p class="hazard-muted">Belum ada foto.</p>
                    @else
                        <div class="hazard-photos">
                            @foreach ($report->photos as $photo)
                                <a href="{{ route('hazards.photos.show', [$report, $photo]) }}" target="_blank" rel="noopener">
                                    <img src="{{ route('hazards.photos.show', [$report, $photo]) }}" alt="Foto temuan {{ $loop->iteration }}" loading="lazy">
                                </a>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>

            <div class="hazard-stack">
                <section class="panel hazard-panel" aria-labelledby="report-info-title">
                    <h2 id="report-info-title">Informasi laporan</h2>
                    <dl class="hazard-facts">
                        <div><dt>Pelapor</dt><dd>{{ $report->reporter?->name ?? '—' }}</dd></div>
                        <div><dt>Tanggal pelaporan</dt><dd>{{ \App\Support\IdFormat::dateTime($report->reported_at) }}</dd></div>
                        <div><dt>Area kerja</dt><dd>{{ $report->workArea?->name ?? '—' }}</dd></div>
                        <div><dt>Kategori</dt><dd>{{ $report->category?->name ?? '—' }}</dd></div>
                        <div><dt>Departemen pelapor</dt><dd>{{ $report->reporterDepartment?->name ?? '—' }}</dd></div>
                        <div><dt>PIC perbaikan</dt><dd>{{ $report->repairDepartment?->name ?? 'Belum ditetapkan' }}</dd></div>
                        <div><dt>Ditangani oleh</dt><dd>{{ $report->repairPic?->name ?? 'Belum diambil' }}</dd></div>
                        @if ($isAdmin)
                            <div><dt>Admin penanggung jawab</dt><dd>{{ $report->assignedAdmin?->name ?? 'Belum ada penanggap' }}</dd></div>
                            <div>
                                <dt>Diverifikasi oleh</dt>
                                <dd>{{ $report->verifier?->name ?? '—' }}@if ($report->verified_at) <span class="hazard-muted">· {{ \App\Support\IdFormat::dateTime($report->verified_at) }}</span>@endif</dd>
                            </div>
                        @endif
                        @if ($report->closed_at)
                            <div><dt>Ditutup pada</dt><dd>{{ \App\Support\IdFormat::dateTime($report->closed_at) }}</dd></div>
                        @endif
                    </dl>
                </section>

                <section class="panel hazard-panel" aria-labelledby="status-history-title">
                    <h2 id="status-history-title">Riwayat status</h2>
                    @if ($report->histories->isEmpty())
                        <p class="hazard-muted">Belum ada riwayat.</p>
                    @else
                        <ol class="hazard-history">
                            @foreach ($report->histories as $history)
                                <li>
                                    <strong>{{ $history->fromLabel() }} &rarr; {{ $history->toLabel() }}</strong>
                                    @if ($history->reason)
                                        <div>{{ $history->reason }}</div>
                                    @endif
                                    <small class="hazard-muted">{{ $history->actor?->name ?? '—' }} · {{ \App\Support\IdFormat::dateTime($history->created_at) }}</small>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            </div>
        </div>
    </div>

    @if ($canSubmitResolution)
        @include('hazards.resolve')
    @endif
@endsection
