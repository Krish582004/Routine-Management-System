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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Teacher - Routine Management</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
</head>
<body>
    <?php app_topbar('Add Teacher'); ?>
    
    <div class="container">
        <div class="form-shell">
            
            <div class="card form-card">
                <div class="card-header">
                    <h2>Add New Teacher</h2>
                    <p>Enter faculty details into the system directory.</p>
                </div>

                <form action="process_teacher.php" method="post" onsubmit="return validateForm()">
                    <?php if ($role === ROLE_DEPT_MAKER): ?>
                        <input type="hidden" name="Dept" value="<?php echo htmlspecialchars((string)$setupDeptScope); ?>">
                    <?php endif; ?>
                    
                    <div class="form-group">
                        <label for="Teacher_ID">Teacher ID</label>
                        <input type="text" id="Teacher_ID" name="Teacher_ID" maxlength="10" placeholder="e.g., TCH001" required>
                    </div>

                    <div class="form-group">
                        <label for="Teacher_Name">Full Name</label>
                        <input type="text" id="Teacher_Name" name="Teacher_Name" placeholder="e.g., Jane Doe" required>
                    </div>

                    <div class="form-group">
                        <label for="Dept">Department</label>
                        <select name="Dept" id="Dept" <?php echo ($role === ROLE_DEPT_MAKER) ? 'disabled' : ''; ?> required>
                            <option value="">Select Department</option>
                            <?php if ($role === ROLE_DEPT_MAKER): ?>
                                <option value="<?php echo htmlspecialchars((string)$setupDeptScope); ?>" selected><?php echo htmlspecialchars((string)$setupDeptScope); ?></option>
                            <?php else: ?>
                                <option value="cse">Computer Science (CSE)</option>
                                <option value="it">Information Technology (IT)</option>
                                <option value="ece">Electronics (ECE)</option>
                                <option value="aiml">AI & ML</option>
                                <option value="ee">Electrical (EE)</option>
                                <option value="bshu">Basic Sciences (BSHU)</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="Regular">Employment Type</label>
                        <select name="Regular" id="Regular" onchange="toggleDays()" required>
                            <option value="1">Permanent (Regular)</option>
                            <option value="0">Visiting (Part-time)</option>
                        </select>
                    </div>

                    <div id="daysDiv" class="form-group" style="display:none;">
                        <label for="Days">Available Days (For Visiting Faculty)</label>
                        <p class="form-note">Hold <strong>Ctrl</strong> (Windows) or <strong>Cmd</strong> (Mac) to select multiple days.</p>
                        <select name="Days[]" id="Days" multiple class="multi-select">
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                            <option value="Saturday">Saturday</option>
                        </select>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary">Save Teacher Profile</button>
                    </div>
                </form>
            </div>
            
            <div class="footer-note">
                <p><strong>Note:</strong> Visiting teachers must have at least one available day selected to appear in scheduling routines.</p>
            </div>

        </div>
    </div>

<script>
function toggleDays() {
    const regular = document.getElementById('Regular').value;
    const daysDiv = document.getElementById('daysDiv');
    if (regular === '0') {
        daysDiv.style.display = 'block';
    } else {
        daysDiv.style.display = 'none';
        const daysSelect = document.getElementById('Days');
        for (let i = 0; i < daysSelect.options.length; i++) {
            daysSelect.options[i].selected = false;
        }
    }
}

function validateForm() {
    const regular = document.getElementById('Regular').value;
    if (regular === '0') {
        const daysSelect = document.getElementById('Days');
        let selected = 0;
        for (let i = 0; i < daysSelect.options.length; i++) {
            if (daysSelect.options[i].selected) selected++;
        }
        if (selected === 0) {
            alert('Please select at least one available day for a visiting teacher.');
            return false;
        }
    }
    return true;
}

window.addEventListener('DOMContentLoaded', toggleDays);
</script>
</body>
</html>