-- Apply to the existing Registrar database. Safe to re-run.
-- New accounts use Forgot password to set their first password by email.
START TRANSACTION;

INSERT INTO users (email, password_hash, full_name, role, is_active)
SELECT requested.email, '!reset-required', SUBSTRING_INDEX(requested.email, '@', 1), 'super_admin', 1
FROM (
    SELECT 'cammyshamel@gmail.com' AS email
    UNION ALL SELECT 'benjie.duque32@gmail.com'
    UNION ALL SELECT 'inventojossena@gmail.com'
    UNION ALL SELECT 'garzonjovan07@gmail.com'
) AS requested
WHERE NOT EXISTS (
    SELECT 1 FROM users WHERE LOWER(TRIM(users.email)) = requested.email
);

-- Promote unambiguous existing staff accounts. Retain their passwords and active status.
-- Invalidate earlier sessions so a fresh sign-in is required after promotion.
UPDATE users AS account
JOIN (
    SELECT MIN(id) AS id
    FROM users
    WHERE LOWER(TRIM(email)) IN (
        'cammyshamel@gmail.com', 'benjie.duque32@gmail.com',
        'inventojossena@gmail.com', 'garzonjovan07@gmail.com'
    )
    GROUP BY LOWER(TRIM(email))
    HAVING COUNT(*) = 1
) AS unique_account ON unique_account.id = account.id
SET account.role = 'super_admin',
    account.password_changed_at = UTC_TIMESTAMP() + INTERVAL 8 HOUR
WHERE account.student_id IS NULL AND account.role NOT IN ('student', 'super_admin');

COMMIT;

-- Review any address with multiple rows, a student account, or a disabled account before sign-in.
SELECT email, role, is_active
FROM users
WHERE LOWER(TRIM(email)) IN (
    'cammyshamel@gmail.com', 'benjie.duque32@gmail.com',
    'inventojossena@gmail.com', 'garzonjovan07@gmail.com'
)
ORDER BY email, id;
