@extends('layouts.safetrack')

@section('title', 'Catat Safety Talk')

@section('content')
    <a class="back-link" href="{{ route('safety-talks.index') }}">&larr; Kembali ke daftar</a>

    <div class="page-head">
        <div>
            <div class="kicker">Aktivitas Keselamatan</div>
            <h1>Catat kegiatan Safety Talk</h1>
            <p>Isi kegiatan yang sudah Anda laksanakan. HSE akan memverifikasinya sebelum dihitung dalam pencapaian SAP.</p>
        </div>
    </div>

    <section class="panel">
        <form method="POST" action="{{ route('safety-talks.store') }}" id="talkForm">
            @csrf
            <input type="hidden" name="client_request_id" value="{{ old('client_request_id', $clientRequestId) }}">

            <div class="form-grid">
                <div class="field">
                    <label for="pelaksana">Pelaksana</label>
                    <input class="input" id="pelaksana" type="text" value="{{ $user->name }}" readonly>
                </div>
                <div class="field">
                    <label for="departemen">Departemen</label>
                    <input class="input" id="departemen" type="text" value="{{ $user->department?->name ?? '—' }}" readonly>
                </div>

                <div class="field full">
                    <label for="topic">Topik Safety Talk *</label>
                    <input class="input" id="topic" type="text" name="topic" value="{{ old('topic') }}" maxlength="200" required
                           placeholder="Contoh: Penggunaan APD sebelum memasuki area kerja">
                    @error('topic') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field">
                    <label for="held_on">Tanggal pelaksanaan *</label>
                    <input class="input" id="held_on" type="date" name="held_on" value="{{ old('held_on', $today) }}" max="{{ $today }}" required>
                    @error('held_on') <span class="field-error">{{ $message }}</span> @enderror
                </div>
                <div class="field">
                    <label for="participants_count">Jumlah peserta *</label>
                    <input class="input" id="participants_count" type="number" name="participants_count" value="{{ old('participants_count') }}" min="1" max="1000" required>
                    @error('participants_count') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field full">
                    <label for="content">Catatan / materi *</label>
                    <textarea class="textarea" id="content" name="content" maxlength="2000" required placeholder="Ringkasan materi yang disampaikan">{{ old('content') }}</textarea>
                    @error('content') <span class="field-error">{{ $message }}</span> @enderror
                </div>
            </div>

            <div style="display:flex;gap:10px;margin-top:20px;">
                <button class="btn btn-primary" type="submit" id="talkSubmit">Kirim untuk verifikasi</button>
                <a class="btn btn-ghost" href="{{ route('safety-talks.index') }}">Batal</a>
            </div>
        </form>
    </section>
@endsection

@push('scripts')
    <script>
        // Cegah kirim ganda: tombol dinonaktifkan setelah klik pertama.
        document.getElementById('talkForm').addEventListener('submit', function () {
            var btn = document.getElementById('talkSubmit');
            btn.disabled = true;
            btn.textContent = 'Menyimpan...';
        });
    </script>
@endpush
