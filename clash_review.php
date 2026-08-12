<?php
require_once __DIR__ . '/auth.php';
require_login([ROLE_SUPER_ADMIN, ROLE_ROUTINE_CELL_COORDINATOR]);

$conn = db_connect();
$year = isset($_GET['year']) ? trim($_GET['year']) : '';
$dept = isset($_GET['dept']) ? trim($_GET['dept']) : '';
$semester = isset($_GET['semester']) ? trim($_GET['semester']) : '';

$dayNames = [1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday'];

$sql = "SELECT r1.Class_Day, r1.Class_Period, r1.Teacher_ID, (r1.Semester % 2) AS Semester_Parity,
               GROUP_CONCAT(CONCAT(r1.Dept,' / Sem ',r1.Semester,' / ',r1.Course_Code,' / ',COALESCE(t.Teacher_Name,r1.Teacher_ID)) ORDER BY r1.Dept, r1.Semester SEPARATOR ' || ') AS detail_text,
               COUNT(*) AS clash_count
        FROM Routine r1
        LEFT JOIN Teacher t ON t.Teacher_ID = r1.Teacher_ID
        WHERE r1.Teacher_ID IS NOT NULL AND r1.Teacher_ID <> ''";
$types = '';
$params = [];
if ($year !== '') {
    $sql .= " AND r1.Academic_Year=?";
    $types .= 's';
    $params[] = $year;
}
if ($dept !== '') {
    $sql .= " AND LOWER(TRIM(r1.Dept))=?";
    $types .= 's';
    $params[] = strtolower($dept);
}
if ($semester !== '') {
    $sql .= " AND r1.Semester=?";
    $types .= 'i';
    $params[] = (int)$semester;
}
$sql .= " GROUP BY r1.Teacher_ID, r1.Class_Day, r1.Class_Period, (r1.Semester % 2) HAVING COUNT(*) > 1 ORDER BY r1.Class_Day, r1.Class_Period, r1.Teacher_ID, Semester_Parity";

function refValues(array &$arr): array {
    $refs = [];
    foreach ($arr as $k => $v) {
        $refs[$k] = &$arr[$k];
    }
    return $refs;
}

if ($types !== '') {
    $stmt = $conn->prepare($sql);
    $bindStack = array_merge([$types], $params);
    call_user_func_array([$stmt, 'bind_param'], refValues($bindStack));
    $stmt->execute();
    $res = $stmt->get_result();
} else {
    $res = $conn->query($sql);
}

$clashes = [];
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $clashes[] = $row;
    }
}
if (isset($stmt) && $stmt instanceof mysqli_stmt) {
    $stmt->close();
}
$conn->close();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Clash Review</title>
    <style>
        body { font-family: Arial, sans-serif; margin:24px; background:#f4f6fb; }
        h1 { margin-top:0; }
        form { background:#fff; padding:16px; border-radius:8px; box-shadow:0 4px 12px rgba(0,0,0,0.08); display:flex; gap:12px; flex-wrap:wrap; }
        label { display:block; font-weight:600; margin-bottom:4px; }
        input[type=text], input[type=number] { padding:8px; width:220px; }
        .card { background:#fff; border-radius:8px; padding:16px; margin-top:18px; box-shadow:0 4px 12px rgba(0,0,0,0.08); }
        .clash { border:1px solid #f0b4b4; background:#fff6f6; border-radius:8px; padding:12px; margin-top:12px; }
        .meta { color:#666; font-size:12px; }
        .empty { color:#777; }
    </style>
</head>
<body>
    <?php app_topbar('Clash Review'); ?>
    <h1>Clash Review</h1>
    <form method="get" action="clash_review.php">
        <div>
            <label for="year">Academic Year</label>
            <input type="text" id="year" name="year" value="<?php echo htmlspecialchars($year); ?>" placeholder="2024-25">
        </div>
        <div>
            <label for="dept">Department</label>
            <input type="text" id="dept" name="dept" value="<?php echo htmlspecialchars($dept); ?>" placeholder="Optional">
        </div>
        <div>
            <label for="semester">Semester</label>
            <input type="number" id="semester" name="semester" value="<?php echo htmlspecialchars($semester); ?>" min="1" max="12" placeholder="Optional">
        </div>
        <div style="align-self:flex-end;">
            <button type="submit">Filter</button>
        </div>
    </form>

    <div class="card">
        <?php if (empty($clashes)): ?>
            <p class="empty">No teacher clashes found for the selected filters.</p>
        <?php else: ?>
            <?php foreach ($clashes as $row): ?>
                <div class="clash">
                    <div><strong><?php echo htmlspecialchars($dayNames[(int)$row['Class_Day']] ?? $row['Class_Day']); ?></strong> period <?php echo htmlspecialchars($row['Class_Period']); ?></div>
                    <div class="meta">Teacher: <?php echo htmlspecialchars($row['Teacher_ID']); ?> | Semester parity: <?php echo ((int)$row['Semester_Parity'] === 0) ? 'Even' : 'Odd'; ?> | Conflicts: <?php echo htmlspecialchars($row['clash_count']); ?></div>
                    <div><?php echo htmlspecialchars(str_replace(' || ', ' | ', $row['detail_text'] ?? '')); ?></div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</body>
</html>
