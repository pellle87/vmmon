-- v36: new alert types (SNMP/Zabbix/PBS not responding) and hidden sensors
ALTER TABLE alert_rules MODIFY metric ENUM('cpu','mem','disk','check','offline','net_err','net_drop','net_down','net_util','hv_ping','hv_down','hv_cpu','hv_mem','hv_storage','hv_vm_down','hv_vm_cpu','hv_vm_mem','nw_down','nw_temp','nw_hw','nw_ping','check_ms','src_snmp','src_zabbix','src_pbs') NOT NULL;

-- hidden sensors (fan/PSU) and hidden nodes
ALTER TABLE servers ADD COLUMN nw_hidden TEXT NULL;
