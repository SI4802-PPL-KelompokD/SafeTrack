@extends('layouts.safetrack')

@section('title', 'Buat Laporan Bahaya')

@section('content')
    <a class="back-link" href="{{ route('hazards.mine') }}">&larr; Kembali ke Laporan Saya</a>

    <div class="page-head">
        <div>
            <div class="kicker">Pelaporan &amp; Tindak Lanjut</div>
            <h1>Buat laporan bahaya</h1>
            <p>Laporkan kondisi atau tindakan tidak aman yang Anda temukan. Laporan akan diverifikasi HSE sebelum dapat dilihat dan ditangani bersama.</p>
        </div>
    </div>

    <section class="panel">
        <form method="POST" action="{{ route('hazards.store') }}" enctype="multipart/form-data" id="hazardForm">
            @csrf
            <input type="hidden" name="client_request_id" value="{{ old('client_request_id', $clientRequestId) }}">

            <div class="form-grid">
                <div class="field">
                    <label for="pelapor">Pelapor</label>
                    <input class="input" id="pelapor" type="text" value="{{ $user->name }}" readonly>
                </div>
                <div class="field">
                    <label for="departemen">Departemen pelapor</label>
                    <input class="input" id="departemen" type="text" value="{{ $user->department?->name ?? '—' }}" readonly>
                </div>

                <div class="field full">
                    <label for="title">Judul laporan *</label>
                    <input class="input" id="title" type="text" name="title" value="{{ old('title') }}" maxlength="200" required
                           placeholder="Contoh: Kabel panel terkelupas di area workshop">
                    @error('title') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field">
                    <label for="category_id">Kategori *</label>
                    <select class="select" id="category_id" name="category_id" required>
                        <option value="">Pilih kategori</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((string) old('category_id') === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                    @error('category_id') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field">
                    <label for="risk_level">Tingkat risiko *</label>
                    <select class="select" id="risk_level" name="risk_level" required>
                        <option value="">Pilih tingkat risiko</option>
                        @foreach ($risks as $value => $label)
                            <option value="{{ $value }}" @selected(old('risk_level') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('risk_level') <span class="field-error">{{ $message }}</span> @enderror
                    <span class="hint">Risiko Rendah dapat ditangani sendiri oleh karyawan; Sedang dan Tinggi ditangani HSE.</span>
                </div>

                <div class="field">
                    <label for="work_area_id">Area kerja</label>
                    <select class="select" id="work_area_id" name="work_area_id">
                        <option value="">Pilih area (opsional)</option>
                        @foreach ($areas as $area)
                            <option value="{{ $area->id }}" @selected((string) old('work_area_id') === (string) $area->id)>{{ $area->name }}</option>
                        @endforeach
                    </select>
                    @error('work_area_id') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field">
                    <label for="location">Lokasi *</label>
                    <input class="input" id="location" type="text" name="location" value="{{ old('location') }}" maxlength="255" required
                           placeholder="Contoh: Workshop Utama, dekat panel listrik 2">
                    @error('location') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field full">
                    <label for="description">Deskripsi temuan *</label>
                    <textarea class="textarea" id="description" name="description" maxlength="2000" required
                              placeholder="Jelaskan apa yang Anda temukan dan mengapa berbahaya">{{ old('description') }}</textarea>
                    @error('description') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field full">
                    <label for="immediate_action">Tindakan awal</label>
                    <textarea class="textarea" id="immediate_action" name="immediate_action" maxlength="1000" style="min-height:80px;"
                              placeholder="Tindakan yang sudah Anda lakukan (opsional)">{{ old('immediate_action') }}</textarea>
                    @error('immediate_action') <span class="field-error">{{ $message }}</span> @enderror
                </div>

                <div class="field full">
                    <label for="photos">Foto temuan * (1–3 foto, JPG/PNG, maks. 2 MB per foto)</label>
                    <input class="input" id="photos" type="file" name="photos[]" accept="image/jpeg,image/png" multiple required>
                    @error('photos') <span class="field-error">{{ $message }}</span> @enderror
                    @foreach ($errors->get('photos.*') as $messages)
                        @foreach ($messages as $message)
                            <span class="field-error">{{ $message }}</span>
                        @endforeach
                    @endforeach
                    <span class="hint">Foto disimpan privat dan hanya dapat dilihat oleh pihak yang berhak melihat laporan ini.</span>
                </div>
            </div>

            <div style="display:flex;gap:10px;margin-top:20px;">
                <button class="btn btn-primary" type="submit" id="hazardSubmit">Kirim laporan</button>
                <a class="btn btn-ghost" href="{{ route('hazards.mine') }}">Batal</a>
            </div>
        </form>
    </section>
@endsection

@push('scripts')
    <script>
        // Batasi 3 foto di sisi browser & cegah kirim ganda (validasi sebenarnya tetap di server).
        document.getElementById('photos').addEventListener('change', function () {
            if (this.files.length > 3) {
                alert('Maksimal 3 foto temuan.');
                this.value = '';
            }
        });
        document.getElementById('hazardForm').addEventListener('submit', function () {
            var btn = document.getElementById('hazardSubmit');
            btn.disabled = true;
            btn.textContent = 'Mengirim...';
        });
    </script>
@endpush
