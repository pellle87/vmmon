-- 4.31: remote pollers (small poller at another site runs ping/TCP/URL checks and reports to this server)
CREATE TABLE IF NOT EXISTS pollers(id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL, token_hash CHAR(64) NOT NULL, enabled TINYINT NOT NULL DEFAULT 1, last_seen DATETIME NULL, last_ip VARCHAR(45) NULL, version VARCHAR(20) NULL, created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY(token_hash)) ENGINE=InnoDB;
ALTER TABLE servers ADD COLUMN poller_id INT NULL DEFAULT NULL;
