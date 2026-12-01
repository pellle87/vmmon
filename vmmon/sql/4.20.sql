-- 4.20: API tokens can be limited to certain IP addresses (allowed_ips: addresses or networks such as 10.0.0.0/24, separated by space or comma; empty = any address)
ALTER TABLE api_tokens ADD COLUMN allowed_ips VARCHAR(500) NULL;
