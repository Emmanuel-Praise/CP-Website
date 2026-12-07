-- University School Management System
-- Database Creation Script

-- Drop database if exists and create new one
DROP DATABASE IF EXISTS university_management;
CREATE DATABASE university_management;

\c university_management;

-- Enable necessary extensions
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

-- Create ENUM types
CREATE TYPE user_role AS ENUM ('admin', 'dean', 'department_head', 'professor', 'staff', 'student', 'ea');
CREATE TYPE gender_type AS ENUM ('male', 'female', 'other');
CREATE TYPE course_status AS ENUM ('active', 'inactive', 'archived');
CREATE TYPE enrollment_status AS ENUM ('enrolled', 'pending', 'dropped', 'completed');
CREATE TYPE grade_type AS ENUM ('A', 'B', 'C', 'D', 'F', 'I', 'W');
CREATE TYPE attendance_status AS ENUM ('present', 'absent', 'late', 'excused');
CREATE TYPE semester_type AS ENUM ('fall', 'spring', 'summer', 'winter');
CREATE TYPE employment_status AS ENUM ('full_time', 'part_time', 'contract', 'adjunct');

-- Users table (for all system users)
CREATE TABLE users (
    user_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    username VARCHAR(50) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role user_role NOT NULL,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    date_of_birth DATE,
    gender gender_type,
    phone_number VARCHAR(20),
    address TEXT,
    profile_image_url VARCHAR(255),
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_login TIMESTAMP
);

-- Departments table
CREATE TABLE departments (
    department_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    department_code VARCHAR(10) UNIQUE NOT NULL,
    department_name VARCHAR(100) NOT NULL,
    description TEXT,
    head_id UUID REFERENCES users(user_id),
    established_date DATE,
    email VARCHAR(100),
    phone_number VARCHAR(20),
    location VARCHAR(100),
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Programs table
CREATE TABLE programs (
    program_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    program_code VARCHAR(10) UNIQUE NOT NULL,
    program_name VARCHAR(100) NOT NULL,
    description TEXT,
    department_id UUID REFERENCES departments(department_id),
    duration_years INTEGER DEFAULT 4,
    total_credits INTEGER DEFAULT 120,
    degree_type VARCHAR(50), -- e.g., Bachelor, Master, PhD
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Students table (extends users)
CREATE TABLE students (
    student_id UUID PRIMARY KEY REFERENCES users(user_id),
    student_number VARCHAR(20) UNIQUE NOT NULL,
    program_id UUID REFERENCES programs(program_id),
    enrollment_date DATE NOT NULL,
    expected_graduation_date DATE,
    current_year INTEGER DEFAULT 1,
    current_semester INTEGER DEFAULT 1,
    gpa DECIMAL(3,2) DEFAULT 0.00,
    total_credits_earned INTEGER DEFAULT 0,
    academic_status VARCHAR(50) DEFAULT 'good_standing',
    advisor_id UUID REFERENCES users(user_id),
    emergency_contact_name VARCHAR(100),
    emergency_contact_phone VARCHAR(20),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Faculty table (extends users)
CREATE TABLE faculty (
    faculty_id UUID PRIMARY KEY REFERENCES users(user_id),
    faculty_number VARCHAR(20) UNIQUE NOT NULL,
    department_id UUID REFERENCES departments(department_id),
    employment_status employment_status NOT NULL,
    hire_date DATE NOT NULL,
    office_location VARCHAR(100),
    office_hours TEXT,
    specialization TEXT,
    rank VARCHAR(50), -- e.g., Assistant Professor, Associate Professor, Professor
    salary DECIMAL(10,2),
    is_advisor BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Staff table (extends users)
CREATE TABLE staff (
    staff_id UUID PRIMARY KEY REFERENCES users(user_id),
    staff_number VARCHAR(20) UNIQUE NOT NULL,
    department_id UUID REFERENCES departments(department_id),
    position VARCHAR(100) NOT NULL,
    employment_status employment_status NOT NULL,
    hire_date DATE NOT NULL,
    office_location VARCHAR(100),
    supervisor_id UUID REFERENCES users(user_id),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Courses table
CREATE TABLE courses (
    course_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    course_code VARCHAR(20) UNIQUE NOT NULL,
    course_name VARCHAR(100) NOT NULL,
    description TEXT,
    department_id UUID REFERENCES departments(department_id),
    credits INTEGER NOT NULL,
    prerequisites TEXT,
    course_level INTEGER, -- 100, 200, 300, 400 level
    status course_status DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Class sections table
CREATE TABLE class_sections (
    section_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    section_code VARCHAR(20) NOT NULL,
    course_id UUID REFERENCES courses(course_id),
    faculty_id UUID REFERENCES faculty(faculty_id),
    semester semester_type NOT NULL,
    academic_year INTEGER NOT NULL,
    room_number VARCHAR(20),
    schedule TEXT, -- e.g., "Mon/Wed 10:00-11:30"
    max_capacity INTEGER DEFAULT 30,
    current_enrollment INTEGER DEFAULT 0,
    start_date DATE,
    end_date DATE,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(section_code, academic_year, semester)
);

-- Enrollments table
CREATE TABLE enrollments (
    enrollment_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    student_id UUID REFERENCES students(student_id),
    section_id UUID REFERENCES class_sections(section_id),
    enrollment_date DATE DEFAULT CURRENT_DATE,
    enrollment_status enrollment_status DEFAULT 'enrolled',
    grade grade_type,
    grade_points DECIMAL(3,2),
    credits_earned INTEGER,
    attendance_percentage DECIMAL(5,2),
    attendance_score DECIMAL(5,2) DEFAULT 0.00,
    ca_score DECIMAL(5,2) DEFAULT 0.00,
    practicals_score DECIMAL(5,2) DEFAULT 0.00,
    exam_score DECIMAL(5,2) DEFAULT 0.00,
    total_score DECIMAL(5,2) DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(student_id, section_id)
);

-- Attendance table
CREATE TABLE attendance (
    attendance_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    enrollment_id UUID REFERENCES enrollments(enrollment_id),
    class_date DATE NOT NULL,
    status attendance_status DEFAULT 'absent',
    notes TEXT,
    recorded_by UUID REFERENCES users(user_id),
    recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(enrollment_id, class_date)
);

-- Assignments table
CREATE TABLE assignments (
    assignment_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    section_id UUID REFERENCES class_sections(section_id),
    assignment_name VARCHAR(100) NOT NULL,
    description TEXT,
    due_date TIMESTAMP,
    max_points DECIMAL(5,2),
    weight DECIMAL(5,2), -- percentage of final grade
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Grades table for assignments
CREATE TABLE assignment_grades (
    grade_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    assignment_id UUID REFERENCES assignments(assignment_id),
    enrollment_id UUID REFERENCES enrollments(enrollment_id),
    points_earned DECIMAL(5,2),
    feedback TEXT,
    submitted_at TIMESTAMP,
    graded_at TIMESTAMP,
    graded_by UUID REFERENCES users(user_id),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(assignment_id, enrollment_id)
);

-- Buildings table
CREATE TABLE buildings (
    building_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    building_code VARCHAR(10) UNIQUE NOT NULL,
    building_name VARCHAR(100) NOT NULL,
    location_description TEXT,
    total_floors INTEGER DEFAULT 1,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Rooms table
CREATE TABLE rooms (
    room_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    room_number VARCHAR(20) NOT NULL,
    building_id UUID REFERENCES buildings(building_id),
    room_type VARCHAR(50), -- classroom, lab, office, etc.
    capacity INTEGER,
    equipment TEXT,
    is_available BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(room_number, building_id)
);

-- Events table
CREATE TABLE events (
    event_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    event_name VARCHAR(100) NOT NULL,
    description TEXT,
    event_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME,
    location VARCHAR(200),
    organizer_id UUID REFERENCES users(user_id),
    event_type VARCHAR(50), -- academic, social, sports, etc.
    is_public BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Announcements table
CREATE TABLE announcements (
    announcement_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    title VARCHAR(200) NOT NULL,
    content TEXT NOT NULL,
    author_id UUID REFERENCES users(user_id),
    target_audience user_role[], -- Array of roles this announcement is for
    is_published BOOLEAN DEFAULT FALSE,
    published_at TIMESTAMP,
    expires_at TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Fees table
CREATE TABLE fees (
    fee_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    fee_type VARCHAR(100) NOT NULL,
    description TEXT,
    amount DECIMAL(10,2) NOT NULL,
    semester semester_type,
    academic_year INTEGER,
    due_date DATE,
    is_mandatory BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Student fees table
CREATE TABLE student_fees (
    student_fee_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    student_id UUID REFERENCES students(student_id),
    fee_id UUID REFERENCES fees(fee_id),
    amount_due DECIMAL(10,2) NOT NULL,
    amount_paid DECIMAL(10,2) DEFAULT 0,
    payment_date DATE,
    payment_method VARCHAR(50),
    transaction_id VARCHAR(100),
    status VARCHAR(50) DEFAULT 'pending',
    due_date DATE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(student_id, fee_id)
);

-- Audit log table
CREATE TABLE audit_log (
    audit_id UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id UUID REFERENCES users(user_id),
    action VARCHAR(100) NOT NULL,
    table_name VARCHAR(50),
    record_id UUID,
    old_values JSONB,
    new_values JSONB,
    ip_address INET,
    user_agent TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Indexes for better performance
CREATE INDEX idx_users_role ON users(role);
CREATE INDEX idx_users_email ON users(email);
CREATE INDEX idx_students_program ON students(program_id);
CREATE INDEX idx_faculty_department ON faculty(department_id);
CREATE INDEX idx_courses_department ON courses(department_id);
CREATE INDEX idx_enrollments_student ON enrollments(student_id);
CREATE INDEX idx_enrollments_section ON enrollments(section_id);
CREATE INDEX idx_class_sections_course ON class_sections(course_id);
CREATE INDEX idx_class_sections_faculty ON class_sections(faculty_id);
CREATE INDEX idx_attendance_enrollment ON attendance(enrollment_id);
CREATE INDEX idx_assignment_grades_enrollment ON assignment_grades(enrollment_id);
CREATE INDEX idx_student_fees_student ON student_fees(student_id);
CREATE INDEX idx_audit_log_user ON audit_log(user_id);
CREATE INDEX idx_announcements_published ON announcements(is_published, created_at);

-- Functions

-- Function to update updated_at timestamp
CREATE OR REPLACE FUNCTION update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ language 'plpgsql';

-- Function to calculate GPA
CREATE OR REPLACE FUNCTION calculate_gpa(student_uuid UUID)
RETURNS DECIMAL(3,2) AS $$
DECLARE
    total_points DECIMAL;
    total_credits INTEGER;
    gpa DECIMAL(3,2);
BEGIN
    SELECT 
        COALESCE(SUM(e.credits_earned * 
            CASE e.grade
                WHEN 'A' THEN 4.0
                WHEN 'B' THEN 3.0
                WHEN 'C' THEN 2.0
                WHEN 'D' THEN 1.0
                WHEN 'F' THEN 0.0
                ELSE 0.0
            END), 0),
        COALESCE(SUM(e.credits_earned), 0)
    INTO total_points, total_credits
    FROM enrollments e
    WHERE e.student_id = student_uuid 
        AND e.enrollment_status = 'completed'
        AND e.grade IS NOT NULL
        AND e.grade != 'I'
        AND e.grade != 'W';

    IF total_credits > 0 THEN
        gpa := total_points / total_credits;
    ELSE
        gpa := 0.00;
    END IF;

    RETURN gpa;
END;
$$ LANGUAGE plpgsql;

-- Function to check enrollment capacity
CREATE OR REPLACE FUNCTION check_enrollment_capacity()
RETURNS TRIGGER AS $$
BEGIN
    -- Check if section has capacity
    IF (SELECT current_enrollment FROM class_sections WHERE section_id = NEW.section_id) >= 
       (SELECT max_capacity FROM class_sections WHERE section_id = NEW.section_id) THEN
        RAISE EXCEPTION 'Section has reached maximum capacity';
    END IF;
    
    -- Update enrollment count
    UPDATE class_sections 
    SET current_enrollment = current_enrollment + 1 
    WHERE section_id = NEW.section_id;
    
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- Function to handle enrollment deletion
CREATE OR REPLACE FUNCTION handle_enrollment_deletion()
RETURNS TRIGGER AS $$
BEGIN
    -- Decrease enrollment count
    UPDATE class_sections 
    SET current_enrollment = current_enrollment - 1 
    WHERE section_id = OLD.section_id;
    
    RETURN OLD;
END;
$$ LANGUAGE plpgsql;

-- Triggers

-- Update triggers for updated_at
CREATE TRIGGER update_users_updated_at BEFORE UPDATE ON users
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

CREATE TRIGGER update_students_updated_at BEFORE UPDATE ON students
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

CREATE TRIGGER update_courses_updated_at BEFORE UPDATE ON courses
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

CREATE TRIGGER update_enrollments_updated_at BEFORE UPDATE ON enrollments
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

CREATE TRIGGER update_announcements_updated_at BEFORE UPDATE ON announcements
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

CREATE TRIGGER update_assignments_updated_at BEFORE UPDATE ON assignments
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

CREATE TRIGGER update_student_fees_updated_at BEFORE UPDATE ON student_fees
    FOR EACH ROW EXECUTE FUNCTION update_updated_at_column();

-- Enrollment capacity trigger
CREATE TRIGGER check_enrollment_capacity_trigger
    BEFORE INSERT ON enrollments
    FOR EACH ROW
    EXECUTE FUNCTION check_enrollment_capacity();

-- Enrollment deletion trigger
CREATE TRIGGER handle_enrollment_deletion_trigger
    BEFORE DELETE ON enrollments
    FOR EACH ROW
    EXECUTE FUNCTION handle_enrollment_deletion();

-- View for student academic summary
CREATE VIEW student_academic_summary AS
SELECT 
    s.student_id,
    u.first_name,
    u.last_name,
    s.student_number,
    p.program_name,
    s.current_year,
    s.current_semester,
    s.total_credits_earned,
    s.gpa,
    s.academic_status,
    COUNT(DISTINCT e.section_id) as total_courses_enrolled,
    COUNT(DISTINCT CASE WHEN e.enrollment_status = 'completed' THEN e.section_id END) as courses_completed
FROM students s
JOIN users u ON s.student_id = u.user_id
LEFT JOIN programs p ON s.program_id = p.program_id
LEFT JOIN enrollments e ON s.student_id = e.student_id
GROUP BY s.student_id, u.first_name, u.last_name, s.student_number, p.program_name, 
         s.current_year, s.current_semester, s.total_credits_earned, s.gpa, s.academic_status;

-- View for faculty course load
CREATE VIEW faculty_course_load AS
SELECT 
    f.faculty_id,
    u.first_name,
    u.last_name,
    f.faculty_number,
    d.department_name,
    COUNT(cs.section_id) as total_sections,
    SUM(cs.current_enrollment) as total_students
FROM faculty f
JOIN users u ON f.faculty_id = u.user_id
JOIN departments d ON f.department_id = d.department_id
LEFT JOIN class_sections cs ON f.faculty_id = cs.faculty_id
    AND cs.is_active = TRUE
GROUP BY f.faculty_id, u.first_name, u.last_name, f.faculty_number, d.department_name;

-- Initial admin user (password will be hashed in application)
-- Note: In production, use proper password hashing in your application
-- This is just for initial setup
INSERT INTO users (user_id, username, email, password_hash, role, first_name, last_name, is_active) VALUES
('11111111-1111-1111-1111-111111111111', 'admin', 'admin@university.edu', '$2a$12$YourHashedPasswordHere', 'admin', 'System', 'Administrator', TRUE);

COMMENT ON DATABASE university_management IS 'University School Management System Database';