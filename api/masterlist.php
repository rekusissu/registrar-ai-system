<?php
// ============================================================
//  API/MASTERLIST.PHP
//  Masterlist roster, plus the section-assignment writes.
//
//  The roster (GET) is a read. The writes below stamp
//  students.section, a [year][sem][###] code (11001 = year 1,
//  1st semester, section 1) built by shared/section_code.php.
//
//  Section codes are scoped by course + year level + semester,
//  NOT by school year, because the code has no S.Y. digit: the
//  same program and year across two intakes shares one section
//  space, and numbering it twice would hand the same code to two
//  different sets of students.
//
//  CSRF is enforced on include (shared/csrf_guard.php calls
//  requireCsrf() itself), so every POST below is already guarded.
// ============================================================

header('Content-Type: application/json');

require_once __DIR__ . '/../shared/config.php';
corsSameOrigin();
require_once __DIR__ . '/../shared/database.php';
require_once __DIR__ . '/../shared/session_config.php';
require_once __DIR__ . '/../shared/csrf_guard.php';
require_once __DIR__ . '/../shared/functions.php';
require_once __DIR__ . '/../shared/registrar_access.php';
require_once __DIR__ . '/../shared/schema.php';
require_once __DIR__ . '/../shared/masterlist_folders.php';

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}
// Admin + registrar only
if (!in_array(getCurrentUserRole(), ['super_admin','registrar_admin','staff'], true)) {
    echo json_encode(['success' => false, 'message' => 'Forbidden.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    $db = Database::getInstance();
    $maxPerSection = defined('MAX_STUDENTS_PER_SECTION') ? (int) MAX_STUDENTS_PER_SECTION : 50;

    if ($method === 'GET') {
        $courseFilter  = isset($_GET['course']) ? trim((string) $_GET['course']) : '';
        $yearFilter    = isset($_GET['year_level']) ? trim((string) $_GET['year_level']) : '';
        $sectionFilter = isset($_GET['section']) ? trim((string) $_GET['section']) : '';

        // Section-only, same rule the page renders from: an unplaced
        // student is a real enrolment but is not on the section list,
        // so a caller that exports or prints from this endpoint must not
        // get one either. Auto-assign (below) is unaffected - it reads the
        // students table directly, not this filtered roster.
        $sql = "SELECT * FROM students WHERE " . MASTERLIST_SECTION_ROSTER_SQL;
        $params = [];

        if ($courseFilter !== '') {
            $sql .= " AND TRIM(course) = ?";
            $params[] = $courseFilter;
        }
        if ($yearFilter !== '' && is_numeric($yearFilter)) {
            $sql .= " AND year_level = ?";
            $params[] = (int) $yearFilter;
        }
        if ($sectionFilter !== '') {
            $sql .= " AND TRIM(section) = ?";
            $params[] = $sectionFilter;
        }

        // section before last_name: a section is the unit a list is
        // handed off in, so one section's students have to land
        // together. Sorting by name first would interleave them.
        $sql .= " ORDER BY TRIM(course) ASC, COALESCE(year_level, 0) ASC, section ASC, last_name ASC, first_name ASC";

        $students = $db->fetchAll($sql, $params);

        echo json_encode([
            'success' => true,
            'max_per_section' => $maxPerSection,
            'total' => count($students),
            'students' => $students,
        ]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $action = (string) ($input['action'] ?? '');

        // A semester only counts if it is one of the three the code
        // format can express. Anything else becomes null (= 1st sem)
        // rather than being stored verbatim and then failing the
        // sectionCodeFromParts() digit rules.
        $readSemester = static function ($raw): ?string {
            $v = trim((string) $raw);
            return in_array($v, ['1st', '2nd', 'summer','T1','T2','T3'], true) ? $v : null;
        };

        // ─── LIST SECTIONS (grouped summaries) ───────────────
        if ($action === 'list_sections') {
            $sections = $db->fetchAll(
                "SELECT TRIM(course) AS course, year_level, semester, TRIM(section) AS section, COUNT(*) AS count
                 FROM students
                 WHERE " . MASTERLIST_SECTION_ROSTER_SQL . "
                 GROUP BY TRIM(course), year_level, semester, TRIM(section)
                 ORDER BY TRIM(course), year_level, section"
            );
            echo json_encode(['success' => true, 'sections' => $sections]);
            exit;
        }

        // ─── NEXT SECTION CODE ───────────────────────────────
        // The live preview behind the Create Section modal. Read-only
        // in effect: it looks up the next free number, it does not
        // reserve it, so two people previewing at once both see the
        // same number and the create path re-checks for a collision.
        if ($action === 'next_section') {
            $course = trim((string) ($input['course'] ?? ''));
            $year   = isset($input['year_level']) ? (int) $input['year_level'] : 0;
            $semester = $readSemester($input['semester'] ?? '');

            if ($course === '' || (($year < 1 || $year > 9) && !in_array($year,[11,12],true))) {
                echo json_encode(['success' => false, 'message' => 'Course and year level are required.']);
                exit;
            }

            $nextNumber = nextSectionNumber($course, $year, $semester);
            $code = sectionCodeFromParts($year, $semester, $nextNumber);

            echo json_encode(['success' => true, 'code' => $code, 'next_number' => $nextNumber]);
            exit;
        }

        if ($action === 'create_section') {
            require_once __DIR__ . '/../shared/shs_catalog.php';
            $course = trim((string) ($input['course'] ?? ''));
            $year = (int) ($input['year_level'] ?? 0);
            $semester = $readSemester($input['semester'] ?? '');
            $schoolYear = trim((string) ($input['school_year'] ?? ''));
            $isShs = isset(shsPrograms()[$course]);
            $major = $isShs ? trim((string) ($input['major'] ?? '')) : '';
            registrarRequireProgram($course);

            try {
                if (!isset(getOfferedCourses()[$course]) || $semester === null
                    || (!$isShs && !in_array($semester, ['1st', '2nd', 'summer'], true))
                    || !preg_match('/^(\d{4})-(\d{4})$/D', $schoolYear, $years)
                    || (int) $years[2] !== (int) $years[1] + 1) {
                    throw new InvalidArgumentException('Choose a program and academic period, and enter a school year such as 2026-2027.');
                }
                validateStudentAcademicPlacement(['course' => $course, 'year_level' => $year, 'semester' => $semester, 'major' => $major]);
                if (!db_table_exists('masterlist_sections')) {
                    throw new RuntimeException('Section storage is unavailable. Apply the masterlist_sections migration.');
                }

                $number = nextSectionNumber($course, $year, $semester);
                do {
                    $section = sectionCodeFromParts($year, $semester, $number++);
                    $inUse = $db->fetchColumn(
                        'SELECT id FROM students WHERE TRIM(course) = ? AND year_level = ? AND TRIM(section) = ? LIMIT 1',
                        [$course, $year, $section]
                    );
                } while ($inUse);
                $saved = ['course' => $course, 'year_level' => $year, 'semester' => $semester,
                          'school_year' => $schoolYear, 'section' => $section, 'major' => $major];
                $db->insert('masterlist_sections', $saved);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'That section number was just taken. Try creating the section again.']);
                exit;
            } catch (InvalidArgumentException | RuntimeException $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            }

            echo json_encode(['success' => true, 'message' => 'Section ' . $section . ' created.', 'path' => mlf_path($saved)]);
            exit;
        }

        // ─── BULK ASSIGN STUDENTS TO A SECTION ───────────────
        if ($action === 'bulk_assign_section') {
            $ids = array_values(array_filter(array_map('intval', (array) ($input['ids'] ?? []))));
            $section = trim((string) ($input['section'] ?? ''));
            if (empty($ids) || $section === '') {
                echo json_encode(['success' => false, 'message' => 'Select students and a section.']);
                exit;
            }

            // Context fields are stamped alongside the code so the
            // masterlist block a student lands in stays coherent with
            // the section they were just put into.
            $fields = ['section' => $section];
            foreach (['course', 'school_year'] as $col) {
                $v = trim((string) ($input[$col] ?? ''));
                if ($v !== '') $fields[$col] = $v;
            }
            if (isset($input['year_level']) && $input['year_level'] !== '') {
                $fields['year_level'] = (int) $input['year_level'];
            }
            if (isset($input['semester']) && $input['semester'] !== '') {
                $fields['semester'] = $readSemester($input['semester']);
            }
            if (isset($input['adviser_id']) && $input['adviser_id'] !== '') {
                $fields['adviser_id'] = (int) $input['adviser_id'];
            }
            if (isset($fields['course'])) {
                registrarRequireProgram($fields['course']);
            }
            $ids = array_values(array_unique($ids));
            if (!registrarHasAllPrograms()) {
                foreach ($ids as $sid) {
                    registrarRequireStudent($sid);
                }
            }

            // A section code is derived from the year level, so a
            // student with no year level cannot hold one. When this
            // request does not stamp a year level, reject the
            // selected year-less students by name rather than write a
            // code that contradicts their record.
            if (!isset($fields['year_level'])) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $yearless = $db->fetchAll(
                    "SELECT id, first_name, last_name FROM students
                     WHERE id IN ($placeholders)
                       AND (year_level IS NULL OR TRIM(IFNULL(year_level, '')) = '')",
                    $ids
                );
                if (!empty($yearless)) {
                    $names = array_map(
                        static fn($r) => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')),
                        $yearless
                    );
                    echo json_encode([
                        'success' => false,
                        'message' => 'These students have no year level set and cannot be assigned to a section: '
                            . implode(', ', $names) . '. Set their year level first.',
                    ]);
                    exit;
                }
            }

            require_once __DIR__.'/../shared/shs_catalog.php';
            $conn = $db->getConnection();
            $conn->beginTransaction();
            try {
                $saved = isset($fields['course'], $fields['year_level']) && db_table_exists('masterlist_sections')
                    ? $db->fetchOne('SELECT * FROM masterlist_sections WHERE course = ? AND year_level = ? AND section = ? FOR UPDATE',
                        [$fields['course'], $fields['year_level'], $section])
                    : null;
                if (!empty($input['saved_section']) && !$saved) {
                    throw new InvalidArgumentException('This section has changed. Reload the Masterlist before assigning students.');
                }
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $candidates = $db->fetchAll(
                    "SELECT course, year_level, major FROM students WHERE id IN ($marks) AND " . MASTERLIST_ENROLLED_SQL . " FOR UPDATE",
                    $ids
                );
                if (count($candidates) !== count($ids)) {
                    throw new InvalidArgumentException('Only students with Enrolled status can be assigned to a section.');
                }
                if ($saved) {
                    $fields['semester'] = $saved['semester'];
                    $fields['school_year'] = $saved['school_year'];
                    $matching = array_filter($candidates, static fn($student) =>
                        trim((string) $student['course']) === $saved['course']
                        && (int) $student['year_level'] === (int) $saved['year_level']
                        && ($saved['major'] === '' || trim((string) $student['major']) === $saved['major']));
                    if (count($matching) !== count($ids)) {
                        throw new InvalidArgumentException('Select students from this section’s program, year level, and strand if applicable.');
                    }
                }
                validateShsSectionAssignment($db, $ids, $fields);
                foreach ($ids as $sid) {
                    $db->update('students', $fields, 'id = ?', [$sid]);
                }
                $conn->commit();
            } catch (InvalidArgumentException $e) {
                $conn->rollBack();
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            } catch (Exception $e) {
                $conn->rollBack();
                throw $e;
            }

            echo json_encode([
                'success' => true,
                'message' => count($ids) . ' student(s) assigned to section ' . $section . '.',
                'updated' => count($ids),
            ]);
            exit;
        }

        // ─── EDIT SECTION (rename/move ALL students in it) ──
        if ($action === 'edit_section') {
            // Identify the section to edit via its old context + code.
            $oldCourse  = trim((string) ($input['old_course'] ?? ''));
            $oldYear    = isset($input['old_year_level']) ? (int) $input['old_year_level'] : 0;
            $oldSem     = $readSemester($input['old_semester'] ?? '');
            $oldSection = trim((string) ($input['old_section'] ?? ''));

            if ($oldCourse === '' || $oldSection === '') {
                echo json_encode(['success' => false, 'message' => 'Missing section to edit.']);
                exit;
            }

            registrarRequireProgram($oldCourse);
            $hasSavedSections = db_table_exists('masterlist_sections');
            $conn = $db->getConnection();
            $conn->beginTransaction();
            $saved = $hasSavedSections ? $db->fetchOne(
                'SELECT * FROM masterlist_sections WHERE course = ? AND year_level = ? AND section = ? FOR UPDATE',
                [$oldCourse, $oldYear, $oldSection]
            ) : null;
            if ($saved) {
                $oldSem = $saved['semester'];
            }
            $members = $db->fetchAll(
                "SELECT id FROM students
                 WHERE TRIM(course) = ? AND year_level = ?
                   AND TRIM(IFNULL(semester, '')) = ? AND TRIM(section) = ?
                   AND " . MASTERLIST_SECTION_ROSTER_SQL . " FOR UPDATE",
                [$oldCourse, $oldYear, (string) $oldSem, $oldSection]
            );

            if (!$members && !$saved) {
                $conn->rollBack();
                echo json_encode(['success' => false, 'message' => 'No students found in that section.']);
                exit;
            }

            $newCourse  = trim((string) ($input['course'] ?? $oldCourse)) ?: $oldCourse;
            $newYear    = isset($input['year_level']) && $input['year_level'] !== '' ? (int) $input['year_level'] : $oldYear;
            $newSemRaw  = trim((string) ($input['semester'] ?? ''));
            $newSem     = $newSemRaw !== '' ? $readSemester($newSemRaw) : $oldSem;
            $newSection = trim((string) ($input['section'] ?? $oldSection)) ?: $oldSection;
            $newSchoolYear = trim((string) ($input['school_year'] ?? ''));
            $newAdviser = isset($input['adviser_id']) && $input['adviser_id'] !== '' ? (int) $input['adviser_id'] : null;
            registrarRequireProgram($newCourse);

            if ((($newYear < 1 || $newYear > 9) && !in_array($newYear,[11,12],true))) {
                $conn->rollBack();
                echo json_encode(['success' => false, 'message' => 'A section needs a year level between 1 and 9, or Grade 11/12.']);
                exit;
            }

            // Uniqueness: if the code OR the block it lives in changes,
            // make sure the target is free. The members being moved are
            // excluded, or a rename to the code a section already holds
            // would collide with the rows doing the moving.
            if ($newSection !== $oldSection
                || $newCourse !== $oldCourse
                || $newYear !== $oldYear
                || (string) $newSem !== (string) $oldSem) {
                $memberIds = array_map('intval', array_column($members, 'id'));
                $collision = $db->fetchOne(
                    "SELECT id FROM students
                     WHERE TRIM(course) = ? AND year_level = ?
                       AND TRIM(IFNULL(semester, '')) = ? AND TRIM(section) = ?
                       " . ($memberIds ? "AND id NOT IN (" . implode(',', $memberIds) . ")" : "") . "
                     LIMIT 1",
                    [$newCourse, $newYear, (string) $newSem, $newSection]
                );
                $savedCollision = $hasSavedSections
                    && [$newCourse, $newYear, $newSection] !== [$oldCourse, $oldYear, $oldSection]
                    && $db->fetchOne('SELECT section FROM masterlist_sections WHERE course = ? AND year_level = ? AND section = ?',
                        [$newCourse, $newYear, $newSection]);
                if ($collision || $savedCollision) {
                    $conn->rollBack();
                    echo json_encode([
                        'success' => false,
                        'message' => 'Section code ' . $newSection . ' is already in use for '
                            . $newCourse . ' / Year ' . $newYear . '.',
                    ]);
                    exit;
                }
            }

            $fields = [
                'section'    => $newSection,
                'course'     => $newCourse,
                'year_level' => $newYear,
                'semester'   => $newSem,
            ];
            if ($newSchoolYear !== '') $fields['school_year'] = $newSchoolYear;
            if ($newAdviser !== null)  $fields['adviser_id'] = $newAdviser;

            require_once __DIR__.'/../shared/shs_catalog.php';
            try {
                if ($saved) {
                    $major = isset(shsPrograms()[$newCourse]) ? $saved['major'] : '';
                    validateStudentAcademicPlacement($fields + ['major' => $major]);
                    if ($newSem === null || ($major === '' && !in_array($newSem, ['1st', '2nd', 'summer'], true))
                        || !preg_match('/^' . $newYear . semesterDigit($newSem) . '[0-9]{3}$/D', $newSection)
                        || substr($newSection, -3) === '000') {
                        throw new InvalidArgumentException('The section code must match the year level and academic period.');
                    }
                    if ($newSchoolYear !== '' && (!preg_match('/^(\d{4})-(\d{4})$/D', $newSchoolYear, $years)
                        || (int) $years[2] !== (int) $years[1] + 1)) {
                        throw new InvalidArgumentException('Enter a school year such as 2026-2027.');
                    }
                    $db->update('masterlist_sections', [
                        'course' => $newCourse, 'year_level' => $newYear, 'section' => $newSection, 'semester' => $newSem,
                        'school_year' => $newSchoolYear ?: $saved['school_year'], 'major' => $major,
                    ], 'course = ? AND year_level = ? AND section = ?', [$oldCourse, $oldYear, $oldSection]);
                }
                validateShsSectionAssignment($db, array_column($members, 'id'), $fields);
                foreach ($members as $m) {
                    $db->update('students', $fields, 'id = ?', [(int) $m['id']]);
                }
                $conn->commit();
            } catch (InvalidArgumentException $e) {
                $conn->rollBack();
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            } catch (Exception $e) {
                $conn->rollBack();
                throw $e;
            }

            echo json_encode([
                'success' => true,
                'message' => 'Section updated. ' . count($members) . ' student(s) moved to ' . $newSection . '.',
                'updated' => count($members),
                'path' => mlf_path($fields),
            ]);
            exit;
        }

        // ─── AUTO-ASSIGN SECTIONS ────────────────────────────
        // The headline write. Fills the gaps in existing sections
        // first and only opens a new code once every existing one is
        // at the cap, so re-running it is close to a no-op: students
        // already placed keep the code they have.
        if ($action === 'assign_sections') {
            $requestedMax = isset($input['max_per_section']) ? (int) $input['max_per_section'] : $maxPerSection;
            // A cap of 0 or 10000 both produce a list no office can act
            // on, and neither is a number anyone meant to type. Fall
            // back to the configured cap rather than honouring it.
            if ($requestedMax < 1 || $requestedMax > 500) {
                $requestedMax = $maxPerSection;
            }

            $result = autoAssignStudentSections($requestedMax);

            $message = $result['updated'] > 0
                ? 'Assigned ' . $result['updated'] . ' student(s) to a section.'
                : 'No enrolled students with a year level are waiting for a section.';
            if ($result['skipped'] > 0) {
                $message .= ' ' . $result['skipped'] . ' student(s) skipped: missing year level or SHS strand.';
            }

            echo json_encode([
                'success' => true,
                'message' => $message,
                'max_per_section' => $requestedMax,
                'updated' => $result['updated'],
                'skipped' => $result['skipped'],
                'sections' => $result['sections'],
            ]);
            exit;
        }

        echo json_encode(['success' => false, 'message' => 'Unknown action.']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
} catch (Exception $e) {
    json_error($e);
}
