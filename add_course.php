<?php
require_once __DIR__ . '/auth.php';
$role = current_role();
$deptScope = user_department_scope();
$setupDeptScope = user_setup_department_scope();
require_login([ROLE_SUPER_ADMIN, ROLE_DEPT_MAKER]);
if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) === 'bshu') {
    http_response_code(403);
    echo 'Access denied: BSHU routine maker does not manage courses.';
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Course - Routine Management</title>
   <link rel="stylesheet" href="style/dashboard_style.css">
    <link rel="stylesheet" href="style/data_input_style.css">
</head>
<body>
    <?php app_topbar('Add Course'); ?>
    
    <div class="container">
        <div class="form-shell">
            
            <div class="card form-card">
                <div class="card-header">
                    <h2>Add New Course</h2>
                    <p>Register a new academic module into the curriculum.</p>
                </div>

                <form action="process_course.php" method="post" onsubmit="return validateCourse()">
                    <?php if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu'): ?>
                        <input type="hidden" name="Dept" value="<?php echo htmlspecialchars((string)$setupDeptScope); ?>">
                    <?php endif; ?>

                    <div class="form-group">
                        <label for="Course_Code">Course Code</label>
                        <input type="text" name="Course_Code" id="Course_Code" maxlength="20" placeholder="e.g., CS-501" required>
                    </div>

                    <div class="form-group">
                        <label for="Course_Name">Course Name</label>
                        <input type="text" name="Course_Name" id="Course_Name" placeholder="e.g., Design and Analysis of Algorithms" required>
                    </div>

                    <div class="form-group">
                        <label for="Semester">Semester</label>
                        <input type="number" name="Semester" id="Semester" min="1" max="12" placeholder="e.g., 5" required oninput="updateDeptOptions()">
                    </div>

                    <div class="form-group">
                        <label for="Dept">Department</label>
                        <select name="Dept" id="Dept" required <?php echo ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu') ? 'disabled' : ''; ?>>
                            <option value="">Select Department</option>
                            <?php if ($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu'): ?>
                                <option value="<?php echo htmlspecialchars((string)$setupDeptScope); ?>" selected><?php echo htmlspecialchars((string)$setupDeptScope); ?></option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="Course_Type">Course Type</label>
                        <select name="Course_Type" id="Course_Type" required>
                            <option value="">Select Type</option>
                            <option value="theory">Theory</option>
                            <option value="lab">Lab</option>
                            <option value="custom_special" title="Courses like project, engineering drawing, etc where splitting is allowed">Custom Special (User-defined duration)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="Periods">Periods (per week)</label>
                        <input type="number" name="Periods" id="Periods" min="1" max="20" placeholder="e.g., 4" required>
                    </div>

                    <div class="form-group">
                        <label for="Elective">Elective Status</label>
                        <select name="Elective" id="Elective" required onchange="toggleElectiveGroup()">
                            <option value="0">No (Core Subject)</option>
                            <option value="1">Yes (Elective Subject)</option>
                        </select>
                    </div>

                    <div id="electiveGroupDiv" class="form-group" style="display:none;">
                        <label for="Elective_Group">Elective Group (For Pairing)</label>
                        <p class="form-note">Leave empty if this elective doesn't pair with others. Use the same group name for electives that should pair together.</p>
                        <input type="text" name="Elective_Group" id="Elective_Group" maxlength="20" placeholder="e.g., AI_ML, IoT_Blockchain">
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary">Save Course</button>
                    </div>
                </form>
            </div>

            <div class="footer-note">
                <p><strong>Note:</strong> Ensure the assigned department is consistent with existing teacher and class records.</p>
                <p><strong>Custom Special courses:</strong> Duration is finalized during assignment. They can have multiple teachers and are scheduled as a unified block for the selected number of periods.</p>
            </div>

        </div>
    </div>

<script>
function validateCourse() {
    const id = document.getElementById('Course_Code').value.trim();
    if(!/^[A-Za-z0-9_-]{2,20}$/.test(id)) {
        alert('Course Code must be 2-20 chars (letters, numbers, underscore, hyphen).');
        return false;
    }
    
    const periods = parseInt(document.getElementById('Periods').value, 10);
    if(!(periods > 0)) {
        alert('Periods must be a positive number.');
        return false;
    }
    
    const isElective = document.getElementById('Elective').value === '1';
    const groupInput = document.getElementById('Elective_Group');
    let group = groupInput.value.trim();
    
    if(group) {
        group = group.replace(/\s+/g, '_');
        groupInput.value = group;
    }
    
    if(isElective && group && !/^[A-Za-z0-9_]{2,20}$/.test(group)) {
        alert('Elective Group must be 2-20 chars (letters, numbers, underscore only).');
        return false;
    }
    
    return true;
}

function toggleElectiveGroup() {
    const isElective = document.getElementById('Elective').value === '1';
    document.getElementById('electiveGroupDiv').style.display = isElective ? 'block' : 'none';
}

function updateDeptOptions() {
    if (<?php echo json_encode($role === ROLE_DEPT_MAKER && strtolower((string)$deptScope) !== 'bshu'); ?>) {
        return;
    }
    
    const semInput = document.getElementById('Semester');
    const deptSel = document.getElementById('Dept');
    const sem = parseInt(semInput.value, 10);
    const prev = deptSel.value;
    
    while(deptSel.options.length > 1) { 
        deptSel.remove(1); 
    }
    
    const others = ['it','ece','aiml','ee','bshu'];
    
    if(Number.isFinite(sem)) {
        const unified = ['cse', ...others];
        unified.forEach(v => deptSel.add(new Option(v.toUpperCase(), v)));
        deptSel.disabled = false;
        
        const stillThere = Array.from(deptSel.options).some(o => o.value === prev);
        if(stillThere) deptSel.value = prev; else deptSel.value = '';
    } else {
        deptSel.disabled = true;
        deptSel.value = '';
    }
}
</script>
</body>
</html>
