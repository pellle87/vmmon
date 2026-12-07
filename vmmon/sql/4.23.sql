-- 4.23: alert rules can create tickets in the helpdesk (notification channel Helpdesk)
ALTER TABLE alert_rules ADD COLUMN notify_hd TINYINT NOT NULL DEFAULT 0;
