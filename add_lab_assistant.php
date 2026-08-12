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
    <title>Add Lab Assistant - Routine Management</title>
    <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
</head>
<body>
    <?php app_topbar('Add Lab Assistant'); ?>
    
    <div class="container">
        <div class="form-shell">
            
            <div class="card form-card">
                <div class="card-header">
                    <h2>Add New Lab Assistant</h2>
                    <p>Enter lab staff details and availability into the directory.</p>
                </div>

                <form action="process_lab_assistant.php" method="post" onsubmit="return validateForm()">
                    <?php if ($role === ROLE_DEPT_MAKER): ?>
                        <input type="hidden" name="Dept" value="<?php echo htmlspecialchars((string)$setupDeptScope); ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="Lab_Assistant_ID">Lab Assistant ID</label>
                        <input type="text" name="Lab_Assistant_ID" id="Lab_Assistant_ID" maxlength="10" placeholder="e.g., LAB001" required>
                    </div>

                    <div class="form-group">
                        <label for="Lab_Assistant_Name">Full Name</label>
                        <input type="text" name="Lab_Assistant_Name" id="Lab_Assistant_Name" placeholder="e.g., John Smith" required>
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

                    <div class="form-group">
                        <label for="Days">Available Days</label>
                        <p class="form-note">Hold <strong>Ctrl</strong> (Windows) or <strong>Cmd</strong> (Mac) to select multiple days.</p>
                        <select name="Days[]" id="Days" multiple class="multi-select" required>
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                            <option value="Saturday">Saturday</option>
                        </select>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary">Save Lab Assistant Profile</button>
                    </div>
                </form>
            </div>

            <div class="footer-note">
                <p><strong>Note:</strong> At least one available day is required to schedule lab classes.</p>
            </div>

        </div>
    </div>

<script>
function validateForm() {
    const id = document.getElementById('Lab_Assistant_ID').value.trim();
    if (!/^[A-Za-z0-9_-]{2,10}$/.test(id)) {
        alert('Lab Assistant ID must be 2-10 chars (letters, numbers, underscore, hyphen).');
        return false;
    }

    const daysSelect = document.getElementById('Days');
    let selected = 0;
    for (let i = 0; i < daysSelect.options.length; i++) {
        if (daysSelect.options[i].selected) selected++;
    }
    if (selected === 0) {
        alert('Please select at least one available day.');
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