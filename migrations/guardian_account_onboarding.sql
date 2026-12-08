-- Apply after guardian_portal.sql. NULL keeps existing links and sharing settings intact.
SET @guardian_auth_ddl = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'guardian_portal_links'
             AND COLUMN_NAME = 'authorization_basis'),
    'SELECT 1',
    'ALTER TABLE guardian_portal_links ADD COLUMN authorization_basis ENUM(''minor'',''student'') NULL DEFAULT NULL'
);
PREPARE guardian_auth_stmt FROM @guardian_auth_ddl;
EXECUTE guardian_auth_stmt;
DEALLOCATE PREPARE guardian_auth_stmt;
