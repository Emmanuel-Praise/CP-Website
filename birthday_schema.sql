-- Birthday Wishes Table
-- Run this SQL to add birthday notification support

CREATE TABLE IF NOT EXISTS birthday_wishes (
    wish_id VARCHAR(36) PRIMARY KEY,
    birthday_user_id VARCHAR(36) NOT NULL,
    sender_user_id VARCHAR(36) NULL,
    sender_name VARCHAR(100) NULL,
    message TEXT,
    is_anonymous TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (birthday_user_id) REFERENCES users(user_id),
    FOREIGN KEY (sender_user_id) REFERENCES users(user_id),
    INDEX idx_birthday_today (birthday_user_id, created_at),
    INDEX idx_sender_today (sender_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
