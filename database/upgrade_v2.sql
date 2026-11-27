-- CISCO Kit Web v2 : migration additive, sans suppression de données.
USE cisco_kits;
ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) NULL AFTER email;
ALTER TABLE users ADD COLUMN theme ENUM('light','dark') NOT NULL DEFAULT 'light' AFTER active;
ALTER TABLE kits ADD COLUMN image_path VARCHAR(255) NULL AFTER description;
CREATE TABLE IF NOT EXISTS notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL,
 message VARCHAR(500) NOT NULL,
 link VARCHAR(255) NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_notifications_user_read (user_id,is_read,created_at),
 CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
