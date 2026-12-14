CREATE DATABASE IF NOT EXISTS try4
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;
USE try4;

CREATE TABLE IF NOT EXISTS users (
    user_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('staff', 'rider') NOT NULL DEFAULT 'rider',
    rider_id VARCHAR(20) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_rider_id (rider_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS senders (
    sender_id VARCHAR(20) NOT NULL,
    user_id INT UNSIGNED NULL,
    sender_name VARCHAR(120) NOT NULL,
    PRIMARY KEY (sender_id),
    UNIQUE KEY uq_senders_user (user_id),
    CONSTRAINT fk_senders_user FOREIGN KEY (user_id)
        REFERENCES users (user_id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recipients (
    recipient_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    recipient_name VARCHAR(120) NOT NULL,
    city VARCHAR(100) NOT NULL,
    address VARCHAR(255) NULL,
    PRIMARY KEY (recipient_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS shipments (
    tracking_no VARCHAR(24) NOT NULL,
    sender_id VARCHAR(20) NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    rider_id VARCHAR(20) NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tracking_no),
    KEY ix_shipments_sender (sender_id),
    KEY ix_shipments_recipient (recipient_id),
    KEY ix_shipments_rider (rider_id),
    KEY ix_shipments_created_by (created_by),
    CONSTRAINT fk_shipments_sender FOREIGN KEY (sender_id)
        REFERENCES senders (sender_id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shipments_recipient FOREIGN KEY (recipient_id)
        REFERENCES recipients (recipient_id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shipments_rider FOREIGN KEY (rider_id)
        REFERENCES users (rider_id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_shipments_creator FOREIGN KEY (created_by)
        REFERENCES users (user_id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS parcels (
    parcel_id VARCHAR(30) NOT NULL,
    tracking_no VARCHAR(24) NOT NULL,
    weight_kg DECIMAL(8, 3) NOT NULL,
    PRIMARY KEY (parcel_id, tracking_no),
    KEY ix_parcels_tracking (tracking_no),
    CONSTRAINT chk_parcels_positive_weight CHECK (weight_kg > 0),
    CONSTRAINT fk_parcels_shipment FOREIGN KEY (tracking_no)
        REFERENCES shipments (tracking_no) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tracking_events (
    event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tracking_no VARCHAR(24) NOT NULL,
    event_time DATETIME NOT NULL,
    location VARCHAR(160) NOT NULL,
    status ENUM(
        'Accepted',
        'In transit',
        'At branch',
        'Out for delivery',
        'Delivered',
        'Exception'
    ) NOT NULL,
    notes VARCHAR(500) NULL,
    created_by INT UNSIGNED NOT NULL,
    PRIMARY KEY (event_id),
    KEY ix_events_timeline (tracking_no, event_time, event_id),
    KEY ix_events_creator (created_by),
    CONSTRAINT fk_events_shipment FOREIGN KEY (tracking_no)
        REFERENCES shipments (tracking_no) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_events_creator FOREIGN KEY (created_by)
        REFERENCES users (user_id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Local demo credentials; change them outside a local demo.
INSERT IGNORE INTO users (user_id, full_name, email, password_hash, role, rider_id) VALUES
(1, 'ParcelFlow Staff', 'admin@gmail.com', '$2y$10$VtxaVoLtccsOcOOPG28lcOBywqObiUtvPfd1Xo9n.dY0ZFpXthrX2', 'staff', NULL),
(2, 'Ian Teo', 'ian@rider.test', '$2y$10$R3VCLVZY5qwKp48KGFZ/X.CvkSTR9Ua8NUT75ytbRqMZkcsi5JyXe', 'rider', 'D-01'),
(3, 'Kira Paz', 'kira@rider.test', '$2y$10$R3VCLVZY5qwKp48KGFZ/X.CvkSTR9Ua8NUT75ytbRqMZkcsi5JyXe', 'rider', 'D-02'),
(4, 'Oli Cruz', 'oli@rider.test', '$2y$10$R3VCLVZY5qwKp48KGFZ/X.CvkSTR9Ua8NUT75ytbRqMZkcsi5JyXe', 'rider', 'D-03');

INSERT IGNORE INTO senders (sender_id, user_id, sender_name) VALUES
('S-01', NULL, 'Ava Cruz'),
('S-02', NULL, 'Dan Lim'),
('S-03', NULL, 'Joy Tan'),
('S-04', NULL, 'Leo Yu');

INSERT IGNORE INTO recipients (recipient_id, recipient_name, city, address) VALUES
(1, 'Ben Lopez', 'Cagayan de Oro', NULL),
(2, 'Ella Santos', 'Malaybalay', NULL),
(3, 'Cia Mendoza', 'Valencia', NULL),
(4, 'Ned Flores', 'Cagayan de Oro', NULL),
(5, 'May Torres', 'Iligan', NULL),
(6, 'Pia Cruz', 'Malaybalay', NULL);

INSERT IGNORE INTO shipments (tracking_no, sender_id, recipient_id, rider_id, created_by) VALUES
('TRK-101', 'S-01', 1, 'D-01', 1),
('TRK-102', 'S-02', 2, 'D-02', 1),
('TRK-103', 'S-01', 3, 'D-01', 1),
('TRK-104', 'S-03', 4, 'D-02', 1),
('TRK-105', 'S-04', 5, 'D-03', 1),
('TRK-106', 'S-02', 6, 'D-03', 1);

INSERT IGNORE INTO parcels (parcel_id, tracking_no, weight_kg) VALUES
('P-101A', 'TRK-101', 1.200), ('P-101B', 'TRK-101', 0.800),
('P-102A', 'TRK-102', 2.500),
('P-103A', 'TRK-103', 0.600),
('P-104A', 'TRK-104', 3.000), ('P-104B', 'TRK-104', 1.000),
('P-105A', 'TRK-105', 1.100),
('P-106A', 'TRK-106', 0.900);

INSERT IGNORE INTO tracking_events (event_id, tracking_no, event_time, location, status, notes, created_by) VALUES
(1, 'TRK-101', '2026-10-01 09:00:00', 'Hub', 'Accepted', NULL, 1),
(2, 'TRK-101', '2026-10-01 15:00:00', 'Sorting center', 'In transit', NULL, 1),
(3, 'TRK-102', '2026-10-02 10:00:00', 'Hub', 'Accepted', NULL, 1),
(4, 'TRK-102', '2026-10-03 13:00:00', 'Recipient address', 'Delivered', NULL, 1),
(5, 'TRK-103', '2026-10-04 09:00:00', 'Hub', 'Accepted', NULL, 1),
(6, 'TRK-104', '2026-10-06 08:00:00', 'Hub', 'Accepted', NULL, 1),
(7, 'TRK-104', '2026-10-06 18:00:00', 'Branch', 'In transit', NULL, 1),
(8, 'TRK-105', '2026-10-08 11:00:00', 'Hub', 'Accepted', NULL, 1),
(9, 'TRK-106', '2026-10-09 14:00:00', 'Hub', 'Accepted', NULL, 1);
