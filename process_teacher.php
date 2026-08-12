<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
$setupDeptScope = user_setup_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
if ($role === ROLE_DEPT_MAKER && !$deptScope) {
    http_response_code(403);
    echo 'Access denied: department scope is missing.';
    exit;
}
// process_teacher.php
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
$teacher_id = $_POST['Teacher_ID'];
$name = $_POST['Teacher_Name'];
$dept = $_POST['Dept'] ?? '';
$allowedDepts = ['cse','it','ece','aiml','ee','bshu'];
$dept = strtolower(trim($dept));
if(!in_array($dept, $allowedDepts, true)){
    echo "Error: Invalid Department selected.";
    echo '<br><a href="add_teacher.php">Back</a>';
    $conn->close();
    exit;
}
if ($role === ROLE_DEPT_MAKER && $dept !== $setupDeptScope) {
    echo "Error: You can only manage teachers for your own department.";
    echo '<br><a href="add_teacher.php">Back</a>';
    $conn->close();
    exit;
}
$regular = $_POST['Regular'];
$days = isset($_POST['Days']) ? $_POST['Days'] : [];

// Insert into Teacher table (explicit Teacher_ID)
$sql = "INSERT INTO Teacher (Teacher_ID, Teacher_Name, Dept, Regular) VALUES (?, ?, ?, ?)";
$stmt = $conn->prepare($sql);
$stmt->bind_param("sssi", $teacher_id, $name, $dept, $regular);

if ($regular == 0 && empty($days)) {
    echo "Error: Visiting teacher must have at least one available day.";
    $stmt->close();
    $conn->close();
    exit;
}

if ($stmt->execute()) {
    echo "Teacher added successfully.";
    // If not regular, insert days into Teacher_Availability
    if ($regular == 0 && !empty($days)) {
        $sql_avail = "INSERT INTO Teacher_Availability (Teacher_ID, Available_Day) VALUES (?, ?)";
        $stmt_avail = $conn->prepare($sql_avail);
        foreach ($days as $day) {
            $stmt_avail->bind_param("ss", $teacher_id, $day);
            if (!$stmt_avail->execute()) {
                echo "<br>Error adding availability (" . htmlspecialchars($day) . "): " . $stmt_avail->error;
            }
        }
        $stmt_avail->close();
        echo "<br>Availability days added for visiting teacher.";
    }
} else {
    if ($stmt->errno === 1062) {
        echo "Error: Teacher ID already exists.";
    } else {
        echo "Error: " . $stmt->error;
    }
}

$stmt->close();
$conn->close();
?>
