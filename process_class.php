<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
// process_class.php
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
$dept = $_POST['Dept'];
$allowedDepts = ['cse1','cse2','cse3','it','ece','aiml','ee','bshu'];
$dept = strtolower(trim($dept));
if(!in_array($dept, $allowedDepts, true)){
    echo "Error: Invalid Department selected.";
    echo '<br><a href="add_class.php">Back</a>';
    $conn->close();
    exit;
}
$semester = $_POST['Semester'];

if ($role === ROLE_DEPT_MAKER) {
    if (strtolower((string)$deptScope) === 'bshu') {
        echo "Error: BSHU routine maker does not manage batches.";
        echo '<br><a href="dashboard.php">Back</a>';
        $conn->close();
        exit;
    }
    if ($dept !== $deptScope) {
        echo "Error: You can only manage batches for your own department.";
        echo '<br><a href="add_class.php">Back</a>';
        $conn->close();
        exit;
    }
}
$class_group = $_POST['Class_Group'];

// Insert into Batch table (composite PK Dept, Semester, Class_Group)
$sql = "INSERT INTO Batch (Dept, Semester, Class_Group) VALUES (?, ?, ?)";
$stmt = $conn->prepare($sql);
$stmt->bind_param("sis", $dept, $semester, $class_group);

if ($stmt->execute()) {
    echo "Batch (class cohort) added successfully.";
} else {
    echo "Error: " . $stmt->error;
}

$stmt->close();
$conn->close();
?>
