<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
$setupDeptScope = user_setup_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);

$servername = "localhost";
$username = "root";
$password = "";
$dbname = "routine";

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$lab_id = isset($_POST['Lab_ID']) ? trim($_POST['Lab_ID']) : '';
$lab_name = isset($_POST['Lab_Name']) ? trim($_POST['Lab_Name']) : '';
$dept = isset($_POST['Dept']) ? strtolower(trim($_POST['Dept'])) : '';

$allowedDepts = ['cse','it','ece','aiml','ee','bshu'];

if ($lab_id === '' || !preg_match('/^[A-Za-z0-9_-]{2,20}$/', $lab_id)) {
    echo "Error: Invalid Lab ID.";
    echo '<br><a href="add_lab.php">Back</a>';
    $conn->close();
    exit;
}

if ($lab_name === '') {
    echo "Error: Lab Name is required.";
    echo '<br><a href="add_lab.php">Back</a>';
    $conn->close();
    exit;
}

if (!in_array($dept, $allowedDepts, true)) {
    echo "Error: Invalid Department selected.";
    echo '<br><a href="add_lab.php">Back</a>';
    $conn->close();
    exit;
}

if ($role === ROLE_DEPT_MAKER && strtolower((string)$setupDeptScope) !== $dept) {
    echo 'Error: You can only add labs in your own department.';
    echo '<br><a href="add_lab.php">Back</a>';
    $conn->close();
    exit;
}

$insertLab = $conn->prepare("INSERT INTO Lab (Lab_ID, Lab_Name, Dept) VALUES (?, ?, ?)");
$insertLab->bind_param("sss", $lab_id, $lab_name, $dept);

if (!$insertLab->execute()) {
    if ($insertLab->errno === 1062) {
        echo "Error: Lab ID already exists.";
    } else {
        echo "Error: " . $insertLab->error;
    }
    $insertLab->close();
    $conn->close();
    exit;
}
$insertLab->close();

echo "Lab added successfully.";
echo '<br><a href="add_lab.php">Add another</a>';

$conn->close();
?>
