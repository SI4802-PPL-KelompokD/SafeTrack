const editor = document.getElementById('rule-editor');
const deleteDialog = document.getElementById('rule-delete');
const successNotice = document.querySelector('[data-rule-success]');
const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
const formatPoints = new Intl.NumberFormat('id-ID');
let currentAction;

function showMessage(element, message = '') {
    element.textContent = message;
    element.hidden = !message;
}

function showFieldError(input, message) {
    showMessage(document.getElementById(input.getAttribute('aria-describedby')), message);
    input.setAttribute('aria-invalid', message ? 'true' : 'false');
}

async function requestJson(url, method = 'GET', data) {
    const headers = { Accept: 'application/json' };
    if (data) {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-TOKEN'] = csrfToken;
    }

    const response = await fetch(url, {
        method,
        headers,
        body: data ? JSON.stringify(data) : undefined,
    });
    const body = response.headers.get('content-type')?.includes('application/json')
        ? await response.json()
        : null;

    return { response, body };
}

function requestError(status) {
    switch (status) {
        case 401:
        case 419:
            return 'Sesi Anda telah berakhir. Muat ulang halaman untuk masuk kembali.';
        case 403:
            return 'Anda tidak memiliki akses untuk mengelola aturan konversi.';
        case 404:
            return 'Aturan sudah tidak ditemukan. Muat ulang halaman untuk melihat daftar terbaru.';
        default:
            return 'Permintaan gagal. Silakan coba lagi.';
    }
}

function openEditor(section, rule) {
    const form = editor.querySelector('form');
    const nameInput = form.elements.namedItem('name');
    const thresholdInput = form.querySelector('[data-rule-threshold]');
    const isReward = section.dataset.ruleSection === 'reward';

    currentAction = { section, rule, method: rule ? 'PUT' : 'POST' };
    editor.querySelector('h2').textContent = (rule ? 'Ubah ' : 'Tambah ') + section.dataset.title;
    editor.querySelector('[data-reward-name-field]').hidden = !isReward;
    editor.querySelector('[data-threshold-label]').textContent = section.dataset.thresholdLabel;
    nameInput.disabled = !isReward;
    nameInput.value = rule?.name ?? '';
    thresholdInput.name = isReward ? 'required_points' : 'ambang_poin';
    thresholdInput.value = rule?.[thresholdInput.name] ?? '';
    showMessage(form.querySelector('[data-form-message]'));
    showFieldError(nameInput, '');
    showFieldError(thresholdInput, '');

    editor.showModal();
    (isReward ? nameInput : thresholdInput).focus();
}

function openDeleteDialog(section, rule, points) {
    currentAction = { section, rule, method: 'DELETE' };
    deleteDialog.querySelector('[data-delete-label]').textContent = rule.name
        ?? 'Target HSE · ' + formatPoints.format(points) + ' poin';
    showMessage(deleteDialog.querySelector('[data-form-message]'));
    deleteDialog.showModal();
}

function renderRows(section, rules) {
    const rows = section.querySelector('[data-rule-rows]');
    const template = section.querySelector('[data-rule-row]');
    const isReward = section.dataset.ruleSection === 'reward';
    const fragment = document.createDocumentFragment();

    for (const rule of rules) {
        const row = template.content.firstElementChild.cloneNode(true);
        row.setAttribute('dusk', section.dataset.ruleSection + '-row-' + rule.id);

        const points = isReward ? rule.required_points : rule.ambang_poin;
        const active = isReward ? rule.is_active : rule.aktif;
        if (isReward) {
            row.querySelector('[data-rule-name]').textContent = rule.name;
        }
        row.querySelector('[data-rule-points]').textContent = formatPoints.format(points) + ' poin';
        const status = row.querySelector('[data-rule-status]');
        status.textContent = active ? 'Aktif' : 'Nonaktif';
        status.classList.add(active ? 'green' : 'gray');

        row.querySelector('[data-edit-rule]').addEventListener('click', () => openEditor(section, rule));
        row.querySelector('[data-delete-rule]').addEventListener('click', () => openDeleteDialog(section, rule, points));
        fragment.append(row);
    }

    rows.replaceChildren(fragment);
}

async function loadRules(section) {
    const add = section.querySelector('[data-add-rule]');
    const retry = section.querySelector('[data-retry-list]');
    const message = section.querySelector('[data-list-message]');
    const status = section.querySelector('[data-list-status]');

    section.setAttribute('aria-busy', 'true');
    add.disabled = true;
    retry.hidden = true;
    message.hidden = false;
    status.textContent = 'Memuat aturan…';
    section.querySelector('[data-rule-rows]').replaceChildren();

    let failureMessage = 'Daftar aturan belum dapat dimuat.';
    try {
        const { response, body } = await requestJson(section.dataset.endpoint);
        if (response.ok && Array.isArray(body?.data)) {
            renderRows(section, body.data);
            add.disabled = false;
            message.hidden = body.data.length > 0;
            status.textContent = body.data.length ? '' : 'Belum ada aturan tersimpan.';
            return;
        }
        if (!response.ok && response.status < 500) {
            failureMessage = requestError(response.status);
        }
    } catch {
        failureMessage = 'Daftar aturan belum dapat dimuat.';
    } finally {
        section.setAttribute('aria-busy', 'false');
    }

    retry.hidden = false;
    status.textContent = failureMessage;
}

async function submitRule(event, dialog) {
    event.preventDefault();
    const form = event.currentTarget;
    if (form.getAttribute('aria-busy') === 'true') {
        return;
    }

    const { section, rule, method } = currentAction;
    const message = form.querySelector('[data-form-message]');
    const inputs = Array.from(form.querySelectorAll('input:not(:disabled)'));
    const data = method === 'DELETE' ? { confirmed: true } : Object.fromEntries(new FormData(form));
    const endpoint = section.dataset.endpoint + (rule ? '/' + encodeURIComponent(rule.id) : '');
    const buttons = dialog.querySelectorAll('button');

    form.setAttribute('aria-busy', 'true');
    buttons.forEach(button => { button.disabled = true; });
    inputs.forEach(input => {
        input.readOnly = true;
        showFieldError(input, '');
    });
    showMessage(message);

    try {
        const { response, body } = await requestJson(endpoint, method, data);
        if (response.status === 422 && body?.errors && inputs.length) {
            const invalidInputs = inputs.filter(input => body.errors[input.name]?.length);
            if (invalidInputs.length) {
                invalidInputs.forEach(input => showFieldError(input, body.errors[input.name][0]));
                invalidInputs[0].focus();
                return;
            }
        }

        if (response.status === 409) {
            showMessage(message, body?.message || 'Aturan masih digunakan dan tidak dapat dihapus.');
            return;
        }
        if (!response.ok || (response.status !== 204 && !body?.data)) {
            showMessage(message, requestError(response.status));
            return;
        }

        dialog.close();
        const result = { POST: 'ditambahkan', PUT: 'diperbarui', DELETE: 'dihapus' };
        showMessage(successNotice, section.dataset.title + ' berhasil ' + result[method] + '.');
        loadRules(section);
    } catch {
        showMessage(message, 'Hasil permintaan tidak dapat dikonfirmasi. Muat ulang daftar sebelum mencoba lagi.');
    } finally {
        form.setAttribute('aria-busy', 'false');
        buttons.forEach(button => { button.disabled = false; });
        inputs.forEach(input => { input.readOnly = false; });
    }
}

for (const section of document.querySelectorAll('[data-rule-section]')) {
    section.querySelector('[data-add-rule]').addEventListener('click', () => openEditor(section));
    section.querySelector('[data-retry-list]').addEventListener('click', () => loadRules(section));
    loadRules(section);
}

for (const dialog of [editor, deleteDialog]) {
    const form = dialog.querySelector('form');
    form.addEventListener('submit', event => submitRule(event, dialog));
    dialog.querySelectorAll('[data-close-dialog]').forEach(button => {
        button.addEventListener('click', () => dialog.close());
    });
    dialog.addEventListener('cancel', event => {
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
        }
    });
}
