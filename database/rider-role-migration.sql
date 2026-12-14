USE try4;

-- Run once on an existing ParcelFlow database before deploying the rider-role code.
-- Keep old customer accounts as legacy records so existing sender references remain intact.
ALTER TABLE users
    MODIFY role ENUM('staff', 'customer', 'rider', 'legacy') NOT NULL DEFAULT 'rider';

UPDATE users
SET role = 'legacy'
WHERE role = 'customer';

ALTER TABLE riders
    ADD COLUMN user_id INT UNSIGNED NULL AFTER rider_name,
    ADD UNIQUE KEY uq_riders_user (user_id),
    ADD CONSTRAINT fk_riders_user FOREIGN KEY (user_id)
        REFERENCES users (user_id) ON UPDATE CASCADE ON DELETE SET NULL;

INSERT INTO users (full_name, email, password_hash, role) VALUES
    ('Ian Teo', 'ian@rider.test', '$2y$10$R3VCLVZY5qwKp48KGFZ/X.CvkSTR9Ua8NUT75ytbRqMZkcsi5JyXe', 'rider'),
    ('Kira Paz', 'kira@rider.test', '$2y$10$R3VCLVZY5qwKp48KGFZ/X.CvkSTR9Ua8NUT75ytbRqMZkcsi5JyXe', 'rider'),
    ('Oli Cruz', 'oli@rider.test', '$2y$10$R3VCLVZY5qwKp48KGFZ/X.CvkSTR9Ua8NUT75ytbRqMZkcsi5JyXe', 'rider')
ON DUPLICATE KEY UPDATE user_id = LAST_INSERT_ID(user_id);

UPDATE riders ri
JOIN users u ON u.email = 'ian@rider.test'
SET ri.user_id = u.user_id
WHERE ri.rider_id = 'D-01' AND ri.user_id IS NULL;

UPDATE riders ri
JOIN users u ON u.email = 'kira@rider.test'
SET ri.user_id = u.user_id
WHERE ri.rider_id = 'D-02' AND ri.user_id IS NULL;

UPDATE riders ri
JOIN users u ON u.email = 'oli@rider.test'
SET ri.user_id = u.user_id
WHERE ri.rider_id = 'D-03' AND ri.user_id IS NULL;
