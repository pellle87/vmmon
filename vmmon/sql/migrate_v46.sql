-- v46: Home Assistant API as a check type (source 'ha') and a larger last_data (all entities)
ALTER TABLE server_checks MODIFY source ENUM('zabbix','snmp','tcp','url','pbs','docker','ha') NOT NULL;
ALTER TABLE server_checks MODIFY last_data MEDIUMTEXT NULL;
