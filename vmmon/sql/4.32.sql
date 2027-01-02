-- 4.32: alarm settings per poller (minutes without report before the alarm, 0 = no alarm; reminder interval, 0 = none)
ALTER TABLE pollers ADD COLUMN alert_min INT NOT NULL DEFAULT 3;
ALTER TABLE pollers ADD COLUMN repeat_min INT NOT NULL DEFAULT 0;
