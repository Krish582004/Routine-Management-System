<?php
require_once __DIR__ . '/auth.php';
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
$deptScope = user_department_scope();
$currentRole = current_role();
$isBshuDeptMaker = ($currentRole === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu');
$isNonBshuDeptMaker = ($currentRole === ROLE_DEPT_MAKER && !$isBshuDeptMaker);
mysqli_report(MYSQLI_REPORT_OFF);
// process_routine.php - Save routine from 6x7 grid (Days x Periods)
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "routine";
$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) { die("Connection failed: " . $conn->connect_error); }

// Helper to pass references for bind_param via call_user_func_array
function refValues(array &$arr){
  $refs = [];
  foreach($arr as $k => $v){ $refs[$k] = &$arr[$k]; }
  return $refs;
}

$dayNames = [
  1 => 'Monday',
  2 => 'Tuesday',
  3 => 'Wednesday',
  4 => 'Thursday',
  5 => 'Friday',
  6 => 'Saturday'
];

$specialClassCatalog = [
  'MAR' => 'MAR',
  'MOOCS' => 'MOOCS',
  'LIBRARY' => 'Library',
  'EXTRA_CURRICULAR' => 'Extra-curricular Activities',
  'SPORTS' => 'Sports',
  'REMEDIAL' => 'Remedial Class',
  'MENTORING' => 'Mentoring'
];

function parseSpecialClassToken($value, array $catalog){
  $raw = trim((string)$value);
  if(!preg_match('/^SPECIAL:([A-Z0-9_]+)$/i', $raw, $m)){
    return '';
  }
  $code = strtoupper(trim($m[1]));
  if($code === '' || !isset($catalog[$code])){
    return '';
  }
  return $code;
}

function isProjectCourse($courseCode, $semester, $courseType){
  $code = strtoupper(trim((string)$courseCode));
  $sem = (int)$semester;
  $type = strtolower(trim((string)$courseType));
  return $type === 'custom_special'
    && $sem > 0
    && in_array($sem, [7, 8], true)
    && preg_match('/^PROJ-/', $code) === 1;
}

function teacherUnavailableOnDay(array $availabilityMap, $teacherId, $dayIndex, array $dayNames){
  if(empty($teacherId) || empty($dayIndex)) return false;
  $tid = trim((string)$teacherId);
  if($tid === '' || !isset($availabilityMap[$tid])) return false;
  $meta = $availabilityMap[$tid];
  if(!empty($meta['regular'])) return false;
  $dayLabel = strtolower($dayNames[$dayIndex] ?? '');
  if($dayLabel === '') return false;
  $days = $meta['days'] ?? [];
  if(empty($days)) return true;
  return empty($days[$dayLabel]);
}

function labAssistantUnavailableOnDay(array $availabilityMap, $assistantId, $dayIndex, array $dayNames){
  if(empty($assistantId) || empty($dayIndex)) return false;
  $aid = trim((string)$assistantId);
  if($aid === '' || !isset($availabilityMap[$aid])) return false;
  $dayLabel = strtolower($dayNames[$dayIndex] ?? '');
  if($dayLabel === '') return false;
  $days = $availabilityMap[$aid]['days'] ?? [];
  if(empty($days)) return true;
  return empty($days[$dayLabel]);
}

function allowsFourPeriodLabBoundaryClash(mysqli $conn, array $entry, string $academicYear, int $day, int $period, string $dept, int $semester, string $classGroup, array $conflict): bool {
  $entryType = strtolower(trim((string)($entry['type'] ?? '')));
  if(!in_array($entryType, ['lab','custom_special'], true)){
    return false;
  }

  $currentGroup = strtoupper(trim((string)($entry['class_group'] ?: $classGroup)));
  $currentCode = trim((string)($entry['course_code'] ?? ''));
  $conflictYear = trim((string)($conflict['Academic_Year'] ?? ''));
  $conflictDept = trim((string)($conflict['Dept'] ?? ''));
  $conflictSemester = (int)($conflict['Semester'] ?? 0);
  $conflictGroup = strtoupper(trim((string)($conflict['Class_Group'] ?? '')));
  $conflictCode = trim((string)($conflict['Course_Code'] ?? ''));

  $sameScope = $conflictYear === $academicYear
    && $conflictDept === $dept
    && $conflictSemester === $semester
    && $conflictGroup === $currentGroup
    && $conflictCode === $currentCode;
  if($sameScope || $conflictCode === '' || $conflictDept === ''){
    return false;
  }

  if($period !== 4 || (int)($entry['periods'] ?? 0) !== 4){
    return false;
  }

  $stmt = $conn->prepare("SELECT MIN(r.Class_Period) AS start_period,
                                 MAX(r.Class_Period) AS end_period,
                                 COUNT(DISTINCT r.Class_Period) AS cnt
                          FROM Routine r
                          JOIN Course co ON co.Course_Code=r.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(r.Dept))
                          WHERE r.Academic_Year=?
                            AND r.Dept=?
                            AND r.Semester=?
                            AND r.Class_Group=?
                            AND r.Course_Code=?
                            AND r.Class_Day=?
                            AND LOWER(TRIM(co.Course_Type)) IN ('lab','custom_special')
                            AND COALESCE(co.Periods, 4)=4");
  $stmt->bind_param('ssissi', $conflictYear, $conflictDept, $conflictSemester, $conflictGroup, $conflictCode, $day);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();
  $start = (int)($row['start_period'] ?? 0);
  $end = (int)($row['end_period'] ?? 0);
  $cnt = (int)($row['cnt'] ?? 0);
  return $cnt === 4 && (($start === 1 && $end === 4) || ($start === 4 && $end === 7));
}

$academic_year = isset($_POST['Academic_Year']) ? trim($_POST['Academic_Year']) : '';
$dept = isset($_POST['Dept']) ? trim($_POST['Dept']) : '';
$deptNorm = strtolower($dept);
if ($dept !== '') {
  if (!$isBshuDeptMaker) {
    enforce_department_scope($dept);
  }
}
$semester = $_POST['Semester'] ?? '';
// Group selection is determined per selected Class entry (A/B); no global ALL fallback
$class_group = isset($_POST['Class_Group']) ? strtoupper(trim($_POST['Class_Group'])) : '';
$cells = $_POST['cell'] ?? [];
$cellsB = $_POST['cell_b'] ?? [];
$cellsLab = $_POST['cell_lab'] ?? [];
$cellsLabB = $_POST['cell_lab_b'] ?? [];
$cellsProjTeacher = $_POST['cell_proj_teacher'] ?? [];
$cellsProjAssistant = $_POST['cell_proj_assistant'] ?? [];
$cellsProjTeacherB = $_POST['cell_proj_teacher_b'] ?? [];
$cellsProjAssistantB = $_POST['cell_proj_assistant_b'] ?? [];
$redirect_to = isset($_POST['redirect_to']) ? trim($_POST['redirect_to']) : '';
// Debug: count received selections
$receivedCells = 0;
if (is_array($cells)){
  foreach($cells as $dy => $row){
    if(!is_array($row)) continue;
    foreach($row as $pp => $val){ if(!empty($val)) $receivedCells++; }
  }
}

// DEBUG: Log what was posted
error_log("DEBUG POST: Academic_Year=$academic_year, Dept=$dept, Semester=$semester");
error_log("DEBUG Cells count: " . count($cells));
error_log("DEBUG CellsB count: " . count($cellsB));
if($receivedCells > 0){
  error_log("DEBUG First cell selection - cells array: " . json_encode(array_slice($cells, 0, 2)));
}

$errors = [];
if(!$academic_year) $errors[]='Academic Year required';
if(!$dept) $errors[]='Department required';
if(!$semester) $errors[]='Semester required';
if($isBshuDeptMaker && !in_array((int)$semester, [1,2], true)) $errors[]='BSHU routine maker can only save first-year routines (Semester 1 or 2).';
if($isNonBshuDeptMaker && in_array((int)$semester, [1,2], true)) $errors[]='Department routine makers cannot save first-year routines (Semester 1 or 2).';

if($errors){
  echo '<h3>Errors:</h3><ul>'; foreach($errors as $e){ echo '<li>'.htmlspecialchars($e).'</li>'; } echo '</ul>';
  echo '<a href="add_routine.php">Back</a>';
  exit;
}

// Build teacher availability map (Regular flag + allowed days)
$teacherAvailability = [];
$sqlAvail = "SELECT t.Teacher_ID, t.Regular, ta.Available_Day
             FROM Teacher t
             LEFT JOIN Teacher_Availability ta ON ta.Teacher_ID = t.Teacher_ID";
if($resAvail = $conn->query($sqlAvail)){
  while($row = $resAvail->fetch_assoc()){
    $tid = trim((string)($row['Teacher_ID'] ?? ''));
    if($tid === ''){ continue; }
    if(!isset($teacherAvailability[$tid])){
      $teacherAvailability[$tid] = [
        'regular' => (bool)$row['Regular'],
        'days' => []
      ];
    } elseif(!isset($teacherAvailability[$tid]['regular'])){
      $teacherAvailability[$tid]['regular'] = (bool)$row['Regular'];
    }
    $dayName = isset($row['Available_Day']) ? strtolower(trim($row['Available_Day'])) : '';
    if($dayName !== ''){
      $teacherAvailability[$tid]['days'][$dayName] = true;
    }
  }
  $resAvail->close();
}

// Build lab assistant availability map (allowed days)
$labAssistantAvailability = [];
$sqlLabAvail = "SELECT la.Lab_Assistant_ID, laa.Available_Day
                FROM Lab_Assistant la
                LEFT JOIN Lab_Assistant_Availability laa ON laa.Lab_Assistant_ID = la.Lab_Assistant_ID";
if($resLabAvail = $conn->query($sqlLabAvail)){
  while($row = $resLabAvail->fetch_assoc()){
    $aid = trim((string)($row['Lab_Assistant_ID'] ?? ''));
    if($aid === ''){ continue; }
    if(!isset($labAssistantAvailability[$aid])){
      $labAssistantAvailability[$aid] = [
        'days' => []
      ];
    }
    $dayName = isset($row['Available_Day']) ? strtolower(trim($row['Available_Day'])) : '';
    if($dayName !== ''){
      $labAssistantAvailability[$aid]['days'][$dayName] = true;
    }
  }
  $resLabAvail->close();
}

// Verify batch exists for each group being saved; if none detected yet, fallback to posted Class_Group
$groupsForCheck = [];
if(!empty($_POST['Class_Group'])){ $groupsForCheck[strtoupper(trim($_POST['Class_Group']))] = true; }
// We'll enrich groupsForCheck once we parse selections

// Serialize routine saves so concurrent department makers cannot validate against stale slots.
// The UI is advisory; this server-side lock is the final gate for teacher/lab/assistant clashes.
$saveLockName = 'routine_save_global';
$saveLockAcquired = false;
$lockStmt = $conn->prepare("SELECT GET_LOCK(?, 15) AS got_lock");
if($lockStmt){
  $lockStmt->bind_param('s', $saveLockName);
  $lockStmt->execute();
  $lockRow = $lockStmt->get_result()->fetch_assoc();
  $lockStmt->close();
  $saveLockAcquired = ((int)($lockRow['got_lock'] ?? 0) === 1);
}
if(!$saveLockAcquired){
  echo '<h3>Errors:</h3><ul><li>Another routine save is currently in progress. Please try saving again in a few seconds.</li></ul>';
  echo '<a href="add_routine.php">Back</a>';
  $conn->close();
  exit;
}

// Use a transaction for selective delete + inserts
$conn->query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
$conn->begin_transaction();

// Prefetch existing A/B routines for this scope to enforce opposite-group lab difference
$existingBySlotGroup = [];
$pref = $conn->prepare("SELECT Class_Group, Course_Code, Class_Day, Class_Period FROM Routine WHERE Academic_Year=? AND Dept=? AND Semester=? AND Class_Group IN ('A','B')");
$semPref = (int)$semester;
$pref->bind_param('ssi', $academic_year, $dept, $semPref);
$pref->execute();
$prefRes = $pref->get_result();
while($row = $prefRes->fetch_assoc()){
  $d = (int)$row['Class_Day'];
  $p = (int)$row['Class_Period'];
  $g = strtoupper(trim($row['Class_Group']));
  $existingBySlotGroup[$d][$p][$g] = trim($row['Course_Code']);
}
$pref->close();

// Prefetch existing lab anchors per group/course to enforce per-week single-lab-per-group-per-course
$existingLabAnchors = [];
$pref2 = $conn->prepare("SELECT r.Class_Group, r.Course_Code, r.Class_Day, MIN(r.Class_Period) AS Start_Period
                         FROM Routine r
                         JOIN Course co ON co.Course_Code=r.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(r.Dept))
                         WHERE r.Academic_Year=? AND r.Dept=? AND r.Semester=? AND r.Class_Group IN ('A','B') AND LOWER(co.Course_Type)='lab'
                         GROUP BY r.Class_Group, r.Course_Code, r.Class_Day");
$pref2->bind_param('ssi', $academic_year, $dept, $semPref);
$pref2->execute();
$prefRes2 = $pref2->get_result();
while($row = $prefRes2->fetch_assoc()){
  $g = strtoupper(trim($row['Class_Group']));
  $cc = trim($row['Course_Code']);
  $d = (int)$row['Class_Day'];
  $sp = (int)$row['Start_Period'];
  $existingLabAnchors[$g][$cc][] = [$d, $sp];
}
$pref2->close();

// We need to translate selected Class_ID (from grid) back into Course_Code + Teacher_ID for saving
// Fetch by Class_ID with join to get Course_Type; then verify the row matches the selected Dept/Semester/Group/Year
$getClass = $conn->prepare("SELECT c.Course_Code, c.Teacher_ID AS Primary_Teacher_ID, c.Dept AS CDept, c.Semester AS CSemester, c.Class_Group AS CGroup, c.Academic_Year AS CYear, co.Course_Type, co.Periods AS Course_Periods, co.Elective AS Elective_Flag, co.Elective_Group AS Elective_Group,
                            c.Teacher_ID AS Teacher_ID,
                            CONCAT_WS(',', c.Teacher_ID,
                              (SELECT GROUP_CONCAT(ct.Teacher_ID ORDER BY ct.Teacher_ID SEPARATOR ',')
                                 FROM Class_Teacher ct
                                WHERE ct.Class_ID = c.Class_ID
                                  AND ct.Teacher_ID <> c.Teacher_ID)
                            ) AS Teacher_ID_List
                            FROM Class c
                            JOIN Course co ON co.Course_Code=c.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(c.Dept))
                            WHERE c.Class_ID=?");

$errorsCell = [];
$selected = []; // $selected[day][period] = entry
for($day=1; $day<=6; $day++){
  if(!isset($cells[$day])) continue;
  for($per=1; $per<=7; $per++){
    $classId = isset($cells[$day][$per]) ? trim((string)$cells[$day][$per]) : '';
    if($classId === '') continue; // empty cell
    $specialCode = parseSpecialClassToken($classId, $specialClassCatalog);
    if($specialCode !== ''){
      $selected[$day][$per] = [
        'id' => 'SPECIAL:'.$specialCode,
        'type' => 'special',
        'course_code' => $specialCode,
        'teacher_id' => null,
        'lab_id' => null,
        'class_group' => 'ALL',
        'is_elective' => false,
        'teacher_ids' => [],
        'is_special' => true
      ];
      continue;
    }
    $cid = (int)$classId;
    if($cid <= 0){
      $errorsCell[] = "Invalid selection at Day $day, Period $per.";
      continue;
    }
    $typesSel = 'i';
    $paramsSel = [$typesSel, $cid];
    call_user_func_array([$getClass, 'bind_param'], refValues($paramsSel));
    $getClass->execute();
    $res = $getClass->get_result();
    $row = $res->fetch_assoc();
    if(!$row){
      $errorsCell[] = "Invalid selection at Day $day, Period $per (class not found).";
      continue;
    }
    // Validate the fetched class matches the selected filter
    // Validate the fetched class matches Dept/Semester/Year (accept any group, save under ALL)
    $cYear = trim($row['CYear']);
    $yearMismatch = false; // allow year mismatch to keep selections saving when class year differs
    if (strtolower(trim($row['CDept'])) !== $deptNorm
        || (string)$row['CSemester'] !== (string)$semester
        || $yearMismatch) {
      $errorsCell[] = "Selected class at Day $day, Period $per does not belong to chosen Dept/Sem.";
      continue;
    }
    $isProject = isProjectCourse($row['Course_Code'] ?? '', $row['CSemester'] ?? '', $row['Course_Type'] ?? '');
    $projTeacher = '';
    if(isset($cellsProjTeacher[$day]) && isset($cellsProjTeacher[$day][$per])){
      $projTeacher = trim((string)$cellsProjTeacher[$day][$per]);
    }
    $projAssistant = '';
    if(isset($cellsProjAssistant[$day]) && isset($cellsProjAssistant[$day][$per])){
      $projAssistant = trim((string)$cellsProjAssistant[$day][$per]);
    }

    // Validate Teacher_ID is not NULL (except project courses)
    $tidFromDb = trim($row['Teacher_ID'] ?? '');
    if($isProject){
      $tidFromDb = $projTeacher !== '' ? $projTeacher : null;
      if($tidFromDb && !isset($teacherAvailability[$tidFromDb])){
        $errorsCell[] = "Project course {$row['Course_Code']} at Day $day, Period $per has an unknown teacher ID ($tidFromDb).";
        continue;
      }
      if($projAssistant !== '' && !isset($labAssistantAvailability[$projAssistant])){
        $errorsCell[] = "Project course {$row['Course_Code']} at Day $day, Period $per has an unknown lab assistant ID ($projAssistant).";
        continue;
      }
    } else {
      if(!$tidFromDb){
        $errorsCell[] = "Selected class at Day $day, Period $per (ID: $cid, Course: {$row['Course_Code']}) has no valid teacher assigned.";
        continue;
      }
    }

    $teacherIdsForClass = [];
    if(!$isProject){
      if(!empty($row['Teacher_ID_List'])){
        $parts = explode(',', $row['Teacher_ID_List']);
        foreach($parts as $part){
          $part = trim($part);
          if($part !== ''){ $teacherIdsForClass[$part] = true; }
        }
      }
      if($tidFromDb !== ''){ $teacherIdsForClass[$tidFromDb] = true; }
    } else if($tidFromDb){
      $teacherIdsForClass[$tidFromDb] = true;
    }
    $labId = '';
    if(isset($cellsLab[$day]) && isset($cellsLab[$day][$per])){
      $labId = trim((string)$cellsLab[$day][$per]);
    }
    if($labId === '' && $per > 1 && isset($selected[$day][$per-1]) && (string)$selected[$day][$per-1]['id'] === (string)$cid){
      $labId = (string)($selected[$day][$per-1]['lab_id'] ?? '');
    }
    $selected[$day][$per] = [
      'id' => $cid,
      'type' => strtolower(trim($row['Course_Type'])),
      'periods' => max(1, (int)($row['Course_Periods'] ?? 4)),
      'course_code' => $row['Course_Code'],
      'teacher_id' => $tidFromDb,
      'lab_assistant_id' => $isProject && $projAssistant !== '' ? $projAssistant : null,
      'lab_id' => $labId !== '' ? $labId : null,
      'class_group' => strtoupper(trim($row['CGroup'])),
      'is_elective' => !empty($row['Elective_Flag']),
      'elective_group' => trim((string)($row['Elective_Group'] ?? '')),
      'teacher_ids' => array_keys($teacherIdsForClass),
      'is_special' => (strtolower(trim($row['Course_Type'])) === 'custom_special'),
      'is_project' => $isProject
    ];
  }
}
$getClass->close();

// Parse opposite-group selections (cell_b)
$getClass2 = $conn->prepare("SELECT c.Course_Code, c.Teacher_ID AS Primary_Teacher_ID, c.Dept AS CDept, c.Semester AS CSemester, c.Class_Group AS CGroup, c.Academic_Year AS CYear, co.Course_Type, co.Periods AS Course_Periods, co.Elective AS Elective_Flag, co.Elective_Group AS Elective_Group,
                            c.Teacher_ID AS Teacher_ID,
                            CONCAT_WS(',', c.Teacher_ID,
                              (SELECT GROUP_CONCAT(ct.Teacher_ID ORDER BY ct.Teacher_ID SEPARATOR ',')
                                 FROM Class_Teacher ct
                                WHERE ct.Class_ID = c.Class_ID
                                  AND ct.Teacher_ID <> c.Teacher_ID)
                            ) AS Teacher_ID_List
                            FROM Class c
                            JOIN Course co ON co.Course_Code=c.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(c.Dept))
                            WHERE c.Class_ID=?");
$selectedB = [];
for($day=1; $day<=6; $day++){
  if(!isset($cellsB[$day])) continue;
  for($per=1; $per<=7; $per++){
    $classId = isset($cellsB[$day][$per]) ? trim((string)$cellsB[$day][$per]) : '';
    if($classId === '') continue;
    $specialCode = parseSpecialClassToken($classId, $specialClassCatalog);
    if($specialCode !== ''){
      $selectedB[$day][$per] = [
        'id' => 'SPECIAL:'.$specialCode,
        'type' => 'special',
        'course_code' => $specialCode,
        'teacher_id' => null,
        'lab_id' => null,
        'class_group' => 'ALL',
        'is_elective' => false,
        'teacher_ids' => [],
        'is_special' => true
      ];
      continue;
    }
    $cid = (int)$classId;
    if($cid <= 0){
      $errorsCell[] = "Invalid opposite-group selection at Day $day, Period $per.";
      continue;
    }
    $typesSel = 'i';
    $paramsSel = [$typesSel, $cid];
    call_user_func_array([$getClass2, 'bind_param'], refValues($paramsSel));
    $getClass2->execute();
    $res2 = $getClass2->get_result();
    $row2 = $res2->fetch_assoc();
    if(!$row2){
      $errorsCell[] = "Invalid opposite-group selection at Day $day, Period $per (class not found).";
      continue;
    }
    $cYear2 = trim($row2['CYear']);
    $yearMismatch2 = false; // allow year mismatch for opposite-group selections
    if (strtolower(trim($row2['CDept'])) !== $deptNorm
        || (string)$row2['CSemester'] !== (string)$semester
        || $yearMismatch2) {
      $errorsCell[] = "Opposite-group selection at Day $day, Period $per does not belong to chosen Dept/Sem.";
      continue;
    }
    $isProject = isProjectCourse($row2['Course_Code'] ?? '', $row2['CSemester'] ?? '', $row2['Course_Type'] ?? '');
    $projTeacher = '';
    if(isset($cellsProjTeacherB[$day]) && isset($cellsProjTeacherB[$day][$per])){
      $projTeacher = trim((string)$cellsProjTeacherB[$day][$per]);
    }
    $projAssistant = '';
    if(isset($cellsProjAssistantB[$day]) && isset($cellsProjAssistantB[$day][$per])){
      $projAssistant = trim((string)$cellsProjAssistantB[$day][$per]);
    }

    // Validate Teacher_ID is not NULL (except project courses)
    $tidFromDb = trim($row2['Teacher_ID'] ?? '');
    if($isProject){
      $tidFromDb = $projTeacher !== '' ? $projTeacher : null;
      if($tidFromDb && !isset($teacherAvailability[$tidFromDb])){
        $errorsCell[] = "Project course {$row2['Course_Code']} at Day $day, Period $per has an unknown teacher ID ($tidFromDb).";
        continue;
      }
      if($projAssistant !== '' && !isset($labAssistantAvailability[$projAssistant])){
        $errorsCell[] = "Project course {$row2['Course_Code']} at Day $day, Period $per has an unknown lab assistant ID ($projAssistant).";
        continue;
      }
    } else {
      if(!$tidFromDb){
        $errorsCell[] = "Opposite-group selection at Day $day, Period $per (ID: $cid, Course: {$row2['Course_Code']}) has no valid teacher assigned.";
        continue;
      }
    }
    $teacherIdsForClass = [];
    if(!$isProject){
      if(!empty($row2['Teacher_ID_List'])){
        $parts = explode(',', $row2['Teacher_ID_List']);
        foreach($parts as $part){
          $part = trim($part);
          if($part !== ''){ $teacherIdsForClass[$part] = true; }
        }
      }
      if($tidFromDb !== ''){ $teacherIdsForClass[$tidFromDb] = true; }
    } else if($tidFromDb){
      $teacherIdsForClass[$tidFromDb] = true;
    }
    $labId = '';
    if(isset($cellsLabB[$day]) && isset($cellsLabB[$day][$per])){
      $labId = trim((string)$cellsLabB[$day][$per]);
    }
    if($labId === '' && $per > 1 && isset($selectedB[$day][$per-1]) && (string)$selectedB[$day][$per-1]['id'] === (string)$cid){
      $labId = (string)($selectedB[$day][$per-1]['lab_id'] ?? '');
    }
    $selectedB[$day][$per] = [
      'id' => $cid,
      'type' => strtolower(trim($row2['Course_Type'])),
      'periods' => max(1, (int)($row2['Course_Periods'] ?? 4)),
      'course_code' => $row2['Course_Code'],
      'teacher_id' => $tidFromDb,
      'lab_assistant_id' => $isProject && $projAssistant !== '' ? $projAssistant : null,
      'lab_id' => $labId !== '' ? $labId : null,
      'class_group' => strtoupper(trim($row2['CGroup'])),
      'is_elective' => !empty($row2['Elective_Flag']),
      'elective_group' => trim((string)($row2['Elective_Group'] ?? '')),
      'teacher_ids' => array_keys($teacherIdsForClass),
      'is_special' => (strtolower(trim($row2['Course_Type'])) === 'custom_special'),
      'is_project' => $isProject
    ];
  }
}
$getClass2->close();

// Determine which Class_Groups are being modified in this save
$groupsUsed = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $grpMod = strtoupper(trim($selected[$day][$per]['class_group']));
      if($grpMod) $groupsUsed[$grpMod] = true;
    }
    if(isset($selectedB[$day][$per])){
      $grpMod = strtoupper(trim($selectedB[$day][$per]['class_group']));
      if($grpMod) $groupsUsed[$grpMod] = true;
    }
  }
}

// Validate teacher availability for non-regular staff based on Teacher_Availability table
$availabilityChecker = function(array $entry, int $day, int $period) use (&$errorsCell, $teacherAvailability, $dayNames){
  if(empty($entry['teacher_ids']) || empty($teacherAvailability)) return;
  foreach($entry['teacher_ids'] as $tid){
    if(teacherUnavailableOnDay($teacherAvailability, $tid, $day, $dayNames)){
      $label = $dayNames[$day] ?? ('Day '.$day);
        $errorsCell[] = "Teacher ID $tid is not available on $label for course {$entry['course_code']} (Period $period).";
      break;
    }
  }
};
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $availabilityChecker($selected[$day][$per], $day, $per);
    }
    if(isset($selectedB[$day][$per])){
      $availabilityChecker($selectedB[$day][$per], $day, $per);
    }
  }
}

// Elective-group availability: if any elective in the same elective group has a non-regular
// teacher unavailable on a day, no elective from that group may be assigned on that day.
$electiveGroupTeacherCache = [];
$fetchElectiveGroupTeachers = function(string $electiveGroup) use (&$electiveGroupTeacherCache, $conn, $dept, $semester, $academic_year): array {
  $groupKey = trim($electiveGroup);
  if($groupKey === '') return [];
  if(isset($electiveGroupTeacherCache[$groupKey])) return $electiveGroupTeacherCache[$groupKey];

  $teachers = [];
  $stmt = $conn->prepare("SELECT c.Course_Code,
                                 c.Teacher_ID AS Primary_Teacher_ID,
                                 ct.Teacher_ID AS Co_Teacher_ID
                          FROM Class c
                          JOIN Course co ON co.Course_Code=c.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(c.Dept))
                          LEFT JOIN Class_Teacher ct ON ct.Class_ID=c.Class_ID
                          WHERE LOWER(TRIM(c.Dept))=LOWER(TRIM(?))
                            AND c.Semester=?
                            AND (c.Academic_Year=? OR c.Academic_Year='' OR c.Academic_Year IS NULL)
                            AND COALESCE(co.Elective, 0)=1
                            AND TRIM(COALESCE(co.Elective_Group, ''))=?");
  if($stmt){
    $semInt = (int)$semester;
    $stmt->bind_param('siss', $dept, $semInt, $academic_year, $groupKey);
    $stmt->execute();
    $res = $stmt->get_result();
    while($row = $res->fetch_assoc()){
      $courseCode = trim((string)($row['Course_Code'] ?? ''));
      $primary = trim((string)($row['Primary_Teacher_ID'] ?? ''));
      $coTeacher = trim((string)($row['Co_Teacher_ID'] ?? ''));
      if($primary !== '') $teachers[$primary][$courseCode] = true;
      if($coTeacher !== '') $teachers[$coTeacher][$courseCode] = true;
    }
    $stmt->close();
  }

  $out = [];
  foreach($teachers as $tid => $courseMap){
    $out[$tid] = array_keys($courseMap);
  }
  $electiveGroupTeacherCache[$groupKey] = $out;
  return $out;
};

$electiveGroupAvailabilityChecker = function(array $entry, int $day, int $period, string $labelSuffix = '') use (&$errorsCell, $teacherAvailability, $dayNames, $fetchElectiveGroupTeachers){
  if(empty($entry['is_elective'])) return;
  $group = trim((string)($entry['elective_group'] ?? ''));
  if($group === '') return;
  $dayLabel = $dayNames[$day] ?? ('Day '.$day);
  $groupTeachers = $fetchElectiveGroupTeachers($group);
  foreach($groupTeachers as $tid => $courseCodes){
    $meta = $teacherAvailability[$tid] ?? null;
    if(!$meta || !empty($meta['regular'])) continue;
    if(teacherUnavailableOnDay($teacherAvailability, $tid, $day, $dayNames)){
      $courses = implode(', ', array_filter($courseCodes));
      $courseText = $courses !== '' ? " (elective course(s): $courses)" : '';
      $errorsCell[] = "Elective group $group cannot be assigned on $dayLabel at Period $period$labelSuffix because non-regular Teacher ID $tid$courseText is unavailable on that day.";
      break;
    }
  }
};

for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $electiveGroupAvailabilityChecker($selected[$day][$per], $day, $per);
    }
    if(isset($selectedB[$day][$per])){
      $electiveGroupAvailabilityChecker($selectedB[$day][$per], $day, $per, ' (opposite)');
    }
  }
}

// Validate that incomplete non-regular teacher courses still have an available-day slot left.
// If every cell on that teacher's available days is already occupied by other courses, report it.
$assignedCountByClass = [];
$selectedTeacherIdsByClass = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per]) && is_numeric($selected[$day][$per]['id'] ?? null)){
      $cid = (string)$selected[$day][$per]['id'];
      $assignedCountByClass[$cid] = ($assignedCountByClass[$cid] ?? 0) + 1;
      $tid = trim((string)($selected[$day][$per]['teacher_id'] ?? ''));
      if($tid !== '') $selectedTeacherIdsByClass[$cid][$tid] = true;
      foreach(($selected[$day][$per]['teacher_ids'] ?? []) as $extraTid){
        $extraTid = trim((string)$extraTid);
        if($extraTid !== '') $selectedTeacherIdsByClass[$cid][$extraTid] = true;
      }
    }
    if(isset($selectedB[$day][$per]) && is_numeric($selectedB[$day][$per]['id'] ?? null)){
      $cid = (string)$selectedB[$day][$per]['id'];
      $assignedCountByClass[$cid] = ($assignedCountByClass[$cid] ?? 0) + 1;
      $tid = trim((string)($selectedB[$day][$per]['teacher_id'] ?? ''));
      if($tid !== '') $selectedTeacherIdsByClass[$cid][$tid] = true;
      foreach(($selectedB[$day][$per]['teacher_ids'] ?? []) as $extraTid){
        $extraTid = trim((string)$extraTid);
        if($extraTid !== '') $selectedTeacherIdsByClass[$cid][$extraTid] = true;
      }
    }
  }
}

$dayIndexByLowerName = [];
foreach($dayNames as $idx => $label){
  $dayIndexByLowerName[strtolower($label)] = (int)$idx;
}

$courseAvailabilityLaneMode = function(string $courseType, bool $isElective, string $classGroup): string {
  $courseType = strtolower(trim($courseType));
  $classGroup = strtoupper(trim($classGroup));
  if($courseType === 'lab') return 'lab';
  if($courseType === 'custom_special') return $classGroup !== 'ALL' ? 'both' : 'main';
  if($isElective || strpos($courseType, 'elective') !== false) return 'elective';
  return $classGroup !== 'ALL' ? 'both' : 'main';
};

$countEmptyCellsOnDays = function(array $dayIndexes, string $laneMode, string $classGroup = '', string $electiveGroup = '', string $classId = '') use ($selected, $selectedB): int {
  $emptyCount = 0;
  $classGroup = strtoupper(trim($classGroup));
  $electiveGroup = trim($electiveGroup);
  foreach($dayIndexes as $dayIdx){
    for($per=1; $per<=7; $per++){
      if(!isset($selected[$dayIdx][$per])){
        $emptyCount++;
      }
      if($laneMode === 'both' && !isset($selectedB[$dayIdx][$per])){
        $emptyCount++;
      } elseif($laneMode === 'lab' && !isset($selectedB[$dayIdx][$per]) && isset($selected[$dayIdx][$per])){
        $mainEntry = $selected[$dayIdx][$per];
        $mainType = strtolower(trim((string)($mainEntry['type'] ?? '')));
        $mainGroup = strtoupper(trim((string)($mainEntry['class_group'] ?? '')));
        $isOppositeGroupLab = $mainType === 'lab'
          && (($classGroup === 'A' && $mainGroup === 'B') || ($classGroup === 'B' && $mainGroup === 'A'));
        if($isOppositeGroupLab){
          $emptyCount++;
        }
      } elseif($laneMode === 'elective' && !isset($selectedB[$dayIdx][$per]) && isset($selected[$dayIdx][$per])){
        $mainEntry = $selected[$dayIdx][$per];
        $mainIsSameElectiveGroup = !empty($mainEntry['is_elective'])
          && $electiveGroup !== ''
          && trim((string)($mainEntry['elective_group'] ?? '')) === $electiveGroup;
        $mainIsDifferentClass = $classId === '' || (string)($mainEntry['id'] ?? '') !== $classId;
        if($mainIsSameElectiveGroup && $mainIsDifferentClass){
          $emptyCount++;
        }
      }
    }
  }
  return $emptyCount;
};

$hasConsecutiveEmptyBlockOnDays = function(array $dayIndexes, int $span, string $laneMode, string $classGroup = '') use ($selected, $selectedB): bool {
  $span = max(1, $span);
  $classGroup = strtoupper(trim($classGroup));
  $laneHasBlock = function(array $lane, int $dayIdx, int $start, int $span): bool {
    for($offset=0; $offset<$span; $offset++){
      $per = $start + $offset;
      if(isset($lane[$dayIdx][$per])){
        return false;
      }
    }
    return true;
  };
  $alternateHasLabBlock = function(int $dayIdx, int $start, int $span) use ($selected, $selectedB, $classGroup): bool {
    for($offset=0; $offset<$span; $offset++){
      $per = $start + $offset;
      if(isset($selectedB[$dayIdx][$per]) || !isset($selected[$dayIdx][$per])){
        return false;
      }
      $mainEntry = $selected[$dayIdx][$per];
      $mainType = strtolower(trim((string)($mainEntry['type'] ?? '')));
      $mainGroup = strtoupper(trim((string)($mainEntry['class_group'] ?? '')));
      $isOppositeGroupLab = $mainType === 'lab'
        && (($classGroup === 'A' && $mainGroup === 'B') || ($classGroup === 'B' && $mainGroup === 'A'));
      if(!$isOppositeGroupLab){
        return false;
      }
    }
    return true;
  };
  foreach($dayIndexes as $dayIdx){
    for($start=1; $start <= (7 - $span + 1); $start++){
      if($laneHasBlock($selected, $dayIdx, $start, $span)
        || ($laneMode === 'both' && $laneHasBlock($selectedB, $dayIdx, $start, $span))
        || ($laneMode === 'lab' && $alternateHasLabBlock($dayIdx, $start, $span))){
        return true;
      }
    }
  }
  return false;
};

$nonRegularCourseStmt = $conn->prepare("SELECT c.Class_ID, c.Course_Code, c.Class_Group, c.Teacher_ID,
                                               co.Course_Name, COALESCE(co.Periods, 1) AS Periods,
                                               co.Course_Type, co.Elective AS Elective_Flag, co.Elective_Group,
                                               GROUP_CONCAT(ct.Teacher_ID ORDER BY ct.Teacher_ID SEPARATOR ',') AS Co_Teachers
                                        FROM Class c
                                        JOIN Course co ON co.Course_Code=c.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(c.Dept))
                                        LEFT JOIN Class_Teacher ct ON ct.Class_ID=c.Class_ID
                                        WHERE LOWER(TRIM(c.Dept))=LOWER(TRIM(?))
                                          AND c.Semester=?
                                          AND (c.Academic_Year=? OR c.Academic_Year='' OR c.Academic_Year IS NULL)
                                        GROUP BY c.Class_ID, c.Course_Code, c.Class_Group, c.Teacher_ID, co.Course_Name, co.Periods, co.Course_Type, co.Elective, co.Elective_Group");
if($nonRegularCourseStmt){
  $semIntForNonRegular = (int)$semester;
  $nonRegularCourseStmt->bind_param('sis', $dept, $semIntForNonRegular, $academic_year);
  $nonRegularCourseStmt->execute();
  $nrRes = $nonRegularCourseStmt->get_result();
  while($courseRow = $nrRes->fetch_assoc()){
    $classId = (string)($courseRow['Class_ID'] ?? '');
    if($classId === '') continue;
    $requiredPeriods = max(1, (int)($courseRow['Periods'] ?? 1));
    $assignedPeriods = (int)($assignedCountByClass[$classId] ?? 0);
    if($assignedPeriods >= $requiredPeriods) continue;

    $teacherIds = [];
    $primaryTid = trim((string)($courseRow['Teacher_ID'] ?? ''));
    if($primaryTid !== '') $teacherIds[$primaryTid] = true;
    if(!empty($courseRow['Co_Teachers'])){
      foreach(explode(',', (string)$courseRow['Co_Teachers']) as $tidPart){
        $tidPart = trim($tidPart);
        if($tidPart !== '') $teacherIds[$tidPart] = true;
      }
    }
    if(!empty($selectedTeacherIdsByClass[$classId])){
      foreach(array_keys($selectedTeacherIdsByClass[$classId]) as $selectedTid){
        $selectedTid = trim((string)$selectedTid);
        if($selectedTid !== '') $teacherIds[$selectedTid] = true;
      }
    }

    foreach(array_keys($teacherIds) as $tid){
      $teacherMeta = $teacherAvailability[$tid] ?? null;
      if(!$teacherMeta || !empty($teacherMeta['regular'])) continue;
      $availableDays = [];
      foreach(($teacherMeta['days'] ?? []) as $dayLabel => $_){
        $dayKey = strtolower(trim((string)$dayLabel));
        if(isset($dayIndexByLowerName[$dayKey])){
          $availableDays[] = $dayIndexByLowerName[$dayKey];
        }
      }
      $availableDays = array_values(array_unique($availableDays));
      $availableLabels = array_map(function($idx) use ($dayNames){ return $dayNames[$idx] ?? ('Day '.$idx); }, $availableDays);
      if(empty($availableDays)){
        $errorsCell[] = "Course {$courseRow['Course_Code']} for non-regular Teacher ID $tid is incomplete ($assignedPeriods of $requiredPeriods periods assigned), and the teacher has no available days configured.";
        continue;
      }
      $remainingPeriods = max(0, $requiredPeriods - $assignedPeriods);
      $courseType = strtolower(trim((string)($courseRow['Course_Type'] ?? '')));
      $classGroupForCourse = strtoupper(trim((string)($courseRow['Class_Group'] ?? 'ALL')));
      $isElectiveForCourse = !empty($courseRow['Elective_Flag']);
      $electiveGroupForCourse = trim((string)($courseRow['Elective_Group'] ?? ''));
      $availabilityLaneMode = $courseAvailabilityLaneMode($courseType, $isElectiveForCourse, $classGroupForCourse);
      $availableEmptyCells = $countEmptyCellsOnDays($availableDays, $availabilityLaneMode, $classGroupForCourse, $electiveGroupForCourse, $classId);
      $needsConsecutiveBlock = in_array($courseType, ['lab','custom_special'], true);
      if($availableEmptyCells < $remainingPeriods){
        $daysText = implode(', ', $availableLabels);
        $courseName = trim((string)($courseRow['Course_Name'] ?? ''));
        $courseLabel = $courseName !== '' ? "{$courseRow['Course_Code']} ($courseName)" : (string)$courseRow['Course_Code'];
        $errorsCell[] = "Course $courseLabel for non-regular Teacher ID $tid is incomplete ($assignedPeriods of $requiredPeriods periods assigned; $remainingPeriods remaining). Teacher is available on $daysText, but only $availableEmptyCells empty cell(s) remain on those day(s).";
      } elseif($needsConsecutiveBlock && !$hasConsecutiveEmptyBlockOnDays($availableDays, $remainingPeriods, $availabilityLaneMode, $classGroupForCourse)){
        $daysText = implode(', ', $availableLabels);
        $courseName = trim((string)($courseRow['Course_Name'] ?? ''));
        $courseLabel = $courseName !== '' ? "{$courseRow['Course_Code']} ($courseName)" : (string)$courseRow['Course_Code'];
        $errorsCell[] = "Course $courseLabel for non-regular Teacher ID $tid is incomplete ($assignedPeriods of $requiredPeriods periods assigned; $remainingPeriods remaining). Teacher is available on $daysText, but no {$remainingPeriods}-period consecutive empty block remains on those day(s).";
      }
    }
  }
  $nonRegularCourseStmt->close();
}

// Validate lab selection for lab/custom special courses (Lab_ID must be in Class_Lab)
$checkClassLab = $conn->prepare("SELECT 1 FROM Class_Lab WHERE Class_ID=? AND Lab_ID=?");
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $entry = $selected[$day][$per];
      if(($entry['type'] ?? '') === 'lab' || ($entry['type'] ?? '') === 'custom_special'){
        $labId = trim((string)($entry['lab_id'] ?? ''));
        if($labId === ''){
          $errorsCell[] = "Lab selection required for {$entry['type']} course {$entry['course_code']} at Day $day, Period $per.";
        } else {
          $cid = (int)($entry['id'] ?? 0);
          $checkClassLab->bind_param('is', $cid, $labId);
          $checkClassLab->execute();
          if(!$checkClassLab->get_result()->fetch_row()){
            $errorsCell[] = "Lab $labId is not assigned to this class ({$entry['course_code']}) at Day $day, Period $per.";
          }
        }
      }
    }
    if(isset($selectedB[$day][$per])){
      $entry = $selectedB[$day][$per];
      if(($entry['type'] ?? '') === 'lab' || ($entry['type'] ?? '') === 'custom_special'){
        $labId = trim((string)($entry['lab_id'] ?? ''));
        if($labId === ''){
          $errorsCell[] = "Lab selection required for {$entry['type']} course {$entry['course_code']} (opposite) at Day $day, Period $per.";
        } else {
          $cid = (int)($entry['id'] ?? 0);
          $checkClassLab->bind_param('is', $cid, $labId);
          $checkClassLab->execute();
          if(!$checkClassLab->get_result()->fetch_row()){
            $errorsCell[] = "Lab $labId is not assigned to this class ({$entry['course_code']}) at Day $day, Period $per (opposite).";
          }
        }
      }
    }
  }
}
$checkClassLab->close();

// Validate lab assistant availability and clashes for lab/custom special courses
$fetchLabAssistant = $conn->prepare("SELECT Lab_Assistant_ID FROM Class WHERE Class_ID=?");
$checkLabAssistantAvail = $conn->prepare("SELECT 1 FROM Lab_Assistant_Availability WHERE Lab_Assistant_ID=? AND Available_Day=?");
$checkLabAssistantClash = $conn->prepare("SELECT r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code
    FROM Routine r
    JOIN Class c ON c.Course_Code=r.Course_Code AND c.Dept=r.Dept AND c.Semester=r.Semester AND c.Class_Group=r.Class_Group AND c.Academic_Year=r.Academic_Year
    JOIN Course co ON co.Course_Code=r.Course_Code AND co.Dept=r.Dept
    WHERE r.Academic_Year=?
      AND r.Class_Day=?
      AND r.Class_Period=?
      AND (r.Semester % 2) = (? % 2)
      AND COALESCE(r.Lab_Assistant_ID, c.Lab_Assistant_ID)=?
      AND LOWER(co.Course_Type) IN ('lab','custom_special')
      AND NOT (r.Course_Code=? AND r.Dept=? AND r.Semester=? AND r.Class_Group=? AND r.Academic_Year=?)");
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $entry = $selected[$day][$per];
      if(($entry['type'] ?? '') === 'lab' || ($entry['type'] ?? '') === 'custom_special'){
        $cid = (int)($entry['id'] ?? 0);
        $labAssistantId = '';
        if(!empty($entry['is_project'])){
          $labAssistantId = trim((string)($entry['lab_assistant_id'] ?? ''));
        } else {
          $fetchLabAssistant->bind_param('i', $cid);
          $fetchLabAssistant->execute();
          $lr = $fetchLabAssistant->get_result()->fetch_assoc();
          $labAssistantId = isset($lr['Lab_Assistant_ID']) ? trim((string)$lr['Lab_Assistant_ID']) : '';
          if($labAssistantId === ''){
            $errorsCell[] = "Lab assistant is missing for {$entry['type']} course {$entry['course_code']} at Day $day, Period $per.";
            continue;
          }
        }
        $dayLabel = $dayNames[$day] ?? '';
        if($dayLabel && $labAssistantId !== ''){
          if(!empty($entry['is_project'])){
            if(labAssistantUnavailableOnDay($labAssistantAvailability, $labAssistantId, $day, $dayNames)){
              $errorsCell[] = "Lab assistant $labAssistantId is not available on $dayLabel for {$entry['type']} course {$entry['course_code']} (Period $per).";
            }
          } else {
            $checkLabAssistantAvail->bind_param('ss', $labAssistantId, $dayLabel);
            $checkLabAssistantAvail->execute();
            if(!$checkLabAssistantAvail->get_result()->fetch_row()){
              $errorsCell[] = "Lab assistant $labAssistantId is not available on $dayLabel for {$entry['type']} course {$entry['course_code']} (Period $per).";
            }
          }
        }
        $dayInt = (int)$day;
        $perInt = (int)$per;
        $semInt = (int)$semester;
        $cc = $entry['course_code'];
        $grp = $entry['class_group'] ?: $class_group;
        if($labAssistantId !== ''){
          $checkLabAssistantClash->bind_param('siiisssiss', $academic_year, $dayInt, $perInt, $semInt, $labAssistantId, $cc, $dept, $semInt, $grp, $academic_year);
          $checkLabAssistantClash->execute();
          $conflictRows = $checkLabAssistantClash->get_result();
          while($conflictRow = $conflictRows->fetch_assoc()){
            if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semInt, $grp, $conflictRow)){
              $errorsCell[] = "Lab assistant $labAssistantId is already assigned another lab or custom special at Day $day, Period $per.";
              break;
            }
          }
        }
      }
    }
    if(isset($selectedB[$day][$per])){
      $entry = $selectedB[$day][$per];
      if(($entry['type'] ?? '') === 'lab' || ($entry['type'] ?? '') === 'custom_special'){
        $cid = (int)($entry['id'] ?? 0);
        $labAssistantId = '';
        if(!empty($entry['is_project'])){
          $labAssistantId = trim((string)($entry['lab_assistant_id'] ?? ''));
        } else {
          $fetchLabAssistant->bind_param('i', $cid);
          $fetchLabAssistant->execute();
          $lr = $fetchLabAssistant->get_result()->fetch_assoc();
          $labAssistantId = isset($lr['Lab_Assistant_ID']) ? trim((string)$lr['Lab_Assistant_ID']) : '';
          if($labAssistantId === ''){
            $errorsCell[] = "Lab assistant is missing for {$entry['type']} course {$entry['course_code']} at Day $day, Period $per (opposite).";
            continue;
          }
        }
        $dayLabel = $dayNames[$day] ?? '';
        if($dayLabel && $labAssistantId !== ''){
          if(!empty($entry['is_project'])){
            if(labAssistantUnavailableOnDay($labAssistantAvailability, $labAssistantId, $day, $dayNames)){
              $errorsCell[] = "Lab assistant $labAssistantId is not available on $dayLabel for {$entry['type']} course {$entry['course_code']} (Period $per, opposite).";
            }
          } else {
            $checkLabAssistantAvail->bind_param('ss', $labAssistantId, $dayLabel);
            $checkLabAssistantAvail->execute();
            if(!$checkLabAssistantAvail->get_result()->fetch_row()){
              $errorsCell[] = "Lab assistant $labAssistantId is not available on $dayLabel for {$entry['type']} course {$entry['course_code']} (Period $per, opposite).";
            }
          }
        }
        $dayInt = (int)$day;
        $perInt = (int)$per;
        $semInt = (int)$semester;
        $cc = $entry['course_code'];
        $grp = $entry['class_group'] ?: $class_group;
        if($labAssistantId !== ''){
          $checkLabAssistantClash->bind_param('siiisssiss', $academic_year, $dayInt, $perInt, $semInt, $labAssistantId, $cc, $dept, $semInt, $grp, $academic_year);
          $checkLabAssistantClash->execute();
          $conflictRows = $checkLabAssistantClash->get_result();
          while($conflictRow = $conflictRows->fetch_assoc()){
            if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semInt, $grp, $conflictRow)){
              $errorsCell[] = "Lab assistant $labAssistantId is already assigned another lab or custom special at Day $day, Period $per (opposite).";
              break;
            }
          }
        }
      }
    }
  }
}
$fetchLabAssistant->close();
$checkLabAssistantAvail->close();
$checkLabAssistantClash->close();

// Validate lab is not busy in other departments/semesters of same parity
$checkLabBusy = $conn->prepare("SELECT Academic_Year, Dept, Semester, Class_Group, Course_Code FROM Routine
                               WHERE Academic_Year=?
                                 AND Class_Day=?
                                 AND Class_Period=?
                                 AND (Semester % 2) = (? % 2)
                                 AND Lab_ID=?
                                 AND NOT (Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Course_Code=?)");
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $entry = $selected[$day][$per];
      if(($entry['type'] ?? '') === 'lab' || ($entry['type'] ?? '') === 'custom_special'){
        $labId = trim((string)($entry['lab_id'] ?? ''));
        if($labId !== ''){
          $dayInt = (int)$day;
          $perInt = (int)$per;
          $semInt = (int)$semester;
          $grp = ($entry['type'] ?? '') === 'custom_special' ? 'ALL' : ($entry['class_group'] ?: $class_group);
          $cc = $entry['course_code'] ?? '';
          $checkLabBusy->bind_param('siiisssiss', $academic_year, $dayInt, $perInt, $semInt, $labId, $academic_year, $dept, $semInt, $grp, $cc);
          $checkLabBusy->execute();
          $conflictRows = $checkLabBusy->get_result();
          while($conflictRow = $conflictRows->fetch_assoc()){
            if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semInt, $grp, $conflictRow)){
              $errorsCell[] = "Lab $labId is already occupied at Day $day, Period $per for this semester parity.";
              break;
            }
          }
        }
      }
    }
    if(isset($selectedB[$day][$per])){
      $entry = $selectedB[$day][$per];
      if(($entry['type'] ?? '') === 'lab' || ($entry['type'] ?? '') === 'custom_special'){
        $labId = trim((string)($entry['lab_id'] ?? ''));
        if($labId !== ''){
          $dayInt = (int)$day;
          $perInt = (int)$per;
          $semInt = (int)$semester;
          $grp = ($entry['type'] ?? '') === 'custom_special' ? 'ALL' : ($entry['class_group'] ?: $class_group);
          $cc = $entry['course_code'] ?? '';
          $checkLabBusy->bind_param('siiisssiss', $academic_year, $dayInt, $perInt, $semInt, $labId, $academic_year, $dept, $semInt, $grp, $cc);
          $checkLabBusy->execute();
          $conflictRows = $checkLabBusy->get_result();
          while($conflictRow = $conflictRows->fetch_assoc()){
            if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semInt, $grp, $conflictRow)){
              $errorsCell[] = "Lab $labId is already occupied at Day $day, Period $per for this semester parity (opposite).";
              break;
            }
          }
        }
      }
    }
  }
}
$checkLabBusy->close();

// Now validate Batch existence for detected groups
if(!empty($groupsUsed)){
  foreach(array_keys($groupsUsed) as $g){
    $stmt = $conn->prepare("SELECT 1 FROM Batch WHERE Dept=? AND Semester=? AND Class_Group=?");
    $stmt->bind_param('sis', $dept, $semester, $g);
    $stmt->execute();
    $res = $stmt->get_result();
    if(!$res->fetch_row()){
      $errors[] = "No Batch found for Dept=$dept, Semester=$semester, Group=$g";
    }
    $stmt->close();
  }
} else if(!empty($groupsForCheck)){
  foreach(array_keys($groupsForCheck) as $g){
    $stmt = $conn->prepare("SELECT 1 FROM Batch WHERE Dept=? AND Semester=? AND Class_Group=?");
    $stmt->bind_param('sis', $dept, $semester, $g);
    $stmt->execute();
    $res = $stmt->get_result();
    if(!$res->fetch_row()){
      $errors[] = "No Batch found for Dept=$dept, Semester=$semester, Group=$g";
    }
    $stmt->close();
  }
}

if($errors){
  echo '<h3>Errors:</h3><ul>'; foreach($errors as $e){ echo '<li>'.htmlspecialchars($e).'</li>'; } echo '</ul>';
  echo '<a href="add_routine.php">Back</a>';
  $conn->rollback();
  if($saveLockAcquired){
    $unlockStmt = $conn->prepare("SELECT RELEASE_LOCK(?)");
    if($unlockStmt){
      $unlockStmt->bind_param('s', $saveLockName);
      $unlockStmt->execute();
      $unlockStmt->close();
    }
  }
  $conn->close();
  exit;
}

// Per-slot clear: only remove existing rows that match the selected slot and group, preserving other slots and other groups
$delSlot = $conn->prepare("DELETE FROM Routine WHERE Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Class_Day=? AND Class_Period=?");
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selected[$day][$per])) continue;
    $grpDel = strtoupper(trim($selected[$day][$per]['class_group'])) ?: $class_group;
    $typesDelSlot = 'ssisii';
    $paramsDelSlot = [$typesDelSlot, $academic_year, $dept, (int)$semester, $grpDel, (int)$day, (int)$per];
    call_user_func_array([$delSlot, 'bind_param'], refValues($paramsDelSlot));
    $delSlot->execute();
  }
}
// Also delete matching slots for opposite-group selections
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selectedB[$day][$per])) continue;
    $grpDel = strtoupper(trim($selectedB[$day][$per]['class_group'])) ?: $class_group;
    $typesDelSlot = 'ssisii';
    $paramsDelSlot = [$typesDelSlot, $academic_year, $dept, (int)$semester, $grpDel, (int)$day, (int)$per];
    call_user_func_array([$delSlot, 'bind_param'], refValues($paramsDelSlot));
    $delSlot->execute();
  }
}
if($delSlot){ $delSlot->close(); }

// Remove existing entries for slots that are now empty in the submitted grid (within current scope)
$keepSlots = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $entry = $selected[$day][$per];
      $grp = ($entry['type'] ?? '') === 'custom_special' ? 'ALL' : ($entry['class_group'] ?: $class_group);
      if($grp){ $keepSlots[$day][$per][$grp] = true; }
    }
    if(isset($selectedB[$day][$per])){
      $entry = $selectedB[$day][$per];
      $grp = ($entry['type'] ?? '') === 'custom_special' ? 'ALL' : ($entry['class_group'] ?: $class_group);
      if($grp){ $keepSlots[$day][$per][$grp] = true; }
    }
  }
}

$fetchExisting = $conn->prepare("SELECT Class_Day, Class_Period, Class_Group FROM Routine WHERE Academic_Year=? AND Dept=? AND Semester=?");
$fetchExisting->bind_param('ssi', $academic_year, $dept, $semPref);
$fetchExisting->execute();
$resExisting = $fetchExisting->get_result();
$delEmpty = $conn->prepare("DELETE FROM Routine WHERE Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Class_Day=? AND Class_Period=?");
while($row = $resExisting->fetch_assoc()){
  $d = (int)$row['Class_Day'];
  $p = (int)$row['Class_Period'];
  $g = strtoupper(trim((string)$row['Class_Group']));
  if(!isset($keepSlots[$d][$p][$g])){
    $typesDelEmpty = 'ssisii';
    $paramsDelEmpty = [$typesDelEmpty, $academic_year, $dept, (int)$semester, $g, $d, $p];
    call_user_func_array([$delEmpty, 'bind_param'], refValues($paramsDelEmpty));
    $delEmpty->execute();
  }
}
$fetchExisting->close();
$delEmpty->close();

// Ensure hardcoded special class course rows exist for this Dept/Sem before inserting Routine rows.
$specialCodesRequested = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per]) && (($selected[$day][$per]['type'] ?? '') === 'special')){
      $code = strtoupper(trim((string)$selected[$day][$per]['course_code']));
      if($code !== '') $specialCodesRequested[$code] = true;
    }
    if(isset($selectedB[$day][$per]) && (($selectedB[$day][$per]['type'] ?? '') === 'special')){
      $code = strtoupper(trim((string)$selectedB[$day][$per]['course_code']));
      if($code !== '') $specialCodesRequested[$code] = true;
    }
  }
}

if(!empty($specialCodesRequested)){
  $upsertSpecial = $conn->prepare("INSERT INTO Course (Course_Code, Course_Name, Dept, Semester, Course_Type, Periods, Elective, Elective_Group)
                                   VALUES (?, ?, ?, ?, 'theory', 1, 0, NULL)
                                   ON DUPLICATE KEY UPDATE
                                     Course_Name=VALUES(Course_Name),
                                     Semester=VALUES(Semester),
                                     Course_Type='theory',
                                     Periods=1,
                                     Elective=0,
                                     Elective_Group=NULL");
  foreach(array_keys($specialCodesRequested) as $specialCode){
    $specialName = $specialClassCatalog[$specialCode] ?? $specialCode;
    $semIns = (int)$semester;
    $upsertSpecial->bind_param('sssi', $specialCode, $specialName, $dept, $semIns);
    if(!$upsertSpecial->execute()){
      $errorsCell[] = "Failed to prepare special class course '".htmlspecialchars($specialCode)."': ".$upsertSpecial->error;
    }
  }
  $upsertSpecial->close();
}

// Enforce hardcoded special-class uniqueness per Dept+Semester (1 period only).
$pendingSpecialCounts = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per]) && (($selected[$day][$per]['type'] ?? '') === 'special')){
      $code = strtoupper(trim((string)$selected[$day][$per]['course_code']));
      if($code !== '') $pendingSpecialCounts[$code] = ($pendingSpecialCounts[$code] ?? 0) + 1;
    }
    if(isset($selectedB[$day][$per]) && (($selectedB[$day][$per]['type'] ?? '') === 'special')){
      $code = strtoupper(trim((string)$selectedB[$day][$per]['course_code']));
      if($code !== '') $pendingSpecialCounts[$code] = ($pendingSpecialCounts[$code] ?? 0) + 1;
    }
  }
}

foreach($pendingSpecialCounts as $code => $pendingCount){
  if($pendingCount > 1){
    $errorsCell[] = "Special course ".htmlspecialchars($code)." can be assigned only once in the selected department and semester (currently: $pendingCount slots).";
  }
}

$pendingCustomSpecialCounts = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per]) && (($selected[$day][$per]['type'] ?? '') === 'custom_special')){
      $code = strtoupper(trim((string)$selected[$day][$per]['course_code']));
      if($code !== '') $pendingCustomSpecialCounts[$code] = ($pendingCustomSpecialCounts[$code] ?? 0) + 1;
    }
    if(isset($selectedB[$day][$per]) && (($selectedB[$day][$per]['type'] ?? '') === 'custom_special')){
      $code = strtoupper(trim((string)$selectedB[$day][$per]['course_code']));
      if($code !== '') $pendingCustomSpecialCounts[$code] = ($pendingCustomSpecialCounts[$code] ?? 0) + 1;
    }
  }
}

if(!empty($pendingCustomSpecialCounts)){
  $customSpecialCodes = array_keys($pendingCustomSpecialCounts);
  $inPlaceholders = implode(',', array_fill(0, count($customSpecialCodes), '?'));
  $existingCustomCounts = [];

  $sqlCustomCourse = "SELECT Course_Code, Periods
                      FROM Course
                      WHERE Dept=? AND Semester=?
                        AND LOWER(TRIM(Course_Type))='custom_special'
                        AND Course_Code IN ($inPlaceholders)";
  $stmtCustomCourse = $conn->prepare($sqlCustomCourse);
  $typesCustomCourse = 'si' . str_repeat('s', count($customSpecialCodes));
  $paramsCustomCourse = [$typesCustomCourse, $dept, (int)$semester];
  foreach($customSpecialCodes as $code){ $paramsCustomCourse[] = $code; }
  call_user_func_array([$stmtCustomCourse, 'bind_param'], refValues($paramsCustomCourse));
  $stmtCustomCourse->execute();
  $resCustomCourse = $stmtCustomCourse->get_result();
  $customMaxPeriods = [];
  while($row = $resCustomCourse->fetch_assoc()){
    $code = trim($row['Course_Code']);
    if($code !== ''){
      $customMaxPeriods[$code] = max(1, (int)($row['Periods'] ?? 1));
    }
  }
  $stmtCustomCourse->close();

  $sqlCustomCounts = "SELECT r.Course_Code, COUNT(*) AS cnt
                      FROM Routine r
                      JOIN Course co ON co.Course_Code=r.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(r.Dept))
                      WHERE r.Academic_Year=? AND r.Dept=? AND r.Semester=?
                        AND LOWER(TRIM(co.Course_Type))='custom_special'
                        AND r.Course_Code IN ($inPlaceholders)
                      GROUP BY r.Course_Code";
  $stmtCustomCounts = $conn->prepare($sqlCustomCounts);
  $typesCustomCounts = 'ssi' . str_repeat('s', count($customSpecialCodes));
  $paramsCustomCounts = [$typesCustomCounts, $academic_year, $dept, (int)$semester];
  foreach($customSpecialCodes as $code){ $paramsCustomCounts[] = $code; }
  call_user_func_array([$stmtCustomCounts, 'bind_param'], refValues($paramsCustomCounts));
  $stmtCustomCounts->execute();
  $resCustomCounts = $stmtCustomCounts->get_result();
  while($row = $resCustomCounts->fetch_assoc()){
    $code = trim($row['Course_Code']);
    if($code !== ''){
      $existingCustomCounts[$code] = (int)$row['cnt'];
    }
  }
  $stmtCustomCounts->close();

  foreach($pendingCustomSpecialCounts as $code => $pendingCount){
    $existingCount = $existingCustomCounts[$code] ?? 0;
    $maxPeriods = $customMaxPeriods[$code] ?? 1;
    if(($existingCount + $pendingCount) > $maxPeriods){
      $errorsCell[] = "Special course ".htmlspecialchars($code)." exceeds its maximum of $maxPeriods periods (existing $existingCount, requested $pendingCount).";
    }
  }
}

$pendingElectiveCounts = [];
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(isset($selected[$day][$per])){
      $entry = $selected[$day][$per];
      if(($entry['type'] === 'theory' || $entry['type'] === 'elective_theory') && !empty($entry['is_elective'])){
        $code = trim($entry['course_code']);
        if($code !== ''){ $pendingElectiveCounts[$code] = ($pendingElectiveCounts[$code] ?? 0) + 1; }
      }
    }
    if(isset($selectedB[$day][$per])){
      $entry = $selectedB[$day][$per];
      if(($entry['type'] === 'theory' || $entry['type'] === 'elective_theory') && !empty($entry['is_elective'])){
        $code = trim($entry['course_code']);
        if($code !== ''){ $pendingElectiveCounts[$code] = ($pendingElectiveCounts[$code] ?? 0) + 1; }
      }
    }
  }
}

$electiveGroupPeriodCheck = $conn->prepare("SELECT Elective_Group, GROUP_CONCAT(CONCAT(Course_Code, '(', Periods, ')') ORDER BY Course_Code SEPARATOR ', ') AS courses
                                           FROM Course
                                           WHERE Dept=? AND Semester=? AND COALESCE(Elective, 0)=1 AND TRIM(COALESCE(Elective_Group, '')) <> ''
                                           GROUP BY Elective_Group
                                           HAVING COUNT(DISTINCT Periods) > 1");
if($electiveGroupPeriodCheck){
  $electiveGroupPeriodCheck->bind_param('si', $dept, $semPref);
  $electiveGroupPeriodCheck->execute();
  $resElectiveGroupPeriods = $electiveGroupPeriodCheck->get_result();
  while($row = $resElectiveGroupPeriods->fetch_assoc()){
    $group = trim((string)$row['Elective_Group']);
    $courses = trim((string)($row['courses'] ?? ''));
    $errorsCell[] = "Elective group ".htmlspecialchars($group)." must have the same total periods for every paired course".($courses !== '' ? " ($courses)." : ".");
  }
  $electiveGroupPeriodCheck->close();
}

if(!empty($pendingElectiveCounts)){
  $existingElectiveCounts = [];
  $electiveMaxPeriods = [];
  $courseCodes = array_keys($pendingElectiveCounts);
  $inPlaceholders = implode(',', array_fill(0, count($courseCodes), '?'));
  $sqlElectivePeriods = "SELECT Course_Code, Periods
                         FROM Course
                         WHERE Dept=? AND Semester=? AND COALESCE(Elective, 0)=1
                           AND Course_Code IN ($inPlaceholders)";
  $stmtElectivePeriods = $conn->prepare($sqlElectivePeriods);
  $typesElectivePeriods = 'si' . str_repeat('s', count($courseCodes));
  $paramsElectivePeriods = [$typesElectivePeriods, $dept, (int)$semester];
  foreach($courseCodes as $code){ $paramsElectivePeriods[] = $code; }
  call_user_func_array([$stmtElectivePeriods, 'bind_param'], refValues($paramsElectivePeriods));
  $stmtElectivePeriods->execute();
  $resElectivePeriods = $stmtElectivePeriods->get_result();
  while($row = $resElectivePeriods->fetch_assoc()){
    $code = trim($row['Course_Code']);
    if($code !== ''){ $electiveMaxPeriods[$code] = max(1, (int)($row['Periods'] ?? 1)); }
  }
  $stmtElectivePeriods->close();

  $sqlElective = "SELECT r.Course_Code, COUNT(*) AS cnt
                   FROM Routine r
                   JOIN Course co ON co.Course_Code=r.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(r.Dept))
                   WHERE r.Academic_Year=? AND r.Dept=? AND r.Semester=?
                     AND LOWER(TRIM(co.Course_Type)) IN ('theory','elective_theory')
                     AND r.Course_Code IN ($inPlaceholders)
                   GROUP BY r.Course_Code";
  $stmtElective = $conn->prepare($sqlElective);
  $typesElective = 'ssi' . str_repeat('s', count($courseCodes));
  $paramsElective = [$typesElective, $academic_year, $dept, (int)$semester];
  foreach($courseCodes as $code){ $paramsElective[] = $code; }
  call_user_func_array([$stmtElective, 'bind_param'], refValues($paramsElective));
  $stmtElective->execute();
  $resElective = $stmtElective->get_result();
  while($row = $resElective->fetch_assoc()){
    $code = trim($row['Course_Code']);
    if($code !== ''){ $existingElectiveCounts[$code] = (int)$row['cnt']; }
  }
  $stmtElective->close();

  foreach($pendingElectiveCounts as $code => $pending){
    $dbCount = $existingElectiveCounts[$code] ?? 0;
    $maxPeriods = $electiveMaxPeriods[$code] ?? 1;
    if(($dbCount + $pending) > $maxPeriods){
      $errorsCell[] = "Elective course ".htmlspecialchars($code)." exceeds its maximum of $maxPeriods periods (existing $dbCount, requested $pending).";
    }
  }
}

// Validate: opposite A/B groups at the same slot must not have the same lab course
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selected[$day][$per])) continue;
    $entry = $selected[$day][$per];
    if($entry['type'] === 'lab'){
      $grp = strtoupper(trim($entry['class_group']));
      if($grp==='A' || $grp==='B'){
        $other = ($grp==='A') ? 'B' : 'A';
        $existingOppCode = $existingBySlotGroup[$day][$per][$other] ?? '';
        if($existingOppCode && strcasecmp($existingOppCode, $entry['course_code'])===0){
          $errorsCell[] = "At Day $day, Period $per groups $grp and $other cannot take the same lab (".htmlspecialchars($entry['course_code']).").";
        }
        // Cross-check with opposite-group within this submission
        if(isset($selectedB[$day][$per])){
          $oppEntry = $selectedB[$day][$per];
          if(strtoupper(trim($oppEntry['class_group'])) === $other && strcasecmp($oppEntry['course_code'], $entry['course_code'])===0){
            $errorsCell[] = "At Day $day, Period $per groups $grp and $other cannot take the same lab (".htmlspecialchars($entry['course_code']).") in the same save.";
          }
        }
      }
    }
  }
}
// Validate opposite-group set similarly
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selectedB[$day][$per])) continue;
    $entry = $selectedB[$day][$per];
    if($entry['type'] === 'lab'){
      $grp = strtoupper(trim($entry['class_group']));
      if($grp==='A' || $grp==='B'){
        $other = ($grp==='A') ? 'B' : 'A';
        $existingOppCode = $existingBySlotGroup[$day][$per][$other] ?? '';
        if($existingOppCode && strcasecmp($existingOppCode, $entry['course_code'])===0){
          $errorsCell[] = "At Day $day, Period $per groups $grp and $other cannot take the same lab (".htmlspecialchars($entry['course_code']).").";
        }
        if(isset($selected[$day][$per])){
          $oppEntry = $selected[$day][$per];
          if(strtoupper(trim($oppEntry['class_group'])) === $other && strcasecmp($oppEntry['course_code'], $entry['course_code'])===0){
            $errorsCell[] = "At Day $day, Period $per groups $grp and $other cannot take the same lab (".htmlspecialchars($entry['course_code']).") in the same save.";
          }
        }
      }
    }
  }
}

// Validate lab blocks: labs must occupy exactly the configured consecutive periods
// Enforce: Weekly per-group same-lab-course only once (anchor-based to avoid flagging the 4-period tail cells)
$labAnchorsSeen = [];
$validateLabSpan = function($entry, $day, $per, $label) use (&$errorsCell) {
  if(($entry['type'] ?? '') !== 'lab') return;
  $span = (int)($entry['periods'] ?? 4);
  if($span <= 0) $span = 4;
  if($per + $span - 1 > 7){
    $errorsCell[] = "Lab course '".htmlspecialchars((string)($entry['course_code'] ?? ''))."' at Day $day, Period $per exceeds the available timetable span for {$span} periods.";
    return;
  }
  for($offset=0; $offset<$span; $offset++){
    $pIdx = $per + $offset;
    $expectedId = (string)($entry['id'] ?? '');
    $cellId = '';
    if($label === 'opposite'){
      global $selectedB;
      $cellId = isset($selectedB[$day][$pIdx]) ? (string)$selectedB[$day][$pIdx]['id'] : '';
    } else {
      global $selected;
      $cellId = isset($selected[$day][$pIdx]) ? (string)$selected[$day][$pIdx]['id'] : '';
    }
    if($cellId !== $expectedId){
      $errorsCell[] = "Lab course '".htmlspecialchars((string)($entry['course_code'] ?? ''))."' at Day $day, Period $per must occupy {$span} consecutive periods.";
      return;
    }
  }
};
$recordLabAnchor = function($entry, $day, $per, $source) use (&$labAnchorsSeen, &$errorsCell, $existingLabAnchors) {
  $grp = strtoupper(trim($entry['class_group']));
  $code = trim($entry['course_code']);
  if(!$grp || !$code) return;
  $key = $grp . '|' . strtolower($code);

  if(isset($labAnchorsSeen[$key])){
    $prev = $labAnchorsSeen[$key];
    if($prev['day'] !== $day || $prev['period'] !== $per){
      $errorsCell[] = "Lab course '".htmlspecialchars($code)."' already scheduled for group '{$grp}' this week (previous at Day {$prev['day']}, Period {$prev['period']}).";
    }
    return;
  }

  // Check against DB anchors for the same group/course (allow only if matching the same slot)
  if(isset($existingLabAnchors[$grp][$code])){
    $matchSame = false;
    foreach($existingLabAnchors[$grp][$code] as $anc){
      if($anc[0]===$day && $anc[1]===$per){ $matchSame = true; break; }
    }
    if(!$matchSame){
      $errorsCell[] = "Group {$grp} already has lab course ".htmlspecialchars($code)." scheduled this week at another slot.";
    }
  }

  $labAnchorsSeen[$key] = ['day' => $day, 'period' => $per, 'source' => $source];
};

for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selectedB[$day][$per])) continue;
    $entry = $selectedB[$day][$per];
    if($entry['type'] !== 'lab') continue;
    $isAnchor = ($per === 1) || !isset($selectedB[$day][$per-1]) || $selectedB[$day][$per-1]['id'] !== $entry['id'];
    if(!$isAnchor) continue;
    $validateLabSpan($entry, $day, $per, 'opposite');
    $recordLabAnchor($entry, $day, $per, 'opposite');
  }
}

for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selected[$day][$per])) continue;
    $entry = $selected[$day][$per];
    if($entry['type'] !== 'lab') continue;
    $isAnchor = ($per === 1) || !isset($selected[$day][$per-1]) || $selected[$day][$per-1]['id'] !== $entry['id'];
    if(!$isAnchor) continue;
    $validateLabSpan($entry, $day, $per, 'main');
  }
}

// Back-end no longer blocks 3+ consecutive non-lab periods; UI warnings cover this scenario.

// Validate teacher conflicts in the DB at current selections before attempting insert
// This catches electives whose teachers are already busy in the DB
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selected[$day][$per])) continue;
    $entry = $selected[$day][$per];
    $tid = $entry['teacher_id'];
    if(!$tid) continue;
    $semScope = (int)$semester;
    $dayInt = (int)$day;
    $perInt = (int)$per;
    $grpScope = $entry['class_group'] ?: ($class_group ?: 'ALL');
    if(($entry['type'] ?? '') === 'custom_special'){
      // Teacher conflicts are checked across departments within the same semester parity.
      $check = $conn->prepare("SELECT Academic_Year, Dept, Semester, Class_Group, Course_Code FROM Routine
                               WHERE Teacher_ID=?
                                 AND Academic_Year=?
                                 AND Class_Day=?
                                 AND Class_Period=?
                                 AND (Semester % 2) = (? % 2)
                                 AND NOT (Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Course_Code=?)");
      $cc = $entry['course_code'] ?? '';
      $check->bind_param('ssiiississ', $tid, $academic_year, $dayInt, $perInt, $semScope, $academic_year, $dept, $semScope, $grpScope, $cc);
      $check->execute();
      $conflictRows = $check->get_result();
      while($conflictRow = $conflictRows->fetch_assoc()){
        if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semScope, $grpScope, $conflictRow)){
          $errorsCell[] = "Teacher ID $tid is already assigned to another class at Day $day, Period $per across the timetable.";
          break;
        }
      }
      $check->close();
    } else {
      // First check if this teacher is busy in any custom special course at this Day/Period
      $checkSpecial = $conn->prepare("SELECT r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code FROM Routine r
                                      LEFT JOIN Course c ON r.Course_Code = c.Course_Code AND LOWER(TRIM(c.Dept)) = LOWER(TRIM(r.Dept))
                                      WHERE r.Teacher_ID=? AND r.Academic_Year=? AND r.Class_Day=? AND r.Class_Period=? 
                                        AND (r.Semester % 2) = (? % 2)
                                        AND LOWER(TRIM(c.Course_Type)) = 'custom_special'");
      $checkSpecial->bind_param('ssiii', $tid, $academic_year, $dayInt, $perInt, $semScope);
      $checkSpecial->execute();
      $conflictRows = $checkSpecial->get_result();
      while($conflictRow = $conflictRows->fetch_assoc()){
        if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semScope, $grpScope, $conflictRow)){
          $errorsCell[] = "Teacher ID $tid is already assigned to another class at Day $day, Period $per across the timetable.";
          break;
        }
      }
      if(!empty($errorsCell) && end($errorsCell) === "Teacher ID $tid is already assigned to another class at Day $day, Period $per across the timetable."){
      } else {
        $check = $conn->prepare("SELECT Academic_Year, Dept, Semester, Class_Group, Course_Code FROM Routine
                                 WHERE Teacher_ID=?
                                   AND Academic_Year=?
                                   AND Class_Day=?
                                   AND Class_Period=?
                                   AND (Semester % 2) = (? % 2)
                                   AND NOT (Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Course_Code=?)");
        $cc = $entry['course_code'] ?? '';
        $check->bind_param('ssiiississ', $tid, $academic_year, $dayInt, $perInt, $semScope, $academic_year, $dept, $semScope, $grpScope, $cc);
        $check->execute();
        $conflictRows = $check->get_result();
        while($conflictRow = $conflictRows->fetch_assoc()){
          if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semScope, $grpScope, $conflictRow)){
            $errorsCell[] = "Teacher ID $tid is already assigned to another class at Day $day, Period $per in the database.";
            break;
          }
        }
        $check->close();
      }
      $checkSpecial->close();
    }
  }
}
// Same check for opposite-group selections
for($day=1; $day<=6; $day++){
  for($per=1; $per<=7; $per++){
    if(!isset($selectedB[$day][$per])) continue;
    $entry = $selectedB[$day][$per];
    $tid = $entry['teacher_id'];
    if(!$tid) continue;
    $semScope = (int)$semester;
    $dayInt = (int)$day;
    $perInt = (int)$per;
    $grpScope = $entry['class_group'] ?: ($class_group ?: 'ALL');
    if(($entry['type'] ?? '') === 'custom_special'){
      $check = $conn->prepare("SELECT Academic_Year, Dept, Semester, Class_Group, Course_Code FROM Routine
                               WHERE Teacher_ID=?
                                 AND Academic_Year=?
                                 AND Class_Day=?
                                 AND Class_Period=?
                                 AND (Semester % 2) = (? % 2)
                                 AND NOT (Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Course_Code=?)");
      $cc = $entry['course_code'] ?? '';
      $check->bind_param('ssiiississ', $tid, $academic_year, $dayInt, $perInt, $semScope, $academic_year, $dept, $semScope, $grpScope, $cc);
      $check->execute();
      $conflictRows = $check->get_result();
      while($conflictRow = $conflictRows->fetch_assoc()){
        if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semScope, $grpScope, $conflictRow)){
          $errorsCell[] = "Teacher ID $tid is already assigned to another class at Day $day, Period $per across the timetable (opposite-group).";
          break;
        }
      }
      $check->close();
    } else {
      // First check if this teacher is busy in any custom special course at this Day/Period
      $checkSpecial = $conn->prepare("SELECT r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code FROM Routine r
                                      LEFT JOIN Course c ON r.Course_Code = c.Course_Code AND LOWER(TRIM(c.Dept)) = LOWER(TRIM(r.Dept))
                                      WHERE r.Teacher_ID=? AND r.Academic_Year=? AND r.Class_Day=? AND r.Class_Period=? 
                                        AND (r.Semester % 2) = (? % 2)
                                        AND LOWER(TRIM(c.Course_Type)) = 'custom_special'");
      $checkSpecial->bind_param('ssiii', $tid, $academic_year, $dayInt, $perInt, $semScope);
      $checkSpecial->execute();
      $conflictRows = $checkSpecial->get_result();
      while($conflictRow = $conflictRows->fetch_assoc()){
        if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semScope, $grpScope, $conflictRow)){
          $errorsCell[] = "Teacher ID $tid is already assigned to another class at Day $day, Period $per across the timetable (opposite-group).";
          break;
        }
      }
      if(!empty($errorsCell) && end($errorsCell) === "Teacher ID $tid is already assigned to another class at Day $day, Period $per across the timetable (opposite-group)."){
      } else {
        $check = $conn->prepare("SELECT Academic_Year, Dept, Semester, Class_Group, Course_Code FROM Routine
                                 WHERE Teacher_ID=?
                                   AND Academic_Year=?
                                   AND Class_Day=?
                                   AND Class_Period=?
                                   AND (Semester % 2) = (? % 2)
                                   AND NOT (Academic_Year=? AND Dept=? AND Semester=? AND Class_Group=? AND Course_Code=?)");
        $cc = $entry['course_code'] ?? '';
        $check->bind_param('ssiiississ', $tid, $academic_year, $dayInt, $perInt, $semScope, $academic_year, $dept, $semScope, $grpScope, $cc);
        $check->execute();
        $conflictRows = $check->get_result();
        while($conflictRow = $conflictRows->fetch_assoc()){
          if(!allowsFourPeriodLabBoundaryClash($conn, $entry, $academic_year, $dayInt, $perInt, $dept, $semScope, $grpScope, $conflictRow)){
            $errorsCell[] = "Teacher ID $tid is already assigned to another class at Day $day, Period $per in the database (opposite-group).";
            break;
          }
        }
        $check->close();
      }
      $checkSpecial->close();
    }
  }
}

// Validate: same teacher cannot be allocated more than one lab in a single day
for($day=1; $day<=6; $day++){
  $teacherLabSeen = [];
  for($per=1; $per<=7; $per++){
    if(!isset($selected[$day][$per])) continue;
    $entry = $selected[$day][$per];
    if($entry['type'] === 'lab'){
      $tid = $entry['teacher_id'];
      if(!$tid) continue;
      // Anchor detection: count a lab only at the start of its block to avoid quadruple counting
      $isAnchor = ($per === 1) || !isset($selected[$day][$per-1]) || $selected[$day][$per-1]['id'] !== $entry['id'];
      if(!$isAnchor) continue;
      if(isset($teacherLabSeen[$tid])){
        $errorsCell[] = "Teacher ID $tid has more than one lab allocated on Day $day. Only one lab per day is allowed.";
      } else {
        $teacherLabSeen[$tid] = true;
      }
    }
  }
  // Check opposite-group selections on the same day for teacher lab duplicates
  for($per=1; $per<=7; $per++){
    if(!isset($selectedB[$day][$per])) continue;
    $entry = $selectedB[$day][$per];
    if($entry['type'] === 'lab'){
      $tid = $entry['teacher_id'];
      if(!$tid) continue;
      $isAnchor = ($per === 1) || !isset($selectedB[$day][$per-1]) || $selectedB[$day][$per-1]['id'] !== $entry['id'];
      if(!$isAnchor) continue;
      if(isset($teacherLabSeen[$tid])){
        $errorsCell[] = "Teacher ID $tid has more than one lab allocated on Day $day (including opposite-group). Only one lab per day is allowed.";
      } else {
        $teacherLabSeen[$tid] = true;
      }
    }
  }
}

if(empty($errorsCell)){
  // Prepare insert after validation
  $ins = $conn->prepare("INSERT INTO Routine (Academic_Year, Dept, Semester, Class_Group, Course_Code, Teacher_ID, Lab_Assistant_ID, Lab_ID, Class_Day, Class_Period) VALUES (?,?,?,?,?,?,?,?,?,?)");
  $inserted = 0;
  for($day=1; $day<=6; $day++){
    for($per=1; $per<=7; $per++){
      if(!isset($selected[$day][$per])) continue;
      $yr2 = $academic_year;
      $dep2 = $dept; // preserve case to satisfy FK constraints
      $sem2 = (int)$semester;
      $grp2 = (!empty($selected[$day][$per]['is_special']) || ($selected[$day][$per]['type'] ?? '') === 'custom_special')
        ? 'ALL'
        : ($selected[$day][$per]['class_group'] ?: $class_group);
      $cc = $selected[$day][$per]['course_code'];
      $tid = $selected[$day][$per]['teacher_id'];
      $labAssistantId = $selected[$day][$per]['lab_assistant_id'] ?? null;
      $labId = $selected[$day][$per]['lab_id'] ?? null;
      $d = (int)$day;
      $p = (int)$per;
      $typesIns = 'ssisssssii';
      $paramsIns = [$typesIns, $yr2, $dep2, $sem2, $grp2, $cc, $tid, $labAssistantId, $labId, $d, $p];
      call_user_func_array([$ins, 'bind_param'], refValues($paramsIns));
      if(!$ins->execute()){
        $errorsCell[] = "Failed to save Day $day, Period $per (Teacher_ID=$tid): ".$ins->error;
      } else {
        $inserted++;
      }
    }
  }
  // Insert opposite-group selections
  for($day=1; $day<=6; $day++){
    for($per=1; $per<=7; $per++){
      if(!isset($selectedB[$day][$per])) continue;
      $yr2 = $academic_year;
      $dep2 = $dept;
      $sem2 = (int)$semester;
      $grp2 = (!empty($selectedB[$day][$per]['is_special']) || ($selectedB[$day][$per]['type'] ?? '') === 'custom_special')
        ? 'ALL'
        : ($selectedB[$day][$per]['class_group'] ?: $class_group);
      $cc = $selectedB[$day][$per]['course_code'];
      $tid = $selectedB[$day][$per]['teacher_id'];
      $labAssistantId = $selectedB[$day][$per]['lab_assistant_id'] ?? null;
      $labId = $selectedB[$day][$per]['lab_id'] ?? null;
      $d = (int)$day;
      $p = (int)$per;
      $typesIns = 'ssisssssii';
      $paramsIns = [$typesIns, $yr2, $dep2, $sem2, $grp2, $cc, $tid, $labAssistantId, $labId, $d, $p];
      call_user_func_array([$ins, 'bind_param'], refValues($paramsIns));
      if(!$ins->execute()){
        $errorsCell[] = "Failed to save Day $day, Period $per (opposite-group, Teacher_ID=$tid): ".$ins->error;
      } else {
        $inserted++;
      }
    }
  }
  $ins->close();
}

// Commit or rollback
if(empty($errorsCell)){
  $conn->commit();
} else {
  $conn->rollback();
}
if($saveLockAcquired){
  $unlockStmt = $conn->prepare("SELECT RELEASE_LOCK(?)");
  if($unlockStmt){
    $unlockStmt->bind_param('s', $saveLockName);
    $unlockStmt->execute();
    $unlockStmt->close();
  }
}

// Build save summary for UI feedback
if(!isset($inserted)) { $inserted = 0; }
$grpListOut = !empty($groupsUsed) ? ('Groups: '.implode(',', array_keys($groupsUsed))) : ('Group: '.($class_group ?: 'N/A'));
$saveSummary = "Saved $inserted entries. $grpListOut. Received $receivedCells selections.";

$conn->close();

if(!empty($errorsCell)){
  $_SESSION['routine_save_summary'] = $saveSummary;
  $_SESSION['routine_save_errors'] = $errorsCell;
  header('Location: add_routine.php');
  exit;
}

$redirectTarget = '';
if($redirect_to !== '' && preg_match('/^[A-Za-z0-9_\-\/]+\.php(\?.*)?$/', $redirect_to)){
  $redirectTarget = $redirect_to;
}
if(empty($errorsCell) && empty($errors) && $redirectTarget !== ''){
  header('Location: '.$redirectTarget);
  exit;
}

// Report saved entries and groups involved
echo $saveSummary;
if($receivedCells === 0){
  echo '<div style="color:#a00; margin-top:8px;">No grid selections were posted. Ensure the grid is enabled (Dept/Sem/Group/Year selected) and try again.</div>';
}
if($errorsCell){
  echo '<h4>Some issues:</h4><ul>';
  foreach($errorsCell as $e){ echo '<li>'.htmlspecialchars($e).'</li>'; }
  echo '</ul>';
}

echo '<br><a href="add_routine.php">Back to Routine</a>';

echo ' | <a href="add_assignment.php">Add Assignment</a>';
?>
