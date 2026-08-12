<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
$setupDeptScope = user_setup_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Lab - Routine Management</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
</head>
<body>
    <?php app_topbar('Add Lab'); ?>
    
    <div class="container">
        <div class="form-shell">
            
            <div class="card form-card">
                <div class="card-header">
                    <h2>Add New Lab</h2>
                    <p>Register a new laboratory facility into the system.</p>
                </div>

                <form action="process_lab.php" method="post" onsubmit="return validateForm()">
                    <?php if ($role === ROLE_DEPT_MAKER): ?>
                        <input type="hidden" name="Dept" value="<?php echo htmlspecialchars((string)$setupDeptScope); ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="Lab_ID">Lab ID</label>
                        <input type="text" name="Lab_ID" id="Lab_ID" maxlength="20" placeholder="e.g., LAB-101" required>
                    </div>

                    <div class="form-group">
                        <label for="Lab_Name">Lab Name</label>
                        <input type="text" name="Lab_Name" id="Lab_Name" placeholder="e.g., Networking Lab" required>
                    </div>

                    <div class="form-group">
                        <label for="Dept">Department</label>
                        <select name="Dept" id="Dept" required <?php echo ($role === ROLE_DEPT_MAKER) ? 'disabled' : ''; ?>>
                            <option value="">Select Department</option>
                            <option value="cse">Computer Science (CSE)</option>
                            <option value="it">Information Technology (IT)</option>
                            <option value="ece">Electronics (ECE)</option>
                            <option value="aiml">AI & ML</option>
                            <option value="ee">Electrical (EE)</option>
                            <option value="bshu">Basic Sciences (BSHU)</option>
                        </select>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary">Save Lab Facility</button>
                    </div>
                </form>
            </div>

            <div class="footer-note">
                <p><strong>Note:</strong> Lab IDs must be unique. Department makers can only add labs for their assigned department.</p>
            </div>

        </div>
    </div>

<script>
function validateForm() {
    const id = document.getElementById('Lab_ID').value.trim();
    if (!/^[A-Za-z0-9_-]{2,20}$/.test(id)) {
        alert('Lab ID must be 2-20 chars (letters, numbers, underscore, hyphen).');
        return false;
    }
    return true;
}

window.addEventListener('DOMContentLoaded', () => {
    const role = <?php echo json_encode($role); ?>;
    const deptScope = <?php echo json_encode((string)$setupDeptScope); ?>;
    const deptSel = document.getElementById('Dept');
    
    if (role === 'dept_maker' && deptSel) {
        for (let i = 0; i < deptSel.options.length; i++) {
            if (String(deptSel.options[i].value).toLowerCase() === String(deptScope).toLowerCase()) {
                deptSel.value = deptSel.options[i].value;
                break;
            }
        }
    }
});
</script>
</body>
</html>