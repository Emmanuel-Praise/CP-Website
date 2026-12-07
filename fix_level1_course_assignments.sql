SET @YEAR = '2026/2027';

START TRANSACTION;

INSERT INTO course_programs (course_id, program_id, course_type, course_name, program_name)
SELECT c.course_id, p.program_id, 'core', c.course_name, p.program_name
FROM courses c
JOIN programs p ON p.program_code = 'CNS'
WHERE c.course_code = 'MAT1106'
ON DUPLICATE KEY UPDATE
    course_type = 'core',
    course_name = VALUES(course_name),
    program_name = VALUES(program_name);

INSERT INTO course_programs (course_id, program_id, course_type, course_name, program_name)
SELECT c.course_id, p.program_id, 'core', c.course_name, p.program_name
FROM courses c
JOIN programs p ON p.program_code = 'SWE'
WHERE c.course_code = 'MAT1106'
ON DUPLICATE KEY UPDATE
    course_type = 'core',
    course_name = VALUES(course_name),
    program_name = VALUES(program_name);

INSERT INTO course_programs (course_id, program_id, course_type, course_name, program_name)
SELECT c.course_id, p.program_id, 'core', c.course_name, p.program_name
FROM courses c
JOIN programs p ON p.program_code = 'CNS'
WHERE c.course_code = 'MAT1105'
ON DUPLICATE KEY UPDATE
    course_type = 'core',
    course_name = VALUES(course_name),
    program_name = VALUES(program_name);

INSERT INTO course_programs (course_id, program_id, course_type, course_name, program_name)
SELECT c.course_id, p.program_id, 'core', c.course_name, p.program_name
FROM courses c
JOIN programs p ON p.program_code = 'CSC'
WHERE c.course_code IN ('CSC1101', 'CSC1103', 'ICT1104', 'MAT1101')
ON DUPLICATE KEY UPDATE
    course_type = 'core',
    course_name = VALUES(course_name),
    program_name = VALUES(program_name);

UPDATE courses c
JOIN programs p ON p.program_code = 'CSC'
SET c.department_id = p.department_id
WHERE c.course_code IN ('CSC1101', 'CSC1103', 'ICT1104', 'MAT1101');

UPDATE courses c
JOIN programs p ON p.program_code = 'CNS'
SET c.department_id = p.department_id
WHERE c.course_code IN ('MAT1105', 'MAT1106');

UPDATE courses
SET academic_year = @YEAR
WHERE course_code = 'CSC1201';

COMMIT;

SELECT c.course_code, c.course_name, p.program_code, p.program_name, cp.course_type
FROM course_programs cp
JOIN courses c ON c.course_id = cp.course_id
JOIN programs p ON p.program_id = cp.program_id
WHERE c.course_code IN ('MAT1106', 'MAT1105', 'CSC1103', 'ICT1104', 'MAT1101', 'CSC1101', 'CSC1201')
ORDER BY c.course_code, p.program_code;

SELECT c.course_code, c.course_name, d.department_name, c.course_level, c.semester, c.status, c.academic_year
FROM courses c
LEFT JOIN departments d ON d.department_id = c.department_id
WHERE c.course_code IN ('MAT1106', 'MAT1105', 'CSC1103', 'ICT1104', 'MAT1101', 'CSC1101', 'CSC1201')
ORDER BY c.course_code;
