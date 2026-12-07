-- University School Management System
-- MySQL Version of the Database Script

-- Create database
DROP DATABASE IF EXISTS university_management;
CREATE DATABASE university_management;
USE university_management;

-- Users table
CREATE TABLE users (
    user_id VARCHAR(36) PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'dean', 'department_head', 'professor', 'staff', 'student', 'ea') NOT NULL,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    date_of_birth DATE,
    gender ENUM('male', 'female', 'other'),
    phone_number VARCHAR(20),
    address TEXT,
    profile_image_url VARCHAR(255),
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_login TIMESTAMP NULL
);

-- Departments table
CREATE TABLE departments (
    department_id VARCHAR(36) PRIMARY KEY,
    department_code VARCHAR(10) UNIQUE NOT NULL,
    department_name VARCHAR(100) NOT NULL,
    description TEXT,
    head_id VARCHAR(36),
    established_date DATE,
    email VARCHAR(100),
    phone_number VARCHAR(20),
    location VARCHAR(100),
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (head_id) REFERENCES users(user_id)
);

-- Programs table
CREATE TABLE programs (
    program_id VARCHAR(36) PRIMARY KEY,
    program_code VARCHAR(10) UNIQUE NOT NULL,
    program_name VARCHAR(100) NOT NULL,
    description TEXT,
    department_id VARCHAR(36),
    duration_years INTEGER DEFAULT 4,
    total_credits INTEGER DEFAULT 120,
    degree_type VARCHAR(50),
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(department_id)
);

-- Students table
CREATE TABLE students (
    student_id VARCHAR(36) PRIMARY KEY,
    student_number VARCHAR(20) UNIQUE NOT NULL,
    program_id VARCHAR(36),
    enrollment_date DATE NOT NULL,
    expected_graduation_date DATE,
    current_year INTEGER DEFAULT 1,
    current_semester INTEGER DEFAULT 1,
    gpa DECIMAL(3,2) DEFAULT 0.00,
    total_credits_earned INTEGER DEFAULT 0,
    academic_status VARCHAR(50) DEFAULT 'good_standing',
    advisor_id VARCHAR(36),
    emergency_contact_name VARCHAR(100),
    emergency_contact_phone VARCHAR(20),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES users(user_id),
    FOREIGN KEY (program_id) REFERENCES programs(program_id),
    FOREIGN KEY (advisor_id) REFERENCES users(user_id)
);

-- Faculty table
CREATE TABLE faculty (
    faculty_id VARCHAR(36) PRIMARY KEY,
    faculty_number VARCHAR(20) UNIQUE NOT NULL,
    department_id VARCHAR(36),
    employment_status ENUM('full_time', 'part_time', 'contract', 'adjunct') NOT NULL,
    hire_date DATE NOT NULL,
    office_location VARCHAR(100),
    office_hours TEXT,
    specialization TEXT,
    rank VARCHAR(50),
    salary DECIMAL(10,2),
    is_advisor BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (faculty_id) REFERENCES users(user_id),
    FOREIGN KEY (department_id) REFERENCES departments(department_id)
);

-- Staff table
CREATE TABLE staff (
    staff_id VARCHAR(36) PRIMARY KEY,
    staff_number VARCHAR(20) UNIQUE NOT NULL,
    department_id VARCHAR(36),
    position VARCHAR(100) NOT NULL,
    employment_status ENUM('full_time', 'part_time', 'contract', 'adjunct') NOT NULL,
    hire_date DATE NOT NULL,
    office_location VARCHAR(100),
    supervisor_id VARCHAR(36),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (staff_id) REFERENCES users(user_id),
    FOREIGN KEY (department_id) REFERENCES departments(department_id),
    FOREIGN KEY (supervisor_id) REFERENCES users(user_id)
);

-- Courses table
CREATE TABLE courses (
    course_id VARCHAR(36) PRIMARY KEY,
    course_code VARCHAR(20) UNIQUE NOT NULL,
    course_name VARCHAR(100) NOT NULL,
    description TEXT,
    department_id VARCHAR(36),
    credits INTEGER NOT NULL,
    prerequisites TEXT,
    course_level INTEGER,
    status ENUM('active', 'inactive', 'archived') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (department_id) REFERENCES departments(department_id)
);

-- Class sections table
CREATE TABLE class_sections (
    section_id VARCHAR(36) PRIMARY KEY,
    section_code VARCHAR(20) NOT NULL,
    course_id VARCHAR(36),
    faculty_id VARCHAR(36),
    semester ENUM('fall', 'spring', 'summer', 'winter') NOT NULL,
    academic_year INTEGER NOT NULL,
    room_number VARCHAR(20),
    schedule TEXT,
    max_capacity INTEGER DEFAULT 30,
    current_enrollment INTEGER DEFAULT 0,
    start_date DATE,
    end_date DATE,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(section_code, academic_year, semester),
    FOREIGN KEY (course_id) REFERENCES courses(course_id),
    FOREIGN KEY (faculty_id) REFERENCES faculty(faculty_id)
);

-- Enrollments table
CREATE TABLE enrollments (
    enrollment_id VARCHAR(36) PRIMARY KEY,
    student_id VARCHAR(36),
    section_id VARCHAR(36),
    enrollment_date DATE DEFAULT (CURRENT_DATE),
    enrollment_status ENUM('enrolled', 'pending', 'dropped', 'completed') DEFAULT 'enrolled',
    grade ENUM('A', 'B', 'C', 'D', 'F', 'I', 'W'),
    grade_points DECIMAL(3,2),
    credits_earned INTEGER,
    attendance_percentage DECIMAL(5,2),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE(student_id, section_id),
    FOREIGN KEY (student_id) REFERENCES students(student_id),
    FOREIGN KEY (section_id) REFERENCES class_sections(section_id)
);

-- Attendance table (multiple sessions per day allowed via session_number)
CREATE TABLE attendance (
    attendance_id VARCHAR(36) PRIMARY KEY,
    enrollment_id VARCHAR(36),
    class_date DATE NOT NULL,
    session_number TINYINT NOT NULL DEFAULT 1,
    status ENUM('present', 'absent', 'late', 'excused') DEFAULT 'absent',
    notes TEXT,
    recorded_by VARCHAR(36),
    recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(enrollment_id, class_date, session_number),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(enrollment_id),
    FOREIGN KEY (recorded_by) REFERENCES users(user_id)
);

-- Assignments table
CREATE TABLE assignments (
    assignment_id VARCHAR(36) PRIMARY KEY,
    section_id VARCHAR(36),
    assignment_name VARCHAR(100) NOT NULL,
    description TEXT,
    due_date TIMESTAMP NULL,
    max_points DECIMAL(5,2),
    weight DECIMAL(5,2),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (section_id) REFERENCES class_sections(section_id)
);

-- Assignment Grades table
CREATE TABLE assignment_grades (
    grade_id VARCHAR(36) PRIMARY KEY,
    assignment_id VARCHAR(36),
    enrollment_id VARCHAR(36),
    points_earned DECIMAL(5,2),
    feedback TEXT,
    submitted_at TIMESTAMP NULL,
    graded_at TIMESTAMP NULL,
    graded_by VARCHAR(36),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(assignment_id, enrollment_id),
    FOREIGN KEY (assignment_id) REFERENCES assignments(assignment_id),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(enrollment_id),
    FOREIGN KEY (graded_by) REFERENCES users(user_id)
);

-- Announcements table
CREATE TABLE announcements (
    announcement_id VARCHAR(36) PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    content TEXT NOT NULL,
    author_id VARCHAR(36),
    is_published BOOLEAN DEFAULT FALSE,
    published_at TIMESTAMP NULL,
    expires_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (author_id) REFERENCES users(user_id)
);

-- Announcement Roles (Replacement for PG Array)
CREATE TABLE announcement_roles (
    announcement_id VARCHAR(36),
    role ENUM('admin', 'dean', 'department_head', 'professor', 'staff', 'student', 'ea'),
    PRIMARY KEY (announcement_id, role),
    FOREIGN KEY (announcement_id) REFERENCES announcements(announcement_id)
);

-- Fees table
CREATE TABLE fees (
    fee_id VARCHAR(36) PRIMARY KEY,
    fee_type VARCHAR(100) NOT NULL,
    description TEXT,
    amount DECIMAL(10,2) NOT NULL,
    semester ENUM('fall', 'spring', 'summer', 'winter'),
    academic_year INTEGER,
    due_date DATE,
    is_mandatory BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Student fees table
CREATE TABLE student_fees (
    student_fee_id VARCHAR(36) PRIMARY KEY,
    student_id VARCHAR(36),
    fee_id VARCHAR(36),
    amount_due DECIMAL(10,2) NOT NULL,
    amount_paid DECIMAL(10,2) DEFAULT 0,
    payment_date DATE,
    payment_method VARCHAR(50),
    transaction_id VARCHAR(100),
    status VARCHAR(50) DEFAULT 'pending',
    due_date DATE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE(student_id, fee_id),
    FOREIGN KEY (student_id) REFERENCES students(student_id),
    FOREIGN KEY (fee_id) REFERENCES fees(fee_id)
);

-- Audit log table
CREATE TABLE audit_log (
    audit_id VARCHAR(36) PRIMARY KEY,
    user_id VARCHAR(36),
    action VARCHAR(100) NOT NULL,
    table_name VARCHAR(50),
    record_id VARCHAR(36),
    old_values JSON,
    new_values JSON,
    ip_address VARCHAR(45),
    user_agent TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id)
);

-- Indexes
CREATE INDEX idx_users_role ON users(role);
CREATE INDEX idx_users_email ON users(email);
CREATE INDEX idx_students_program ON students(program_id);
CREATE INDEX idx_faculty_department ON faculty(department_id);
CREATE INDEX idx_courses_department ON courses(department_id);
CREATE INDEX idx_enrollments_student ON enrollments(student_id);
CREATE INDEX idx_enrollments_section ON enrollments(section_id);

-- Initial admin user
INSERT INTO users (user_id, username, email, password_hash, role, first_name, last_name, is_active) VALUES
('11111111-1111-1111-1111-111111111111', 'admin', 'admin@university.edu', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', 'System', 'Administrator', TRUE);

-- Add sample staff and student for testing
INSERT INTO users (user_id, username, email, password_hash, role, first_name, last_name, is_active) VALUES
('22222222-2222-2222-2222-222222222222', 'staff_member', 'staff@university.edu', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'staff', 'John', 'Staff', TRUE),
('33333333-3333-3333-3333-333333333333', 'student_user', 'student@university.edu', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'student', 'Jane', 'Student', TRUE);

-- Add sample student details
INSERT INTO students (student_id, student_number, enrollment_date, current_year) VALUES
('33333333-3333-3333-3333-333333333333', 'STU001', CURRENT_DATE, 1);

-- Add sample staff details
INSERT INTO staff (staff_id, staff_number, position, employment_status, hire_date) VALUES
('22222222-2222-2222-2222-222222222222', 'STA001', 'Lecturer', 'full_time', CURRENT_DATE);

-- Add some announcements
INSERT INTO announcements (announcement_id, title, content, is_published) VALUES
('a1111111-1111-1111-1111-111111111111', 'Welcome to CATUC', 'Welcome to the new academic year!', TRUE),
('a2222222-2222-2222-2222-222222222222', 'Exam Schedule', 'The exam schedule for Semester 1 has been released.', TRUE);
