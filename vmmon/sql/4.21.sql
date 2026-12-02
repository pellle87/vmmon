-- 4.21: finished days of the Firewall summary are summarised once (totals and the 300 biggest values per list) so the page loads fast
CREATE TABLE IF NOT EXISTS log_fw_dtop(day DATE NOT NULL, server_id INT NOT NULL DEFAULT 0, act VARCHAR(10) NOT NULL, k VARCHAR(6) NOT NULL, v VARCHAR(60) NOT NULL DEFAULT '', cnt BIGINT NOT NULL DEFAULT 0, PRIMARY KEY(day,k,server_id,act,v)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS log_fw_dtop_done(day DATE NOT NULL PRIMARY KEY) ENGINE=InnoDB;
