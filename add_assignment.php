<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu') {
  http_response_code(403);
  echo 'Access denied: BSHU routine maker does not assign courses.';
  exit;
}
// add_assignment.php
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "routine";
$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) { die("Connection failed: " . $conn->connect_error); }

// Fetch distinct departments, courses, teachers, classes
$departments = [];
$res = $conn->query("SELECT DISTINCT Dept FROM Course ORDER BY Dept");
while($row = $res->fetch_assoc()) { $departments[] = $row['Dept']; }
$res->close();

if ($role === ROLE_DEPT_MAKER) {
  $departments = array_values(array_filter($departments, function ($item) use ($deptScope) {
    return strtolower(trim($item)) === strtolower(trim($deptScope));
  }));
}

// Preload data for client-side filtering
$courses = [];
$res = $conn->query("SELECT Course_Code, Course_Name, Dept, Semester, Elective, Course_Type, Periods
                     FROM Course
                     WHERE UPPER(TRIM(Course_Code)) NOT IN ('MAR','MOOCS','LIBRARY','EXTRA_CURRICULAR','SPORTS','REMEDIAL','MENTORING')
                     ORDER BY Dept, Semester, Course_Name");
while($row = $res->fetch_assoc()) { $courses[] = $row; }
$res->close();

$classes = [];
$res = $conn->query("SELECT Dept, Semester, Class_Group FROM Batch ORDER BY Dept, Semester, Class_Group");
while($row = $res->fetch_assoc()) { $classes[] = $row; }
$res->close();

$teachers = [];
$res = $conn->query("SELECT Teacher_ID, Teacher_Name, Dept FROM Teacher ORDER BY Dept, Teacher_Name");
while($row = $res->fetch_assoc()) { $teachers[] = $row; }
$res->close();

$labAssistants = [];
$res = $conn->query("SELECT Lab_Assistant_ID, Lab_Assistant_Name, Dept FROM Lab_Assistant ORDER BY Dept, Lab_Assistant_Name");
while($row = $res->fetch_assoc()) { $labAssistants[] = $row; }
$res->close();

$labs = [];
$res = $conn->query("SELECT Lab_ID, Lab_Name, Dept FROM Lab ORDER BY Dept, Lab_Name");
if($res){
  while($row = $res->fetch_assoc()) { $labs[] = $row; }
  $res->close();
}

$labLoadSummary = [];
$sqlLabLoad = "SELECT x.Teacher_ID, x.Semester, x.Academic_Year, COUNT(*) AS Lab_Count
               FROM (
                 SELECT DISTINCT c.Class_ID, c.Teacher_ID, c.Semester, c.Academic_Year
                 FROM Class c
                 JOIN Course co ON co.Course_Code=c.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(c.Dept))
                 WHERE LOWER(TRIM(co.Course_Type)) IN ('lab','custom_special')

                 UNION

                 SELECT DISTINCT c2.Class_ID, ct.Teacher_ID, c2.Semester, c2.Academic_Year
                 FROM Class_Teacher ct
                 JOIN Class c2 ON c2.Class_ID = ct.Class_ID
                 JOIN Course co2 ON co2.Course_Code=c2.Course_Code AND LOWER(TRIM(co2.Dept))=LOWER(TRIM(c2.Dept))
                 WHERE LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
               ) x
               GROUP BY x.Teacher_ID, x.Semester, x.Academic_Year";
$res = $conn->query($sqlLabLoad);
if($res){
  while($row = $res->fetch_assoc()) { $labLoadSummary[] = $row; }
  $res->close();
}

$theoryLoadSummary = [];
$sqlTheoryLoad = "SELECT x.Teacher_ID, x.Semester, x.Academic_Year, COUNT(*) AS Theory_Count
                 FROM (
                   SELECT DISTINCT c.Class_ID, c.Teacher_ID, c.Semester, c.Academic_Year
                   FROM Class c
                   JOIN Course co ON co.Course_Code=c.Course_Code AND LOWER(TRIM(co.Dept))=LOWER(TRIM(c.Dept))
                   WHERE (
                     LOWER(TRIM(co.Course_Type)) IN ('theory','elective_theory')
                     OR (co.Elective = 1 AND LOWER(TRIM(co.Course_Type)) NOT IN ('lab','custom_special'))
                   )

                   UNION

                   SELECT DISTINCT c2.Class_ID, ct.Teacher_ID, c2.Semester, c2.Academic_Year
                   FROM Class_Teacher ct
                   JOIN Class c2 ON c2.Class_ID = ct.Class_ID
                   JOIN Course co2 ON co2.Course_Code=c2.Course_Code AND LOWER(TRIM(co2.Dept))=LOWER(TRIM(c2.Dept))
                   WHERE (
                     LOWER(TRIM(co2.Course_Type)) IN ('theory','elective_theory')
                     OR (co2.Elective = 1 AND LOWER(TRIM(co2.Course_Type)) NOT IN ('lab','custom_special'))
                   )
                 ) x
                 GROUP BY x.Teacher_ID, x.Semester, x.Academic_Year";
$res = $conn->query($sqlTheoryLoad);
if($res){
  while($row = $res->fetch_assoc()) { $theoryLoadSummary[] = $row; }
  $res->close();
}

$classAssignments = [];
$res = $conn->query("SELECT Course_Code, Dept, Semester, Class_Group, Academic_Year FROM Class");
if($res){
  while($row = $res->fetch_assoc()) { $classAssignments[] = $row; }
  $res->close();
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Assignment - Routine Management</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
    <style>
        /* Specific tweaks for the wider Assignment form layout */
        .form-shell { max-width: 700px; margin: 0 auto; }
        
        .grid-row { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); 
            gap: 20px; 
            margin-bottom: 20px; 
        }
        
        /* Modal specific styling (keeping existing logic but updating visuals) */
        .app-modal-backdrop { position:fixed; inset:0; background:rgba(15, 23, 42, 0.6); display:none; align-items:center; justify-content:center; z-index:9999; }
        .app-modal-backdrop.open { display:flex; }
        .app-modal { background:var(--card-bg); border-radius:var(--radius-lg); max-width:400px; width:calc(100% - 32px); box-shadow:0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); overflow:hidden; border: 1px solid var(--border-color); }
        .app-modal-header { padding:16px 20px; border-bottom:1px solid var(--border-color); font-weight:600; font-size:1.1rem; color:var(--text-main); }
        .app-modal-body { padding:20px; font-size:0.95rem; line-height:1.5; color:var(--text-main); white-space:pre-wrap; }
        .app-modal-actions { padding:16px 20px; display:flex; justify-content:flex-end; gap:12px; background-color: var(--primary-light); border-top: 1px solid var(--border-color); }
        
        .app-modal-btn { border:1px solid var(--border-color); background:#ffffff; border-radius:var(--radius-md); padding:8px 16px; font-size:0.9rem; font-weight: 500; cursor:pointer; color: var(--text-main); transition: all 0.2s ease;}
        .app-modal-btn:hover { background: #f1f5f9; }
        .app-modal-btn.primary { background:var(--primary-color); color:#fff; border-color:var(--primary-color); }
        .app-modal-btn.primary:hover { background:var(--primary-hover); }

        .search-input { margin-bottom: 8px; }
    </style>
</head>
<body>
<?php app_topbar('Add Assignment'); ?>

<div class="container">
    <div class="form-shell">
        
        <div class="card form-card">
            <div class="card-header">
                <h2>Assign Course to Faculty</h2>
                <p>Link a specific course with teachers, classes, and lab requirements.</p>
            </div>

            <form id="assignmentForm" action="process_assignment.php" method="post">
                <?php if ($role === ROLE_DEPT_MAKER): ?>
                    <input type="hidden" name="Dept" value="<?php echo htmlspecialchars((string)$deptScope); ?>">
                <?php endif; ?>
                
                <div class="grid-row">
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="Academic_Year">Academic Year</label>
                        <input type="text" id="Academic_Year" name="Academic_Year" placeholder="e.g., 2024-25" required>
                    </div>
                    
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="dept">Department</label>
                        <select id="dept" name="Dept" required onchange="filterDept()" <?php echo ($role === ROLE_DEPT_MAKER) ? 'disabled' : ''; ?>>
                            <option value="">Select Dept</option>
                            <?php foreach($departments as $d): ?>
                                <option value="<?php echo htmlspecialchars($d); ?>" <?php echo ($role === ROLE_DEPT_MAKER && strtolower(trim($d)) === strtolower((string)$deptScope)) ? 'selected' : ''; ?>><?php echo htmlspecialchars($d); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="semester">Semester</label>
                        <select id="semester" name="Semester" required onchange="filterSemester()" disabled>
                            <option value="">Select Semester</option>
                        </select>
                    </div>
                </div>

                <div class="grid-row">
                    <div class="form-group">
                        <label for="course">Course</label>
                        <select id="course" name="Course_Code" required disabled onchange="filterCourse()">
                            <option value="">Select Course</option>
                        </select>
                        <div class="form-note" id="courseInfo" style="margin-top:4px;"></div>
                    </div>
                    
                    <div class="form-group">
                        <label for="class">Class Group</label>
                        <select id="class" name="Class_Group" required disabled onchange="onClassGroupChange()">
                            <option value="">Select Class</option>
                        </select>
                        <div class="form-note" id="classInfo" style="margin-top:4px;"></div>
                    </div>
                </div>

                <div class="form-group">
                    <label for="teacher">Teacher(s)</label>
                    <input type="text" id="teacherSearch" class="search-input" placeholder="Type to filter teachers" disabled oninput="filterTeacherList()">
                    <select id="teacher" name="Teacher_ID[]" required disabled>
                        <option value="">Select Teacher</option>
                    </select>
                    <div class="form-note" id="teacherInfo" style="margin-top:4px;"></div>
                </div>

                <div class="form-group" id="labAssistantWrap" style="display:none;">
                    <label for="lab_assistant">Lab Assistant</label>
                    <input type="text" id="labAssistantSearch" class="search-input" placeholder="Type to filter lab assistants" disabled oninput="filterLabAssistantList()">
                    <select id="lab_assistant" name="Lab_Assistant_ID" disabled>
                        <option value="">Select Lab Assistant</option>
                    </select>
                    <div class="form-note" id="labAssistantInfo" style="margin-top:4px;"></div>
                </div>

                <div class="form-group" id="labsWrap" style="display:none;">
                    <label for="labs">Allowed Labs</label>
                    <input type="text" id="labSearch" class="search-input" placeholder="Type to filter labs" disabled oninput="filterLabList()">
                    <select id="labs" name="Lab_IDs[]" multiple disabled class="multi-select">
                        <option value="">Select Lab(s)</option>
                    </select>
                    <div class="form-note" id="labInfo" style="margin-top:4px;"></div>
                </div>
                
                <div class="form-actions">
                    <button type="submit" class="btn-primary">Assign Course</button>
                </div>
                
                <input type="hidden" id="Primary_Teacher_ID" name="Primary_Teacher_ID" value="">
            </form>
        </div>
    </div>
</div>

<div id="appModalBackdrop" class="app-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="appModalTitle" aria-describedby="appModalMessage">
  <div class="app-modal">
    <div id="appModalTitle" class="app-modal-header">Alert</div>
    <div id="appModalMessage" class="app-modal-body"></div>
    <div class="app-modal-actions">
      <button type="button" id="appModalCancel" class="app-modal-btn" style="display:none;">Cancel</button>
      <button type="button" id="appModalOk" class="app-modal-btn primary">OK</button>
    </div>
  </div>
</div>

<script>
const courses = <?php echo json_encode($courses); ?>;
const classes = <?php echo json_encode($classes); ?>;
const teachers = <?php echo json_encode($teachers); ?>;
const labAssistants = <?php echo json_encode($labAssistants); ?>;
const labs = <?php echo json_encode($labs); ?>;
const labLoadSummary = <?php echo json_encode($labLoadSummary); ?>;
const theoryLoadSummary = <?php echo json_encode($theoryLoadSummary); ?>;
const classAssignments = <?php echo json_encode($classAssignments); ?>;
const USER_ROLE = <?php echo json_encode($role); ?>;
let currentTeacherPool = [];
let currentLabAssistantPool = [];
let currentLabPool = [];
const isCseVariant = d => ['cse1','cse2','cse3'].includes(String(d).toLowerCase());

const teacherLabLoadMap = (() => {
  const map = {};
  (labLoadSummary || []).forEach(row => {
    const tid = String(row.Teacher_ID || '').trim();
    const sem = String(row.Semester || '').trim();
    const ay = String(row.Academic_Year || '').trim();
    const key = `${tid}|${sem}|${ay}`;
    map[key] = Number(row.Lab_Count || 0);
  });
  return map;
})();

const teacherTheoryLoadMap = (() => {
  const map = {};
  (theoryLoadSummary || []).forEach(row => {
    const tid = String(row.Teacher_ID || '').trim();
    const sem = String(row.Semester || '').trim();
    const ay = String(row.Academic_Year || '').trim();
    const key = `${tid}|${sem}|${ay}`;
    map[key] = Number(row.Theory_Count || 0);
  });
  return map;
})();

function getTeacherLabLoad(teacherId, semester, academicYear){
  const key = `${String(teacherId || '').trim()}|${String(semester || '').trim()}|${String(academicYear || '').trim()}`;
  return Number(teacherLabLoadMap[key] || 0);
}

function getTeacherTheoryLoad(teacherId, semester, academicYear){
  const key = `${String(teacherId || '').trim()}|${String(semester || '').trim()}|${String(academicYear || '').trim()}`;
  return Number(teacherTheoryLoadMap[key] || 0);
}

let appModalLastActive = null;
let appModalResolver = null;
function closeAppModal(result){
  const backdrop = document.getElementById('appModalBackdrop');
  const okBtn = document.getElementById('appModalOk');
  const cancelBtn = document.getElementById('appModalCancel');
  backdrop.classList.remove('open');
  okBtn.onclick = null;
  if(cancelBtn){ cancelBtn.onclick = null; cancelBtn.style.display = 'none'; }
  if(appModalLastActive && typeof appModalLastActive.focus === 'function'){
    appModalLastActive.focus();
  }
  appModalLastActive = null;
  const resolver = appModalResolver;
  appModalResolver = null;
  if(typeof resolver === 'function') resolver(result);
}

function showModalAlert(message, title){
  const backdrop = document.getElementById('appModalBackdrop');
  const titleEl = document.getElementById('appModalTitle');
  const msgEl = document.getElementById('appModalMessage');
  const okBtn = document.getElementById('appModalOk');
  const cancelBtn = document.getElementById('appModalCancel');
  titleEl.textContent = title || 'Alert';
  msgEl.textContent = message;
  appModalLastActive = document.activeElement;
  if(cancelBtn){ cancelBtn.style.display = 'none'; }
  okBtn.onclick = () => closeAppModal(true);
  backdrop.classList.add('open');
  okBtn.focus();
}

function showModalConfirm(message, title){
  return new Promise(resolve => {
    const backdrop = document.getElementById('appModalBackdrop');
    const titleEl = document.getElementById('appModalTitle');
    const msgEl = document.getElementById('appModalMessage');
    const okBtn = document.getElementById('appModalOk');
    const cancelBtn = document.getElementById('appModalCancel');
    if(!backdrop || !titleEl || !msgEl || !okBtn || !cancelBtn){
      resolve(true);
      return;
    }
    appModalLastActive = document.activeElement;
    appModalResolver = resolve;
    titleEl.textContent = title || 'Confirm';
    msgEl.textContent = message;
    cancelBtn.style.display = '';
    okBtn.onclick = () => closeAppModal(true);
    cancelBtn.onclick = () => closeAppModal(false);
    backdrop.classList.add('open');
    okBtn.focus();
  });
}

function getSelectedCourseRecord(courseCode){
  const code = String(courseCode || '').trim();
  const dept = String(document.getElementById('dept')?.value || '').trim();
  const sem = String(document.getElementById('semester')?.value || '').trim();
  return courses.find(x => String(x.Course_Code || '').trim() === code
    && String(x.Dept || '').trim() === dept
    && String(x.Semester || '').trim() === sem) || null;
}

function isProjectCourse(course){
  if(!course) return false;
  const code = String(course.Course_Code || '').trim();
  const sem = String(course.Semester || '').trim();
  const type = String(course.Course_Type || '').trim().toLowerCase();
  return type === 'custom_special'
    && /^PROJ-/i.test(code)
    && (sem === '7' || sem === '8');
}

function formatCourseLabel(course){
  if(!course) return '';
  const code = String(course.Course_Code || '').trim();
  const name = String(course.Course_Name || '').trim();
  const type = String(course.Course_Type || '').trim().toLowerCase();
  if(type === 'custom_special'){
    return `Custom Special: ${name || code} (${code})`;
  }
  return `${name || code} (${code})`;
}

function getAcademicYearValue(){
  const yearInput = document.getElementById('Academic_Year');
  return yearInput ? String(yearInput.value || '').trim() : '';
}

function getAssignedGroupsForCourse(course, academicYear){
  if(!course) return new Set();
  const code = String(course.Course_Code || '').trim();
  const dept = String(course.Dept || '').trim();
  const sem = String(course.Semester || '').trim();
  const year = String(academicYear || '').trim();
  const groups = new Set();
  (classAssignments || []).forEach(row => {
    if(String(row.Course_Code || '').trim() !== code) return;
    if(String(row.Dept || '').trim() !== dept) return;
    if(String(row.Semester || '').trim() !== sem) return;
    if(year && String(row.Academic_Year || '').trim() !== year) return;
    const group = String(row.Class_Group || '').trim().toUpperCase();
    if(group) groups.add(group);
  });
  return groups;
}

function isCourseFullyAssigned(course, groups){
  if(!course) return false;
  const type = String(course.Course_Type || '').trim().toLowerCase();
  if(type === 'lab' || type === 'custom_special'){
    if(groups.has('ALL')) return true;
    return groups.has('A') && groups.has('B');
  }
  return groups.has('ALL');
}

function getCourseAssignmentLabel(groups){
  if(!groups || groups.size === 0) return '';
  const list = Array.from(groups).sort().join(',');
  return `Assigned: ${list}`;
}

function updateCourseOptionStates(){
  const dept = document.getElementById('dept')?.value || '';
  const sem = document.getElementById('semester')?.value || '';
  const courseSel = document.getElementById('course');
  const year = getAcademicYearValue();
  if(!dept || !sem || !courseSel) return;
  const options = Array.from(courseSel.options).filter(o => o.value);

  if(!year){
    options.forEach(opt => {
      const course = courses.find(c => String(c.Course_Code || '').trim() === String(opt.value || '').trim()
        && String(c.Dept || '').trim() === String(dept).trim()
        && String(c.Semester || '').trim() === String(sem).trim());
      if(course){
        opt.text = formatCourseLabel(course);
      }
      opt.disabled = false;
    });
    return;
  }
  options.forEach(opt => {
    const course = courses.find(c => String(c.Course_Code || '').trim() === String(opt.value || '').trim()
      && String(c.Dept || '').trim() === String(dept).trim()
      && String(c.Semester || '').trim() === String(sem).trim());
    if(!course) return;
    const groups = getAssignedGroupsForCourse(course, year);
    const isFull = isCourseFullyAssigned(course, groups);
    opt.text = formatCourseLabel(course);
    opt.disabled = isFull;
    if(isFull && opt.selected){
      opt.selected = false;
    }
  });
  if(courseSel.value){
    const selectedOpt = courseSel.options[courseSel.selectedIndex];
    if(selectedOpt && selectedOpt.disabled){
      courseSel.value = '';
      filterCourse();
    }
  }
}

let teacherSelectionOrder = [];
let lastTeacherSelection = [];
function resetTeacherSelectionOrder(){ teacherSelectionOrder = []; document.getElementById('Primary_Teacher_ID').value=''; }
function applyTeacherSelection(selected){
  const teacherSel = document.getElementById('teacher');
  const selectedSet = new Set(selected.map(String));
  for(let i=0;i<teacherSel.options.length;i++){
    const opt = teacherSel.options[i];
    opt.selected = selectedSet.has(String(opt.value));
  }
  if(teacherSel.multiple){
    teacherSelectionOrder = selected.slice();
    document.getElementById('Primary_Teacher_ID').value = teacherSelectionOrder.length ? teacherSelectionOrder[0] : '';
  } else {
    document.getElementById('Primary_Teacher_ID').value = selected.length ? selected[0] : '';
  }
}

async function onTeacherChange(){
  const teacherSel = document.getElementById('teacher');
  const selected = Array.from(teacherSel.options).filter(o=>o.selected && o.value).map(o=>o.value);
  if(teacherSel.multiple){
    selected.forEach(v=>{ if(!teacherSelectionOrder.includes(v)) teacherSelectionOrder.push(v); });
    teacherSelectionOrder = teacherSelectionOrder.filter(v=> selected.includes(v));
    document.getElementById('Primary_Teacher_ID').value = teacherSelectionOrder.length ? teacherSelectionOrder[0] : '';
  } else {
    document.getElementById('Primary_Teacher_ID').value = selected.length ? selected[0] : '';
  }

  const proceedTheory = await warnIfTheoryLoadHigh(selected);
  if(!proceedTheory){
    applyTeacherSelection(lastTeacherSelection);
    return;
  }
  const proceedLab = await warnIfLabLoadHigh(selected);
  if(!proceedLab){
    applyTeacherSelection(lastTeacherSelection);
    return;
  }
  lastTeacherSelection = selected.slice();
}

let lastTheoryWarningKey = '';
async function warnIfTheoryLoadHigh(selectedTeachers){
  if(!Array.isArray(selectedTeachers) || selectedTeachers.length === 0){
    return true;
  }
  const courseSel = document.getElementById('course');
  const course = courseSel ? getSelectedCourseRecord(courseSel.value) : null;
  const courseType = course ? String(course.Course_Type || '').toLowerCase() : '';
  const isElective = course ? (String(course.Elective) === '1' || String(course.Elective).toLowerCase() === 'true') : false;
  const isTheoryLike = courseType === 'theory' || courseType === 'elective_theory' || (isElective && courseType !== 'lab' && courseType !== 'custom_special');
  if(!isTheoryLike){
    return true;
  }
  const sem = document.getElementById('semester').value;
  const year = document.getElementById('Academic_Year').value.trim();
  if(!sem || !year){
    return true;
  }
  const flagged = selectedTeachers
    .map(tid => {
      const existing = getTeacherTheoryLoad(tid, sem, year);
      return { tid, existing, projected: existing + 1 };
    })
    .filter(item => item.projected >= 4);

  if(flagged.length === 0){
    lastTheoryWarningKey = '';
    return true;
  }
  const key = `${sem}|${year}|${flagged.map(item => `${item.tid}:${item.projected}`).sort().join(',')}`;
  if(key === lastTheoryWarningKey){
    return true;
  }
  lastTheoryWarningKey = key;

  const details = flagged
    .map(item => `Teacher ${item.tid} already has ${item.existing} theory classes in this semester`)
    .join('\n');
  const proceed = await showModalConfirm(`${details}\n\nDo you want to continue?`, 'Teacher Theory Load');
  if(!proceed){ lastTheoryWarningKey = ''; }
  return proceed;
}

let lastLabWarningKey = '';
async function warnIfLabLoadHigh(selectedTeachers){
  if(!Array.isArray(selectedTeachers) || selectedTeachers.length === 0){
    return true;
  }
  const courseSel = document.getElementById('course');
  const course = courseSel ? getSelectedCourseRecord(courseSel.value) : null;
  const courseType = course ? String(course.Course_Type || '').toLowerCase() : '';
  if(courseType !== 'lab' && courseType !== 'custom_special'){
    return true;
  }
  const sem = document.getElementById('semester').value;
  const year = document.getElementById('Academic_Year').value.trim();
  if(!sem || !year){
    return true;
  }
  const flagged = selectedTeachers
    .map(tid => {
      const existing = getTeacherLabLoad(tid, sem, year);
      return { tid, existing, projected: existing + 1 };
    })
    .filter(item => item.projected > 2);

  if(flagged.length === 0){
    lastLabWarningKey = '';
    return true;
  }
  const key = `${sem}|${year}|${flagged.map(item => `${item.tid}:${item.projected}`).sort().join(',')}`;
  if(key === lastLabWarningKey){
    return true;
  }
  lastLabWarningKey = key;

  const details = flagged
    .map(item => `Teacher ${item.tid} already has ${item.existing} lab/custom special classes in this semester`)
    .join('\n');
  await showModalAlert(`${details}\n\nThis does not block the assignment.`, 'Teacher Lab/Custom Special Load');
  return true;
}

function clearSelect(sel){ while(sel.options.length>1){ sel.remove(1);} }

function startsWithToken(text, query){
  const t = String(text || '').toLowerCase().trim();
  const q = String(query || '').toLowerCase().trim();
  if(!q) return true;
  if(t.startsWith(q)) return true;
  return t.split(/\s+/).some(part => part.startsWith(q));
}

function openListAtBottom(selectEl){
  const itemCount = Math.max(0, selectEl.options.length - 1);
  selectEl.size = itemCount > 0 ? Math.min(8, Math.max(3, itemCount)) : 3;
}

function renderTeacherOptions(pool, query){
  const teacherSel = document.getElementById('teacher');
  const q = String(query || '').trim().toLowerCase();
  const selected = new Set(Array.from(teacherSel.options).filter(o => o.selected && o.value).map(o => o.value));
  clearSelect(teacherSel);
  pool
    .filter(t => {
      if(!q) return true;
      const name = String(t.Teacher_Name || '').toLowerCase();
      const id = String(t.Teacher_ID || '').toLowerCase();
      const dept = String(t.Dept || '').toLowerCase();
      return startsWithToken(name, q) || id.startsWith(q) || dept.startsWith(q);
    })
    .forEach(t => {
      const opt = new Option(t.Teacher_Name+" ["+t.Teacher_ID+"]", t.Teacher_ID);
      if(selected.has(String(t.Teacher_ID))){ opt.selected = true; }
      teacherSel.add(opt);
    });

  openListAtBottom(teacherSel);
  onTeacherChange();
}

function filterTeacherList(){
  const query = document.getElementById('teacherSearch').value;
  renderTeacherOptions(currentTeacherPool, query);
}

function renderLabAssistantOptions(pool, query){
  const labAssistantSel = document.getElementById('lab_assistant');
  const q = String(query || '').trim().toLowerCase();
  const selectedValue = labAssistantSel.value;
  clearSelect(labAssistantSel);
  pool
    .filter(a => {
      if(!q) return true;
      const name = String(a.Lab_Assistant_Name || '').toLowerCase();
      const id = String(a.Lab_Assistant_ID || '').toLowerCase();
      const dept = String(a.Dept || '').toLowerCase();
      return startsWithToken(name, q) || id.startsWith(q) || dept.startsWith(q);
    })
    .forEach(a => {
      const opt = new Option(a.Lab_Assistant_Name+" ["+a.Lab_Assistant_ID+"]", a.Lab_Assistant_ID);
      if(String(a.Lab_Assistant_ID) === String(selectedValue)){ opt.selected = true; }
      labAssistantSel.add(opt);
    });

  openListAtBottom(labAssistantSel);
  const labAssistantInfo = document.getElementById('labAssistantInfo');
  if(labAssistantInfo){
    labAssistantInfo.textContent = labAssistantSel.options.length > 1 ? '' : 'No lab assistant found for this filter.';
  }
}

function filterLabAssistantList(){
  const query = document.getElementById('labAssistantSearch').value;
  renderLabAssistantOptions(currentLabAssistantPool, query);
}

function renderLabOptions(pool, query){
  const labSel = document.getElementById('labs');
  const q = String(query || '').trim().toLowerCase();
  const selected = new Set(Array.from(labSel.options).filter(o => o.selected && o.value).map(o => o.value));
  clearSelect(labSel);
  pool
    .filter(l => {
      if(!q) return true;
      const name = String(l.Lab_Name || '').toLowerCase();
      const id = String(l.Lab_ID || '').toLowerCase();
      const dept = String(l.Dept || '').toLowerCase();
      return startsWithToken(name, q) || id.startsWith(q) || dept.startsWith(q);
    })
    .forEach(l => {
      const opt = new Option(l.Lab_Name+" ["+l.Lab_ID+"]", l.Lab_ID);
      if(selected.has(String(l.Lab_ID))){ opt.selected = true; }
      labSel.add(opt);
    });

  openListAtBottom(labSel);
  const labInfo = document.getElementById('labInfo');
  if(labInfo){
    labInfo.textContent = labSel.options.length > 1 ? '' : 'No labs found for this filter.';
  }
}

function filterLabList(){
  const query = document.getElementById('labSearch').value;
  renderLabOptions(currentLabPool, query);
}

function filterDept(){
  const dept = document.getElementById('dept').value;
  const semSel = document.getElementById('semester');
  const courseSel = document.getElementById('course');
  const classSel = document.getElementById('class');
  const teacherSel = document.getElementById('teacher');
  const labAssistantSel = document.getElementById('lab_assistant');
  const labAssistantWrap = document.getElementById('labAssistantWrap');
  const labSel = document.getElementById('labs');
  const labsWrap = document.getElementById('labsWrap');
  
  [semSel, courseSel, classSel, teacherSel].forEach(s=>{s.disabled=true; clearSelect(s);});
  
  labAssistantSel.disabled = true;
  clearSelect(labAssistantSel);
  labAssistantSel.required = false;
  labAssistantWrap.style.display = 'none';
  
  labSel.disabled = true;
  clearSelect(labSel);
  labSel.required = false;
  labsWrap.style.display = 'none';
  
  if(!dept) return;
  const deptSemesters = [...new Set(courses.filter(c=>c.Dept===dept).map(c=>c.Semester))].sort((a,b)=>a-b);
  deptSemesters.forEach(s=> semSel.add(new Option(s, s)) );
  semSel.disabled=false;
}

function filterSemester(){
  const dept = document.getElementById('dept').value;
  const sem = document.getElementById('semester').value;
  const courseSel = document.getElementById('course');
  const classSel = document.getElementById('class');
  const teacherSel = document.getElementById('teacher');
  const teacherSearch = document.getElementById('teacherSearch');
  const labAssistantSel = document.getElementById('lab_assistant');
  const labAssistantSearch = document.getElementById('labAssistantSearch');
  const labAssistantWrap = document.getElementById('labAssistantWrap');
  const classInfo = document.getElementById('classInfo');
  const labSel = document.getElementById('labs');
  const labSearch = document.getElementById('labSearch');
  const labsWrap = document.getElementById('labsWrap');
  
  [courseSel, classSel, teacherSel].forEach(s=>{s.disabled=true; clearSelect(s);});
  
  teacherSearch.disabled = true;
  teacherSearch.value = '';
  currentTeacherPool = [];
  teacherSel.size = 1;
  
  labAssistantSel.disabled = true;
  clearSelect(labAssistantSel);
  labAssistantSearch.disabled = true;
  labAssistantSearch.value = '';
  currentLabAssistantPool = [];
  labAssistantSel.size = 1;
  labAssistantSel.required = false;
  labAssistantWrap.style.display = 'none';
  
  labSel.disabled = true;
  clearSelect(labSel);
  labSearch.disabled = true;
  labSearch.value = '';
  currentLabPool = [];
  labSel.size = 1;
  labSel.required = false;
  labsWrap.style.display = 'none';
  
  if(!sem) return;
  courses.filter(c=>c.Dept===dept && c.Semester==sem)
    .forEach(c=> courseSel.add(new Option(formatCourseLabel(c), c.Course_Code)) );
  updateCourseOptionStates();
  courseSel.disabled=false;

  currentTeacherPool = teachers.slice();
  renderTeacherOptions(currentTeacherPool, '');
  teacherSel.disabled=false;
  teacherSearch.disabled = false;

  labAssistants.forEach(a => currentLabAssistantPool.push(a));
  renderLabAssistantOptions(currentLabAssistantPool, '');
  labAssistantSel.disabled = false;
  labAssistantSearch.disabled = false;

  currentLabPool = labs.slice();
  renderLabOptions(currentLabPool, '');
  labSel.disabled = false;
  labSearch.disabled = false;

  resetTeacherSelectionOrder();
  
  classSel.disabled = true;
  clearSelect(classSel);
  if(classInfo){
    classInfo.textContent = 'Select a course to choose group (Lab: A/B, Custom Special/Theory: ALL).';
  }
}

function filterCourse(){
  const courseSel = document.getElementById('course');
  const courseInfo = document.getElementById('courseInfo');
  if(courseSel.value){
      const c = getSelectedCourseRecord(courseSel.value);
      if(c) courseInfo.textContent = `Selected: ${formatCourseLabel(c)}`; else courseInfo.textContent='';
      
      const classSel = document.getElementById('class');
      const classInfo = document.getElementById('classInfo');
      const dept = document.getElementById('dept').value;
      const sem = document.getElementById('semester').value;
      const teacherSel = document.getElementById('teacher');
      const teacherSearch = document.getElementById('teacherSearch');
      const labAssistantSel = document.getElementById('lab_assistant');
      const labAssistantSearch = document.getElementById('labAssistantSearch');
      const labAssistantWrap = document.getElementById('labAssistantWrap');
      const labAssistantInfo = document.getElementById('labAssistantInfo');
      const labSel = document.getElementById('labs');
      const labSearch = document.getElementById('labSearch');
      const labsWrap = document.getElementById('labsWrap');
      const labInfo = document.getElementById('labInfo');
      
      if(c){
        const assignedGroups = getAssignedGroupsForCourse(c, getAcademicYearValue());
        const isElective = String(c.Elective)==='1' || String(c.Elective).toLowerCase()==='true';
        const isLab = String(c.Course_Type).toLowerCase() === 'lab';
        const isCustomSpecial = String(c.Course_Type).toLowerCase() === 'custom_special';
        const isProject = isProjectCourse(c);
        
        clearSelect(classSel);
        if(isLab){
          ['A','B'].forEach(g=> {
            const opt = new Option(g, g);
            if(assignedGroups.has(g)){
              opt.disabled = true;
              opt.text = `${g} (assigned)`;
            }
            classSel.add(opt);
          });
          classSel.disabled = false;
          if(classInfo){ classInfo.textContent=''; }
        } else {
          const opt = new Option('ALL', 'ALL');
          if(assignedGroups.has('ALL')){
            opt.disabled = true;
            opt.text = 'ALL (assigned)';
          }
          classSel.add(opt);
          classSel.disabled = false;
          if(classInfo){ classInfo.textContent=''; }
        }

        if(isLab || isCustomSpecial){
          teacherSel.multiple = true;
          teacherSel.size = 6;
          teacherSel.classList.add('multi-select');
          if(isLab){
            document.getElementById('teacherInfo').textContent = 'Type to filter. Hold Ctrl/Cmd to select multiple teachers for labs.';
          } else {
            document.getElementById('teacherInfo').textContent = 'Type to filter. Hold Ctrl/Cmd to select multiple teachers for custom special courses.';
          }
          if(isProject){
            teacherSel.multiple = false;
            teacherSel.size = 1;
            teacherSel.classList.remove('multi-select');
            teacherSel.value = '';
            teacherSel.required = false;
            teacherSel.disabled = true;
            teacherSearch.disabled = true;
            teacherSearch.value = '';
            document.getElementById('teacherInfo').textContent = 'Project courses (PROJ-) in sem 7/8 are assigned in Routine; teacher selection is optional there.';
          } else {
            teacherSel.multiple = true;
            teacherSel.size = 6;
            teacherSel.classList.add('multi-select');
          }
          
          labAssistantWrap.style.display = isProject ? 'none' : 'block';
          labAssistantSel.required = !isProject;
          if(labAssistantInfo){
            labAssistantInfo.textContent = isProject ? '' : (labAssistantSel.options.length > 1 ? '' : 'No lab assistant found for this department. Add one first.');
          }
          labAssistantSearch.disabled = isProject;
          if(isProject){
            labAssistantSel.value = '';
            labAssistantSearch.value = '';
          }
          
          labsWrap.style.display = 'block';
          labSel.required = true;
          if(labInfo){
            labInfo.textContent = labSel.options.length > 1 ? '' : 'No labs found. Add labs first.';
          }
          labSearch.disabled = false;
          
          resetTeacherSelectionOrder();
          teacherSel.onchange = onTeacherChange;
        } else {
          teacherSel.multiple = false;
          teacherSel.size = 1;
          teacherSel.classList.remove('multi-select');
          resetTeacherSelectionOrder();
          let firstFound = false;
          for(let i=0;i<teacherSel.options.length;i++){
            const opt = teacherSel.options[i];
            if(opt.selected){
              if(!firstFound){ firstFound = true; }
              else { opt.selected = false; }
            }
          }
          document.getElementById('teacherInfo').textContent = 'Type in the search box to filter teachers.';
          
          labAssistantWrap.style.display = 'none';
          labAssistantSel.required = false;
          labAssistantSel.value = '';
          labAssistantSearch.value = '';
          labAssistantSearch.disabled = true;
          
          labsWrap.style.display = 'none';
          labSel.required = false;
          labSel.value = '';
          labSearch.value = '';
          labSearch.disabled = true;
          
          teacherSel.onchange = onTeacherChange;
        }
        if(!teacherSearch.disabled) filterTeacherList();
        if(!labAssistantSearch.disabled) filterLabAssistantList();
        if(!labSearch.disabled) filterLabList();
      }
  } else { 
      courseInfo.textContent=''; 
  }
}

function onClassGroupChange(){
  updateCourseOptionStates();
}

async function validateFormAsync(){
  const classSel = document.getElementById('class');
  const courseSel = document.getElementById('course');
  const teacherSel = document.getElementById('teacher');
  const labSel = document.getElementById('labs');
  
  if(classSel.disabled || !classSel.value){
    alert('Please select a Class Group. If none are available, create one in "Add Batch" first.');
    return false;
  }
  
  const c = getSelectedCourseRecord(courseSel.value);
  if(c){
    const isLab = String(c.Course_Type).toLowerCase() === 'lab';
    const isCustomSpecial = String(c.Course_Type).toLowerCase() === 'custom_special';
    const isProject = isProjectCourse(c);
    const selectedTeachers = Array.from(teacherSel.options).filter(o=>o.selected && o.value).map(o=>o.value);
    const selectedAssistant = document.getElementById('lab_assistant').value;
    const selectedLabs = Array.from(labSel.options).filter(o=>o.selected && o.value).map(o=>o.value);
    
    if(isLab){
      if(selectedTeachers.length === 0){
        alert('Select at least one teacher for the lab.');
        return false;
      }
      if(!selectedAssistant){
        alert('Select a lab assistant for the lab class.');
        return false;
      }
      if(selectedLabs.length === 0){
        alert('Select at least one lab room for the lab class.');
        return false;
      }
      if(!document.getElementById('Primary_Teacher_ID').value){
        document.getElementById('Primary_Teacher_ID').value = selectedTeachers[0];
      }
      const proceedLab = await warnIfLabLoadHigh(selectedTeachers);
      if(!proceedLab){ return false; }
    } else if(isCustomSpecial){
      if(!isProject){
        if(selectedTeachers.length === 0){
          alert('Select at least one teacher for the custom special course.');
          return false;
        }
        if(!selectedAssistant){
          alert('Select a lab assistant for the custom special class.');
          return false;
        }
        if(selectedLabs.length === 0){
          alert('Select at least one lab room for the custom special class.');
          return false;
        }
        if(!document.getElementById('Primary_Teacher_ID').value){
          document.getElementById('Primary_Teacher_ID').value = selectedTeachers[0];
        }
        const proceedLab = await warnIfLabLoadHigh(selectedTeachers);
        if(!proceedLab){ return false; }
      } else {
        if(selectedLabs.length === 0){
          alert('Select at least one lab room for the project custom special.');
          return false;
        }
      }
    } else {
      if(selectedTeachers.length !== 1){
        alert('Select exactly one teacher for non-lab courses.');
        return false;
      }
      const selOne = selectedTeachers[0];
      document.getElementById('Primary_Teacher_ID').value = selOne || '';
      const proceedTheory = await warnIfTheoryLoadHigh([selOne]);
      if(!proceedTheory){ return false; }
    }
  }
  return true;
}

window.addEventListener('DOMContentLoaded', () => {
  if (USER_ROLE === 'dept_maker') {
    filterDept();
  }
  const yearInput = document.getElementById('Academic_Year');
  if(yearInput){
    yearInput.addEventListener('input', () => {
      updateCourseOptionStates();
      if(document.getElementById('course')?.value){
        filterCourse();
      }
    });
  }
  const form = document.getElementById('assignmentForm');
  if(form){
    form.addEventListener('submit', async (ev) => {
      if(form.dataset.submitting === '1') return;
      ev.preventDefault();
      const ok = await validateFormAsync();
      if(ok){
        form.dataset.submitting = '1';
        form.submit();
      }
    });
  }
});
</script>
</body>
</html>
