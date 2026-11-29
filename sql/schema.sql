-- ============================================================================
-- Employee Management & Payroll System - Phase 1
-- MySQL / MariaDB schema
--
-- Import instructions:
--   1. Create the database in phpMyAdmin (or the hosting control panel).
--   2. Select the database, then open the Import tab.
--   3. Upload this file and click Go.
-- ============================================================================

CREATE DATABASE IF NOT EXISTS employee_payroll DEFAULT CHARACTER SET utf8mb4;
USE employee_payroll;

-- ----------------------------------------------------------------------------
-- Roles
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS roles (
    role_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_name VARCHAR(50) NOT NULL,
    role_description VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id),
    UNIQUE KEY uk_role_name (role_name)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- Employees (records + login accounts; no payroll/salary data in Phase 1)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS employees (
    employee_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_code VARCHAR(20) NOT NULL,
    username VARCHAR(50) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(50) NOT NULL,
    last_name VARCHAR(50) NOT NULL,
    email VARCHAR(100) DEFAULT NULL,
    contact_number VARCHAR(30) DEFAULT NULL,
    department VARCHAR(50) DEFAULT NULL,
    job_title VARCHAR(50) DEFAULT NULL,
    employment_status ENUM('active','inactive','on_leave','terminated') NOT NULL DEFAULT 'active',
    date_hired DATE DEFAULT NULL,
    role_id INT UNSIGNED NOT NULL,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by INT UNSIGNED DEFAULT NULL,
    updated_by INT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (employee_id),
    UNIQUE KEY uk_employee_code (employee_code),
    UNIQUE KEY uk_username (username),
    KEY idx_employees_email (email),
    KEY idx_employees_role (role_id),
    KEY idx_employees_status (employment_status),
    CONSTRAINT fk_employees_role FOREIGN KEY (role_id) REFERENCES roles (role_id),
    CONSTRAINT fk_employees_created_by FOREIGN KEY (created_by) REFERENCES employees (employee_id) ON DELETE SET NULL,
    CONSTRAINT fk_employees_updated_by FOREIGN KEY (updated_by) REFERENCES employees (employee_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- Login attempt tracking (basic brute-force / rate-limiting data)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    identifier VARCHAR(100) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    success TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (attempt_id),
    KEY idx_login_attempts_identifier (identifier),
    KEY idx_login_attempts_ip (ip_address),
    KEY idx_login_attempts_time (attempted_at)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- Seed roles (no default accounts or passwords are created here)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO roles (role_name, role_description) VALUES
    ('Administrator', 'Full access to manage employee records and accounts'),
    ('Employee', 'Can log in and view their own profile only');

-- ============================================================================
-- Phase 2: Attendance and working hours
-- ============================================================================
CREATE TABLE IF NOT EXISTS attendance (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    time_in TIME DEFAULT NULL,
    time_out TIME DEFAULT NULL,
    hours_worked DECIMAL(6,2) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    edited_at TIMESTAMP NULL DEFAULT NULL,
    edited_by INT UNSIGNED DEFAULT NULL,
    edit_reason VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_attendance_employee_date (employee_id, work_date),
    KEY idx_attendance_employee (employee_id),
    KEY idx_attendance_date (work_date),
    CONSTRAINT fk_attendance_employee FOREIGN KEY (employee_id) REFERENCES employees (employee_id),
    CONSTRAINT fk_attendance_edited_by FOREIGN KEY (edited_by) REFERENCES employees (employee_id)
) ENGINE=InnoDB;

-- ============================================================================
-- Phase 3: Manning / Scheduling
-- ============================================================================
CREATE TABLE IF NOT EXISTS posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    site_location VARCHAR(255) DEFAULT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS shift_templates (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    type ENUM('EIGHT_HOUR', 'TWELVE_HOUR', 'RELIEVER') NOT NULL,
    start_time TIME DEFAULT NULL,
    end_time TIME DEFAULT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schedules (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    post_id INT UNSIGNED NOT NULL,
    shift_template_id INT UNSIGNED DEFAULT NULL,
    work_date DATE NOT NULL,
    planned_start TIME NOT NULL,
    planned_end TIME NOT NULL,
    planned_hours DECIMAL(5,2) DEFAULT NULL,
    segment_note VARCHAR(255) DEFAULT NULL,
    status ENUM('SCHEDULED', 'COVERED', 'CANCELLED') NOT NULL DEFAULT 'SCHEDULED',
    created_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_schedules_employee_date (employee_id, work_date),
    KEY idx_schedules_post_date (post_id, work_date),
    KEY idx_schedules_status (status),
    CONSTRAINT fk_schedules_employee FOREIGN KEY (employee_id) REFERENCES employees (employee_id),
    CONSTRAINT fk_schedules_post FOREIGN KEY (post_id) REFERENCES posts (id),
    CONSTRAINT fk_schedules_template FOREIGN KEY (shift_template_id) REFERENCES shift_templates (id),
    CONSTRAINT fk_schedules_created_by FOREIGN KEY (created_by) REFERENCES employees (employee_id)
) ENGINE=InnoDB;

ALTER TABLE attendance
    ADD COLUMN schedule_id INT UNSIGNED DEFAULT NULL AFTER edit_reason,
    ADD CONSTRAINT fk_attendance_schedule FOREIGN KEY (schedule_id) REFERENCES schedules (id);

INSERT IGNORE INTO roles (role_name, role_description) VALUES
    ('AOO', 'Area Operations Officer - creates and assigns guard schedules');

INSERT IGNORE INTO posts (name, site_location) VALUES
    ('Main Gate', 'Head Office Building'),
    ('Perimeter Patrol', 'Site Perimeter');

INSERT IGNORE INTO shift_templates (name, type, start_time, end_time) VALUES
    ('8-Hour Day Shift', 'EIGHT_HOUR', '06:00:00', '14:00:00'),
    ('8-Hour Night Shift', 'EIGHT_HOUR', '22:00:00', '06:00:00'),
    ('12-Hour Day Shift', 'TWELVE_HOUR', '06:00:00', '18:00:00'),
    ('12-Hour Night Shift', 'TWELVE_HOUR', '18:00:00', '06:00:00');