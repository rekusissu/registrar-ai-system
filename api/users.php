<?php
// ============================================================
//  API/USERS.PHP
//  User management API (admin-only).
//  CRUD: list, create, update, toggle is_active, reset password,
//  soft-delete (disable). Guards against self-disable and
//  removing the last active admin.
// ============================================================

header('Content-Type: application/json');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/functions.php';
require_once __DIR__ . '/../shared/password_policy.php';
require_once __DIR__ . '/../shared/auth_security.php';
require_once __DIR__ . '/../shared/registrar_vision.php';
requireCsrf();

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin'], true)) {
    echo json_encode(['success' => false, 'message' => 'Forbidden.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$db = Database::getInstance();
$id = isset($_GET['id']) ? intval($_GET['id']) : null;
$input = json_decode(file_get_contents('php://input'), true) ?: [];

$roles = ['super_admin', 'registrar_admin', 'staff', 'acad_officer', 'department_head', 'student'];

// ─── LIST ─────────────────────────────────────────────────────
if ($method === 'GET') {
    $q = trim($_GET['q'] ?? '');
    $role = trim($_GET['role'] ?? '');
    $params = [];
    $sql = "SELECT u.id, u.email, u.full_name, u.role, u.rfid_uid, u.is_active, u.created_at, u.updated_at,
                   u.student_id,
                   (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id=u.id AND a.action='login_success') AS last_login,
                   CONCAT(s.first_name, ' ', s.last_name) AS student_name,
                   s.student_number
            FROM users u
            LEFT JOIN students s ON s.id = u.student_id";
    $where = [];
    if ($q !== '') {
        $where[] = "(u.email LIKE ? OR u.full_name LIKE ?)";
        $params[] = "%$q%";
        $params[] = "%$q%";
    }
    if ($role !== '' && in_array($role, $roles, true)) {
        $where[] = "u.role = ?";
        $params[] = $role;
    }
    if ($where) $sql .= " WHERE " . implode(' AND ', $where);
    $sql .= " ORDER BY u.id ASC";
    $users = $db->fetchAll($sql, $params);
    echo json_encode(['success' => true, 'data' => $users]);
    exit;
}

// ─── CREATE ────────────────────────────────────────────────────
if ($method === 'POST') {
    $email = trim($input['email'] ?? '');
    $password = (string)($input['password'] ?? '');
    $fullName = trim($input['full_name'] ?? '');
    $role = $input['role'] ?? 'staff';
    if ($role === 'super_admin' || (getCurrentUserRole() === 'registrar_admin' && $role !== 'staff')) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'Registrar Admin may create Staff accounts only; additional Super Admin accounts are disabled.']); exit; }

    if (!isValidEmail($email)) {
        echo json_encode(['success' => false, 'message' => 'A valid email is required.']);
        exit;
    }
    $passwordCheck = checkPasswordPolicy($password, [$email, $fullName]);
    if (!$passwordCheck['valid']) {
        echo json_encode(['success' => false, 'message' => $passwordCheck['message']]);
        exit;
    }
    if ($fullName === '') {
        echo json_encode(['success' => false, 'message' => 'Full name is required.']);
        exit;
    }
    if (!in_array($role, $roles, true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid role.']);
        exit;
    }

    // Optional link to a student record (only meaningful for student accounts).
    $studentId = isset($input['student_id']) && $input['student_id'] !== '' ? (int) $input['student_id'] : null;
    if ($studentId) {
        $student = $db->fetchOne("SELECT id FROM students WHERE id = ?", [$studentId]);
        if (!$student) {
            echo json_encode(['success' => false, 'message' => 'Linked student record not found.']);
            exit;
        }
    }

    $existing = $db->fetchOne("SELECT id FROM users WHERE email = ?", [$email]);
    if ($existing) {
        echo json_encode(['success' => false, 'message' => 'An account with that email already exists.']);
        exit;
    }

    $photo = (string) ($input['identity_photo'] ?? '');
    if ($photo === '' || ($input['identity_photo_confirmed'] ?? false) !== true) {
        echo json_encode(['success' => false, 'photo_error' => true, 'message' => 'Add a 2×2 ID photo and confirm it belongs to this user.']);
        exit;
    }
    $checked = registrarVisionPhotoCheck($photo);
    if (!$checked['ok']) {
        echo json_encode(['success' => false, 'photo_error' => true, 'message' => $checked['message']]);
        exit;
    }

    $db->beginTransaction();
    try {
        $id = $db->insert('users', [
        'email'         => strtolower($email),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'full_name'     => $fullName,
        'role'          => $role,
        'student_id'    => $studentId,
        'is_active'     => 1,
        'created_at'    => date('Y-m-d H:i:s'),
        'updated_at'    => date('Y-m-d H:i:s'),
    ]);

        saveUserIdentityPhoto($db, $id, $checked);
        writeAuditActivity($db, $_SESSION['user_id'], 'user_create', null, 'users', $id, null, [
            'full_name' => $fullName, 'email' => strtolower($email), 'role' => $role,
            'is_active' => true, 'photo_on_file' => true,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        error_log('[user-create] ' . get_class($e));
        echo json_encode(['success' => false, 'message' => 'The account and ID photo could not be saved.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'User created.', 'data' => ['id' => $id]]);
    exit;
}

// ─── UPDATE / TOGGLE / RESET PASSWORD ─────────────────────────
if ($method === 'PUT' || $method === 'PATCH') {
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'User ID is required.']);
        exit;
    }
    $user = $db->fetchOne("SELECT * FROM users WHERE id = ?", [$id]);
    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'User not found.']);
        exit;
    }

    if (getCurrentUserRole() === 'registrar_admin' && ($user['role'] !== 'staff' || (isset($input['role']) && $input['role'] !== 'staff'))) { http_response_code(403); echo json_encode(['success'=>false,'message'=>'Registrar Admin may manage Staff accounts only.']); exit; }
    $action = $input['action'] ?? null;

    // ── Reset password (PATCH action=password) ──
    if ($action === 'password' || ($method === 'PATCH' && isset($input['password']))) {
        $password = (string)($input['password'] ?? '');
        $passwordCheck = checkPasswordPolicy($password, [
            (string) ($user['email'] ?? ''),
            (string) ($user['full_name'] ?? ''),
            (string) ($user['username'] ?? ''),
        ]);
        if (!$passwordCheck['valid']) {
            echo json_encode(['success' => false, 'message' => $passwordCheck['message']]);
            exit;
        }
        $db->beginTransaction();
        try {finalizePasswordChange($db,(int)$id,password_hash($password,PASSWORD_DEFAULT));writeAuditActivity($db, $_SESSION['user_id'], 'user_password_reset', 'Password changed by an administrator.', 'users', $id);$db->commit();}
        catch(Throwable $e){$db->rollBack();error_log('[user-password-reset] '.$e->getMessage());http_response_code(500);echo json_encode(['success'=>false,'message'=>'Password reset could not be completed.']);exit;}
        echo json_encode(['success' => true, 'message' => 'Password updated.']);
        exit;
    }

    // ── Toggle is_active (PATCH action=toggle or disable/enable) ──
    if ($method === 'PATCH' && in_array($action, ['toggle', 'enable', 'disable'], true)) {
        $newActive = $action === 'toggle' ? (int)(!$user['is_active']) : ($action === 'enable' ? 1 : 0);
        // Guard: cannot disable the currently logged-in account
        if ((int)$user['id'] === (int)$_SESSION['user_id'] && !$newActive) {
            echo json_encode(['success' => false, 'message' => 'You cannot disable your own account.']);
            exit;
        }
        // Guard: cannot disable the last active admin
        if ($user['role'] === 'super_admin' && !$newActive) {
            $adminCount = (int) $db->fetchColumn(
                "SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND is_active = 1 AND id != ?", [$id]
            );
            if ($adminCount === 0) {
                echo json_encode(['success' => false, 'message' => 'Cannot disable the last active admin account.']);
                exit;
            }
        }
        $db->update('users', [
            'is_active'  => $newActive,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
        if ((int) $user['is_active'] !== $newActive) {
            logActivity($_SESSION['user_id'], $newActive ? 'user_enable' : 'user_disable', null, 'users', $id,
                ['is_active' => (bool) $user['is_active']], ['is_active' => (bool) $newActive]);
        }
        echo json_encode(['success' => true, 'message' => $newActive ? 'User enabled.' : 'User disabled.']);
        exit;
    }

    // ── Update full_name / role (PUT) ──
    $fullName = trim($input['full_name'] ?? $user['full_name']);
    $role = $input['role'] ?? $user['role'];
    if ($fullName === '') {
        echo json_encode(['success' => false, 'message' => 'Full name is required.']);
        exit;
    }
    if (!in_array($role, $roles, true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid role.']);
        exit;
    }
    if ($role === 'super_admin' && $user['role'] !== 'super_admin') { http_response_code(403); echo json_encode(['success'=>false,'message'=>'An existing Super Admin is retained; additional Super Admin promotions are disabled.']); exit; }
    // Guard: cannot demote the last active super_admin away from super_admin
    if ($user['role'] === 'super_admin' && $role !== 'super_admin') {
        $adminCount = (int) $db->fetchColumn(
            "SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND is_active = 1 AND id != ?", [$id]
        );
        if ($adminCount === 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot demote the last active admin account.']);
            exit;
        }
    }
    // Optional relink to a student record (only meaningful for student accounts).
    $studentId = $user['student_id'];
    if (array_key_exists('student_id', $input)) {
        $newStudentId = $input['student_id'] !== '' ? (int) $input['student_id'] : null;
        if ($newStudentId) {
            $student = $db->fetchOne("SELECT id FROM students WHERE id = ?", [$newStudentId]);
            if (!$student) {
                echo json_encode(['success' => false, 'message' => 'Linked student record not found.']);
                exit;
            }
        }
        $studentId = $newStudentId;
    }

    $checked = null;
    if (!empty($input['identity_photo'])) {
        if (($input['identity_photo_confirmed'] ?? false) !== true) {
            echo json_encode(['success' => false, 'photo_error' => true, 'message' => 'Confirm this ID photo belongs to the user.']);
            exit;
        }
        $checked = registrarVisionPhotoCheck((string) $input['identity_photo']);
        if (!$checked['ok']) {
            echo json_encode(['success' => false, 'photo_error' => true, 'message' => $checked['message']]);
            exit;
        }
    }

    $db->beginTransaction();
    try {
        $previous = $db->fetchOne('SELECT full_name, role, student_id FROM users WHERE id=? FOR UPDATE', [$id]);
        $before = ['full_name' => $previous['full_name'], 'role' => $previous['role'],
            'student_id' => $previous['student_id'] === null ? null : (int) $previous['student_id']];
        $after = ['full_name' => $fullName, 'role' => $role, 'student_id' => $studentId === null ? null : (int) $studentId];
        $db->update('users', [
            'full_name'  => $fullName,
            'role'       => $role,
            'student_id' => $studentId,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
        if ($checked) {
            $hadPhoto = (bool) $db->fetchColumn('SELECT COUNT(*) FROM user_identity_photos WHERE user_id=?', [$id]);
            saveUserIdentityPhoto($db, $id, $checked);
            writeAuditActivity($db, $_SESSION['user_id'], 'user_photo_update', null, 'users', $id,
                ['photo_on_file' => $hadPhoto], ['photo_on_file' => true, 'operation' => $hadPhoto ? 'Replaced' : 'Added']);
        }
        $changed = array_keys(array_filter($after, static fn($value, $key) => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            $keys = array_flip($changed);
            writeAuditActivity($db, $_SESSION['user_id'], 'user_update', null, 'users', $id,
                array_intersect_key($before, $keys), array_intersect_key($after, $keys));
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        error_log('[user-update] ' . get_class($e));
        echo json_encode(['success' => false, 'message' => 'The account changes could not be saved.']);
        exit;
    }

    // If editing self, keep session name in sync
    if ((int)$user['id'] === (int)$_SESSION['user_id']) {
        $_SESSION['full_name'] = $fullName;
        $_SESSION['role'] = $role;
    }
    echo json_encode(['success' => true, 'message' => 'User updated.']);
    exit;
}

// ─── DELETE (soft: disable) ───────────────────────────────────
if ($method === 'DELETE' && $id) {
    $user = $db->fetchOne("SELECT * FROM users WHERE id = ?", [$id]);
    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'User not found.']);
        exit;
    }
    if ((int)$user['id'] === (int)$_SESSION['user_id']) {
        echo json_encode(['success' => false, 'message' => 'You cannot delete your own account.']);
        exit;
    }
    if (getCurrentUserRole() === 'registrar_admin' && $user['role'] !== 'staff') { http_response_code(403); echo json_encode(['success'=>false,'message'=>'Registrar Admin may manage Staff accounts only.']); exit; }
    if ($user['role'] === 'super_admin' && $user['is_active']) {
        $adminCount = (int) $db->fetchColumn(
            "SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND is_active = 1 AND id != ?", [$id]
        );
        if ($adminCount === 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete the last active admin account.']);
            exit;
        }
    }
    $db->update('users', [
        'is_active'  => 0,
        'updated_at' => date('Y-m-d H:i:s'),
    ], 'id = ?', [$id]);
    if ($user['is_active']) {
        logActivity($_SESSION['user_id'], 'user_delete', null, 'users', $id,
            ['is_active' => true], ['is_active' => false]);
    }
    echo json_encode(['success' => true, 'message' => 'User deleted (disabled).']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid request.']);
