<?php
require_once __DIR__ . '/auth.php';
require_login();

$conn = db_connect();
$role = current_role();
$user = current_user();
$deptScope = user_department_scope();
$teacherId = $user['teacher_id'] ?? null;
$isTeacher = ($role === ROLE_TEACHER);
$isBshuDeptMaker = ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu');
$deptFilterScope = ($role === ROLE_DEPT_MAKER && !$isBshuDeptMaker) ? $deptScope : null;
$teacherName = null;

function refValues(array &$arr): array {
    $refs = [];
    foreach ($arr as $k => $v) {
        $refs[$k] = &$arr[$k];
    }
    return $refs;
}

$departments = [];
$res = $conn->query("SELECT DISTINCT TRIM(Dept) AS Dept FROM Batch ORDER BY Dept");
while ($row = $res->fetch_assoc()) {
    if (!empty($row['Dept'])) {
        $departments[] = $row['Dept'];
    }
}
$res->close();

if ($deptFilterScope) {
    $departments = array_values(array_filter($departments, function ($item) use ($deptFilterScope) {
        return strtolower(trim($item)) === $deptFilterScope;
    }));
    if (empty($departments)) {
        $departments[] = strtoupper($deptFilterScope);
    }
}

$semesters = [];
$res = $conn->query("SELECT DISTINCT Semester FROM Batch ORDER BY Semester");
while ($row = $res->fetch_assoc()) {
    $semesters[] = (int)$row['Semester'];
}
$res->close();

if ($isTeacher && $teacherId) {
    $stmt = $conn->prepare("SELECT Teacher_Name FROM Teacher WHERE Teacher_ID=?");
    $stmt->bind_param('s', $teacherId);
    $stmt->execute();
    $stmt->bind_result($teacherName);
    $stmt->fetch();
    $stmt->close();
}

$dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'];
$roleLabels = [
    ROLE_SUPER_ADMIN => 'Super Admin',
    ROLE_ROUTINE_CELL_COORDINATOR => 'Routine Cell Coordinator',
    ROLE_DEPT_MAKER => 'Departmental Routine Maker',
    ROLE_TEACHER => 'Teacher'
];

function buildGridData(array $rows): array {
    $grid = [];
    foreach ($rows as $row) {
        $day = (int)($row['Class_Day'] ?? 0);
        $period = (int)($row['Class_Period'] ?? 0);
        if ($day < 1 || $day > 6 || $period < 1 || $period > 7) {
            continue;
        }
        $courseName = trim($row['Course_Name'] ?? '');
        $courseCode = trim($row['Course_Code'] ?? '');
        $courseLabel = $courseName !== '' ? $courseName . ' (' . $courseCode . ')' : $courseCode;
        $grid[$day][$period][] = [
            'course' => $courseLabel,
            'group' => strtoupper(trim($row['Class_Group'] ?? '')),
            'teacher' => trim($row['Teacher_Name'] ?? ($row['Teacher_ID'] ?? '')),
            'lab' => trim($row['Lab_Name'] ?? ($row['Lab_ID'] ?? '')),
            'semester' => $row['Semester'] ?? '',
            'academic_year' => $row['Academic_Year'] ?? '',
            'dept' => strtoupper(trim($row['Dept'] ?? '')),
        ];
    }
    return $grid;
}

function renderGridCell(array $grid, int $day, int $period): string {
    if (empty($grid[$day][$period])) {
        return '<div class="slot slot-empty">—</div>';
    }
    $chunks = [];
    foreach ($grid[$day][$period] as $entry) {
        $chunk = '<div class="slot">';
        if (!empty($entry['course'])) {
            $chunk .= '<div class="slot-course">' . htmlspecialchars($entry['course']) . '</div>';
        }
        $metaParts = [];
        if (!empty($entry['group'])) {
            $metaParts[] = 'Grp ' . $entry['group'];
        }
        if (!empty($entry['semester'])) {
            $metaParts[] = 'Sem ' . $entry['semester'];
        }
        if (!empty($entry['dept'])) {
            $metaParts[] = $entry['dept'];
        }
        if ($metaParts) {
            $chunk .= '<div class="slot-meta">' . htmlspecialchars(implode(' • ', $metaParts)) . '</div>';
        }
        if (!empty($entry['teacher'])) {
            $chunk .= '<div class="slot-teacher">' . htmlspecialchars($entry['teacher']) . '</div>';
        }
        if (!empty($entry['lab'])) {
            $chunk .= '<div class="slot-ay">Lab: ' . htmlspecialchars($entry['lab']) . '</div>';
        }
        if (!empty($entry['academic_year'])) {
            $chunk .= '<div class="slot-ay">' . htmlspecialchars($entry['academic_year']) . '</div>';
        }
        $chunk .= '</div>';
        $chunks[] = $chunk;
    }
    return implode('', $chunks);
}

$selectedDept = isset($_GET['dept']) ? trim($_GET['dept']) : ($departments[0] ?? '');
if ($deptFilterScope) {
    $selectedDept = $departments[0] ?? strtoupper($deptFilterScope);
}
$selectedDeptNorm = strtolower(trim($selectedDept));
$selectedYear = isset($_GET['year']) ? trim($_GET['year']) : '';
$selectedSemester = isset($_GET['semester']) ? trim($_GET['semester']) : '';
$selectedPersonalParity = isset($_GET['personal_parity']) ? strtolower(trim($_GET['personal_parity'])) : '';
if (!in_array($selectedPersonalParity, ['', 'even', 'odd'], true)) {
    $selectedPersonalParity = '';
}

$deptRows = [];
$deptGrid = [];
$querySql = "SELECT r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code, r.Teacher_ID,
                    r.Lab_ID, l.Lab_Name,
                    r.Class_Day, r.Class_Period, co.Course_Name, co.Course_Type, t.Teacher_Name
             FROM Routine r
             LEFT JOIN Course co ON co.Course_Code=r.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(r.Dept))
             LEFT JOIN Teacher t ON t.Teacher_ID = r.Teacher_ID
             LEFT JOIN Lab l ON l.Lab_ID = r.Lab_ID
             WHERE 1=1";
$types = '';
$params = [];

if ($selectedYear !== '') {
    $querySql .= " AND r.Academic_Year=?";
    $types .= 's';
    $params[] = $selectedYear;
}
if ($selectedDept !== '') {
    $querySql .= " AND LOWER(TRIM(r.Dept))=?";
    $types .= 's';
    $params[] = strtolower($selectedDept);
}
if ($selectedSemester !== '') {
    $querySql .= " AND r.Semester=?";
    $types .= 'i';
    $params[] = (int)$selectedSemester;
}
$querySql .= " ORDER BY r.Class_Day, r.Class_Period, r.Class_Group";

if ($types !== '') {
    $stmt = $conn->prepare($querySql);
    $bindStack = array_merge([$types], $params);
    call_user_func_array([$stmt, 'bind_param'], refValues($bindStack));
    $stmt->execute();
    $deptResult = $stmt->get_result();
} else {
    $deptResult = $conn->query($querySql);
}

if ($deptResult) {
    while ($row = $deptResult->fetch_assoc()) {
        $deptRows[] = $row;
    }
}
if (isset($stmt) && $stmt instanceof mysqli_stmt) {
    $stmt->close();
}
$deptGrid = buildGridData($deptRows);

$personalRows = [];
if ($role === ROLE_TEACHER && $teacherId) {
    $sql = "SELECT r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code,
                 r.Lab_ID, l.Lab_Name,
                 r.Class_Day, r.Class_Period, co.Course_Name, co.Course_Type
            FROM Routine r
            JOIN Course co ON co.Course_Code=r.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(r.Dept))
             LEFT JOIN Lab l ON l.Lab_ID = r.Lab_ID
            WHERE r.Teacher_ID=?";
    $personalTypes = 's';
    $personalParams = [$teacherId];
    if ($selectedYear !== '') {
        $sql .= " AND r.Academic_Year=?";
        $personalTypes .= 's';
        $personalParams[] = $selectedYear;
    }
    if ($selectedPersonalParity === 'even') {
        $sql .= " AND MOD(CAST(r.Semester AS UNSIGNED), 2) = 0";
    } elseif ($selectedPersonalParity === 'odd') {
        $sql .= " AND MOD(CAST(r.Semester AS UNSIGNED), 2) = 1";
    }
    $sql .= " ORDER BY r.Class_Day, r.Class_Period";
    
    $stmt = $conn->prepare($sql);
    $bindStack = array_merge([$personalTypes], $personalParams);
    call_user_func_array([$stmt, 'bind_param'], refValues($bindStack));
    $stmt->execute();
    $personalRes = $stmt->get_result();
    while ($row = $personalRes->fetch_assoc()) {
        $personalRows[] = $row;
    }
    $stmt->close();
}
$personalGrid = ($role === ROLE_TEACHER) ? buildGridData($personalRows) : [];
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Routines - Routine Management</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
    <link rel="stylesheet" href="style/view_routine_style.css">
</head>

<body>
    <?php app_topbar('View Routine'); ?>
    
    <div class="container-fluid">
        <header class="dashboard-header no-print">
            <div class="header-titles">
                <h2>System Routines</h2>
                <span class="pill">Role: <?php echo htmlspecialchars($roleLabels[$role] ?? 'User'); ?></span>
                <?php if ($deptScope): ?>
                    <span class="pill outline">Scope: <?php echo htmlspecialchars(strtoupper($deptScope)); ?></span>
                <?php endif; ?>
            </div>
        </header>

        <div class="card form-card no-print" style="margin-bottom: 24px; padding: 20px;">
            <form method="get" action="view_routine.php" class="filter-bar">
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="year">Academic Year</label>
                    <input type="text" name="year" id="year" placeholder="e.g., 2024-25" value="<?php echo htmlspecialchars($selectedYear); ?>">
                </div>
                
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="dept">Department</label>
                    <select name="dept" id="dept" <?php echo $deptFilterScope ? 'disabled' : ''; ?>>
                        <option value="" <?php echo $selectedDept === '' ? 'selected' : ''; ?>>All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                            <?php $sel = (strcasecmp($dept, $selectedDept) === 0) ? 'selected' : ''; ?>
                            <option value="<?php echo htmlspecialchars($dept); ?>" <?php echo $sel; ?>><?php echo htmlspecialchars($dept); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($deptFilterScope): ?>
                        <input type="hidden" name="dept" value="<?php echo htmlspecialchars($selectedDept); ?>">
                    <?php endif; ?>
                </div>
                
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="semester">Semester</label>
                    <select name="semester" id="semester">
                        <option value="">All Semesters</option>
                        <?php foreach ($semesters as $sem): ?>
                            <?php $sel = ($selectedSemester !== '' && (int)$selectedSemester === (int)$sem) ? 'selected' : ''; ?>
                            <option value="<?php echo $sem; ?>" <?php echo $sel; ?>>Semester <?php echo $sem; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn-primary">Apply Filters</button>
                </div>
            </form>
        </div>

        <div class="card routine-card" id="dept-routine">
            <div class="card-header flex-header">
                <div>
                    <h3 style="margin: 0; color: var(--primary-color);">
                        Department Routine: <?php echo htmlspecialchars($selectedDept !== '' ? strtoupper($selectedDept) : 'All'); ?>
                    </h3>
                    <p style="margin: 4px 0 0 0; color: var(--text-muted); font-size: 0.9rem;">
                        Semester: <?php echo htmlspecialchars($selectedSemester !== '' ? $selectedSemester : 'All'); ?> | 
                        AY: <?php echo htmlspecialchars($selectedYear !== '' ? $selectedYear : 'All'); ?>
                    </p>
                </div>
                <button type="button" class="btn-secondary no-print" onclick="exportRoutinePdf('dept-routine')">
                    Export to PDF
                </button>
            </div>
            
            <?php if (empty($deptRows)): ?>
                <div class="empty-state">No routine entries match the selected filters.</div>
            <?php else: ?>
                <div class="grid-scroll">
                    <table class="grid-table">
                        <thead>
                            <tr>
                                <th class="col-day">Day / Period</th>
                                <?php for ($p = 1; $p <= 7; $p++): ?>
                                    <th>Period <?php echo $p; ?></th>
                                <?php endfor; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php for ($d = 1; $d <= 6; $d++): ?>
                                <tr>
                                    <th class="row-day"><?php echo htmlspecialchars($dayNames[$d]); ?></th>
                                    <?php for ($p = 1; $p <= 7; $p++): ?>
                                        <td><?php echo renderGridCell($deptGrid, $d, $p); ?></td>
                                    <?php endfor; ?>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($role === ROLE_TEACHER): ?>
            <div class="card routine-card" id="personal-routine" style="margin-top: 32px;">
                <div class="card-header flex-header">
                    <div>
                        <h3 style="margin: 0; color: var(--primary-color);">
                            Personal Routine: <?php echo htmlspecialchars($teacherName ?: ($teacherId ? $teacherId : 'My Schedule')); ?>
                        </h3>
                        <p style="margin: 4px 0 0 0; color: var(--text-muted); font-size: 0.9rem;">
                            AY: <?php echo htmlspecialchars($selectedYear !== '' ? $selectedYear : 'All'); ?>
                            <?php echo $selectedPersonalParity !== '' ? ' | Parity: ' . htmlspecialchars(ucfirst($selectedPersonalParity)) : ''; ?>
                        </p>
                    </div>
                    <button type="button" class="btn-secondary no-print" onclick="exportRoutinePdf('personal-routine')">
                        Export to PDF
                    </button>
                </div>

                <form method="get" action="view_routine.php" class="filter-bar no-print" style="margin-bottom: 20px;">
                    <input type="hidden" name="year" value="<?php echo htmlspecialchars($selectedYear); ?>">
                    <input type="hidden" name="dept" value="<?php echo htmlspecialchars($selectedDept); ?>">
                    <input type="hidden" name="semester" value="<?php echo htmlspecialchars($selectedSemester); ?>">
                    
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="personal_parity">Semester Parity</label>
                        <select name="personal_parity" id="personal_parity">
                            <option value="" <?php echo $selectedPersonalParity === '' ? 'selected' : ''; ?>>All Semesters</option>
                            <option value="even" <?php echo $selectedPersonalParity === 'even' ? 'selected' : ''; ?>>Even Semesters Only</option>
                            <option value="odd" <?php echo $selectedPersonalParity === 'odd' ? 'selected' : ''; ?>>Odd Semesters Only</option>
                        </select>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="btn-secondary">Update View</button>
                    </div>
                </form>

                <?php if (!$teacherId): ?>
                    <div class="empty-state">No Teacher ID is linked to your account. Ask the administrator to update your profile.</div>
                <?php elseif (empty($personalRows)): ?>
                    <div class="empty-state">No routine entries found for your assignments.</div>
                <?php else: ?>
                    <div class="grid-scroll">
                        <table class="grid-table">
                            <thead>
                                <tr>
                                    <th class="col-day">Day / Period</th>
                                    <?php for ($p = 1; $p <= 7; $p++): ?>
                                        <th>Period <?php echo $p; ?></th>
                                    <?php endfor; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php for ($d = 1; $d <= 6; $d++): ?>
                                    <tr>
                                        <th class="row-day"><?php echo htmlspecialchars($dayNames[$d]); ?></th>
                                        <?php for ($p = 1; $p <= 7; $p++): ?>
                                            <td><?php echo renderGridCell($personalGrid, $d, $p); ?></td>
                                        <?php endfor; ?>
                                    </tr>
                                <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>

    <script>
        function exportRoutinePdf(targetId) {
            document.body.setAttribute('data-print-target', targetId);
            window.print();
        }
        window.addEventListener('afterprint', function () {
            document.body.removeAttribute('data-print-target');
        });
    </script>
</body>
</html>