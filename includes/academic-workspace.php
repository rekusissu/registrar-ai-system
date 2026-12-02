<div class="aw-command">
    <nav class="aw-tabs" aria-label="Academic workspace">
        <button type="button" class="is-active" data-workspace-tab="students" aria-controls="awStudents" aria-pressed="true"><i class="fas fa-address-card" aria-hidden="true"></i> Student records</button>
        <button type="button" data-workspace-tab="review" aria-controls="awReview" aria-pressed="false"><i class="fas fa-inbox" aria-hidden="true"></i> Incoming grades</button>
        <button type="button" data-workspace-tab="corrections" aria-controls="awCorrections" aria-pressed="false"><i class="fas fa-clipboard-check" aria-hidden="true"></i> Corrections</button>
    </nav>
    <form method="get" class="aw-period-filter">
        <input type="hidden" name="view" id="awView" value="students">
        <label for="awTermSelect">Academic period</label>
        <select id="awTermSelect" name="term" onchange="this.form.submit()">
            <?php foreach ($years as $year): foreach ($SEMESTERS as $semester): $value = $year.' '.$semester; ?>
                <option value="<?= htmlspecialchars($value) ?>" <?= $value === $termCanonical ? 'selected' : '' ?>><?= htmlspecialchars(termLabel($year, $semester)) ?></option>
            <?php endforeach; endforeach; ?>
        </select>
    </form>
</div>

<section id="awStudents" aria-labelledby="awStudentTitle">
    <div class="aw-summary">
        <div><i class="fas fa-users" aria-hidden="true"></i><span>Students in directory<strong><?= count($rows) ?></strong></span></div>
        <div><i class="fas fa-book-open" aria-hidden="true"></i><span>Term records on file<strong><?= count($termRecords) ?></strong></span></div>
        <div><i class="fas fa-hourglass-half" aria-hidden="true"></i><span>Without a term record<strong><?= count($rows) - count($termRecords) ?></strong></span></div>
    </div>
    <div class="aw-card">
        <div class="aw-table-head"><div><h2 id="awStudentTitle">Student directory</h2><p>Open a student’s record to see their academic periods.</p></div></div>
        <div class="aw-filters">
            <label>Find a student<input id="awSearch" type="search" placeholder="Search name or student ID"></label>
            <label>Current program<select id="awProgram"><option value="">All programs</option><?php foreach (array_unique(array_column($rows, 'program')) as $course): ?><option><?= htmlspecialchars($course) ?></option><?php endforeach; ?></select></label>
        </div>
        <div class="aw-table-scroll" tabindex="0" role="region" aria-label="Student records">
            <table class="aw-table"><thead><tr><th scope="col">Student</th><th scope="col">Current program</th><th scope="col">Terms on file</th><th scope="col">Selected term</th><th scope="col">Action</th></tr></thead><tbody>
            <?php foreach ($rows as $student):
                $sid = (int) $student['id'];
                $term = $termRecords[$sid] ?? null;
                $grades = $termGradesByStudent[$sid] ?? [];
                $demo = in_array('demo', array_column($grades, 'source_system'), true);
                $accepted = !$demo && !empty($term['accepted_at']);
                $state = $demo ? 'Demo record' : ($accepted ? 'Previously accepted' : ($grades ? 'Grades on file' : 'Awaiting source records'));
            ?>
                <tr data-aw-student data-program="<?= htmlspecialchars($student['program']) ?>" data-search="<?= htmlspecialchars($student['name'].' '.$student['number']) ?>">
                    <td><div class="aw-person"><span class="aw-avatar" aria-hidden="true"><?= htmlspecialchars(ah_initials($student['name'])) ?></span><div><strong><?= htmlspecialchars($student['name']) ?></strong><small><?= htmlspecialchars($student['number'] ?: 'No student number') ?></small></div></div></td>
                    <td><?= htmlspecialchars(ahProgramShort($student['program']) ?: 'Unassigned') ?><small><?= htmlspecialchars($student['level'] ? ((int) $student['level'] >= 11 ? 'Grade ' : 'Year ') . $student['level'] : 'Level not recorded') ?></small></td>
                    <td><?= count($careerTerms[$sid] ?? []) ?></td>
                    <td><span class="aw-badge <?= $accepted ? 'green' : ($demo ? 'amber' : '') ?>"><?= $state ?></span></td>
                    <td><button type="button" class="aw-view ah-view" data-view="<?= $sid ?>">Open record <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <p class="aw-empty" id="awEmpty" <?= $rows ? 'hidden' : '' ?>>No students match your search.</p>
        <div class="aw-table-foot" id="awCount" role="status"><?= count($rows) ?> student <?= count($rows) === 1 ? 'record' : 'records' ?></div>
    </div>
</section>
