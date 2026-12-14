USE try4;

-- Run once after rider-role-migration.sql on an existing database.
ALTER TABLE users
    ADD COLUMN rider_id VARCHAR(20) NULL AFTER role,
    ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1 AFTER rider_id,
    ADD UNIQUE KEY uq_users_rider_id (rider_id);

UPDATE users u
JOIN riders ri ON ri.user_id = u.user_id
SET u.rider_id = ri.rider_id,
    u.active = ri.active
WHERE u.role = 'rider';

ALTER TABLE shipments
    DROP FOREIGN KEY fk_shipments_rider;

ALTER TABLE shipments
    ADD CONSTRAINT fk_shipments_rider FOREIGN KEY (rider_id)
        REFERENCES users (rider_id) ON UPDATE CASCADE ON DELETE SET NULL;

DROP TABLE riders;
