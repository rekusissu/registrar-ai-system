CREATE TABLE IF NOT EXISTS guardian_portal_accounts (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    invite_hash CHAR(64) NULL UNIQUE,
    invite_until DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_portal_links (
    guardian_id INT NOT NULL PRIMARY KEY,
    account_id INT NOT NULL,
    authorization_basis ENUM('minor','student') NULL DEFAULT NULL,
    granted_by INT NULL,
    granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (guardian_id) REFERENCES guardians(id) ON DELETE CASCADE,
    FOREIGN KEY (account_id) REFERENCES guardian_portal_accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_gate_scans (
    scan_id INT NOT NULL PRIMARY KEY,
    reader_id INT NULL,
    FOREIGN KEY (scan_id) REFERENCES rfid_scan_logs(id) ON DELETE CASCADE,
    FOREIGN KEY (reader_id) REFERENCES card_readers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_calls (
    id CHAR(32) NOT NULL PRIMARY KEY,
    student_id INT NOT NULL,
    guardian_id INT NOT NULL,
    account_id INT NOT NULL,
    staff_id INT NOT NULL,
    mode ENUM('voice','video') NOT NULL,
    state ENUM('ringing','connecting','connected','declined','missed','ended','failed') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at DATETIME NULL,
    connected_at DATETIME NULL,
    finished_at DATETIME NULL,
    INDEX idx_gc_guardian (account_id,state,created_at),
    INDEX idx_gc_staff (staff_id,state,created_at),
    FOREIGN KEY (guardian_id) REFERENCES guardians(id) ON DELETE CASCADE,
    FOREIGN KEY (account_id) REFERENCES guardian_portal_accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (staff_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_call_signals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    call_id CHAR(32) NOT NULL,
    sender ENUM('staff','guardian') NOT NULL,
    kind ENUM('offer','answer','ice') NOT NULL,
    payload TEXT NOT NULL,
    INDEX idx_gcs_call (call_id,id),
    FOREIGN KEY (call_id) REFERENCES guardian_calls(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_portal_sessions (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    account_id INT NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_gps_account (account_id,expires_at),
    FOREIGN KEY (account_id) REFERENCES guardian_portal_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS guardian_portal_devices (
    token VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    account_id INT NOT NULL,
    session_hash CHAR(64) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gpd_account (account_id,updated_at),
    FOREIGN KEY (account_id) REFERENCES guardian_portal_accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (session_hash) REFERENCES guardian_portal_sessions(token_hash) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
