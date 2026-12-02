<?php
// ============================================================
//  REGISTRAR/FILE-STORAGE.PHP
//  Digital File Storage — Upload / preview / download / delete
//  student documents. Per-student file view with missing-doc
//  detection, data quality report, and bulk notify.
// ============================================================

define('FILE_STORAGE_INLINE_PDF', true);
require_once __DIR__ . '/../shared/security_headers.php';
require_once __DIR__ . '/../shared/session_config.php';
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
requireRole('staff');
require_once __DIR__ . '/../shared/database.php';

$db = Database::getInstance();

// Required doc types for completeness check.
// The list itself now lives in shared/stored_file.php, because the View modal
// needs the same answer and a second hand-maintained copy would be free to
// drift from this one.
require_once __DIR__ . '/../shared/stored_file.php';
$requiredTypes = requiredDocumentTypes();

// Students (non-archived) for upload dropdown
$students = $db->fetchAll(
    "SELECT id, student_number, first_name, last_name, status,
            CONCAT(first_name,' ',last_name) AS name
     FROM students WHERE status != 'archived'
     ORDER BY last_name, first_name"
);

// All documents with student info
$files = $db->fetchAll(
    "SELECT d.*, CONCAT(s.first_name,' ',s.last_name) AS student_name, s.student_number
     FROM documents d LEFT JOIN students s ON d.student_id = s.id
     ORDER BY d.created_at DESC"
);

// Group files by student
$studentFiles = [];
$activeStudentIds = [];
foreach ($students as $student) {
    $id = (int) $student['id'];
    $activeStudentIds[$id] = true;
    $studentFiles[$id] = [
        'id' => $id, 'student_number' => $student['student_number'], 'student_name' => $student['name'],
        'files' => [], 'types_present' => [],
    ];
}
foreach ($files as $f) {
    $sid = (int)$f['student_id'];
    if (!isset($studentFiles[$sid])) {
        $studentFiles[$sid] = [
            'id' => $sid, 'student_number' => $f['student_number'] ?? '',
            'student_name' => $f['student_name'] ?? '—',
            'files' => [], 'types_present' => [],
        ];
    }
    $studentFiles[$sid]['files'][] = $f;
    $studentFiles[$sid]['types_present'][] = $f['doc_type'];
}

// Per-student missing counts
$missingCount = 0;
$coverage = array_fill_keys($requiredTypes, 0);
$studentMissing = [];
foreach ($studentFiles as $sid => &$info) {
    $info['types_present'] = array_unique($info['types_present']);
    $missing = array_diff($requiredTypes, $info['types_present']);
    $info['missing_types'] = $missing;
    $info['missing_count'] = count($missing);
    $studentMissing[$sid] = $info['missing_count'];
    if (isset($activeStudentIds[$sid])) {
        if ($info['missing_count'] > 0) $missingCount++;
        foreach (array_intersect($requiredTypes, $info['types_present']) as $type) {
            $coverage[$type]++;
        }
    }
}
unset($info);

$totalFiles  = count($files);
$sumBytes    = (int) $db->fetchColumn("SELECT COALESCE(SUM(file_size),0) FROM documents");

// ── Is each file actually on this server? ─────────────────────────
//
// Resolved here, up front, rather than inside the row markup, for two reasons:
// the banner at the top needs the total, and a page that discovers it is
// rendering 404s while it renders is too late to say anything useful about them.
//
// See shared/stored_file.php for the rule and why it checks the disk at all.
$fileUrlById  = [];   // id => loadable URL, or '' when the file is not here
$fileGoneById = [];   // id => true
foreach ($files as $f) {
    // F1: point at the authorising endpoint, not the raw uploads/ path.
    //
    // uploads/student_files/ and uploads/document_requirements/ are now
    // `Require all denied`, so a direct ../uploads/... link returns 403.
    // api/file-download.php checks the session, the role and ownership,
    // then streams the file with Content-Disposition: attachment.
    //
    // storedFileUrl() is still used to decide whether the file EXISTS on
    // this host (it checks the disk) — only the URL handed to the browser
    // changes.
    $onDisk = storedFileUrl($f['file_path'], '../');
    $id     = (int) $f['id'];
    if ($onDisk === '') {
        $fileUrlById[$id] = '';
        $fileGoneById[$id] = true;
    } else {
        $fileUrlById[$id] = '../api/file-download.php?id=' . $id;
    }
}
$missingFileCount = count($fileGoneById);

function fmtBytes($b) {
    if ($b >= 1073741824) return round($b / 1073741824, 1) . ' GB';
    if ($b >= 1048576) return round($b / 1048576, 1) . ' MB';
    if ($b >= 1024) return round($b / 1024, 1) . ' KB';
    return $b . ' B';
}
$isImage = function ($t) { return in_array(strtolower($t), ['jpg','jpeg','png','webp','gif']); };
$iconMap = ['pdf'=>'fa-file-pdf','doc'=>'fa-file-word','docx'=>'fa-file-word','xls'=>'fa-file-excel','xlsx'=>'fa-file-excel','txt'=>'fa-file-lines','zip'=>'fa-file-zipper','rar'=>'fa-file-zipper','odt'=>'fa-file-word','ods'=>'fa-file-excel','jpg'=>'fa-file-image','jpeg'=>'fa-file-image','png'=>'fa-file-image','webp'=>'fa-file-image'];
$colorMap = ['pdf'=>'#dc2626','doc'=>'#2563eb','docx'=>'#2563eb','xls'=>'#16a34a','xlsx'=>'#16a34a','txt'=>'#64748b','zip'=>'#7c3aed','rar'=>'#7c3aed','odt'=>'#2563eb','ods'=>'#16a34a','jpg'=>'#db2777','jpeg'=>'#db2777','png'=>'#db2777','webp'=>'#db2777'];

// Sort: missing-docs first, then alphabetical
$sortedStudents = $studentFiles;
usort($sortedStudents, function ($a, $b) use ($studentMissing) {
    $am = $studentMissing[$a['id']] ?? 0;
    $bm = $studentMissing[$b['id']] ?? 0;
    if ($am !== $bm) return $bm - $am;
    return strcasecmp($a['student_name'], $b['student_name']);
});

$page_title = $workspaceTitle = 'Digital File Storage';
$workspaceKicker = 'Document center';
$workspaceDescription = 'Find student files, upload documents, and check required document coverage.';
$workspaceIcon = 'folder-open';
$APP_ROOT = '../';
$ACTIVE_NAV = 'filestorage';
$body_page = 'file-storage';
$extra_css = ['users-workspace.css', 'registrar-metric-strip.css', 'file-storage-modern.css'];
$page_scripts = ['file-storage.js'];
$totalStudents = count($students);
$completeStudents = $totalStudents - $missingCount;
$storageMetrics = [
    ['Total files', number_format($totalFiles), 'blue'],
    ['Total storage', fmtBytes($sumBytes), 'violet'],
    ['Complete document sets', number_format($completeStudents), 'green'],
    ['Students missing documents', number_format($missingCount), 'amber'],
];
include '../includes/header.php';
include '../includes/sidebar.php';
?>
<main class="dashboard-main storage-page">
    <div class="dashboard-container uw-workspace" id="fileStorageWorkspace" data-account-workspace>
        <?php require __DIR__ . '/../includes/account-workspace-hero.php'; ?>

        <div class="stu-strip storage-summary" aria-label="File storage summary">
            <?php foreach ($storageMetrics as [$label, $value, $tone]): ?>
                <div class="stu-metric tone-<?= $tone ?>">
                    <p class="stu-metric-label"><?= $label ?></p>
                    <div class="stu-metric-value"><?= $value ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($missingFileCount > 0): ?>
            <div class="fs-alert" role="alert">
                <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                <div><strong><?= number_format($missingFileCount) ?> <?= $missingFileCount === 1 ? 'file is' : 'files are' ?> unavailable on this server.</strong>
                    Use <strong>Upload it again</strong> on the affected record to replace its missing file.</div>
            </div>
        <?php endif; ?>

        <section class="panel storage-library" aria-labelledby="storageLibraryTitle">
            <header class="fs-library-head">
                <h2 id="storageLibraryTitle"><i class="fa-solid fa-folder-open" aria-hidden="true"></i> Student files</h2>
                <div class="fs-library-actions">
                    <button type="button" class="btn btn-secondary" onclick="openModal('qualityModal')"><i class="fas fa-chart-pie" aria-hidden="true"></i> Data Quality</button>
                    <button type="button" class="btn btn-primary" onclick="openUpload()"><i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Upload File</button>
                </div>
            </header>
            <div class="fs-toolbar">
                <div class="fs-search">
                    <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" id="stuSearch" aria-label="Search students" placeholder="Search by name or student ID" autocomplete="off">
                    <button type="button" class="clear-btn" id="stuSearchClear" aria-label="Clear search"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                </div>
                <select id="docTypeFilter" class="fs-filter" aria-label="Document type" data-native>
                    <option value="">All document types</option>
                    <?php foreach (array_merge($requiredTypes, ['other']) as $type): ?>
                        <option value="<?= $type ?>"><?= ucfirst($type) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="storageStatusFilter" class="fs-filter" aria-label="Document status" data-native>
                    <option value="">All statuses</option>
                    <option value="missing">Missing documents</option>
                    <option value="complete">Complete</option>
                </select>
            </div>
            <div class="table-responsive">
            <table class="table">
                <thead><tr>
                    <th>Student</th><th>File library</th><th>Document status</th><th>Actions</th>
                </tr></thead>
                <tbody id="studentTableBody">
                <?php if (empty($sortedStudents)): ?>
                    <tr id="storageEmpty"><td colspan="4" class="fs-no-results">No students on file.</td></tr>
                <?php else: foreach ($sortedStudents as $stu):
                    $mc = $stu['missing_count'];
                    $searchStr = strtolower($stu['student_name'] . ' ' . $stu['student_number']);
                    $docTypes = implode(' ', $stu['types_present']);
                    $canUpload = isset($activeStudentIds[$stu['id']]);
                ?>
                    <tr data-search="<?= htmlspecialchars($searchStr) ?>" data-doctypes="<?= htmlspecialchars(strtolower($docTypes)) ?>" data-student-id="<?= $stu['id'] ?>" data-status="<?= $mc === 0 ? 'complete' : 'missing' ?>">
                        <td><div class="fs-student"><span class="fs-avatar" aria-hidden="true"><?= htmlspecialchars(mb_substr($stu['student_name'],0,1)) ?></span><div><strong><?= htmlspecialchars($stu['student_name']) ?></strong><small><?= htmlspecialchars($stu['student_number']) ?></small></div></div></td>
                        <td><div class="fs-library-count"><i class="fas fa-folder-open" aria-hidden="true"></i><strong><?= count($stu['files']) ?> <?= count($stu['files']) === 1 ? 'file' : 'files' ?></strong></div><small class="fs-subtext"><?= count($stu['types_present']) ?> document <?= count($stu['types_present']) === 1 ? 'type' : 'types' ?> uploaded</small></td>
                        <td><span class="fs-status <?= $mc === 0 ? 'complete' : 'incomplete' ?>"><i class="fas <?= $mc === 0 ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i> <?= $mc === 0 ? 'Complete' : $mc . ' required missing' ?></span><small class="fs-subtext"><?= count($requiredTypes) - $mc ?> of <?= count($requiredTypes) ?> required types</small></td>
                        <td><div class="action-group fs-student-actions">
                            <button class="fs-view-btn" onclick="toggleFiles(<?= $stu['id'] ?>)" aria-expanded="false" aria-controls="files-<?= $stu['id'] ?>"><i class="fas fa-folder-open"></i> <span>View files</span><i class="fas fa-chevron-down fs-chevron"></i></button>
                            <?php if ($canUpload): ?>
                            <button class="fs-upload-btn" onclick="quickUpload(<?= $stu['id'] ?>)" title="Upload to student" aria-label="Upload files for <?= htmlspecialchars($stu['student_name']) ?>"><i class="fas fa-upload"></i></button>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                    <tr class="file-expand-tr" id="files-<?= $stu['id'] ?>" style="display:none;">
                        <td colspan="4" style="padding:0;">
                            <div class="file-expand open">
                            <div class="fs-checklist"><div class="fs-section-heading"><strong>Required documents</strong><span><?= count($requiredTypes) - $mc ?> of <?= count($requiredTypes) ?> on file</span></div><div class="fs-type-list">
                            <?php foreach ($requiredTypes as $mt): $present = in_array($mt, $stu['types_present'], true); ?>
                                <span class="fs-type <?= $present ? 'present' : 'absent' ?>"><i class="fas <?= $present ? 'fa-circle-check' : 'fa-circle-minus' ?>"></i><?= ucfirst(htmlspecialchars($mt)) ?><small><?= $present ? 'Uploaded' : 'Missing' ?></small></span>
                            <?php endforeach; ?>
                            </div></div>
                            <div class="fs-section-heading fs-files-heading"><strong>Uploaded files</strong><span><?= count($stu['files']) ?> in this library</span></div>
                            <?php if (!$stu['files']): ?><p class="fs-empty-files">No files uploaded for this student.</p><?php endif; ?>
                            <?php foreach ($stu['files'] as $f):
                                $ext = strtolower(pathinfo($f['filename'], PATHINFO_EXTENSION));
                                $ic = $iconMap[$ext] ?? 'fa-file';
                                $cl = $colorMap[$ext] ?? '#94a3b8';
                                // Resolved up front (see $fileUrlById above), so a file
                                // that is not on this server produces no src, no href and
                                // no preview: the browser is never asked for something
                                // that will 404.
                                $fileUrl = $fileUrlById[(int) $f['id']] ?? '';
                                $fileGone = isset($fileGoneById[(int) $f['id']]);
                                $imageUrl = !$fileGone && $isImage($ext) && $stu['id']
                                    ? '../api/student-photo.php?student_id=' . $stu['id'] . '&document_id=' . (int) $f['id'] : '';
                            ?>
                                <div class="file-expand-row<?= $fileGone ? ' is-missing' : '' ?>" data-id="<?= (int)$f['id'] ?>" data-name="<?= htmlspecialchars($f['filename']) ?>" data-path="<?= htmlspecialchars($fileGone ? '' : $fileUrl) ?>" data-missing="<?= $fileGone ? '1' : '0' ?>" data-type="<?= htmlspecialchars($ext) ?>" data-image="<?= htmlspecialchars($imageUrl) ?>" data-doctype="<?= htmlspecialchars($f['doc_type'] ?? 'other') ?>" data-category="<?= htmlspecialchars($f['category'] ?? '') ?>" data-student="<?= htmlspecialchars($stu['student_name']) ?>" data-desc="<?= htmlspecialchars($f['description'] ?? '') ?>" data-ai-valid="<?= (int)($f['ai_valid'] ?? -1) ?>">
                                    <?php if ($fileGone): ?>
                                        <?php // An <img> here would be a 404 and a broken-image
                                              // glyph, and the Download link would 404 too: two
                                              // console errors and nothing a clerk can act on. ?>
                                        <div class="file-icon" style="background:#fef2f2;color:#dc2626;" title="Recorded in the database, but the file is not on this server"><i class="fas fa-file-circle-xmark"></i></div>
                                    <?php elseif ($imageUrl): ?>
                                        <img src="<?= htmlspecialchars($imageUrl) ?>" alt="" class="thumb" loading="lazy">
                                    <?php else: ?>
                                        <div class="file-icon" style="background:<?= $cl ?>14;color:<?= $cl ?>;"><i class="fas <?= $ic ?>"></i></div>
                                    <?php endif; ?>
                                    <div style="flex:1;min-width:0;">
                                        <div class="fname"><?= htmlspecialchars($f['filename']) ?></div>
                                        <div class="fmeta">
                                            <span class="chip blue" style="font-size:10px;"><?= htmlspecialchars(ucfirst($f['doc_type'])) ?></span>
                                            &middot; <?= fmtBytes((int)$f['file_size']) ?>
                                            &middot; <?= date('M d, Y', strtotime($f['created_at'])) ?>
                                            <?php if ($f['description']): ?> &middot; <?= htmlspecialchars($f['description']) ?><?php endif; ?>
                                        </div>
                                        <?php if ($fileGone): ?>
                                            <?php // Name the fault, and offer the one action that
                                                  // fixes it. "Missing document" already means
                                                  // something else on this page - a required
                                                  // document a student has not supplied - so
                                                  // this says precisely what is wrong: the file
                                                  // itself is not on this server. ?>
                                            <div class="fs-gone">
                                                <i class="fas fa-triangle-exclamation"></i>
                                                Not on this server &mdash; the record is here, the file was never deployed to this host.
                                                                                                <?php if ($canUpload): ?>
                                                    <button type="button" class="fs-gone-btn" onclick="reuploadMissing(this.closest('.file-expand-row'), <?= (int) $stu['id'] ?>)">Upload it again</button>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="action-group">
                                        <?php $av = (int)($f['ai_valid'] ?? -1); ?>
                                        <?php if ($f['doc_type'] === 'health'): ?>
                                            <span class="chip blue">Manual review</span>
                                        <?php elseif ($av === 1): ?>
                                            <span class="action-btn" style="color:#16a34a;cursor:default;" title="AI Valid: <?= htmlspecialchars($f['ai_validation_note'] ?? 'Verified') ?>"><i class="fas fa-circle-check"></i></span>
                                        <?php elseif ($av === 0): ?>
                                            <span class="action-btn" style="color:#dc2626;cursor:default;background:#fef2f2;" title="AI Flagged: <?= htmlspecialchars($f['ai_validation_note'] ?? 'Invalid document') ?>"><i class="fas fa-triangle-exclamation"></i></span>
                                        <?php else: ?>
                                            <button class="action-btn" onclick="aiValidate(this)" data-id="<?= (int)$f['id'] ?>" title="AI Validate this document" style="color:#8b5cf6;"><i class="fas fa-robot"></i><span>Validate</span></button>
                                        <?php endif; ?>
                                        <?php if ($fileGone): ?>
                                            <span class="action-btn" style="color:#94a3b8;cursor:default;" title="Preview unavailable &mdash; the file is not on this server"><i class="fas fa-eye-slash"></i></span>
                                            <span class="action-btn" style="color:#94a3b8;cursor:default;" title="Download unavailable &mdash; the file is not on this server"><i class="fas fa-download"></i></span>
                                        <?php else: ?>
                                            <button class="action-btn view" onclick="previewFile(this.closest('.file-expand-row'))" title="Preview" aria-label="Preview"><i class="fas fa-eye" aria-hidden="true"></i><span>Preview</span></button>
                                            <a class="action-btn download" href="<?= htmlspecialchars($fileUrl) ?>" title="Download" download><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></a>
                                        <?php endif; ?>
                                        <button class="action-btn delete" onclick="deleteFile(this.closest('.file-expand-row'))" title="Delete" aria-label="Delete file"><i class="fas fa-trash-alt"></i></button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                <tr id="storageNoResults" hidden><td colspan="4" class="fs-no-results">No students match these filters.</td></tr>
                </tbody>
            </table>
            </div>
            <div class="table-footer">
                <div class="info-text" role="status">Showing <strong id="storageTotalCount"><?= count($sortedStudents) ?></strong> of <strong><?= count($sortedStudents) ?></strong> students</div>
            </div>
        </section>
    </div>
</main>

<div class="modal-overlay fs-overlay" id="uploadModal" role="dialog" aria-modal="true" aria-labelledby="storageUploadTitle">
    <form class="modal-content fs-dialog" id="uploadForm" method="post">
        <header class="fs-dialog-head">
            <span class="fs-dialog-icon"><i class="fas fa-cloud-arrow-up" aria-hidden="true"></i></span>
            <div class="fs-dialog-title"><p>Digital File Storage</p><h2 id="storageUploadTitle">Upload student file</h2></div>
            <button type="button" class="fs-dialog-close" onclick="closeModal('uploadModal')" aria-label="Close upload"><i class="fas fa-xmark" aria-hidden="true"></i></button>
        </header>
        <div class="fs-dialog-body">
            <p id="upReplaceNotice" class="fs-notice" hidden></p>
            <div class="fs-dialog-grid fs-upload-grid">
                <section class="fs-dialog-section" aria-labelledby="uploadRecordTitle">
                    <h3 id="uploadRecordTitle">Student and document details</h3>
                    <div class="fs-field"><label for="upStudent">Student <span aria-hidden="true">*</span></label>
                        <select id="upStudent" class="form-control" data-searchable required>
                            <option value="">Select a student</option>
                            <?php foreach ($students as $student): ?>
                                <option value="<?= (int) $student['id'] ?>"><?= htmlspecialchars($student['student_number'] . ' — ' . $student['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fs-field-pair">
                        <div class="fs-field"><label for="upType">Document type</label>
                            <select id="upType" class="form-control" data-native>
                                <?php foreach (array_merge($requiredTypes, ['other']) as $type): ?>
                                    <option value="<?= $type ?>"><?= ucfirst($type) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fs-field"><label for="upCategory">Category <small>Optional</small></label>
                            <input type="text" id="upCategory" class="form-control" placeholder="e.g. Form 137">
                        </div>
                    </div>
                    <div class="fs-field"><label for="upDesc">Description <small>Optional</small></label>
                        <textarea id="upDesc" class="form-control" rows="2" placeholder="Add details about this file"></textarea>
                    </div>
                </section>
                <section class="fs-dialog-section fs-file-selection" aria-labelledby="uploadFileTitle">
                    <h3 id="uploadFileTitle">Choose file</h3>
                    <button type="button" id="upDropzone" class="dropzone" aria-describedby="upFileHelp">
                        <span class="fs-drop-icon"><i class="fas fa-file-arrow-up" aria-hidden="true"></i></span>
                        <strong>Browse files</strong><span>or drop one file here</span>
                    </button>
                    <input type="file" id="upFile" accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.webp,.txt,.odt,.ods,.zip,.rar" hidden>
                    <p id="upFileHelp" class="fs-dialog-help">PDF, Office documents, images, text and archives. Up to 25 MB.</p>
                    <p id="upFileName" class="fs-selected-file" role="status">No file selected.</p>
                </section>
            </div>
        </div>
        <footer class="fs-dialog-footer">
            <span id="upError" role="alert"></span>
            <button type="button" class="btn btn-secondary" onclick="closeModal('uploadModal')">Cancel</button>
            <button type="submit" class="btn btn-primary" id="upSubmit"><i class="fas fa-upload" aria-hidden="true"></i> Upload file</button>
        </footer>
    </form>
</div>

<div class="modal-overlay fs-overlay" id="previewModal" role="dialog" aria-modal="true" aria-labelledby="storagePreviewTitle">
    <div class="modal-content fs-dialog fs-preview-dialog">
        <header class="fs-dialog-head">
            <span class="fs-dialog-icon"><i class="fas fa-file-lines" aria-hidden="true"></i></span>
            <div class="fs-dialog-title"><p>Digital File Storage</p><h2 id="storagePreviewTitle">File preview</h2></div>
            <button type="button" class="fs-dialog-close" onclick="closeModal('previewModal')" aria-label="Close preview"><i class="fas fa-xmark" aria-hidden="true"></i></button>
        </header>
        <div class="fs-dialog-body">
            <div class="fs-preview-summary"><h3 id="pvFileName"></h3><p id="pvMeta"></p></div>
            <div id="pvContent" class="fs-preview-viewer"></div>
        </div>
        <footer class="fs-dialog-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModal('previewModal')">Close</button>
            <a id="pvDownload" class="btn btn-primary" download><i class="fas fa-download" aria-hidden="true"></i> Download</a>
        </footer>
    </div>
</div>

<div class="modal-overlay fs-overlay" id="qualityModal" role="dialog" aria-modal="true" aria-labelledby="storageQualityTitle">
    <div class="modal-content fs-dialog fs-quality-dialog">
        <header class="fs-dialog-head">
            <span class="fs-dialog-icon"><i class="fas fa-shield-halved" aria-hidden="true"></i></span>
            <div class="fs-dialog-title"><p>Digital File Storage</p><h2 id="storageQualityTitle">File data quality</h2></div>
            <button type="button" class="fs-dialog-close" onclick="closeModal('qualityModal')" aria-label="Close data quality"><i class="fas fa-xmark" aria-hidden="true"></i></button>
        </header>
        <div class="fs-dialog-body fs-quality-body">
            <div class="fs-quality-summary">
                <span><strong><?= number_format($totalStudents) ?></strong> students</span>
                <span><strong><?= number_format($completeStudents) ?></strong> complete</span>
                <span><strong><?= number_format($missingCount) ?></strong> missing documents</span>
            </div>
            <div class="fs-dialog-grid">
                <section class="fs-dialog-section" aria-labelledby="coverageTitle">
                    <h3 id="coverageTitle">Required document coverage</h3>
                    <div class="fs-coverage">
                        <?php foreach ($coverage as $type => $have): $percent = $totalStudents > 0 ? (int) round(100 * $have / $totalStudents) : 0; ?>
                            <div class="fs-coverage-row">
                                <label for="fsCoverage-<?= $type ?>"><?= ucfirst($type) ?></label>
                                <span><?= $have ?> of <?= $totalStudents ?> <strong><?= $percent ?>%</strong></span>
                                <progress id="fsCoverage-<?= $type ?>" value="<?= $percent ?>" max="100"></progress>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="fs-dialog-section fs-quality-queue" aria-labelledby="followUpTitle">
                    <h3 id="followUpTitle">Students needing documents</h3>
                    <?php if ($missingCount > 0): ?>
                    <ul class="fs-quality-list">
                        <?php foreach ($sortedStudents as $student): ?>
                            <?php if (!isset($activeStudentIds[$student['id']]) || $student['missing_count'] === 0) continue; ?>
                            <li><button type="button" class="fs-quality-student" onclick="closeModal('qualityModal'); quickUpload(<?= (int) $student['id'] ?>)">
                                <span><strong><?= htmlspecialchars($student['student_name']) ?></strong><small><?= htmlspecialchars($student['student_number']) ?> · <?= $student['missing_count'] ?> missing</small></span>
                                <i class="fas fa-file-arrow-up" aria-hidden="true"></i>
                            </button></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?><p class="fs-dialog-help">No students are missing required documents.</p><?php endif; ?>
                </section>
            </div>
        </div>
        <footer class="fs-dialog-footer">
            <span></span>
            <button type="button" class="btn btn-secondary" onclick="closeModal('qualityModal')">Close</button>
            <?php if ($missingCount > 0): ?>
                <button type="button" class="btn btn-primary" id="notifyBtn" onclick="notifyMissing()"><i class="fas fa-bell" aria-hidden="true"></i> Notify students</button>
            <?php endif; ?>
        </footer>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
