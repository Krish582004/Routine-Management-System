<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu') {
    http_response_code(403);
    echo 'Access denied: BSHU routine maker does not manage batches.';
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Batch - Routine Management</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
</head>
<body>
    <?php app_topbar('Add Batch'); ?>
    
    <div class="container">
        <div class="form-shell">
            
            <div class="card form-card">
                <div class="card-header">
                    <h2>Add New Batch</h2>
                    <p>Define a new class cohort for routine scheduling.</p>
                </div>

                <form action="process_class.php" method="post" onsubmit="return validateClass()">
                    <?php if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu'): ?>
                        <input type="hidden" name="Dept" value="<?php echo htmlspecialchars($deptScope); ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="Dept">Department</label>
                        <select name="Dept" id="Dept" required <?php echo ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu') ? 'disabled' : ''; ?>>
                            <option value="">Select Department</option>
                            <?php if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu'): ?>
                                <option value="<?php echo htmlspecialchars($deptScope); ?>" selected><?php echo htmlspecialchars($deptScope); ?></option>
                            <?php else: ?>
                                <option value="cse1">Computer Science 1 (CSE1)</option>
                                <option value="cse2">Computer Science 2 (CSE2)</option>
                                <option value="cse3">Computer Science 3 (CSE3)</option>
                                <option value="it">Information Technology (IT)</option>
                                <option value="ece">Electronics (ECE)</option>
                                <option value="aiml">AI & ML</option>
                                <option value="ee">Electrical (EE)</option>
                                <option value="bshu">Basic Sciences (BSHU)</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="Semester">Semester</label>
                        <input type="number" name="Semester" id="Semester" min="1" max="12" placeholder="e.g., 5" required>
                    </div>

                    <div class="form-group">
                        <label for="Class_Group">Class Group (Section)</label>
                        <select name="Class_Group" id="Class_Group" required>
                            <option value="">Select Group</option>
                            <option value="A">Section A</option>
                            <option value="B">Section B</option>
                            <option value="ALL">Combined (ALL)</option>
                        </select>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary">Save Batch</button>
                    </div>
                </form>
            </div>

            <div class="footer-note">
                <p><strong>Note:</strong> The Class Group should uniquely identify a cohort or section within a specific department and semester.</p>
            </div>

        </div>
    </div>

<script>
function validateClass() {
    const cg = document.getElementById('Class_Group').value;
    if(!cg) {
        alert('Please select a Class Group.');
        return false;
    }
    return true;
}
</script>
</body>
</html>
