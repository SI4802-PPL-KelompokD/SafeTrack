<dialog id="resolution-dialog" class="hazard-dialog" aria-labelledby="resolution-dialog-title" @if ($openResolution) open @endif>
    <header class="hazard-dialog-header">
        <h2 id="resolution-dialog-title">Ajukan Penyelesaian</h2>
    </header>

    <form class="hazard-form" method="POST" action="{{ route('hazards.resolutions.store', $report) }}"
          enctype="multipart/form-data" dusk="resolution-form">
        @csrf
        <input type="hidden" name="client_request_id" value="{{ $errors->has('client_request_id') ? (string) \Illuminate\Support\Str::uuid() : old('client_request_id', (string) \Illuminate\Support\Str::uuid()) }}">

        <section class="hazard-resolution-summary" aria-labelledby="resolution-summary-title">
            <h3 id="resolution-summary-title">Ringkasan laporan</h3>
            <strong>{{ $report->title }}</strong>
            <p>{{ $report->location }}</p>
            <h4>Foto temuan</h4>
            @if ($report->photos->isEmpty())
                <p class="hazard-muted">Belum ada foto temuan.</p>
            @else
                <div class="hazard-photos">
                    @foreach ($report->photos as $photo)
                        <img src="{{ route('hazards.photos.show', [$report, $photo]) }}" alt="Foto temuan {{ $loop->iteration }}" loading="lazy">
                    @endforeach
                </div>
            @endif
        </section>

        @if (session('error') || $errors->has('client_request_id'))
            <p class="field-error" role="alert">{{ session('error') ?? $errors->first('client_request_id') }}</p>
        @endif

        <div>
            <label for="resolution-department">Departemen Penyelesai <span aria-hidden="true">*</span></label>
            <select id="resolution-department" name="department_id" required aria-describedby="department-error"
                    @error('department_id') aria-invalid="true" @enderror>
                <option value="">Pilih departemen</option>
                @foreach ($resolutionDepartments as $department)
                    <option value="{{ $department->id }}" @selected(old('department_id') == $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
            <p id="department-error" class="field-error" role="alert" @unless ($errors->has('department_id')) hidden @endunless>{{ $errors->first('department_id') }}</p>
        </div>

        <fieldset aria-describedby="photo-hint photo-error">
            <legend>Foto Bukti Penyelesaian <span aria-hidden="true">*</span></legend>
            <p id="photo-hint" class="hazard-muted">Pilih satu foto JPG atau PNG, maksimal 5 MB.</p>
            <input id="resolution-gallery" type="file" name="photo" accept=".jpg,.jpeg,.png,image/jpeg,image/png" aria-label="Foto bukti penyelesaian" required>
            <input id="resolution-camera" type="file" accept="image/*" capture="environment" aria-label="Foto dari kamera" hidden>

            <div id="resolution-photo-actions" class="hazard-photo-actions" hidden>
                <button class="btn" id="resolution-take-photo" type="button">Ambil Foto</button>
                <button class="btn" id="resolution-pick-photo" type="button">Pilih dari Galeri</button>
            </div>

            <div id="resolution-camera-preview" class="hazard-preview" hidden>
                <video aria-label="Pratinjau kamera" autoplay muted playsinline></video>
                <div class="hazard-photo-actions">
                    <button class="btn primary" id="resolution-capture" type="button" disabled>Jepret Foto</button>
                    <button class="btn" id="resolution-stop-camera" type="button">Tutup Kamera</button>
                </div>
            </div>

            <figure id="resolution-photo-preview" class="hazard-preview" hidden>
                <img alt="Pratinjau foto bukti penyelesaian">
                <figcaption></figcaption>
                <button class="btn" id="resolution-change-photo" type="button">Ganti Foto</button>
            </figure>
            <p id="photo-error" class="field-error" role="alert" @unless ($errors->has('photo')) hidden @endunless>{{ $errors->first('photo') }}</p>
        </fieldset>

        <div class="form-actions">
            <a class="btn" id="cancel-resolution" dusk="cancel-resolution" href="{{ route('hazards.show', $report) }}">Batal</a>
            <button class="btn primary" dusk="submit-resolution" type="submit">Kirim Pengajuan</button>
        </div>
    </form>
</dialog>

@push('scripts')
<script>
    (() => {
        const dialog = document.getElementById('resolution-dialog');
        if (typeof dialog.showModal !== 'function') return;

        const opener = document.getElementById('open-resolution');
        const form = dialog.querySelector('form');
        const department = document.getElementById('resolution-department');
        const departmentError = document.getElementById('department-error');
        const photoError = document.getElementById('photo-error');
        const gallery = document.getElementById('resolution-gallery');
        const camera = document.getElementById('resolution-camera');
        const actions = document.getElementById('resolution-photo-actions');
        const takePhoto = document.getElementById('resolution-take-photo');
        const pickPhoto = document.getElementById('resolution-pick-photo');
        const cameraPreview = document.getElementById('resolution-camera-preview');
        const video = cameraPreview.querySelector('video');
        const capture = document.getElementById('resolution-capture');
        const preview = document.getElementById('resolution-photo-preview');
        const image = preview.querySelector('img');
        const submitButton = form.querySelector('[type="submit"]');
        const invalidPhoto = 'Foto bukti harus berupa gambar JPG atau PNG yang valid.';
        let selectedInput = null;
        let previewUrl = null;
        let cameraRequest = 0;

        function showError(element, message) {
            element.textContent = message;
            element.hidden = !message;
        }

        function clearPreview() {
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            previewUrl = null;
            image.removeAttribute('src');
            preview.hidden = true;
        }

        async function selectPhoto(input) {
            const file = input.files[0];
            if (!file) return;

            const otherInput = input === gallery ? camera : gallery;
            otherInput.value = '';
            otherInput.removeAttribute('name');
            input.name = 'photo';
            selectedInput = null;
            submitButton.disabled = false;
            clearPreview();
            showError(photoError, '');

            let error = '';
            if (file.size > 5 * 1024 * 1024) {
                error = 'Ukuran foto bukti maksimal 5 MB.';
            } else if (!/\.(jpe?g|png)$/i.test(file.name) || (file.type && !['image/jpeg', 'image/png'].includes(file.type))) {
                error = invalidPhoto;
            }

            if (error) {
                input.value = '';
                showError(photoError, error);
                return;
            }

            const url = URL.createObjectURL(file);
            previewUrl = url;
            image.src = url;
            submitButton.disabled = true;
            try {
                await image.decode();
                if (previewUrl !== url) return;
                selectedInput = input;
                preview.querySelector('figcaption').textContent = file.name;
                preview.hidden = false;
            } catch {
                if (previewUrl !== url) return;
                input.value = '';
                clearPreview();
                showError(photoError, invalidPhoto);
            } finally {
                if (previewUrl === url || !previewUrl) submitButton.disabled = false;
            }
        }

        function stopCamera() {
            cameraRequest++;
            video.srcObject?.getTracks().forEach((track) => track.stop());
            video.srcObject = null;
            cameraPreview.hidden = true;
            capture.disabled = true;
        }

        async function startCamera() {
            if (!navigator.mediaDevices?.getUserMedia) {
                camera.click();
                return;
            }

            stopCamera();
            const request = cameraRequest;
            showError(photoError, '');
            cameraPreview.hidden = false;
            try {
                const stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } },
                    audio: false,
                });
                if (request !== cameraRequest || !dialog.open) {
                    stream.getTracks().forEach((track) => track.stop());
                    return;
                }
                video.srcObject = stream;
            } catch {
                if (request !== cameraRequest) return;
                stopCamera();
                showError(photoError, 'Kamera tidak dapat dibuka. Periksa izin kamera atau pilih foto dari galeri.');
            }
        }

        function capturePhoto() {
            if (!video.videoWidth || !video.videoHeight) return;

            const canvas = document.createElement('canvas');
            const scale = Math.min(1, 1600 / Math.max(video.videoWidth, video.videoHeight));
            canvas.width = Math.round(video.videoWidth * scale);
            canvas.height = Math.round(video.videoHeight * scale);
            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
            const request = cameraRequest;
            capture.disabled = true;
            canvas.toBlob((blob) => {
                if (request !== cameraRequest || !dialog.open) return;
                stopCamera();
                if (!blob) {
                    showError(photoError, 'Foto gagal diambil. Coba lagi atau pilih foto dari galeri.');
                    return;
                }
                const files = new DataTransfer();
                files.items.add(new File([blob], 'foto-penyelesaian.jpg', { type: 'image/jpeg' }));
                camera.files = files.files;
                selectPhoto(camera);
            }, 'image/jpeg', 0.85);
        }

        gallery.hidden = true;
        actions.hidden = false;
        form.noValidate = true;
        gallery.addEventListener('change', () => selectPhoto(gallery));
        camera.addEventListener('change', () => selectPhoto(camera));
        takePhoto.addEventListener('click', startCamera);
        pickPhoto.addEventListener('click', () => {
            stopCamera();
            gallery.click();
        });
        video.addEventListener('canplay', () => { capture.disabled = false; });
        capture.addEventListener('click', capturePhoto);
        document.getElementById('resolution-stop-camera').addEventListener('click', stopCamera);
        window.addEventListener('pagehide', stopCamera);
        document.getElementById('resolution-change-photo').addEventListener('click', () => {
            stopCamera();
            clearPreview();
            gallery.value = '';
            camera.value = '';
            selectedInput = null;
            takePhoto.focus();
        });

        department.addEventListener('change', () => {
            showError(departmentError, '');
            department.removeAttribute('aria-invalid');
        });

        form.addEventListener('submit', (event) => {
            if (!department.value) {
                event.preventDefault();
                department.setAttribute('aria-invalid', 'true');
                showError(departmentError, 'Pilih Departemen Penyelesai.');
                department.focus();
                return;
            }

            if (!selectedInput?.files.length) {
                if (photoError.hidden) showError(photoError, 'Foto bukti wajib diunggah.');
                event.preventDefault();
                pickPhoto.focus();
                return;
            }

            submitButton.disabled = true;
        });

        opener.setAttribute('aria-haspopup', 'dialog');
        opener.addEventListener('click', (event) => {
            event.preventDefault();
            dialog.showModal();
        });
        document.getElementById('cancel-resolution').addEventListener('click', (event) => {
            event.preventDefault();
            dialog.close();
        });
        dialog.addEventListener('close', () => {
            stopCamera();
            clearPreview();
            const selectedDepartment = department.value;
            form.reset();
            department.value = selectedDepartment;
            showError(departmentError, '');
            department.removeAttribute('aria-invalid');
            camera.removeAttribute('name');
            gallery.name = 'photo';
            selectedInput = null;
            submitButton.disabled = false;
            showError(photoError, '');
            dialog.querySelector('.hazard-form > [role="alert"]')?.remove();
            const url = new URL(window.location.href);
            if (url.searchParams.has('pengajuan')) {
                url.searchParams.delete('pengajuan');
                history.replaceState(history.state, '', url);
            }
            opener.focus();
        });

        if (dialog.open) {
            dialog.removeAttribute('open');
            dialog.showModal();
        }
    })();
</script>
@endpush
