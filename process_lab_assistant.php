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

$lab_assistant_id = isset($_POST['Lab_Assistant_ID']) ? trim($_POST['Lab_Assistant_ID']) : '';
$lab_assistant_name = isset($_POST['Lab_Assistant_Name']) ? trim($_POST['Lab_Assistant_Name']) : '';
$dept = isset($_POST['Dept']) ? strtolower(trim($_POST['Dept'])) : '';
$days = isset($_POST['Days']) && is_array($_POST['Days']) ? $_POST['Days'] : [];

$allowedDepts = ['cse','it','ece','aiml','ee','bshu'];
$allowedDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];

if ($lab_assistant_id === '' || !preg_match('/^[A-Za-z0-9_-]{2,10}$/', $lab_assistant_id)) {
    echo "Error: Invalid Lab Assistant ID.";
    echo '<br><a href="add_lab_assistant.php">Back</a>';
    $conn->close();
    exit;
}

if ($lab_assistant_name === '') {
    echo "Error: Lab Assistant Name is required.";
    echo '<br><a href="add_lab_assistant.php">Back</a>';
    $conn->close();
    exit;
}

if (!in_array($dept, $allowedDepts, true)) {
    echo "Error: Invalid Department selected.";
    echo '<br><a href="add_lab_assistant.php">Back</a>';
    $conn->close();
    exit;
}

if ($role === ROLE_DEPT_MAKER && strtolower((string)$setupDeptScope) !== $dept) {
    echo 'Error: You can only add lab assistants in your own department.';
    echo '<br><a href="add_lab_assistant.php">Back</a>';
    $conn->close();
    exit;
}

$days = array_values(array_unique(array_filter(array_map('trim', $days))));
if (empty($days)) {
    echo "Error: At least one availability day is required.";
    echo '<br><a href="add_lab_assistant.php">Back</a>';
    $conn->close();
    exit;
}

foreach ($days as $day) {
    if (!in_array($day, $allowedDays, true)) {
        echo "Error: Invalid day selected.";
        echo '<br><a href="add_lab_assistant.php">Back</a>';
        $conn->close();
        exit;
    }
}

$conn->begin_transaction();

$insertAssistant = $conn->prepare("INSERT INTO Lab_Assistant (Lab_Assistant_ID, Lab_Assistant_Name, Dept) VALUES (?, ?, ?)");
$insertAssistant->bind_param("sss", $lab_assistant_id, $lab_assistant_name, $dept);

if (!$insertAssistant->execute()) {
    $conn->rollback();
    if ($insertAssistant->errno === 1062) {
        echo "Error: Lab Assistant ID already exists.";
    } else {
        echo "Error: " . $insertAssistant->error;
    }
    $insertAssistant->close();
    $conn->close();
    exit;
}
$insertAssistant->close();

$insertAvail = $conn->prepare("INSERT INTO Lab_Assistant_Availability (Lab_Assistant_ID, Available_Day) VALUES (?, ?)");
foreach ($days as $day) {
    $insertAvail->bind_param("ss", $lab_assistant_id, $day);
    if (!$insertAvail->execute()) {
        $conn->rollback();
        echo "Error adding availability (" . htmlspecialchars($day) . "): " . $insertAvail->error;
        $insertAvail->close();
        $conn->close();
        exit;
    }
}
$insertAvail->close();

$conn->commit();

echo "Lab Assistant added successfully.";
echo "<br>Availability days added.";
echo '<br><a href="add_lab_assistant.php">Add another</a>';

$conn->close();
?>
