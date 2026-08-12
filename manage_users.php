<?php
require_once __DIR__ . '/auth.php';
require_login([ROLE_SUPER_ADMIN]);

$conn = db_connect();
$allowedRoles = [ROLE_SUPER_ADMIN, ROLE_ROUTINE_CELL_COORDINATOR, ROLE_DEPT_MAKER, ROLE_TEACHER];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $role = normalize_role_name($_POST['role'] ?? '');
        $dept = trim($_POST['dept'] ?? '');
        $teacherId = trim($_POST['teacher_id'] ?? '');
        $active = isset($_POST['active']) ? 1 : 0;
        if ($username === '' || $password === '') {
            $error = 'Username and password are required.';
        } elseif (!in_array($role, $allowedRoles, true)) {
            $error = 'Invalid role selected.';
        } elseif (in_array($role, [ROLE_DEPT_MAKER, ROLE_TEACHER], true) && $dept === '') {
            $error = 'Department is required for department makers and teachers.';
        } elseif ($role === ROLE_TEACHER && $teacherId === '') {
            $error = 'Teacher ID is required for teacher accounts.';
        } else {
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmt = $conn->prepare('INSERT INTO App_User (Username, Password_Hash, Role, Dept, Teacher_ID, Active) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('sssssi', $username, $hash, $role, $dept, $teacherId, $active);
            if ($stmt->execute()) {
                $message = 'User added successfully.';
            } else {
                $error = 'Could not add user: ' . $stmt->error;
            }
            $stmt->close();
        }
    } elseif ($action === 'update') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $role = normalize_role_name($_POST['role'] ?? '');
        $dept = trim($_POST['dept'] ?? '');
        $teacherId = trim($_POST['teacher_id'] ?? '');
        $active = isset($_POST['active']) ? 1 : 0;
        $newPassword = trim($_POST['password'] ?? '');
        if ($userId <= 0) {
            $error = 'Invalid user.';
        } elseif (!in_array($role, $allowedRoles, true)) {
            $error = 'Invalid role selected.';
        } elseif (in_array($role, [ROLE_DEPT_MAKER, ROLE_TEACHER], true) && $dept === '') {
            $error = 'Department is required for department makers and teachers.';
        } elseif ($role === ROLE_TEACHER && $teacherId === '') {
            $error = 'Teacher ID is required for teacher accounts.';
        } else {
            if ($newPassword !== '') {
                $hash = password_hash($newPassword, PASSWORD_BCRYPT);
                $stmt = $conn->prepare('UPDATE App_User SET Role=?, Dept=?, Teacher_ID=?, Active=?, Password_Hash=? WHERE User_ID=?');
                $stmt->bind_param('sssisi', $role, $dept, $teacherId, $active, $hash, $userId);
            } else {
                $stmt = $conn->prepare('UPDATE App_User SET Role=?, Dept=?, Teacher_ID=?, Active=? WHERE User_ID=?');
                $stmt->bind_param('sssii', $role, $dept, $teacherId, $active, $userId);
            }
            if ($stmt->execute()) {
                $message = 'User updated successfully.';
            } else {
                $error = 'Could not update user: ' . $stmt->error;
            }
            $stmt->close();
        }
    }
}

$users = [];
$res = $conn->query('SELECT User_ID, Username, Role, Dept, Teacher_ID, Active, Created_At FROM App_User ORDER BY Username');
while ($row = $res->fetch_assoc()) {
    $users[] = $row;
}
$res->close();
$conn->close();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Manage Users</title>
    <style>
        body { font-family: Arial, sans-serif; margin:24px; background:#f4f6fb; }
        h1 { margin-top:0; }
        .card { background:#fff; border-radius:8px; padding:18px; box-shadow:0 4px 12px rgba(0,0,0,0.08); margin-top:18px; }
        table { width:100%; border-collapse:collapse; margin-top:12px; }
        th, td { border:1px solid #ddd; padding:8px; text-align:left; vertical-align:top; }
        th { background:#f0f2f7; }
        input[type=text], input[type=password], select { padding:6px; width:100%; box-sizing:border-box; }
        .row-form { display:grid; grid-template-columns: 1.1fr 1fr 1fr 1fr 1fr 0.6fr 0.8fr; gap:8px; align-items:end; }
        .actions { margin-top:10px; display:flex; gap:8px; }
        .message { color:#0a7a2f; }
        .error { color:#b00020; }
        .small { font-size:12px; color:#666; }
        @media (max-width: 1200px) { .row-form { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <?php app_topbar('Manage Users'); ?>
    <h1>Manage Users</h1>
    <div class="small">Create or update login accounts and their role scope.</div>

    <?php if ($message): ?><div class="message"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="error"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <div class="card">
        <h2>Add User</h2>
        <form method="post" action="manage_users.php">
            <input type="hidden" name="action" value="add">
            <div class="row-form">
                <div>
                    <label>Username</label>
                    <input type="text" name="username" required>
                </div>
                <div>
                    <label>Password</label>
                    <input type="password" name="password" required>
                </div>
                <div>
                    <label>Role</label>
                    <select name="role" required>
                        <option value="super_admin">super_admin</option>
                        <option value="routine_cell_coordinator">routine_cell_coordinator</option>
                        <option value="dept_maker">dept_maker</option>
                        <option value="teacher">teacher</option>
                    </select>
                </div>
                <div>
                    <label>Dept</label>
                    <input type="text" name="dept" placeholder="cse1, it, bshu">
                </div>
                <div>
                    <label>Teacher ID</label>
                    <input type="text" name="teacher_id">
                </div>
                <div>
                    <label>Active</label>
                    <input type="checkbox" name="active" checked>
                </div>
                <div>
                    <button type="submit">Add</button>
                </div>
            </div>
        </form>
    </div>

    <div class="card">
        <h2>Existing Users</h2>
        <?php if (empty($users)): ?>
            <p>No users found.</p>
        <?php else: ?>
            <?php foreach ($users as $userRow): ?>
                <form method="post" action="manage_users.php" style="margin-bottom:14px;">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="user_id" value="<?php echo (int)$userRow['User_ID']; ?>">
                    <div class="row-form">
                        <div>
                            <label>Username</label>
                            <input type="text" value="<?php echo htmlspecialchars($userRow['Username']); ?>" disabled>
                        </div>
                        <div>
                            <label>New Password</label>
                            <input type="password" name="password" placeholder="Leave blank to keep current">
                        </div>
                        <div>
                            <label>Role</label>
                            <select name="role" required>
                                <option value="super_admin" <?php echo $userRow['Role'] === ROLE_SUPER_ADMIN ? 'selected' : ''; ?>>super_admin</option>
                                <option value="routine_cell_coordinator" <?php echo $userRow['Role'] === ROLE_ROUTINE_CELL_COORDINATOR ? 'selected' : ''; ?>>routine_cell_coordinator</option>
                                <option value="dept_maker" <?php echo $userRow['Role'] === ROLE_DEPT_MAKER ? 'selected' : ''; ?>>dept_maker</option>
                                <option value="teacher" <?php echo $userRow['Role'] === ROLE_TEACHER ? 'selected' : ''; ?>>teacher</option>
                            </select>
                        </div>
                        <div>
                            <label>Dept</label>
                            <input type="text" name="dept" value="<?php echo htmlspecialchars((string)$userRow['Dept']); ?>">
                        </div>
                        <div>
                            <label>Teacher ID</label>
                            <input type="text" name="teacher_id" value="<?php echo htmlspecialchars((string)$userRow['Teacher_ID']); ?>">
                        </div>
                        <div>
                            <label>Active</label>
                            <input type="checkbox" name="active" <?php echo ((int)$userRow['Active'] === 1) ? 'checked' : ''; ?>>
                        </div>
                        <div>
                            <button type="submit">Save</button>
                        </div>
                    </div>
                </form>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</body>
</html>
