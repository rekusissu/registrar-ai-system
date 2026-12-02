CREATE TABLE IF NOT EXISTS masterlist_periods (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    campus VARCHAR(24) NOT NULL,
    school_year CHAR(9) NOT NULL,
    term VARCHAR(12) NOT NULL,
    UNIQUE KEY uq_masterlist_period (campus, school_year, term)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS masterlist_period_feeds (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    period_id INT UNSIGNED NOT NULL,
    source ENUM('enrollment','scheduling') NOT NULL,
    content_hash CHAR(64) NOT NULL,
    row_count INT UNSIGNED NOT NULL,
    roster MEDIUMTEXT NOT NULL,
    imported_by INT NOT NULL,
    imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_masterlist_feed (period_id, source, id),
    FOREIGN KEY (period_id) REFERENCES masterlist_periods(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS masterlist_period_editions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    period_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    enrollment_feed_id INT UNSIGNED NOT NULL,
    scheduling_feed_id INT UNSIGNED DEFAULT NULL,
    roster MEDIUMTEXT NOT NULL,
    published_by INT NOT NULL,
    published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_masterlist_edition (period_id, version),
    FOREIGN KEY (period_id) REFERENCES masterlist_periods(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
