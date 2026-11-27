-- Run once on an existing Registrar database.
CREATE TABLE IF NOT EXISTS user_identity_photos (
    user_id INT NOT NULL PRIMARY KEY,
    mime VARCHAR(20) NOT NULL,
    photo MEDIUMBLOB NOT NULL,
    face_feature TEXT NOT NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS student_face_references (
    student_id INT NOT NULL PRIMARY KEY,
    document_id INT NOT NULL,
    file_hash CHAR(64) NOT NULL,
    approved_by INT NOT NULL,
    approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE,
    FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS screen_privacy_incidents (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    operator_id INT NOT NULL,
    possible_staff_id INT NULL,
    review_status VARCHAR(32) NOT NULL DEFAULT 'identity_unconfirmed',
    snapshot MEDIUMBLOB NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (created_at),
    FOREIGN KEY (operator_id) REFERENCES users(id),
    FOREIGN KEY (possible_staff_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET @vision_parent_id_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'queue_tickets'
          AND COLUMN_NAME = 'parent_id_check'
    ),
    'DO 0',
    'ALTER TABLE queue_tickets ADD COLUMN parent_id_check TINYINT(1) NOT NULL DEFAULT 0'
);
PREPARE vision_parent_id_stmt FROM @vision_parent_id_sql;
EXECUTE vision_parent_id_stmt;
DEALLOCATE PREPARE vision_parent_id_stmt;
