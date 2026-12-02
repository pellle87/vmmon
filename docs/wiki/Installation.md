# Installation

## Requirements

* Debian 11/12/13 or Ubuntu 22.04/24.04 for the install script. Other systems can use the manual install or Docker.
* PHP 8 or newer with `curl`, `openssl`, `pdo_mysql`, `snmp`, `mbstring`, `zip` and `zlib`.
* MariaDB or MySQL, and a web server (Apache or Nginx) over HTTPS.
* `fping` is recommended. It pings many devices in parallel. Without it the worker pings one at a time and logs a note about it.

## Install script

```bash
curl -fsSL https://raw.githubusercontent.com/pellle87/vmmon/main/install-vmmon.sh -o install-vmmon.sh
sudo VMMON_ZIP=https://github.com/pellle87/vmmon/releases/latest/download/vmmon.zip bash install-vmmon.sh
```

The script asks for domain, web server, database and TLS. It installs PHP, the database, the web server and `fping`, creates the database and `config.local.php`, installs the `vmmon-worker` service (and optionally `vmmon-zabbix` and `vmmon-recv` for Zabbix active agents and traps/syslog) and sets sensible kernel and database tuning. `sudo bash install-vmmon.sh --help` describes the unattended mode (`--yes` plus environment variables).

At the end it checks that `fping` works for the web user and tells you if not. Always use the current copy of the script. An old copy may not install everything.

## Manual install

1. Download `vmmon.zip` from the [latest release](https://github.com/pellle87/vmmon/releases/latest) and unpack it into the web root.
2. Create a database and user, then `mysql -u root -p < sql/schema.sql`.
3. Copy `config.local.php.example` to `config.local.php` and enter the database details.
4. Install `vmmon-worker.service` (and `vmmon-zabbix.service`, `vmmon-recv.service` if you use them).

## First start

Open the site and create the administrator account. Then go through **Configuration**: SMTP and other notification channels, the public URL, intervals and log retention.

If VM Monitor is behind a reverse proxy, set **Trusted proxies** under Configuration so that client addresses are read correctly. Put only the proxy addresses there, never the addresses of clients or of other services.
