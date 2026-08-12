-- Routine Management System Database Schema

SET FOREIGN_KEY_CHECKS=0;

-- 1. Teacher Table
DROP TABLE IF EXISTS Teacher;
CREATE TABLE Teacher (
    Teacher_ID VARCHAR(10) PRIMARY KEY,
    Teacher_Name VARCHAR(100) NOT NULL,
    Dept VARCHAR(50) NOT NULL,
    Regular BOOLEAN DEFAULT TRUE
) ENGINE=InnoDB;

-- 1a. Lab Assistant Table
DROP TABLE IF EXISTS Lab_Assistant;
CREATE TABLE Lab_Assistant (
    Lab_Assistant_ID VARCHAR(10) PRIMARY KEY,
    Lab_Assistant_Name VARCHAR(100) NOT NULL,
    Dept VARCHAR(50) NOT NULL
) ENGINE=InnoDB;

-- 1a-2. Lab (rooms) Table
DROP TABLE IF EXISTS Lab;
CREATE TABLE Lab (
    Lab_ID VARCHAR(20) PRIMARY KEY,
    Lab_Name VARCHAR(100) NOT NULL,
    Dept VARCHAR(50) NOT NULL
) ENGINE=InnoDB;

-- 1b. Application Users (login accounts)
DROP TABLE IF EXISTS App_User;
CREATE TABLE App_User (
    User_ID INT AUTO_INCREMENT PRIMARY KEY,
    Username VARCHAR(50) NOT NULL UNIQUE,
    Password_Hash VARCHAR(255) NOT NULL,
    Role ENUM('super_admin','routine_cell_coordinator','dept_maker','teacher') NOT NULL,
    Dept VARCHAR(50) DEFAULT NULL,
    Teacher_ID VARCHAR(10) DEFAULT NULL,
    Active BOOLEAN DEFAULT TRUE,
    Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_app_user_teacher FOREIGN KEY (Teacher_ID)
        REFERENCES Teacher(Teacher_ID)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 2. Course Table
DROP TABLE IF EXISTS Course;
CREATE TABLE Course (
    Course_Code VARCHAR(20) NOT NULL,
    Course_Name VARCHAR(100) NOT NULL,
    Dept VARCHAR(50) NOT NULL,
    Semester INT NOT NULL,
    Course_Type ENUM('theory','lab','custom_special') NOT NULL,
    Periods INT NOT NULL,
    Elective BOOLEAN DEFAULT FALSE,
    Elective_Group VARCHAR(20) DEFAULT NULL,
    PRIMARY KEY (Course_Code, Dept)
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS=1;

-- 3. Batch Table
DROP TABLE IF EXISTS Batch;
CREATE TABLE Batch (
    Dept VARCHAR(50) NOT NULL,
    Semester INT NOT NULL,
    Class_Group ENUM('A','B','ALL') NOT NULL,
    PRIMARY KEY (Dept, Semester, Class_Group)
) ENGINE=InnoDB;

-- 4. Teacher Availability
DROP TABLE IF EXISTS Teacher_Availability;
CREATE TABLE Teacher_Availability (
  Availability_ID INT AUTO_INCREMENT PRIMARY KEY,
  Teacher_ID VARCHAR(10) NOT NULL,
  Available_Day ENUM('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday') NOT NULL,
  UNIQUE (Teacher_ID, Available_Day),
  CONSTRAINT fk_ta_teacher FOREIGN KEY (Teacher_ID)
    REFERENCES Teacher(Teacher_ID)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 4b. Lab Assistant Availability
DROP TABLE IF EXISTS Lab_Assistant_Availability;
CREATE TABLE Lab_Assistant_Availability (
    Availability_ID INT AUTO_INCREMENT PRIMARY KEY,
    Lab_Assistant_ID VARCHAR(10) NOT NULL,
    Available_Day ENUM('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday') NOT NULL,
    UNIQUE (Lab_Assistant_ID, Available_Day),
    CONSTRAINT fk_laa_assistant FOREIGN KEY (Lab_Assistant_ID)
        REFERENCES Lab_Assistant(Lab_Assistant_ID)
        ON DELETE CASCADE
        ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 5. Class Table
DROP TABLE IF EXISTS Class;
CREATE TABLE Class (
    Class_ID INT PRIMARY KEY AUTO_INCREMENT,
    Course_Code VARCHAR(20) NOT NULL,
    Teacher_ID VARCHAR(10) DEFAULT NULL,
    Lab_Assistant_ID VARCHAR(10) DEFAULT NULL,
    Dept VARCHAR(50) NOT NULL,
    Semester INT NOT NULL,
    Class_Group ENUM('A','B','ALL') NOT NULL,
    Academic_Year VARCHAR(20) NOT NULL,
    UNIQUE KEY uq_class_unique (Course_Code, Teacher_ID, Dept, Semester, Class_Group, Academic_Year),
    CONSTRAINT fk_class_course FOREIGN KEY (Course_Code, Dept)
        REFERENCES Course(Course_Code, Dept)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_class_teacher FOREIGN KEY (Teacher_ID)
        REFERENCES Teacher(Teacher_ID)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_class_lab_assistant FOREIGN KEY (Lab_Assistant_ID)
        REFERENCES Lab_Assistant(Lab_Assistant_ID)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_class_batch FOREIGN KEY (Dept, Semester, Class_Group)
        REFERENCES Batch(Dept, Semester, Class_Group)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 5b. Class_Lab (allowed labs per class)
DROP TABLE IF EXISTS Class_Lab;
CREATE TABLE Class_Lab (
    Class_ID INT NOT NULL,
    Lab_ID VARCHAR(20) NOT NULL,
    PRIMARY KEY (Class_ID, Lab_ID),
    CONSTRAINT fk_class_lab_class FOREIGN KEY (Class_ID)
        REFERENCES Class(Class_ID)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_class_lab_lab FOREIGN KEY (Lab_ID)
        REFERENCES Lab(Lab_ID)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 7. Class_Teacher (junction for multiple teachers per class)
DROP TABLE IF EXISTS Class_Teacher;
CREATE TABLE Class_Teacher (
    Class_ID INT NOT NULL,
    Teacher_ID VARCHAR(10) NOT NULL,
    PRIMARY KEY (Class_ID, Teacher_ID),
    CONSTRAINT fk_ct_class FOREIGN KEY (Class_ID)
        REFERENCES Class(Class_ID)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ct_teacher FOREIGN KEY (Teacher_ID)
        REFERENCES Teacher(Teacher_ID)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 6. Routine Table
DROP TABLE IF EXISTS Routine;
CREATE TABLE Routine (
    Routine_ID INT PRIMARY KEY AUTO_INCREMENT,
    Academic_Year VARCHAR(20) NOT NULL,
    Dept VARCHAR(50) NOT NULL,
    Semester INT NOT NULL,
    Class_Group ENUM('A','B','ALL'),
    Course_Code VARCHAR(20) NOT NULL,
    Teacher_ID VARCHAR(10),
    Lab_Assistant_ID VARCHAR(10) DEFAULT NULL,
    Lab_ID VARCHAR(20) DEFAULT NULL,
    Class_Day INT,
    Class_Period INT,
    CONSTRAINT fk_routine_course FOREIGN KEY (Course_Code, Dept)
        REFERENCES Course(Course_Code, Dept)
        ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (Teacher_ID) REFERENCES Teacher(Teacher_ID)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_routine_lab_assistant FOREIGN KEY (Lab_Assistant_ID)
        REFERENCES Lab_Assistant(Lab_Assistant_ID)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_routine_lab FOREIGN KEY (Lab_ID)
        REFERENCES Lab(Lab_ID)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_routine_batch FOREIGN KEY (Dept, Semester, Class_Group)
        REFERENCES Batch(Dept, Semester, Class_Group)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Require lab assistant for lab classes only
-- 3) Update lab assistant requirement triggers to allow PROJ- custom special in sem 7/8
DROP TRIGGER IF EXISTS check_lab_assistant_required_insert;
DELIMITER $$
CREATE TRIGGER check_lab_assistant_required_insert
BEFORE INSERT ON Class
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab','custom_special');

    SELECT Course_Type INTO v_type
    FROM Course
    WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
    LIMIT 1;

    IF v_type = 'lab' OR v_type = 'custom_special' THEN
        IF NOT (
            v_type = 'custom_special'
            AND NEW.Semester IN (7, 8)
            AND UPPER(TRIM(NEW.Course_Code)) LIKE 'PROJ-%'
        ) THEN
            IF NEW.Lab_Assistant_ID IS NULL OR TRIM(NEW.Lab_Assistant_ID) = '' THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: Lab assistant is required for lab and custom special classes.';
            END IF;
        END IF;
    ELSE
        SET NEW.Lab_Assistant_ID = NULL;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS check_lab_assistant_required_update;
DELIMITER $$
CREATE TRIGGER check_lab_assistant_required_update
BEFORE UPDATE ON Class
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab','custom_special');

    SELECT Course_Type INTO v_type
    FROM Course
    WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
    LIMIT 1;

    IF v_type = 'lab' OR v_type = 'custom_special' THEN
        IF NOT (
            v_type = 'custom_special'
            AND NEW.Semester IN (7, 8)
            AND UPPER(TRIM(NEW.Course_Code)) LIKE 'PROJ-%'
        ) THEN
            IF NEW.Lab_Assistant_ID IS NULL OR TRIM(NEW.Lab_Assistant_ID) = '' THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: Lab assistant is required for lab and custom special classes.';
            END IF;
        END IF;
    ELSE
        SET NEW.Lab_Assistant_ID = NULL;
    END IF;
END$$
DELIMITER ;

-- 4) Teacher load triggers: allow NULL Teacher_ID (warning-only)
DROP TRIGGER IF EXISTS check_teacher_class_limit_insert;
DELIMITER $$
CREATE TRIGGER check_teacher_class_limit_insert
BEFORE INSERT ON Class
FOR EACH ROW
BEGIN
    DECLARE v_sem INT;
    DECLARE v_ay VARCHAR(20);
    DECLARE v_type VARCHAR(30) DEFAULT '';
    DECLARE v_theory_count INT DEFAULT 0;

    IF NEW.Teacher_ID IS NOT NULL AND TRIM(NEW.Teacher_ID) <> '' THEN
        SET v_sem = NEW.Semester;
        SET v_ay = NEW.Academic_Year;
        SELECT Course_Type INTO v_type
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_type = 'theory' THEN
            SELECT COUNT(*) INTO v_theory_count FROM (
                SELECT DISTINCT x.Class_ID FROM (
                    SELECT c.Class_ID
                    FROM Class c
                    JOIN Course co ON co.Course_Code=c.Course_Code AND co.Dept=c.Dept
                    WHERE c.Teacher_ID = NEW.Teacher_ID
                      AND c.Semester = v_sem
                      AND c.Academic_Year = v_ay
                      AND co.Course_Type = 'theory'
                    UNION
                    SELECT ct.Class_ID
                    FROM Class_Teacher ct
                    JOIN Class c2 ON c2.Class_ID = ct.Class_ID
                    JOIN Course co2 ON co2.Course_Code=c2.Course_Code AND co2.Dept=c2.Dept
                    WHERE ct.Teacher_ID = NEW.Teacher_ID
                      AND c2.Semester = v_sem
                      AND c2.Academic_Year = v_ay
                      AND co2.Course_Type = 'theory'
                ) x
            ) t;
            IF v_theory_count >= 4 THEN
                -- Warning only: allow insert; UI shows alert for >=4 theory classes.
                SET v_theory_count = v_theory_count;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS check_teacher_class_limit_update;
DELIMITER $$
CREATE TRIGGER check_teacher_class_limit_update
BEFORE UPDATE ON Class
FOR EACH ROW
BEGIN
    DECLARE v_sem INT;
    DECLARE v_ay VARCHAR(20);
    DECLARE v_type VARCHAR(30) DEFAULT '';
    DECLARE v_theory_others INT DEFAULT 0;

    IF NEW.Teacher_ID IS NOT NULL AND TRIM(NEW.Teacher_ID) <> '' THEN
        SET v_sem = NEW.Semester;
        SET v_ay = NEW.Academic_Year;
        SELECT Course_Type INTO v_type
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_type = 'theory' THEN
            SELECT COUNT(*) INTO v_theory_others FROM (
                SELECT DISTINCT x.Class_ID FROM (
                    SELECT c.Class_ID
                    FROM Class c
                    JOIN Course co ON co.Course_Code=c.Course_Code AND co.Dept=c.Dept
                    WHERE c.Teacher_ID = NEW.Teacher_ID
                      AND c.Semester = v_sem
                      AND c.Academic_Year = v_ay
                      AND co.Course_Type = 'theory'
                      AND c.Class_ID <> NEW.Class_ID
                    UNION
                    SELECT ct.Class_ID
                    FROM Class_Teacher ct
                    JOIN Class c2 ON c2.Class_ID = ct.Class_ID
                    JOIN Course co2 ON co2.Course_Code=c2.Course_Code AND co2.Dept=c2.Dept
                    WHERE ct.Teacher_ID = NEW.Teacher_ID
                      AND c2.Semester = v_sem
                      AND c2.Academic_Year = v_ay
                      AND co2.Course_Type = 'theory'
                      AND c2.Class_ID <> NEW.Class_ID
                ) x
            ) t;
            IF v_theory_others >= 4 THEN
                -- Warning only: allow update; UI shows alert for >=4 theory classes.
                SET v_theory_others = v_theory_others;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Class_Teacher insert trigger: keep only theory cap; remove lab hard cap logic
DROP TRIGGER IF EXISTS check_teacher_class_limit_ct_insert;
DELIMITER $$
CREATE TRIGGER check_teacher_class_limit_ct_insert
BEFORE INSERT ON Class_Teacher
FOR EACH ROW
BEGIN
    DECLARE v_sem INT;
    DECLARE v_ay VARCHAR(20);
    DECLARE v_type ENUM('theory','lab');
    DECLARE v_theory_count INT DEFAULT 0;

    SELECT c.Semester, c.Academic_Year, co.Course_Type
      INTO v_sem, v_ay, v_type
    FROM Class c
    JOIN Course co ON co.Course_Code=c.Course_Code AND co.Dept=c.Dept
    WHERE c.Class_ID = NEW.Class_ID
    LIMIT 1;

    IF v_type = 'theory' THEN
        SELECT COUNT(*) INTO v_theory_count FROM (
            SELECT DISTINCT x.Class_ID FROM (
                SELECT c.Class_ID
                FROM Class c
                JOIN Course co ON co.Course_Code=c.Course_Code AND co.Dept=c.Dept
                WHERE c.Teacher_ID = NEW.Teacher_ID
                  AND c.Semester = v_sem
                  AND c.Academic_Year = v_ay
                  AND co.Course_Type = 'theory'
                UNION
                SELECT ct.Class_ID
                FROM Class_Teacher ct
                JOIN Class c2 ON c2.Class_ID = ct.Class_ID
                JOIN Course co2 ON co2.Course_Code=c2.Course_Code AND co2.Dept=c2.Dept
                WHERE ct.Teacher_ID = NEW.Teacher_ID
                  AND c2.Semester = v_sem
                  AND c2.Academic_Year = v_ay
                  AND co2.Course_Type = 'theory'
            ) x
        ) t;
        IF v_theory_count >= 4 THEN
            -- Warning only: allow insert; UI shows alert for >=4 theory classes.
            SET v_theory_count = v_theory_count;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Triggers: special classes are unique per Dept + Semester by Course_Code
DROP TRIGGER IF EXISTS routine_special_unique_insert;
DELIMITER $$
CREATE TRIGGER routine_special_unique_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    IF UPPER(TRIM(NEW.Course_Code)) IN ('MAR','MOOCS','LIBRARY','EXTRA_CURRICULAR','SPORTS','REMEDIAL','MENTORING') THEN
        IF EXISTS (
            SELECT 1
            FROM Routine r
            WHERE r.Dept = NEW.Dept
              AND r.Semester = NEW.Semester
              AND UPPER(TRIM(r.Course_Code)) = UPPER(TRIM(NEW.Course_Code))
        ) THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Error: Special class can be assigned only once per department and semester.';
        END IF;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS routine_special_unique_update;
DELIMITER $$
CREATE TRIGGER routine_special_unique_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    IF UPPER(TRIM(NEW.Course_Code)) IN ('MAR','MOOCS','LIBRARY','EXTRA_CURRICULAR','SPORTS','REMEDIAL','MENTORING') THEN
        IF EXISTS (
            SELECT 1
            FROM Routine r
            WHERE r.Dept = NEW.Dept
              AND r.Semester = NEW.Semester
              AND UPPER(TRIM(r.Course_Code)) = UPPER(TRIM(NEW.Course_Code))
              AND r.Routine_ID <> NEW.Routine_ID
        ) THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Error: Special class can be assigned only once per department and semester.';
        END IF;
    END IF;
END$$
DELIMITER ;

-- Triggers: prevent assigning the same lab course more than once per group (AY/Dept/Semester/Class_Group)
DROP TRIGGER IF EXISTS routine_lab_unique_insert;
DELIMITER $$
CREATE TRIGGER routine_lab_unique_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab');
    -- Determine course type
    SELECT Course_Type INTO v_type
    FROM Course
    WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
    LIMIT 1;
    IF v_type = 'lab' THEN
      IF EXISTS (
            SELECT 1 FROM Routine r
            WHERE r.Academic_Year = NEW.Academic_Year
              AND r.Dept = NEW.Dept
              AND r.Semester = NEW.Semester
              AND r.Class_Group = NEW.Class_Group
          AND r.Course_Code = NEW.Course_Code
          AND r.Class_Day <> NEW.Class_Day
        ) THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Error: Same lab course is already assigned for this group (year/dept/sem/group).';
        END IF;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS routine_lab_unique_update;
DELIMITER $$
CREATE TRIGGER routine_lab_unique_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab');
    -- Determine course type
    SELECT Course_Type INTO v_type
    FROM Course
    WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
    LIMIT 1;
    IF v_type = 'lab' THEN
      IF EXISTS (
            SELECT 1 FROM Routine r
            WHERE r.Academic_Year = NEW.Academic_Year
              AND r.Dept = NEW.Dept
              AND r.Semester = NEW.Semester
              AND r.Class_Group = NEW.Class_Group
              AND r.Course_Code = NEW.Course_Code
          AND r.Class_Day <> NEW.Class_Day
              AND r.Routine_ID <> NEW.Routine_ID
        ) THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Error: Same lab course is already assigned for this group (year/dept/sem/group).';
        END IF;
    END IF;
END$$
DELIMITER ;

-- Check teacher availability for non-regular teachers before inserting routine
DROP TRIGGER IF EXISTS routine_teacher_availability_check_insert;
DELIMITER $$
CREATE TRIGGER routine_teacher_availability_check_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_is_regular BOOLEAN;
    DECLARE v_day_name VARCHAR(20);
    DECLARE v_has_availability INT;
    
    IF NEW.Class_Day IS NOT NULL AND NEW.Teacher_ID IS NOT NULL THEN
        -- Check if teacher is regular
        SELECT Regular INTO v_is_regular
        FROM Teacher
        WHERE Teacher_ID = NEW.Teacher_ID
        LIMIT 1;
        
        -- Only check availability for non-regular teachers
        IF v_is_regular = FALSE THEN
            -- Map day number to day name
            SET v_day_name = CASE NEW.Class_Day
                WHEN 1 THEN 'Monday'
                WHEN 2 THEN 'Tuesday'
                WHEN 3 THEN 'Wednesday'
                WHEN 4 THEN 'Thursday'
                WHEN 5 THEN 'Friday'
                WHEN 6 THEN 'Saturday'
                ELSE NULL
            END;
            
            IF v_day_name IS NOT NULL THEN
                -- Check if teacher is available on this day
                SELECT COUNT(*) INTO v_has_availability
                FROM Teacher_Availability
                WHERE Teacher_ID = NEW.Teacher_ID
                  AND Available_Day = v_day_name;
                
                IF v_has_availability = 0 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Error: Non-regular teacher is not available on this day.';
                END IF;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Check teacher availability for non-regular teachers before updating routine
DROP TRIGGER IF EXISTS routine_teacher_availability_check_update;
DELIMITER $$
CREATE TRIGGER routine_teacher_availability_check_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_is_regular BOOLEAN;
    DECLARE v_day_name VARCHAR(20);
    DECLARE v_has_availability INT;
    
    IF NEW.Class_Day IS NOT NULL AND NEW.Teacher_ID IS NOT NULL THEN
        -- Check if teacher is regular
        SELECT Regular INTO v_is_regular
        FROM Teacher
        WHERE Teacher_ID = NEW.Teacher_ID
        LIMIT 1;
        
        -- Only check availability for non-regular teachers
        IF v_is_regular = FALSE THEN
            -- Map day number to day name
            SET v_day_name = CASE NEW.Class_Day
                WHEN 1 THEN 'Monday'
                WHEN 2 THEN 'Tuesday'
                WHEN 3 THEN 'Wednesday'
                WHEN 4 THEN 'Thursday'
                WHEN 5 THEN 'Friday'
                WHEN 6 THEN 'Saturday'
                ELSE NULL
            END;
            
            IF v_day_name IS NOT NULL THEN
                -- Check if teacher is available on this day
                SELECT COUNT(*) INTO v_has_availability
                FROM Teacher_Availability
                WHERE Teacher_ID = NEW.Teacher_ID
                  AND Available_Day = v_day_name;
                
                IF v_has_availability = 0 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Error: Non-regular teacher is not available on this day.';
                END IF;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Check lab assistant availability for lab classes before inserting routine
DROP TRIGGER IF EXISTS routine_lab_assistant_availability_check_insert;
DELIMITER $$
CREATE TRIGGER routine_lab_assistant_availability_check_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab');
    DECLARE v_day_name VARCHAR(20);
    DECLARE v_lab_assistant_id VARCHAR(10);
    DECLARE v_has_availability INT;

    IF NEW.Class_Day IS NOT NULL THEN
        SELECT Course_Type INTO v_type
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_type = 'lab' THEN
            SELECT c.Lab_Assistant_ID INTO v_lab_assistant_id
            FROM Class c
            WHERE c.Course_Code = NEW.Course_Code
              AND c.Dept = NEW.Dept
              AND c.Semester = NEW.Semester
              AND c.Class_Group = NEW.Class_Group
              AND c.Academic_Year = NEW.Academic_Year
              AND c.Lab_Assistant_ID IS NOT NULL
            LIMIT 1;

            IF v_lab_assistant_id IS NULL OR TRIM(v_lab_assistant_id) = '' THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: Lab class must have a lab assistant assigned in Class table.';
            END IF;

            SET v_day_name = CASE NEW.Class_Day
                WHEN 1 THEN 'Monday'
                WHEN 2 THEN 'Tuesday'
                WHEN 3 THEN 'Wednesday'
                WHEN 4 THEN 'Thursday'
                WHEN 5 THEN 'Friday'
                WHEN 6 THEN 'Saturday'
                ELSE NULL
            END;

            IF v_day_name IS NOT NULL THEN
                SELECT COUNT(*) INTO v_has_availability
                FROM Lab_Assistant_Availability
                WHERE Lab_Assistant_ID = v_lab_assistant_id
                  AND Available_Day = v_day_name;

                IF v_has_availability = 0 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Error: Lab assistant is not available on this day.';
                END IF;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Check lab assistant availability for lab classes before updating routine
DROP TRIGGER IF EXISTS routine_lab_assistant_availability_check_update;
DELIMITER $$
CREATE TRIGGER routine_lab_assistant_availability_check_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab');
    DECLARE v_day_name VARCHAR(20);
    DECLARE v_lab_assistant_id VARCHAR(10);
    DECLARE v_has_availability INT;

    IF NEW.Class_Day IS NOT NULL THEN
        SELECT Course_Type INTO v_type
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_type = 'lab' THEN
            SELECT c.Lab_Assistant_ID INTO v_lab_assistant_id
            FROM Class c
            WHERE c.Course_Code = NEW.Course_Code
              AND c.Dept = NEW.Dept
              AND c.Semester = NEW.Semester
              AND c.Class_Group = NEW.Class_Group
              AND c.Academic_Year = NEW.Academic_Year
              AND c.Lab_Assistant_ID IS NOT NULL
            LIMIT 1;

            IF v_lab_assistant_id IS NULL OR TRIM(v_lab_assistant_id) = '' THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: Lab class must have a lab assistant assigned in Class table.';
            END IF;

            SET v_day_name = CASE NEW.Class_Day
                WHEN 1 THEN 'Monday'
                WHEN 2 THEN 'Tuesday'
                WHEN 3 THEN 'Wednesday'
                WHEN 4 THEN 'Thursday'
                WHEN 5 THEN 'Friday'
                WHEN 6 THEN 'Saturday'
                ELSE NULL
            END;

            IF v_day_name IS NOT NULL THEN
                SELECT COUNT(*) INTO v_has_availability
                FROM Lab_Assistant_Availability
                WHERE Lab_Assistant_ID = v_lab_assistant_id
                  AND Available_Day = v_day_name;

                IF v_has_availability = 0 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Error: Lab assistant is not available on this day.';
                END IF;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Prevent assigning same lab assistant to two lab classes in the same slot
DROP TRIGGER IF EXISTS routine_lab_assistant_period_conflict_insert;
DELIMITER $$
CREATE TRIGGER routine_lab_assistant_period_conflict_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type VARCHAR(30) DEFAULT '';
    DECLARE v_lab_assistant_id VARCHAR(10);
    DECLARE v_new_periods INT DEFAULT 0;

    IF NEW.Class_Day IS NOT NULL AND NEW.Class_Period IS NOT NULL THEN
        SELECT LOWER(TRIM(Course_Type)), COALESCE(Periods, 4) INTO v_type, v_new_periods
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_type = 'lab' THEN
            SELECT c.Lab_Assistant_ID INTO v_lab_assistant_id
            FROM Class c
            WHERE c.Course_Code = NEW.Course_Code
              AND c.Dept = NEW.Dept
              AND c.Semester = NEW.Semester
              AND c.Class_Group = NEW.Class_Group
              AND c.Academic_Year = NEW.Academic_Year
            LIMIT 1;

            IF v_lab_assistant_id IS NOT NULL AND TRIM(v_lab_assistant_id) <> '' THEN
                IF EXISTS (
                    SELECT 1
                    FROM Routine r
                    JOIN Course co2 ON co2.Course_Code = r.Course_Code AND co2.Dept = r.Dept
                    JOIN Class c2 ON c2.Course_Code = r.Course_Code
                                 AND c2.Dept = r.Dept
                                 AND c2.Semester = r.Semester
                                 AND c2.Class_Group = r.Class_Group
                                 AND c2.Academic_Year = r.Academic_Year
                    WHERE r.Academic_Year = NEW.Academic_Year
                      AND r.Class_Day = NEW.Class_Day
                      AND r.Class_Period = NEW.Class_Period
                      AND (r.Semester % 2) = (NEW.Semester % 2)
                      AND LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
                      AND c2.Lab_Assistant_ID = v_lab_assistant_id
                      AND NOT (
                        NEW.Class_Period = 4
                        AND v_new_periods = 4
                        AND COALESCE(co2.Periods, 4) = 4
                        AND NOT (r.Academic_Year = NEW.Academic_Year AND r.Dept = NEW.Dept AND r.Semester = NEW.Semester AND r.Class_Group = NEW.Class_Group AND r.Course_Code = NEW.Course_Code)
                        AND EXISTS (
                          SELECT 1 FROM Routine r1
                          WHERE r1.Academic_Year = r.Academic_Year
                            AND r1.Dept = r.Dept
                            AND r1.Semester = r.Semester
                            AND r1.Class_Group = r.Class_Group
                            AND r1.Course_Code = r.Course_Code
                            AND r1.Class_Day = r.Class_Day
                            AND r1.Class_Period = 1
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r2
                          WHERE r2.Academic_Year = r.Academic_Year
                            AND r2.Dept = r.Dept
                            AND r2.Semester = r.Semester
                            AND r2.Class_Group = r.Class_Group
                            AND r2.Course_Code = r.Course_Code
                            AND r2.Class_Day = r.Class_Day
                            AND r2.Class_Period = 2
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r3
                          WHERE r3.Academic_Year = r.Academic_Year
                            AND r3.Dept = r.Dept
                            AND r3.Semester = r.Semester
                            AND r3.Class_Group = r.Class_Group
                            AND r3.Course_Code = r.Course_Code
                            AND r3.Class_Day = r.Class_Day
                            AND r3.Class_Period = 3
                        )
                      )
                ) THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Error: Lab assistant is already assigned another lab at this day/period.';
                END IF;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS routine_lab_assistant_period_conflict_update;
DELIMITER $$
CREATE TRIGGER routine_lab_assistant_period_conflict_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type VARCHAR(30) DEFAULT '';
    DECLARE v_lab_assistant_id VARCHAR(10);
    DECLARE v_new_periods INT DEFAULT 0;

    IF NEW.Class_Day IS NOT NULL AND NEW.Class_Period IS NOT NULL THEN
        SELECT LOWER(TRIM(Course_Type)), COALESCE(Periods, 4) INTO v_type, v_new_periods
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_type = 'lab' THEN
            SELECT c.Lab_Assistant_ID INTO v_lab_assistant_id
            FROM Class c
            WHERE c.Course_Code = NEW.Course_Code
              AND c.Dept = NEW.Dept
              AND c.Semester = NEW.Semester
              AND c.Class_Group = NEW.Class_Group
              AND c.Academic_Year = NEW.Academic_Year
            LIMIT 1;

            IF v_lab_assistant_id IS NOT NULL AND TRIM(v_lab_assistant_id) <> '' THEN
                IF EXISTS (
                    SELECT 1
                    FROM Routine r
                    JOIN Course co2 ON co2.Course_Code = r.Course_Code AND co2.Dept = r.Dept
                    JOIN Class c2 ON c2.Course_Code = r.Course_Code
                                 AND c2.Dept = r.Dept
                                 AND c2.Semester = r.Semester
                                 AND c2.Class_Group = r.Class_Group
                                 AND c2.Academic_Year = r.Academic_Year
                    WHERE r.Academic_Year = NEW.Academic_Year
                      AND r.Class_Day = NEW.Class_Day
                      AND r.Class_Period = NEW.Class_Period
                      AND (r.Semester % 2) = (NEW.Semester % 2)
                      AND r.Routine_ID <> NEW.Routine_ID
                      AND LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
                      AND c2.Lab_Assistant_ID = v_lab_assistant_id
                      AND NOT (
                        NEW.Class_Period = 4
                        AND v_new_periods = 4
                        AND COALESCE(co2.Periods, 4) = 4
                        AND NOT (r.Academic_Year = NEW.Academic_Year AND r.Dept = NEW.Dept AND r.Semester = NEW.Semester AND r.Class_Group = NEW.Class_Group AND r.Course_Code = NEW.Course_Code)
                        AND EXISTS (
                          SELECT 1 FROM Routine r1
                          WHERE r1.Academic_Year = r.Academic_Year
                            AND r1.Dept = r.Dept
                            AND r1.Semester = r.Semester
                            AND r1.Class_Group = r.Class_Group
                            AND r1.Course_Code = r.Course_Code
                            AND r1.Class_Day = r.Class_Day
                            AND r1.Class_Period = 1
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r2
                          WHERE r2.Academic_Year = r.Academic_Year
                            AND r2.Dept = r.Dept
                            AND r2.Semester = r.Semester
                            AND r2.Class_Group = r.Class_Group
                            AND r2.Course_Code = r.Course_Code
                            AND r2.Class_Day = r.Class_Day
                            AND r2.Class_Period = 2
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r3
                          WHERE r3.Academic_Year = r.Academic_Year
                            AND r3.Dept = r.Dept
                            AND r3.Semester = r.Semester
                            AND r3.Class_Group = r.Class_Group
                            AND r3.Course_Code = r.Course_Code
                            AND r3.Class_Day = r.Class_Day
                            AND r3.Class_Period = 3
                        )
                      )
                ) THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Error: Lab assistant is already assigned another lab at this day/period.';
                END IF;
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

-- Prevent assigning the same lab room to two lab/custom-special classes in the same slot
-- across departments within the same semester parity. Allows the approved 4-period
-- lab handoff where an existing 1-4 lab overlaps a new 4-7 lab only at period 4.
DROP TRIGGER IF EXISTS routine_lab_period_conflict_insert;
DELIMITER $$
CREATE TRIGGER routine_lab_period_conflict_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_new_type VARCHAR(30) DEFAULT '';
    DECLARE v_new_periods INT DEFAULT 0;

    IF NEW.Class_Day IS NOT NULL
       AND NEW.Class_Period IS NOT NULL
       AND NEW.Lab_ID IS NOT NULL
       AND TRIM(NEW.Lab_ID) <> '' THEN
        SELECT LOWER(TRIM(Course_Type)), COALESCE(Periods, 4)
          INTO v_new_type, v_new_periods
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_new_type IN ('lab','custom_special') THEN
            IF EXISTS (
                SELECT 1
                FROM Routine r
                JOIN Course co2 ON co2.Course_Code = r.Course_Code AND co2.Dept = r.Dept
                WHERE r.Academic_Year = NEW.Academic_Year
                  AND r.Class_Day = NEW.Class_Day
                  AND r.Class_Period = NEW.Class_Period
                  AND (r.Semester % 2) = (NEW.Semester % 2)
                  AND r.Lab_ID = NEW.Lab_ID
                  AND LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
                  AND NOT (
                    r.Academic_Year = NEW.Academic_Year
                    AND r.Dept = NEW.Dept
                    AND r.Semester = NEW.Semester
                    AND r.Class_Group = NEW.Class_Group
                    AND r.Course_Code = NEW.Course_Code
                  )
                  AND NOT (
                    NEW.Class_Period = 4
                    AND v_new_periods = 4
                    AND COALESCE(co2.Periods, 4) = 4
                    AND (
                      (
                        EXISTS (SELECT 1 FROM Routine r1 WHERE r1.Academic_Year = r.Academic_Year AND r1.Dept = r.Dept AND r1.Semester = r.Semester AND r1.Class_Group = r.Class_Group AND r1.Course_Code = r.Course_Code AND r1.Class_Day = r.Class_Day AND r1.Class_Period = 1)
                        AND EXISTS (SELECT 1 FROM Routine r2 WHERE r2.Academic_Year = r.Academic_Year AND r2.Dept = r.Dept AND r2.Semester = r.Semester AND r2.Class_Group = r.Class_Group AND r2.Course_Code = r.Course_Code AND r2.Class_Day = r.Class_Day AND r2.Class_Period = 2)
                        AND EXISTS (SELECT 1 FROM Routine r3 WHERE r3.Academic_Year = r.Academic_Year AND r3.Dept = r.Dept AND r3.Semester = r.Semester AND r3.Class_Group = r.Class_Group AND r3.Course_Code = r.Course_Code AND r3.Class_Day = r.Class_Day AND r3.Class_Period = 3)
                      )
                      OR
                      (
                        EXISTS (SELECT 1 FROM Routine r5 WHERE r5.Academic_Year = r.Academic_Year AND r5.Dept = r.Dept AND r5.Semester = r.Semester AND r5.Class_Group = r.Class_Group AND r5.Course_Code = r.Course_Code AND r5.Class_Day = r.Class_Day AND r5.Class_Period = 5)
                        AND EXISTS (SELECT 1 FROM Routine r6 WHERE r6.Academic_Year = r.Academic_Year AND r6.Dept = r.Dept AND r6.Semester = r.Semester AND r6.Class_Group = r.Class_Group AND r6.Course_Code = r.Course_Code AND r6.Class_Day = r.Class_Day AND r6.Class_Period = 6)
                        AND EXISTS (SELECT 1 FROM Routine r7 WHERE r7.Academic_Year = r.Academic_Year AND r7.Dept = r.Dept AND r7.Semester = r.Semester AND r7.Class_Group = r.Class_Group AND r7.Course_Code = r.Course_Code AND r7.Class_Day = r.Class_Day AND r7.Class_Period = 7)
                      )
                    )
                  )
            ) THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: Lab room is already occupied at this day/period.';
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS routine_lab_period_conflict_update;
DELIMITER $$
CREATE TRIGGER routine_lab_period_conflict_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_new_type VARCHAR(30) DEFAULT '';
    DECLARE v_new_periods INT DEFAULT 0;

    IF NEW.Class_Day IS NOT NULL
       AND NEW.Class_Period IS NOT NULL
       AND NEW.Lab_ID IS NOT NULL
       AND TRIM(NEW.Lab_ID) <> '' THEN
        SELECT LOWER(TRIM(Course_Type)), COALESCE(Periods, 4)
          INTO v_new_type, v_new_periods
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;

        IF v_new_type IN ('lab','custom_special') THEN
            IF EXISTS (
                SELECT 1
                FROM Routine r
                JOIN Course co2 ON co2.Course_Code = r.Course_Code AND co2.Dept = r.Dept
                WHERE r.Academic_Year = NEW.Academic_Year
                  AND r.Class_Day = NEW.Class_Day
                  AND r.Class_Period = NEW.Class_Period
                  AND (r.Semester % 2) = (NEW.Semester % 2)
                  AND r.Routine_ID <> NEW.Routine_ID
                  AND r.Lab_ID = NEW.Lab_ID
                  AND LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
                  AND NOT (
                    r.Academic_Year = NEW.Academic_Year
                    AND r.Dept = NEW.Dept
                    AND r.Semester = NEW.Semester
                    AND r.Class_Group = NEW.Class_Group
                    AND r.Course_Code = NEW.Course_Code
                  )
                  AND NOT (
                    NEW.Class_Period = 4
                    AND v_new_periods = 4
                    AND COALESCE(co2.Periods, 4) = 4
                    AND (
                      (
                        EXISTS (SELECT 1 FROM Routine r1 WHERE r1.Academic_Year = r.Academic_Year AND r1.Dept = r.Dept AND r1.Semester = r.Semester AND r1.Class_Group = r.Class_Group AND r1.Course_Code = r.Course_Code AND r1.Class_Day = r.Class_Day AND r1.Class_Period = 1)
                        AND EXISTS (SELECT 1 FROM Routine r2 WHERE r2.Academic_Year = r.Academic_Year AND r2.Dept = r.Dept AND r2.Semester = r.Semester AND r2.Class_Group = r.Class_Group AND r2.Course_Code = r.Course_Code AND r2.Class_Day = r.Class_Day AND r2.Class_Period = 2)
                        AND EXISTS (SELECT 1 FROM Routine r3 WHERE r3.Academic_Year = r.Academic_Year AND r3.Dept = r.Dept AND r3.Semester = r.Semester AND r3.Class_Group = r.Class_Group AND r3.Course_Code = r.Course_Code AND r3.Class_Day = r.Class_Day AND r3.Class_Period = 3)
                      )
                      OR
                      (
                        EXISTS (SELECT 1 FROM Routine r5 WHERE r5.Academic_Year = r.Academic_Year AND r5.Dept = r.Dept AND r5.Semester = r.Semester AND r5.Class_Group = r.Class_Group AND r5.Course_Code = r.Course_Code AND r5.Class_Day = r.Class_Day AND r5.Class_Period = 5)
                        AND EXISTS (SELECT 1 FROM Routine r6 WHERE r6.Academic_Year = r.Academic_Year AND r6.Dept = r.Dept AND r6.Semester = r.Semester AND r6.Class_Group = r.Class_Group AND r6.Course_Code = r.Course_Code AND r6.Class_Day = r.Class_Day AND r6.Class_Period = 6)
                        AND EXISTS (SELECT 1 FROM Routine r7 WHERE r7.Academic_Year = r.Academic_Year AND r7.Dept = r.Dept AND r7.Semester = r.Semester AND r7.Class_Group = r.Class_Group AND r7.Course_Code = r.Course_Code AND r7.Class_Day = r.Class_Day AND r7.Class_Period = 7)
                      )
                    )
                  )
            ) THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: Lab room is already occupied at this day/period.';
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;


-- Prevent a teacher from being assigned to two classes at the same time period (any dept/sem/group)
DROP TRIGGER IF EXISTS routine_teacher_period_conflict_insert;
DELIMITER $$
CREATE TRIGGER routine_teacher_period_conflict_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
        DECLARE v_new_type VARCHAR(30) DEFAULT '';
        DECLARE v_new_periods INT DEFAULT 0;

        IF NEW.Class_Day IS NOT NULL AND NEW.Class_Period IS NOT NULL THEN
            SELECT LOWER(TRIM(Course_Type)), COALESCE(Periods, 4) INTO v_new_type, v_new_periods
            FROM Course
            WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
            LIMIT 1;

            -- Prevent overlap for any teacher involved in the NEW class (primary or co-teachers) within the same semester parity
            IF v_new_type <> 'custom_special' AND EXISTS (
                SELECT 1
                FROM Routine r
                JOIN Course co2 ON co2.Course_Code = r.Course_Code AND co2.Dept = r.Dept
                WHERE r.Academic_Year = NEW.Academic_Year
                    AND r.Class_Day = NEW.Class_Day
                    AND r.Class_Period = NEW.Class_Period
                    AND (r.Semester % 2) = (NEW.Semester % 2)
                    AND NOT (
                        NEW.Class_Period = 4
                        AND v_new_type IN ('lab','custom_special')
                        AND v_new_periods = 4
                        AND LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
                        AND COALESCE(co2.Periods, 4) = 4
                        AND NOT (r.Academic_Year = NEW.Academic_Year AND r.Dept = NEW.Dept AND r.Semester = NEW.Semester AND r.Class_Group = NEW.Class_Group AND r.Course_Code = NEW.Course_Code)
                        AND EXISTS (
                          SELECT 1 FROM Routine r1
                          WHERE r1.Academic_Year = r.Academic_Year
                            AND r1.Dept = r.Dept
                            AND r1.Semester = r.Semester
                            AND r1.Class_Group = r.Class_Group
                            AND r1.Course_Code = r.Course_Code
                            AND r1.Class_Day = r.Class_Day
                            AND r1.Class_Period = 1
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r2
                          WHERE r2.Academic_Year = r.Academic_Year
                            AND r2.Dept = r.Dept
                            AND r2.Semester = r.Semester
                            AND r2.Class_Group = r.Class_Group
                            AND r2.Course_Code = r.Course_Code
                            AND r2.Class_Day = r.Class_Day
                            AND r2.Class_Period = 2
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r3
                          WHERE r3.Academic_Year = r.Academic_Year
                            AND r3.Dept = r.Dept
                            AND r3.Semester = r.Semester
                            AND r3.Class_Group = r.Class_Group
                            AND r3.Course_Code = r.Course_Code
                            AND r3.Class_Day = r.Class_Day
                            AND r3.Class_Period = 3
                        )
                    )
                    AND (
                                -- Case 1: existing Routine row's primary teacher is part of NEW class's teacher set
                                r.Teacher_ID IN (
                                        SELECT c.Teacher_ID
                                        FROM Class c
                                        WHERE c.Course_Code = NEW.Course_Code
                                            AND c.Dept = NEW.Dept
                                            AND c.Semester = NEW.Semester
                                            AND c.Class_Group = NEW.Class_Group
                                            AND c.Academic_Year = NEW.Academic_Year
                                        UNION
                                        SELECT ct.Teacher_ID
                                        FROM Class_Teacher ct
                                        JOIN Class c3 ON c3.Class_ID = ct.Class_ID
                                        WHERE c3.Course_Code = NEW.Course_Code
                                            AND c3.Dept = NEW.Dept
                                            AND c3.Semester = NEW.Semester
                                            AND c3.Class_Group = NEW.Class_Group
                                            AND c3.Academic_Year = NEW.Academic_Year
                                )
                                OR
                                -- Case 2: any teacher mapped to the existing Routine row's class is in NEW class's teacher set
                                EXISTS (
                                        SELECT 1
                                        FROM Class c2
                                        WHERE c2.Course_Code = r.Course_Code
                                            AND c2.Dept = r.Dept
                                            AND c2.Semester = r.Semester
                                            AND c2.Class_Group = r.Class_Group
                                            AND c2.Academic_Year = r.Academic_Year
                                            AND c2.Teacher_ID IN (
                                                SELECT c.Teacher_ID
                                                FROM Class c
                                                WHERE c.Course_Code = NEW.Course_Code
                                                    AND c.Dept = NEW.Dept
                                                    AND c.Semester = NEW.Semester
                                                    AND c.Class_Group = NEW.Class_Group
                                                    AND c.Academic_Year = NEW.Academic_Year
                                                UNION
                                                SELECT ct.Teacher_ID
                                                FROM Class_Teacher ct
                                                JOIN Class c3 ON c3.Class_ID = ct.Class_ID
                                                WHERE c3.Course_Code = NEW.Course_Code
                                                    AND c3.Dept = NEW.Dept
                                                    AND c3.Semester = NEW.Semester
                                                    AND c3.Class_Group = NEW.Class_Group
                                                    AND c3.Academic_Year = NEW.Academic_Year
                                            )
                                )
                                OR
                                EXISTS (
                                        SELECT 1
                                        FROM Class c2
                                        JOIN Class_Teacher ct2 ON ct2.Class_ID = c2.Class_ID
                                        WHERE c2.Course_Code = r.Course_Code
                                            AND c2.Dept = r.Dept
                                            AND c2.Semester = r.Semester
                                            AND c2.Class_Group = r.Class_Group
                                            AND c2.Academic_Year = r.Academic_Year
                                            AND ct2.Teacher_ID IN (
                                                SELECT c.Teacher_ID
                                                FROM Class c
                                                WHERE c.Course_Code = NEW.Course_Code
                                                    AND c.Dept = NEW.Dept
                                                    AND c.Semester = NEW.Semester
                                                    AND c.Class_Group = NEW.Class_Group
                                                    AND c.Academic_Year = NEW.Academic_Year
                                                UNION
                                                SELECT ct.Teacher_ID
                                                FROM Class_Teacher ct
                                                JOIN Class c3 ON c3.Class_ID = ct.Class_ID
                                                WHERE c3.Course_Code = NEW.Course_Code
                                                    AND c3.Dept = NEW.Dept
                                                    AND c3.Semester = NEW.Semester
                                                    AND c3.Class_Group = NEW.Class_Group
                                                    AND c3.Academic_Year = NEW.Academic_Year
                                            )
                                )
                            )
                ) THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Error: A teacher is already assigned another class at this day/period.';
                END IF;
        END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS routine_teacher_period_conflict_update;
DELIMITER $$
CREATE TRIGGER routine_teacher_period_conflict_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
        DECLARE v_new_type VARCHAR(30) DEFAULT '';
        DECLARE v_new_periods INT DEFAULT 0;

        IF NEW.Class_Day IS NOT NULL AND NEW.Class_Period IS NOT NULL THEN
            SELECT LOWER(TRIM(Course_Type)), COALESCE(Periods, 4) INTO v_new_type, v_new_periods
            FROM Course
            WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
            LIMIT 1;

            IF EXISTS (
                SELECT 1
                FROM Routine r
                JOIN Course co2 ON co2.Course_Code = r.Course_Code AND co2.Dept = r.Dept
                WHERE r.Academic_Year = NEW.Academic_Year
                    AND r.Class_Day = NEW.Class_Day
                    AND r.Class_Period = NEW.Class_Period
                    AND (r.Semester % 2) = (NEW.Semester % 2)
                    AND r.Routine_ID <> NEW.Routine_ID
                    AND NOT (
                        NEW.Class_Period = 4
                        AND v_new_type IN ('lab','custom_special')
                        AND v_new_periods = 4
                        AND LOWER(TRIM(co2.Course_Type)) IN ('lab','custom_special')
                        AND COALESCE(co2.Periods, 4) = 4
                        AND NOT (r.Academic_Year = NEW.Academic_Year AND r.Dept = NEW.Dept AND r.Semester = NEW.Semester AND r.Class_Group = NEW.Class_Group AND r.Course_Code = NEW.Course_Code)
                        AND EXISTS (
                          SELECT 1 FROM Routine r1
                          WHERE r1.Academic_Year = r.Academic_Year
                            AND r1.Dept = r.Dept
                            AND r1.Semester = r.Semester
                            AND r1.Class_Group = r.Class_Group
                            AND r1.Course_Code = r.Course_Code
                            AND r1.Class_Day = r.Class_Day
                            AND r1.Class_Period = 1
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r2
                          WHERE r2.Academic_Year = r.Academic_Year
                            AND r2.Dept = r.Dept
                            AND r2.Semester = r.Semester
                            AND r2.Class_Group = r.Class_Group
                            AND r2.Course_Code = r.Course_Code
                            AND r2.Class_Day = r.Class_Day
                            AND r2.Class_Period = 2
                        )
                        AND EXISTS (
                          SELECT 1 FROM Routine r3
                          WHERE r3.Academic_Year = r.Academic_Year
                            AND r3.Dept = r.Dept
                            AND r3.Semester = r.Semester
                            AND r3.Class_Group = r.Class_Group
                            AND r3.Course_Code = r.Course_Code
                            AND r3.Class_Day = r.Class_Day
                            AND r3.Class_Period = 3
                        )
                    )
                    AND (
                                r.Teacher_ID IN (
                                        SELECT c.Teacher_ID
                                        FROM Class c
                                        WHERE c.Course_Code = NEW.Course_Code
                                            AND c.Dept = NEW.Dept
                                            AND c.Semester = NEW.Semester
                                            AND c.Class_Group = NEW.Class_Group
                                            AND c.Academic_Year = NEW.Academic_Year
                                        UNION
                                        SELECT ct.Teacher_ID
                                        FROM Class_Teacher ct
                                        JOIN Class c3 ON c3.Class_ID = ct.Class_ID
                                        WHERE c3.Course_Code = NEW.Course_Code
                                            AND c3.Dept = NEW.Dept
                                            AND c3.Semester = NEW.Semester
                                            AND c3.Class_Group = NEW.Class_Group
                                            AND c3.Academic_Year = NEW.Academic_Year
                                )
                                OR EXISTS (
                                        SELECT 1
                                        FROM Class c2
                                        WHERE c2.Course_Code = r.Course_Code
                                            AND c2.Dept = r.Dept
                                            AND c2.Semester = r.Semester
                                            AND c2.Class_Group = r.Class_Group
                                            AND c2.Academic_Year = r.Academic_Year
                                            AND c2.Teacher_ID IN (
                                                SELECT c.Teacher_ID
                                                FROM Class c
                                                WHERE c.Course_Code = NEW.Course_Code
                                                    AND c.Dept = NEW.Dept
                                                    AND c.Semester = NEW.Semester
                                                    AND c.Class_Group = NEW.Class_Group
                                                    AND c.Academic_Year = NEW.Academic_Year
                                                UNION
                                                SELECT ct.Teacher_ID
                                                FROM Class_Teacher ct
                                                JOIN Class c3 ON c3.Class_ID = ct.Class_ID
                                                WHERE c3.Course_Code = NEW.Course_Code
                                                    AND c3.Dept = NEW.Dept
                                                    AND c3.Semester = NEW.Semester
                                                    AND c3.Class_Group = NEW.Class_Group
                                                    AND c3.Academic_Year = NEW.Academic_Year
                                            )
                                )
                                OR EXISTS (
                                        SELECT 1
                                        FROM Class c2
                                        JOIN Class_Teacher ct2 ON ct2.Class_ID = c2.Class_ID
                                        WHERE c2.Course_Code = r.Course_Code
                                            AND c2.Dept = r.Dept
                                            AND c2.Semester = r.Semester
                                            AND c2.Class_Group = r.Class_Group
                                            AND c2.Academic_Year = r.Academic_Year
                                            AND ct2.Teacher_ID IN (
                                                SELECT c.Teacher_ID
                                                FROM Class c
                                                WHERE c.Course_Code = NEW.Course_Code
                                                    AND c.Dept = NEW.Dept
                                                    AND c.Semester = NEW.Semester
                                                    AND c.Class_Group = NEW.Class_Group
                                                    AND c.Academic_Year = NEW.Academic_Year
                                                UNION
                                                SELECT ct.Teacher_ID
                                                FROM Class_Teacher ct
                                                JOIN Class c3 ON c3.Class_ID = ct.Class_ID
                                                WHERE c3.Course_Code = NEW.Course_Code
                                                    AND c3.Dept = NEW.Dept
                                                    AND c3.Semester = NEW.Semester
                                                    AND c3.Class_Group = NEW.Class_Group
                                                    AND c3.Academic_Year = NEW.Academic_Year
                                            )
                                )
                            )
                ) THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Error: A teacher is already assigned another class at this day/period.';
                END IF;
        END IF;
END$$
DELIMITER ;

-- Prevent cross-group (A/B) overlap for the same lab course in the same dept/sem (same day/period)
DROP TRIGGER IF EXISTS routine_lab_crossgroup_overlap_insert;
DELIMITER $$
CREATE TRIGGER routine_lab_crossgroup_overlap_insert
BEFORE INSERT ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab');
    -- Only enforce for lab entries and defined day/period
    IF NEW.Class_Day IS NOT NULL AND NEW.Class_Period IS NOT NULL THEN
        SELECT Course_Type INTO v_type
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;
        IF v_type = 'lab' AND NEW.Class_Group IN ('A','B') THEN
            IF EXISTS (
                SELECT 1 FROM Routine r
                WHERE r.Academic_Year = NEW.Academic_Year
                  AND r.Dept = NEW.Dept
                  AND r.Semester = NEW.Semester
                  AND r.Course_Code = NEW.Course_Code
                  AND r.Class_Group IN ('A','B')
                  AND r.Class_Group <> NEW.Class_Group
                  AND r.Class_Day = NEW.Class_Day
                  AND r.Class_Period = NEW.Class_Period
            ) THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: A/B lab periods for the same course cannot overlap (same day/period) in the same dept/sem.';
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS routine_lab_crossgroup_overlap_update;
DELIMITER $$
CREATE TRIGGER routine_lab_crossgroup_overlap_update
BEFORE UPDATE ON Routine
FOR EACH ROW
BEGIN
    DECLARE v_type ENUM('theory','lab');
    IF NEW.Class_Day IS NOT NULL AND NEW.Class_Period IS NOT NULL THEN
        SELECT Course_Type INTO v_type
        FROM Course
        WHERE Course_Code = NEW.Course_Code AND Dept = NEW.Dept
        LIMIT 1;
        IF v_type = 'lab' AND NEW.Class_Group IN ('A','B') THEN
            IF EXISTS (
                SELECT 1 FROM Routine r
                WHERE r.Academic_Year = NEW.Academic_Year
                  AND r.Dept = NEW.Dept
                  AND r.Semester = NEW.Semester
                  AND r.Course_Code = NEW.Course_Code
                  AND r.Class_Group IN ('A','B')
                  AND r.Class_Group <> NEW.Class_Group
                  AND r.Class_Day = NEW.Class_Day
                  AND r.Class_Period = NEW.Class_Period
                  AND r.Routine_ID <> NEW.Routine_ID
            ) THEN
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Error: A/B lab periods for the same course cannot overlap (same day/period) in the same dept/sem.';
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;
