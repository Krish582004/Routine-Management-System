<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
// process_assignment.php
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "routine";
mysqli_report(MYSQLI_REPORT_OFF);
$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) { die("Connection failed: " . $conn->connect_error); }

$academic_year = $_POST['Academic_Year'] ?? '';
$dept = $_POST['Dept'] ?? '';
// Department whitelist
$allowedDepts = ['cse1','cse2','cse3','it','ece','aiml','ee','bshu'];
$dept = strtolower(trim($dept));
if($dept && !in_array($dept, $allowedDepts, true)){
    echo 'Error: Invalid Department selected.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
$semester = $_POST['Semester'] ?? '';

if ($role === ROLE_DEPT_MAKER) {
    if (strtolower((string)$deptScope) === 'bshu') {
        echo "Error: BSHU routine maker does not assign courses.";
        echo '<br><a href="dashboard.php">Back</a>';
        $conn->close();
        exit;
    }
    if ($dept !== $deptScope) {
        echo "Error: You can only manage assignments for your own department.";
        echo '<br><a href="add_assignment.php">Back</a>';
        $conn->close();
        exit;
    }
}
$course_code = $_POST['Course_Code'] ?? '';
$teacher_input = $_POST['Teacher_ID'] ?? [];
// Normalize teacher IDs to array
if(!is_array($teacher_input)) { $teacher_input = [$teacher_input]; }
$teacher_ids = array_values(array_unique(array_filter(array_map('trim', $teacher_input))));
$primary_teacher_post = isset($_POST['Primary_Teacher_ID']) ? trim($_POST['Primary_Teacher_ID']) : '';
$lab_assistant_id = isset($_POST['Lab_Assistant_ID']) ? trim($_POST['Lab_Assistant_ID']) : '';
$lab_input = $_POST['Lab_IDs'] ?? [];
if(!is_array($lab_input)) { $lab_input = [$lab_input]; }
$lab_ids = array_values(array_unique(array_filter(array_map('trim', $lab_input))));
$class_group = $_POST['Class_Group'] ?? '';

 $errors = [];
 if(!$academic_year) $errors[]='Academic Year required';
 if(!$dept) $errors[]='Department required';
 if(!$semester) $errors[]='Semester required';
 if(!$course_code) $errors[]='Course required';
 // Teacher requirement is validated after we determine if this is a project course
 if(!$class_group) $errors[]='Class required';

if($errors){
    echo '<h3>Errors:</h3><ul>'; foreach($errors as $e){ echo '<li>'.htmlspecialchars($e).'</li>'; } echo '</ul>'; 
    echo '<a href="add_assignment.php">Back</a>';
    exit;
}

// Extra consistency validation: ensure all belong together
// Verify course dept+semester matches selected
$stmt = $conn->prepare("SELECT Dept, Semester FROM Course WHERE Course_Code=? AND Dept=?");
$stmt->bind_param('ss', $course_code, $dept);
$stmt->execute();
$res = $stmt->get_result();
$courseRow = $res->fetch_assoc();
$stmt->close();
if(!$courseRow || (string)$courseRow['Semester'] !== (string)$semester){
    echo 'Error: Course does not match selected Department/Semester.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
// Get Elective and Course_Type; enforce group rules
$stmt = $conn->prepare("SELECT Elective, Course_Type FROM Course WHERE Course_Code=? AND Dept=?");
$stmt->bind_param('ss', $course_code, $dept);
$stmt->execute();
$res = $stmt->get_result();
$elecRow = $res->fetch_assoc();
$stmt->close();
// Determine course type and elective
$isLabCourse = ($elecRow && strtolower(trim($elecRow['Course_Type'])) === 'lab');
$isCustomSpecial = ($elecRow && strtolower(trim($elecRow['Course_Type'])) === 'custom_special');
$isProjectCourse = $isCustomSpecial
    && preg_match('/^PROJ-/i', (string)$course_code)
    && in_array((int)$semester, [7, 8], true);
$isElectiveCourse = ($elecRow && (int)$elecRow['Elective'] === 1);
// Now that we know if this is a project course, enforce teacher presence for non-projects
if(empty($teacher_ids) && !$isProjectCourse){
    echo '<h3>Errors:</h3><ul><li>Teacher required</li></ul>';
    echo '<a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
// Group rules:
// - Lab: cannot be ALL
// - Custom Special: MUST be ALL
// - Elective theory: MUST be ALL
// - Non-lab, non-elective: MUST be ALL
$grp = strtoupper(trim($class_group));
if($isLabCourse && $grp === 'ALL'){
    echo 'Error: Lab course cannot be assigned to ALL (use A or B).';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
// Custom special must be ALL
if($isCustomSpecial && $grp !== 'ALL'){
    echo 'Error: Custom special course must be assigned to ALL.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
// Elective theory must be ALL
if(!$isLabCourse && !$isCustomSpecial && $isElectiveCourse && $grp !== 'ALL'){
    echo 'Error: Elective theory must be assigned to ALL.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
if(!$isLabCourse && !$isCustomSpecial && !$isElectiveCourse && $grp !== 'ALL'){
    echo 'Error: Non-lab, non-elective course must be assigned to ALL.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
// Teacher selection rules
if(!$isProjectCourse && !$isLabCourse && !$isCustomSpecial && count($teacher_ids) !== 1){
    echo 'Error: Non-lab, non-special courses must have exactly one teacher.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
if(!$isProjectCourse && ($isLabCourse || $isCustomSpecial) && $lab_assistant_id === ''){
    echo 'Error: Lab assistant is required for lab and custom special courses.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
if(($isLabCourse || $isCustomSpecial) && empty($lab_ids)){
    echo 'Error: At least one lab must be selected for lab and custom special courses.';
    echo '<br><a href="add_assignment.php">Back</a>';
    $conn->close();
    exit;
}
if(!$isLabCourse && !$isCustomSpecial){
    $lab_assistant_id = null;
}
if($isProjectCourse){
    $teacher_ids = [];
    $primary_teacher_post = '';
    // Use NULL for Lab_Assistant_ID so foreign key constraints accept absence
    $lab_assistant_id = null;
}
// Pre-check lab load rule per teacher: allow up to 2 labs per semester only if the 2nd is same course and other group (A/B)
// Removed lab load pre-checks: allow any lab assignments; DB triggers handle overlaps.
    // Removed lab load pre-checks: allow any lab assignments; DB triggers handle overlaps.
// Verify all teachers exist (cross-department assignment is allowed)
$checkTeacher = $conn->prepare("SELECT Dept FROM Teacher WHERE Teacher_ID=?");
foreach($teacher_ids as $tid_chk){
    $checkTeacher->bind_param('s', $tid_chk);
    $checkTeacher->execute();
    $res = $checkTeacher->get_result();
    $trow = $res->fetch_assoc();
    if(!$trow){
        echo 'Error: Teacher not found: '.htmlspecialchars($tid_chk);
        echo '<br><a href="add_assignment.php">Back</a>';
        $checkTeacher->close();
        $conn->close();
        exit;
    }
}
if($checkTeacher){ $checkTeacher->close(); }

if(!$isProjectCourse && ($isLabCourse || $isCustomSpecial)){
    $checkAssistant = $conn->prepare("SELECT Dept FROM Lab_Assistant WHERE Lab_Assistant_ID=?");
    $checkAssistant->bind_param('s', $lab_assistant_id);
    $checkAssistant->execute();
    $ares = $checkAssistant->get_result();
    $arow = $ares->fetch_assoc();
    $checkAssistant->close();
    if(!$arow){
        echo 'Error: Lab assistant not found.';
        echo '<br><a href="add_assignment.php">Back</a>';
        $conn->close();
        exit;
    }
}

if(!$isProjectCourse && ($isLabCourse || $isCustomSpecial) && !empty($lab_ids)){
    $checkLab = $conn->prepare("SELECT Dept FROM Lab WHERE Lab_ID=?");
    foreach($lab_ids as $labId){
        $checkLab->bind_param('s', $labId);
        $checkLab->execute();
        $lres = $checkLab->get_result();
        $lrow = $lres->fetch_assoc();
        if(!$lrow){
            echo 'Error: Lab not found: '.htmlspecialchars($labId);
            echo '<br><a href="add_assignment.php">Back</a>';
            $checkLab->close();
            $conn->close();
            exit;
        }
    }
    $checkLab->close();
}

// Create or find a Class row (use the first-selected teacher as primary when provided)
$conn->begin_transaction();
$primaryTeacher = $teacher_ids[0] ?? null;
if($primary_teacher_post && in_array($primary_teacher_post, $teacher_ids, true)){
    $primaryTeacher = $primary_teacher_post;
}
$class_id = null;
if($primaryTeacher === null || $primaryTeacher === ''){
    $find = $conn->prepare("SELECT Class_ID FROM Class WHERE Course_Code=? AND Teacher_ID IS NULL AND Dept=? AND Semester=? AND Class_Group=? AND Academic_Year=?");
    $find->bind_param('ssiss', $course_code, $dept, $semester, $class_group, $academic_year);
    $find->execute();
    $res = $find->get_result();
    $row = $res->fetch_assoc();
    $find->close();
    if($row){ $class_id = (int)$row['Class_ID']; }
}

if($class_id === null){
    $stmt = $conn->prepare("INSERT INTO Class (Course_Code, Teacher_ID, Lab_Assistant_ID, Dept, Semester, Class_Group, Academic_Year) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('ssssiss', $course_code, $primaryTeacher, $lab_assistant_id, $dept, $semester, $class_group, $academic_year);
    if($stmt->execute()){
        $class_id = $conn->insert_id;
    } else {
        if($stmt->errno == 1062){
            // Duplicate: fetch existing Class_ID for this combo
            if($primaryTeacher === null || $primaryTeacher === ''){
                $find = $conn->prepare("SELECT Class_ID FROM Class WHERE Course_Code=? AND Teacher_ID IS NULL AND Dept=? AND Semester=? AND Class_Group=? AND Academic_Year=?");
                $find->bind_param('ssiss', $course_code, $dept, $semester, $class_group, $academic_year);
            } else {
                $find = $conn->prepare("SELECT Class_ID FROM Class WHERE Course_Code=? AND Teacher_ID=? AND Dept=? AND Semester=? AND Class_Group=? AND Academic_Year=?");
                $find->bind_param('sssiss', $course_code, $primaryTeacher, $dept, $semester, $class_group, $academic_year);
            }
            $find->execute();
            $res = $find->get_result();
            $row = $res->fetch_assoc();
            $find->close();
            if($row){ $class_id = (int)$row['Class_ID']; }
        } else if($stmt->errno == 1644){ // SIGNAL from trigger
            $conn->rollback();
            echo 'Error: '.$stmt->error;
            $stmt->close();
            $conn->close();
            exit;
        } else {
            $conn->rollback();
            echo 'Error inserting Class: '.$stmt->error;
            $stmt->close();
            $conn->close();
            exit;
        }
    }
    $stmt->close();
}

if($class_id && $isLabCourse){
    $updAssistant = $conn->prepare("UPDATE Class SET Lab_Assistant_ID=? WHERE Class_ID=?");
    $updAssistant->bind_param('si', $lab_assistant_id, $class_id);
    if(!$updAssistant->execute()){
        $conn->rollback();
        echo 'Error updating lab assistant on class: '.$updAssistant->error;
        $updAssistant->close();
        $conn->close();
        exit;
    }
    $updAssistant->close();
}

// Update allowed labs for this class (lab courses only)
if($class_id){
    $delLabs = $conn->prepare("DELETE FROM Class_Lab WHERE Class_ID=?");
    $delLabs->bind_param('i', $class_id);
    if(!$delLabs->execute()){
        $conn->rollback();
        echo 'Error clearing class labs: '.$delLabs->error;
        $delLabs->close();
        $conn->close();
        exit;
    }
    $delLabs->close();

    if(($isLabCourse || $isCustomSpecial) && !empty($lab_ids)){
        $insLab = $conn->prepare("INSERT INTO Class_Lab (Class_ID, Lab_ID) VALUES (?, ?)");
        foreach($lab_ids as $labId){
            $insLab->bind_param('is', $class_id, $labId);
            if(!$insLab->execute()){
                $conn->rollback();
                echo 'Error saving class labs: '.$insLab->error;
                $insLab->close();
                $conn->close();
                exit;
            }
        }
        $insLab->close();
    }
}

// Map selected teachers to Class via Class_Teacher (include all, optionally skip primary to avoid duplication)
if($class_id){
    $ordered_teachers = [];
    if(!empty($teacher_ids)){
        // Ensure we map primary teacher first for consistency
        $ordered_teachers = array_values(array_unique(array_merge([$primaryTeacher], array_diff($teacher_ids, [$primaryTeacher]))));
        // Primary teacher is already stored in Class.Teacher_ID; only map additional teachers here.
        $extra_teachers = array_values(array_diff($ordered_teachers, [$primaryTeacher]));
        if(!empty($extra_teachers)){
            $insCt = $conn->prepare("INSERT IGNORE INTO Class_Teacher (Class_ID, Teacher_ID) VALUES (?, ?)");
            foreach($extra_teachers as $tid){
                // Insert mapping; IGNORE avoids duplicate key errors
                $insCt->bind_param('is', $class_id, $tid);
                if(!$insCt->execute()){
                    if($insCt->errno == 1644){
                        $conn->rollback();
                        echo 'Error: (Teacher '.htmlspecialchars($tid).') '.$insCt->error;
                        $insCt->close();
                        $conn->close();
                        exit;
                    }
                }
            }
            $insCt->close();
        }
    }
    $conn->commit();

    $labWarnings = [];
    if($isLabCourse || $isCustomSpecial){
        $labLoadStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM (
            SELECT DISTINCT c.Class_ID
            FROM Class c
            JOIN Course co ON co.Course_Code=c.Course_Code AND co.Dept=c.Dept
            WHERE c.Teacher_ID=?
              AND c.Semester=?
              AND c.Academic_Year=?
              AND co.Course_Type IN ('lab','custom_special')
            UNION
            SELECT DISTINCT c2.Class_ID
            FROM Class_Teacher ct
            JOIN Class c2 ON c2.Class_ID = ct.Class_ID
            JOIN Course co2 ON co2.Course_Code=c2.Course_Code AND co2.Dept=c2.Dept
            WHERE ct.Teacher_ID=?
              AND c2.Semester=?
              AND c2.Academic_Year=?
              AND co2.Course_Type IN ('lab','custom_special')
        ) t");
        foreach($ordered_teachers as $tidWarn){
            $semWarn = (int)$semester;
            $labLoadStmt->bind_param('sissis', $tidWarn, $semWarn, $academic_year, $tidWarn, $semWarn, $academic_year);
            if($labLoadStmt->execute()){
                $rsWarn = $labLoadStmt->get_result();
                $rowWarn = $rsWarn ? $rsWarn->fetch_assoc() : null;
                $labCountNow = (int)($rowWarn['cnt'] ?? 0);
                if($labCountNow > 2){
                    $labWarnings[] = $tidWarn.' ('.$labCountNow.' lab/custom special)';
                }
            }
        }
        $labLoadStmt->close();
    }

    $teacherLabel = $ordered_teachers ? implode(', ', $ordered_teachers) : 'None';
    echo 'Assignment added successfully to Class ID '.htmlspecialchars((string)$class_id).'. Teachers: '.htmlspecialchars($teacherLabel).'.';
    if($isLabCourse || $isCustomSpecial){
        echo ' Lab Assistant: '.htmlspecialchars((string)$lab_assistant_id).'.';
        if(!empty($lab_ids)){
            echo ' Labs: '.htmlspecialchars(implode(', ', $lab_ids)).'.';
        }
        if(!empty($labWarnings)){
            // Warning is handled as a modal in the assignment page; no extra output here.
        }
    }
} else {
    $conn->rollback();
    echo 'Error: Failed to determine Class ID.';
}

echo '<br><a href="add_assignment.php">Add another</a>';
echo ' | <a href="add_course.php">Add Course</a>';
echo ' | <a href="add_teacher.php">Add Teacher</a>';
echo ' | <a href="add_class.php">Add Class</a>';

$conn->close();
?>
