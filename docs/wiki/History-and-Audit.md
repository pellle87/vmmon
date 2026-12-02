# History and Audit

The History page has these tabs: Alerts, Syslog, Server Logs, Audit, Services, Server checks, All events, FW blocks, Trap and Export.

## Server Logs

The application log. Filter by level, source and free text. Sources include Login, SNMP, TCP and URL checks, Zabbix agent, PBS, Docker, Proxmox, VMware/Hyper-V, Worker, Watchdog, Alerts and notifications, Configuration and **CSP** (reports from the browser, see [Security](Security)). The watchdog's check-ins are logged under Watchdog.

## Audit

Who added, changed, disabled or deleted what, and when. Columns include time, user, IP, action, object, name and details, and can be filtered by action, object and user as well as free text. Failed logins and security-relevant changes are included. Rows are removed according to the log retention under Configuration.

## Syslog

Received syslog lines, with filters for severity, device, text, program and firewall fields (action, direction, protocol, from/to IP and port, interface, rule). **Firewall summary** shows daily totals of pass and block, counted by the receiver. Finished days are summarised once so the page loads quickly; today is counted live. Pass traffic is counted even when "do not store pass" is on.

## FW blocks

Active, expired and removed firewall blocks and rejected proposals, kept as history. The page FW blocks in the top menu manages them.

## Trap

Received SNMP traps.
