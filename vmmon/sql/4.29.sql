-- 4.29: cache for the UniFi client list read through the controller API
CREATE TABLE IF NOT EXISTS wifi_cache(k VARCHAR(30) NOT NULL PRIMARY KEY, v MEDIUMTEXT, ts INT NOT NULL DEFAULT 0) ENGINE=InnoDB;
