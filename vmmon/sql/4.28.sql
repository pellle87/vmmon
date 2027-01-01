-- 4.28: Wi-Fi history per SSID (5-minute buckets; ssid '' = all clients on the device)
CREATE TABLE IF NOT EXISTS wifi_hist(server_id INT NOT NULL, ssid VARCHAR(64) NOT NULL DEFAULT '', bk DATETIME NOT NULL, n INT NOT NULL DEFAULT 0, c_sum INT NOT NULL DEFAULT 0, c_max INT NOT NULL DEFAULT 0, PRIMARY KEY(server_id,ssid,bk), KEY(bk)) ENGINE=InnoDB;
