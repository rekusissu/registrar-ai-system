CREATE TABLE IF NOT EXISTS masterlist_sections (
    course VARCHAR(100) NOT NULL,
    year_level TINYINT UNSIGNED NOT NULL,
    section VARCHAR(6) NOT NULL,
    semester VARCHAR(10) NOT NULL,
    school_year VARCHAR(9) NOT NULL,
    major VARCHAR(160) NOT NULL DEFAULT '',
    PRIMARY KEY (course, year_level, section)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
