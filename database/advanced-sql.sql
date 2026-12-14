USE try4;

-- Advanced SQL objects for ParcelFlow.
-- Import this file after database/schema.sql (and any required rider migrations).

CREATE TABLE IF NOT EXISTS shipment_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tracking_no VARCHAR(24) NOT NULL,
    sender_id VARCHAR(20) NULL,
    recipient_id INT UNSIGNED NULL,
    rider_id VARCHAR(20) NULL,
    action VARCHAR(20) NOT NULL,
    action_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY ix_shipment_audit_tracking (tracking_no),
    KEY ix_shipment_audit_time (action_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tracking_event_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NOT NULL,
    tracking_no VARCHAR(24) NOT NULL,
    event_time DATETIME NOT NULL,
    location VARCHAR(160) NOT NULL,
    status VARCHAR(30) NOT NULL,
    notes VARCHAR(500) NULL,
    created_by INT UNSIGNED NOT NULL,
    action_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY ix_tracking_audit_tracking (tracking_no),
    KEY ix_tracking_audit_time (action_time)
) ENGINE=InnoDB;

DROP FUNCTION IF EXISTS fn_shipment_latest_status;
DROP FUNCTION IF EXISTS fn_shipment_total_weight;
DROP PROCEDURE IF EXISTS sp_add_tracking_event;
DROP PROCEDURE IF EXISTS sp_delete_delivered_shipment;

DELIMITER //

CREATE FUNCTION fn_shipment_latest_status(p_tracking_no VARCHAR(24))
RETURNS VARCHAR(30)
DETERMINISTIC
READS SQL DATA
BEGIN
    DECLARE v_status VARCHAR(30);

    SELECT te.status
    INTO v_status
    FROM tracking_events te
    WHERE te.tracking_no = p_tracking_no
    ORDER BY te.event_time DESC, te.event_id DESC
    LIMIT 1;

    RETURN COALESCE(v_status, 'No scan');
END //

CREATE FUNCTION fn_shipment_total_weight(p_tracking_no VARCHAR(24))
RETURNS DECIMAL(12, 3)
DETERMINISTIC
READS SQL DATA
BEGIN
    DECLARE v_total DECIMAL(12, 3);

    SELECT COALESCE(SUM(weight_kg), 0)
    INTO v_total
    FROM parcels
    WHERE tracking_no = p_tracking_no;

    RETURN v_total;
END //

CREATE PROCEDURE sp_add_tracking_event(
    IN p_tracking_no VARCHAR(24),
    IN p_event_time DATETIME,
    IN p_location VARCHAR(160),
    IN p_status VARCHAR(30),
    IN p_notes VARCHAR(500),
    IN p_created_by INT UNSIGNED
)
BEGIN
    DECLARE v_latest_status VARCHAR(30);
    DECLARE v_latest_time DATETIME;

    IF NOT EXISTS (SELECT 1 FROM shipments WHERE tracking_no = p_tracking_no) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Shipment not found.';
    END IF;

    SET v_latest_status = fn_shipment_latest_status(p_tracking_no);
    IF v_latest_status = 'Delivered' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A delivered shipment is final.';
    END IF;

    SELECT te.event_time
    INTO v_latest_time
    FROM tracking_events te
    WHERE te.tracking_no = p_tracking_no
    ORDER BY te.event_time DESC, te.event_id DESC
    LIMIT 1;

    IF v_latest_time IS NOT NULL AND p_event_time < v_latest_time THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tracking events must be chronological.';
    END IF;

    INSERT INTO tracking_events (
        tracking_no, event_time, location, status, notes, created_by
    ) VALUES (
        p_tracking_no, p_event_time, p_location, p_status, NULLIF(p_notes, ''), p_created_by
    );
END //

CREATE PROCEDURE sp_delete_delivered_shipment(
    IN p_tracking_no VARCHAR(24)
)
BEGIN
    IF NOT EXISTS (SELECT 1 FROM shipments WHERE tracking_no = p_tracking_no) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Shipment not found.';
    END IF;

    IF fn_shipment_latest_status(p_tracking_no) <> 'Delivered' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only delivered shipments can be deleted.';
    END IF;

    DELETE FROM shipments WHERE tracking_no = p_tracking_no;
END //

DELIMITER ;

DROP TRIGGER IF EXISTS trg_tracking_events_before_insert;
DROP TRIGGER IF EXISTS trg_tracking_events_before_update;
DROP TRIGGER IF EXISTS trg_tracking_events_after_insert;
DROP TRIGGER IF EXISTS trg_shipments_after_delete;

DELIMITER //

CREATE TRIGGER trg_tracking_events_before_insert
BEFORE INSERT ON tracking_events
FOR EACH ROW
BEGIN
    IF NOT EXISTS (SELECT 1 FROM shipments sh WHERE sh.tracking_no = NEW.tracking_no) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot add a tracking event to a missing shipment.';
    END IF;

    IF fn_shipment_latest_status(NEW.tracking_no) = 'Delivered' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Delivered shipments cannot receive new tracking events.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM tracking_events te
        WHERE te.tracking_no = NEW.tracking_no
          AND (te.event_time > NEW.event_time)
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tracking events must be chronological.';
    END IF;
END //

CREATE TRIGGER trg_tracking_events_before_update
BEFORE UPDATE ON tracking_events
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tracking events are append-only.';
END //

CREATE TRIGGER trg_tracking_events_after_insert
AFTER INSERT ON tracking_events
FOR EACH ROW
BEGIN
    INSERT INTO tracking_event_audit (
        event_id, tracking_no, event_time, location, status, notes, created_by
    ) VALUES (
        NEW.event_id, NEW.tracking_no, NEW.event_time, NEW.location,
        NEW.status, NEW.notes, NEW.created_by
    );
END //

CREATE TRIGGER trg_shipments_after_delete
AFTER DELETE ON shipments
FOR EACH ROW
BEGIN
    INSERT INTO shipment_audit (
        tracking_no, sender_id, recipient_id, rider_id, action
    ) VALUES (
        OLD.tracking_no, OLD.sender_id, OLD.recipient_id, OLD.rider_id, 'DELETED'
    );
END //

DELIMITER ;
