CREATE TABLE IF NOT EXISTS student_kiosk_pins (
    student_id INT NOT NULL PRIMARY KEY,
    pin_hash VARCHAR(255) NOT NULL,
    failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET @kiosk_parent_id_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'queue_tickets'
          AND COLUMN_NAME = 'parent_id_check'
    ),
    'DO 0',
    'ALTER TABLE queue_tickets ADD COLUMN parent_id_check TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE kiosk_parent_id_stmt FROM @kiosk_parent_id_sql;
EXECUTE kiosk_parent_id_stmt;
DEALLOCATE PREPARE kiosk_parent_id_stmt;
