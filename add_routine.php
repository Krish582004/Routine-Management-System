<?php
require_once __DIR__ . '/auth.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
if(function_exists('opcache_invalidate')){
  @opcache_invalidate(__FILE__, true);
}
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
$currentUser = current_user();
$currentRole = current_role();
$deptScope = user_department_scope();
$isBshuDeptMaker = ($currentRole === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu');
$isNonBshuDeptMaker = ($currentRole === ROLE_DEPT_MAKER && !$isBshuDeptMaker);
$deptScopeDisplay = $deptScope ? strtoupper($deptScope) : '';
$roleLabels = [
  ROLE_SUPER_ADMIN => 'Super Admin',
  ROLE_ROUTINE_CELL_COORDINATOR => 'Routine Cell Coordinator',
  ROLE_DEPT_MAKER => 'Departmental Routine Maker'
];
$roleBadge = $roleLabels[$currentRole] ?? 'User';
// Flash save feedback
$saveSummary = $_SESSION['routine_save_summary'] ?? '';
$saveErrors = $_SESSION['routine_save_errors'] ?? [];
unset($_SESSION['routine_save_summary'], $_SESSION['routine_save_errors']);
// add_routine.php - Create routine with a 7x5 matrix
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "routine";
$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) { die("Connection failed: " . $conn->connect_error); }

// Get departments and data needed for client-side filtering
// Departments present in Batch table (drive filters from Batch)
$departments = [];
$res = $conn->query("SELECT DISTINCT TRIM(Dept) AS Dept FROM Batch ORDER BY Dept");
while($row = $res->fetch_assoc()) { $departments[] = $row['Dept']; }
$res->close();

// Lab assistant availability metadata (allowed days)
$labAssistantAvailability = [];
$sql = "SELECT la.Lab_Assistant_ID,
         TRIM(la.Dept) AS Dept,
         GROUP_CONCAT(laa.Available_Day ORDER BY FIELD(laa.Available_Day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday')) AS Days
    FROM Lab_Assistant la
    LEFT JOIN Lab_Assistant_Availability laa ON laa.Lab_Assistant_ID = la.Lab_Assistant_ID
    GROUP BY la.Lab_Assistant_ID, la.Dept";
$res = $conn->query($sql);
if($res){
  while($row = $res->fetch_assoc()) {
    $aid = trim($row['Lab_Assistant_ID']);
    if($aid === '') { continue; }
    $days = [];
    if(!empty($row['Days'])){
      $parts = explode(',', $row['Days']);
      $days = array_values(array_filter(array_map(function($d){
        return ucfirst(strtolower(trim($d)));
      }, $parts)));
    }
    $labAssistantAvailability[$aid] = [
      'dept' => trim($row['Dept'] ?? ''),
      'days' => $days,
    ];
  }
  $res->close();
}

if ($deptScope && !$isBshuDeptMaker) {
  $filtered = [];
  foreach ($departments as $deptRow) {
    if (strtolower(trim($deptRow)) === $deptScope) {
      $filtered[] = $deptRow;
    }
  }
  if (empty($filtered)) {
    $filtered[] = strtoupper($deptScope);
  }
  $departments = $filtered;
}

$classes = [];
$sql = "SELECT c.Class_ID,
         TRIM(c.Dept) AS Dept,
         c.Semester,
         c.Class_Group,
         TRIM(c.Academic_Year) AS Academic_Year,
         c.Course_Code,
         c.Teacher_ID AS Primary_Teacher_ID,
         c.Lab_Assistant_ID,
         co.Course_Name,
         co.Course_Type,
         co.Periods,
         co.Elective,
         co.Elective_Group,
         -- Aggregate all teachers for display (primary + Class_Teacher entries)
         CONCAT_WS(
           ' + ',
           (SELECT t2.Teacher_Name FROM Teacher t2 WHERE t2.Teacher_ID = c.Teacher_ID),
           (
             SELECT GROUP_CONCAT(t.Teacher_Name ORDER BY t.Teacher_Name SEPARATOR ' + ')
             FROM Class_Teacher ct
             JOIN Teacher t ON t.Teacher_ID = ct.Teacher_ID
             WHERE ct.Class_ID = c.Class_ID
               AND ct.Teacher_ID <> c.Teacher_ID
           )
         ) AS Teacher_Names,
         -- Aggregate all teacher IDs (primary + Class_Teacher entries)
         CONCAT_WS(
           ' + ',
           c.Teacher_ID,
           (
             SELECT GROUP_CONCAT(ct.Teacher_ID ORDER BY ct.Teacher_ID SEPARATOR ' + ')
             FROM Class_Teacher ct
             WHERE ct.Class_ID = c.Class_ID
               AND ct.Teacher_ID <> c.Teacher_ID
           )
         ) AS Teacher_IDs
  FROM Class c
  JOIN Course co
    ON co.Course_Code = c.Course_Code
   AND LOWER(TRIM(co.Dept)) = LOWER(TRIM(c.Dept))
  ORDER BY Dept, c.Semester, c.Class_Group, co.Course_Name, Teacher_Names";
$res = $conn->query($sql);
while($row = $res->fetch_assoc()) { $classes[] = $row; }
$res->close();

// Directory for staff dropdowns (project courses)
$teacherDirectory = [];
$res = $conn->query("SELECT Teacher_ID, Teacher_Name FROM Teacher ORDER BY Teacher_Name");
if($res){
  while($row = $res->fetch_assoc()){
    $teacherDirectory[] = $row;
  }
  $res->close();
}

$labAssistantDirectory = [];
$res = $conn->query("SELECT Lab_Assistant_ID, Lab_Assistant_Name FROM Lab_Assistant ORDER BY Lab_Assistant_Name");
if($res){
  while($row = $res->fetch_assoc()){
    $labAssistantDirectory[] = $row;
  }
  $res->close();
}

// Allowed labs per class
$classLabs = [];
$res = $conn->query("SELECT cl.Class_ID, l.Lab_ID, l.Lab_Name FROM Class_Lab cl JOIN Lab l ON l.Lab_ID = cl.Lab_ID ORDER BY l.Lab_Name");
if($res){
  while($row = $res->fetch_assoc()){
    $cid = (string)$row['Class_ID'];
    if(!isset($classLabs[$cid])){ $classLabs[$cid] = []; }
    $classLabs[$cid][] = [
      'Lab_ID' => $row['Lab_ID'],
      'Lab_Name' => $row['Lab_Name']
    ];
  }
  $res->close();
}

// Batch combinations to drive Semester and Group filters
$batch = [];
$res = $conn->query("SELECT TRIM(Dept) AS Dept, Semester, Class_Group FROM Batch ORDER BY Dept, Semester, Class_Group");
while($row = $res->fetch_assoc()) { $batch[] = $row; }
$res->close();

// Get all available semesters from Batch for dropdown
$availableSemesters = [];
$res = $conn->query("SELECT DISTINCT Semester FROM Batch ORDER BY Semester");
while($row = $res->fetch_assoc()) { $availableSemesters[] = $row['Semester']; }
$res->close();
if ($isBshuDeptMaker) {
  $availableSemesters = array_values(array_filter($availableSemesters, function($sem){
    $v = (int)$sem;
    return $v === 1 || $v === 2;
  }));
} elseif ($isNonBshuDeptMaker) {
  $availableSemesters = array_values(array_filter($availableSemesters, function($sem){
    $v = (int)$sem;
    return $v !== 1 && $v !== 2;
  }));
}

// Existing Routine entries to prefill grid selections
$routines = [];
$hasRoutineClassId = false;
$colRes = $conn->query("SHOW COLUMNS FROM Routine LIKE 'Class_ID'");
if ($colRes) {
  $hasRoutineClassId = ($colRes->num_rows > 0);
  $colRes->close();
}
$hasRoutineLabAssistant = false;
$colRes = $conn->query("SHOW COLUMNS FROM Routine LIKE 'Lab_Assistant_ID'");
if ($colRes) {
  $hasRoutineLabAssistant = ($colRes->num_rows > 0);
  $colRes->close();
}
$routineSelectPrefix = $hasRoutineClassId ? "r.Class_ID" : "NULL AS Class_ID";
$routineLabAssistantSelect = $hasRoutineLabAssistant ? "r.Lab_Assistant_ID" : "NULL AS Lab_Assistant_ID";
$res = $conn->query("SELECT $routineSelectPrefix, r.Academic_Year, r.Dept, r.Semester, r.Class_Group, r.Course_Code, r.Teacher_ID, $routineLabAssistantSelect, r.Lab_ID, r.Class_Day, r.Class_Period, c.Course_Type FROM Routine r LEFT JOIN Course c ON c.Course_Code = r.Course_Code AND LOWER(TRIM(c.Dept)) = LOWER(TRIM(r.Dept))");
while($row = $res->fetch_assoc()) { $routines[] = $row; }
$res->close();

// Teacher availability metadata (regular flag + allowed days)
$teacherAvailability = [];
$sql = "SELECT t.Teacher_ID,
         t.Regular,
         GROUP_CONCAT(ta.Available_Day ORDER BY FIELD(ta.Available_Day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday')) AS Days
    FROM Teacher t
    LEFT JOIN Teacher_Availability ta ON ta.Teacher_ID = t.Teacher_ID
    GROUP BY t.Teacher_ID, t.Regular";
$res = $conn->query($sql);
while($row = $res->fetch_assoc()) {
  $tid = trim($row['Teacher_ID']);
  if($tid === '') { continue; }
  $days = [];
  if(!empty($row['Days'])){
    $parts = explode(',', $row['Days']);
    $days = array_values(array_filter(array_map(function($d){
      return ucfirst(strtolower(trim($d)));
    }, $parts)));
  }
  $teacherAvailability[$tid] = [
    'regular' => (bool)$row['Regular'],
    'days' => $days,
  ];
}
$res->close();

$specialClassCatalog = [
  'MAR' => 'MAR',
  'MOOCS' => 'MOOCS',
  'LIBRARY' => 'Library',
  'EXTRA_CURRICULAR' => 'Extra-curricular Activities',
  'SPORTS' => 'Sports',
  'REMEDIAL' => 'Remedial Class',
  'MENTORING' => 'Mentoring'
];

$conn->close();

// Debug: output counts to help troubleshoot
// error_log("DEBUG add_routine.php: classes=".count($classes).", batch=".count($batch).", semesters=".count($availableSemesters).", routines=".count($routines));
?>
<!DOCTYPE html>
<html>
<head>
  <title>Create Routine</title>
  <meta charset="UTF-8">
  <meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate, max-age=0">
  <meta http-equiv="Pragma" content="no-cache">
  <meta http-equiv="Expires" content="0">
  <style>
  body { font-family: Arial, sans-serif; margin:0; padding:12px; min-height:100vh; display:block; }
  h2 { margin-top:0; text-align:center; color:#0b5bdb; }
    label { display:inline-block; margin-right:8px; font-weight:600; }
    select, input[type=text] { padding:4px; width:200px; max-width:100%; font-size:12px; }
    .controls { display:flex; flex-wrap:wrap; gap:10px 12px; align-items:center; justify-content:space-between; margin-bottom:10px; width:100%; }
  .section { border:1px solid #ddd; padding:12px; border-radius:6px; width:100%; margin:0; }
  .routine-layout { display:flex; gap:12px; align-items:flex-start; }
  .routine-grid { flex:1 1 auto; min-width:640px; }
  .routine-side { width:320px; max-width:40%; border:1px solid #ddd; border-radius:6px; padding:10px; background:#fafafa; }
  .routine-side h3 { margin:0 0 6px 0; font-size:14px; }
  .course-summary-list { list-style:none; margin:6px 0 0 0; padding:0; max-height:520px; overflow:auto; }
  .course-summary-item { padding:6px 0; border-bottom:1px dashed #ddd; display:flex; flex-direction:column; gap:2px; }
  .course-summary-name { font-size:12px; font-weight:600; }
  .course-summary-meta { font-size:11px; color:#555; }
  .course-summary-count { font-size:12px; font-weight:600; }
    table { border-collapse: collapse; margin-top:8px; table-layout: fixed; width: 100%; margin:0; }
  th, td { border:1px solid #ddd; padding:4px; text-align:center; font-size:12px; height:64px; }
    th { background:#f7f7f7; }
  .cell-select { width:100%; min-width:auto; font-size:12px; height:100%; box-sizing:border-box; display:block; }
  td.empty-warning-cell { background:#fff3cd; box-shadow:inset 0 0 0 2px #f0ad4e; }
  .cell-select.empty-warning-select { border:2px solid #f0ad4e; background:#fffaf0; }
  .cell-lab-select { font-size:11px; }
  .actions { margin-top:12px; display:flex; gap:10px; justify-content:space-between; width:100%; }
    .note { font-size:12px; color:#555; margin-top:8px; }
    .break-col, .break-cell { background:#fafafa; color:#666; font-weight:600; width:80px; }
    .app-modal-backdrop { position:fixed; inset:0; background:rgba(0,0,0,0.45); display:none; align-items:center; justify-content:center; z-index:9999; }
    .app-modal-backdrop.open { display:flex; }
    .app-modal { background:#fff; border-radius:10px; max-width:520px; width:calc(100% - 24px); box-shadow:0 12px 40px rgba(0,0,0,0.28); overflow:hidden; }
    .app-modal-header { padding:12px 14px; border-bottom:1px solid #e5e5e5; font-weight:700; font-size:14px; }
    .app-modal-body { padding:14px; font-size:13px; line-height:1.45; color:#222; white-space:pre-wrap; }
    .app-modal-input-wrap { margin-top:10px; }
    .app-modal-input { width:100%; box-sizing:border-box; padding:8px 10px; border:1px solid #c7c7c7; border-radius:6px; font-size:13px; }
    .app-modal-actions { padding:10px 14px 14px; display:flex; justify-content:flex-end; gap:8px; }
    .app-modal-btn { border:1px solid #c7c7c7; background:#f7f7f7; border-radius:6px; padding:6px 12px; font-size:12px; cursor:pointer; }
    .app-modal-btn.primary { background:#0d6efd; color:#fff; border-color:#0d6efd; }
  </style>
</head>
<body>
<?php app_topbar('Create Routine'); ?>
<h2>Create Routine</h2>
<div class="note" style="text-align:center;">
  Role: <?php echo htmlspecialchars($roleBadge); ?><?php if ($deptScopeDisplay): ?> &mdash; Department scope: <?php echo htmlspecialchars($deptScopeDisplay); ?><?php endif; ?>
</div>
<?php if ($isBshuDeptMaker): ?>
  <div class="note" style="text-align:center;">BSHU departmental routine maker can prepare first-year routines (Semester 1 and 2) for all departments.</div>
<?php elseif ($isNonBshuDeptMaker): ?>
  <div class="note" style="text-align:center;">Department routine makers cannot prepare first-year routines (Semester 1 and 2). Those are handled centrally by BSHU.</div>
<?php endif; ?>
<div class="section">
<form method="post" action="process_routine.php" onsubmit="return handleRoutineSubmit(event)">
  <div id="hiddenGrid" style="display:none;"></div>
  <input type="hidden" id="redirect_to" name="redirect_to" value="">
  <div class="controls">
    <div>
      <label for="Academic_Year">Academic Year:</label>
  <input type="text" id="Academic_Year" name="Academic_Year" placeholder="2024-25" required oninput="window.onYearChange && window.onYearChange()">
    </div>
    <div>
      <label for="Dept">Department:</label>
      <select id="Dept" name="Dept" required onchange="onDeptChange()">
        <option value="">Select Dept</option>
        <?php foreach($departments as $d): ?>
          <?php $selected = ($deptScope && strtolower(trim($d)) === $deptScope) ? 'selected' : ''; ?>
          <option value="<?php echo htmlspecialchars($d); ?>" <?php echo $selected; ?>><?php echo htmlspecialchars($d); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="Semester">Semester:</label>
      <select id="Semester" name="Semester" required onchange="window.onSemesterChange && window.onSemesterChange()">
        <option value="">Select Semester</option>
        <?php foreach($availableSemesters as $sem): ?>
          <option value="<?php echo $sem; ?>"><?php echo $sem; ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <!-- Group selection removed: routines are per semester without group division -->
  </div>
  <div class="note">Tip: Choose Dept, Semester, and Academic Year to enable the grid. Special classes (MAR, MOOCS, Library, Extra-curricular, Sports, Remedial, Mentoring) occupy 1 period only and can be assigned without a teacher. Each special course code is allowed only once per Department + Semester.</div>
  <div class="note" id="assignmentsInfo" style="margin-top:6px;"></div>
  <ul id="assignmentsList" style="margin:6px 0 10px 18px; text-align:left;"></ul>

  <?php $dayNames = [1=>'Monday', 2=>'Tuesday', 3=>'Wednesday', 4=>'Thursday', 5=>'Friday', 6=>'Saturday']; ?>
  <div class="routine-layout">
    <div class="routine-grid">
  <table>
    <thead>
      <tr>
        <th>Day / Period</th>
        <?php for($p=1; $p<=7; $p++): ?>
          <th>Period <?php echo $p; ?></th>
          <?php if($p===4): ?>
            <th class="break-col">Long Break</th>
          <?php endif; ?>
        <?php endfor; ?>
      </tr>
    </thead>
    <tbody>
      <?php for($d=1; $d<=6; $d++): ?>
        <tr>
          <th><?php echo $dayNames[$d]; ?></th>
          <?php for($p=1; $p<=7; $p++): ?>
            <td>
              <div style="display:flex; flex-direction:column; gap:4px;">
                <select class="cell-select" name="cell[<?php echo $d; ?>][<?php echo $p; ?>]" id="cell_<?php echo $d; ?>_<?php echo $p; ?>" disabled>
                  <option value="">-- Empty --</option>
                </select>
                <select class="cell-select" name="cell_b[<?php echo $d; ?>][<?php echo $p; ?>]" id="cellB_<?php echo $d; ?>_<?php echo $p; ?>" disabled style="display:none;">
                  <option value="">-- Opposite Group --</option>
                </select>
                <select class="cell-select cell-lab-select" name="cell_lab[<?php echo $d; ?>][<?php echo $p; ?>]" id="cellLab_<?php echo $d; ?>_<?php echo $p; ?>" disabled style="display:none;">
                  <option value="">-- Select Lab --</option>
                </select>
                <select class="cell-select cell-lab-select" name="cell_lab_b[<?php echo $d; ?>][<?php echo $p; ?>]" id="cellLabB_<?php echo $d; ?>_<?php echo $p; ?>" disabled style="display:none;">
                  <option value="">-- Select Lab (Pair) --</option>
                </select>
              </div>
            </td>
            <?php if($p===4): ?>
              <td class="break-cell">Break</td>
            <?php endif; ?>
          <?php endfor; ?>
        </tr>
      <?php endfor; ?>
    </tbody>
  </table>

  <div class="actions">
    <button type="button" onclick="clearGrid()">Clear grid</button>
    <button type="button" onclick="refreshRoutinesFromDB()">Refresh DB status</button>
    <button type="submit">Save Routine</button>
  </div>
  <div class="note" id="refreshStatus"></div>
    </div>
    <aside class="routine-side" aria-live="polite">
      <h3>Course Periods</h3>
      <div class="note" id="courseSummaryStatus">Select Academic Year and Semester to see period counts.</div>
      <ul id="courseSummaryList" class="course-summary-list"></ul>
    </aside>
  </div>
</form>
</div>
<div id="appModalBackdrop" class="app-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="appModalTitle" aria-describedby="appModalMessage">
  <div class="app-modal">
    <div id="appModalTitle" class="app-modal-header">Message</div>
    <div id="appModalMessage" class="app-modal-body"></div>
    <div class="app-modal-actions">
      <button type="button" id="appModalCancel" class="app-modal-btn" style="display:none;">Cancel</button>
      <button type="button" id="appModalAlt" class="app-modal-btn" style="display:none;">Alternate</button>
      <button type="button" id="appModalOk" class="app-modal-btn primary">OK</button>
    </div>
  </div>
</div>

<script>
const classes = <?php echo json_encode($classes); ?>;
const batches = <?php echo json_encode($batch); ?>;
const routines = <?php echo json_encode($routines); ?>;
const classLabs = <?php echo json_encode($classLabs); ?>;
const teacherMeta = <?php echo json_encode($teacherAvailability); ?>;
const labAssistantMeta = <?php echo json_encode($labAssistantAvailability); ?>;
const teacherDirectory = <?php echo json_encode($teacherDirectory); ?>;
const labAssistantDirectory = <?php echo json_encode($labAssistantDirectory); ?>;
const SPECIAL_CLASSES = <?php echo json_encode($specialClassCatalog); ?>;
const USER_ROLE = <?php echo json_encode($currentRole); ?>;
const USER_SCOPE_DEPT = <?php echo $deptScope ? json_encode($deptScope) : 'null'; ?>;
const IS_BSHU_DEPT_MAKER = <?php echo $isBshuDeptMaker ? 'true' : 'false'; ?>;
const IS_NON_BSHU_DEPT_MAKER = <?php echo $isNonBshuDeptMaker ? 'true' : 'false'; ?>;
const ROUTINE_SAVE_SUMMARY = <?php echo json_encode($saveSummary); ?>;
const ROUTINE_SAVE_ERRORS = <?php echo json_encode(array_values($saveErrors)); ?>;
const DAY_NAME_BY_INDEX = {1:'Monday',2:'Tuesday',3:'Wednesday',4:'Thursday',5:'Friday',6:'Saturday'};

let appModalResolver = null;
let appModalLastActive = null;

function closeAppModal(result){
  const backdrop = document.getElementById('appModalBackdrop');
  if(backdrop){ backdrop.classList.remove('open'); }
  const okBtn = document.getElementById('appModalOk');
  const cancelBtn = document.getElementById('appModalCancel');
  if(okBtn){ okBtn.onclick = null; }
  if(cancelBtn){ cancelBtn.onclick = null; }
  const resolver = appModalResolver;
  appModalResolver = null;
  if(appModalLastActive && typeof appModalLastActive.focus === 'function'){
    appModalLastActive.focus();
  }
  appModalLastActive = null;
  if(typeof resolver === 'function') resolver(result);
}

function showAppModal(message, options){
  const opts = options || {};
  const title = opts.title || 'Message';
  const isConfirm = !!opts.confirm;
  const okText = opts.okText || 'OK';
  const cancelText = opts.cancelText || 'Cancel';
  return new Promise(resolve => {
    const backdrop = document.getElementById('appModalBackdrop');
    const titleEl = document.getElementById('appModalTitle');
    const msgEl = document.getElementById('appModalMessage');
    const okBtn = document.getElementById('appModalOk');
    const cancelBtn = document.getElementById('appModalCancel');
    const altBtn = document.getElementById('appModalAlt');
    if(!backdrop || !titleEl || !msgEl || !okBtn || !cancelBtn){
      resolve(isConfirm ? false : true);
      return;
    }

    appModalLastActive = document.activeElement;
    appModalResolver = resolve;
    titleEl.textContent = title;
    msgEl.textContent = String(message || '');
    okBtn.textContent = okText;
    cancelBtn.textContent = cancelText;
    cancelBtn.style.display = isConfirm ? '' : 'none';
    if(altBtn){ altBtn.style.display = 'none'; }

    okBtn.onclick = () => closeAppModal(true);
    cancelBtn.onclick = () => closeAppModal(false);

    backdrop.onclick = (ev) => {
      if(ev.target === backdrop){
        closeAppModal(isConfirm ? false : true);
      }
    };

    backdrop.classList.add('open');
    setTimeout(() => {
      if(isConfirm){
        okBtn.focus();
      } else {
        okBtn.focus();
      }
    }, 0);
  });
}

function showModalAlert(message, title){
  return showAppModal(message, { title: title || 'Message', confirm: false, okText: 'OK' });
}

function showModalConfirm(message, title){
  return showAppModal(message, { title: title || 'Confirm', confirm: true, okText: 'Continue', cancelText: 'Cancel' });
}

function showModalPrompt(message, options){
  const opts = options || {};
  const title = opts.title || 'Message';
  const okText = opts.okText || 'OK';
  const cancelText = opts.cancelText || 'Cancel';
  const defaultValue = opts.defaultValue !== undefined ? String(opts.defaultValue) : '';
  const inputType = opts.type || 'text';
  const placeholder = opts.placeholder || '';
  return new Promise(resolve => {
    const backdrop = document.getElementById('appModalBackdrop');
    const titleEl = document.getElementById('appModalTitle');
    const msgEl = document.getElementById('appModalMessage');
    const okBtn = document.getElementById('appModalOk');
    const cancelBtn = document.getElementById('appModalCancel');
    const altBtn = document.getElementById('appModalAlt');
    if(!backdrop || !titleEl || !msgEl || !okBtn || !cancelBtn){
      resolve(null);
      return;
    }

    appModalLastActive = document.activeElement;
    appModalResolver = resolve;
    titleEl.textContent = title;
    msgEl.innerHTML = '';
    if(altBtn){ altBtn.style.display = 'none'; }
    const text = document.createElement('div');
    text.textContent = String(message || '');
    const wrap = document.createElement('div');
    wrap.className = 'app-modal-input-wrap';
    const input = document.createElement('input');
    input.className = 'app-modal-input';
    input.type = inputType;
    input.value = defaultValue;
    input.placeholder = placeholder;
    if(opts.min !== undefined) input.min = String(opts.min);
    if(opts.max !== undefined) input.max = String(opts.max);
    if(opts.step !== undefined) input.step = String(opts.step);
    wrap.appendChild(input);
    msgEl.appendChild(text);
    msgEl.appendChild(wrap);
    okBtn.textContent = okText;
    cancelBtn.textContent = cancelText;
    cancelBtn.style.display = '';

    const finish = (result) => closeAppModal(result);
    okBtn.onclick = () => finish(input.value);
    cancelBtn.onclick = () => finish(null);
    backdrop.onclick = (ev) => {
      if(ev.target === backdrop){
        finish(null);
      }
    };
    input.addEventListener('keydown', (ev) => {
      if(ev.key === 'Enter'){
        ev.preventDefault();
        finish(input.value);
      }
      if(ev.key === 'Escape'){
        ev.preventDefault();
        finish(null);
      }
    });

    backdrop.classList.add('open');
    setTimeout(() => input.focus(), 0);
  });
}

function showModalSelect(message, options){
  const opts = options || {};
  const title = opts.title || 'Select';
  const okText = opts.okText || 'OK';
  const cancelText = opts.cancelText || 'Cancel';
  const defaultValue = opts.defaultValue !== undefined ? String(opts.defaultValue) : '';
  const items = Array.isArray(opts.items) ? opts.items : [];
  const placeholder = opts.placeholder || 'Type to filter';
  return new Promise(resolve => {
    const backdrop = document.getElementById('appModalBackdrop');
    const titleEl = document.getElementById('appModalTitle');
    const msgEl = document.getElementById('appModalMessage');
    const okBtn = document.getElementById('appModalOk');
    const cancelBtn = document.getElementById('appModalCancel');
    const altBtn = document.getElementById('appModalAlt');
    if(!backdrop || !titleEl || !msgEl || !okBtn || !cancelBtn){
      resolve(null);
      return;
    }

    appModalLastActive = document.activeElement;
    appModalResolver = resolve;
    titleEl.textContent = title;
    msgEl.innerHTML = '';
    if(altBtn){ altBtn.style.display = 'none'; }

    const text = document.createElement('div');
    text.textContent = String(message || '');
    const wrap = document.createElement('div');
    wrap.className = 'app-modal-input-wrap';

    const search = document.createElement('input');
    search.className = 'app-modal-input';
    search.type = 'text';
    search.placeholder = placeholder;

    const select = document.createElement('select');
    select.className = 'app-modal-input';
    select.style.height = '120px';

    const buildOptions = (query) => {
      const q = String(query || '').trim().toLowerCase();
      select.innerHTML = '';
      select.add(new Option('-- None --', ''));
      items
        .filter(item => {
          if(!q) return true;
          const id = String(item.id || '').toLowerCase();
          const name = String(item.name || '').toLowerCase();
          return id.includes(q) || name.includes(q);
        })
        .forEach(item => {
          const label = item.name ? `${item.name} [${item.id}]` : String(item.id || '');
          select.add(new Option(label, item.id));
        });
      if(defaultValue){
        select.value = defaultValue;
      }
    };

    search.addEventListener('input', () => buildOptions(search.value));
    buildOptions('');

    wrap.appendChild(search);
    wrap.appendChild(select);
    msgEl.appendChild(text);
    msgEl.appendChild(wrap);

    okBtn.textContent = okText;
    cancelBtn.textContent = cancelText;
    cancelBtn.style.display = '';

    const finish = (result) => closeAppModal(result);
    okBtn.onclick = () => finish(select.value);
    cancelBtn.onclick = () => finish(null);
    backdrop.onclick = (ev) => {
      if(ev.target === backdrop){
        finish(null);
      }
    };
    select.addEventListener('keydown', (ev) => {
      if(ev.key === 'Enter'){
        ev.preventDefault();
        finish(select.value);
      }
      if(ev.key === 'Escape'){
        ev.preventDefault();
        finish(null);
      }
    });

    backdrop.classList.add('open');
    setTimeout(() => search.focus(), 0);
  });
}

let routineDirty = false;
let routineSaving = false;

function markRoutineDirty(){
  if(typeof clearEmptyCellWarnings === 'function'){
    clearEmptyCellWarnings();
  }
  if(typeof resetDbBusyDetailsCache === 'function'){
    resetDbBusyDetailsCache();
  }
  if(!routineSaving){ routineDirty = true; }
  refreshCoursePeriodSummarySoon();
}

function refreshCoursePeriodSummarySoon(){
  updateCoursePeriodSummary();
  setTimeout(updateCoursePeriodSummary, 0);
}

function clearRoutineDirty(){
  routineDirty = false;
}

function closeSaveExitModal(result){
  const backdrop = document.getElementById('appModalBackdrop');
  if(backdrop){ backdrop.classList.remove('open'); }
  const okBtn = document.getElementById('appModalOk');
  const cancelBtn = document.getElementById('appModalCancel');
  const altBtn = document.getElementById('appModalAlt');
  if(okBtn){ okBtn.onclick = null; }
  if(cancelBtn){ cancelBtn.onclick = null; cancelBtn.style.display = 'none'; }
  if(altBtn){ altBtn.onclick = null; altBtn.style.display = 'none'; }
  const resolver = appModalResolver;
  appModalResolver = null;
  if(appModalLastActive && typeof appModalLastActive.focus === 'function'){
    appModalLastActive.focus();
  }
  appModalLastActive = null;
  if(typeof resolver === 'function') resolver(result);
}

function showSaveBeforeExitPrompt(){
  return new Promise(resolve => {
    const backdrop = document.getElementById('appModalBackdrop');
    const titleEl = document.getElementById('appModalTitle');
    const msgEl = document.getElementById('appModalMessage');
    const okBtn = document.getElementById('appModalOk');
    const cancelBtn = document.getElementById('appModalCancel');
    const altBtn = document.getElementById('appModalAlt');
    if(!backdrop || !titleEl || !msgEl || !okBtn || !cancelBtn || !altBtn){
      resolve('exit_no_save');
      return;
    }

    appModalLastActive = document.activeElement;
    appModalResolver = resolve;
    titleEl.textContent = 'Unsaved changes';
    msgEl.textContent = 'You want to save before exit?';

    okBtn.textContent = 'Save & Exit';
    altBtn.textContent = 'Save Without Exit';
    cancelBtn.textContent = 'Exit Without Saving';

    cancelBtn.style.display = '';
    altBtn.style.display = '';

    okBtn.onclick = () => closeSaveExitModal('save_exit');
    altBtn.onclick = () => closeSaveExitModal('save_stay');
    cancelBtn.onclick = () => closeSaveExitModal('exit_no_save');

    backdrop.onclick = (ev) => {
      if(ev.target === backdrop){
        closeSaveExitModal('exit_no_save');
      }
    };

    backdrop.classList.add('open');
    setTimeout(() => { okBtn.focus(); }, 0);
  });
}

function setRedirectTarget(url){
  const input = document.getElementById('redirect_to');
  if(input){ input.value = url || ''; }
}

function normalizeRedirectTarget(url){
  if(!url) return '';
  try{
    const u = new URL(url, window.location.href);
    const path = u.pathname || '';
    const parts = path.split('/').filter(Boolean);
    const last = parts.length ? parts[parts.length - 1] : '';
    return last || '';
  }catch(e){
    return url;
  }
}

async function handleExitRequest(targetUrl){
  if(!routineDirty || routineSaving){
    if(targetUrl){ window.location.href = targetUrl; }
    return;
  }
  const choice = await showSaveBeforeExitPrompt();
  const safeTarget = normalizeRedirectTarget(targetUrl);
  if(choice === 'save_exit'){
    const form = document.querySelector('form');
    setRedirectTarget(safeTarget || '');
    if(form){
      if(typeof form.requestSubmit === 'function'){ form.requestSubmit(); }
      else { await handleRoutineSubmit({ preventDefault(){}, target: form }); }
    }
    return;
  }
  if(choice === 'save_stay'){
    const form = document.querySelector('form');
    setRedirectTarget('add_routine.php');
    if(form){
      if(typeof form.requestSubmit === 'function'){ form.requestSubmit(); }
      else { await handleRoutineSubmit({ preventDefault(){}, target: form }); }
    }
    return;
  }
  if(choice === 'exit_no_save'){
    clearRoutineDirty();
    if(targetUrl){ window.location.href = targetUrl; }
  }
}

function initExitGuard(){
  const form = document.querySelector('form');
  if(form){
    form.addEventListener('submit', () => {
      // Submit state is finalized by handleRoutineSubmit after async modal checks.
    });
  }

  const navLinks = document.querySelectorAll('.app-topbar a');
  navLinks.forEach(link => {
    link.addEventListener('click', (ev) => {
      if(!routineDirty || routineSaving) return;
      ev.preventDefault();
      handleExitRequest(link.getAttribute('href') || link.href);
    });
  });

  if(window.history && typeof window.history.pushState === 'function'){
    window.history.pushState({ routineGuard: true }, document.title, window.location.href);
    window.addEventListener('popstate', () => {
      if(!routineDirty || routineSaving){ return; }
      handleExitRequest(document.referrer || 'dashboard.php');
    });
  }

  window.addEventListener('beforeunload', (ev) => {
    if(routineDirty && !routineSaving){
      ev.preventDefault();
      ev.returnValue = '';
    }
  });
}

console.log(`[INIT] Loaded ${classes.length} classes, ${batches.length} batches, ${routines.length} routines`);
// seed global reference used by refresh logic
window.routines = routines;
// Simple mode to relax client-side disabling so labs remain assignable
const SIMPLE_MODE = true;
let lastRoutinesRefresh = 0;
// Map Class_ID -> class data (including Course_Type)
const classMap = (() => {
  const m = {};
  (classes || []).forEach(c => { m[String(c.Class_ID)] = c; });
  return m;
})();

function normalizeSpecialCode(code){
  return String(code || '').trim().toUpperCase();
}

function isSpecialCourseCode(code){
  const key = normalizeSpecialCode(code);
  return key !== '' && Object.prototype.hasOwnProperty.call(SPECIAL_CLASSES, key);
}

function specialClassId(code){
  return `SPECIAL:${normalizeSpecialCode(code)}`;
}

function getSpecialBlockLengthForClassId(classId){
  const value = String(classId || '');
  const match = value.match(/^SPECIAL:([A-Z0-9_]+)$/i);
  if(!match) return 1;
  return 1;
}

function buildSpecialClassInfo(code){
  const normalized = normalizeSpecialCode(code);
  const label = SPECIAL_CLASSES[normalized] || normalized;
  return {
    Class_ID: specialClassId(normalized),
    Dept: document.getElementById('Dept')?.value || '',
    Semester: document.getElementById('Semester')?.value || '',
    Class_Group: 'ALL',
    Academic_Year: document.getElementById('Academic_Year')?.value || '',
    Course_Code: normalized,
    Primary_Teacher_ID: '',
    Lab_Assistant_ID: '',
    Course_Name: label,
    Course_Type: 'special',
    Elective: 0,
    Elective_Group: null,
    Teacher_Names: 'No teacher assigned',
    Teacher_IDs: ''
  };
}

function ensureSpecialClassInMap(code){
  const id = specialClassId(code);
  if(!classMap[id]){
    classMap[id] = buildSpecialClassInfo(code);
  }
  return classMap[id];
}

Object.keys(SPECIAL_CLASSES).forEach(code => ensureSpecialClassInMap(code));

function normalizeDayLabel(name){
  return (name||'').toString().trim().toLowerCase();
}

function teacherRecordFor(teacherId){
  if(!teacherId) return null;
  const key = String(teacherId).trim();
  if(!key) return null;
  return teacherMeta[key]
      || teacherMeta[key.toUpperCase()]
      || teacherMeta[key.toLowerCase()]
      || null;
}

function isTeacherAllowedOnDay(teacherId, day){
  const meta = teacherRecordFor(teacherId);
  if(!meta) return true; // default allow when data missing
  if(meta.regular) return true;
  const dayName = DAY_NAME_BY_INDEX[day];
  if(!dayName) return true;
  const allowed = Array.isArray(meta.days) ? meta.days : [];
  if(allowed.length === 0) return false; // non-regular with no availability entries
  return allowed.some(d => normalizeDayLabel(d) === normalizeDayLabel(dayName));
}

function violatesTeacherAvailability(day, teacherIds){
  if(!day || !teacherIds) return false;
  const ids = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  return ids.some(id => !isTeacherAllowedOnDay(id, day));
}

function firstUnavailableTeacher(day, teacherIds){
  if(!day || !teacherIds) return '';
  const ids = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  for(const id of ids){
    if(id && !isTeacherAllowedOnDay(id, day)){
      return id;
    }
  }
  return '';
}

function firstUnavailableElectiveGroupTeacher(day, classInfo){
  if(!day || !classInfo) return null;
  const isElective = String(classInfo.Elective || '').trim() === '1'
    || String(classInfo.Elective || '').toLowerCase() === 'true';
  const group = String(classInfo.Elective_Group || '').trim();
  if(!isElective || !group) return null;

  const dept = normalizeStr(classInfo.Dept || '').toLowerCase();
  const sem = String(classInfo.Semester || '').trim();
  const year = normalizeStr(classInfo.Academic_Year || '');
  const cls = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  for(const c of cls){
    if(String(c.Elective || '').trim() !== '1' && String(c.Elective || '').toLowerCase() !== 'true') continue;
    if(String(c.Elective_Group || '').trim() !== group) continue;
    if(normalizeStr(c.Dept || '').toLowerCase() !== dept) continue;
    if(String(c.Semester || '').trim() !== sem) continue;
    const cYear = normalizeStr(c.Academic_Year || '');
    if(year && cYear && cYear !== year) continue;
    const ids = getTeacherIdsForClassId(c.Class_ID);
    for(const tid of ids){
      if(tid && !isTeacherAllowedOnDay(tid, day)){
        return {
          teacherId: String(tid),
          electiveGroup: group,
          courseCode: String(c.Course_Code || '').trim()
        };
      }
    }
  }
  return null;
}

function isTeacherNonRegular(teacherId){
  if(!teacherId) return false;
  const meta = teacherRecordFor(teacherId);
  return !!(meta && meta.regular === false);
}

function hasNonRegularTeacher(teacherIds){
  if(!teacherIds) return false;
  const ids = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  return ids.some(id => isTeacherNonRegular(id));
}

function labAssistantRecordFor(assistantId){
  if(!assistantId) return null;
  const key = String(assistantId).trim();
  if(!key) return null;
  return labAssistantMeta[key]
      || labAssistantMeta[key.toUpperCase()]
      || labAssistantMeta[key.toLowerCase()]
      || null;
}

function isLabAssistantAllowedOnDay(assistantId, day){
  const meta = labAssistantRecordFor(assistantId);
  if(!meta) return true;
  const dayName = DAY_NAME_BY_INDEX[day];
  if(!dayName) return true;
  const allowed = Array.isArray(meta.days) ? meta.days : [];
  if(allowed.length === 0) return false;
  return allowed.some(d => normalizeDayLabel(d) === normalizeDayLabel(dayName));
}

function isProjectClass(cls){
  if(!cls) return false;
  const code = String(cls.Course_Code || '').trim();
  const sem = String(cls.Semester || '').trim();
  const type = String(cls.Course_Type || '').trim().toLowerCase();
  return type === 'custom_special'
    && /^PROJ-/i.test(code)
    && (sem === '7' || sem === '8');
}

// Debug: log electives on page load
(() => {
  const electives = (classes || []).filter(c => String(c.Elective||'').trim() === '1' || String(c.Elective).toLowerCase() === 'true');
  console.log(`[DEBUG] Total electives found: ${electives.length}`);
  electives.slice(0, 3).forEach(e => {
    console.log(`  - ${e.Course_Code}: Elective=${e.Elective}, Group=${e.Elective_Group}`);
  });
})();

function unique(arr){ return [...new Set(arr)]; }

function clearSelect(sel){ while(sel.options.length>1){ sel.remove(1);} }

function getLabPeriodCountForClassId(classId){
  const c = classMap[String(classId)];
  const periods = Number(c && c.Periods);
  if(Number.isFinite(periods) && periods > 0) return Math.min(7, Math.floor(periods));
  return 4;
}

async function promptCustomSpecialPeriods(courseLabel){
  while(true){
    const raw = await showModalPrompt(`How many periods should ${courseLabel} occupy in the routine?`, {
      title: 'Custom Special Duration',
      okText: 'Apply',
      cancelText: 'Cancel',
      defaultValue: '1',
      type: 'number',
      min: 1,
      max: 7,
      step: 1,
      placeholder: 'Enter period count'
    });
    if(raw === null) return null;
    const count = Number(String(raw).trim());
    if(Number.isFinite(count) && count >= 1 && count <= 7){
      return Math.floor(count);
    }
    await showModalAlert('Enter a valid period count between 1 and 7.');
  }
}

async function promptProjectStaffSelection(day, period, sel){
  const cls = classMap[String(sel.value || '')];
  if(!cls || !isProjectClass(cls)) return true;
  const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
  const label = `${String(cls.Course_Code || 'Project')} (${dayName} Period ${period})`;
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const prevTeacher = sel.dataset.projTeacher || '';
  const prevAssistant = sel.dataset.projAssistant || '';
  const blockStartPeriod = Number(sel.dataset.blockStartPeriod || period);
  const currentProjectKey = {
    year,
    dept: String(cls.Dept || '').trim(),
    sem: String(cls.Semester || '').trim(),
    group: String(cls.Class_Group || '').trim(),
    code: String(cls.Course_Code || '').trim(),
    type: String(cls.Course_Type || '').trim(),
    periods: Math.max(1, Number(sel.dataset.blockPeriods || cls.Periods || 1)),
    startPeriod: Number.isFinite(blockStartPeriod) && blockStartPeriod > 0 ? blockStartPeriod : period
  };

  const teacherItems = (teacherDirectory || []).map(t => ({
    id: String(t.Teacher_ID || '').trim(),
    name: String(t.Teacher_Name || '').trim()
  })).filter(t => t.id);
  let teacherId = await showModalSelect(
    `Optional teacher for ${label}.`,
    { title: 'Project Course Staff', okText: 'Save', cancelText: 'Skip', defaultValue: prevTeacher, items: teacherItems }
  );
  teacherId = teacherId === null ? '' : String(teacherId || '').trim();
  if(teacherId){
    if(!teacherRecordFor(teacherId)){
      await showModalAlert(`Teacher ID ${teacherId} not found.`);
      return false;
    }
    if(!isTeacherAllowedOnDay(teacherId, day)){
      await showModalAlert(`Teacher ID ${teacherId} is unavailable on ${dayName}.`);
      return false;
    }
    try{
      await refreshRoutinesFromDB({ applyExisting: false, refreshOptions: false });
      lastRoutinesRefresh = Date.now();
    }catch(e){ /* ignore refresh errors */ }
    const teacherBusyInGrid = findGridTeacherConflictAt(day, period, [teacherId], sel.value);
    const teacherBusyInDb = findDbTeacherConflict(year, day, period, [teacherId], currentProjectKey);
    if(teacherBusyInGrid || teacherBusyInDb){
      const detail = teacherBusyInGrid ? ' in the current grid' : ' in the database';
      await showModalAlert(`Teacher ID ${teacherId} is already assigned at this time${detail}.`);
      return false;
    }
  }

  const assistantItems = (labAssistantDirectory || []).map(a => ({
    id: String(a.Lab_Assistant_ID || '').trim(),
    name: String(a.Lab_Assistant_Name || '').trim()
  })).filter(a => a.id);
  let assistantId = await showModalSelect(
    `Optional lab assistant for ${label}.`,
    { title: 'Project Course Staff', okText: 'Save', cancelText: 'Skip', defaultValue: prevAssistant, items: assistantItems }
  );
  assistantId = assistantId === null ? '' : String(assistantId || '').trim();
  if(assistantId){
    if(!labAssistantRecordFor(assistantId)){
      await showModalAlert(`Lab assistant ${assistantId} not found.`);
      return false;
    }
    if(!isLabAssistantAllowedOnDay(assistantId, day)){
      await showModalAlert(`Lab assistant ${assistantId} is unavailable on ${dayName}.`);
      return false;
    }
    try{
      await refreshRoutinesFromDB({ applyExisting: false, refreshOptions: false });
      lastRoutinesRefresh = Date.now();
    }catch(e){ /* ignore refresh errors */ }
    const assistantBusyInGrid = labAssistantHasConflictAt(day, period, assistantId, sel.value);
    if(assistantBusyInGrid){
      await showModalAlert(`Lab assistant ${assistantId} is already assigned at this time.`);
      return false;
    }
  }

  sel.dataset.projTeacher = teacherId;
  sel.dataset.projAssistant = assistantId;
  return true;
}
function applyProjectStaffToBlock(day, per, span, entry, isOpposite){
  if(!entry || !entry.isProject) return;
  const selName = isOpposite ? 'cellB' : 'cell';
  const anchorSel = document.getElementById(`${selName}_${day}_${per}`);
  const anchorValue = anchorSel ? String(anchorSel.value || '') : '';
  for(let k=0; k<span; k++){
    const targetSel = document.getElementById(`${selName}_${day}_${per+k}`);
    if(!targetSel) continue;
    if(anchorValue && String(targetSel.value || '') !== anchorValue) continue;
    targetSel.dataset.projTeacher = entry.teacher_id || '';
    targetSel.dataset.projAssistant = entry.lab_assistant_id || '';
    targetSel.dataset.blockStartPeriod = String(per);
    targetSel.dataset.blockPeriods = String(span);
  }
}
function resolveProjectStaffForCell(day, period, isOpposite){
  const sel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${period}`);
  if(!sel || !sel.value) return { teacher: '', assistant: '' };
  const info = classMap[String(sel.value)] || null;
  if(!info || !isProjectClass(info)){
    return {
      teacher: String(sel.dataset.projTeacher || '').trim(),
      assistant: String(sel.dataset.projAssistant || '').trim()
    };
  }
  const explicitStart = Number(sel.dataset.blockStartPeriod || 0);
  let anchorPeriod = Number.isFinite(explicitStart) && explicitStart >= 1 ? explicitStart : period;
  if(!(Number.isFinite(explicitStart) && explicitStart >= 1)){
    while(anchorPeriod > 1){
      const leftSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${anchorPeriod-1}`);
      if(!leftSel || leftSel.value !== sel.value) break;
      if(leftSel.dataset.blockStartPeriod && String(leftSel.dataset.blockStartPeriod) !== String(sel.dataset.blockStartPeriod || '')) break;
      anchorPeriod--;
    }
  }
  const anchorSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${anchorPeriod}`);
  return {
    teacher: String((anchorSel && anchorSel.dataset.projTeacher) || sel.dataset.projTeacher || '').trim(),
    assistant: String((anchorSel && anchorSel.dataset.projAssistant) || sel.dataset.projAssistant || '').trim()
  };
}

function clearCustomSpecialBlock(day, period, value, isOpposite){
  const selName = isOpposite ? 'cellB' : 'cell';
  const targetValue = String(value || '').trim();
  if(!targetValue) return;
  const sel = document.getElementById(`${selName}_${day}_${period}`);
  const explicitStart = Number(sel?.dataset?.blockStartPeriod || 0);
  let anchorPeriod = Number.isFinite(explicitStart) && explicitStart >= 1 ? explicitStart : period;
  if(!(Number.isFinite(explicitStart) && explicitStart >= 1)){
    while(anchorPeriod > 1){
      const leftSel = document.getElementById(`${selName}_${day}_${anchorPeriod-1}`);
      if(!leftSel || String(leftSel.value || '') !== targetValue) break;
      anchorPeriod--;
    }
  }
  const startSel = document.getElementById(`${selName}_${day}_${anchorPeriod}`);
  const span = Math.max(1, Number(startSel?.dataset?.blockPeriods || 1));
  for(let k=0; k<span; k++){
    const curSel = document.getElementById(`${selName}_${day}_${anchorPeriod+k}`);
    if(curSel && String(curSel.value || '') === targetValue){
      curSel.value = '';
      curSel.dataset.prev = '';
      curSel.dataset.blockPeriods = '';
      curSel.dataset.blockStartPeriod = '';
      curSel.dataset.projTeacher = '';
      curSel.dataset.projAssistant = '';
    }
    const curLabSel = document.getElementById(`${isOpposite ? 'cellLabB' : 'cellLab'}_${day}_${anchorPeriod+k}`);
    if(curLabSel){
      curLabSel.value = '';
      curLabSel.disabled = false;
    }
  }
}

function labPairKey(codeA, codeB){
  const a = String(codeA || '').trim();
  const b = String(codeB || '').trim();
  if(!a || !b || a === b) return '';
  return [a, b].sort().join('::');
}

function scopeMatches(row){
  if(!row) return false;
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const dept = (document.getElementById('Dept')?.value || '').trim();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  if(year && String(row.Academic_Year || '').trim() !== year) return false;
  if(dept && String(row.Dept || '').trim() !== dept) return false;
  if(sem && String(row.Semester || '').trim() !== sem) return false;
  return true;
}

function classInfoMatchesRoutineRow(info, row){
  if(!info || !row) return false;
  return String(info.Course_Code || '').trim() === String(row.Course_Code || '').trim()
    && normalizeStr(info.Dept).toLowerCase() === normalizeStr(row.Dept).toLowerCase()
    && String(info.Semester || '').trim() === String(row.Semester || '').trim()
    && String((info.Class_Group || '').trim()).toUpperCase() === String((row.Class_Group || '').trim()).toUpperCase()
    && normalizeStr(info.Academic_Year) === normalizeStr(row.Academic_Year);
}

function routineRowsSameClassBlock(a, b){
  if(!a || !b) return false;
  return String(a.Academic_Year || '').trim() === String(b.Academic_Year || '').trim()
    && String(a.Dept || '').trim() === String(b.Dept || '').trim()
    && String(a.Semester || '').trim() === String(b.Semester || '').trim()
    && String(a.Class_Group || '').trim() === String(b.Class_Group || '').trim()
    && String(a.Course_Code || '').trim() === String(b.Course_Code || '').trim()
    && Number(a.Class_Day) === Number(b.Class_Day);
}

function routineLabAnchorPeriod(row){
  if(!row) return Number(row?.Class_Period || 0);
  let anchor = Number(row.Class_Period || 0);
  if(!(anchor >= 1 && anchor <= 7)) return anchor;
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  const match = classList.find(c => classInfoMatchesRoutineRow(c, row));
  if(!match) return anchor;
  const type = String(match.Course_Type || '').toLowerCase();
  if(type !== 'lab' && type !== 'custom_special') return anchor;
  while(anchor > 1){
    const prev = (window.routines || []).find(r => routineRowsSameClassBlock(r, row) && Number(r.Class_Period) === anchor - 1);
    if(!prev) break;
    anchor--;
  }
  return anchor;
}

function routineRowStillSelectedInGrid(row){
  if(!row) return false;
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const dept = (document.getElementById('Dept')?.value || '').trim();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  const sameEditableScope = (!year || String(row.Academic_Year || '').trim() === year)
    && (!dept || normalizeStr(row.Dept).toLowerCase() === normalizeStr(dept).toLowerCase())
    && (!sem || String(row.Semester || '').trim() === sem);
  if(!sameEditableScope) return true;
  const day = Number(row.Class_Day);
  const period = routineLabAnchorPeriod(row);
  if(!(day >= 1 && day <= 6 && period >= 1 && period <= 7)) return false;
  const mainSel = document.getElementById(`cell_${day}_${period}`);
  if(mainSel && mainSel.value && classInfoMatchesRoutineRow(classMap[String(mainSel.value)], row)){
    return true;
  }
  const pairSel = document.getElementById(`cellB_${day}_${period}`);
  if(pairSel && pairSel.value && classInfoMatchesRoutineRow(classMap[String(pairSel.value)], row)){
    return true;
  }
  return false;
}

function routineSlotStillOccupiedInGrid(row){
  if(!row) return false;
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const dept = (document.getElementById('Dept')?.value || '').trim();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  const sameEditableScope = (!year || String(row.Academic_Year || '').trim() === year)
    && (!dept || normalizeStr(row.Dept).toLowerCase() === normalizeStr(dept).toLowerCase())
    && (!sem || String(row.Semester || '').trim() === sem);
  if(!sameEditableScope) return true;
  const day = Number(row.Class_Day);
  const period = Number(row.Class_Period);
  if(!(day >= 1 && day <= 6 && period >= 1 && period <= 7)) return false;
  const mainSel = document.getElementById(`cell_${day}_${period}`);
  if(mainSel && mainSel.value) return true;
  const pairSel = document.getElementById(`cellB_${day}_${period}`);
  if(pairSel && pairSel.value) return true;
  return false;
}

function routineRowExactSlotStillSelectedInGrid(row){
  if(!row) return false;
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const dept = (document.getElementById('Dept')?.value || '').trim();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  const sameEditableScope = (!year || String(row.Academic_Year || '').trim() === year)
    && (!dept || normalizeStr(row.Dept).toLowerCase() === normalizeStr(dept).toLowerCase())
    && (!sem || String(row.Semester || '').trim() === sem);
  if(!sameEditableScope) return true;
  const day = Number(row.Class_Day);
  const period = Number(row.Class_Period);
  if(!(day >= 1 && day <= 6 && period >= 1 && period <= 7)) return false;
  const mainSel = document.getElementById(`cell_${day}_${period}`);
  if(mainSel && mainSel.value && classInfoMatchesRoutineRow(classMap[String(mainSel.value)], row)){
    return true;
  }
  const pairSel = document.getElementById(`cellB_${day}_${period}`);
  if(pairSel && pairSel.value && classInfoMatchesRoutineRow(classMap[String(pairSel.value)], row)){
    return true;
  }
  return false;
}

function labPairAssignmentKey(codeA, groupA, codeB, groupB){
  const firstCode = String(codeA || '').trim();
  const secondCode = String(codeB || '').trim();
  const firstGroup = String(groupA || '').trim().toUpperCase();
  const secondGroup = String(groupB || '').trim().toUpperCase();
  if(!firstCode || !secondCode || firstCode === secondCode) return '';
  if(!((firstGroup === 'A' || firstGroup === 'B') && (secondGroup === 'A' || secondGroup === 'B'))) return '';
  const byGroup = {};
  byGroup[firstGroup] = firstCode;
  byGroup[secondGroup] = secondCode;
  if(!byGroup.A || !byGroup.B) return '';
  return `A:${byGroup.A}::B:${byGroup.B}`;
}

function hasOddLabCourseCountForCurrentSemester(){
  const dept = normalizeStr(document.getElementById('Dept')?.value || '').toLowerCase();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  if(!dept || !sem) return false;
  const labCodes = new Set();
  (classes || []).forEach(c => {
    if(normalizeStr(c.Dept).toLowerCase() !== dept) return;
    if(String(c.Semester || '').trim() !== sem) return;
    if(String(c.Course_Type || '').trim().toLowerCase() !== 'lab') return;
    const code = normalizeStr(c.Course_Code || '').toUpperCase();
    if(code) labCodes.add(code);
  });
  return labCodes.size > 0 && labCodes.size % 2 === 1;
}

function labPairAlreadyUsedElsewhere(codeA, groupA, codeB, groupB, exceptDay, exceptPeriod){
  const useOddPairRule = hasOddLabCourseCountForCurrentSemester();
  const key = useOddPairRule ? labPairKey(codeA, codeB) : labPairAssignmentKey(codeA, groupA, codeB, groupB);
  if(!key) return false;
  const slotPairKey = (mainValue, pairValue) => {
    const mainInfo = classMap[String(mainValue)] || null;
    const pairInfo = classMap[String(pairValue)] || null;
    if(!mainInfo || !pairInfo) return '';
    if(String(mainInfo.Course_Type || '').toLowerCase() !== 'lab') return '';
    if(String(pairInfo.Course_Type || '').toLowerCase() !== 'lab') return '';
    const mainGroup = String((mainInfo.Class_Group || '').trim()).toUpperCase();
    const pairGroup = String((pairInfo.Class_Group || '').trim()).toUpperCase();
    if(!((mainGroup === 'A' || mainGroup === 'B') && (pairGroup === 'A' || pairGroup === 'B'))) return '';
    return useOddPairRule
      ? labPairKey(mainInfo.Course_Code, pairInfo.Course_Code)
      : labPairAssignmentKey(mainInfo.Course_Code, mainGroup, pairInfo.Course_Code, pairGroup);
  };

  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      if(Number(exceptDay) === d && Number(exceptPeriod) === p) continue;
      const mainSel = document.getElementById(`cell_${d}_${p}`);
      const pairSel = document.getElementById(`cellB_${d}_${p}`);
      const mainKey = mainSel && mainSel.value && pairSel && pairSel.value ? slotPairKey(mainSel.value, pairSel.value) : '';
      if(mainKey === key) return true;
    }
  }

  const slotMap = {};
  for(const r of (window.routines || [])){
    if(!scopeMatches(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    const day = Number(r.Class_Day);
    const period = Number(r.Class_Period);
    if(!(day >= 1 && day <= 6 && period >= 1 && period <= 7)) continue;
    const grp = String((r.Class_Group || '').trim()).toUpperCase();
    if(grp !== 'A' && grp !== 'B') continue;
    if(!slotMap[day]) slotMap[day] = {};
    if(!slotMap[day][period]) slotMap[day][period] = {};
    slotMap[day][period][grp] = String(r.Course_Code || '').trim();
  }

  for(const dayKey of Object.keys(slotMap)){
    for(const periodKey of Object.keys(slotMap[dayKey])){
      if(Number(exceptDay) === Number(dayKey) && Number(exceptPeriod) === Number(periodKey)) continue;
      const entry = slotMap[dayKey][periodKey];
      const existingKey = useOddPairRule
        ? labPairKey(entry.A, entry.B)
        : labPairAssignmentKey(entry.A, 'A', entry.B, 'B');
      if(entry.A && entry.B && existingKey === key){
        return true;
      }
    }
  }
  return false;
}

function isAllowedSemesterForRole(semValue){
  const semNum = Number(semValue);
  if(!Number.isFinite(semNum)) return false;
  if(IS_BSHU_DEPT_MAKER) return semNum === 1 || semNum === 2;
  if(IS_NON_BSHU_DEPT_MAKER) return semNum !== 1 && semNum !== 2;
  return true;
}

function isScopeReadyForGrid(){
  const dept = (document.getElementById('Dept')?.value || '').trim();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  return !!(dept && sem && year);
}

function onDeptChange(){
  const dept = document.getElementById('Dept').value;
  resetDbBusyDetailsCache();
  disableGrid(true);
  const semSel = document.getElementById('Semester');
  const addAllowedGenericSemesters = () => {
    for(let s=1; s<=8; s++){
      if(isAllowedSemesterForRole(s)){
        semSel.add(new Option(String(s), String(s)));
      }
    }
  };
  // Clear Semester list initially
  clearSelect(semSel);
  if(!dept){
    // When no department is selected, still respect the maker's semester scope.
    addAllowedGenericSemesters();
    semSel.disabled = false;
    return;
  }
  // Populate semesters using Batch table (case/whitespace-insensitive)
  const deptN = normalizeStr(dept).toLowerCase();
  const semesters = unique((batches||[])
    .filter(b=> normalizeStr(b.Dept).toLowerCase()===deptN)
    .map(b=> b.Semester))
    .filter(s=> isAllowedSemesterForRole(s))
    .sort((a,b)=> Number(a)-Number(b));
  if(semesters.length>0){
    semesters.forEach(s=> semSel.add(new Option(s, s)) );
    semSel.disabled = false;
  } else {
    // Fallback: enable and offer generic options inside the maker's semester scope.
    addAllowedGenericSemesters();
    semSel.disabled = false;
  }
}

function onSemesterChange(){
  const dept = document.getElementById('Dept').value;
  const sem = document.getElementById('Semester').value;
  resetDbBusyDetailsCache();
  if(!sem){
    disableGrid(true, false);
    updateCoursePeriodSummary();
    return;
  }
  if(!isAllowedSemesterForRole(sem)){
    showModalAlert(IS_BSHU_DEPT_MAKER
      ? 'BSHU routine maker can select only Semester 1 or 2.'
      : 'Department routine makers cannot select Semester 1 or 2.');
    document.getElementById('Semester').value = '';
    disableGrid(true);
    return;
  }
  // Enable grid once Dept, Semester, Year are selected
  if(isScopeReadyForGrid()){
    onScopeReady();
  } else {
    disableGrid(true, false);
    updateCoursePeriodSummary();
  }
}

function onScopeReady(){
  const dept = document.getElementById('Dept').value;
  const sem = document.getElementById('Semester').value;
  const grp = 'ALL';
  const year = document.getElementById('Academic_Year').value.trim();
  resetDbBusyDetailsCache();
  if(!isScopeReadyForGrid()){
    disableGrid(true, false);
    updateCoursePeriodSummary();
    return;
  }
  disableGrid(false);
  populateCells(dept, sem, grp, year);
  // Always refresh routines from DB when scope changes so teacher-clash detection is current
  refreshRoutinesFromDB();
  updateCoursePeriodSummary();
}

function onYearChange(){
  // Re-evaluate enabling and repopulate if selections are made
  const dept = document.getElementById('Dept').value;
  const sem = document.getElementById('Semester').value;
  const grp = 'ALL';
  const year = document.getElementById('Academic_Year').value.trim();
  resetDbBusyDetailsCache();
  if(!isScopeReadyForGrid()){
    disableGrid(true, false);
    updateCoursePeriodSummary();
    return;
  }
  onScopeReady();
}

window.onDeptChange = onDeptChange;
window.onSemesterChange = onSemesterChange;
window.onYearChange = onYearChange;

function disableGrid(disabled, clearWhenDisabled){
  const shouldClear = clearWhenDisabled !== false;
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      sel.disabled = disabled;
      if(disabled && shouldClear){ clearSelect(sel); sel.selectedIndex = 0; sel.dataset.prev = ''; }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB){ selB.disabled = disabled; if(disabled && shouldClear){ clearSelect(selB); selB.selectedIndex = 0; selB.dataset.prev = ''; selB.style.display = 'none'; } }
      const labSel = document.getElementById(`cellLab_${d}_${p}`);
      if(labSel){
        labSel.disabled = disabled || labSel.disabled;
        if(disabled && shouldClear){ labSel.value = ''; labSel.dataset.prev = ''; labSel.style.display = 'none'; }
      }
      const labSelB = document.getElementById(`cellLabB_${d}_${p}`);
      if(labSelB){
        labSelB.disabled = disabled || labSelB.disabled;
        if(disabled && shouldClear){ labSelB.value = ''; labSelB.dataset.prev = ''; labSelB.style.display = 'none'; }
      }
    }
  }
}

function normalizeStr(s){ return (s||'').toString().trim(); }

function updateCoursePeriodSummary(){
  const dept = normalizeStr(document.getElementById('Dept')?.value || '');
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  const year = normalizeStr(document.getElementById('Academic_Year')?.value || '');
  const statusEl = document.getElementById('courseSummaryStatus');
  const listEl = document.getElementById('courseSummaryList');
  if(!statusEl || !listEl) return;

  if(!dept || !sem || !year){
    statusEl.textContent = 'Select Academic Year and Semester to see period counts.';
    listEl.innerHTML = '';
    return;
  }

  const scopeClasses = (classes || []).filter(c =>
    normalizeStr(c.Dept).toLowerCase() === dept.toLowerCase()
    && String(c.Semester) === String(sem)
  );

  if(scopeClasses.length === 0){
    statusEl.textContent = 'No courses found for the selected Department and Semester.';
    listEl.innerHTML = '';
    return;
  }

  const summary = {};
  const summaryBySignature = {};
  const courseSignature = (info) => {
    if(!info) return '';
    return [
      normalizeStr(info.Course_Code || '').toUpperCase(),
      normalizeStr(info.Dept || '').toLowerCase(),
      String(info.Semester || '').trim(),
      normalizeStr(info.Class_Group || '').toUpperCase(),
      normalizeStr(info.Academic_Year || '')
    ].join('|');
  };
  const courseSignatureNoYear = (info) => {
    if(!info) return '';
    return [
      normalizeStr(info.Course_Code || '').toUpperCase(),
      normalizeStr(info.Dept || '').toLowerCase(),
      String(info.Semester || '').trim(),
      normalizeStr(info.Class_Group || '').toUpperCase()
    ].join('|');
  };
  scopeClasses.forEach(c => {
    const cid = String(c.Class_ID || '').trim();
    if(!cid) return;
    const periods = Number(c.Periods);
    summary[cid] = {
      id: cid,
      name: String(c.Course_Name || '').trim(),
      code: String(c.Course_Code || '').trim(),
      group: String(c.Class_Group || '').trim().toUpperCase(),
      total: Number.isFinite(periods) && periods > 0 ? Math.floor(periods) : 0,
      allocated: 0
    };
    summaryBySignature[courseSignature(c)] = cid;
    summaryBySignature[courseSignatureNoYear(c)] = summaryBySignature[courseSignatureNoYear(c)] || cid;
  });

  const countCell = (sel) => {
    if(!sel || !sel.value) return;
    const key = String(sel.value);
    let summaryKey = summary[key] ? key : '';
    if(!summaryKey){
      const info = classMap[key] || null;
      if(info){
        summaryKey = summaryBySignature[courseSignature(info)] || summaryBySignature[courseSignatureNoYear(info)] || '';
      }
    }
    if(summaryKey && summary[summaryKey]) summary[summaryKey].allocated += 1;
  };

  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      countCell(document.getElementById(`cell_${d}_${p}`));
      countCell(document.getElementById(`cellB_${d}_${p}`));
    }
  }

  const rows = Object.values(summary).sort((a, b) => {
    const nameA = `${a.name} ${a.code} ${a.group}`.toLowerCase();
    const nameB = `${b.name} ${b.code} ${b.group}`.toLowerCase();
    return nameA.localeCompare(nameB);
  });

  listEl.innerHTML = '';
  rows.forEach(item => {
    const remaining = Math.max(0, item.total - item.allocated);
    const name = item.name || item.code || 'Course';
    const label = item.code ? `${name} (${item.code})` : name;
    const groupLabel = item.group ? `Group ${item.group}` : 'Group ALL';
    const li = document.createElement('li');
    li.className = 'course-summary-item';
    const nameEl = document.createElement('div');
    nameEl.className = 'course-summary-name';
    nameEl.textContent = label;
    const metaEl = document.createElement('div');
    metaEl.className = 'course-summary-meta';
    metaEl.textContent = groupLabel;
    const countEl = document.createElement('div');
    countEl.className = 'course-summary-count';
    countEl.textContent = `Total ${item.total} · Remaining ${remaining}`;
    li.appendChild(nameEl);
    li.appendChild(metaEl);
    li.appendChild(countEl);
    listEl.appendChild(li);
  });
  statusEl.textContent = `${rows.length} course(s) in ${dept.toUpperCase()} Semester ${sem}`;
}

let dbBusyDetailsCache = {};
function resetDbBusyDetailsCache(){ dbBusyDetailsCache = {}; }

function semesterParity(value){
  if(value === undefined || value === null || value === '') return null;
  const num = Number(value);
  if(!Number.isFinite(num)) return null;
  const normalized = Math.abs(Math.round(num));
  return normalized % 2;
}

function formatBusyContext(entry, shortFormat){
  if(!entry) return '';
  const dept = entry.dept || 'Dept';
  const semText = entry.semester ? `Sem ${entry.semester}` : '';
  const groupText = entry.classGroup && entry.classGroup !== 'ALL' ? `Group ${entry.classGroup}` : '';
  const courseText = entry.courseName || entry.courseCode || '';
  if(shortFormat){
    const parts = [dept];
    if(semText) parts.push(semText);
    if(groupText) parts.push(groupText);
    return parts.filter(Boolean).join(' ').trim();
  }
  const stack = [dept];
  if(semText) stack.push(semText);
  if(groupText) stack.push(groupText);
  if(courseText) stack.push(courseText);
  return stack.filter(Boolean).join(' - ');
}

function getDbBusyTeacherDetails(year, day, period){
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const curDept = (document.getElementById('Dept').value||'').trim();
  const curSem = String(document.getElementById('Semester').value||'').trim();
  const curParity = semesterParity(curSem);
  return getDbBusyTeacherDetailsInternal(scopeYear, day, period, curDept, curSem, curParity, false);
}

function getDbBusyTeacherDetailsAnyParity(year, day, period){
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const curDept = (document.getElementById('Dept').value||'').trim();
  const curSem = String(document.getElementById('Semester').value||'').trim();
  const curParity = semesterParity(curSem);
  return getDbBusyTeacherDetailsInternal(scopeYear, day, period, curDept, curSem, curParity, false);
}

function getDbBusyTeacherDetailsInternal(scopeYear, day, period, curDept, curSem, curParity, ignoreParity){
  const curGrp = 'ALL';
  const cacheKey = `${ignoreParity ? 'any' : 'parity'}|${scopeYear}|${curDept}|${curSem}|${day}|${period}`;
  if(dbBusyDetailsCache[cacheKey]){
    return dbBusyDetailsCache[cacheKey];
  }
  const details = {};
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  const findClassFromRoutine = (r) => {
    if(!r) return null;
    const rid = String(r.Class_ID || '').trim();
    if(rid && classMap[rid]) return classMap[rid];
    const rCode = String(r.Course_Code || '').trim();
    const rDept = normalizeStr(r.Dept).toLowerCase();
    const rSem = String(r.Semester || '').trim();
    const rGrp = String((r.Class_Group || '').trim()).toUpperCase();
    const rYear = normalizeStr(r.Academic_Year);
    let match = classList.find(c =>
      String(c.Course_Code || '').trim() === rCode
      && normalizeStr(c.Dept).toLowerCase() === rDept
      && String(c.Semester || '').trim() === rSem
      && String((c.Class_Group || '').trim()).toUpperCase() === rGrp
      && normalizeStr(c.Academic_Year) === rYear
    );
    if(match) return match;
    match = classList.find(c =>
      String(c.Course_Code || '').trim() === rCode
      && normalizeStr(c.Dept).toLowerCase() === rDept
      && String(c.Semester || '').trim() === rSem
      && String((c.Class_Group || '').trim()).toUpperCase() === rGrp
    );
    return match || null;
  };

  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
    if(!routineSlotStillOccupiedInGrid(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
    const match = findClassFromRoutine(r);
    const rowParity = semesterParity(r.Semester);
    if(!ignoreParity && curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    const sameScope = scopeYear && String(r.Academic_Year||'').trim()===scopeYear
      && String(r.Dept||'').trim()===curDept
      && String(r.Semester||'').trim()===curSem
      && String(r.Class_Group||'').trim()===curGrp;
    if(sameScope) continue;
    let teacherIds = [];
    let courseName = '';
    if(match){
      teacherIds = getTeacherIdsForClassId(match.Class_ID);
      courseName = match.Course_Name || '';
    } 
    if(r.Teacher_ID && !teacherIds.includes(String(r.Teacher_ID))){
      teacherIds.push(String(r.Teacher_ID));
    }
    teacherIds.forEach(tid => {
      const key = String(tid||'').trim();
      if(!key) return;
      if(!details[key]) details[key] = [];
      details[key].push({
        dept: String(r.Dept||'').trim(),
        semester: String(r.Semester||'').trim(),
        classGroup: String((r.Class_Group||'').trim()).toUpperCase(),
        courseCode: String(r.Course_Code||'').trim(),
        courseName: courseName || String(r.Course_Code||'').trim(),
      });
    });
  }
  dbBusyDetailsCache[cacheKey] = details;
  return details;
}

function findDbTeacherConflict(year, day, period, teacherIds, currentKey){
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  if(!scopeYear || !teacherIds || teacherIds.length === 0) return null;
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  const findClassFromRoutine = (r) => {
    if(!r) return null;
    const rid = String(r.Class_ID || '').trim();
    if(rid && classMap[rid]) return classMap[rid];
    const rCode = String(r.Course_Code || '').trim();
    const rDept = normalizeStr(r.Dept).toLowerCase();
    const rSem = String(r.Semester || '').trim();
    const rGrp = String((r.Class_Group || '').trim()).toUpperCase();
    const rYear = normalizeStr(r.Academic_Year);
    let match = classList.find(c =>
      String(c.Course_Code || '').trim() === rCode
      && normalizeStr(c.Dept).toLowerCase() === rDept
      && String(c.Semester || '').trim() === rSem
      && String((c.Class_Group || '').trim()).toUpperCase() === rGrp
      && normalizeStr(c.Academic_Year) === rYear
    );
    if(match) return match;
    match = classList.find(c =>
      String(c.Course_Code || '').trim() === rCode
      && normalizeStr(c.Dept).toLowerCase() === rDept
      && String(c.Semester || '').trim() === rSem
      && String((c.Class_Group || '').trim()).toUpperCase() === rGrp
    );
    return match || null;
  };
  const teacherSet = new Set(teacherIds.map(t => String(t)));
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
    if(!routineSlotStillOccupiedInGrid(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim() !== scopeYear) continue;
    if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
    const match = findClassFromRoutine(r);
    const isCustomSpecial = (String(r.Course_Type||'').toLowerCase() === 'custom_special') || (match && String(match.Course_Type||'').toLowerCase() === 'custom_special');
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    if(currentKey){
      const sameScope = String(r.Academic_Year||'').trim() === String(currentKey.year||'').trim()
        && String(r.Dept||'').trim() === String(currentKey.dept||'').trim()
        && String(r.Semester||'').trim() === String(currentKey.sem||'').trim()
        && String(r.Class_Group||'').trim() === String(currentKey.group||'').trim()
        && String(r.Course_Code||'').trim() === String(currentKey.code||'').trim();
      if(sameScope) continue;
    }
    let rTeacherIds = [];
    if(match){
      rTeacherIds = getTeacherIdsForClassId(match.Class_ID);
    } 
    if(r.Teacher_ID && !rTeacherIds.includes(String(r.Teacher_ID))){
      rTeacherIds.push(String(r.Teacher_ID));
    }
    const hit = rTeacherIds.find(t => teacherSet.has(String(t)));
    if(hit){
      if(isAllowedFourPeriodLabBoundaryDbConflict(r, currentKey, day, period)){
        continue;
      }
      const entry = {
        dept: String(r.Dept||'').trim(),
        semester: String(r.Semester||'').trim(),
        classGroup: String((r.Class_Group||'').trim()).toUpperCase(),
        courseCode: String(r.Course_Code||'').trim(),
        courseName: match ? String(match.Course_Name||'').trim() : '',
        isCustomSpecial: isCustomSpecial
      };
      return { teacherId: String(hit), entry };
    }
  }
  return null;
}

function isAllowedFourPeriodLabBoundaryDbConflict(r, currentKey, day, period){
  if(!r || !currentKey) return false;
  if(Number(day) !== Number(r.Class_Day) || Number(period) !== Number(r.Class_Period)) return false;
  const currentType = String(currentKey.type || '').toLowerCase();
  if(currentType !== 'lab' && currentType !== 'custom_special') return false;

  const sameScope = String(r.Academic_Year||'').trim() === String(currentKey.year||'').trim()
    && String(r.Dept||'').trim() === String(currentKey.dept||'').trim()
    && String(r.Semester||'').trim() === String(currentKey.sem||'').trim()
    && String(r.Class_Group||'').trim() === String(currentKey.group||'').trim()
    && String(r.Course_Code||'').trim() === String(currentKey.code||'').trim();
  if(sameScope) return false;

  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  const existingClass = classList.find(c => String(c.Course_Code||'').trim() === String(r.Course_Code||'').trim()
    && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
    && String(c.Semester||'').trim() === String(r.Semester||'').trim()
    && String((c.Class_Group||'').trim()).toUpperCase() === String((r.Class_Group||'').trim()).toUpperCase()
    && normalizeStr(c.Academic_Year) === normalizeStr(r.Academic_Year)
  ) || null;
  if(!existingClass) return false;
  const existingType = String(existingClass.Course_Type||'').toLowerCase();
  const existingSpan = getLabPeriodCountForClassId(existingClass.Class_ID);

  if(Number(period) !== 4 || Number(r.Class_Period) !== 4) return false;
  if(Number(currentKey.periods || 0) !== 4) return false;
  if(existingType !== 'lab' && existingType !== 'custom_special') return false;
  if(existingSpan !== 4) return false;

  const currentStart = Number(currentKey.startPeriod || 0);
  const existingBoundaryPeriods = currentStart === 4
    ? [1, 2, 3]
    : (currentStart === 1 ? [5, 6, 7] : []);
  if(existingBoundaryPeriods.length === 0) return false;

  for(const p of existingBoundaryPeriods){
    const hasTail = (window.routines||[]).some(row => row
      && String(row.Academic_Year||'').trim() === String(r.Academic_Year||'').trim()
      && String(row.Dept||'').trim() === String(r.Dept||'').trim()
      && String(row.Semester||'').trim() === String(r.Semester||'').trim()
      && String(row.Class_Group||'').trim() === String(r.Class_Group||'').trim()
      && String(row.Course_Code||'').trim() === String(r.Course_Code||'').trim()
      && Number(row.Class_Day) === Number(day)
      && Number(row.Class_Period) === p
    );
    if(!hasTail) return false;
  }
  return true;
}

function findAllowedFourPeriodLabBoundaryStaffConflicts(year, day, currentKey, teacherIds, labAssistantId){
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const curSem = String((currentKey && currentKey.sem) || document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  const currentType = String((currentKey && currentKey.type) || '').toLowerCase();
  const boundaryPeriod = currentType === 'custom_special' ? Number(currentKey.checkPeriod || currentKey.startPeriod || 0) : 4;
  const teacherSet = new Set((Array.isArray(teacherIds) ? teacherIds : [teacherIds]).map(t => String(t || '').trim()).filter(Boolean));
  const assistant = String(labAssistantId || '').trim();
  const result = { teachers: new Set(), assistants: new Set(), entries: [] };
  if(!scopeYear || !currentKey || !boundaryPeriod){
    return result;
  }
  if(currentType !== 'custom_special' && (Number(currentKey.periods || 0) !== 4 || ![1, 4].includes(Number(currentKey.startPeriod || 0)))){
    return result;
  }
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  const findClassFromRoutine = (r) => {
    if(!r) return null;
    const rid = String(r.Class_ID || '').trim();
    if(rid && classMap[rid]) return classMap[rid];
    return classList.find(c => String(c.Course_Code||'').trim() === String(r.Course_Code||'').trim()
      && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
      && String(c.Semester||'').trim() === String(r.Semester||'').trim()
      && String((c.Class_Group||'').trim()).toUpperCase() === String((r.Class_Group||'').trim()).toUpperCase()
      && normalizeStr(c.Academic_Year) === normalizeStr(r.Academic_Year)
    ) || null;
  };

  for(const r of (window.routines || [])){
    if(!r) continue;
    if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
    if(!routineSlotStillOccupiedInGrid(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim() !== scopeYear) continue;
    if(Number(r.Class_Day) !== Number(day) || Number(r.Class_Period) !== Number(boundaryPeriod)) continue;
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    if(!isAllowedFourPeriodLabBoundaryDbConflict(r, currentKey, day, boundaryPeriod)) continue;

    const match = findClassFromRoutine(r);
    let rowTeachers = match ? getTeacherIdsForClassId(match.Class_ID).map(t => String(t)) : [];
    if(r.Teacher_ID && !rowTeachers.includes(String(r.Teacher_ID))){
      rowTeachers.push(String(r.Teacher_ID));
    }
    let rowHasHit = false;
    rowTeachers.forEach(tid => {
      if(teacherSet.has(String(tid))){
        result.teachers.add(String(tid));
        rowHasHit = true;
      }
    });

    const rowAssistant = String(r.Lab_Assistant_ID || (match ? match.Lab_Assistant_ID : '') || '').trim();
    if(assistant && rowAssistant && assistant === rowAssistant){
      result.assistants.add(rowAssistant);
      rowHasHit = true;
    }
    if(rowHasHit){
      result.entries.push({
        dept: String(r.Dept||'').trim(),
        semester: String(r.Semester||'').trim(),
        classGroup: String((r.Class_Group||'').trim()).toUpperCase(),
        courseCode: String(r.Course_Code||'').trim(),
        courseName: match ? String(match.Course_Name || match.Course_Code || '').trim() : String(r.Course_Code||'').trim()
      });
    }
  }
  return result;
}

async function confirmAllowedFourPeriodLabBoundaryStaffClash(year, day, currentKey, teacherIds, labAssistantId){
  const allowed = findAllowedFourPeriodLabBoundaryStaffConflicts(year, day, currentKey, teacherIds, labAssistantId);
  const messages = [];
  if(allowed.teachers.size){
    const teachers = Array.from(allowed.teachers);
    messages.push(`${teacherIdsLabel(teachers)} already ${teachers.length === 1 ? 'has' : 'have'} a lab/custom special up to this period.`);
  }
  if(allowed.assistants.size){
    const assistants = Array.from(allowed.assistants);
    messages.push(`${assistants.length === 1 ? 'Lab assistant ID ' + assistants[0] : 'Lab assistant IDs ' + assistants.join(', ')} already ${assistants.length === 1 ? 'has' : 'have'} a lab/custom special up to this period.`);
  }
  if(messages.length === 0) return true;
  const context = allowed.entries.length ? `\n\nExisting class: ${formatBusyContext(allowed.entries[0], false)}` : '';
  return await showModalConfirm(`${messages.join('\n')}${context}\n\nDo you want to continue?`, 'Period 4 Handoff');
}

function findGridTeacherConflictAt(day, period, teacherIds, currentClassId){
  const ids = Array.isArray(teacherIds) ? teacherIds.map(t => String(t)) : [];
  if(ids.length === 0) return false;
  const checkCell = (sel) => {
    if(!sel || !sel.value) return false;
    if(String(sel.value) === String(currentClassId)) return false;
    const tIds = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(sel.value).map(t => String(t)) : [];
    return tIds.some(t => ids.includes(t));
  };
  const mainSel = document.getElementById(`cell_${day}_${period}`);
  const oppSel = document.getElementById(`cellB_${day}_${period}`);
  const projectConflict = (sel, isOpposite) => {
    if(!sel || !sel.value) return false;
    if(currentClassId && String(sel.value) === String(currentClassId)) return false;
    const projectStaff = resolveProjectStaffForCell(day, period, isOpposite);
    return ids.includes(String(projectStaff.teacher || ''));
  };
  return checkCell(mainSel) || checkCell(oppSel) || projectConflict(mainSel, false) || projectConflict(oppSel, true);
}

function describeDbBusyConflict(year, day, period, teacherIds){
  const ids = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  const detailMap = getDbBusyTeacherDetails(year, day, period);
  const impacted = [];
  ids.filter(Boolean).forEach(tid => {
    const entries = detailMap[String(tid)];
    if(entries && entries.length){
      const description = entries.map(entry => formatBusyContext(entry, false)).join('; ');
      impacted.push(`Teacher ${tid} is busy with ${description}`);
    }
  });
  if(impacted.length){
    return `Cannot assign this slot: ${impacted.join(' | ')}`;
  }
  return `Cannot assign this slot: ${teacherIdsLabel(ids)} is already scheduled elsewhere in this time slot.`;
}

function describeDbBusyConflictAnyParity(year, day, period, teacherIds){
  const ids = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  const detailMap = getDbBusyTeacherDetailsAnyParity(year, day, period);
  const impacted = [];
  ids.filter(Boolean).forEach(tid => {
    const entries = detailMap[String(tid)];
    if(entries && entries.length){
      const description = entries.map(entry => formatBusyContext(entry, false)).join('; ');
      impacted.push(`Teacher ${tid} is busy with ${description}`);
    }
  });
  if(impacted.length){
    return `Cannot assign this slot: ${impacted.join(' | ')}`;
  }
  return `Cannot assign this slot: ${teacherIdsLabel(ids)} is already scheduled elsewhere in this time slot.`;
}

function getDbBusyLabelSuffix(year, day, period, teacherIds, fallbackText){
  const ids = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  const detailMap = getDbBusyTeacherDetails(year, day, period);
  for(const tid of ids){
    if(!tid) continue;
    const entries = detailMap[String(tid)];
    if(entries && entries.length){
      return ` (busy in ${formatBusyContext(entries[0], true)})`;
    }
  }
  return fallbackText || ` (${teacherIdsLabel(ids)} busy this period)`;
}

function populateCells(dept, sem, grp, year){
  const d = normalizeStr(dept), g = normalizeStr(grp), y = normalizeStr(year);
  console.log(`[populateCells] Called with dept="${d}", sem="${sem}", grp="${g}", year="${y}"`);
  console.log(`[populateCells] Total classes available: ${classes.length}`);
  // Include ALL and A/B groups so labs for other groups can be assigned in the same slot
  // Case-insensitive Dept match; keep Semester match; ignore year to keep options visible
  let opts = classes.filter(c=> normalizeStr(c.Dept).toLowerCase()===d.toLowerCase() && String(c.Semester)===String(sem));
  console.log(`[populateCells] After filter: ${opts.length} options`);
  if(opts.length === 0){
    // Fallback: if nothing matched (e.g., casing/whitespace), show all classes to avoid empty dropdowns
    opts = classes;
    console.log(`[populateCells] Fallback to all classes: ${opts.length}`);
  }
  // Store current available class options for this filter
  window.currentOptions = opts;
  const info = document.getElementById('assignmentsInfo');
  if(info){ info.textContent = `Available assignments from Class: ${opts.length}`; }
  const list = document.getElementById('assignmentsList');
  if(list){
    list.innerHTML = '';
    if(opts.length === 0){
      const li = document.createElement('li'); li.textContent = 'No assignments available. Use "Add Assignment" to create some.'; list.appendChild(li);
    } else {
      opts.forEach(c=>{
        const li = document.createElement('li');
        li.textContent = `${c.Course_Name} (${c.Course_Code}) [${c.Class_Group}] - ${c.Teacher_IDs}`;
        list.appendChild(li);
      });
    }
  }
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      renderCellOptions(d, p);
      // initialize previous value tracking for change handling
      sel.dataset.prev = sel.value || '';
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB){ selB.dataset.prev = selB.value || ''; }
      renderPairOptions(d, p);
    }
  }

  // Preselect existing routine entries from DB snapshot into the grid
  applyExistingFromDb();

  // Attach change/focus handlers to enforce lab blocks
  attachCellHandlers();
  // After preselect, update option states for each day
  for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
  // Check first-period load after grid is ready
  try{
    const firstPeriodTeachers = new Set();
    for(let d2=1; d2<=6; d2++){
      const selMain = document.getElementById(`cell_${d2}_1`);
      if(selMain && selMain.value){
        getTeacherIdsForClassId(selMain.value).forEach(t => firstPeriodTeachers.add(String(t)));
      }
      const selOpp = document.getElementById(`cellB_${d2}_1`);
      if(selOpp && selOpp.value){
        getTeacherIdsForClassId(selOpp.value).forEach(t => firstPeriodTeachers.add(String(t)));
      }
    }
    const curSem = String(document.getElementById('Semester')?.value || '').trim();
    const curParity = semesterParity(curSem);
    const yearValue = (document.getElementById('Academic_Year')?.value || '').trim();
    if(curParity !== null){
      const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
      for(const r of (window.routines || [])){
        if(!r) continue;
        if(!routineRowStillSelectedInGrid(r)) continue;
        if(Number(r.Class_Period) !== 1) continue;
        if(yearValue && String(r.Academic_Year || '').trim() !== yearValue) continue;
        const rowParity = semesterParity(r.Semester);
        if(rowParity !== null && rowParity !== curParity) continue;
        let teacherIds = [];
        const rid = String(r.Class_ID || '').trim();
        if(rid && classMap[rid]){
          teacherIds = getTeacherIdsForClassId(rid).map(x => String(x));
        } else if(r.Teacher_ID){
          teacherIds = [String(r.Teacher_ID).trim()];
        } else {
          const match = classList.find(c => String(c.Course_Code || '').trim() === String(r.Course_Code || '').trim()
            && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
            && String(c.Semester || '').trim() === String(r.Semester || '').trim()
            && String((c.Class_Group || '').trim()).toUpperCase() === String((r.Class_Group || '').trim()).toUpperCase()
            && (!yearValue || normalizeStr(c.Academic_Year) === normalizeStr(r.Academic_Year))
          ) || classList.find(c => String(c.Course_Code || '').trim() === String(r.Course_Code || '').trim()
            && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
            && String(c.Semester || '').trim() === String(r.Semester || '').trim()
            && String((c.Class_Group || '').trim()).toUpperCase() === String((r.Class_Group || '').trim()).toUpperCase()
          );
          if(match){
            teacherIds = getTeacherIdsForClassId(match.Class_ID).map(x => String(x));
          }
        }
        teacherIds.forEach(t => firstPeriodTeachers.add(String(t)));
      }
    }
    const warn = buildFirstPeriodWarning(Array.from(firstPeriodTeachers));
    if(warn){
      showModalAlert(
        `Alert: One or more teachers have more than 2 first-period allocations across departments for this semester parity.\n\n${warn.details}\n\nThis does not block the assignment.`,
        warn.title
      );
    }
  }catch(e){ /* ignore load warning errors */ }
  // Also refresh pair options for all slots to ensure disabled states are set
  for(let d2=1; d2<=6; d2++){
    for(let p2=1; p2<=7; p2++){
      renderPairOptions(d2, p2);
    }
  }
  updateCoursePeriodSummary();
}

function clearGrid(){
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel){ sel.selectedIndex = 0; }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB){ selB.selectedIndex = 0; }
      const labSel = document.getElementById(`cellLab_${d}_${p}`);
      if(labSel){ labSel.selectedIndex = 0; labSel.style.display = 'none'; }
      const labSelB = document.getElementById(`cellLabB_${d}_${p}`);
      if(labSelB){ labSelB.selectedIndex = 0; labSelB.style.display = 'none'; }
    }
  }
  markRoutineDirty();
  updateCoursePeriodSummary();
}

function clearEmptyCellWarnings(){
  document.querySelectorAll('td.empty-warning-cell').forEach(td => td.classList.remove('empty-warning-cell'));
  document.querySelectorAll('.cell-select.empty-warning-select').forEach(sel => sel.classList.remove('empty-warning-select'));
}

function getEmptyMainRoutineCells(){
  const empty = [];
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && !String(sel.value || '').trim()){
        empty.push({ day: d, period: p, select: sel });
      }
    }
  }
  return empty;
}

function markEmptyRoutineCells(cells){
  clearEmptyCellWarnings();
  (cells || []).forEach(item => {
    if(!item || !item.select) return;
    item.select.classList.add('empty-warning-select');
    const td = item.select.closest('td');
    if(td){ td.classList.add('empty-warning-cell'); }
  });
  if(cells && cells.length && cells[0].select && typeof cells[0].select.focus === 'function'){
    cells[0].select.focus();
  }
}

function getRoutineCourseCompletionRows(){
  const dept = normalizeStr(document.getElementById('Dept')?.value || '').toLowerCase();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  if(!dept || !sem) return [];

  const rows = {};
  const bySignature = {};
  const signature = (info) => [
    normalizeStr(info.Course_Code || '').toUpperCase(),
    normalizeStr(info.Dept || '').toLowerCase(),
    String(info.Semester || '').trim(),
    normalizeStr(info.Class_Group || '').toUpperCase()
  ].join('|');

  const optionPack = window.currentOptions || {};
  let sourceClasses = [];
  if(Array.isArray(optionPack)){
    sourceClasses = optionPack;
  } else {
    sourceClasses = [
      ...(Array.isArray(optionPack.all) ? optionPack.all : []),
      ...(Array.isArray(optionPack.others) ? optionPack.others : [])
    ];
  }
  if(sourceClasses.length === 0){
    sourceClasses = (classes || []).filter(c =>
      normalizeStr(c.Dept).toLowerCase() === dept
      && String(c.Semester || '').trim() === sem
    );
  }

  sourceClasses.forEach(c => {
    const cid = String(c.Class_ID || '').trim();
    const code = normalizeStr(c.Course_Code || '').toUpperCase();
    if(!cid || isSpecialCourseCode(code)) return;
    if(normalizeStr(c.Dept).toLowerCase() !== dept) return;
    if(String(c.Semester || '').trim() !== sem) return;
    const periods = Number(c.Periods);
    const courseType = String(c.Course_Type || '').trim().toLowerCase();
    const totalPeriods = Number.isFinite(periods) && periods > 0 ? Math.floor(periods) : 0;
    rows[cid] = {
      id: cid,
      code,
      name: normalizeStr(c.Course_Name || ''),
      group: normalizeStr(c.Class_Group || '').toUpperCase(),
      type: courseType,
      total: totalPeriods,
      required: totalPeriods,
      allocated: 0
    };
    bySignature[signature(c)] = cid;
  });

  const countSelection = (sel) => {
    if(!sel || !sel.value) return;
    const info = classMap[String(sel.value)];
    if(!info || isSpecialCourseCode(info.Course_Code)) return;
    const direct = rows[String(sel.value)] ? String(sel.value) : '';
    const key = direct || bySignature[signature(info)] || '';
    if(key && rows[key]) rows[key].allocated += 1;
  };

  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      countSelection(document.getElementById(`cell_${d}_${p}`));
      countSelection(document.getElementById(`cellB_${d}_${p}`));
    }
  }

  return Object.values(rows);
}

function allRoutineCoursesPlaced(){
  const rows = getRoutineCourseCompletionRows();
  if(rows.length === 0) return true;
  return rows.every(row => row.required <= 0 || row.allocated >= row.required);
}

function getUnplacedSpecialCourseCodes(){
  return Object.keys(SPECIAL_CLASSES || {}).filter(code => countSpecialCourseAssigned(code) < 1);
}

function isMainRoutineCourseInfo(info){
  if(!info) return false;
  const type = String(info.Course_Type || '').trim().toLowerCase();
  const code = normalizeStr(info.Course_Code || '').toUpperCase();
  return type !== 'special' && !isSpecialCourseCode(code);
}

function isEmptyOrSpecialCell(day, period){
  const sel = document.getElementById(`cell_${day}_${period}`);
  if(!sel || !String(sel.value || '').trim()) return true;
  const info = classMap[String(sel.value)];
  return !isMainRoutineCourseInfo(info);
}

function hasMainCourseAtPeriod(day, period){
  const mainSel = document.getElementById(`cell_${day}_${period}`);
  if(mainSel && mainSel.value && isMainRoutineCourseInfo(classMap[String(mainSel.value)])){
    return true;
  }
  const pairSel = document.getElementById(`cellB_${day}_${period}`);
  if(pairSel && pairSel.value && isMainRoutineCourseInfo(classMap[String(pairSel.value)])){
    return true;
  }
  return false;
}

function getEarlyPeriodGapWarnings(){
  const warnings = [];
  for(let day=1; day<=6; day++){
    let firstMainPeriod = 0;
    for(let period=1; period<=7; period++){
      if(hasMainCourseAtPeriod(day, period)){
        firstMainPeriod = period;
        break;
      }
    }
    if(firstMainPeriod <= 1) continue;

    const earlyPeriods = [];
    for(let period=1; period<firstMainPeriod; period++){
      if(isEmptyOrSpecialCell(day, period)){
        earlyPeriods.push(period);
      }
    }
    if(earlyPeriods.length > 0){
      warnings.push({
        day,
        dayName: DAY_NAME_BY_INDEX[day] || `Day ${day}`,
        periods: earlyPeriods,
        firstMainPeriod
      });
    }
  }
  return warnings;
}

async function confirmEarlyPeriodGapsIfNeeded(){
  const warnings = getEarlyPeriodGapWarnings();
  if(warnings.length === 0) return true;
  const lines = warnings.map(item => {
    const periodText = item.periods.join(', ');
    return `${item.dayName}: first period(s) ${periodText} are empty or assigned to special courses while main courses start from Period ${item.firstMainPeriod}.`;
  });
  return await showModalConfirm(
    `${lines.join('\n')}\n\nDo you want to continue?`,
    'First Periods Empty'
  );
}

async function confirmEmptyCellsIfNeeded(){
  clearEmptyCellWarnings();
  const emptyCells = getEmptyMainRoutineCells();
  if(emptyCells.length === 0) return true;
  const regularCoursesPlaced = allRoutineCoursesPlaced();
  if(!regularCoursesPlaced) return true;

  markEmptyRoutineCells(emptyCells);
  const locations = emptyCells.slice(0, 12).map(item => {
    const dayName = DAY_NAME_BY_INDEX[item.day] || `Day ${item.day}`;
    return `${dayName} Period ${item.period}`;
  });
  const moreText = emptyCells.length > locations.length ? `\n...and ${emptyCells.length - locations.length} more.` : '';
  const unplacedSpecials = getUnplacedSpecialCourseCodes();

  if(unplacedSpecials.length > 0){
    const specialList = unplacedSpecials.slice(0, 8).join(', ');
    const specialMore = unplacedSpecials.length > 8 ? `, and ${unplacedSpecials.length - 8} more` : '';
    await showModalAlert(
      `All regular courses are placed, but some cells are still empty:\n${locations.join('\n')}${moreText}\n\nPlease add special courses like MAR, MOOCS, Library, Sports, or Mentoring before saving.\nRemaining special courses: ${specialList}${specialMore}.`,
      'Empty Cells Left'
    );
    return false;
  }

  return await showModalConfirm(
    `All regular and special courses are placed, but some cells are still empty:\n${locations.join('\n')}${moreText}\n\nDo you want to continue?`,
    'Empty Cells Left'
  );
}

async function handleRoutineSubmit(event){
  if(event && typeof event.preventDefault === 'function'){
    event.preventDefault();
  }
  const form = event && event.target ? event.target : document.querySelector('form');
  if(!form) return false;
  if(!validateRoutine()) return false;
  const continueWithEmptyCells = await confirmEmptyCellsIfNeeded();
  if(!continueWithEmptyCells) return false;
  const continueWithEarlyGaps = await confirmEarlyPeriodGapsIfNeeded();
  if(!continueWithEarlyGaps) return false;
  routineSaving = true;
  clearRoutineDirty();
  form.submit();
  return false;
}

function validateRoutine(){
  const dept = document.getElementById('Dept').value;
  const sem = document.getElementById('Semester').value;
  const year = document.getElementById('Academic_Year').value.trim();
  if(!dept || !sem || !year){ showModalAlert('Please select Department, Semester, and Academic Year.'); return false; }
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value){
        const info = classMap[String(sel.value)];
        const type = info ? String(info.Course_Type || '').toLowerCase() : '';
        if(type === 'lab' || type === 'custom_special'){
          const labSel = document.getElementById(`cellLab_${d}_${p}`);
          const labId = labSel ? String(labSel.value || '').trim() : '';
          if(!labId){
            const code = info ? String(info.Course_Code || '').trim() : sel.value;
            showModalAlert(`Select a lab from the Lab dropdown for ${code} at Day ${d}, Period ${p}.`);
            if(labSel){ labSel.focus(); }
            return false;
          }
        }
      }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const infoB = classMap[String(selB.value)];
        const typeB = infoB ? String(infoB.Course_Type || '').toLowerCase() : '';
        if(typeB === 'lab' || typeB === 'custom_special'){
          const labSelB = document.getElementById(`cellLabB_${d}_${p}`);
          const labIdB = labSelB ? String(labSelB.value || '').trim() : '';
          if(!labIdB){
            const codeB = infoB ? String(infoB.Course_Code || '').trim() : selB.value;
            showModalAlert(`Select a lab from the Lab dropdown for ${codeB} at Day ${d}, Period ${p} (opposite group).`);
            if(labSelB){ labSelB.focus(); }
            return false;
          }
        }
      }
    }
  }
  // Ensure all selects are enabled so their values are submitted
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel){ sel.disabled = false; }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB){ selB.disabled = false; }
      const labSel = document.getElementById(`cellLab_${d}_${p}`);
      if(labSel){ labSel.disabled = false; }
      const labSelB = document.getElementById(`cellLabB_${d}_${p}`);
      if(labSelB){ labSelB.disabled = false; }
    }
  }
  // Serialize non-empty selections into hidden inputs as a fallback
  const form = document.querySelector('form');
  const hidden = document.getElementById('hiddenGrid');
  if(hidden){ hidden.innerHTML = ''; }
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value){
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = `cell[${d}][${p}]`;
        inp.value = sel.value;
        (hidden || form).appendChild(inp);
      }
      if(sel && sel.value){
        const projectStaff = resolveProjectStaffForCell(d, p, false);
        const projTeacher = String(projectStaff.teacher || '').trim();
        const projAssistant = String(projectStaff.assistant || '').trim();
        if(projTeacher){
          const inpProjTeacher = document.createElement('input');
          inpProjTeacher.type = 'hidden';
          inpProjTeacher.name = `cell_proj_teacher[${d}][${p}]`;
          inpProjTeacher.value = projTeacher;
          (hidden || form).appendChild(inpProjTeacher);
        }
        if(projAssistant){
          const inpProjAssistant = document.createElement('input');
          inpProjAssistant.type = 'hidden';
          inpProjAssistant.name = `cell_proj_assistant[${d}][${p}]`;
          inpProjAssistant.value = projAssistant;
          (hidden || form).appendChild(inpProjAssistant);
        }
      }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const inpB = document.createElement('input');
        inpB.type = 'hidden';
        inpB.name = `cell_b[${d}][${p}]`;
        inpB.value = selB.value;
        (hidden || form).appendChild(inpB);
      }
      if(selB && selB.value){
        const projectStaffB = resolveProjectStaffForCell(d, p, true);
        const projTeacherB = String(projectStaffB.teacher || '').trim();
        const projAssistantB = String(projectStaffB.assistant || '').trim();
        if(projTeacherB){
          const inpProjTeacherB = document.createElement('input');
          inpProjTeacherB.type = 'hidden';
          inpProjTeacherB.name = `cell_proj_teacher_b[${d}][${p}]`;
          inpProjTeacherB.value = projTeacherB;
          (hidden || form).appendChild(inpProjTeacherB);
        }
        if(projAssistantB){
          const inpProjAssistantB = document.createElement('input');
          inpProjAssistantB.type = 'hidden';
          inpProjAssistantB.name = `cell_proj_assistant_b[${d}][${p}]`;
          inpProjAssistantB.value = projAssistantB;
          (hidden || form).appendChild(inpProjAssistantB);
        }
      }
      const labSel = document.getElementById(`cellLab_${d}_${p}`);
      if(labSel && labSel.value){
        const inpLab = document.createElement('input');
        inpLab.type = 'hidden';
        inpLab.name = `cell_lab[${d}][${p}]`;
        inpLab.value = labSel.value;
        (hidden || form).appendChild(inpLab);
      }
      const labSelB = document.getElementById(`cellLabB_${d}_${p}`);
      if(labSelB && labSelB.value){
        const inpLabB = document.createElement('input');
        inpLabB.type = 'hidden';
        inpLabB.name = `cell_lab_b[${d}][${p}]`;
        inpLabB.value = labSelB.value;
        (hidden || form).appendChild(inpLabB);
      }
    }
  }
  return true;
}

// --- Lab block handling: labs must take 4 consecutive periods ---
function attachCellHandlers(){
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(!sel) continue;
      sel.onfocus = () => { sel.dataset.prev = sel.value || ''; };
      sel.onchange = () => onCellChange(d, p, sel);
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB){
        selB.onfocus = () => { selB.dataset.prev = selB.value || ''; };
        selB.onchange = () => onPairCellChange(d, p, selB);
      }
      const labSel = document.getElementById(`cellLab_${d}_${p}`);
      if(labSel){
        labSel.onchange = () => onLabSelectChange(d, p, labSel, false);
      }
      const labSelB = document.getElementById(`cellLabB_${d}_${p}`);
      if(labSelB){
        labSelB.onchange = () => onLabSelectChange(d, p, labSelB, true);
      }
    }
  }
}

function onLabSelectChange(day, period, labSel, isOpposite){
  if(!labSel) return;
  propagateLabSelection(day, period, isOpposite);
  for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
  markRoutineDirty();
}

function clearOppositeCellForMain(day, period){
  const pairSel = document.getElementById(`cellB_${day}_${period}`);
  if(pairSel){
    pairSel.value = '';
    pairSel.dataset.prev = '';
    pairSel.dataset.forceShow = '';
    pairSel.dataset.blockStartPeriod = '';
    pairSel.dataset.blockPeriods = '';
    pairSel.dataset.projTeacher = '';
    pairSel.dataset.projAssistant = '';
    pairSel.style.display = 'none';
    clearSelect(pairSel);
    pairSel.add(new Option('-- Opposite Group --', ''));
  }
  const labSelB = document.getElementById(`cellLabB_${day}_${period}`);
  if(labSelB){
    labSelB.value = '';
    labSelB.dataset.prev = '';
    labSelB.disabled = true;
    labSelB.style.display = 'none';
  }
}

async function onCellChange(day, period, sel){
  const prevProjTeacher = sel.dataset.projTeacher || '';
  const prevProjAssistant = sel.dataset.projAssistant || '';
  const prevVal = sel.dataset.prev || '';
  const val = sel.value || '';
  const prevCls = prevVal ? classMap[String(prevVal)] : null;
  const curCls = val ? classMap[String(val)] : null;
  const prevIsLab = prevCls && String(prevCls.Course_Type).toLowerCase()==='lab';
  const currentLabPeriods = curCls && String(curCls.Course_Type||'').toLowerCase()==='lab' ? getLabPeriodCountForClassId(val) : 0;
  let optionTeachers = [];
  if(!val){
    clearOppositeCellForMain(day, period);
  }

  if(val){
    optionTeachers = (typeof getTeacherIdsForClassId==='function') ? getTeacherIdsForClassId(val) : [];
    const blockedTeacher = firstUnavailableTeacher(day, optionTeachers);
    if(blockedTeacher){
      const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
      showModalAlert(`Teacher ${blockedTeacher} is unavailable on ${dayName}. Choose another slot or teacher.`);
      sel.value = prevVal;
      sel.dataset.prev = prevVal;
      return;
    }
    const electiveGroupBlocked = firstUnavailableElectiveGroupTeacher(day, curCls);
    if(electiveGroupBlocked){
      const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
      showModalAlert(`Elective group ${electiveGroupBlocked.electiveGroup} cannot be assigned on ${dayName} because non-regular Teacher ID ${electiveGroupBlocked.teacherId} (${electiveGroupBlocked.courseCode}) is unavailable on that day.`);
      sel.value = prevVal;
      sel.dataset.prev = prevVal;
      return;
    }
    if(optionTeachers.length){
        const yearValue = (document.getElementById('Academic_Year')?.value || '').trim();
        // Ensure we have a fresh DB snapshot to catch recent assignments made by others.
        try{
          const now = Date.now();
          if(!lastRoutinesRefresh || (now - lastRoutinesRefresh) > 5000){
            await refreshRoutinesFromDB({ applyExisting: false, refreshOptions: false });
            lastRoutinesRefresh = Date.now();
          }
        }catch(e){ /* ignore refresh errors; proceed with cached snapshot */ }

        const selectedClass = classMap[String(val)];
        const currentKey = selectedClass ? {
          year: yearValue,
          dept: String(selectedClass.Dept||'').trim(),
          sem: String(selectedClass.Semester||'').trim(),
          group: String(selectedClass.Class_Group||'').trim(),
          code: String(selectedClass.Course_Code||'').trim(),
          type: String(selectedClass.Course_Type||'').trim(),
          periods: String(selectedClass.Course_Type||'').toLowerCase() === 'lab' ? getLabPeriodCountForClassId(val) : 1,
          startPeriod: period
        } : null;
        const conflict = findDbTeacherConflict(yearValue, day, period, optionTeachers, currentKey);
        if(conflict){
          const ctx = formatBusyContext(conflict.entry, false);
          const detailText = ctx ? ` (${ctx})` : '';
          if(conflict.entry.isCustomSpecial){
            showModalAlert(`Teacher ID ${conflict.teacherId} is already assigned to another class at Day ${day}, Period ${period} across the timetable${detailText}.`);
          } else {
            showModalAlert(`Cannot place this course: Teacher ID ${conflict.teacherId} busy at period ${period}${detailText}.`);
          }
          sel.value = prevVal;
          sel.dataset.prev = prevVal || '';
          renderPairOptions(day, period);
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
    }
    if(period === 1 && optionTeachers.length){
      const warn = buildFirstPeriodWarning(optionTeachers, {
        day,
        period,
        classId: val,
        key: {
          year: String((document.getElementById('Academic_Year')?.value || '')).trim(),
          dept: String(curCls?.Dept || '').trim(),
          sem: String(curCls?.Semester || '').trim(),
          group: String(curCls?.Class_Group || '').trim(),
          code: String(curCls?.Course_Code || '').trim()
        }
      });
      if(warn){
        const proceed = await showModalConfirm(`${warn.details}\n\nDo you want to continue?`, warn.title);
        if(!proceed){ lastFirstPeriodWarningKey = ''; sel.value = prevVal; sel.dataset.prev = prevVal; return; }
      }
    }
    const selectedClass = classMap[String(val)];
    const selectedType = selectedClass ? String(selectedClass.Course_Type || '').toLowerCase() : '';
    if(selectedType === 'lab'){
      const laId = getLabAssistantIdForClassId(val);
      if(laId){
        if(!isLabAssistantAllowedOnDay(laId, day)){
          const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
          const courseLabel = selectedClass.Course_Code || selectedClass.Course_Name || 'this course';
          showModalAlert(`Lab assistant ${laId} is not available on ${dayName} for ${courseLabel} (Period ${period}).`);
          sel.value = prevVal;
          sel.dataset.prev = prevVal || '';
          renderPairOptions(day, period);
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
        const keepValue = sel.value;
        sel.value = '';
        const busyAssistants = computeBusyLabAssistantsAt((document.getElementById('Academic_Year')?.value || '').trim(), day, period);
        sel.value = keepValue;
        if(busyAssistants.has(String(laId)) && String(prevVal) !== String(val)){
          const labPeriods = getLabPeriodCountForClassId(val);
          const boundaryKey = {
            year: (document.getElementById('Academic_Year')?.value || '').trim(),
            dept: String(selectedClass.Dept||'').trim(),
            sem: String(selectedClass.Semester||'').trim(),
            group: String(selectedClass.Class_Group||'').trim(),
            code: String(selectedClass.Course_Code||'').trim(),
            type: String(selectedClass.Course_Type||'').trim(),
            periods: labPeriods,
            startPeriod: period
          };
          const allowedBoundary = findAllowedFourPeriodLabBoundaryStaffConflicts(boundaryKey.year, day, boundaryKey, [], laId);
          if(!allowedBoundary.assistants.has(String(laId))){
            showModalAlert(`Lab assistant ${laId} is already assigned another lab or custom special at this day/period.`);
            sel.value = prevVal;
            sel.dataset.prev = prevVal || '';
            renderPairOptions(day, period);
            for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
            return;
          }
        }
      }
    }
  }
  const currentCourseType = curCls ? String(curCls.Course_Type||'').toLowerCase() : '';
  const isLabCourse = curCls && currentCourseType === 'lab';
  const isCustomSpecialCourse = curCls && currentCourseType === 'custom_special';
  const isSpecialCourse = curCls && (currentCourseType === 'special' || isCustomSpecialCourse);
  const treatLabAsTheory = false;

  // Determine if the previous selection (if lab) was the block anchor (first period in its 4-pack)
  const prevSelLeft = period > 1 ? document.getElementById(`cell_${day}_${period-1}`) : null;
  const inPrevLabBlockTail = prevIsLab && prevSelLeft && prevSelLeft.value === prevVal; // inside the block but not first
  const prevWasAnchor = prevIsLab && !inPrevLabBlockTail; // first period of the block

  // If trying to change a non-anchor lab block cell, block it
  if(inPrevLabBlockTail && val !== prevVal){
    showModalAlert('This period is part of a Lab block. Edit the first period of the block to move or remove it.');
    sel.value = prevVal;
    return;
  }

  // If changing/removing the anchor of a lab block, clear its following periods that belong to the same lab
  if(prevWasAnchor && val !== prevVal){
    const prevLabPeriods = prevCls && String(prevCls.Course_Type||'').toLowerCase()==='lab' ? getLabPeriodCountForClassId(prevVal) : 4;
    for(let k=0; k<prevLabPeriods; k++){
      const blockPeriod = period + k;
      const nextSel = document.getElementById(`cell_${day}_${blockPeriod}`);
      if(nextSel && (k === 0 || nextSel.value === prevVal)){
        if(k > 0){ nextSel.value = ''; }
        nextSel.dataset.prev = '';
        nextSel.dataset.forceShow = '';
        nextSel.dataset.blockStartPeriod = '';
        nextSel.dataset.blockPeriods = '';
        nextSel.dataset.projTeacher = '';
        nextSel.dataset.projAssistant = '';
      }
      const nextSelB = document.getElementById(`cellB_${day}_${blockPeriod}`);
      if(nextSelB && nextSelB.value === prevVal){
        nextSelB.value = '';
        nextSelB.dataset.prev = '';
        nextSelB.dataset.forceShow = '';
        nextSelB.dataset.blockStartPeriod = '';
        nextSelB.dataset.blockPeriods = '';
        nextSelB.dataset.projTeacher = '';
        nextSelB.dataset.projAssistant = '';
      }
      if(!val){
        clearOppositeCellForMain(day, blockPeriod);
      }
      const nextLabSel = document.getElementById(`cellLab_${day}_${blockPeriod}`);
      if(nextLabSel){
        nextLabSel.value = '';
        nextLabSel.dataset.prev = '';
        nextLabSel.disabled = false;
      }
      const nextLabSelB = document.getElementById(`cellLabB_${day}_${blockPeriod}`);
      if(nextLabSelB && nextSelB && nextSelB.value === ''){
        nextLabSelB.value = '';
        nextLabSelB.dataset.prev = '';
        nextLabSelB.disabled = false;
      }
    }
    if(!val){
      // Removed the lab entirely
      sel.dataset.prev = '';
      const pairSel = document.getElementById(`cellB_${day}_${period}`);
      const pairVal = pairSel ? String(pairSel.value || '') : '';
      const pairCls = pairVal ? classMap[String(pairVal)] : null;
      const pairIsLab = pairCls && String(pairCls.Course_Type||'').toLowerCase()==='lab';
      const prevPairLeft = period > 1 ? document.getElementById(`cellB_${day}_${period-1}`) : null;
      const pairWasAnchor = pairIsLab && (!prevPairLeft || String(prevPairLeft.value||'') !== String(pairVal));
      if(pairWasAnchor){
        const pairPeriods = getLabPeriodCountForClassId(pairVal);
        for(let k=1; k<pairPeriods; k++){
          const nextPairSel = document.getElementById(`cellB_${day}_${period+k}`);
          if(nextPairSel && String(nextPairSel.value) === String(pairVal)){
            nextPairSel.value = '';
            nextPairSel.dataset.prev = '';
          }
          const nextPairLabSel = document.getElementById(`cellLabB_${day}_${period+k}`);
          if(nextPairLabSel && nextPairLabSel.value){
            nextPairLabSel.value = '';
            nextPairLabSel.dataset.prev = '';
          }
        }
      }
      if(pairSel){
        pairSel.value = '';
        pairSel.dataset.prev = '';
      }
      const labSel = document.getElementById(`cellLab_${day}_${period}`);
      if(labSel){
        labSel.value = '';
        labSel.dataset.prev = '';
      }
      const labSelB = document.getElementById(`cellLabB_${day}_${period}`);
      if(labSelB){
        labSelB.value = '';
        labSelB.dataset.prev = '';
      }
      // Re-render all days so the lab becomes selectable elsewhere immediately
      for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
      renderPairOptions(day, period);
      for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
      markRoutineDirty();
      return;
    }
    // else continue handling the newly selected value below
  }

  // If selecting a lab now, enforce the course's configured lab block length from this position
  if(curCls && isLabCourse && !treatLabAsTheory){
    // UI guard: allow only one lab occurrence per group per week (anchor-only check)
    try {
      const grpLabel = String(curCls.Class_Group||'').trim().toUpperCase();
      const code = String(curCls.Course_Code||'').trim();
      // Anchor iff this is the first period OR the previous cell does NOT contain the same lab class
      const prevCell = period > 1 ? document.getElementById(`cell_${day}_${period-1}`) : null;
      const prevValue = prevCell?.value || '';
      const isAnchor = (period === 1) || (prevValue !== sel.value);
      if(grpLabel && grpLabel !== 'ALL' && isAnchor && code){
        const year = (document.getElementById('Academic_Year')?.value || '').trim();
        const gridRepeat = (() => {
          for(let d=1; d<=6; d++){
            for(let p=1; p<=7; p++){
              if(d===day && p===period) continue;
              const cell = document.getElementById(`cell_${d}_${p}`);
              if(cell && cell.value){
                const info = classMap[String(cell.value)];
                if(info){
                  const isLab = String(info.Course_Type||'').toLowerCase()==='lab';
                  const sameCourse = String(info.Course_Code||'').trim() === code;
                  const sameGroup = String((info.Class_Group||'').trim()).toUpperCase() === grpLabel;
                  if(isLab && sameCourse && sameGroup){ return true; }
                }
              }
              const cellB = document.getElementById(`cellB_${d}_${p}`);
              if(cellB && cellB.value){
                const info = classMap[String(cellB.value)];
                if(info){
                  const isLab = String(info.Course_Type||'').toLowerCase()==='lab';
                  const sameCourse = String(info.Course_Code||'').trim() === code;
                  const sameGroup = String((info.Class_Group||'').trim()).toUpperCase() === grpLabel;
                  if(isLab && sameCourse && sameGroup){ return true; }
                }
              }
            }
          }
          return false;
        })();
        const dbRepeat = (typeof dbLabCourseAlreadyPlaced==='function') ? dbLabCourseAlreadyPlaced(year, code, day, grpLabel, day, period) : false;
        if(gridRepeat || dbRepeat){
          showModalAlert(`Lab course ${code} is already scheduled for Group ${grpLabel} this week.`);
          sel.value = prevVal;
          sel.dataset.prev = prevVal;
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
      }
    } catch(e){ /* ignore UI guard errors */ }
    // Suggest assigning alternative lab for another group at the same periods when applicable
    try {
      const groupLabel = String(curCls.Class_Group || '').trim();
      if(groupLabel && (groupLabel.toUpperCase()==='A' || groupLabel.toUpperCase()==='B')){
        // Find potential alternative lab course for the other group in same Dept/Sem/Year
        const dept = document.getElementById('Dept').value;
        const sem = document.getElementById('Semester').value;
        const year = document.getElementById('Academic_Year').value.trim();
        const otherGroup = groupLabel.toUpperCase()==='A' ? 'B' : 'A';
        const alt = (classes||[]).find(c => String(c.Course_Type).toLowerCase()==='lab'
          && String(c.Dept).trim()===String(dept).trim()
          && String(c.Semester)===String(sem)
          && String(c.Academic_Year).trim()===String(year).trim()
          && String(c.Class_Group).trim().toUpperCase()===otherGroup);
        if(alt){
          // Non-blocking prompt to the user
          showModalAlert(`Note: You assigned a lab for Group ${groupLabel}. Consider assigning an alternative lab for Group ${otherGroup} at the same periods.`);
        }
      }
    } catch(e){ /* ignore suggestion errors */ }
    // Moving an existing lab: clear any previous occurrences of this same Class_ID on this day first
    for(let pp=1; pp<=7; pp++){
      if(pp === period) continue; // don't clear the anchor we're placing now
      const cell = document.getElementById(`cell_${day}_${pp}`);
      if(cell && String(cell.value) === String(val)){
        cell.value = '';
        cell.dataset.prev = '';
      }
    }
    // ensure anchor remains selected
    sel.value = val;

    if(currentLabPeriods <= 0){
      showModalAlert('Lab duration is not configured for this course.');
      sel.value = prevVal; // revert to previous
      sel.dataset.prev = prevVal;
      return;
    }
    const lastStart = 7 - currentLabPeriods + 1;
    if(period > lastStart){
      showModalAlert(`Lab requires ${currentLabPeriods} consecutive periods. Start at Period 1 to ${lastStart}.`);
      sel.value = prevVal; // revert to previous
      sel.dataset.prev = prevVal;
      return;
    }
    if(currentLabPeriods === 4 && period <= 4){
      showModalAlert('Alert: This is a 4-period lab. Please place it carefully within the day.');
    }
    {
      const yearValue = (document.getElementById('Academic_Year')?.value || '').trim();
      const currentKey = {
        year: yearValue,
        dept: String(curCls.Dept||'').trim(),
        sem: String(curCls.Semester||'').trim(),
        group: String(curCls.Class_Group||'').trim(),
        code: String(curCls.Course_Code||'').trim(),
        type: String(curCls.Course_Type||'').trim(),
        periods: currentLabPeriods,
        startPeriod: period
      };
      const labAssistantId = getLabAssistantIdForClassId(val);
      const canContinueBoundary = await confirmAllowedFourPeriodLabBoundaryStaffClash(yearValue, day, currentKey, optionTeachers, labAssistantId);
      if(!canContinueBoundary){
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
        return;
      }
      for(let k=0; k<currentLabPeriods; k++){
        const p = period + k;
        if(p > 7) break;
        if(findGridTeacherConflictAt(day, p, optionTeachers, val)){
          showModalAlert(`Cannot place this lab: ${teacherIdsLabel(optionTeachers)} busy at period ${p}.`);
          sel.value = prevVal;
          sel.dataset.prev = prevVal;
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
        const conflict = findDbTeacherConflict(yearValue, day, p, optionTeachers, currentKey);
        if(conflict){
          const ctx = formatBusyContext(conflict.entry, false);
          const detailText = ctx ? ` (${ctx})` : '';
          showModalAlert(`Cannot place this lab: Teacher ID ${conflict.teacherId} busy at period ${p}${detailText}.`);
          sel.value = prevVal;
          sel.dataset.prev = prevVal;
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
      }
    }
    // check for conflicts in the remaining lab periods
    for(let k=1; k<currentLabPeriods; k++){
      const nextSel = document.getElementById(`cell_${day}_${period+k}`);
      if(!nextSel) { continue; }
      if(nextSel.value && String(nextSel.value) !== String(val)){
        // Auto-clear conflicts instead of blocking
        nextSel.value = '';
        nextSel.dataset.prev = '';
      }
    }
    // fill the next periods with this lab
    for(let k=1; k<currentLabPeriods; k++){
      const nextSel = document.getElementById(`cell_${day}_${period+k}`);
      if(nextSel){ nextSel.value = val; nextSel.dataset.prev = val; }
    }

    // For odd lab counts, pairing is constrained in dropdown, but not auto-selected.
    // User must explicitly pick the enabled paired option in the opposite selector.
  }

  if(curCls && isSpecialCourse){
    if(isCustomSpecialCourse){
      const prevSelLeftSpecial = period > 1 ? document.getElementById(`cell_${day}_${period-1}`) : null;
      const inPrevSpecialTail = prevSelLeftSpecial && prevSelLeftSpecial.value === prevVal;
      const prevWasSpecial = prevCls && String(prevCls.Course_Type||'').toLowerCase()==='custom_special';

      if(prevWasSpecial && val !== prevVal){
        clearCustomSpecialBlock(day, period, prevVal, false);
      }

      const maxPeriods = Math.max(1, Number(curCls.Periods || 0));
      if(!Number.isFinite(maxPeriods) || maxPeriods <= 0){
        showModalAlert('Custom special duration is not configured for this course.');
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        return;
      }
      const year = (document.getElementById('Academic_Year')?.value || '').trim();
      const checkIds = optionTeachers.map(t => String(t));
      const describeClassConflict = (cell) => {
        if(!cell || !cell.value) return '';
        const info = classMap[String(cell.value)];
        if(!info) return '';
        const dept = String(info.Dept || '').trim();
        const sem = String(info.Semester || '').trim();
        const course = String(info.Course_Name || info.Course_Code || '').trim();
        const parts = [];
        if(dept) parts.push(dept);
        if(sem) parts.push(`Sem ${sem}`);
        if(course) parts.push(course);
        return parts.join(' - ');
      };
      const describeDbConflict = (dayNum, perNum) => {
        const detailMap = getDbBusyTeacherDetails(year, dayNum, perNum);
        for(const tid of checkIds){
          const entries = detailMap[String(tid)];
          if(entries && entries.length){
            return formatBusyContext(entries[0], false);
          }
        }
        return '';
      };
      const collectDbConflicts = (dayNum, startPeriod, span, currentKey = null) => {
        const messages = [];
        for(let offset = 0; offset < span; offset++){
          const perNum = startPeriod + offset;
          const conflict = findDbTeacherConflict(year, dayNum, perNum, checkIds, currentKey);
          if(conflict){
            const ctx = formatBusyContext(conflict.entry, false);
            const suffix = ctx ? ` (${ctx})` : '';
            messages.push(`Teacher ID ${conflict.teacherId} is already assigned to another class at Day ${dayNum}, Period ${perNum} across the timetable${suffix}.`);
          }
        }
        return messages;
      };
      const hasTeacherConflict = (cell) => {
        if(!cell || !cell.value) return false;
        if(String(cell.value) === String(val)) return false;
        const tIds = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cell.value).map(t=>String(t)) : [];
        return arraysIntersect(checkIds, tIds);
      };
      // Early clash check (anchor period) before asking for periods
      try {
        const cellMain = document.getElementById(`cell_${day}_${period}`);
        const cellOpp = document.getElementById(`cellB_${day}_${period}`);
        const possibleBoundaryKey = {
          year,
          dept: String(curCls.Dept||'').trim(),
          sem: String(curCls.Semester||'').trim(),
          group: String(curCls.Class_Group||'').trim(),
          code: String(curCls.Course_Code||'').trim(),
          type: String(curCls.Course_Type||'').trim(),
          periods: (period === 4 && maxPeriods >= 4) ? 4 : 1,
          startPeriod: period
        };
        const dbTeacherConflict = findDbTeacherConflict(year, day, period, checkIds, possibleBoundaryKey);
        const dbConflict = !!dbTeacherConflict;
        const gridConflict = hasTeacherConflict(cellMain) || hasTeacherConflict(cellOpp);
        if(gridConflict || dbConflict){
          const infoText = gridConflict
            ? (describeClassConflict(cellMain) || describeClassConflict(cellOpp))
            : formatBusyContext(dbTeacherConflict.entry, false);
          const detailText = infoText ? ` (${infoText})` : '';
          showModalAlert(`Cannot place this custom special: ${teacherIdsLabel(checkIds)} busy at period ${period}${detailText}.`);
          sel.value = prevVal;
          sel.dataset.prev = prevVal;
          return;
        }
        const labAssistantId = getLabAssistantIdForClassId(val);
        if(labAssistantId){
          if(!isLabAssistantAllowedOnDay(labAssistantId, day)){
            const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
            const courseLabel = curCls.Course_Code || curCls.Course_Name || 'this custom special';
            showModalAlert(`Lab assistant ${labAssistantId} is not available on ${dayName} for ${courseLabel} (Period ${period}).`);
            sel.value = prevVal;
            sel.dataset.prev = prevVal;
            return;
          }
          const allowedBoundary = findAllowedFourPeriodLabBoundaryStaffConflicts(year, day, Object.assign({}, possibleBoundaryKey, { checkPeriod: period }), [], labAssistantId);
          if(labAssistantHasConflictAt(day, period, labAssistantId, val) && String(prevVal) !== String(val) && !allowedBoundary.assistants.has(String(labAssistantId))){
            showModalAlert(`Lab assistant ${labAssistantId} is already assigned another lab or custom special at period ${period}.`);
            sel.value = prevVal;
            sel.dataset.prev = prevVal;
            return;
          }
        }
      } catch (err) {
        console.error('Custom special pre-check failed', err);
      }
      const alreadyUsed = countCustomSpecialAssigned(curCls.Course_Code, day, period);
      const remainingPeriods = Math.max(0, maxPeriods - alreadyUsed);
      if(remainingPeriods <= 0){
        showModalAlert(`This custom special has no remaining periods left out of ${maxPeriods}.`);
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        return;
      }
      const specialPeriods = await promptCustomSpecialPeriods(curCls.Course_Name || curCls.Course_Code || 'Custom Special');
      if(specialPeriods === null){
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        return;
      }
      if(specialPeriods > remainingPeriods){
        showModalAlert(`This custom special has only ${remainingPeriods} period(s) remaining out of ${maxPeriods}.`);
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        return;
      }
      const lastPeriod = period + specialPeriods - 1;
      if(lastPeriod > 7){
        showModalAlert(`Custom special requires ${specialPeriods} consecutive periods and must fit within the day.`);
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        return;
      }
      const customBoundaryKey = {
        year,
        dept: String(curCls.Dept||'').trim(),
        sem: String(curCls.Semester||'').trim(),
        group: String(curCls.Class_Group||'').trim(),
        code: String(curCls.Course_Code||'').trim(),
        type: String(curCls.Course_Type||'').trim(),
        periods: specialPeriods,
        startPeriod: period
      };
      for(let k=0; k<specialPeriods; k++){
        const labAssistantId = getLabAssistantIdForClassId(val);
        const checkKey = Object.assign({}, customBoundaryKey, { checkPeriod: period + k });
        const canContinueBoundary = await confirmAllowedFourPeriodLabBoundaryStaffClash(year, day, checkKey, checkIds, labAssistantId);
        if(!canContinueBoundary){
          sel.value = prevVal;
          sel.dataset.prev = prevVal;
          return;
        }
      }
      const dbConflictMessages = collectDbConflicts(day, period, specialPeriods, customBoundaryKey);
      if(dbConflictMessages.length > 0){
        showModalAlert(dbConflictMessages.join('\n'));
        sel.value = prevVal;
        sel.dataset.prev = prevVal;
        return;
      }
      for(let k=0; k<specialPeriods; k++){
        const p = period + k;
        const cellMain = document.getElementById(`cell_${day}_${p}`);
        const cellOpp = document.getElementById(`cellB_${day}_${p}`);
        const gridConflict = hasTeacherConflict(cellMain) || hasTeacherConflict(cellOpp);
        if(gridConflict){
          const infoText = gridConflict
            ? (describeClassConflict(cellMain) || describeClassConflict(cellOpp))
            : '';
          const detailText = infoText ? ` (${infoText})` : '';
          showModalAlert(`Cannot place this custom special: ${teacherIdsLabel(checkIds)} busy at period ${p}${detailText}.`);
          sel.value = prevVal;
          sel.dataset.prev = prevVal;
          return;
        }
        const labAssistantId = getLabAssistantIdForClassId(val);
        if(labAssistantId){
          if(!isLabAssistantAllowedOnDay(labAssistantId, day)){
            const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
            const courseLabel = curCls.Course_Code || curCls.Course_Name || 'this custom special';
            showModalAlert(`Lab assistant ${labAssistantId} is not available on ${dayName} for ${courseLabel} (Period ${p}).`);
            sel.value = prevVal;
            sel.dataset.prev = prevVal;
            return;
          }
          const allowedBoundary = findAllowedFourPeriodLabBoundaryStaffConflicts(year, day, Object.assign({}, customBoundaryKey, { checkPeriod: p }), [], labAssistantId);
          if(labAssistantHasConflictAt(day, p, labAssistantId, val) && String(prevVal) !== String(val) && !allowedBoundary.assistants.has(String(labAssistantId))){
            showModalAlert(`Lab assistant ${labAssistantId} is already assigned another lab or custom special at period ${p}.`);
            sel.value = prevVal;
            sel.dataset.prev = prevVal;
            return;
          }
        }
      }
      for(let k=1; k<specialPeriods; k++){
        const nextSel = document.getElementById(`cell_${day}_${period+k}`);
        if(!nextSel) continue;
        if(nextSel.value && String(nextSel.value) !== String(val)){
          nextSel.value = '';
          nextSel.dataset.prev = '';
        }
      }
      const ensureOptionForCustomSpecial = (targetSel) => {
        if(!targetSel) return;
        for(let i=0; i<targetSel.options.length; i++){
          if(String(targetSel.options[i].value) === String(val)) return;
        }
        const label = `${curCls.Course_Name} (${curCls.Course_Code}) — ${curCls.Teacher_Names || ''}`.trim();
        targetSel.add(new Option(label, val));
      };
      for(let k=1; k<specialPeriods; k++){
        const nextSelB = document.getElementById(`cellB_${day}_${period+k}`);
        if(nextSelB && nextSelB.value){
          nextSelB.value = '';
          nextSelB.dataset.prev = '';
        }
        const nextLabSel = document.getElementById(`cellLab_${day}_${period+k}`);
        if(nextLabSel){
          nextLabSel.value = '';
          nextLabSel.disabled = false;
        }
        const nextLabSelB = document.getElementById(`cellLabB_${day}_${period+k}`);
        if(nextLabSelB){
          nextLabSelB.value = '';
          nextLabSelB.disabled = false;
        }
      }
      for(let k=1; k<specialPeriods; k++){
        const nextSel = document.getElementById(`cell_${day}_${period+k}`);
        if(nextSel){
          ensureOptionForCustomSpecial(nextSel);
          nextSel.value = val;
          nextSel.dataset.prev = val;
        }
      }
      sel.dataset.prev = val;
      sel.dataset.blockPeriods = String(specialPeriods);
      sel.dataset.blockStartPeriod = String(period);
      for(let k=1; k<specialPeriods; k++){
        const nextSel = document.getElementById(`cell_${day}_${period+k}`);
        if(nextSel){
          nextSel.dataset.prev = val;
          nextSel.dataset.blockPeriods = String(specialPeriods);
          nextSel.dataset.blockStartPeriod = String(period);
        }
      }
      for(let k=1; k<specialPeriods; k++){
        const nextSelB = document.getElementById(`cellB_${day}_${period+k}`);
        if(nextSelB){
          nextSelB.value = '';
          nextSelB.dataset.prev = '';
          nextSelB.dataset.blockPeriods = '';
          nextSelB.dataset.blockStartPeriod = '';
          nextSelB.dataset.projTeacher = '';
          nextSelB.dataset.projAssistant = '';
        }
      }
      for(let k=0; k<specialPeriods; k++){
        if(period + k > 7) break;
        syncLabSelectForCell(day, period + k, false);
      }
      propagateLabSelection(day, period, false);
      updateRowOptionStates(day);
      for(let k=1; k<specialPeriods; k++){
        const nextSel = document.getElementById(`cell_${day}_${period+k}`);
        if(nextSel){
          ensureOptionForCustomSpecial(nextSel);
          nextSel.value = val;
          nextSel.dataset.prev = val;
          nextSel.dataset.blockPeriods = String(specialPeriods);
          nextSel.dataset.blockStartPeriod = String(period);
        }
      }
      refreshCoursePeriodSummarySoon();
      if(isProjectClass(curCls)){
        const ok = await promptProjectStaffSelection(day, period, sel);
        if(!ok){
          for(let k=0; k<specialPeriods; k++){
            const p = period + k;
            if(p > 7) break;
            const targetSel = document.getElementById(`cell_${day}_${p}`);
            const targetLabSel = document.getElementById(`cellLab_${day}_${p}`);
            if(targetSel && String(targetSel.value || '') === String(val)){
              if(k === 0){
                targetSel.value = prevVal;
                targetSel.dataset.prev = prevVal;
                targetSel.dataset.projTeacher = prevProjTeacher;
                targetSel.dataset.projAssistant = prevProjAssistant;
                targetSel.dataset.blockPeriods = '';
                targetSel.dataset.blockStartPeriod = '';
              } else {
                targetSel.value = '';
                targetSel.dataset.prev = '';
                targetSel.dataset.blockPeriods = '';
                targetSel.dataset.blockStartPeriod = '';
                targetSel.dataset.projTeacher = '';
                targetSel.dataset.projAssistant = '';
              }
            }
            if(targetLabSel){
              targetLabSel.value = '';
              targetLabSel.disabled = false;
              syncLabSelectForCell(day, p, false);
            }
          }
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          renderPairOptions(day, period);
          refreshCoursePeriodSummarySoon();
          return;
        }
        applyProjectStaffToBlock(day, period, specialPeriods, {
          isProject: true,
          teacher_id: sel.dataset.projTeacher || '',
          lab_assistant_id: sel.dataset.projAssistant || ''
        }, false);
      }
      const anchorLabSel = document.getElementById(`cellLab_${day}_${period}`);
      if(anchorLabSel && !anchorLabSel.value){
        anchorLabSel.focus();
        showModalAlert('Select a lab for this custom special using the Lab dropdown under the period.');
      }
      markRoutineDirty();
      refreshCoursePeriodSummarySoon();
      return;
    }
    // Hardcoded special courses occupy 1 period only per Dept+Semester
    if(!val){
      clearCustomSpecialBlock(day, period, prevVal || val, false);
      sel.dataset.prev = '';
      sel.dataset.blockPeriods = '';
      sel.dataset.blockStartPeriod = '';
      sel.dataset.projTeacher = '';
      sel.dataset.projAssistant = '';
      return;
    }
    // Hardcoded special is simply assigned to this single cell, no adjacent fill needed
  }

  // For non-lab: warn whenever selection creates 2+ consecutive periods
  if(curCls && (!isLabCourse || treatLabAsTheory) && !isCustomSpecialCourse){
    const allowConsecutive = hasNonRegularTeacher(optionTeachers);
    const tid = getTeacherIdForClassId(sel.value) || (optionTeachers.length ? optionTeachers[0] : '');
    if(tid){
      const runLen = computeRunIfSelect(day, period, tid);
      if(runLen >= 2){
        const proceed = await showModalConfirm(`This selection will create ${runLen} consecutive periods for teacher ${tid}. Continue?`);
        if(!proceed){ sel.value = prevVal; sel.dataset.prev = prevVal; return; }
      }
    }
    // Validate teacher constraints for theory courses (including electives) - no same teacher on same day
    try{
      const wouldCollide = (typeof wouldCollideWithTheoryPeriod==='function') ? wouldCollideWithTheoryPeriod(day, period, optionTeachers, sel.value) : false;
      if(wouldCollide){
        showModalAlert(`Cannot place this course: ${teacherIdsLabel(optionTeachers)} already has another theory/elective period on day ${day}.`);
        sel.value = prevVal; sel.dataset.prev = prevVal; return;
      }
    }catch(e){ /* ignore validation errors */ }
  }

  // Update prev tracker
  sel.dataset.prev = sel.value || '';
  // Sync lab selection controls for this cell (and any lab block cells)
  if(curCls && isLabCourse && !treatLabAsTheory){
    const labSpan = getLabPeriodCountForClassId(val);
    for(let k=0; k<labSpan; k++){
      if(period + k > 7) break;
      syncLabSelectForCell(day, period + k, false);
    }
  } else {
    syncLabSelectForCell(day, period, false);
  }
  propagateLabSelection(day, period, false);
  // Re-evaluate option states; labs affect cross-day constraints so refresh all days when a lab is involved
  const prevType = prevCls ? String(prevCls.Course_Type||'').toLowerCase() : '';
  const curType = curCls ? String(curCls.Course_Type||'').toLowerCase() : '';
  // Always refresh all rows so global constraints (like 3-theory limit) apply immediately
  for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
  // Update opposite-group selector for this slot
  renderPairOptions(day, period);
  if(String(val) !== String(prevVal)){
    markRoutineDirty();
  }
  updateCoursePeriodSummary();
}

// Render options for the opposite-group selector at a slot
function renderPairOptions(day, period){
  const selMain = document.getElementById(`cell_${day}_${period}`);
  const selB = document.getElementById(`cellB_${day}_${period}`);
  if(!selMain || !selB) return;
  // Preserve current opposite selection while rerendering
  const prevPairValue = selB.value || '';
  // Track if this is from DB prefill (keep visible even if not a lab selection)
  const isForceShow = selB.dataset && selB.dataset.forceShow === '1';
  const curVal = selMain.value || '';
  const curInfo = curVal ? classMap[String(curVal)] : null;
  const courseType = curInfo ? String(curInfo.Course_Type||'').toLowerCase() : '';
  const isLabMain = courseType === 'lab';
  const isElectiveMain = curInfo && (String(curInfo.Elective||'').trim() === '1' || String(curInfo.Elective).toLowerCase() === 'true');
  const supportsPairSelection = isLabMain || isElectiveMain;
  const grpMain = curInfo ? String((curInfo.Class_Group||'').trim()).toUpperCase() : '';
  const oppositeGroup = grpMain==='A' ? 'B' : (grpMain==='B' ? 'A' : '');
  // Cache main course code and elective group
  const selectedCourseCode = curInfo ? String(curInfo.Course_Code||'').trim() : '';
  const selectedElectiveGroup = curInfo ? String(curInfo.Elective_Group||'').trim() : '';
  // Debug log
  if(curVal){
    console.log(`[renderPairOptions] Course: ${curInfo?.Course_Code}, Type: ${courseType}, Elective: ${curInfo?.Elective}, isElectiveMain: ${isElectiveMain}, Group: ${grpMain}`);
  }
  // Show opposite cell selector if: (1) it's a lab with A/B group, OR (2) it's an elective
  const shouldShowOppositeCellSelector = (isLabMain && (grpMain==='A' || grpMain==='B')) || isElectiveMain;
  if(shouldShowOppositeCellSelector){
    selB.style.display = '';
    clearSelect(selB);
    selB.add(new Option('-- Opposite Group --', ''));
    if(SIMPLE_MODE){
      // Show labs or electives for opposite group (filtered by Dept/Sem where possible)
      const cls = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
      const deptNow = (document.getElementById('Dept')?.value || '').trim();
      const semNow = String(document.getElementById('Semester')?.value || '').trim();
      const yearNowOpp = (document.getElementById('Academic_Year')?.value || '').trim();
      const deptNowL = deptNow.toLowerCase();
      
      let src = [];
      if(isLabMain){
        // For labs: show opposite group labs
        src = cls.filter(c => String((c.Class_Group||'').trim()).toUpperCase()===oppositeGroup
          && String((c.Course_Type||'')).toLowerCase()==='lab'
          && String((c.Dept||'').trim()).toLowerCase()===deptNowL
          && String(c.Semester)===semNow);
        // No fallback to other semesters/departments; keep empty if none match
      } else if(isElectiveMain){
        // For electives: show other electives from the same Elective_Group (both are ALL group)
        if(selectedElectiveGroup){
          // If main elective has an elective group, show electives from same group
          src = cls.filter(c => String((c.Class_Group||'').trim()).toUpperCase()==='ALL'
            && (String(c.Elective||'').trim() === '1' || String(c.Elective).toLowerCase() === 'true')
            && String((c.Elective_Group||'').trim())===selectedElectiveGroup
            && String((c.Dept||'').trim()).toLowerCase()===deptNowL
            && String(c.Semester)===semNow);
          // No fallback to other semesters/departments; keep empty if none match
        } else {
          // If main elective has no group: show all electives from ALL group
          src = cls.filter(c => String((c.Class_Group||'').trim()).toUpperCase()==='ALL'
            && (String(c.Elective||'').trim() === '1' || String(c.Elective).toLowerCase() === 'true')
            && String((c.Dept||'').trim()).toLowerCase()===deptNowL
            && String(c.Semester)===semNow);
          // No fallback to other semesters/departments; keep empty if none match
        }
      }
      src.forEach(c => {
        const grp = String((c.Class_Group||'').trim()).toUpperCase();
        const type = String(c.Course_Type||'').toLowerCase();
        const isElec = String(c.Elective||'').trim() === '1' || String(c.Elective).toLowerCase() === 'true';
        if(isLabMain && type!=='lab') return;
        if(isElectiveMain && !isElec) return;
        // For labs: check opposite group; for electives: all are in ALL group
        if(isLabMain && grp!==oppositeGroup) return;
        if(isElectiveMain && grp!=='ALL') return;
        
        const cid = String(c.Class_ID);
        const courseCode = String(c.Course_Code||'').trim();
        const baseLabel = isLabMain
          ? `LAB: ${c.Course_Name} (${courseCode}) — ${c.Teacher_Names || ''}`.trim()
          : `ELEC: ${c.Course_Name} (${courseCode}) — ${c.Teacher_Names || ''}`.trim();
        const optionTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
        const optionAssistant = String(c.Lab_Assistant_ID || '').trim();
        const busyAssistants = (typeof window.computeBusyLabAssistantsAt==='function') ? window.computeBusyLabAssistantsAt((document.getElementById('Academic_Year')?.value||'').trim(), day, period) : new Set();
        let label = baseLabel;
        // For labs: show opposite group info; for electives: just show the course with same group label
        if(isLabMain){
          label += ` [Group ${grp}] [Pair with ${grpMain}]`;
        } else if(isElectiveMain){
          label += ` [Pair Elective]`;
        }
        
        let disabled = false;
        let busySuffix = '';
        // Labs require period 1-4; electives don't have this restriction
        if(isLabMain && period>4) disabled = true;
        // Availability is enforced on selection so the user gets a modal message.
        if(!disabled && isLabMain && optionAssistant && busyAssistants.has(optionAssistant)){
        }

        if(!disabled && isLabMain && selectedCourseCode && courseCode && labPairAlreadyUsedElsewhere(selectedCourseCode, grpMain, courseCode, grp, day, period)){
          disabled = true;
          label += ' (paired lab already used elsewhere)';
        }
        
        if(!disabled){
          // For theory courses (electives or regular theory in pair), check if teacher has another theory period on same day
          const courseTypeOfOption = String(c.Course_Type||'').toLowerCase();
          if(courseTypeOfOption === 'theory'){
            const wouldCollide = (typeof window.wouldCollideWithTheoryPeriod==='function') ? window.wouldCollideWithTheoryPeriod(day, period, optionTeachers, cid) : false;
            if(wouldCollide){
            }
          } else {
            // For labs: show teacher-busy context but keep selectable; conflict is validated on select.
            const busyTeachers = (typeof window.computeBusyTeachersAt==='function') ? window.computeBusyTeachersAt((document.getElementById('Academic_Year')?.value||'').trim(), day, period) : new Set();
            if(optionTeachers.some(t=> busyTeachers.has(String(t)))){
            }
          }
        }
        
        // Check for duplicates based on course type
        if(!disabled && isLabMain){
          // Labs: check if same lab course already assigned to this group this week
          const alreadyGrid = (typeof window.isLabCourseAlreadyInWeekDifferentSlot==='function')
            ? window.isLabCourseAlreadyInWeekDifferentSlot(courseCode, grp, day, period)
            : false;
          if(alreadyGrid){
            disabled = true;
            label += ' (lab already in week)';
          }
        } else if(!disabled && isElectiveMain){
          if(curInfo && String(curInfo.Elective_Group || '').trim() && Number(curInfo.Periods) !== Number(c.Periods)){
            disabled = true;
            label += ' (period total mismatch)';
          }
        }
        
        // For both labs and electives: must differ from main course
        if(courseCode && selectedCourseCode && courseCode===selectedCourseCode){ 
          disabled = true; 
          label += ' [must differ]'; 
        }
        
        const optLabel = (disabled && busySuffix) ? `${label}${busySuffix}` : label;
        const opt = new Option(optLabel, cid);
        if(disabled) opt.disabled = true;
        selB.add(opt);
      });
      // restore previous selection if still present
      if(prevPairValue){
        selB.value = prevPairValue;
      }
      selB.dataset.prev = selB.value || '';
      return;
    }
    const pack = window.currentOptions || {};
    const year = (document.getElementById('Academic_Year')?.value || '').trim();
    const busyTeachers = (typeof window.computeBusyTeachersAt === 'function') ? window.computeBusyTeachersAt(year, day, period) : new Set();
    const busyAssistants = (typeof window.computeBusyLabAssistantsAt === 'function') ? window.computeBusyLabAssistantsAt(year, day, period) : new Set();
    // Support both shapes of currentOptions: array or {all, others}
    const src = Array.isArray(pack) ? pack : (Array.isArray(pack.others) ? pack.others : []);
    src.forEach(c => {
      const grp = String((c.Class_Group||'').trim()).toUpperCase();
      const type = String(c.Course_Type||'').toLowerCase();
      if(type!=='lab' || grp!==oppositeGroup) return;
      const cid = String(c.Class_ID);
      const textBase = `${c.Course_Name} (${c.Course_Code}) — ${c.Teacher_Names || ''}`.trim();
      let label = `LAB: ${textBase} [Group ${grp}] [Pair with ${grpMain}]`;
      const teacherIds = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
      const optionAssistant = String(c.Lab_Assistant_ID || '').trim();
      let disabled = false;
      let busySuffix = '';
      // Enforce different lab course than the main selector (both at anchor and from prior selection)
      const optCourseCode = String(c.Course_Code||'').trim();
      if(selectedLabCourseCode && optCourseCode === selectedLabCourseCode){
        disabled = true;
        label += ' [must differ from main]';
      }
      if(!disabled && selectedLabCourseCode && optCourseCode && labPairAlreadyUsedElsewhere(selectedLabCourseCode, grpMain, optCourseCode, grp, day, period)){
        disabled = true;
        label += ' (paired lab already used elsewhere)';
      }
      // Also check DB for the main group's lab at this slot to prevent same-course pairing
      const yearNow = (document.getElementById('Academic_Year').value || '').trim();
      const deptNow = (document.getElementById('Dept').value || '').trim();
      const semNow = String(document.getElementById('Semester').value || '').trim();
      if(!disabled && yearNow){
        for(const r of (window.routines||[])){
          if(!r) continue;
          if(!routineRowStillSelectedInGrid(r)) continue;
          if(String(r.Academic_Year||'').trim()!==yearNow) continue;
          if(String(r.Dept||'').trim()!==deptNow) continue;
          if(String(r.Semester||'').trim()!==semNow) continue;
          if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
          const rGroup = String((r.Class_Group||'').trim()).toUpperCase();
          // If this routine's course matches the current option, and it's from ANY group at this slot
          if(String(r.Course_Code||'').trim() === optCourseCode){
            // Prevent pairing the same lab course at the same slot regardless of group
            disabled = true;
            break;
          }
        }
      }
      // Enforce start period and teacher availability across the 4-block
      if(period>4) disabled = true;
      if(!disabled && optionAssistant && busyAssistants.has(optionAssistant)){
      }
      if(teacherIds.some(t=> busyTeachers.has(String(t)))){
      }
      for(let k=1; k<=3 && !disabled; k++){
        const dbBusyNext = (typeof window.computeDbBusyTeachersAt==='function') ? window.computeDbBusyTeachersAt(year, day, period+k) : new Set();
        if(teacherIds.some(t => dbBusyNext.has(String(t)))){
          busySuffix = getDbBusyLabelSuffix(year, day, period+k, teacherIds, ` (${teacherIdsLabel(teacherIds)} busy during lab block)`);
          break;
        }
      }
      // Enforce weekly lab course restriction for the opposite group
      const alreadyPlacedInGrid = (typeof window.isLabCourseAlreadyPlaced==='function') ? window.isLabCourseAlreadyPlaced(c.Course_Code, null, day, grp, day, period) : false;
      const alreadyPlacedInDb = (typeof window.dbLabCourseAlreadyPlaced==='function') ? window.dbLabCourseAlreadyPlaced(year, c.Course_Code, day, grp, day, period) : false;
      if((alreadyPlacedInGrid || alreadyPlacedInDb) && !disabled){
        disabled = true;
        label += ' (lab course already placed)';
      }
      const optLabel = (disabled && busySuffix) ? `${label}${busySuffix}` : label;
      const opt = new Option(optLabel, cid);
      if(disabled) opt.disabled = true;
      selB.add(opt);
    });
    // restore previous selection if still present
    if(prevPairValue){
      selB.value = prevPairValue;
    }
    selB.dataset.prev = selB.value || '';
  } else {
    if(!curVal){
      clearOppositeCellForMain(day, period);
      return;
    }
    // Hide selector unless forced visible by DB prefill
    if(!isForceShow){
      selB.style.display = 'none';
    }
    clearSelect(selB); selB.add(new Option('-- Opposite Group --', ''));
    if(prevPairValue){ selB.value = prevPairValue; }
    selB.dataset.prev = selB.value || '';
  }
}

// Handle changes in the opposite-group selector (B)
async function onPairCellChange(day, period, selB){
  const prevProjTeacher = selB.dataset.projTeacher || '';
  const prevProjAssistant = selB.dataset.projAssistant || '';
  const prevVal = selB.dataset.prev || '';
  let val = selB.value || '';
  if(!val){
    selB.dataset.blockPeriods = '';
    selB.dataset.blockStartPeriod = '';
    selB.dataset.projTeacher = '';
    selB.dataset.projAssistant = '';
  }
  const prevCls = prevVal ? classMap[String(prevVal)] : null;
  const prevIsLab = prevCls && String(prevCls.Course_Type||'').toLowerCase() === 'lab';
  let curCls = val ? classMap[String(val)] : null;
  const courseType = curCls ? String(curCls.Course_Type||'').toLowerCase() : '';
  const isLab = courseType === 'lab';
  const isElec = curCls && (String(curCls.Elective||'').trim() === '1' || String(curCls.Elective).toLowerCase() === 'true');
  const supportsPair = isLab || isElec;
  if(!val && prevIsLab && prevVal){
    let anchorPeriod = period;
    while(anchorPeriod > 1){
      const leftSelB = document.getElementById(`cellB_${day}_${anchorPeriod-1}`);
      if(!leftSelB || String(leftSelB.value || '') !== String(prevVal)) break;
      anchorPeriod--;
    }
    const prevLabPeriods = getLabPeriodCountForClassId(prevVal);
    for(let k=0; k<prevLabPeriods; k++){
      const blockPeriod = anchorPeriod + k;
      const nextSelB = document.getElementById(`cellB_${day}_${blockPeriod}`);
      if(nextSelB && String(nextSelB.value || '') === String(prevVal)){
        nextSelB.value = '';
        nextSelB.dataset.prev = '';
        nextSelB.dataset.forceShow = '';
        nextSelB.dataset.blockStartPeriod = '';
        nextSelB.dataset.blockPeriods = '';
        nextSelB.dataset.projTeacher = '';
        nextSelB.dataset.projAssistant = '';
      }
      const nextLabSelB = document.getElementById(`cellLabB_${day}_${blockPeriod}`);
      if(nextLabSelB){
        nextLabSelB.value = '';
        nextLabSelB.dataset.prev = '';
      }
    }
  }
  if(!supportsPair){
    selB.value = '';
    selB.dataset.prev = '';
    selB.dataset.forceShow = '';
    selB.dataset.blockStartPeriod = '';
    selB.dataset.blockPeriods = '';
    selB.dataset.projTeacher = '';
    selB.dataset.projAssistant = '';
    renderPairOptions(day, period);
    for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
    markRoutineDirty();
    return;
  }

  // For odd lab counts, dropdown constrains valid pair; no forced auto-replacement here.

  let optionTeachers = [];
  if(val){
    optionTeachers = (typeof getTeacherIdsForClassId==='function') ? getTeacherIdsForClassId(val) : [];
    const blockedTeacher = firstUnavailableTeacher(day, optionTeachers);
    if(blockedTeacher){
      const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
      showModalAlert(`Teacher ${blockedTeacher} is unavailable on ${dayName}. This pairing cannot be scheduled.`);
      selB.value = prevVal;
      selB.dataset.prev = prevVal;
      return;
    }
    const electiveGroupBlocked = firstUnavailableElectiveGroupTeacher(day, curCls);
    if(electiveGroupBlocked){
      const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
      showModalAlert(`Elective group ${electiveGroupBlocked.electiveGroup} cannot be assigned on ${dayName} because non-regular Teacher ID ${electiveGroupBlocked.teacherId} (${electiveGroupBlocked.courseCode}) is unavailable on that day.`);
      selB.value = prevVal;
      selB.dataset.prev = prevVal;
      return;
    }
  }
  if(val && optionTeachers.length){
    const yearValue = (document.getElementById('Academic_Year')?.value || '').trim();
    const selectedClass = classMap[String(val)];
    const currentKey = selectedClass ? {
      year: yearValue,
      dept: String(selectedClass.Dept||'').trim(),
      sem: String(selectedClass.Semester||'').trim(),
      group: String(selectedClass.Class_Group||'').trim(),
      code: String(selectedClass.Course_Code||'').trim(),
      type: String(selectedClass.Course_Type||'').trim(),
      periods: String(selectedClass.Course_Type||'').toLowerCase() === 'lab' ? getLabPeriodCountForClassId(val) : 1,
      startPeriod: period
    } : null;
    const conflict = findDbTeacherConflict(yearValue, day, period, optionTeachers, currentKey);
    if(conflict){
      const ctx = formatBusyContext(conflict.entry, false);
      const detailText = ctx ? ` (${ctx})` : '';
      if(conflict.entry.isCustomSpecial){
        showModalAlert(`Teacher ID ${conflict.teacherId} is already assigned to another class at Day ${day}, Period ${period} across the timetable${detailText}.`);
      } else {
        showModalAlert(`Cannot place this course: Teacher ID ${conflict.teacherId} busy at period ${period}${detailText}.`);
      }
      selB.value = prevVal;
      selB.dataset.prev = prevVal || '';
      renderPairOptions(day, period);
      for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
      return;
    }
  }
  if(val && period === 1 && optionTeachers.length){
    const warn = buildFirstPeriodWarning(optionTeachers, {
      day,
      period,
      classId: val,
      key: {
        year: String((document.getElementById('Academic_Year')?.value || '')).trim(),
        dept: String(curCls?.Dept || '').trim(),
        sem: String(curCls?.Semester || '').trim(),
        group: String(curCls?.Class_Group || '').trim(),
        code: String(curCls?.Course_Code || '').trim()
      }
    });
    if(warn){
      const proceed = await showModalConfirm(`${warn.details}\n\nDo you want to continue?`, warn.title);
      if(!proceed){ lastFirstPeriodWarningKey = ''; selB.value = prevVal; selB.dataset.prev = prevVal; return; }
    }
  }
  if(val){
    const selectedClass = classMap[String(val)];
    const selectedType = selectedClass ? String(selectedClass.Course_Type || '').toLowerCase() : '';
    if(selectedType === 'lab'){
      const laId = getLabAssistantIdForClassId(val);
      if(laId){
        if(!isLabAssistantAllowedOnDay(laId, day)){
          const dayName = DAY_NAME_BY_INDEX[day] || `Day ${day}`;
          const courseLabel = selectedClass.Course_Code || selectedClass.Course_Name || 'this course';
          showModalAlert(`Lab assistant ${laId} is not available on ${dayName} for ${courseLabel} (Period ${period}).`);
          selB.value = prevVal;
          selB.dataset.prev = prevVal || '';
          renderPairOptions(day, period);
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
        const keepValue = selB.value;
        selB.value = '';
        const busyAssistants = computeBusyLabAssistantsAt((document.getElementById('Academic_Year')?.value || '').trim(), day, period);
        selB.value = keepValue;
        if(busyAssistants.has(String(laId)) && String(prevVal) !== String(val)){
          const labPeriods = getLabPeriodCountForClassId(val);
          const boundaryKey = {
            year: (document.getElementById('Academic_Year')?.value || '').trim(),
            dept: String(selectedClass.Dept||'').trim(),
            sem: String(selectedClass.Semester||'').trim(),
            group: String(selectedClass.Class_Group||'').trim(),
            code: String(selectedClass.Course_Code||'').trim(),
            type: String(selectedClass.Course_Type||'').trim(),
            periods: labPeriods,
            startPeriod: period
          };
          const allowedBoundary = findAllowedFourPeriodLabBoundaryStaffConflicts(boundaryKey.year, day, boundaryKey, [], laId);
          if(!allowedBoundary.assistants.has(String(laId))){
            showModalAlert(`Lab assistant ${laId} is already assigned another lab or custom special at this day/period.`);
            selB.value = prevVal;
            selB.dataset.prev = prevVal || '';
            renderPairOptions(day, period);
            for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
            return;
          }
        }
      }
    }
  }
  
  // UI guard: only one lab course per group per week for opposite selector (only for actual labs, not electives)
  if(isLab){
    try{
      const grpLabel = String(curCls.Class_Group||'').trim().toUpperCase();
      const code = String(curCls.Course_Code||'').trim();
      const prevCellB = period > 1 ? document.getElementById(`cellB_${day}_${period-1}`) : null;
      const prevValueB = prevCellB?.value || '';
      const isAnchor = (period === 1) || (prevValueB !== selB.value);
      if(grpLabel && grpLabel !== 'ALL' && isAnchor && code){
        const year = (document.getElementById('Academic_Year')?.value || '').trim();
        // Scan grid (both main and opposite) excluding current cell for the same course/group
        let gridRepeat = false;
        for(let d=1; d<=6 && !gridRepeat; d++){
          for(let p=1; p<=7; p++){
            if(d===day && p===period) continue;
            const mainCell = document.getElementById(`cell_${d}_${p}`);
            const oppCell = document.getElementById(`cellB_${d}_${p}`);
            const check = (cell) => {
              if(!cell || !cell.value) return false;
              const info = classMap[String(cell.value)];
              if(!info) return false;
              const isLab2 = String(info.Course_Type||'').toLowerCase()==='lab';
              const sameCourse = String(info.Course_Code||'').trim() === code;
              const sameGroup = String((info.Class_Group||'').trim()).toUpperCase() === grpLabel;
              return isLab2 && sameCourse && sameGroup;
            };
            if(check(mainCell) || check(oppCell)){ gridRepeat = true; break; }
          }
        }
        // Check DB for the same group/course
        const dbRepeat = (() => {
          const y = (year||'').trim();
          if(!y) return false;
          const curDept = (document.getElementById('Dept')?.value||'').trim();
          const curSem = String(document.getElementById('Semester')?.value||'').trim();
          if(!curDept || !curSem) return false;
          for(const r of (window.routines||[])){
            if(!r) continue;
            if(!routineRowStillSelectedInGrid(r)) continue;
            if(String(r.Academic_Year||'').trim()!==y) continue;
            if(String(r.Dept||'').trim().toLowerCase()!==curDept.toLowerCase()) continue;
            if(String(r.Semester||'').trim()!==curSem) continue;
            const rGroup = String((r.Class_Group||'').trim()).toUpperCase();
            if(rGroup !== grpLabel) continue;
            const rCode = String(r.Course_Code||'').trim();
            if(rCode === code) return true;
          }
          return false;
        })();
        if(gridRepeat || dbRepeat){
          showModalAlert(`Lab course ${code} is already scheduled for Group ${grpLabel} this week.`);
          selB.value = prevVal;
          selB.dataset.prev = prevVal;
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
      }
    }catch(e){ /* ignore guard errors */ }
  }
  // Weekly per-group same-course restriction for opposite group—revert silently if violated
  try{
    const year = (document.getElementById('Academic_Year')?.value || '').trim();
    const grpTag = String((curCls.Class_Group||'')).trim().toUpperCase();
    const courseCode = String(curCls.Course_Code||'').trim();
    const currentCellId = String(val); // Exclude the current cell being modified
    const gridRepeat = (typeof isLabCourseAlreadyPlaced==='function') ? isLabCourseAlreadyPlaced(courseCode, currentCellId, day, grpTag, day, period) : false;
    const dbRepeat = (typeof dbLabCourseAlreadyPlaced==='function') ? dbLabCourseAlreadyPlaced(year, courseCode, day, grpTag, day, period) : false;
    if(gridRepeat || dbRepeat){
      selB.value = prevVal;
      selB.dataset.prev = prevVal;
      for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
      return;
    }
  }catch(e){ /* ignore check errors */ }
  // Validate teacher constraints for theory courses (including electives)
  if(courseType === 'theory'){
    try{
      const optionTeachers = (typeof getTeacherIdsForClassId==='function') ? getTeacherIdsForClassId(val) : [];
      const wouldCollide = (typeof wouldCollideWithTheoryPeriod==='function') ? wouldCollideWithTheoryPeriod(day, period, optionTeachers, val) : false;
      if(wouldCollide){
        showModalAlert(`Cannot place this course: ${teacherIdsLabel(optionTeachers)} already has another theory/elective period on day ${day}.`);
        selB.value = prevVal; selB.dataset.prev = prevVal; return;
      }
    }catch(e){ /* ignore validation errors */ }
  }
  if(isElec && val){
    const mainSel = document.getElementById(`cell_${day}_${period}`);
    const mainInfo = mainSel && mainSel.value ? classMap[String(mainSel.value)] : null;
    const mainIsElec = mainInfo && (String(mainInfo.Elective||'').trim() === '1' || String(mainInfo.Elective).toLowerCase() === 'true');
    const sameElectiveGroup = mainIsElec && String(mainInfo.Elective_Group || '').trim() !== ''
      && String(mainInfo.Elective_Group || '').trim() === String(curCls.Elective_Group || '').trim();
    if(sameElectiveGroup && Number(mainInfo.Periods) !== Number(curCls.Periods)){
      showModalAlert(`Cannot pair electives ${mainInfo.Course_Code} and ${curCls.Course_Code}: both courses in elective group ${curCls.Elective_Group} must have the same total periods.`);
      selB.value = prevVal; selB.dataset.prev = prevVal; return;
    }
  }
  // Only apply lab block constraints if this is actually a lab course
  if(isLab){
    const labPeriods = getLabPeriodCountForClassId(val);
    const lastStart = 7 - labPeriods + 1;
    if(period > lastStart){ showModalAlert(`Lab requires ${labPeriods} consecutive periods. Start at Period 1 to ${lastStart}.`); selB.value = prevVal; selB.dataset.prev = prevVal; return; }
    if(labPeriods === 4 && period <= 4){
      showModalAlert('Alert: This is a 4-period lab. Please place it carefully within the day.');
    }
    {
      const yearValue = (document.getElementById('Academic_Year')?.value || '').trim();
      const currentKey = curCls ? {
        year: yearValue,
        dept: String(curCls.Dept||'').trim(),
        sem: String(curCls.Semester||'').trim(),
        group: String(curCls.Class_Group||'').trim(),
        code: String(curCls.Course_Code||'').trim(),
        type: String(curCls.Course_Type||'').trim(),
        periods: labPeriods,
        startPeriod: period
      } : null;
      const labAssistantId = getLabAssistantIdForClassId(val);
      const canContinueBoundary = await confirmAllowedFourPeriodLabBoundaryStaffClash(yearValue, day, currentKey, optionTeachers, labAssistantId);
      if(!canContinueBoundary){
        selB.value = prevVal;
        selB.dataset.prev = prevVal;
        for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
        return;
      }
      for(let k=0; k<labPeriods; k++){
        const p = period + k;
        if(p > 7) break;
        if(findGridTeacherConflictAt(day, p, optionTeachers, val)){
          showModalAlert(`Cannot place this lab: ${teacherIdsLabel(optionTeachers)} busy at period ${p}.`);
          selB.value = prevVal;
          selB.dataset.prev = prevVal;
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
        const conflict = findDbTeacherConflict(yearValue, day, p, optionTeachers, currentKey);
        if(conflict){
          const ctx = formatBusyContext(conflict.entry, false);
          const detailText = ctx ? ` (${ctx})` : '';
          showModalAlert(`Cannot place this lab: Teacher ID ${conflict.teacherId} busy at period ${p}${detailText}.`);
          selB.value = prevVal;
          selB.dataset.prev = prevVal;
          for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
          return;
        }
      }
    }
    for(let k=1; k<labPeriods; k++){
      const nextB = document.getElementById(`cellB_${day}_${period+k}`);
      if(!nextB) continue;
      if(nextB.value && String(nextB.value)!==String(val)){
        showModalAlert(`Cannot place Opposite Group Lab here: conflict at Period ${period+k} in the pair selector.`);
        selB.value = prevVal; selB.dataset.prev = prevVal; return;
      }
    }
    for(let k=1; k<labPeriods; k++){
      const nextB = document.getElementById(`cellB_${day}_${period+k}`);
      if(nextB){ nextB.value = val; nextB.dataset.prev = val; }
    }
  }
  if(val && isProjectClass(curCls)){
    const ok = await promptProjectStaffSelection(day, period, selB);
    if(!ok){
      selB.value = prevVal;
      selB.dataset.prev = prevVal;
      selB.dataset.projTeacher = prevProjTeacher;
      selB.dataset.projAssistant = prevProjAssistant;
      renderPairOptions(day, period);
      return;
    }
  }
  // keep pair selector enabled; no auto-disabling of lab blocks
  selB.dataset.prev = selB.value || '';
  // Sync lab selection controls for opposite selector
  if(isLab){
    const labSpan = getLabPeriodCountForClassId(val);
    for(let k=0; k<labSpan; k++){
      if(period + k > 7) break;
      syncLabSelectForCell(day, period + k, true);
    }
  } else {
    syncLabSelectForCell(day, period, true);
  }
  propagateLabSelection(day, period, true);
  // Re-render all options to reflect the new opposite selection and disable the same lab everywhere
  for(let d2=1; d2<=6; d2++){ updateRowOptionStates(d2); }
  // Specifically update the pair options for current slot
  renderPairOptions(day, period);
  if(String(val) !== String(prevVal)){
    markRoutineDirty();
  }
  updateCoursePeriodSummary();
}

// --- Teacher consecutive period constraints (UI assistance) ---
function getTeacherIdForClassId(classId){
  const c = classMap[String(classId)];
  return c ? String(c.Primary_Teacher_ID || '') : '';
}
function getTeacherIdsForClassId(classId){
  const c = classMap[String(classId)];
  if(!c) return [];
  const idsStr = String(c.Teacher_IDs || '').trim();
  let ids = [];
  if(idsStr){
    ids = idsStr.split('+').map(s=>s.trim()).filter(Boolean);
  }
  const primary = String(c.Primary_Teacher_ID || '').trim();
  if(primary && !ids.includes(primary)) ids.unshift(primary);
  return unique(ids);
}

function getLabAssistantIdForClassId(classId){
  const c = classMap[String(classId)];
  if(!c) return '';
  return String(c.Lab_Assistant_ID || '').trim();
}

function getLabOptionsForClassId(classId){
  return classLabs && classLabs[String(classId)] ? classLabs[String(classId)] : [];
}

function ensureLabOption(labSel, labId, label){
  for(let i=0; i<labSel.options.length; i++){
    if(String(labSel.options[i].value) === String(labId)) return;
  }
  const opt = new Option(label || labId, labId);
  opt.disabled = true;
  labSel.add(opt);
}

function syncLabSelectForCell(day, period, isOpposite){
  const sel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${period}`);
  const labSel = document.getElementById(`${isOpposite ? 'cellLabB' : 'cellLab'}_${day}_${period}`);
  if(!sel || !labSel) return;
  const val = sel.value || '';
  const info = val ? classMap[String(val)] : null;
  const courseType = info ? String(info.Course_Type||'').toLowerCase() : '';
  const isLabLike = courseType === 'lab' || courseType === 'custom_special';
  if(!val || !isLabLike){
    labSel.style.display = 'none';
    labSel.disabled = true;
    labSel.value = '';
    labSel.innerHTML = '';
    labSel.add(new Option('-- Select Lab --', ''));
    return;
  }
  const options = getLabOptionsForClassId(val);
  const currentValue = String(labSel.value || '').trim();
  labSel.innerHTML = '';
  labSel.add(new Option('-- Select Lab --', ''));
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  let span = courseType === 'custom_special'
    ? Math.max(1, Number(sel.dataset.blockPeriods || info.Periods || 1))
    : getLabPeriodCountForClassId(val);
  const currentKey = info ? {
    year: year,
    dept: String(info.Dept||'').trim(),
    sem: String(info.Semester||'').trim(),
    group: String(info.Class_Group||'').trim(),
    code: String(info.Course_Code||'').trim(),
    type: String(info.Course_Type||'').trim(),
    periods: span,
    startPeriod: period
  } : null;
  options.forEach(l => {
    const labId = String(l.Lab_ID);
    let label = `${l.Lab_Name} [${labId}]`;
    let disabled = false;
    let busyPeriod = 0;
    for(let k=0; k<span; k++){
      const busy = computeBusyLabDetailsAt(year, day, period + k, currentKey, labId);
      if(busy.has(labId) && labId !== currentValue){
        disabled = true;
        busyPeriod = period + k;
        break;
      }
    }
    if(busyPeriod){
      label += ` (lab busy period ${busyPeriod})`;
    }
    const opt = new Option(label, labId);
    if(disabled) opt.disabled = true;
    if(labId === currentValue){ opt.selected = true; }
    labSel.add(opt);
  });

  // Anchor logic: only allow selection on the first period of the lab/custom-special block
  const prevSel = period > 1 ? document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${period-1}`) : null;
  const prevLabSel = period > 1 ? document.getElementById(`${isOpposite ? 'cellLabB' : 'cellLab'}_${day}_${period-1}`) : null;
  const explicitStart = Number(sel.dataset.blockStartPeriod || 0);
  const hasExplicitStart = Number.isFinite(explicitStart) && explicitStart >= 1;
  const isAnchor = hasExplicitStart
    ? Number(explicitStart) === Number(period)
    : (!prevSel || String(prevSel.value||'') !== String(val));
  if(!isAnchor){
    const inherited = prevLabSel ? String(prevLabSel.value || '').trim() : '';
    if(inherited){
      ensureLabOption(labSel, inherited, inherited);
      labSel.value = inherited;
    }
    labSel.disabled = true;
  } else {
    labSel.disabled = false;
  }

  if(options.length === 0){
    labSel.disabled = true;
    labSel.style.display = '';
    ensureLabOption(labSel, '', 'No labs assigned');
  } else {
    labSel.style.display = '';
  }
}

function propagateLabSelection(day, period, isOpposite){
  const sel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${period}`);
  const labSel = document.getElementById(`${isOpposite ? 'cellLabB' : 'cellLab'}_${day}_${period}`);
  if(!sel || !labSel) return;
  const classId = sel.value || '';
  if(!classId) return;
  const info = classMap[String(classId)];
  if(!info) return;
  const courseType = String(info.Course_Type||'').toLowerCase();
  if(courseType !== 'lab' && courseType !== 'custom_special') return;
  const labId = String(labSel.value || '').trim();
  if(!labId) return;
  const span = courseType === 'custom_special'
    ? Math.max(1, Number(sel.dataset.blockPeriods || 1))
    : getLabPeriodCountForClassId(classId);
  for(let k=1; k<span; k++){
    const nextSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${period+k}`);
    const nextLabSel = document.getElementById(`${isOpposite ? 'cellLabB' : 'cellLab'}_${day}_${period+k}`);
    if(!nextSel || !nextLabSel) continue;
    if(String(nextSel.value||'') !== String(classId)) continue;
    syncLabSelectForCell(day, period+k, isOpposite);
    nextLabSel.value = labId;
    nextLabSel.disabled = true;
  }
}

function isElectiveCourseInfo(info){
  if(!info) return false;
  const flag = String(info.Elective || '').trim().toLowerCase();
  return flag === '1' || flag === 'true' || flag === 'yes';
}

// Compute set of teacher IDs already busy at a given (day, period) for the selected Academic Year
function computeBusyTeachersAt(year, day, period){
  const busy = new Set();
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const curDept = (document.getElementById('Dept').value||'').trim();
  const curSem = String(document.getElementById('Semester').value||'').trim();
  const curGrp = 'ALL';

  // 1) Current grid selection is authoritative for the active combo
  const sel = document.getElementById(`cell_${day}_${period}`);
  if(sel && sel.value){
    getTeacherIdsForClassId(sel.value).forEach(t => busy.add(String(t)));
    const projectStaff = resolveProjectStaffForCell(day, period, false);
    if(projectStaff.teacher){
      busy.add(String(projectStaff.teacher));
    }
  }
  const selB = document.getElementById(`cellB_${day}_${period}`);
  if(selB && selB.value){
    getTeacherIdsForClassId(selB.value).forEach(t => busy.add(String(t)));
    const projectStaffB = resolveProjectStaffForCell(day, period, true);
    if(projectStaffB.teacher){
      busy.add(String(projectStaffB.teacher));
    }
  }

  const dbDetails = getDbBusyTeacherDetails(scopeYear, day, period);
  Object.keys(dbDetails).forEach(tid => busy.add(String(tid)));
  return busy;
}

// Compute teacher IDs busy from DB only (other Dept/Sem/Group)—ignores current grid and ignores same combo
function computeDbBusyTeachersAt(year, day, period){
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const detailMap = getDbBusyTeacherDetails(scopeYear, day, period);
  const busy = new Set();
  Object.keys(detailMap).forEach(tid => busy.add(String(tid)));
  return busy;
}

function computeDbBusyTeachersAtAnyParity(year, day, period){
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const detailMap = getDbBusyTeacherDetailsAnyParity(scopeYear, day, period);
  const busy = new Set();
  Object.keys(detailMap).forEach(tid => busy.add(String(tid)));
  return busy;
}

let lastFirstPeriodWarningKey = '';
function countFirstPeriodAllocations(teacherId, exclude){
  const tid = String(teacherId || '').trim();
  if(!tid) return 0;
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  let count = 0;
  const ex = exclude || {};
  const excludeDay = Number.isFinite(Number(ex.day)) ? Number(ex.day) : null;
  const excludePeriod = Number.isFinite(Number(ex.period)) ? Number(ex.period) : null;
  const excludeClassId = ex.classId ? String(ex.classId) : '';
  const excludeKey = ex.key || null;

  // Count current grid selections at period 1
  for(let d=1; d<=6; d++){
    const mainSel = document.getElementById(`cell_${d}_1`);
    if(mainSel && mainSel.value){
      if(excludeDay === d && excludePeriod === 1 && excludeClassId && String(mainSel.value) === excludeClassId){
        // Skip the current period selection
      } else {
        const teachers = getTeacherIdsForClassId(mainSel.value).map(x => String(x));
        if(teachers.includes(tid)) count++;
      }
    }
    const oppSel = document.getElementById(`cellB_${d}_1`);
    if(oppSel && oppSel.value){
      if(excludeDay === d && excludePeriod === 1 && excludeClassId && String(oppSel.value) === excludeClassId){
        // Skip the current period selection
      } else {
        const teachers = getTeacherIdsForClassId(oppSel.value).map(x => String(x));
        if(teachers.includes(tid)) count++;
      }
    }
  }

  // Count DB routines at period 1 for the same semester parity
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  for(const r of (window.routines || [])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(Number(r.Class_Period) !== 1) continue;
    if(year && String(r.Academic_Year || '').trim() !== year) continue;
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    if(excludeDay === Number(r.Class_Day) && excludePeriod === Number(r.Class_Period) && excludeKey){
      const sameScope = String(r.Academic_Year||'').trim() === String(excludeKey.year||'').trim()
        && String(r.Dept||'').trim() === String(excludeKey.dept||'').trim()
        && String(r.Semester||'').trim() === String(excludeKey.sem||'').trim()
        && String(r.Class_Group||'').trim() === String(excludeKey.group||'').trim()
        && String(r.Course_Code||'').trim() === String(excludeKey.code||'').trim();
      if(sameScope) continue;
    }

    let teacherIds = [];
    const rid = String(r.Class_ID || '').trim();
    if(rid && classMap[rid]){
      teacherIds = getTeacherIdsForClassId(rid).map(x => String(x));
    }
    if(teacherIds.length === 0){
      let match = classList.find(c => String(c.Course_Code || '').trim() === String(r.Course_Code || '').trim()
        && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
        && String(c.Semester || '').trim() === String(r.Semester || '').trim()
        && String((c.Class_Group || '').trim()).toUpperCase() === String((r.Class_Group || '').trim()).toUpperCase()
        && (!year || normalizeStr(c.Academic_Year) === normalizeStr(r.Academic_Year))
      ) || classList.find(c => String(c.Course_Code || '').trim() === String(r.Course_Code || '').trim()
        && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
        && String(c.Semester || '').trim() === String(r.Semester || '').trim()
        && String((c.Class_Group || '').trim()).toUpperCase() === String((r.Class_Group || '').trim()).toUpperCase()
      );
      if(!match){
        match = classList.find(c => String(c.Course_Code || '').trim() === String(r.Course_Code || '').trim()
          && String(c.Semester || '').trim() === String(r.Semester || '').trim()
          && String((c.Class_Group || '').trim()).toUpperCase() === String((r.Class_Group || '').trim()).toUpperCase()
          && (!year || normalizeStr(c.Academic_Year) === normalizeStr(r.Academic_Year))
        );
      }
      if(match){
        teacherIds = getTeacherIdsForClassId(match.Class_ID).map(x => String(x));
      }
    }
    if(teacherIds.length === 0 && r.Teacher_ID){
      teacherIds = [String(r.Teacher_ID).trim()];
    }
    if(teacherIds.includes(tid)) count++;
  }

  return count;
}

function buildFirstPeriodWarning(teacherIds, exclude){
  const ids = Array.isArray(teacherIds) ? teacherIds.map(x => String(x)).filter(Boolean) : [];
  if(ids.length === 0) return null;
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  if(curParity === null) return null;

  const flagged = ids.map(tid => ({ tid, count: countFirstPeriodAllocations(tid, exclude) }))
    .filter(item => item.count > 2);
  if(flagged.length === 0){
    lastFirstPeriodWarningKey = '';
    return null;
  }
  const key = `${curParity}|${flagged.map(item => `${item.tid}:${item.count}`).sort().join(',')}`;
  if(key === lastFirstPeriodWarningKey) return null;
  lastFirstPeriodWarningKey = key;

  const details = flagged.map(item => `Teacher ${item.tid} current 1st period allocations: ${item.count}`).join('\n');
  return { title: 'Teacher First-Period Load', details };
}

// Compute set of lab assistant IDs busy at a given slot (grid + DB snapshot, parity-aware)
function computeBusyLabAssistantsAt(year, day, period){
  const busy = new Set();
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const curDept = (document.getElementById('Dept').value||'').trim();
  const curSem = String(document.getElementById('Semester').value||'').trim();
  const curGrp = 'ALL';
  const curParity = semesterParity(curSem);

  const mainSel = document.getElementById(`cell_${day}_${period}`);
  if(mainSel && mainSel.value){
    const cls = classMap[String(mainSel.value)];
    const ctype = cls ? String(cls.Course_Type||'').toLowerCase() : '';
    if(cls && (ctype === 'lab' || ctype === 'custom_special')){
      const la = getLabAssistantIdForClassId(mainSel.value);
      if(la) busy.add(String(la));
    }
  }

  const pairSel = document.getElementById(`cellB_${day}_${period}`);
  if(pairSel && pairSel.value){
    const cls = classMap[String(pairSel.value)];
    const ctype = cls ? String(cls.Course_Type||'').toLowerCase() : '';
    if(cls && (ctype === 'lab' || ctype === 'custom_special')){
      const la = getLabAssistantIdForClassId(pairSel.value);
      if(la) busy.add(String(la));
    }
  }

  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
    if(!routineSlotStillOccupiedInGrid(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
    if(scopeYear && String(r.Academic_Year||'').trim()!==scopeYear) continue;

    const sameScope = scopeYear && String(r.Academic_Year||'').trim()===scopeYear
      && String(r.Dept||'').trim()===curDept
      && String(r.Semester||'').trim()===curSem
      && String(r.Class_Group||'').trim()===curGrp;
    if(sameScope) continue;

    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;

    const directAssistant = String(r.Lab_Assistant_ID || '').trim();
    if(directAssistant){
      busy.add(directAssistant);
      continue;
    }

    const rid = String(r.Class_ID || '').trim();
    let match = null;
    if(rid && classMap[rid]){
      match = classMap[rid];
    } else {
      match = classList.find(c => String(c.Course_Code)===String(r.Course_Code)
        && normalizeStr(c.Dept).toLowerCase()===normalizeStr(r.Dept).toLowerCase()
        && String(c.Semester)===String(r.Semester)
        && String((c.Class_Group||'').trim()).toUpperCase()===String((r.Class_Group||'').trim()).toUpperCase()
        && normalizeStr(c.Academic_Year)===normalizeStr(r.Academic_Year)
      ) || classList.find(c => String(c.Course_Code)===String(r.Course_Code)
        && normalizeStr(c.Dept).toLowerCase()===normalizeStr(r.Dept).toLowerCase()
        && String(c.Semester)===String(r.Semester)
        && String((c.Class_Group||'').trim()).toUpperCase()===String((r.Class_Group||'').trim()).toUpperCase()
      );
    }
    if(!match) continue;
    const matchType = String(match.Course_Type||'').toLowerCase();
    if(matchType !== 'lab' && matchType !== 'custom_special') continue;
    const la = String(match.Lab_Assistant_ID || '').trim();
    if(la) busy.add(la);
  }

  return busy;
}
function labAssistantHasConflictAt(day, period, labAssistantId, currentClassId){
  if(!labAssistantId) return false;
  const la = String(labAssistantId);
  const current = currentClassId ? classMap[String(currentClassId)] : null;
  const currentKey = current ? {
    code: String(current.Course_Code||'').trim(),
    dept: String(current.Dept||'').trim(),
    sem: String(current.Semester||'').trim(),
    grp: String((current.Class_Group||'').trim()).toUpperCase(),
    year: String(current.Academic_Year||'').trim()
  } : null;

  const checkCell = (cell) => {
    if(!cell || !cell.value) return false;
    if(currentClassId && String(cell.value) === String(currentClassId)) return false;
    const info = classMap[String(cell.value)];
    if(!info) return false;
    const type = String(info.Course_Type||'').toLowerCase();
    if(type !== 'lab' && type !== 'custom_special') return false;
    const laId = getLabAssistantIdForClassId(cell.value);
    return laId && String(laId) === la;
  };

  const mainCell = document.getElementById(`cell_${day}_${period}`);
  if(checkCell(mainCell)) return true;
  const oppCell = document.getElementById(`cellB_${day}_${period}`);
  if(checkCell(oppCell)) return true;

  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  const scopeYear = (document.getElementById('Academic_Year')?.value || '').trim();
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  for(const r of (window.routines || [])){
    if(!r) continue;
    if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
    if(!routineSlotStillOccupiedInGrid(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
    if(scopeYear && String(r.Academic_Year||'').trim() !== scopeYear) continue;
    if(currentKey
      && String(r.Academic_Year||'').trim() === String(currentKey.year||'').trim()
      && normalizeStr(r.Dept).toLowerCase() === normalizeStr(currentKey.dept).toLowerCase()
      && String(r.Semester||'').trim() === String(currentKey.sem||'').trim()
      && String((r.Class_Group||'').trim()).toUpperCase() === String((currentKey.group||'').trim()).toUpperCase()
      && String(r.Course_Code||'').trim() === String(currentKey.code||'').trim()){
      continue;
    }
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    if(currentKey
      && String(r.Course_Code||'').trim()===currentKey.code
      && String(r.Dept||'').trim()===currentKey.dept
      && String(r.Semester||'').trim()===currentKey.sem
      && String((r.Class_Group||'').trim()).toUpperCase()===currentKey.grp
      && String(r.Academic_Year||'').trim()===currentKey.year){
      continue;
    }
    const match = classList.find(c => String(c.Course_Code)===String(r.Course_Code)
      && normalizeStr(c.Dept).toLowerCase()===normalizeStr(r.Dept).toLowerCase()
      && String(c.Semester)===String(r.Semester)
      && String((c.Class_Group||'').trim()).toUpperCase()===String((r.Class_Group||'').trim()).toUpperCase()
      && normalizeStr(c.Academic_Year)===normalizeStr(r.Academic_Year)
    ) || classList.find(c => String(c.Course_Code)===String(r.Course_Code)
      && normalizeStr(c.Dept).toLowerCase()===normalizeStr(r.Dept).toLowerCase()
      && String(c.Semester)===String(r.Semester)
      && String((c.Class_Group||'').trim()).toUpperCase()===String((r.Class_Group||'').trim()).toUpperCase()
    );
    if(!match) continue;
    const type = String(match.Course_Type||'').toLowerCase();
    if(type !== 'lab' && type !== 'custom_special') continue;
    const laId = String(match.Lab_Assistant_ID || '').trim();
    if(laId && laId === la) return true;
  }
  return false;
}
function computeBusyLabDetailsAt(year, day, period, currentKey, targetLabId){
  const busy = new Map();
  const scopeYear = (document.getElementById('Academic_Year')?.value || year || '').trim();
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);

  const addGridBusyLab = (cellPrefix, labPrefix) => {
    const courseSel = document.getElementById(`${cellPrefix}_${day}_${period}`);
    const labSel = document.getElementById(`${labPrefix}_${day}_${period}`);
    if(!courseSel || !courseSel.value || !labSel || !labSel.value) return;
    const info = classMap[String(courseSel.value)];
    const type = info ? String(info.Course_Type || '').toLowerCase() : '';
    if(type !== 'lab' && type !== 'custom_special') return;
    busy.set(String(labSel.value), { source: 'grid' });
  };
  addGridBusyLab('cell', 'cellLab');
  addGridBusyLab('cellB', 'cellLabB');

  for(const r of (window.routines || [])){
    if(!r) continue;
    if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
    if(!routineSlotStillOccupiedInGrid(r)) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
    if(scopeYear && String(r.Academic_Year||'').trim() !== scopeYear) continue;
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    if(currentKey
      && String(r.Academic_Year||'').trim() === String(currentKey.year||'').trim()
      && normalizeStr(r.Dept).toLowerCase() === normalizeStr(currentKey.dept).toLowerCase()
      && String(r.Semester||'').trim() === String(currentKey.sem||'').trim()
      && String((r.Class_Group||'').trim()).toUpperCase() === String((currentKey.group||'').trim()).toUpperCase()
      && String(r.Course_Code||'').trim() === String(currentKey.code||'').trim()){
      continue;
    }
    const labId = String(r.Lab_ID || '').trim();
    if(!labId) continue;
    if(targetLabId && String(targetLabId) === labId){
      const boundaryProbe = Object.assign({}, r, { Class_Period: 4 });
      if(isAllowedFourPeriodLabBoundaryDbConflict(boundaryProbe, currentKey, day, 4)){
        continue;
      }
    }
    busy.set(labId, { source: 'db', row: r });
  }
  return busy;
}

// Compute set of lab IDs busy at a given slot (grid + DB snapshot, parity-aware)
function computeBusyLabsAt(year, day, period){
  return new Set(computeBusyLabDetailsAt(year, day, period).keys());
}
function getCourseTypeForClassId(classId){
  const c = classMap[String(classId)];
  return c ? String(c.Course_Type || '').toLowerCase() : '';
}
// Count how many theory periods of a given course code are currently assigned in the grid
function countTheoryAssigned(courseCode){
  const code = normalizeStr(courseCode || '');
  if(!code) return 0;
  let cnt = 0;
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(!sel || !sel.value) continue;
      const c = classMap[String(sel.value)];
      if(!c) continue;
      const isTheory = String(c.Course_Type || '').toLowerCase() === 'theory';
      if(isTheory && normalizeStr(c.Course_Code) === code){ cnt++; }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const cb = classMap[String(selB.value)];
        if(cb){
          const isTheoryB = String(cb.Course_Type || '').toLowerCase() === 'theory';
          if(isTheoryB && normalizeStr(cb.Course_Code) === code){ cnt++; }
        }
      }
    }
  }
  return cnt;
}

function getTheoryRemainingForCourse(courseInfo){
  if(!courseInfo) return 0;
  const code = normalizeStr(courseInfo.Course_Code || '');
  if(!code) return 0;
  const totalRaw = Number(courseInfo.Periods);
  const total = Number.isFinite(totalRaw) && totalRaw > 0 ? Math.floor(totalRaw) : 0;
  const dept = normalizeStr(courseInfo.Dept || '').toLowerCase();
  const sem = String(courseInfo.Semester || '').trim();
  const group = normalizeStr(courseInfo.Class_Group || '').toUpperCase();
  const year = normalizeStr(courseInfo.Academic_Year || '');
  let allocated = 0;
  const matchesInfo = (info) => {
    if(!info) return false;
    const type = String(info.Course_Type || '').toLowerCase();
    if(type !== 'theory' && type !== 'elective_theory') return false;
    if(normalizeStr(info.Course_Code || '') !== code) return false;
    if(dept && normalizeStr(info.Dept || '').toLowerCase() !== dept) return false;
    if(sem && String(info.Semester || '').trim() !== sem) return false;
    if(group && normalizeStr(info.Class_Group || '').toUpperCase() !== group) return false;
    if(year && normalizeStr(info.Academic_Year || '') !== year) return false;
    return true;
  };
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value && matchesInfo(classMap[String(sel.value)])){ allocated++; }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value && matchesInfo(classMap[String(selB.value)])){ allocated++; }
    }
  }
  for(const r of (window.routines || [])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(normalizeStr(r.Course_Code || '') !== code) continue;
    if(dept && normalizeStr(r.Dept || '').toLowerCase() !== dept) continue;
    if(sem && String(r.Semester || '').trim() !== sem) continue;
    if(group && normalizeStr(r.Class_Group || '').toUpperCase() !== group) continue;
    if(year && normalizeStr(r.Academic_Year || '') !== year) continue;
    if(routineRowExactSlotStillSelectedInGrid(r)) continue;
    allocated++;
  }
  return Math.max(0, total - allocated);
}

function countCustomSpecialAssigned(courseCode, excludeDay, excludePeriod){
  const code = normalizeStr(courseCode || '');
  if(!code) return 0;
  let cnt = 0;
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      if(Number(excludeDay) === d && Number(excludePeriod) === p) continue;
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value){
        const info = classMap[String(sel.value)];
        if(info && String(info.Course_Type || '').toLowerCase() === 'custom_special' && normalizeStr(info.Course_Code) === code){
          cnt++;
        }
      }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const info = classMap[String(selB.value)];
        if(info && String(info.Course_Type || '').toLowerCase() === 'custom_special' && normalizeStr(info.Course_Code) === code){
          cnt++;
        }
      }
    }
  }
  return cnt;
}

function countSpecialCourseAssigned(courseCode, excludeDay, excludePeriod){
  const code = normalizeSpecialCode(courseCode);
  if(!code) return 0;
  const dept = (document.getElementById('Dept')?.value || '').trim().toLowerCase();
  const sem = String(document.getElementById('Semester')?.value || '').trim();
  let cnt = 0;
  // Count all occurrences in grid (specials are 1 period each)
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      if(excludeDay === d && excludePeriod === p) continue;
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value){
        const info = classMap[String(sel.value)];
        if(info && normalizeSpecialCode(info.Course_Code) === code){ cnt++; }
      }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const info = classMap[String(selB.value)];
        if(info && normalizeSpecialCode(info.Course_Code) === code){ cnt++; }
      }
    }
  }
  // Count all occurrences in DB routines (specials are 1 period each)
  for(const r of (window.routines || [])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(dept && String(r.Dept || '').trim().toLowerCase() !== dept) continue;
    if(sem && String(r.Semester || '').trim() !== sem) continue;
    if(normalizeSpecialCode(r.Course_Code) !== code) continue;
    cnt++;
  }

  return cnt;
}
function isLabCourseAlreadyPlaced(courseCode, exceptClassId, dayScope, groupTag, excludeDay, excludePeriod){
  const code = normalizeStr(courseCode || '');
  const grp = String((groupTag||'')).trim().toUpperCase();
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      if(Number(excludeDay) === d && Number(excludePeriod) === p) continue;
      // Check main cells
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value){
        const cid = sel.value;
        if(!(exceptClassId && String(exceptClassId) === String(cid))){
          const c = classMap[String(cid)];
          if(c){
            const type = String(c.Course_Type || '').toLowerCase();
            const sameGroup = grp ? (String((c.Class_Group||'')).trim().toUpperCase() === grp) : true;
            if(type === 'lab' && normalizeStr(c.Course_Code) === code && sameGroup){
              return true;
            }
          }
        }
      }
      // Also check opposite cells
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const cid = selB.value;
        if(!(exceptClassId && String(exceptClassId) === String(cid))){
          const c = classMap[String(cid)];
          if(c){
            const type = String(c.Course_Type || '').toLowerCase();
            const sameGroup = grp ? (String((c.Class_Group||'')).trim().toUpperCase() === grp) : true;
            if(type === 'lab' && normalizeStr(c.Course_Code) === code && sameGroup){
              return true;
            }
          }
        }
      }
    }
  }
  return false;
}

// Check DB snapshot for an existing lab of the same course in this Dept/Sem for a given Group on a different day
function dbLabCourseAlreadyPlaced(year, courseCode, day, groupTag, excludeDay, excludePeriod){
  const y = (year||'').trim();
  const code = normalizeStr(courseCode||'');
  const grp = String((groupTag||'')).trim().toUpperCase();
  if(!y || !code || !grp) return false;
  const curDept = (document.getElementById('Dept').value||'').trim();
  const curSem = String(document.getElementById('Semester').value||'').trim();
  if(!curDept || !curSem) return false;
  
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim()!==y) continue;
    if(String(r.Dept||'').trim().toLowerCase()!==curDept.toLowerCase()) continue;
    if(String(r.Semester||'').trim()!==curSem) continue;
    if(Number(excludeDay) === Number(r.Class_Day)){
      const anchorPeriod = routineLabAnchorPeriod(r);
      if(Number(excludePeriod) === Number(anchorPeriod) || Number(excludePeriod) === Number(r.Class_Period)) continue;
    }
    // Must match the exact group
    const rGroup = String((r.Class_Group||'')).trim().toUpperCase();
    if(rGroup !== grp) continue;
    // Must match the exact course code
    const rCourseCode = normalizeStr(r.Course_Code||'');
    if(rCourseCode !== code) continue;
    
    // Found matching routine - check if it's actually a lab course
    const courseInfo = (classes||[]).find(c => normalizeStr(c.Course_Code)===code 
      && String(c.Dept||'').trim().toLowerCase() === String(curDept||'').trim().toLowerCase());
    if(courseInfo && String(courseInfo.Course_Type||'').toLowerCase()==='lab'){
      return true; // Lab course already assigned to this group in this week
    }
  }
  return false;
}
function teacherHasLabOnDayAny(day, teacherIds, exceptClassId){
  const checkIds = Array.isArray(teacherIds) ? teacherIds.map(x=>String(x)) : [];
  if(checkIds.length === 0) return false;
  for(let p=1; p<=7; p++){
    const sel = document.getElementById(`cell_${day}_${p}`);
    if(!sel || !sel.value) continue;
    if(exceptClassId && String(sel.value) === String(exceptClassId)) continue;
    const cid = sel.value;
    const type = getCourseTypeForClassId(cid);
    if(type !== 'lab') continue;
    const placedTeacherIds = getTeacherIdsForClassId(cid).map(x=>String(x));
    if(arraysIntersect(checkIds, placedTeacherIds)){
      return true;
    }
  }
  return false;
}

function dbTeacherHasLabOnDay(year, day, teacherIds){
  const y = (year||'').trim();
  const checkIds = Array.isArray(teacherIds) ? teacherIds.map(x=>String(x)) : [];
  if(!y || checkIds.length === 0) return false;
  const curDept = (document.getElementById('Dept').value||'').trim();
  const curSem = String(document.getElementById('Semester').value||'').trim();
  const curParity = semesterParity(curSem);
  const curGrp = 'ALL';
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim()!==y) continue;
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
    if(Number(r.Class_Day)!==Number(day)) continue;
    // Ignore same combo so moving within the same grid doesn't block
    const sameCombo = String(r.Dept||'').trim()===curDept && String(r.Semester||'').trim()===curSem && String(r.Class_Group||'').trim()===curGrp;
    if(sameCombo) continue;
    // Find matching class to determine type and teachers
    const match = (classes||[]).find(c => String(c.Course_Code)===String(r.Course_Code)
      && String(c.Dept).trim()===String(r.Dept).trim()
      && String(c.Semester)===String(r.Semester)
      && String(c.Class_Group).trim()===String(r.Class_Group).trim()
      && String(c.Academic_Year).trim()===String(r.Academic_Year).trim()
    );
    if(!match) continue;
    if(String(match.Course_Type||'').toLowerCase() !== 'lab') continue;
    const placedTeacherIds = getTeacherIdsForClassId(match.Class_ID).map(x=>String(x));
    if(arraysIntersect(checkIds, placedTeacherIds)) return true;
  }
  return false;
}

function teacherHasDisallowedLabOnDay(day, teacherIds, exceptClassId, currentKey){
  const checkIds = Array.isArray(teacherIds) ? teacherIds.map(x=>String(x)) : [];
  if(checkIds.length === 0) return false;
  for(let p=1; p<=7; p++){
    const sel = document.getElementById(`cell_${day}_${p}`);
    if(!sel || !sel.value) continue;
    if(exceptClassId && String(sel.value) === String(exceptClassId)) continue;
    if(getCourseTypeForClassId(sel.value) !== 'lab') continue;
    const placedTeacherIds = getTeacherIdsForClassId(sel.value).map(x=>String(x));
    if(arraysIntersect(checkIds, placedTeacherIds)) return true;
  }

  const y = String((currentKey && currentKey.year) || document.getElementById('Academic_Year')?.value || '').trim();
  if(!y) return false;
  const curSem = String((currentKey && currentKey.sem) || document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  const classList = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim() !== y) continue;
    if(Number(r.Class_Day) !== Number(day)) continue;
    const rowParity = semesterParity(r.Semester);
    if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;

    const match = classList.find(c => String(c.Course_Code||'').trim() === String(r.Course_Code||'').trim()
      && normalizeStr(c.Dept).toLowerCase() === normalizeStr(r.Dept).toLowerCase()
      && String(c.Semester||'').trim() === String(r.Semester||'').trim()
      && String((c.Class_Group||'').trim()).toUpperCase() === String((r.Class_Group||'').trim()).toUpperCase()
      && normalizeStr(c.Academic_Year) === normalizeStr(r.Academic_Year)
    );
    if(!match || String(match.Course_Type||'').toLowerCase() !== 'lab') continue;
    const placedTeacherIds = getTeacherIdsForClassId(match.Class_ID).map(x=>String(x));
    if(!arraysIntersect(checkIds, placedTeacherIds)) continue;
    const boundaryProbe = Object.assign({}, r, { Class_Period: 4 });
    if(isAllowedFourPeriodLabBoundaryDbConflict(boundaryProbe, currentKey, day, 4)){
      continue;
    }
    return true;
  }
  return false;
}
function getSelectedTeacherId(day, period){
  const sel = document.getElementById(`cell_${day}_${period}`);
  if(!sel || !sel.value) return '';
  return getTeacherIdForClassId(sel.value);
}
function arraysIntersect(a, b){
  if(!Array.isArray(a) || !Array.isArray(b)) return false;
  const setB = new Set(b.map(x=>String(x)));
  for(const x of a){ if(setB.has(String(x))) return true; }
  return false;
}

function teacherIdsLabel(teacherIds){
  const ids = unique((Array.isArray(teacherIds) ? teacherIds : [teacherIds])
    .map(x => String(x || '').trim())
    .filter(Boolean));
  if(ids.length === 0) return 'selected teacher';
  return ids.length === 1 ? `Teacher ID ${ids[0]}` : `Teacher IDs ${ids.join(', ')}`;
}

// Check if a lab course is already placed once in the week for a specific group (only once per week per group)
function isLabCourseAlreadyInWeek(courseCode, groupTag, exceptClassId){
  const code = String(courseCode||'').trim();
  const grp = String(groupTag||'').trim().toUpperCase();
  if(!code || !grp) return false;
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  // Check grid across all days for this lab course and group
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(!sel || !sel.value) continue;
      if(exceptClassId && String(sel.value) === String(exceptClassId)) continue;
      const existingClass = classMap[String(sel.value)];
      if(!existingClass) continue;
      if(String(existingClass.Course_Type||'').toLowerCase()!=='lab') continue;
      if(String(existingClass.Course_Code||'').trim()===code && String((existingClass.Class_Group||'').trim()).toUpperCase()===grp){
        return true; // Found it in the grid
      }
    }
  }
  // Also check opposite-group selectors across the grid
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(!selB || !selB.value) continue;
      if(exceptClassId && String(selB.value) === String(exceptClassId)) continue;
      const existingClass = classMap[String(selB.value)];
      if(!existingClass) continue;
      if(String(existingClass.Course_Type||'').toLowerCase()!=='lab') continue;
      if(String(existingClass.Course_Code||'').trim()===code && String((existingClass.Class_Group||'').trim()).toUpperCase()===grp){
        return true;
      }
    }
  }
  // Check DB for this lab course and group in the current scope
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const deptNow = (document.getElementById('Dept')?.value || '').trim();
  const semNow = String(document.getElementById('Semester')?.value || '').trim();
  if(!year || !deptNow || !semNow) return false;
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim()!==year) continue;
    if(String(r.Dept||'').trim()!==deptNow) continue;
    if(String(r.Semester||'').trim()!==semNow) continue;
    if(String(r.Course_Code||'').trim()===code && String((r.Class_Group||'').trim()).toUpperCase()===grp){
      return true; // Found it in DB
    }
  }
  return false;
}

function isLabCourseAlreadyInWeekDifferentSlot(courseCode, groupTag, excludeDay, excludePeriod){
  const code = String(courseCode||'').trim();
  const grp = String(groupTag||'').trim().toUpperCase();
  if(!code || !grp) return false;
  for(let d=1; d<=6; d++){
    for(let p=1; p<=7; p++){
      if(Number(excludeDay) === d && Number(excludePeriod) === p) continue;
      const sel = document.getElementById(`cell_${d}_${p}`);
      if(sel && sel.value){
        const existingClass = classMap[String(sel.value)];
        if(existingClass && String(existingClass.Course_Type||'').toLowerCase()==='lab'){
          if(String(existingClass.Course_Code||'').trim()===code && String((existingClass.Class_Group||'').trim()).toUpperCase()===grp){
            return true;
          }
        }
      }
      const selB = document.getElementById(`cellB_${d}_${p}`);
      if(selB && selB.value){
        const existingClass = classMap[String(selB.value)];
        if(existingClass && String(existingClass.Course_Type||'').toLowerCase()==='lab'){
          if(String(existingClass.Course_Code||'').trim()===code && String((existingClass.Class_Group||'').trim()).toUpperCase()===grp){
            return true;
          }
        }
      }
    }
  }
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const deptNow = (document.getElementById('Dept')?.value || '').trim();
  const semNow = String(document.getElementById('Semester')?.value || '').trim();
  if(!year || !deptNow || !semNow) return false;
  for(const r of (window.routines||[])){
    if(!r) continue;
    if(!routineRowStillSelectedInGrid(r)) continue;
    if(String(r.Academic_Year||'').trim()!==year) continue;
    if(String(r.Dept||'').trim()!==deptNow) continue;
    if(String(r.Semester||'').trim()!==semNow) continue;
    const rGroup = String((r.Class_Group||'').trim()).toUpperCase();
    if(rGroup !== grp) continue;
    if(String(r.Course_Code||'').trim() !== code) continue;
    if(Number(r.Class_Day) === Number(excludeDay)){
      const anchorPeriod = routineLabAnchorPeriod(r);
      if(Number(excludePeriod) === Number(anchorPeriod) || Number(excludePeriod) === Number(r.Class_Period)) continue;
    }
    return true;
  }
  return false;
}

// Check if assigning a lab course would collide with any already-assigned lab that shares a teacher
function wouldLabCollideWithExistingLab(day, period, teacherIds, exceptClassId){
  const checkIds = Array.isArray(teacherIds) ? teacherIds.map(x=>String(x)) : [];
  if(checkIds.length === 0) return false;
  // For each of the 4 periods this lab would occupy, check if any teacher is in another lab at ANY slot
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  for(let k=0; k<4; k++){
    const pp = period + k;
    if(pp > 7) continue;
    // Check grid for any lab with common teacher at this specific day/period
    for(let d2=1; d2<=6; d2++){
      for(let p2=1; p2<=7; p2++){
        const sel = document.getElementById(`cell_${d2}_${p2}`);
        if(!sel || !sel.value) continue;
        if(exceptClassId && String(sel.value) === String(exceptClassId)) continue;
        const existingClass = classMap[String(sel.value)];
        if(!existingClass) continue;
        if(String(existingClass.Course_Type||'').toLowerCase()!=='lab') continue;
        // Check if this existing lab is scheduled at the same day/period we're checking
        if(Number(d2)===Number(day) && Number(p2)===Number(pp)){
          // Get ALL teachers for the existing lab (not just primary)
          const existingTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(sel.value).map(x=>String(x)) : [];
          if(arraysIntersect(checkIds, existingTeachers)) return true;
        }
      }
    }
    // Check DB for labs with common teacher at this specific day/period
    if(!year) continue;
    for(const r of (window.routines||[])){
      if(!r) continue;
      if(!routineRowExactSlotStillSelectedInGrid(r)) continue;
      if(!routineSlotStillOccupiedInGrid(r)) continue;
      if(!routineRowStillSelectedInGrid(r)) continue;
      if(String(r.Academic_Year||'').trim()!==year) continue;
      const rowParity = semesterParity(r.Semester);
      if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
      if(Number(r.Class_Day)===Number(day) && Number(r.Class_Period)===Number(pp)){
        // Verify it's a lab course and get all teachers from Class_Teacher table
        const courseInfo = (Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : [])).find(c => String(c.Course_Code)===String(r.Course_Code) && String(c.Dept||'').trim()===String(r.Dept||'').trim());
        if(courseInfo && String(courseInfo.Course_Type||'').toLowerCase()==='lab'){
          // Get all teachers for this lab from the class mapping
          const existingLabTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(courseInfo.Class_ID).map(x=>String(x)) : [String(r.Teacher_ID||'').trim()];
          if(arraysIntersect(checkIds, existingLabTeachers)) return true;
        }
      }
    }
  }
  return false;
}

// Check if assigning a lab at (day, period) would collide with existing lab blocks or theory periods
function wouldCollideWithExistingLabBlock(day, period, teacherIds, exceptClassId){
  const checkIds = Array.isArray(teacherIds) ? teacherIds.map(x=>String(x)) : [];
  if(checkIds.length === 0) return false;
  // Check grid for conflicting teachers in the 4-period lab block
  for(let k=0; k<4; k++){
    const pp = period + k;
    if(pp > 7) continue;
    // Check main cells
    const sel = document.getElementById(`cell_${day}_${pp}`);
    if(sel && sel.value){
      if(!(exceptClassId && String(sel.value) === String(exceptClassId))){
        const existingTeachers = getTeacherIdsForClassId(sel.value).map(x=>String(x));
        if(arraysIntersect(checkIds, existingTeachers)) return true;
      }
    }
    // Also check opposite-group cells
    const selB = document.getElementById(`cellB_${day}_${pp}`);
    if(selB && selB.value){
      if(!(exceptClassId && String(selB.value) === String(exceptClassId))){
        const existingTeachers = getTeacherIdsForClassId(selB.value).map(x=>String(x));
        if(arraysIntersect(checkIds, existingTeachers)) return true;
      }
    }
  }
  // Also check DB for conflicts in the 4-period block
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  if(!year) return false;
  for(let k=0; k<4; k++){
    const pp = period + k;
    if(pp > 7) continue;
    for(const r of (window.routines||[])){
      if(!r) continue;
      if(!routineRowStillSelectedInGrid(r)) continue;
      if(String(r.Academic_Year||'').trim()!==year) continue;
      const rowParity = semesterParity(r.Semester);
      if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
      if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(pp)) continue;
      if(checkIds.includes(String(r.Teacher_ID||'').trim())) return true;
    }
  }
  return false;
}

// Check if assigning theory at (day, period) would collide with any existing theory period for the same teacher
function wouldCollideWithTheoryPeriod(day, period, teacherIds, exceptClassId){
  const rawIds = Array.isArray(teacherIds) ? teacherIds : [teacherIds];
  const checkIds = rawIds.map(x => String(x)).filter(x => x);
  if(checkIds.length === 0) return false;
  // Skip collision enforcement when every listed teacher is non-regular
  const regularIds = checkIds.filter(id => !isTeacherNonRegular(id));
  if(regularIds.length === 0) return false;
  const candidateCourseCode = (() => {
    if(!exceptClassId) return '';
    const cls = classMap[String(exceptClassId)];
    if(!cls) return '';
    return normalizeStr(cls.Course_Code || '');
  })();
  const candidateClassInfo = exceptClassId ? classMap[String(exceptClassId)] : null;
  const candidateIsElective = isElectiveCourseInfo(candidateClassInfo);
  // Check grid for theory periods on the same day with conflicting teacher
  for(let p=1; p<=7; p++){
    if(p === period) continue;
    // Check main cells
    const sel = document.getElementById(`cell_${day}_${p}`);
    if(sel && sel.value){
      if(!(exceptClassId && String(sel.value) === String(exceptClassId))){
        const existingClass = classMap[String(sel.value)];
        if(existingClass){
          const existingType = String(existingClass.Course_Type||'').toLowerCase();
          if(existingType === 'theory'){
            const existingTeachers = getTeacherIdsForClassId(sel.value).map(x=>String(x));
            if(arraysIntersect(regularIds, existingTeachers)){
              const existingCourseCode = normalizeStr(existingClass.Course_Code || '');
              const sameCourse = candidateCourseCode && existingCourseCode === candidateCourseCode;
              const existingIsElective = isElectiveCourseInfo(existingClass);
              const allowElectiveMix = candidateClassInfo && (candidateIsElective !== existingIsElective);
              if(!sameCourse && !allowElectiveMix){
                return true;
              }
            }
          }
        }
      }
    }
    // Also check opposite-group cells
    const selB = document.getElementById(`cellB_${day}_${p}`);
    if(selB && selB.value){
      if(!(exceptClassId && String(selB.value) === String(exceptClassId))){
        const existingClass = classMap[String(selB.value)];
        if(existingClass){
          const existingType = String(existingClass.Course_Type||'').toLowerCase();
          if(existingType === 'theory'){
            const existingTeachers = getTeacherIdsForClassId(selB.value).map(x=>String(x));
            if(arraysIntersect(regularIds, existingTeachers)){
              const existingCourseCode = normalizeStr(existingClass.Course_Code || '');
              const sameCourse = candidateCourseCode && existingCourseCode === candidateCourseCode;
              const existingIsElective = isElectiveCourseInfo(existingClass);
              const allowElectiveMix = candidateClassInfo && (candidateIsElective !== existingIsElective);
              if(!sameCourse && !allowElectiveMix){
                return true;
              }
            }
          }
        }
      }
    }
  }
  // Also check DB for theory periods on the same day
  const year = (document.getElementById('Academic_Year')?.value || '').trim();
  const curSem = String(document.getElementById('Semester')?.value || '').trim();
  const curParity = semesterParity(curSem);
  if(!year) return false;
  for(let p=1; p<=7; p++){
    if(p === period) continue;
    for(const r of (window.routines||[])){
      if(!r) continue;
      if(!routineRowStillSelectedInGrid(r)) continue;
      if(String(r.Academic_Year||'').trim()!==year) continue;
      const rowParity = semesterParity(r.Semester);
      if(curParity !== null && rowParity !== null && rowParity !== curParity) continue;
      if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(p)) continue;
      if(regularIds.includes(String(r.Teacher_ID||'').trim())){
        const sameCourseFromDb = candidateCourseCode && normalizeStr(r.Course_Code||'') === candidateCourseCode;
        if(sameCourseFromDb) continue;
        const courseInfo = (Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : [])).find(c => String(c.Course_Code)===String(r.Course_Code) && String(c.Dept||'').trim()===String(r.Dept||'').trim());
        const existingIsElective = isElectiveCourseInfo(courseInfo);
        const allowElectiveMix = candidateClassInfo && courseInfo ? (candidateIsElective !== existingIsElective) : false;
        if(courseInfo && String(courseInfo.Course_Type||'').toLowerCase()==='theory' && !allowElectiveMix) return true;
      }
    }
  }
  return false;
}

function computeRunIfSelect(day, period, teacherId){
  // Count contiguous same-teacher periods on both sides given hypothetical selection at (day,period)
  if(!teacherId) return 0;
  let left = 0, right = 0;
  // left side
  for(let p=period-1; p>=1; p--){
    const sel = document.getElementById(`cell_${day}_${p}`);
    if(!sel || !sel.value) break;
    const tid = getTeacherIdForClassId(sel.value);
    const ctype = getCourseTypeForClassId(sel.value);
    if(tid && tid === teacherId && ctype !== 'lab'){ left++; } else { break; }
  }
  // right side
  for(let p=period+1; p<=7; p++){
    const sel = document.getElementById(`cell_${day}_${p}`);
    if(!sel || !sel.value) break;
    const tid = getTeacherIdForClassId(sel.value);
    const ctype = getCourseTypeForClassId(sel.value);
    if(tid && tid === teacherId && ctype !== 'lab'){ right++; } else { break; }
  }
  return left + 1 + right;
}
// Map a Routine row back to a Class_ID from available classes
function findClassIdForRoutineRow(r){
  if(!r) return '';
  const d = normalizeStr(r.Dept);
  const sem = String(r.Semester);
  const y = normalizeStr(r.Academic_Year);
  const code = normalizeStr(r.Course_Code);
  if(isSpecialCourseCode(code)){
    const sid = specialClassId(code);
    ensureSpecialClassInMap(code);
    return sid;
  }
  const tid = String(r.Teacher_ID||'').trim();
  const grp = String((r.Class_Group||'').trim()).toUpperCase();
  const candidates = (classes||[]).filter(c =>
    normalizeStr(c.Dept)===d && String(c.Semester)===sem && normalizeStr(c.Academic_Year)===y && normalizeStr(c.Course_Code)===code
  );
  if(candidates.length===0) return '';
  const norm = s=>String(s||'').trim();
  // Prefer candidate matching posted group first
  const byGroup = candidates.filter(c => String((c.Class_Group||'').trim()).toUpperCase()===grp);
  const pool = byGroup.length ? byGroup : candidates;
  const best = pool.find(c => {
    if(norm(c.Primary_Teacher_ID)===tid) return true;
    const teacherList = norm(c.Teacher_IDs)
      .split(/[+,]/)
      .map(x=>norm(x))
      .filter(Boolean);
    return teacherList.includes(tid);
  });
  const chosen = best || pool[0];
  return String(chosen.Class_ID);
}

// Apply existing DB routines to the current grid selection
function applyExistingFromDb(){
  const dept = document.getElementById('Dept').value;
  const sem = document.getElementById('Semester').value;
  const year = (document.getElementById('Academic_Year').value||'').trim();
  const d = normalizeStr(dept), y = normalizeStr(year);
  if(!d || !sem || !y) return;
  const existing = (window.routines||[]).filter(r =>
    normalizeStr(r.Academic_Year)===y && normalizeStr(r.Dept).toLowerCase()===d.toLowerCase() && String(r.Semester)===String(sem)
  );
  // First, group existing entries by slot so we can place A/B consistently
  const bySlot = {};
  for(const r of existing){
    const day = Number(r.Class_Day);
    const per = Number(r.Class_Period);
    if(!(day>=1 && day<=6 && per>=1 && per<=7)) continue;
    const key = `${day}-${per}`;
    if(!bySlot[key]) bySlot[key] = [];
    bySlot[key].push(r);
  }
  const ensureOption = (targetSel, cid) => {
    let hasOption = false;
    for(let i=0; i<targetSel.options.length; i++){
      if(String(targetSel.options[i].value)===String(cid)){ hasOption = true; break; }
    }
    if(!hasOption){
      const cinfo = classMap[String(cid)];
      const textBase = cinfo ? `${cinfo.Course_Name} (${cinfo.Course_Code}) — ${cinfo.Teacher_Names || ''}`.trim() : `Class ${cid}`;
      const label = (cinfo && String(cinfo.Course_Type||'').toLowerCase()==='lab') ? `LAB: ${textBase}` : textBase;
      const opt = new Option(label, cid);
      opt.disabled = false;
      targetSel.add(opt);
    }
  };
  const applyProjectStaff = (targetSel, entry) => {
    if(!targetSel || !entry) return;
    if(entry.isProject){
      targetSel.dataset.projTeacher = entry.teacher_id || '';
      targetSel.dataset.projAssistant = entry.lab_assistant_id || '';
    } else {
      targetSel.dataset.projTeacher = '';
      targetSel.dataset.projAssistant = '';
    }
  };
  const applyProjectStaffToBlock = (day, per, span, entry, isOpposite) => {
    if(!entry || !entry.isProject) return;
    const selName = isOpposite ? 'cellB' : 'cell';
    const anchorSel = document.getElementById(`${selName}_${day}_${per}`);
    const anchorValue = anchorSel ? String(anchorSel.value || '') : '';
    for(let k=0; k<span; k++){
      const targetSel = document.getElementById(`${selName}_${day}_${per+k}`);
      if(!targetSel) continue;
      if(anchorValue && String(targetSel.value || '') !== anchorValue) continue;
      targetSel.dataset.projTeacher = entry.teacher_id || '';
      targetSel.dataset.projAssistant = entry.lab_assistant_id || '';
      targetSel.dataset.blockStartPeriod = String(per);
      targetSel.dataset.blockPeriods = String(span);
    }
  };
  const resolveProjectStaffForCell = (day, period, isOpposite) => {
    const sel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${period}`);
    if(!sel || !sel.value) return { teacher: '', assistant: '' };
    const info = classMap[String(sel.value)] || null;
    if(!info || !isProjectClass(info)){
      return {
        teacher: String(sel.dataset.projTeacher || '').trim(),
        assistant: String(sel.dataset.projAssistant || '').trim()
      };
    }
    const explicitStart = Number(sel.dataset.blockStartPeriod || 0);
    let anchorPeriod = Number.isFinite(explicitStart) && explicitStart >= 1 ? explicitStart : period;
    if(!(Number.isFinite(explicitStart) && explicitStart >= 1)){
      while(anchorPeriod > 1){
        const leftSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${anchorPeriod-1}`);
        if(!leftSel || leftSel.value !== sel.value) break;
        if(leftSel.dataset.blockStartPeriod && String(leftSel.dataset.blockStartPeriod) !== String(sel.dataset.blockStartPeriod || '')) break;
        anchorPeriod--;
      }
    }
    const anchorSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${anchorPeriod}`);
    return {
      teacher: String((anchorSel && anchorSel.dataset.projTeacher) || sel.dataset.projTeacher || '').trim(),
      assistant: String((anchorSel && anchorSel.dataset.projAssistant) || sel.dataset.projAssistant || '').trim()
    };
  };
  const applyLabValue = (day, per, isOpposite, labId) => {
    if(!labId) return;
    syncLabSelectForCell(day, per, isOpposite);
    const courseSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${per}`);
    const labSel = document.getElementById(`${isOpposite ? 'cellLabB' : 'cellLab'}_${day}_${per}`);
    if(!labSel) return;
    ensureLabOption(labSel, labId, labId);
    labSel.value = labId;
    const info = courseSel && courseSel.value ? classMap[String(courseSel.value)] : null;
    const type = info ? String(info.Course_Type || '').toLowerCase() : '';
    if(type === 'custom_special') return;
    propagateLabSelection(day, per, isOpposite);
  };
  const isLabAnchor = (day, per, entry) => {
    if(!entry || entry.type !== 'lab') return false;
    if(per <= 1) return true;
    const prevKey = `${day}-${per-1}`;
    const prevList = bySlot[prevKey] || [];
    const code = String(entry.r.Course_Code || '').trim();
    const grp = String(entry.group || '').trim().toUpperCase();
    return !prevList.some(r => String(r.Course_Code || '').trim() === code
      && String((r.Class_Group || '')).trim().toUpperCase() === grp);
  };
  const applyLabBlockFromAnchor = (day, per, entry, isOpposite) => {
    if(!entry || entry.type !== 'lab') return;
    if(!isLabAnchor(day, per, entry)) return;
    const span = getLabPeriodCountForClassId(entry.cid);
    if(span <= 1) return;
    for(let k=1; k<span; k++){
      if(per + k > 7) break;
      const nextSel = document.getElementById(`${isOpposite ? 'cellB' : 'cell'}_${day}_${per+k}`);
      if(!nextSel) continue;
      if(nextSel.value && String(nextSel.value) !== String(entry.cid)) continue;
      ensureOption(nextSel, entry.cid);
      nextSel.value = entry.cid;
      nextSel.dataset.prev = entry.cid;
      if(entry.lab_id){
        applyLabValue(day, per + k, isOpposite, entry.lab_id);
      }
    }
  };
  const ensureDisplayOnlyOption = (targetSel, r) => {
    // Add a disabled, display-only option when we cannot map a Routine row to any Class_ID of its group
    const code = String(r.Course_Code||'').trim();
    const grp = String((r.Class_Group||'').trim()).toUpperCase();
    const label = `LAB: ${code} [Group ${grp}] (saved)`;
    const opt = new Option(label, `__saved_${grp}_${code}`);
    opt.disabled = true;
    targetSel.add(opt);
    targetSel.value = opt.value;
    targetSel.dataset.prev = opt.value;
  };
  Object.keys(bySlot).forEach(key => {
    const [dayStr, perStr] = key.split('-');
    const day = Number(dayStr), per = Number(perStr);
    const sel = document.getElementById(`cell_${day}_${per}`);
    const selB = document.getElementById(`cellB_${day}_${per}`);
    if(!sel) return;
    // Map each entry to cid and metadata
    const rawEntries = bySlot[key].map(r => {
      const cid = findClassIdForRoutineRow(r);
      const cinfo = cid ? classMap[String(cid)] : null;
      return {
        r,
        cid,
        cinfo,
        valid: !!cid,
        group: String((r.Class_Group||'').trim()).toUpperCase(),
        type: cinfo ? String(cinfo.Course_Type||'').toLowerCase() : '',
        isElec: cinfo ? (String(cinfo.Elective||'').trim() === '1' || String(cinfo.Elective).toLowerCase() === 'true') : false,
        lab_id: String(r.Lab_ID || '').trim(),
        teacher_id: String(r.Teacher_ID || '').trim(),
        lab_assistant_id: String(r.Lab_Assistant_ID || '').trim(),
        isProject: cinfo ? isProjectClass(cinfo) : false
      };
    });
    const entries = rawEntries.filter(e => e.valid);
    // If none map to Class_ID (e.g., missing Class rows for a group), still render display-only
    if(entries.length === 0){
      // Prefer showing ALL in main, else show A in main, B in pair when possible
      const allRaw = rawEntries.find(e => e.group==='ALL');
      const aRaw = rawEntries.find(e => e.group==='A');
      const bRaw = rawEntries.find(e => e.group==='B');
      if(allRaw){ ensureDisplayOnlyOption(sel, allRaw.r); }
      if((aRaw || bRaw) && selB){ selB.style.display=''; ensureDisplayOnlyOption(selB, (aRaw? aRaw : bRaw).r); }
      return;
    }
    // Placement strategy:
    // 1) For electives (ALL group): if there are 2 entries, place first in main, second in pair
    // 2) For labs: Prefer placing an ALL entry into main if present.
    // 3) If A and B both present (labs), place A in main, B in pair.
    // 4) Else place the single entry in main.
    const allEntries = entries.filter(e => e.group==='ALL');
    const aEntry = entries.find(e => e.group==='A');
    const bEntry = entries.find(e => e.group==='B');
    
    // Handle multiple electives at same slot (one main, one opposite)
    if(allEntries.length >= 2){
      const firstElec = allEntries[0];
      const secondElec = allEntries[1];
      ensureOption(sel, firstElec.cid);
      sel.value = firstElec.cid;
      sel.dataset.prev = firstElec.cid;
      applyProjectStaff(sel, firstElec);
      applyLabValue(day, per, false, firstElec.lab_id);
      applyLabBlockFromAnchor(day, per, firstElec, false);
      if(firstElec.isProject){
        const span = Math.max(1, Number(firstElec.cinfo?.Periods || firstElec.r?.Periods || 1));
        applyProjectStaffToBlock(day, per, span, firstElec, false);
      }
      if(selB){
        selB.style.display = '';
        ensureOption(selB, secondElec.cid);
        selB.value = secondElec.cid;
        selB.dataset.prev = secondElec.cid;
        selB.dataset.forceShow = '1';
        applyProjectStaff(selB, secondElec);
        applyLabValue(day, per, true, secondElec.lab_id);
        applyLabBlockFromAnchor(day, per, secondElec, true);
        if(secondElec.isProject){
          const span = Math.max(1, Number(secondElec.cinfo?.Periods || secondElec.r?.Periods || 1));
          applyProjectStaffToBlock(day, per, span, secondElec, true);
        }
      }
      return;
    }
    
    // Handle single ALL entry (lab or elective)
    if(allEntries.length === 1){
      const allEntry = allEntries[0];
      ensureOption(sel, allEntry.cid);
      sel.value = allEntry.cid;
      sel.dataset.prev = allEntry.cid;
      applyProjectStaff(sel, allEntry);
      applyLabValue(day, per, false, allEntry.lab_id);
      applyLabBlockFromAnchor(day, per, allEntry, false);
      if(allEntry.isProject){
        const span = Math.max(1, Number(allEntry.cinfo?.Periods || allEntry.r?.Periods || 1));
        applyProjectStaffToBlock(day, per, span, allEntry, false);
      }
      // keep selectors enabled; no auto-disabling of lab blocks
      // If also have A or B lab at same slot, put the other into selB
      const other = aEntry || bEntry;
      if(other && selB && other.type==='lab'){
        selB.style.display = '';
        ensureOption(selB, other.cid);
        selB.value = other.cid;
        selB.dataset.prev = other.cid;
        selB.dataset.forceShow = '1';
        applyProjectStaff(selB, other);
        applyLabValue(day, per, true, other.lab_id);
        applyLabBlockFromAnchor(day, per, other, true);
        if(other.isProject){
          const span = Math.max(1, Number(other.cinfo?.Periods || other.r?.Periods || 1));
          applyProjectStaffToBlock(day, per, span, other, true);
        }
        // keep pair selectors enabled; no auto-disabling of lab blocks
      }
      return;
    }
    if(aEntry && bEntry && aEntry.type==='lab' && bEntry.type==='lab' && selB){
      // Place A in main, B in pair
      ensureOption(sel, aEntry.cid);
      sel.value = aEntry.cid;
      sel.dataset.prev = aEntry.cid;
      applyProjectStaff(sel, aEntry);
      applyLabValue(day, per, false, aEntry.lab_id);
      applyLabBlockFromAnchor(day, per, aEntry, false);
      if(aEntry.isProject){
        const span = Math.max(1, Number(aEntry.cinfo?.Periods || aEntry.r?.Periods || 1));
        applyProjectStaffToBlock(day, per, span, aEntry, false);
      }
      selB.style.display = '';
      ensureOption(selB, bEntry.cid);
      selB.value = bEntry.cid;
      selB.dataset.prev = bEntry.cid;
      selB.dataset.forceShow = '1';
      applyProjectStaff(selB, bEntry);
      applyLabValue(day, per, true, bEntry.lab_id);
      applyLabBlockFromAnchor(day, per, bEntry, true);
      if(bEntry.isProject){
        const span = Math.max(1, Number(bEntry.cinfo?.Periods || bEntry.r?.Periods || 1));
        applyProjectStaffToBlock(day, per, span, bEntry, true);
      }
      // keep both selectors enabled; no auto-disabling of lab blocks
      return;
    }
    // Fallback: place the first entry in main
    const first = entries[0];
    ensureOption(sel, first.cid);
    sel.value = first.cid;
    sel.dataset.prev = first.cid;
    applyProjectStaff(sel, first);
    applyLabValue(day, per, false, first.lab_id);
    applyLabBlockFromAnchor(day, per, first, false);
    if(first.isProject){
      const span = Math.max(1, Number(first.cinfo?.Periods || first.r?.Periods || 1));
      applyProjectStaffToBlock(day, per, span, first, false);
    }
  });
}
function renderCellOptions(day, period){
  const sel = document.getElementById(`cell_${day}_${period}`);
  if(!sel) return;
  const selectedValue = sel.value || '';
  sel.innerHTML = '';
  // Base "empty" option
  sel.add(new Option('-- Empty --', ''));
  const allOpts = (window.currentOptions || []);
  // If a lab is already selected at this slot for Group A/B, prioritize showing available labs for the other group
  let selectedLabGroup = '';
  let selectedLabCourseCode = '';
  if(selectedValue){
    const curInfo = classMap[String(selectedValue)];
    if(curInfo && String(curInfo.Course_Type||'').toLowerCase()==='lab'){
      const g = String((curInfo.Class_Group||'').trim()).toUpperCase();
      if(g && g!=='ALL') selectedLabGroup = g; // A or B
      selectedLabCourseCode = String(curInfo.Course_Code||'').trim();
    }
  }
  // Gather any DB-saved lab at this same slot for A/B groups to prevent same course pairing
  const yearNow = (document.getElementById('Academic_Year').value || '').trim();
  const deptNow = (document.getElementById('Dept').value || '').trim();
  const semNow = String(document.getElementById('Semester').value || '').trim();
  const dbOppositeCodeByGroup = {}; // {A: code, B: code}
  if(yearNow){
    for(const r of (window.routines||[])){
      if(!r) continue;
      if(!routineRowStillSelectedInGrid(r)) continue;
      if(String(r.Academic_Year||'').trim()!==yearNow) continue;
      if(String(r.Dept||'').trim()!==deptNow) continue;
      if(String(r.Semester||'').trim()!==semNow) continue;
      if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
      const g = String((r.Class_Group||'').trim()).toUpperCase();
      if(g==='A' || g==='B'){
        dbOppositeCodeByGroup[g] = String(r.Course_Code||'').trim();
      }
    }
  }
  // Also check what's currently selected in the opposite-group selector at the same slot
  const selB = document.getElementById(`cellB_${day}_${period}`);
  const selBCourseCode = (selB && selB.value) ? (classMap[String(selB.value)] ? String(classMap[String(selB.value)].Course_Code||'').trim() : '') : '';
  const oppositeGroup = selectedLabGroup==='A' ? 'B' : (selectedLabGroup==='B' ? 'A' : '');
  const opts = oppositeGroup ? [...allOpts].sort((c1, c2)=>{
    const g1 = String((c1.Class_Group||'').trim()).toUpperCase();
    const g2 = String((c2.Class_Group||'').trim()).toUpperCase();
    const isLab1 = String(c1.Course_Type||'').toLowerCase()==='lab';
    const isLab2 = String(c2.Course_Type||'').toLowerCase()==='lab';
    const p1 = (isLab1 && g1===oppositeGroup) ? 0 : 1;
    const p2 = (isLab2 && g2===oppositeGroup) ? 0 : 1;
    return p1 - p2;
  }) : allOpts;
  console.log(`[renderCellOptions Day=${day} Period=${period}] Total opts: ${opts.length}, allOpts: ${allOpts.length}, currentOptions: ${(window.currentOptions||[]).length}`);
  if(opts.length === 0){
    const noOpt = new Option('No assignments available (use Add Assignment)', '');
    noOpt.disabled = true; sel.add(noOpt);
    console.warn(`[renderCellOptions] No options available for Day=${day} Period=${period}`);
    return;
  }
  const normal = [], lowprio = [], disabled = [];
  const year = yearNow;
  const busyTeachers = computeBusyTeachersAt(year, day, period);
  const busyAssistants = computeBusyLabAssistantsAt(year, day, period);
  for(const c of opts){
    const cid = c.Class_ID;
    const tid = String(c.Primary_Teacher_ID || '');
    const type = String(c.Course_Type || '').toLowerCase();
    const optionGroup = String((c.Class_Group||'').trim()).toUpperCase();
    const grpTag = String((c.Class_Group||'').trim()).toUpperCase();
    const baseText = `${c.Course_Name} (${c.Course_Code}) - ${c.Teacher_IDs}`;
    const pairHint = (selectedLabGroup && type==='lab' && grpTag && grpTag!=='ALL' && grpTag!==selectedLabGroup) ? ` [Pair with ${selectedLabGroup}]` : '';
    let label = type==='lab' ? `LAB: ${baseText}${grpTag && grpTag!=='ALL' ? ' [Group '+grpTag+']' : ''}${pairHint}` : (grpTag && grpTag!=='ALL' ? `${baseText} [Group ${grpTag}]` : baseText);
    const optionTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
    const optionAssistant = String(c.Lab_Assistant_ID || '').trim();
    const treatAsFlexibleLab = false;
    const effectiveType = type;
    // Availability is enforced on selection so the user gets a modal message.
    const optionHasTeacherConflict = optionTeachers.some(t => busyTeachers.has(String(t)));
    if(optionHasTeacherConflict && String(selectedValue) !== String(cid)){
      const suffix = getDbBusyLabelSuffix(year, day, period, optionTeachers);
      if(type === 'lab'){
        lowprio.push({value: cid, text: label});
        continue;
      }
      lowprio.push({value: cid, text: label});
      continue;
    }
    if(SIMPLE_MODE){
      // Minimal guards: labs must fit within their configured length, and no collision with existing lab blocks or theory periods
      if(type === 'lab' && !treatAsFlexibleLab){
        const labPeriods = getLabPeriodCountForClassId(cid);
        const lastStart = 7 - labPeriods + 1;
        if(period > lastStart){
          disabled.push({value: cid, text: label + ` (lab starts only at period 1-${lastStart})`});
        } else if(optionAssistant && busyAssistants.has(optionAssistant) && String(selectedValue) !== String(cid)){
          normal.push({value: cid, text: label});
        } else if((typeof window.wouldCollideWithExistingLabBlock==='function') ? window.wouldCollideWithExistingLabBlock(day, period, optionTeachers, cid) : false){
          normal.push({value: cid, text: label});
        } else {
          normal.push({value: cid, text: label});
        }
      } else if(effectiveType === 'theory'){
        if((typeof window.wouldCollideWithTheoryPeriod==='function') ? window.wouldCollideWithTheoryPeriod(day, period, optionTeachers, cid) : false){
          lowprio.push({value: cid, text: label});
        } else {
          normal.push({value: cid, text: label});
        }
      } else {
        normal.push({value: cid, text: label});
      }
      continue;
    }
    // Disable theory course only when its configured remaining period count is 0.
    if(type === 'theory' && getTheoryRemainingForCourse(c) <= 0 && String(selectedValue) !== String(cid)){
      disabled.push({value: cid, text: label + ' (no periods remaining)'});
      continue;
    }
    // For lab options: ensure all configured lab periods are free and enforce different course for the other group at this slot
    if(type === 'lab' && !treatAsFlexibleLab){
      // Prevent assigning the same lab course again in the week for the same group (only for A/B groups)
      if(optionGroup === 'A' || optionGroup === 'B'){
        const gridCheck = isLabCourseAlreadyPlaced(c.Course_Code, null, day, optionGroup, day, period);
        const dbCheck = dbLabCourseAlreadyPlaced(year, c.Course_Code, day, optionGroup, day, period);
        if(gridCheck || dbCheck){
          disabled.push({value: cid, text: label + ' (lab already placed for this group this week)'});
          continue;
        }
      }
      // Enforce different lab course for the opposite group at this slot
      const otherGroup = optionGroup==='A' ? 'B' : (optionGroup==='B' ? 'A' : '');
      let sameAsOpposite = false;
      if(otherGroup){
        const dbOppCode = dbOppositeCodeByGroup[otherGroup] || '';
        if(dbOppCode && String(dbOppCode) === String(c.Course_Code)) sameAsOpposite = true;
        if(!dbOppCode && selectedLabGroup && selectedLabCourseCode && selectedLabGroup===otherGroup && String(selectedLabCourseCode)===String(c.Course_Code)) sameAsOpposite = true;
      }
      if(sameAsOpposite && String(selectedValue) !== String(cid)){
        disabled.push({value: cid, text: label + ' (opposite group taking this course at this slot)'});
        continue;
      }
      // Also prevent same lab course if it's already in the opposite-group selector at this same slot
      if(selBCourseCode && String(selBCourseCode) === String(c.Course_Code) && String(selectedValue) !== String(cid)){
        disabled.push({value: cid, text: label + ' (opposite group already assigned)'});
        continue;
      }
      const labPeriods = getLabPeriodCountForClassId(cid);
      const lastStart = 7 - labPeriods + 1;
      if(period > lastStart){
        disabled.push({value: cid, text: label + ` (lab starts only at period 1-${lastStart})`});
        continue;
      }
      if(optionAssistant && busyAssistants.has(optionAssistant) && String(selectedValue) !== String(cid)){
        normal.push({value: cid, text: label});
        continue;
      }
      let blockLab = false;
      let busyConflictPeriod = 0;
      let assistantConflictPeriod = 0;
      // Current-period teacher conflicts are shown as selection-time messages for labs.
      // next 3 periods
      for(let k=1; k<labPeriods && !blockLab; k++){
        const nextSel = document.getElementById(`cell_${day}_${period+k}`);
        // If a lab is already placed for the opposite group at this slot, allow concurrent opposite-group lab despite local occupancy
        const isOppositeGroupLab = selectedLabGroup && optionGroup && optionGroup!==selectedLabGroup && optionGroup!=='ALL';
        if(nextSel && nextSel.value && String(nextSel.value) !== String(cid) && !isOppositeGroupLab) { blockLab = true; break; }
        const dbBusyNext = computeDbBusyTeachersAt(year, day, period+k);
        if(optionTeachers.some(t => dbBusyNext.has(String(t)))){ blockLab = true; busyConflictPeriod = period + k; break; }
        if(optionAssistant){
          const busyAssistantsNext = computeBusyLabAssistantsAt(year, day, period+k);
          if(busyAssistantsNext.has(optionAssistant)){ blockLab = true; assistantConflictPeriod = period + k; break; }
        }
      }
      if(blockLab && String(selectedValue) !== String(cid)){
        if(assistantConflictPeriod){
          normal.push({value: cid, text: label});
        } else {
          const suffix = getDbBusyLabelSuffix(year, day, busyConflictPeriod || period, optionTeachers, ` (${teacherIdsLabel(optionTeachers)} busy during lab block)`);
          disabled.push({value: cid, text: label});
        }
        continue;
      }
      // Disallow selecting a second lab for any of the option's teachers on the same day
      const optTeacherIds = optionTeachers;
      const labDayCheckKey = {
        year: year,
        dept: String(c.Dept||'').trim(),
        sem: String(c.Semester||'').trim(),
        group: String(c.Class_Group||'').trim(),
        code: String(c.Course_Code||'').trim(),
        type: String(c.Course_Type||'').trim(),
        periods: labPeriods,
        startPeriod: period
      };
      if(teacherHasDisallowedLabOnDay(day, optTeacherIds, cid, labDayCheckKey)){
        disabled.push({value: cid, text: label + ` (${teacherIdsLabel(optTeacherIds)} already has a lab today)`});
        continue;
      }
    } else if(tid){
      const runLen = computeRunIfSelect(day, period, tid);
      if(runLen >= 2){
        const warnTag = runLen >= 3 ? ` (${runLen} in a row)` : ' (2 in a row)';
        label += warnTag;
        lowprio.push({value: cid, text: label});
        continue;
      }
    }
    // labs or runLen 1
    normal.push({value: cid, text: label});
  }
  const addOptions = (arr) => { arr.forEach(o=> sel.add(new Option(o.text, o.value))); };
  addOptions(normal);
  addOptions(lowprio);
  disabled.forEach(o=>{ const opt = new Option(o.text, o.value); opt.disabled = true; sel.add(opt); });
  // restore previous selection if present
  if(selectedValue){ sel.value = selectedValue; }
}
function updateRowOptionStates(day){
  for(let p=1; p<=7; p++){
    renderCellOptions(day, p);
    renderPairOptions(day, p);
    syncLabSelectForCell(day, p, false);
    syncLabSelectForCell(day, p, true);
  }
}

// Refresh routines snapshot from DB so deletions/changes reflect without page reload
async function refreshRoutinesFromDB(options){
  const opts = options || {};
  const shouldApplyExisting = opts.applyExisting !== false;
  const shouldRefreshOptions = opts.refreshOptions !== false;
  const year = (document.getElementById('Academic_Year').value||'').trim();
  const status = document.getElementById('refreshStatus');
  if(!year){
    showModalAlert('Please enter Academic Year to refresh DB status.');
    return;
  }
  try{
    if(status){ status.textContent = 'Refreshing from database...'; }
    const resp = await fetch('get_routines.php?for=clash&year='+encodeURIComponent(year), { cache: 'no-store' });
    if(!resp.ok){ throw new Error('HTTP '+resp.status); }
    const data = await resp.json();
    window.routines = Array.isArray(data) ? data : [];
    resetDbBusyDetailsCache();
    // Re-apply DB selections into the grid for current scope unless the caller
    // is validating a tentative selection that has not been accepted yet.
    if(shouldApplyExisting){
      applyExistingFromDb();
    }
    if(shouldRefreshOptions){
      for(let d=1; d<=6; d++){ updateRowOptionStates(d); }
    }
    if(status){ status.textContent = 'DB status refreshed at '+ new Date().toLocaleTimeString(); }
  }catch(err){
    console.error('Failed to refresh routines', err);
    if(status){ status.textContent = 'Failed to refresh: '+ (err && err.message ? err.message : String(err)); }
    showModalAlert('Failed to refresh from DB.');
  }
}

// Resize the grid to use vertical space: distribute available height across rows
function resizeGrid(){
  const table = document.querySelector('table');
  if(!table) return;
  const actions = document.querySelector('.actions');
  const viewport = window.innerHeight || document.documentElement.clientHeight;
  const rect = table.getBoundingClientRect();
  const tableTop = rect.top;
  const actionsH = actions ? actions.offsetHeight : 0;
  const navH = 0;
  const bottomMargin = 24; // padding/margins buffer
  let available = viewport - tableTop - actionsH - navH - bottomMargin;
  if(available < 300) available = 300; // minimum usable height
  table.style.height = available + 'px';

  const thead = table.tHead;
  const tbody = table.tBodies && table.tBodies[0];
  if(!tbody) return;
  const headH = thead ? thead.offsetHeight : 0;
  const rows = tbody.rows.length || 1;
  const rowH = Math.max(48, Math.floor((available - headH) / rows));
  for(let r=0; r<rows; r++){
    const tr = tbody.rows[r];
    for(let c=0; c<tr.cells.length; c++){
      const cell = tr.cells[c];
      cell.style.height = rowH + 'px';
      const sel = cell.querySelector('select.cell-select');
      if(sel){ sel.style.height = '100%'; }
    }
  }
}

window.addEventListener('load', resizeGrid);
window.addEventListener('resize', resizeGrid);
// Ensure Semester is enabled on page load (populate options even if no Dept selected)
window.addEventListener('load', () => {
  const deptSel = document.getElementById('Dept');
  const semSel = document.getElementById('Semester');
  if (deptSel && USER_SCOPE_DEPT && !IS_BSHU_DEPT_MAKER) {
    const match = Array.from(deptSel.options).find(opt => opt.value && opt.value.toLowerCase().trim() === USER_SCOPE_DEPT);
    if (match) {
      deptSel.value = match.value;
    }
    deptSel.dataset.locked = '1';
    deptSel.addEventListener('change', () => {
      const locked = Array.from(deptSel.options).find(opt => opt.value && opt.value.toLowerCase().trim() === USER_SCOPE_DEPT);
      if (locked) {
        deptSel.value = locked.value;
      }
    });
  }
  if(deptSel && semSel){
    onDeptChange();
  }
  initExitGuard();
  if(Array.isArray(ROUTINE_SAVE_ERRORS) && ROUTINE_SAVE_ERRORS.length){
    if(ROUTINE_SAVE_ERRORS.length === 1){
      showModalAlert(String(ROUTINE_SAVE_ERRORS[0] || ''), 'Save Issue');
    } else {
      const lines = ROUTINE_SAVE_ERRORS.map(e => `- ${e}`);
      const msg = (ROUTINE_SAVE_SUMMARY ? `${ROUTINE_SAVE_SUMMARY}\n` : '') + 'Some issues:\n' + lines.join('\n');
      showModalAlert(msg, 'Save Issues');
    }
  }
});
</script>
<script>
// Override: include Group A/B courses in dropdowns alongside ALL
(() => {
  window.populateCells = function(dept, sem, grp, year){
    const d = (dept||'').trim();
    const y = (year||'').trim();
    const cls = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
    const matchesYear = (c) => {
      const cy = String((c.Academic_Year||'')).trim();
      if(!y) return true;         // no year typed: keep everything
      if(!cy) return true;        // class has empty year: keep it
      return cy === y;            // otherwise require exact match
    };
    const dLower = d.toLowerCase();
    let all = cls.filter(c=> String((c.Dept||'').trim()).toLowerCase()===dLower && String(c.Semester)===String(sem) && String((c.Class_Group||'').trim()).toUpperCase()==='ALL' && matchesYear(c));
    let others = cls.filter(c=> String((c.Dept||'').trim()).toLowerCase()===dLower && String(c.Semester)===String(sem) && String((c.Class_Group||'').trim()).toUpperCase()!=='ALL' && matchesYear(c));
    const specials = Object.keys(SPECIAL_CLASSES).map(code => {
      const info = ensureSpecialClassInMap(code);
      info.Dept = d;
      info.Semester = sem;
      info.Academic_Year = y;
      return info;
    });
    // Keep semester filter strict; no fallback to other semesters
    window.currentOptions = { all, others, specials };
    const info = document.getElementById('assignmentsInfo');
    if(info){ info.textContent = `Available assignments: ALL=${all.length}, A/B=${others.length}, Special=${specials.length}`; }
    const list = document.getElementById('assignmentsList');
    if(list){
      list.innerHTML = '';
      if((all.length + others.length) === 0){
        const li = document.createElement('li'); li.textContent = 'No assignments available. Use "Add Assignment" to create some.'; list.appendChild(li);
      }
    }
    // Render grid directly using the merged options to avoid losing options to the original populate
    for(let dIdx=1; dIdx<=6; dIdx++){
      for(let pIdx=1; pIdx<=7; pIdx++){
        renderCellOptions(dIdx, pIdx);
        renderPairOptions(dIdx, pIdx);
      }
    }
    applyExistingFromDb();
    attachCellHandlers();
    for(let dIdx=1; dIdx<=6; dIdx++){ updateRowOptionStates(dIdx); }
    for(let dIdx=1; dIdx<=6; dIdx++){
      for(let pIdx=1; pIdx<=7; pIdx++){
        renderPairOptions(dIdx, pIdx);
      }
    }
  };

  window.renderCellOptions = function(day, period){
    const sel = document.getElementById(`cell_${day}_${period}`);
    if(!sel) return;
    const selectedValue = sel.value || '';
    sel.innerHTML = '';
    sel.add(new Option('-- Empty --', ''));

    const pack = window.currentOptions || { all: [], others: [], specials: [] };
    const all = Array.isArray(pack.all) ? pack.all : [];
    const others = Array.isArray(pack.others) ? pack.others : [];
    const specials = Array.isArray(pack.specials) ? pack.specials : [];
    const year = (document.getElementById('Academic_Year')?.value || '').trim();
    const busyTeachers = (typeof window.computeBusyTeachersAt === 'function') ? window.computeBusyTeachersAt(year, day, period) : new Set();

    const addOpt = (text, value, disabled=false, titleText='') => {
      const opt = new Option(text, value);
      if(titleText){ opt.title = titleText; }
      if(disabled) opt.disabled = true;
      sel.add(opt);
    };

    // Helper: check if same lab course already placed in week (current grid or DB)
    // Build a local Class_ID -> class info map from available classes
    const clsArray = Array.isArray(window.classes) ? window.classes : (Array.isArray(classes) ? classes : []);
    const localMap = (() => { const m={}; clsArray.forEach(c=>{ m[String(c.Class_ID)] = c; }); return m; })();

    const labAlreadyPlacedForGroup = (courseCode, groupTag) => {
      const code = String(courseCode||'').trim();
      const grp = String(groupTag||'').trim().toUpperCase();
      if(!code || !grp) return false;
      // Check current grid only, scoped by the course's group (ALL, A, B, etc.)
      for(let d=1; d<=6; d++){
        for(let p=1; p<=7; p++){
          const s = document.getElementById(`cell_${d}_${p}`);
          if(!s || !s.value) continue;
          const cinfo = localMap[String(s.value)] || null;
          if(!cinfo) continue;
          const isLab = String(cinfo.Course_Type||'').toLowerCase()==='lab';
          const sameCourse = String(cinfo.Course_Code||'').trim() === code;
          const sameGroup = String((cinfo.Class_Group||'').trim()).toUpperCase() === grp;
          if(isLab && sameCourse && sameGroup){
            // Found any placement; anchor detection not required for disabling
            return true;
          }
        }
      }
      return false;
    };

    // Detect if this slot currently has a lab selected for a specific group (A/B)
    let selectedLabGroup = '';
    let selectedLabCourseCode = '';
    if(selectedValue){
      const curInfo = classMap[String(selectedValue)];
      if(curInfo && String(curInfo.Course_Type||'').toLowerCase()==='lab'){
        const g = String((curInfo.Class_Group||'').trim()).toUpperCase();
        if(g && g!=='ALL') selectedLabGroup = g; // A or B
        selectedLabCourseCode = String(curInfo.Course_Code||'').trim();
      }
    }
    // From DB at this exact slot, collect A/B lab course codes to enforce different-course pairing
    const dbOppositeCodeByGroup = {};
    if(year){
      for(const r of (window.routines||[])){
        if(!r) continue;
        if(!routineRowStillSelectedInGrid(r)) continue;
        if(String(r.Academic_Year||'').trim()!==year) continue;
        if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
        const g = String((r.Class_Group||'').trim()).toUpperCase();
        if(g==='A' || g==='B'){
          dbOppositeCodeByGroup[g] = String(r.Course_Code||'').trim();
        }
      }
    }

    // Render ALL group (selectable, with constraint checks)
    if(Array.isArray(all) && all.length){
      for(const c of all){
        const cid = String(c.Class_ID);
        const teacherIds = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
        const courseType = String(c.Course_Type||'').toLowerCase();
        const grpTag = String((c.Class_Group||'').trim()).toUpperCase();
        const textBase = `${c.Course_Name} (${c.Course_Code}) — ${c.Teacher_Names || ''}`.trim();
        if(courseType === 'theory'){
          const remaining = (typeof window.getTheoryRemainingForCourse==='function') ? window.getTheoryRemainingForCourse(c) : getTheoryRemainingForCourse(c);
          if(remaining <= 0 && String(selectedValue) !== String(cid)){
            addOpt(`${textBase} [no periods remaining]`, cid, true);
            continue;
          }
        }
        let label = courseType==='lab' ? `LAB: ${textBase}` : textBase;
        // Block labs starting after their configured last start period, check for collisions with existing lab blocks or theory periods
        let disabled = false;
        if(courseType==='lab'){
          const labPeriods = getLabPeriodCountForClassId(cid);
          const lastStart = 7 - labPeriods + 1;
          disabled = period > lastStart;
        }
        let busySuffix = '';
        if(!disabled && courseType==='lab'){
          const optionTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
          if(optionTeachers.some(t => busyTeachers.has(String(t)))){
          }
          if(!disabled && (typeof window.wouldCollideWithExistingLabBlock==='function') && window.wouldCollideWithExistingLabBlock(day, period, optionTeachers, cid)){
          }
          if(!disabled && (typeof window.wouldLabCollideWithExistingLab==='function') && window.wouldLabCollideWithExistingLab(day, period, optionTeachers, cid)){
          }
          if(!disabled && (typeof window.isLabCourseAlreadyInWeek==='function') && window.isLabCourseAlreadyInWeek(c.Course_Code, c.Class_Group, null)){
            disabled = true;
          }
        }
        if(!disabled && courseType==='theory'){
          const optionTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
          if((typeof window.wouldCollideWithTheoryPeriod==='function') && window.wouldCollideWithTheoryPeriod(day, period, optionTeachers, cid)){
          }
        }
        if(courseType==='lab' && (grpTag==='A' || grpTag==='B')){
          const oppGroup = grpTag==='A' ? 'B' : 'A';
          const oppSel = document.getElementById(`cellB_${day}_${period}`);
          const oppCode = oppSel && oppSel.value ? (classMap[String(oppSel.value)] ? String(classMap[String(oppSel.value)].Course_Code||'').trim() : '') : '';
          if(oppCode && String(oppCode) === String(c.Course_Code)){
            disabled = true;
            label += ' [other group differs]';
          }
          const yearNow = (document.getElementById('Academic_Year')?.value || '').trim();
          const deptNow = (document.getElementById('Dept')?.value || '').trim();
          const semNow = String(document.getElementById('Semester')?.value || '').trim();
          if(!disabled && yearNow){
            for(const r of (window.routines||[])){
              if(!r) continue;
              if(!routineRowStillSelectedInGrid(r)) continue;
              if(String(r.Academic_Year||'').trim()!==yearNow) continue;
              if(String(r.Dept||'').trim()!==deptNow) continue;
              if(String(r.Semester||'').trim()!==semNow) continue;
              if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
              const rGroup = String((r.Class_Group||'').trim()).toUpperCase();
              if((rGroup==='A' || rGroup==='B') && rGroup===oppGroup && String(r.Course_Code||'').trim()===String(c.Course_Code)){
                disabled = true; label += ' [other group in DB]'; break;
              }
            }
          }
        }
        const finalLabel = (disabled && busySuffix) ? `${label}${busySuffix}` : (disabled && courseType==='lab' ? `${label} [start 1-${Math.max(1, 7 - getLabPeriodCountForClassId(cid) + 1)}]` : label);
        addOpt(finalLabel, cid, disabled);
      }
    }

    // Render special classes (teacher optional, max once per Dept + Semester)
    if(Array.isArray(specials) && specials.length){
      for(const s of specials){
        const code = normalizeSpecialCode(s.Course_Code);
        const cid = specialClassId(code);
        const alreadyPlaced = countSpecialCourseAssigned(code, day, period);
        const disabled = alreadyPlaced >= 1 && String(selectedValue) !== String(cid);
        const label = `SPECIAL: ${s.Course_Name} (${code})` + (disabled ? ' [already used in this Dept/Sem]' : ' [1 period, main cell]');
        addOpt(label, cid, disabled, 'Courses like project, engineering drawing, etc');
      }
    }

    // Render A/B group (selectable, labeled, with constraints)
    if(Array.isArray(others) && others.length){
      // If a lab is already selected at this slot for Group A/B, prioritize showing available labs for the other group
      const oppositeGroup = selectedLabGroup==='A' ? 'B' : (selectedLabGroup==='B' ? 'A' : '');
      const ordered = oppositeGroup ? [...others].sort((c1, c2)=>{
        const g1 = String((c1.Class_Group||'').trim()).toUpperCase();
        const g2 = String((c2.Class_Group||'').trim()).toUpperCase();
        const isLab1 = String(c1.Course_Type||'').toLowerCase()==='lab';
        const isLab2 = String(c2.Course_Type||'').toLowerCase()==='lab';
        const p1 = (isLab1 && g1===oppositeGroup) ? 0 : 1;
        const p2 = (isLab2 && g2===oppositeGroup) ? 0 : 1;
        return p1 - p2;
      }) : others;
      for(const c of ordered){
        const cid = String(c.Class_ID);
        const teacherIds = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
        const courseType = String(c.Course_Type||'').toLowerCase();
        const grpTag = String((c.Class_Group||'').trim()).toUpperCase();
        const textBase = `${c.Course_Name} (${c.Course_Code}) — ${c.Teacher_Names || ''}`.trim();
        const pairHint = (selectedLabGroup && courseType==='lab' && grpTag!==selectedLabGroup) ? ` [Pair with ${selectedLabGroup}]` : '';
        let label = courseType==='lab' ? `LAB: ${textBase} [Group ${grpTag}]${pairHint}` : `${textBase} [Group ${grpTag}]`;
        if(courseType === 'theory'){
          const remaining = (typeof window.getTheoryRemainingForCourse==='function') ? window.getTheoryRemainingForCourse(c) : getTheoryRemainingForCourse(c);
          if(remaining <= 0 && String(selectedValue) !== String(cid)){
            addOpt(`${label} [no periods remaining]`, cid, true);
            continue;
          }
        }
        // Block labs starting after their configured last start period, check for collisions with existing lab blocks or theory periods
        let disabled = false;
        if(courseType==='lab'){
          const labPeriods = getLabPeriodCountForClassId(cid);
          const lastStart = 7 - labPeriods + 1;
          disabled = period > lastStart;
        }
        let busySuffix = '';
        if(!disabled && courseType==='lab'){
          const optionTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
          if(optionTeachers.some(t => busyTeachers.has(String(t)))){
          }
          if(!disabled && (typeof window.wouldCollideWithExistingLabBlock==='function') && window.wouldCollideWithExistingLabBlock(day, period, optionTeachers, cid)){
          }
          if(!disabled && (typeof window.wouldLabCollideWithExistingLab==='function') && window.wouldLabCollideWithExistingLab(day, period, optionTeachers, cid)){
          }
          if(!disabled && (typeof window.isLabCourseAlreadyInWeek==='function') && window.isLabCourseAlreadyInWeek(c.Course_Code, c.Class_Group, null)){
            disabled = true;
            label += ' (lab already in week for ' + c.Class_Group + ')';
          }
        }
        if(!disabled && courseType==='theory'){
          const optionTeachers = (typeof window.getTeacherIdsForClassId==='function') ? window.getTeacherIdsForClassId(cid) : [];
          if((typeof window.wouldCollideWithTheoryPeriod==='function') && window.wouldCollideWithTheoryPeriod(day, period, optionTeachers, cid)){
          }
        }
        if(courseType==='lab' && (grpTag==='A' || grpTag==='B')){
          const oppGroup = grpTag==='A' ? 'B' : 'A';
          const oppSel = document.getElementById(`cellB_${day}_${period}`);
          const oppCode = oppSel && oppSel.value ? (classMap[String(oppSel.value)] ? String(classMap[String(oppSel.value)].Course_Code||'').trim() : '') : '';
          if(oppCode && String(oppCode) === String(c.Course_Code)){
            disabled = true;
            label += ' [other group differs]';
          }
          const yearNow = (document.getElementById('Academic_Year')?.value || '').trim();
          const deptNow = (document.getElementById('Dept')?.value || '').trim();
          const semNow = String(document.getElementById('Semester')?.value || '').trim();
          if(!disabled && yearNow){
            for(const r of (window.routines||[])){
              if(!r) continue;
              if(!routineRowStillSelectedInGrid(r)) continue;
              if(String(r.Academic_Year||'').trim()!==yearNow) continue;
              if(String(r.Dept||'').trim()!==deptNow) continue;
              if(String(r.Semester||'').trim()!==semNow) continue;
              if(Number(r.Class_Day)!==Number(day) || Number(r.Class_Period)!==Number(period)) continue;
              const rGroup = String((r.Class_Group||'').trim()).toUpperCase();
              if((rGroup==='A' || rGroup==='B') && rGroup===oppGroup && String(r.Course_Code||'').trim()===String(c.Course_Code)){
                disabled = true; label += ' [other group in DB]'; break;
              }
            }
          }
        }
        const finalLabel = (disabled && busySuffix) ? `${label}${busySuffix}` : (disabled && courseType==='lab' && period>4 ? `${label} [start 1-4]` : label);
        addOpt(finalLabel, cid, disabled);
      }
    }

    if(selectedValue){ sel.value = selectedValue; }
  };
})();
</script>
</body>
</html>


