ALTER TABLE rfid_cards ADD COLUMN IF NOT EXISTS assist_owner_id INT DEFAULT NULL AFTER student_id;

DROP TRIGGER IF EXISTS rfid_cards_clear_assist;
CREATE TRIGGER rfid_cards_clear_assist BEFORE UPDATE ON rfid_cards
FOR EACH ROW SET NEW.assist_owner_id = IF(
    NEW.status <> 'active' OR NOT (NEW.student_id <=> OLD.student_id)
    OR NOT (NEW.assigned_at <=> OLD.assigned_at) OR NEW.card_uid <> OLD.card_uid
    OR (OLD.expiry_date IS NOT NULL AND OLD.expiry_date < CURDATE()),
    NULL, NEW.assist_owner_id
);
