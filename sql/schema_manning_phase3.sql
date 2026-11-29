-- ============================================================================
-- Employee Management & Payroll System - Phase 3
-- Manning / Scheduling (security industry)
-- MySQL / MariaDB migration
--
-- For existing Phase 1/2/2B installs: import this file in phpMyAdmin after
-- the earlier schemas have been imported.
-- ============================================================================

USE employee_payroll;

-- ----------------------------------------------------------------------------
-- Posts (guard posts / sites)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    site_location VARCHAR(255) DEFAULT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- Shift templates
-- ----------------------------------------------------------------------------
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

-- ----------------------------------------------------------------------------
-- Schedules (shift segments; one row per segment, multiple per day allowed)
-- ----------------------------------------------------------------------------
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

-- ----------------------------------------------------------------------------
-- Link attendance to schedule (Phase 3 addition to Phase 2 table)
-- ----------------------------------------------------------------------------
ALTER TABLE attendance
    ADD COLUMN schedule_id INT UNSIGNED DEFAULT NULL AFTER edit_reason,
    ADD CONSTRAINT fk_attendance_schedule FOREIGN KEY (schedule_id) REFERENCES schedules (id);

-- ----------------------------------------------------------------------------
-- Seed roles
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO roles (role_name, role_description) VALUES
    ('AOO', 'Area Operations Officer - creates and assigns guard schedules');

-- ----------------------------------------------------------------------------
-- Seed posts
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO posts (name, site_location) VALUES
    ('Main Gate', 'Head Office Building'),
    ('Perimeter Patrol', 'Site Perimeter');

-- ----------------------------------------------------------------------------
-- Seed shift templates
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO shift_templates (name, type, start_time, end_time) VALUES
    ('8-Hour Day Shift', 'EIGHT_HOUR', '06:00:00', '14:00:00'),
    ('8-Hour Night Shift', 'EIGHT_HOUR', '22:00:00', '06:00:00'),
    ('12-Hour Day Shift', 'TWELVE_HOUR', '06:00:00', '18:00:00'),
    ('12-Hour Night Shift', 'TWELVE_HOUR', '18:00:00', '06:00:00');