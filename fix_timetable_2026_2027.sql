-- =====================================================================
-- CATUC Timetable Fix - 2026/2027 First Semester
-- ---------------------------------------------------------------------
-- WHAT THIS DOES (safe to run once, safe to re-run):
--   1. Creates Mr. Aze Desmond as a teacher (users + staff rows) with
--      temporary password: password  (he must change it on first login)
--   2. Renames ICT1103 to ICT1104 and CNS3102 to CNS2105 (per management)
--   3. Creates CSC2107 (Formal Language Theory and Compilation, Mr. Tanda)
--   4. Maps EVERY timetable course to its teacher for 2026/2027 First
--      semester (creates the section if missing, fixes it if wrong)
--   5. Leaves courses UNASSIGNED when the teacher has no staff account
--      (PHI1011, MAT1106, MAT1105, FRE1013, ICT3101)
--   6. Sets the system session to 2026/2027 First Semester
--   7. Prints verification reports at the end
--
-- HOW TO RUN: import with mysql client or phpMyAdmin (Import tab).
--   mysql -u root -p catpt < fix_timetable_2026_2027.sql
-- NOTE: take a database backup first (recommended, not required).
--
-- ID SAFETY PROMISE (read this before running):
--   * This file NEVER updates or deletes any row in users or staff, so no
--     existing teacher logic ID (user_id) or staff number can be spoilt.
--   * The only INSERTs into users/staff are for Mr. Aze Desmond, and both
--     are guarded by NOT EXISTS, so re-runs can never duplicate him.
--   * Aze gets the same unique-ID treatment as every teacher: a fresh
--     UUID user_id plus a staff number in the same ST### format the Admin
--     Add-Staff screen generates, picked as MAX+1 so it cannot collide.
--   * Mapping steps only write faculty_id assignment links on
--     class_sections/courses, never identity columns.
--   * Report G at the end proves zero duplicate usernames, emails and
--     staff numbers after the run.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 0. Session year (used by every step below)
-- ---------------------------------------------------------------------
SET @YEAR = '2026/2027';

-- ---------------------------------------------------------------------
-- 1. Look up existing teachers by username (NULL when not found).
--    Role filter guarantees a student can never be picked as lecturer.
-- ---------------------------------------------------------------------
SET @uwazie = (SELECT user_id FROM users WHERE username = 'mruwazieemmanuel_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @tanda = (SELECT user_id FROM users WHERE username = 'mrtandalewis_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @nkouaha = (SELECT user_id FROM users WHERE username = 'nkouahaval2685' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @bruno = (SELECT user_id FROM users WHERE username = 'mrbrunoagowanji_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @foko = (SELECT user_id FROM users WHERE username = 'mrfokotismael_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @johnpaul = (SELECT user_id FROM users WHERE username = 'mrjohnpaulhampo_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @ngie = (SELECT user_id FROM users WHERE username = 'florenceng8190' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @adzefe = (SELECT user_id FROM users WHERE username = 'mradzefeabdulraman_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @nyanga = (SELECT user_id FROM users WHERE username = 'mrnyangafabrice_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @ngwa = (SELECT user_id FROM users WHERE username = 'mrngwajudeahangwa_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @ndimoh = (SELECT user_id FROM users WHERE username = 'mrndimohmagnus_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @paulitor = (SELECT user_id FROM users WHERE username = 'mrpaulitor_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @aguokolo = (SELECT user_id FROM users WHERE username = 'mraguokolotheodore_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);
SET @tamon = (SELECT user_id FROM users WHERE username = 'mrtamonelvis_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);

-- ---------------------------------------------------------------------
-- 2. System session to 2026/2027 First Semester
-- ---------------------------------------------------------------------
INSERT INTO system_settings (setting_key, setting_value) VALUES ('academic_year', '2026/2027')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO system_settings (setting_key, setting_value) VALUES ('current_semester', 'First')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

-- ---------------------------------------------------------------------
-- 3. Create Mr. Aze Desmond as a teacher (skipped if he already exists
--    by username OR by first/last name, so re-runs are safe).
--    Login: mrazedesmond_lect / password (must change on first login)
--    IDs: fresh UUID user_id (never reuses anyone elses) plus a staff
--    number in the same ST### format as Admin Add Staff, computed as
--    MAX+1 over existing ST numbers so it is unique by construction.
--    No existing users/staff row is updated or deleted anywhere below.
-- ---------------------------------------------------------------------
SET @aze_id = (SELECT user_id FROM users WHERE username = 'mrazedesmond_lect' OR (first_name LIKE '%Aze%' AND last_name LIKE '%Desmond%') LIMIT 1);
SET @aze_id = IFNULL(@aze_id, (SELECT UUID()));
INSERT INTO users (user_id, username, email, password_hash, role, first_name, last_name, is_active, needs_password_reset)
SELECT @aze_id, 'mrazedesmond_lect', 'mrazedesmond@university.edu', '$2y$10$GMLlJ.tu2JXObr97n4Uh0emI./hq2tZfJF65khRE9.lxEYlV3VNsu', 'staff', 'Mr.', 'Aze Desmond', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'mrazedesmond_lect' OR email = 'mrazedesmond@university.edu');
SET @aze_id = (SELECT user_id FROM users WHERE username = 'mrazedesmond_lect' LIMIT 1);
SET @stnum = (SELECT CONCAT('ST', LPAD(COALESCE(MAX(CAST(SUBSTRING(staff_number, 3) AS UNSIGNED)), 0) + 1, 3, '0')) FROM staff WHERE staff_number REGEXP '^ST[0-9][0-9][0-9]$');
INSERT INTO staff (staff_id, staff_number, position, employment_status, hire_date)
SELECT @aze_id, @stnum, 'Lecturer', 'full_time', CURDATE()
WHERE @aze_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM staff WHERE staff_id = @aze_id COLLATE utf8mb4_general_ci) AND NOT EXISTS (SELECT 1 FROM staff WHERE staff_number = @stnum COLLATE utf8mb4_general_ci);
SET @aze = (SELECT user_id FROM users WHERE username = 'mrazedesmond_lect' AND role IN ('staff','professor','department_head','dean','admin','ea') LIMIT 1);

-- ---------------------------------------------------------------------
-- 4. Course code renames approved by management (links use course_id,
--    so enrolments, sections and programs follow automatically).
-- ---------------------------------------------------------------------
UPDATE courses SET course_code = 'ICT1104' WHERE course_code = 'ICT1103'
AND NOT EXISTS (SELECT 1 FROM (SELECT course_code FROM courses) AS x WHERE x.course_code = 'ICT1104');
UPDATE class_sections SET section_code = REPLACE(section_code, 'ICT1103', 'ICT1104') WHERE section_code LIKE '%ICT1103%';
UPDATE courses SET course_code = 'CNS2105' WHERE course_code = 'CNS3102'
AND NOT EXISTS (SELECT 1 FROM (SELECT course_code FROM courses) AS x WHERE x.course_code = 'CNS2105');
UPDATE class_sections SET section_code = REPLACE(section_code, 'CNS3102', 'CNS2105') WHERE section_code LIKE '%CNS3102%';

-- ---------------------------------------------------------------------
-- 5. Create CSC2107 (Formal Language Theory and Compilation, Mr. Tanda).
--    Linked to the CSC programme below. To also offer it to SWE, ICT or
--    CNS, copy that INSERT and change the program code accordingly.
-- ---------------------------------------------------------------------
SET @csc_dept = (SELECT department_id FROM programs WHERE program_code = 'CSC' LIMIT 1);
INSERT INTO courses (course_id, course_code, course_name, department_id, credits, course_level, course_type, semester, status, academic_year)
SELECT (SELECT UUID()), 'CSC2107', 'Formal Language Theory and Compilation', @csc_dept, 3, 200, 'core', '1', 'active', @YEAR
WHERE NOT EXISTS (SELECT 1 FROM courses WHERE REPLACE(UPPER(course_code), ' ', '') = 'CSC2107');
UPDATE courses SET department_id = @csc_dept WHERE REPLACE(UPPER(course_code), ' ', '') = 'CSC2107' AND department_id IS NULL AND @csc_dept IS NOT NULL;
INSERT INTO course_programs (course_id, program_id, course_type, course_name, program_name)
SELECT c.course_id, p.program_id, 'core', c.course_name, CONCAT(p.degree_type, ' ', p.program_name)
FROM courses c, programs p
WHERE REPLACE(UPPER(c.course_code), ' ', '') = 'CSC2107' AND p.program_code = 'CSC'
AND NOT EXISTS (SELECT 1 FROM course_programs cp WHERE cp.course_id = c.course_id COLLATE utf8mb4_general_ci AND cp.program_id = p.program_id COLLATE utf8mb4_general_ci);

-- ---------------------------------------------------------------------
-- 6. Full timetable map: course code -> teacher username.
--    teacher = NULL means no staff account exists: left UNASSIGNED.
-- ---------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS map_ct;
CREATE TEMPORARY TABLE map_ct (code VARCHAR(20) NOT NULL PRIMARY KEY, teacher VARCHAR(50) NULL);
INSERT INTO map_ct (code, teacher) VALUES
('CSC 2105','mruwazieemmanuel_lect'),('ICT 2105','mruwazieemmanuel_lect'),
('ICT 3102','nkouahaval2685'),('CNS 2104','mrbrunoagowanji_lect'),
('CSC 2104','mrfokotismael_lect'),('CSC 3105','mrbrunoagowanji_lect'),
('ENG 1012','florenceng8190'),('FRE 1013',NULL),
('CSC 2107','mrtandalewis_lect'),('SWE 2101','mrjohnpaulhampo_lect'),
('ICT 3106','mrbrunoagowanji_lect'),('MAT 1106',NULL),
('CSC 3103','mrfokotismael_lect'),('MAT 1105',NULL),
('PHI 1011',NULL),('CNS 2101','mradzefeabdulraman_lect'),
('ICT 3104','mruwazieemmanuel_lect'),('CSC 1101','mrtandalewis_lect'),
('ICT 2104','mradzefeabdulraman_lect'),('CNS 1102','mrnyangafabrice_lect'),
('ICT 2103','mrjohnpaulhampo_lect'),('CNS 3105','mrtandalewis_lect'),
('SWE 3101','mrazedesmond_lect'),('CNS 1101','mrnyangafabrice_lect'),
('ICT 2101','mradzefeabdulraman_lect'),('ICT 1101','mrngwajudeahangwa_lect'),
('CNS 3103','mruwazieemmanuel_lect'),('SWE 3102','mrjohnpaulhampo_lect'),
('SWE 2102','mrfokotismael_lect'),('CSC 3102','mrnyangafabrice_lect'),
('ICT 3107','mrndimohmagnus_lect'),('CNS 3107','mrngwajudeahangwa_lect'),
('CSC 2103','mradzefeabdulraman_lect'),('ICT 1104','mrndimohmagnus_lect'),
('ICT 2106','mrnyangafabrice_lect'),('CSC 3101','mrpaulitor_lect'),
('ICT 1102','mrndimohmagnus_lect'),('SWE 2103','mrngwajudeahangwa_lect'),
('ICT 3105','mrjohnpaulhampo_lect'),('CSC 2101','mrazedesmond_lect'),
('ICT 3103','mrndimohmagnus_lect'),('CSC 2102','mrngwajudeahangwa_lect'),
('CNS 2102','mrtamonelvis_lect'),('CNS 2105','nkouahaval2685'),
('CSC 1103','mraguokolotheodore_lect'),('MAT 1101','mraguokolotheodore_lect'),
('ICT 2102','mrfokotismael_lect'),('SWE 3103','mrnyangafabrice_lect'),
('ICT 3101',NULL),('ICT 2108','mrfokotismael_lect'),
('CNS 3104','mrazedesmond_lect'),('CNS 2103','mrazedesmond_lect');

-- 6a. Fix existing 2026/2027 First sections (known teachers)
UPDATE class_sections cs
JOIN courses c ON c.course_id = cs.course_id COLLATE utf8mb4_general_ci
JOIN map_ct m ON REPLACE(UPPER(c.course_code), ' ', '') = REPLACE(UPPER(m.code), ' ', '') COLLATE utf8mb4_general_ci
JOIN users u ON u.username = m.teacher COLLATE utf8mb4_general_ci AND u.role IN ('staff','professor','department_head','dean','admin','ea')
SET cs.faculty_id = u.user_id, cs.is_active = 1
WHERE cs.academic_year = @YEAR AND cs.semester IN ('1','First') AND m.teacher IS NOT NULL;

-- 6b. Unassign sections whose timetable teacher has no account
UPDATE class_sections cs
JOIN courses c ON c.course_id = cs.course_id COLLATE utf8mb4_general_ci
JOIN map_ct m ON REPLACE(UPPER(c.course_code), ' ', '') = REPLACE(UPPER(m.code), ' ', '') COLLATE utf8mb4_general_ci
SET cs.faculty_id = NULL
WHERE cs.academic_year = @YEAR AND cs.semester IN ('1','First') AND m.teacher IS NULL;

-- 6c. Create missing 2026/2027 First sections (faculty NULL when unknown)
INSERT INTO class_sections (section_id, section_code, course_id, faculty_id, semester, academic_year, max_capacity, is_active)
SELECT (SELECT UUID()), CONCAT(REPLACE(UPPER(m.code), ' ', ''), '-1-2026'), c.course_id, u.user_id, '1', @YEAR, 50, 1
FROM map_ct m
JOIN courses c ON REPLACE(UPPER(c.course_code), ' ', '') = REPLACE(UPPER(m.code), ' ', '') COLLATE utf8mb4_general_ci
LEFT JOIN users u ON u.username = m.teacher COLLATE utf8mb4_general_ci AND u.role IN ('staff','professor','department_head','dean','admin','ea')
WHERE NOT EXISTS (SELECT 1 FROM class_sections cs2 WHERE cs2.course_id = c.course_id COLLATE utf8mb4_general_ci AND cs2.academic_year = @YEAR AND cs2.semester IN ('1','First'));

-- 6d. Mirror the teacher onto courses.faculty_id (used by some admin views)
UPDATE courses c
JOIN map_ct m ON REPLACE(UPPER(c.course_code), ' ', '') = REPLACE(UPPER(m.code), ' ', '') COLLATE utf8mb4_general_ci
JOIN users u ON u.username = m.teacher COLLATE utf8mb4_general_ci AND u.role IN ('staff','professor','department_head','dean','admin','ea')
SET c.faculty_id = u.user_id, c.semester = '1', c.status = 'active'
WHERE m.teacher IS NOT NULL;
UPDATE courses c
JOIN map_ct m ON REPLACE(UPPER(c.course_code), ' ', '') = REPLACE(UPPER(m.code), ' ', '') COLLATE utf8mb4_general_ci
SET c.faculty_id = NULL
WHERE m.teacher IS NULL;

-- ---------------------------------------------------------------------
-- 7. VERIFICATION (read-only reports printed after import)
-- ---------------------------------------------------------------------
SELECT 'A. Mr. Aze Desmond account' AS report, u.username, u.email, u.role, u.is_active, s.staff_number FROM users u LEFT JOIN staff s ON u.user_id = s.staff_id COLLATE utf8mb4_general_ci WHERE u.username = 'mrazedesmond_lect';
SELECT 'B. Aze courses (expect 4)' AS report, c.course_code, cs.section_code FROM class_sections cs JOIN courses c ON c.course_id = cs.course_id COLLATE utf8mb4_general_ci WHERE cs.faculty_id = (SELECT user_id FROM users WHERE username = 'mrazedesmond_lect') AND cs.academic_year = @YEAR ORDER BY c.course_code;
SELECT 'C. Timetable sections still UNASSIGNED (expect PHI1011, MAT1106, MAT1105, FRE1013, ICT3101)' AS report, c.course_code, cs.section_code FROM class_sections cs JOIN courses c ON c.course_id = cs.course_id COLLATE utf8mb4_general_ci JOIN map_ct m ON REPLACE(UPPER(c.course_code), ' ', '') = REPLACE(UPPER(m.code), ' ', '') COLLATE utf8mb4_general_ci WHERE cs.academic_year = @YEAR AND cs.semester IN ('1','First') AND cs.faculty_id IS NULL ORDER BY c.course_code;
SELECT 'D. Sections held by STUDENTS (expect zero rows)' AS report, c.course_code, u.username FROM class_sections cs JOIN courses c ON c.course_id = cs.course_id COLLATE utf8mb4_general_ci JOIN users u ON cs.faculty_id = u.user_id WHERE cs.academic_year = @YEAR AND u.role = 'student';
SELECT 'E. Renames + new course (expect ICT1104, CNS2105, CSC2107)' AS report, course_code, course_name FROM courses WHERE course_code IN ('ICT1104','CNS2105','CSC2107') ORDER BY course_code;
SELECT 'F. Courses per teacher 2026-2027 First' AS report, TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))) AS teacher, COUNT(DISTINCT cs.course_id) AS courses FROM class_sections cs JOIN users u ON cs.faculty_id = u.user_id COLLATE utf8mb4_general_ci WHERE cs.academic_year = @YEAR AND cs.semester IN ('1','First') GROUP BY teacher ORDER BY teacher;
SELECT 'G. ID integrity (dup counts must all be 0)' AS report, (SELECT COUNT(*) FROM users) AS users, (SELECT COUNT(*) FROM staff) AS staff, (SELECT COUNT(*) FROM (SELECT username FROM users GROUP BY username HAVING COUNT(*) > 1) AS d1) AS dup_usernames, (SELECT COUNT(*) FROM (SELECT email FROM users WHERE email IS NOT NULL GROUP BY email HAVING COUNT(*) > 1) AS d2) AS dup_emails, (SELECT COUNT(*) FROM (SELECT staff_number FROM staff GROUP BY staff_number HAVING COUNT(*) > 1) AS d3) AS dup_staff_numbers;
DROP TEMPORARY TABLE IF EXISTS map_ct;
