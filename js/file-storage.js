const storageDialogs = [...document.querySelectorAll('.fs-overlay')];
let storageTrigger;
let previousBodyOverflow = '';
let replacementId = null;
let uploadBusy = false;
let previewUrl = '';
let previewRequest;

function openModal(id) {
    const dialog = document.getElementById(id);
    storageTrigger = document.activeElement;
    previousBodyOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    dialog.classList.add('active');
    dialog.querySelector('.fs-dialog-close').focus();
}

function closeModal(id) {
    const dialog = document.getElementById(id);
    if (!dialog.classList.contains('active') || id === 'uploadModal' && uploadBusy) return;
    dialog.classList.remove('active');
    document.body.style.overflow = previousBodyOverflow;
    if (id === 'previewModal') {
        previewRequest?.abort();
        document.getElementById('pvContent').replaceChildren();
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = '';
    }
    if (storageTrigger?.getClientRects().length) storageTrigger.focus();
}

for (const dialog of storageDialogs) {
    dialog.addEventListener('click', event => {
        if (event.target === dialog) closeModal(dialog.id);
    });
    dialog.addEventListener('keydown', event => {
        if (document.querySelector('#confirmActionModal.active, #confirmActionModal.show, .ex-overlay')) return;
        if (event.key === 'Escape' && !event.defaultPrevented) {
            event.preventDefault();
            closeModal(dialog.id);
        }
        if (event.key !== 'Tab') return;
        const controls = [...dialog.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), a[href], iframe')]
            .filter(control => control.tabIndex >= 0 && control.getClientRects().length);
        const first = controls[0];
        const last = controls.at(-1);
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first?.focus();
        }
    });
}

function toggleFiles(studentId) {
    const row = document.getElementById('files-' + studentId);
    if (!row) return;
    const button = document.querySelector('[aria-controls="files-' + studentId + '"]');
    const expanded = button.getAttribute('aria-expanded') !== 'true';
    button.setAttribute('aria-expanded', String(expanded));
    button.querySelector('span').textContent = expanded ? 'Hide files' : 'View files';
    row.style.display = expanded ? '' : 'none';
}

const uploadForm = document.getElementById('uploadForm');
const uploadStudent = document.getElementById('upStudent');
const uploadType = document.getElementById('upType');
const uploadCategory = document.getElementById('upCategory');
const uploadDescription = document.getElementById('upDesc');
const uploadNotice = document.getElementById('upReplaceNotice');
const uploadError = document.getElementById('upError');
const uploadFile = document.getElementById('upFile');
const dropzone = document.getElementById('upDropzone');

function showSelectedFile() {
    const file = uploadFile.files[0];
    document.getElementById('upFileName').textContent = file
        ? file.name + ' · ' + (file.size / (1024 * 1024)).toFixed(2) + ' MB'
        : 'No file selected.';
    uploadError.textContent = '';
}

function openUpload(studentId = '', existing = null) {
    uploadForm.reset();
    uploadStudent.value = studentId;
    uploadStudent.disabled = Boolean(existing);
    uploadStudent.dispatchEvent(new Event('change', {bubbles: true}));
    replacementId = existing?.dataset.id ?? null;
    uploadNotice.hidden = !replacementId;
    uploadNotice.textContent = replacementId ? 'Replace missing file: ' + existing.dataset.name : '';
    if (existing) {
        uploadType.value = existing.dataset.doctype;
        if (!uploadType.value) uploadType.value = 'other';
        uploadCategory.value = existing.dataset.category;
        uploadDescription.value = existing.dataset.desc;
    }
    showSelectedFile();
    openModal('uploadModal');
}

function quickUpload(studentId) {
    openUpload(studentId);
}

function reuploadMissing(existing, studentId) {
    openUpload(studentId, existing);
}

dropzone.addEventListener('click', () => uploadFile.click());
dropzone.addEventListener('dragover', event => {
    event.preventDefault();
    dropzone.classList.add('over');
});
dropzone.addEventListener('dragleave', () => dropzone.classList.remove('over'));
dropzone.addEventListener('drop', event => {
    event.preventDefault();
    dropzone.classList.remove('over');
    if (!event.dataTransfer.files.length) return;
    if (event.dataTransfer.files.length > 1) {
        uploadError.textContent = 'Choose one file at a time.';
        return;
    }
    uploadFile.files = event.dataTransfer.files;
    showSelectedFile();
});
uploadFile.addEventListener('change', showSelectedFile);

uploadForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (uploadBusy) return;
    const file = uploadFile.files[0];
    if (!uploadStudent.value || !file || file.size > 25 * 1024 * 1024) {
        uploadError.textContent = !uploadStudent.value ? 'Select a student.' : !file ? 'Choose a file.' : 'The file exceeds 25 MB.';
        return;
    }

    const submit = document.getElementById('upSubmit');
    const original = submit.innerHTML;
    uploadBusy = submit.disabled = true;
    uploadError.textContent = '';
    submit.textContent = 'Uploading…';
    const data = new FormData();
    data.append('student_id', uploadStudent.value);
    data.append('doc_type', uploadType.value);
    data.append('category', uploadCategory.value);
    data.append('description', uploadDescription.value);
    if (replacementId) data.append('replace_id', replacementId);
    data.append('file', file);

    try {
        const response = await fetch('../api/documents.php?section=files', {method: 'POST', body: data});
        const result = await response.json();
        if (!response.ok || !result.success) {
            uploadError.textContent = result.message || 'Upload failed.';
        } else {
            if (data.get('doc_type') === 'health') {
                showToast('File stored. Manual review required.', 'success');
                setTimeout(() => window.location.reload(), 700);
                return;
            }
            showToast(result.replaced ? 'File replaced. Validating…' : 'File stored. Validating…', 'success');
            const finish = validation => {
                if (validation?.valid === false) {
                    showToast('AI flagged this document: ' + (validation.reasoning || 'Does not match declared type.'), 'error');
                }
                setTimeout(() => window.location.reload(), validation?.valid === false ? 1500 : 700);
            };
            if (result.data?.id) validateDocument(result.data.id, finish);
            else finish();
            return;
        }
    } catch {
        uploadError.textContent = 'Upload could not be completed. Try again.';
    }
    uploadBusy = submit.disabled = false;
    submit.innerHTML = original;
});

const searchInput = document.getElementById('stuSearch');
const clearSearch = document.getElementById('stuSearchClear');
const typeFilter = document.getElementById('docTypeFilter');
const statusFilter = document.getElementById('storageStatusFilter');
const fileRows = [...document.querySelectorAll('#studentTableBody tr[data-search]')];

function applyStorageFilter() {
    const query = searchInput.value.trim().toLowerCase();
    let visible = 0;
    for (const row of fileRows) {
        const shown = row.dataset.search.includes(query)
            && (!typeFilter.value || row.dataset.doctypes.split(' ').includes(typeFilter.value))
            && (!statusFilter.value || row.dataset.status === statusFilter.value);
        row.hidden = !shown;
        const details = row.nextElementSibling;
        details.hidden = !shown;
        if (shown) visible++;
    }
    document.getElementById('storageTotalCount').textContent = visible;
    document.getElementById('storageNoResults').hidden = visible > 0 || (!query && !typeFilter.value && !statusFilter.value);
    document.getElementById('storageEmpty')?.toggleAttribute('hidden', !document.getElementById('storageNoResults').hidden);
    clearSearch.classList.toggle('show', Boolean(searchInput.value));
}

searchInput.addEventListener('input', applyStorageFilter);
typeFilter.addEventListener('change', applyStorageFilter);
statusFilter.addEventListener('change', applyStorageFilter);
clearSearch.addEventListener('click', () => {
    searchInput.value = '';
    applyStorageFilter();
    searchInput.focus();
});

function previewMessage(container, text) {
    const message = document.createElement('p');
    message.className = 'fs-viewer-message';
    message.textContent = text;
    container.replaceChildren(message);
}

let wordLibrary;
function loadWordPreview() {
    if (window.mammoth) return Promise.resolve(window.mammoth);
    wordLibrary ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js';
        script.onload = () => resolve(window.mammoth);
        script.onerror = reject;
        document.head.append(script);
    }).catch(error => {
        wordLibrary = undefined;
        throw error;
    });
    return wordLibrary;
}

function previewFile(row) {
    const { name, student, desc, image, path, type } = row.dataset;
    const viewer = document.getElementById('pvContent');
    const download = document.getElementById('pvDownload');
    document.getElementById('pvFileName').textContent = name;
    document.getElementById('pvMeta').textContent = [student, type.toUpperCase(), desc].filter(Boolean).join(' · ');
    download.hidden = !path;
    if (path) download.href = path;
    else download.removeAttribute('href');
    openModal('previewModal');

    if (!path) {
        previewMessage(viewer, 'This file is unavailable on this server.');
        return;
    }
    if (image) {
        const img = document.createElement('img');
        img.alt = name;
        img.onerror = () => previewMessage(viewer, 'Image preview is unavailable. Use Download to open the file.');
        viewer.replaceChildren(img);
        img.src = image;
        return;
    }
    if (!['pdf', 'txt', 'docx'].includes(type)) {
        previewMessage(viewer, 'Inline preview is unavailable for this file type. Use Download to open it.');
        return;
    }

    const open = document.createElement('button');
    open.className = 'btn btn-secondary';
    open.type = 'button';
    open.textContent = 'Load ' + type.toUpperCase() + ' preview';
    previewMessage(viewer, 'Open a protected preview or download the original file.');
    viewer.append(open);
    open.addEventListener('click', async () => {
        const controller = new AbortController();
        previewRequest = controller;
        open.disabled = true;
        try {
            const response = await fetch(path, {signal: controller.signal});
            if (!response.ok) throw new Error('Preview unavailable');
            if (type === 'pdf') {
                const bytes = await response.arrayBuffer();
                if (new TextDecoder().decode(bytes.slice(0, 5)) !== '%PDF-') throw new Error('Invalid PDF');
                if (controller.signal.aborted) return;
                previewUrl = URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'}));
                const frame = document.createElement('iframe');
                frame.title = name;
                frame.src = previewUrl;
                viewer.replaceChildren(frame);
            } else {
                const text = type === 'txt' ? await response.text()
                    : (await (await loadWordPreview()).extractRawText({arrayBuffer: await response.arrayBuffer()})).value;
                if (controller.signal.aborted) return;
                const preview = document.createElement('pre');
                preview.textContent = text.trim() || 'This document has no text to preview.';
                viewer.replaceChildren(preview);
            }
        } catch (error) {
            if (controller.signal.aborted) return;
            previewMessage(viewer, error.name === 'AbortError'
                ? 'Preview was cancelled.'
                : 'Could not load this preview. Use Download to open the file.');
            viewer.append(open);
        } finally {
            open.disabled = false;
        }
    });
}

async function deleteFile(el) {
    if (!await confirmAction({
        title: 'Delete file',
        body: 'Delete <strong>' + escText(el.dataset.name) + '</strong> for ' + escText(el.dataset.student) +
              '? This cannot be undone.',
        confirmLabel: 'Delete file',
        tone: 'danger'
    })) return;
    fetch('../api/documents.php?section=files&action=delete', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: el.dataset.id })
    }).then(function(r) { return r.json(); }).then(function(res) {
        if (res.success) { showToast('File removed.', 'success'); setTimeout(function() { window.location.reload(); }, 500); }
        else showToast(res.message || 'Delete failed.', 'error');
    }).catch(function() { showToast('Network error.', 'error'); });
}

// ─── NOTIFY MISSING ─────────────────────────────────────
function notifyMissing() {
    var btn = document.getElementById('notifyBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending…';
    fetch('../api/documents.php?section=files&action=notify_missing', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({})
    }).then(function(r) { return r.json(); }).then(function(res) {
        if (res.success) {
            showToast(res.message || 'Students with missing documents notified.', 'success');
        } else {
            showToast(res.message || 'Failed to send notifications.', 'error');
        }
    }).catch(function() {
        showToast('Network error.', 'error');
    }).finally(function() {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-bell" aria-hidden="true"></i> Notify students';
    });
}

// ─── AI VALIDATE ────────────────────────────────────────
function validateDocument(docId, cb) {
    var fd = new FormData();
    fd.append('document_id', docId);
    fetch('../api/documents-ai.php?action=validate', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(d) { if (cb) cb(d); })
        .catch(function() { if (cb) cb(null); });
}

// Validate a single file row
function aiValidate(el) {
    var docId = el.dataset.id;
    var row = el.closest('.file-expand-row');
    el.disabled = true;
    el.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    validateDocument(docId, function(d) {
        el.disabled = false;
        if (!d || !d.success) {
            el.innerHTML = '<i class="fas fa-triangle-exclamation"></i>';
            el.title = 'Validation failed';
            return;
        }
        if (d.valid) {
            el.innerHTML = '<i class="fas fa-circle-check"></i>';
            el.className = 'action-btn valid-badge';
            el.title = 'Valid: ' + (d.reasoning || '');
            el.style.color = '#16a34a';
        } else {
            el.innerHTML = '<i class="fas fa-triangle-exclamation"></i>';
            el.className = 'action-btn invalid-badge';
            el.title = 'Invalid: ' + (d.reasoning || '');
            el.style.color = '#dc2626';
            // Highlight row
            row.style.background = '#fef2f2';
        }
        // Remove validate button, show result
    });
}
