# VM Monitor wiki

VM Monitor (vmmon) is a self-hosted monitoring system written in PHP 8 and MariaDB/MySQL. It watches servers, virtualisation hosts, network devices, storage and BMC/IPMI through SNMP, SNMP traps, syslog, the Zabbix agent and TCP, URL and certificate checks, and sends alerts by e-mail, SMS, Telegram, Signal, webhook, ntfy and Web Push.

Website and full documentation: <https://vm-monitor.com> · Source and releases: <https://github.com/pellle87/vmmon>

## Pages

| Page | What is in it |
| --- | --- |
| [Installation](Installation) | The install script, the manual install, requirements |
| [Docker](Docker) | Compose stack, volumes, tuning, updating |
| [Updating](Updating) | The in-app updater, backups, the background services |
| [Notifications](Notifications) | Channels, enabling and disabling each one, testing |
| [Alert rules](Alert-rules) | How rules, groups and targets work |
| [History and Audit](History-and-Audit) | The History tabs, Audit log, FW blocks, Syslog |
| [API](API) | Read-only REST API, tokens, IP restriction, health endpoint |
| [Security](Security) | 2FA and passkeys, enforced 2FA, sessions, CSP, trusted proxies, backups |
| [Mobile and themes](Mobile-and-themes) | Install as an app, push notifications, themes |
| [Troubleshooting](Troubleshooting) | Common problems and where to look |
| [Watchdog](https://github.com/pellle87/vmmon-watchdog/wiki) | The separate container that watches VM Monitor itself |

The version is shown under the **?** button in the top menu. Please include it in bug reports.
