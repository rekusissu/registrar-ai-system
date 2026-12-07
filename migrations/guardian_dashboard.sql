CREATE TABLE IF NOT EXISTS guardian_portal_shares (
    guardian_id INT NOT NULL PRIMARY KEY,
    share_grades TINYINT(1) NOT NULL DEFAULT 0,
    share_balance TINYINT(1) NOT NULL DEFAULT 0,
    FOREIGN KEY (guardian_id) REFERENCES guardian_portal_links(guardian_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_portal_events (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    starts_at DATETIME NOT NULL,
    venue VARCHAR(120) NULL,
    details VARCHAR(500) NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gpe_published (is_published,starts_at,id),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_portal_document_shares (
    guardian_id INT NOT NULL PRIMARY KEY,
    account_id INT NOT NULL,
    FOREIGN KEY (guardian_id) REFERENCES guardian_portal_links(guardian_id) ON DELETE CASCADE,
    FOREIGN KEY (account_id) REFERENCES guardian_portal_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_portal_notices (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    student_id INT NULL,
    title VARCHAR(120) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_gpn_scope (student_id,is_published,created_at,id),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Match the account, student, and date filters in Guardian call history.
-- Apply guardian_portal.sql first. The metadata check keeps reruns safe.
SET @guardian_history_index_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'guardian_calls'
          AND INDEX_NAME = 'idx_gc_student_history'
    ),
    'DO 0',
    'ALTER TABLE guardian_calls ADD INDEX idx_gc_student_history (account_id,student_id,created_at,id)'
);
PREPARE guardian_history_index_stmt FROM @guardian_history_index_sql;
EXECUTE guardian_history_index_stmt;
DEALLOCATE PREPARE guardian_history_index_stmt;
