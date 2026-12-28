@extends('layouts.safetrack', ['title' => 'Detail Inspeksi', 'pageTitle' => 'Inspeksi Harian'])

@section('content')
@php
    $statusBadge = ['submitted' => 'badge', 'reviewed' => 'badge green', 'closed' => 'badge gray'];
    $findingBadge = ['open' => 'badge', 'in_progress' => 'badge green', 'closed' => 'badge gray'];
    $answerLabel = ['yes' => 'Ya', 'no' => 'Tidak', 'na' => 'Tidak Berlaku'];
    $canReview = $isAdmin && $inspection->status !== 'closed';
@endphp
<header class="page-head">
    <div>
        <span class="eyebrow">AKTIVITAS KESELAMATAN</span>
        <h1>Detail inspeksi harian</h1>
        <p>Hasil checklist, temuan, dan tindak lanjutnya.</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn ghost" href="{{ route('daily-inspections.index') }}">← Kembali ke daftar</a>
        @if($canReview)
            <button type="button" class="btn primary" id="open-review" onclick="openReviewModal()">{{ $inspection->status === 'reviewed' ? 'Ubah penugasan PIC' : 'Review inspeksi' }}</button>
        @endif
    </div>
</header>

<section class="panel" id="inspection-summary">
    <div class="panel-head">
        <div>
            <h2>{{ $inspection->workArea?->name ?? 'Area dihapus' }}</h2>
            <p>Inspeksi #{{ $inspection->id }}</p>
        </div>
        <span class="{{ $statusBadge[$inspection->status] ?? 'badge' }}" id="inspection-status">{{ $inspection->statusLabel() }}</span>
    </div>
    <div class="review-grid" style="padding:0 22px 22px;">
        <div><span>Pelaksana</span><strong>{{ $inspection->inspector?->name ?? '-' }}</strong></div>
        <div><span>Shift</span><strong>{{ $inspection->shift?->name ?? '-' }}</strong></div>
        <div><span>Tanggal inspeksi</span><strong>{{ \Carbon\Carbon::parse($inspection->inspection_date)->translatedFormat('d M Y') }}</strong></div>
        <div><span>Departemen PIC</span><strong id="inspection-department">{{ $inspection->department?->name ?? '-' }}</strong></div>
        <div style="grid-column:1/-1;"><span>Catatan inspektur</span><strong>{{ $inspection->notes ?: '-' }}</strong></div>
    </div>
</section>

<section class="panel" id="inspection-answers">
    <div class="panel-head">
        <div>
            <h2>Hasil checklist</h2>
            <p>{{ $inspection->answers->count() }} pertanyaan, {{ $inspection->answers->where('answer', 'no')->count() }} temuan.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Pertanyaan</th>
                    <th>Jawaban</th>
                </tr>
            </thead>
            <tbody>
                @forelse($inspection->answers as $answer)
                    <tr>
                        <td>
                            {{ $loop->iteration }}. {{ $answer->question_snapshot }}

                            @if($answer->notes)
                                <p style="margin:6px 0 0;color:#64748b;font-size:12px;">
                                    Catatan: {{ $answer->notes }}
                                </p>
                            @endif
                        </td>
                        <td>
                            <strong>{{ $answerLabel[$answer->answer] ?? $answer->answer }}</strong>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="2"><div class="empty">Inspeksi ini belum memiliki jawaban.</div></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

@php
    $findingAnswers = $inspection->answers->filter(
        fn ($answer) => $answer->findings->isNotEmpty()
    );
@endphp

@if($findingAnswers->isNotEmpty())

<section class="panel" id="inspection-findings">
    <div class="panel-head">
        <div>
            <h2>Temuan dan tindak lanjut</h2>
            <p>PIC: {{ $inspection->department?->name ?? 'Belum ditetapkan' }}</p>
        </div>
    </div>
    @foreach($findingAnswers as $answer)
        @foreach($answer->findings as $finding)
            <div class="notice" data-finding-id="{{ $finding->id }}" style="margin:0 22px 16px;background:#fff;border-color:#e2e8f0;color:#334155;">
                <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;">
                    <strong>{{ $answer->question_snapshot }}</strong>
                    <span class="{{ $findingBadge[$finding->status] ?? 'badge' }}">{{ $finding->statusLabel() }}</span>
                </div>
                <p>{{ $finding->description }}</p>
                <p style="font-size:12px;color:#64748b;">
                    Foto kondisi awal:
                    @forelse($photosByAnswer->get($answer->id, collect()) as $photo)
                        <a class="text-link" href="{{ route('daily-inspections.photos.show', [$inspection, $photo->id]) }}" target="_blank" title="Klik untuk memperbesar" style="display:block;width:fit-content;max-width:100%;margin-top:6px;"><img src="{{ route('daily-inspections.photos.show', [$inspection, $photo->id]) }}" alt="Foto kondisi awal temuan" loading="lazy" style="display:block;max-width:min(240px,100%);max-height:180px;margin-bottom:4px;border:1px solid #e2e8f0;border-radius:8px;">{{ $photo->original_name }}</a>
                    @empty
                        -
                    @endforelse
                </p>
                @if($finding->status === 'closed')
                    <div class="notice" style="margin:8px 0 0;">
                        <strong>Perbaikan selesai</strong>
                        <p>{{ $finding->corrective_action }}</p>
                        <p style="font-size:12px;">
                            Bukti:
                            @foreach($resolutionPhotosByFinding->get($finding->id, collect()) as $photo)
                                <a class="text-link" href="{{ route('daily-inspections.findings.photos.show', [$inspection, $finding, $photo->id]) }}" target="_blank" title="Klik untuk memperbesar" style="display:block;width:fit-content;max-width:100%;margin-top:6px;"><img src="{{ route('daily-inspections.findings.photos.show', [$inspection, $finding, $photo->id]) }}" alt="Foto bukti perbaikan" loading="lazy" style="display:block;max-width:min(240px,100%);max-height:180px;margin-bottom:4px;border:1px solid #e2e8f0;border-radius:8px;">{{ $photo->original_name }}</a>
                            @endforeach
                            @if($finding->closed_at) · Diselesaikan {{ $finding->closed_at->translatedFormat('d M Y H:i') }} @endif
                        </p>
                    </div>
                @endif
            </div>
        @endforeach
    @endforeach
</section>
@else
<section class="panel" id="inspection-findings">
    <div class="panel-head"><div><h2>Temuan dan tindak lanjut</h2></div></div>
    <p style="padding:0 22px 22px;color:#64748b;">Tidak ditemukan kondisi tidak aman pada inspeksi ini.</p>
</section>
@endif

@if($inspection->review_notes)
<section class="panel" id="review-result">
    <div class="panel-head">
        <div>
            <h2>Catatan review Admin</h2>
            <p>Direview oleh {{ $inspection->reviewer?->name ?? '-' }}{{ $inspection->reviewed_at ? ' pada '.$inspection->reviewed_at->translatedFormat('d M Y H:i') : '' }}.</p>
        </div>
    </div>
    <p id="review-notes-text" style="padding:0 22px 22px;margin:0;">{{ $inspection->review_notes }}</p>
</section>
@endif
@endsection

@if($canReview)
@push('modals')
<div id="reviewModal" class="modal-layer" role="presentation" style="display:none;" onclick="if(event.target === this) closeReviewModal()">
    <section class="modal" role="dialog" aria-modal="true" aria-labelledby="review-title" style="max-width:600px;width:95vw;">
        <header>
            <h2 id="review-title">Review dan penugasan PIC</h2>
            <button type="button" aria-label="Tutup" onclick="closeReviewModal()">✕</button>
        </header>
        <div class="modal-body">
            <p style="color:#64748b;margin:0 0 14px;">Inspeksi #{{ $inspection->id }} · {{ $inspection->workArea?->name }}</p>
            <form method="POST" action="{{ route('daily-inspections.review.update', $inspection) }}" id="review-form" novalidate>
                @csrf
                @method('PATCH')
                <div class="form-grid">
                    <label class="full">
                        Departemen PIC penanggung jawab *
                        <select name="department_id" id="review-department">
                            @foreach($departments as $department)
                                <option value="{{ $department->id }}" @selected((int) old('department_id', $inspection->department_id) === $department->id)>{{ $department->name }}</option>
                            @endforeach
                        </select>
                        @error('department_id')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label class="full">
                        Catatan review *
                        <textarea name="review_notes" id="review-notes" rows="4" placeholder="Tuliskan hasil pemeriksaan dan arahan tindak lanjut (maksimal 1000 karakter)">{{ old('review_notes', $inspection->review_notes) }}</textarea>
                        @error('review_notes')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                </div>
                <div class="notice">
                    {{ $inspection->answers->where('answer', 'no')->isNotEmpty()
                        ? 'Setelah disimpan, status inspeksi menjadi Direview dan temuan yang masih Open menjadi Proses untuk ditindaklanjuti departemen PIC.'
                        : 'Inspeksi tanpa temuan akan berstatus Selesai setelah review disimpan.' }}
                </div>
                <div class="form-actions">
                    <button type="button" class="btn ghost" id="review-cancel" onclick="closeReviewModal()">Batal</button>
                    <button type="submit" class="btn primary" id="review-submit">Simpan review</button>
                </div>
            </form>
        </div>
    </section>
</div>
@endpush

@push('scripts')
<script>
    function openReviewModal() { document.getElementById('reviewModal').style.display = 'flex'; }
    function closeReviewModal() { document.getElementById('reviewModal').style.display = 'none'; }
    @if($errors->any())
        window.addEventListener('DOMContentLoaded', openReviewModal);
    @endif
</script>
@endpush
@endif
