<?php
require_once __DIR__ . '/auth.php';

if (current_user()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$redirectTarget = $_GET['redirect'] ?? ($_POST['redirect'] ?? 'dashboard.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if ($username === '' || $password === '') {
        $error = 'Username and password are required.';
    } else {
        $conn = db_connect();
        $stmt = $conn->prepare('SELECT User_ID, Username, Password_Hash, Role, Dept, Teacher_ID, Active FROM App_User WHERE Username=? LIMIT 1');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();
        
        if ($row && (int)$row['Active'] === 1 && password_verify($password, $row['Password_Hash'])) {
            $_SESSION['user'] = [
                'id' => (int)$row['User_ID'],
                'username' => $row['Username'],
                'role' => normalize_role_name($row['Role']),
                'dept' => $row['Dept'],
                'teacher_id' => $row['Teacher_ID']
            ];
            header('Location: ' . ($redirectTarget ?: 'dashboard.php'));
            exit;
        }
        $error = 'Invalid username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Routine Management Login</title>
    <link rel="stylesheet" href="style/login_style.css">
</head>
<body>

    <div class="login-header">
        <h1 class="login-title">Routine Management System</h1>
        <p class="login-subtitle">Academic Timetable & Resource Scheduling</p>
    </div>

    <div class="card">
        <h2>Sign In</h2>
        
        <?php if ($error): ?>
            <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        
        <form method="post" action="login.php">
            <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirectTarget); ?>">
            
            <div class="form-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" autocomplete="username" required>
            </div>
            
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
            
            <button type="submit">Login</button>
        </form>
        
        <div class="note">
            Default accounts are created via <code>routine_schema.sql</code>. <br>
            Please change your password after your first login.
        </div>
    </div>

</body>
</html>