-- TCP/URL checks: choose up/down and/or response time. Existing checks get up/down on and response time off.
ALTER TABLE server_checks ADD COLUMN mon_up TINYINT NOT NULL DEFAULT 1, ADD COLUMN mon_ms TINYINT NOT NULL DEFAULT 0;
