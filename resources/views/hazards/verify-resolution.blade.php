<form class="hazard-verification hazard-form" dusk="verification-form-{{ $resolution->id }}"
    aria-labelledby="verification-title-{{ $resolution->id }}"
    action="{{ route('hazards.resolutions.verify', [$report, $resolution]) }}" method="POST">
    @csrf
    @method('PATCH')
    <input type="hidden" name="verification_resolution_id" value="{{ $resolution->id }}">

    <h3 id="verification-title-{{ $resolution->id }}">Verifikasi penyelesaian</h3>
    <div class="form-grid">
        <label class="full">
            Keputusan *
            <select name="decision" required
                @error('decision') autofocus aria-invalid="true" aria-describedby="verification-decision-error" @enderror>
                <option value="">Pilih keputusan</option>
                <option value="accepted" @selected(old('decision') === 'accepted')>Valid</option>
                <option value="rejected" @selected(old('decision') === 'rejected')>Tidak Valid</option>
            </select>
            @error('decision')
                <small class="field-error" id="verification-decision-error">{{ $message }}</small>
            @enderror
        </label>
        <label class="full">
            Alasan verifikasi *
            <textarea name="review_notes" rows="3" maxlength="1000" required
                @error('review_notes') @if (! $errors->has('decision')) autofocus @endif aria-invalid="true" aria-describedby="verification-notes-error" @enderror>{{ is_string(old('review_notes')) ? old('review_notes') : '' }}</textarea>
            @error('review_notes')
                <small class="field-error" id="verification-notes-error">{{ $message }}</small>
            @enderror
        </label>
    </div>

    <div class="form-actions">
        <a class="btn" href="{{ route('hazards.show', $report) }}#pengajuan-{{ $resolution->id }}">Batal</a>
        <button class="btn primary" type="submit">Simpan Verifikasi</button>
    </div>
</form>
