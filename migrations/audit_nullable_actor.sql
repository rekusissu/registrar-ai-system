-- Unauthenticated and automated events do not have a user actor.
ALTER TABLE audit_logs MODIFY COLUMN user_id INT NULL DEFAULT NULL;
