<?php
// auth.php - shared authentication helpers
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!defined('ROLE_SUPER_ADMIN')) {
    define('ROLE_SUPER_ADMIN', 'super_admin');
    define('ROLE_ROUTINE_CELL_COORDINATOR', 'routine_cell_coordinator');
    define('ROLE_ROUTINE_COMMITTEE', ROLE_ROUTINE_CELL_COORDINATOR);
    define('ROLE_DEPT_MAKER', 'dept_maker');
    define('ROLE_TEACHER', 'teacher');
}

function normalize_role_name(?string $role): string {
    $value = strtolower(trim((string)$role));
    return match ($value) {
        'routine_committee' => ROLE_ROUTINE_CELL_COORDINATOR,
        'routine_cell_coordinator' => ROLE_ROUTINE_CELL_COORDINATOR,
        'superadmin' => ROLE_SUPER_ADMIN,
        'super_admin' => ROLE_SUPER_ADMIN,
        'deptmaker' => ROLE_DEPT_MAKER,
        'dept_maker' => ROLE_DEPT_MAKER,
        'teacher' => ROLE_TEACHER,
        default => $value,
    };
}

function user_role_is(string ...$roles): bool {
    $current = normalize_role_name(current_role());
    foreach ($roles as $role) {
        if ($current === normalize_role_name($role)) {
            return true;
        }
    }
    return false;
}

function db_connect(): mysqli {
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }
    $conn = new mysqli('localhost', 'root', '', 'routine');
    if ($conn->connect_error) {
        die('Database connection failed: ' . $conn->connect_error);
    }
    return $conn;
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function current_role(): ?string {
    $user = current_user();
    return isset($user['role']) ? normalize_role_name($user['role']) : null;
}

function require_login(array $allowedRoles = []): void {
    if (!isset($_SESSION['user'])) {
        $redirect = $_SERVER['REQUEST_URI'] ?? '';
        $location = 'login.php';
        if ($redirect) {
            $location .= '?redirect=' . urlencode($redirect);
        }
        header('Location: ' . $location);
        exit;
    }
    if ($allowedRoles && !user_role_is(...$allowedRoles)) {
        http_response_code(403);
        echo 'Access denied for this role.';
        exit;
    }
}

function user_can_edit_db(): bool {
    return user_role_is(ROLE_SUPER_ADMIN);
}

function user_can_manage_users(): bool {
    return user_role_is(ROLE_SUPER_ADMIN);
}

function user_can_review_clashes(): bool {
    return user_role_is(ROLE_SUPER_ADMIN, ROLE_ROUTINE_CELL_COORDINATOR);
}

function user_can_view_all_routines(): bool {
    return user_role_is(ROLE_SUPER_ADMIN, ROLE_ROUTINE_CELL_COORDINATOR, ROLE_TEACHER, ROLE_DEPT_MAKER);
}

function user_can_build_routine(): bool {
    return user_role_is(ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER);
}

function user_can_manage_department_setup(): bool {
    return user_role_is(ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER);
}

function user_can_manage_bshu_only_teacher_data(): bool {
    $dept = user_department_scope();
    return $dept === 'bshu';
}

function user_department_scope(): ?string {
    $user = current_user();
    if (!$user) {
        return null;
    }
    $dept = $user['dept'] ?? null;
    return $dept ? strtolower(trim($dept)) : null;
}

function canonical_setup_department(?string $dept): ?string {
    $dept = strtolower(trim((string)$dept));
    if ($dept === '') {
        return null;
    }
    return in_array($dept, ['cse1', 'cse2', 'cse3'], true) ? 'cse' : $dept;
}

function user_setup_department_scope(): ?string {
    return canonical_setup_department(user_department_scope());
}

function enforce_department_scope(string $dept): void {
    $scope = user_department_scope();
    $role = current_role();
    if (!$scope) {
        return;
    }
    if ($role === ROLE_DEPT_MAKER) {
        if (strtolower(trim($dept)) !== $scope) {
            http_response_code(403);
            echo 'Access denied: department mismatch.';
            exit;
        }
    }
}

function user_has_department_scope(string $dept): bool {
    $scope = user_department_scope();
    if ($scope === null || $scope === '') {
        return true;
    }
    return strtolower(trim($dept)) === $scope;
}

function user_has_setup_department_scope(string $dept): bool {
    $scope = user_setup_department_scope();
    if ($scope === null || $scope === '') {
        return true;
    }
    return canonical_setup_department($dept) === $scope;
}

function logout_user(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function app_topbar(string $pageTitle = ''): void {
    $user = current_user();
    $username = $user['username'] ?? 'User';
    $role = current_role();
    $roleLabels = [
        ROLE_SUPER_ADMIN => 'Super Admin',
        ROLE_ROUTINE_CELL_COORDINATOR => 'Routine Cell Coordinator',
        ROLE_DEPT_MAKER => 'Departmental Routine Maker',
        ROLE_TEACHER => 'Teacher',
    ];
    $roleLabel = $roleLabels[$role] ?? ucfirst((string)$role);
    ?>
    <style>
        .app-topbar {
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:16px;
            margin:0 0 24px 0;
            padding:12px 16px;
            border:1px solid #ddd;
            border-radius:8px;
            background:#fff;
            box-shadow:0 2px 10px rgba(0,0,0,0.05);
        }
        .app-topbar a { color:#0b5bdb; text-decoration:none; font-weight:600; }
        .app-home-link { min-width:120px; }
        .app-title-wrap { text-align:center; flex:1; }
        .app-title-wrap h1 { margin:0; font-size:22px; line-height:1.2; color:#0b5bdb; }
        .app-page-title { margin-top:3px; color:#555; font-size:13px; }
        .app-profile { position:relative; min-width:120px; display:flex; justify-content:flex-end; }
        .app-profile summary {
            list-style:none;
            cursor:pointer;
            display:flex;
            align-items:center;
            gap:8px;
            font-weight:600;
            color:#222;
        }
        .app-profile summary::-webkit-details-marker { display:none; }
        .app-profile-icon {
            width:32px;
            height:32px;
            border-radius:50%;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            background:#0b5bdb;
            color:#fff;
            font-weight:700;
        }
        .app-profile-menu {
            position:absolute;
            right:0;
            top:42px;
            z-index:50;
            min-width:190px;
            border:1px solid #ddd;
            border-radius:8px;
            background:#fff;
            box-shadow:0 8px 24px rgba(0,0,0,0.12);
            padding:10px;
        }
        .app-profile-name { font-weight:700; color:#222; margin-bottom:4px; }
        .app-profile-role { font-size:12px; color:#666; margin-bottom:8px; }
        .app-profile-menu a { display:block; padding-top:8px; border-top:1px solid #eee; color:#c00; }
        @media (max-width: 700px) {
            .app-topbar { align-items:flex-start; flex-wrap:wrap; }
            .app-title-wrap { order:3; flex-basis:100%; text-align:left; }
        }
    </style>
    <header class="app-topbar">
        <div class="app-home-link"><a href="dashboard.php">Dashboard</a></div>
        <div class="app-title-wrap">
            <h1>Routine Management System</h1>
            <?php if ($pageTitle !== ''): ?>
                <div class="app-page-title"><?php echo htmlspecialchars($pageTitle); ?></div>
            <?php endif; ?>
        </div>
        <details class="app-profile">
            <summary>
                <span class="app-profile-icon"><?php echo htmlspecialchars(strtoupper(substr((string)$username, 0, 1))); ?></span>
                <span>Profile</span>
            </summary>
            <div class="app-profile-menu">
                <div class="app-profile-name"><?php echo htmlspecialchars((string)$username); ?></div>
                <div class="app-profile-role"><?php echo htmlspecialchars((string)$roleLabel); ?></div>
                <a href="logout.php">Logout</a>
            </div>
        </details>
    </header>
    <?php
}
?>
