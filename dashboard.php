<?php
require_once __DIR__ . '/auth.php';
require_login();

$user = current_user();
$role = current_role();
$roleLabels = [
    ROLE_SUPER_ADMIN => 'Super Admin',
    ROLE_ROUTINE_CELL_COORDINATOR => 'Routine Cell Coordinator',
    ROLE_DEPT_MAKER => 'Departmental Routine Maker',
    ROLE_TEACHER => 'Teacher'
];
$label = $roleLabels[$role] ?? ucfirst((string)$role);
?>
<!DOCTYPE html>
<html lang="en" translate="no">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Routine Dashboard</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
</head>
<body>
    <?php app_topbar('Dashboard'); ?>
    
    <main class="container">
        <header class="dashboard-header">
            <div class="header-titles">
                <h2>Welcome, <?php echo htmlspecialchars($user['username']); ?></h2>
                <div class="pill"><?php echo htmlspecialchars($label); ?></div>
            </div>
            
            <?php if (!empty($user['dept'])): ?>
                <div class="meta">
                    <strong>Department Scope:</strong> <?php echo htmlspecialchars(strtoupper($user['dept'])); ?>
                </div>
            <?php endif; ?>
        </header>

        <div class="card-grid">
            <?php if (user_can_edit_db()): ?>
                <div class="card">
                    <h3>DB Administration</h3>
                    <div class="action-list">
                        <a href="add_teacher.php">Add Teacher</a>
                        <a href="add_course.php">Add Course</a>
                        <a href="add_class.php">Add Batch</a>
                        <a href="add_assignment.php">Assign Course</a>
                        <a href="add_lab.php">Add Lab</a>
                        <a href="manage_users.php">Manage Users</a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (user_can_build_routine()): ?>
                <div class="card">
                    <h3>Routine Builder</h3>
                    <p>Create or adjust weekly schedules within your scope.</p>
                    <div class="action-list">
                        <a href="add_routine.php" class="btn-primary">Open Routine Grid</a>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card">
                <h3>View Routines</h3>
                <p>Browse department-wide, cross-department, or personal timetables.</p>
                <div class="action-list">
                    <a href="view_routine.php" class="btn-primary">Open Viewer</a>
                </div>
            </div>

            <?php if (user_can_review_clashes()): ?>
                <div class="card">
                    <h3>Clash Review</h3>
                    <p>Review cross-department collisions before routine changes.</p>
                    <div class="action-list">
                        <a href="clash_review.php" class="btn-primary">Open Clash Review</a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (current_role() === ROLE_DEPT_MAKER): ?>
                <?php $isBshuDeptMaker = strtolower((string)($user['dept'] ?? '')) === 'bshu'; ?>
                <div class="card">
                    <h3>Department Setup</h3>
                    <p class="scope-warning"><?php echo htmlspecialchars(strtoupper((string)($user['dept'] ?? ''))); ?> scope only.</p>
                    <div class="action-list">
                        <a href="add_teacher.php">Add Teacher</a>
                        <a href="add_lab_assistant.php">Add Lab Assistant</a>
                        <a href="add_lab.php">Add Lab</a>
                        <?php if (!$isBshuDeptMaker): ?>
                            <a href="add_course.php">Add Course</a>
                            <a href="add_class.php">Add Batch</a>
                            <a href="add_assignment.php">Assign Course</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
