CREATE TABLE IF NOT EXISTS student_health_workflow (
    entry_id BIGINT NOT NULL PRIMARY KEY,
    issuing_office ENUM('campus_clinic','external_provider','student_services') NOT NULL,
    outcome ENUM('cleared','restrictions_issued','clearance_pending','notice_received') NULL,
    reference_number VARCHAR(64) NULL,
    verified_date DATE NULL,
    next_action ENUM('await_clinic','verify_notice','notify_student','confirm_accommodation') NULL,
    FOREIGN KEY (entry_id) REFERENCES student_health_log(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
