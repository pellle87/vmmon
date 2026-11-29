-- v41: IP addresses per network interface (SNMP)
ALTER TABLE net_if ADD COLUMN ips VARCHAR(255) NULL;
