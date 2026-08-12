<?php
require_once __DIR__ . '/auth.php';
require_login();

header('Content-Type: application/json');

$conn = db_connect();
$role = current_role();
$user = current_user();

function refValues(array &$arr): array {
    $refs = [];
    foreach ($arr as $k => $v) {
        $refs[$k] = &$arr[$k];
    }
    return $refs;
}
$year = isset($_GET['year']) ? trim($_GET['year']) : '';
$requestFor = isset($_GET['for']) ? trim($_GET['for']) : '';
$isClashRequest = ($requestFor === 'clash');
$deptScope = ($role === ROLE_DEPT_MAKER) ? user_department_scope() : null;
if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu') {
    $deptScope = null;
}
$teacherId = ($role === ROLE_TEACHER) ? ($user['teacher_id'] ?? null) : null;

$hasRoutineClassId = false;
$colRes = $conn->query("SHOW COLUMNS FROM Routine LIKE 'Class_ID'");
if ($colRes) {
    $hasRoutineClassId = ($colRes->num_rows > 0);
    $colRes->close();
}
$routineSelectPrefix = $hasRoutineClassId ? "r.Class_ID" : "NULL AS Class_ID";

$hasRoutineLabAssistant = false;
$colRes = $conn->query("SHOW COLUMNS FROM Routine LIKE 'Lab_Assistant_ID'");
if ($colRes) {
    $hasRoutineLabAssistant = ($colRes->num_rows > 0);
    $colRes->close();
}
$routineLabAssistantSelect = $hasRoutineLabAssistant ? "r.Lab_Assistant_ID" : "NULL AS Lab_Assistant_ID";

$sql = "SELECT $routineSelectPrefix, r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code, r.Teacher_ID, $routineLabAssistantSelect, r.Lab_ID, r.Class_Day, r.Class_Period, c.Course_Type
         FROM Routine r
         LEFT JOIN Course c ON c.Course_Code = r.Course_Code AND LOWER(TRIM(c.Dept)) = LOWER(TRIM(r.Dept))
         WHERE 1=1";
$types = '';
$params = [];

if ($year !== '') {
    $sql .= " AND r.Academic_Year=?";
    $types .= 's';
    $params[] = $year;
}

if ($deptScope && !$isClashRequest) {
    $sql .= " AND LOWER(TRIM(r.Dept))=?";
    $types .= 's';
    $params[] = strtolower($deptScope);
}

$sql .= " ORDER BY r.Academic_Year DESC, r.Dept, r.Semester, r.Class_Day, r.Class_Period";

if ($types !== '') {
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to prepare statement.']);
        exit;
    }
    $bindStack = array_merge([$types], $params);
    call_user_func_array([$stmt, 'bind_param'], refValues($bindStack));
    $stmt->execute();
    $res = $stmt->get_result();
} else {
    $res = $conn->query($sql);
}

$rows = [];
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
}

if (isset($stmt) && $stmt instanceof mysqli_stmt) {
    $stmt->close();
}

echo json_encode($rows);
?>
