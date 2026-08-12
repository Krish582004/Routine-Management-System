<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
$setupDeptScope = user_setup_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
// process_course.php
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "routine"; // Change to your actual database name

// Create connection
$conn = new mysqli($servername, $username, $password, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Get form data

$course_code = $_POST['Course_Code'];
$course_name = $_POST['Course_Name'];
$dept = $_POST['Dept'];
$semester = $_POST['Semester'];
$course_type = $_POST['Course_Type'] ?? '';
$periods = $_POST['Periods'] ?? '';
$elective = $_POST['Elective'] ?? '0';
$elective_group = isset($_POST['Elective_Group']) ? trim($_POST['Elective_Group']) : null;
// Normalize elective group: collapse whitespace to underscore
if(!empty($elective_group)){
    $elective_group = preg_replace('/\s+/', '_', $elective_group);
}
$elective_group = ($elective === '1' && !empty($elective_group)) ? $elective_group : null;

// Whitelist department validation (lowercase enforced)
$allowedDepts = ['cse','cse1','cse2','cse3','it','ece','aiml','ee','bshu'];
$dept = strtolower(trim($dept));
if(!in_array($dept, $allowedDepts, true)){
    echo "Error: Invalid Department selected.";
    echo '<br><a href="add_course.php">Back</a>';
    $conn->close();
    exit;
}
if ($role === ROLE_DEPT_MAKER) {
    if (strtolower((string)$deptScope) === 'bshu') {
        echo "Error: BSHU routine maker does not manage courses.";
        echo '<br><a href="dashboard.php">Back</a>';
        $conn->close();
        exit;
    }
    if ($dept !== $setupDeptScope) {
        echo "Error: You can only manage courses for your own department.";
        echo '<br><a href="add_course.php">Back</a>';
        $conn->close();
        exit;
    }
}

// Validate course_type
$allowedTypes = ['theory','lab','custom_special'];
if(!in_array($course_type, $allowedTypes, true)){
    echo "Error: Invalid Course Type.";
    echo '<br><a href="add_course.php">Back</a>';
    $conn->close();
    exit;
}

// Self-heal older databases that still have the old enum definition.
$enumCheck = $conn->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Course' AND COLUMN_NAME = 'Course_Type' LIMIT 1");
$enumCheck->execute();
$enumRes = $enumCheck->get_result();
$enumRow = $enumRes ? $enumRes->fetch_assoc() : null;
$enumCheck->close();
$columnType = strtolower((string)($enumRow['COLUMN_TYPE'] ?? ''));
if(strpos($columnType, 'custom_special') === false){
    $conn->query("ALTER TABLE Course MODIFY COLUMN Course_Type ENUM('theory','lab','custom_special') NOT NULL");
}
// Backfill any older rows that were saved before the enum was expanded.
$conn->query("UPDATE Course SET Course_Type='custom_special' WHERE TRIM(COALESCE(Course_Type, '')) = '' AND UPPER(TRIM(Course_Code)) NOT IN ('MAR','MOOCS','LIBRARY','EXTRA_CURRICULAR','SPORTS','REMEDIAL','MENTORING')");

// Elective group validation (only when elective)
if($elective === '1' && $elective_group !== null){
    if(!preg_match('/^[A-Za-z0-9_]{2,20}$/', $elective_group)){
        echo "Error: Elective Group must be 2-20 chars (letters, numbers, underscore only).";
        echo '<br><a href="add_course.php">Back</a>';
        $conn->close();
        exit;
    }
}
if($course_type === 'custom_special' && trim($course_name) === ''){
    $course_name = trim($course_code);
}
$targetDepts = [$dept];
if($dept === 'cse'){
    // Maintain existing section-wise schema while allowing single CSE entry in UI.
    $targetDepts = ((int)$semester <= 6) ? ['cse1','cse2','cse3'] : ['cse1','cse2'];
}

if($elective === '1' && $elective_group !== null){
    $checkElectiveGroupPeriods = $conn->prepare("SELECT Course_Code, Periods FROM Course WHERE Dept=? AND Semester=? AND COALESCE(Elective, 0)=1 AND TRIM(COALESCE(Elective_Group, ''))=? AND Course_Code<>?");
    foreach($targetDepts as $deptToCheck){
        $checkElectiveGroupPeriods->bind_param('siss', $deptToCheck, $semester, $elective_group, $course_code);
        $checkElectiveGroupPeriods->execute();
        $resGroupPeriods = $checkElectiveGroupPeriods->get_result();
        while($row = $resGroupPeriods->fetch_assoc()){
            if((int)$row['Periods'] !== (int)$periods){
                echo "Error: Elective group ".htmlspecialchars($elective_group)." must have the same total periods for every paired course. Existing course ".htmlspecialchars($row['Course_Code'])." has ".(int)$row['Periods']." period(s), but this course has ".(int)$periods.".";
                echo '<br><a href="add_course.php">Back</a>';
                $checkElectiveGroupPeriods->close();
                $conn->close();
                exit;
            }
        }
    }
    $checkElectiveGroupPeriods->close();
}

$conn->begin_transaction();
$sql = "INSERT INTO Course (Course_Code, Course_Name, Dept, Semester, Course_Type, Periods, Elective, Elective_Group) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
$stmt = $conn->prepare($sql);

$inserted = [];
$duplicates = [];
$failed = false;
$failedMsg = '';

foreach($targetDepts as $deptToInsert){
    $stmt->bind_param("sssisiss", $course_code, $course_name, $deptToInsert, $semester, $course_type, $periods, $elective, $elective_group);
    if($stmt->execute()){
        $inserted[] = $deptToInsert;
    } else {
        if($stmt->errno === 1062){
            $duplicates[] = $deptToInsert;
            continue;
        }
        $failed = true;
        $failedMsg = $stmt->error;
        break;
    }
}

if($failed){
    $conn->rollback();
    echo "Error: " . htmlspecialchars($failedMsg);
} else {
    $conn->commit();
    if($dept === 'cse'){
        echo "Course processed for CSE as a whole.";
        if(!empty($inserted)){
            echo " Inserted for: " . htmlspecialchars(implode(', ', $inserted)) . ".";
        }
        if(!empty($duplicates)){
            echo " Already existed for: " . htmlspecialchars(implode(', ', $duplicates)) . ".";
        }
    } else {
        if(!empty($inserted)){
            echo "Course added successfully.";
        } else {
            echo "Error: A course with this Course Code and Department already exists.";
        }
    }
}

$stmt->close();
$conn->close();
?>
