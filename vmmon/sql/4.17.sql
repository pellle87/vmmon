-- 4.17: ntfy and Web Push as notification types on alert rules, and the table for push subscriptions (one row per registered browser/phone)
ALTER TABLE alert_rules ADD COLUMN notify_ntfy TINYINT NOT NULL DEFAULT 0;
ALTER TABLE alert_rules ADD COLUMN notify_push TINYINT NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS push_subs(
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    endpoint TEXT NOT NULL,
    endpoint_hash CHAR(40) NOT NULL,
    p256dh VARCHAR(200) NOT NULL,
    auth VARCHAR(100) NOT NULL,
    label VARCHAR(120) NULL,
    created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_ok DATETIME NULL,
    last_err VARCHAR(250) NULL,
    UNIQUE KEY(endpoint_hash)
);
