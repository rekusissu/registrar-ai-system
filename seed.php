<?php
// Import the consolidated schema only into an empty database.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/shared/config.php';

if (!$conn instanceof mysqli) {
    fwrite(STDERR, "Database connection unavailable.\n");
    exit(1);
}

try {
    $conn->set_charset(DB_CHARSET);
    // Serialize first boot across replicas sharing the same database.
    $lockName = 'registrar-seed:' . sha1(DB_NAME);
    $lock = $conn->query("SELECT GET_LOCK('$lockName', 30)")->fetch_row()[0];
    if ((int) $lock !== 1) {
        throw new RuntimeException('Could not acquire the database setup lock.');
    }
    try {
        $tables = array_column($conn->query('SHOW FULL TABLES')->fetch_all(MYSQLI_NUM), 0);
        if (in_array('users', $tables, true)) {
            echo "Database already seeded. Apply migrations separately.\n";
        } elseif ($tables !== []) {
            throw new RuntimeException('The database is not empty and has no users table. Review it before importing.');
        } else {
            $sql = file_get_contents(__DIR__ . '/registrar_ai.sql');
            if ($sql === false || !$conn->multi_query($sql)) {
                throw new RuntimeException('Could not start the schema import.');
            }
            do {
                $result = $conn->store_result();
                if ($result instanceof mysqli_result) {
                    $result->free();
                }
                if (!$conn->more_results()) {
                    break;
                }
                if (!$conn->next_result()) {
                    throw new RuntimeException('A schema statement failed.');
                }
            } while (true);
            echo "Database schema imported successfully.\n";
        }
    } finally {
        $conn->query("SELECT RELEASE_LOCK('$lockName')");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Database setup failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
