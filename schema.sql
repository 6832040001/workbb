SET time_zone = '+07:00';

CREATE DATABASE IF NOT EXISTS `work_attendance`
DEFAULT CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE `work_attendance`;

-- 1. ตารางกำหนดวันและเวลาเข้างาน-ออกงานของแต่ละ Profile
CREATE TABLE IF NOT EXISTS `role_schedules` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `role_name` VARCHAR(50) NOT NULL UNIQUE,
    `check_in_time` TIME NOT NULL DEFAULT '08:00:00',
    `check_out_time` TIME NOT NULL DEFAULT '16:30:00',
    `work_days` VARCHAR(30) NOT NULL DEFAULT '1,2,3,4,5',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `role_schedules` (`role_name`, `check_in_time`, `check_out_time`, `work_days`) VALUES
('ผู้อำนวยการ', '08:00:00', '16:30:00', '1,2,3,4,5'),
('ครู', '08:00:00', '16:30:00', '1,2,3,4,5'),
('ผู้จัดการ', '08:00:00', '16:30:00', '1,2,3,4,5'),
('นักการภารโรง', '07:30:00', '16:30:00', '1,2,3,4,5'),
('เด็กฝึกงาน', '08:30:00', '16:30:00', '1,2,3,4,5');

-- 2. ตารางลงทะเบียนอุปกรณ์โดย Admin ( device_id ห้ามซ้ำ )
CREATE TABLE IF NOT EXISTS `users_devices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` VARCHAR(50) NOT NULL,
    `user_name` VARCHAR(100) NOT NULL,
    `role` VARCHAR(50) NOT NULL DEFAULT 'ครู',
    `device_id` VARCHAR(100) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. ตารางประวัติการลงเวลา
CREATE TABLE IF NOT EXISTS `attendance_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` VARCHAR(50) NOT NULL,
    `user_name` VARCHAR(100) DEFAULT '',
    `role` VARCHAR(50) DEFAULT '',
    `device_id` VARCHAR(100) DEFAULT '',
    `type` ENUM('CHECK_IN', 'CHECK_OUT') NOT NULL,
    `latitude` DOUBLE NOT NULL,
    `longitude` DOUBLE NOT NULL,
    `distance_meters` FLOAT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_user_id` (`user_id`),
    INDEX `idx_device_id` (`device_id`),
    INDEX `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. ตารางบันทึกการลา (ลาป่วย / ลากิจ / ลาพักร้อน / ลาอื่นๆ)
CREATE TABLE IF NOT EXISTS `leave_records` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` VARCHAR(50) NOT NULL,
    `user_name` VARCHAR(100) NOT NULL,
    `role` VARCHAR(50) DEFAULT '',
    `leave_type` ENUM('ลาป่วย', 'ลากิจ', 'ลาพักร้อน', 'ลาอื่นๆ') NOT NULL,
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `total_days` DECIMAL(4,1) NOT NULL DEFAULT 1.0,
    `reason` TEXT,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_leave_user_id` (`user_id`),
    INDEX `idx_leave_dates` (`start_date`, `end_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. ตารางผู้ดูแลระบบ (Admin Login) — ค่าเริ่มต้นจะถูกสร้างอัตโนมัติ: Admin / 1234
CREATE TABLE IF NOT EXISTS `admin_users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
