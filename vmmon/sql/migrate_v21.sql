-- Signal as a notification type on alert rules
ALTER TABLE alert_rules ADD COLUMN notify_signal TINYINT NOT NULL DEFAULT 0;
