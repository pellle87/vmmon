-- v43: Docker as a check type (Docker API / Zabbix agent 2) under Services and checks
ALTER TABLE server_checks MODIFY source ENUM('zabbix','snmp','tcp','url','pbs','docker') NOT NULL;
