# VM Monitor (vmmon)

**Official website and documentation: <https://vm-monitor.com>**

A powerful, modern and simpler alternative to LibreNMS. VM Monitor is a self-hosted monitoring system written in PHP 8 and MariaDB/MySQL.

Monitor servers, virtualisation hosts, network devices, storage and BMC/IPMI through SNMP, SNMP traps, syslog, the Zabbix agent
(active and passive), NetFlow/IPFIX/sFlow, Wi-Fi controllers, and TCP, URL and certificate checks, also from other sites through remote pollers. Readable alert rules send notifications by e-mail, SMS, Telegram, Signal, ntfy, Web Push, webhook and Helpdesk tickets.

## Screenshots

| | |
|---|---|
| ![Dashboard](screenshots/dash-normal.jpg) | ![Compact dashboard](screenshots/dash-compact.jpg) |
| ![Servers](screenshots/servers.jpg) | ![Server details](screenshots/server-top.jpg) |
| ![Network devices](screenshots/network.jpg) | ![Services](screenshots/services.jpg) |
| ![Alerts](screenshots/alerts.jpg) | ![History](screenshots/history.jpg) |
| ![Network map](screenshots/map.jpg) | ![Virtualization](screenshots/virtualization.jpg) |

More screenshots and the full documentation: <https://vm-monitor.com>

## Quick install (Debian 11/12/13, Ubuntu 22.04/24.04)

```bash
curl -fsSL https://raw.githubusercontent.com/pellle87/vmmon/main/install-vmmon.sh -o install-vmmon.sh
sudo VMMON_ZIP=https://github.com/pellle87/vmmon/releases/latest/download/vmmon.zip bash install-vmmon.sh
```

The script asks for domain, web server (Apache/Nginx), database and TLS, then installs PHP, MariaDB, the web server,
the `vmmon-worker` service (and optionally `vmmon-zabbix` and `vmmon-recv` for traps/syslog), creates the database
and `config.local.php`, and sets sensible kernel/database tuning. Run `sudo bash install-vmmon.sh --help` for the
unattended mode (`--yes` plus environment variables).

Open the site, create the administrator account and fill in **Settings** (SMTP, intervals, notifications).

## Manual install

Requirements: PHP 8+ with `curl`, `openssl`, `pdo_mysql`, `snmp`, `zip`, `zlib`; MariaDB/MySQL; a web server over HTTPS.

1. Download `vmmon.zip` from the [latest release](https://github.com/pellle87/vmmon/releases/latest) and unpack it into the web root.
2. Create a database and user, then `mysql -u root -p < vmmon/sql/schema.sql`.
3. Copy `config.local.php.example` to `config.local.php` and enter the database details.
4. Install the services `vmmon-worker.service` (and `vmmon-zabbix.service`, `vmmon-recv.service` if you use them) from the `vmmon` folder.

Full documentation (install, dashboard, checks, alert rules, SNMP/MIBs, traps and syslog): <https://vm-monitor.com>.

## Docker

An image is published to GitHub Container Registry on every release: `ghcr.io/pellle87/vmmon:<version>` and `:latest` (amd64 and arm64). If the repository has the secrets `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN`, the same image is also pushed to Docker Hub as `<user>/vmmon:<version>` and `:latest`.

```
curl -O https://raw.githubusercontent.com/pellle87/vmmon/main/docker-compose.yml
curl -O https://raw.githubusercontent.com/pellle87/vmmon/main/.env.example && cp .env.example .env   # set the passwords
docker compose up -d
```

Full `docker-compose.yml` (change the passwords):

```yaml
# VM Monitor with Docker Compose.  Quick start:
#   1. cp .env.example .env   and set the passwords
#   2. docker compose up -d
#   3. open http://<host>:8080 – the first visit creates the admin account
# SNMP traps (UDP 162) and syslog (UDP/TCP 514) are published by the "recv" service.
# Updates: docker compose pull && docker compose up -d   (the in-app updater is switched off in containers)
x-vmmon: &vmmon
  image: ghcr.io/pellle87/vmmon:${VMMON_TAG:-latest}
  restart: unless-stopped
  depends_on:
    db: { condition: service_healthy }
  environment:
    VMMON_DB_HOST: db
    VMMON_DB_NAME: vmmon
    VMMON_DB_USER: vmmon
    VMMON_DB_PASS: ${DB_PASSWORD:?set DB_PASSWORD in .env}
    TZ: ${TZ:-UTC}
  volumes:
    - vmmon-data:/data

services:
  db:
    image: mariadb:11
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: vmmon
      MARIADB_USER: vmmon
      MARIADB_PASSWORD: ${DB_PASSWORD:?set DB_PASSWORD in .env}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?set DB_ROOT_PASSWORD in .env}
    command: ["--character-set-server=utf8mb4", "--collation-server=utf8mb4_unicode_ci", "--innodb-buffer-pool-size=${DB_BUFFER_POOL:-512M}", "--innodb-flush-log-at-trx-commit=2"]
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 12

  web:
    <<: *vmmon
    command: ["web"]
    ports:
      - "${WEB_PORT:-8080}:80"

  worker:
    <<: *vmmon
    command: ["worker"]
    cap_add: [NET_RAW]          # ping / fping

  recv:
    <<: *vmmon
    command: ["recv"]
    ports:
      - "162:162/udp"           # SNMP traps
      - "514:514/udp"           # syslog
      - "514:514/tcp"
    cap_add: [NET_BIND_SERVICE]

  # Optional: Zabbix active agents (start with: docker compose --profile zabbix up -d)
  zabbix:
    <<: *vmmon
    command: ["zabbix"]
    profiles: ["zabbix"]
    ports:
      - "10051:10051"

volumes:
  db-data:
  vmmon-data:
```

The database runs with `innodb_flush_log_at_trx_commit=2` (much less disk writing, at the cost of at most one second of data after a power loss) and a 512 MB InnoDB buffer pool. Set `DB_BUFFER_POOL=4G` in `.env` to give it more memory on a bigger machine.

Or with plain `docker run`:

```
docker network create vmmon
docker run -d --name vmmon-db --network vmmon --restart unless-stopped \
  -e MARIADB_DATABASE=vmmon -e MARIADB_USER=vmmon -e MARIADB_PASSWORD=change-me -e MARIADB_ROOT_PASSWORD=change-me-too \
  -v vmmon-db:/var/lib/mysql mariadb:11 \
  --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci --innodb-buffer-pool-size=512M --innodb-flush-log-at-trx-commit=2
docker run -d --name vmmon-web --network vmmon --restart unless-stopped \
  -e VMMON_DB_HOST=vmmon-db -e VMMON_DB_PASS=change-me -v vmmon-data:/data -p 8080:80 ghcr.io/pellle87/vmmon:latest web
docker run -d --name vmmon-worker --network vmmon --restart unless-stopped --cap-add NET_RAW \
  -e VMMON_DB_HOST=vmmon-db -e VMMON_DB_PASS=change-me -v vmmon-data:/data ghcr.io/pellle87/vmmon:latest worker
docker run -d --name vmmon-recv --network vmmon --restart unless-stopped --cap-add NET_BIND_SERVICE \
  -p 162:162/udp -p 514:514/udp -p 514:514/tcp \
  -e VMMON_DB_HOST=vmmon-db -e VMMON_DB_PASS=change-me -v vmmon-data:/data ghcr.io/pellle87/vmmon:latest recv
```

Open `http://<host>:8080` and create the admin account. The stack has `web`, `worker`, `recv` (SNMP traps on UDP 162, syslog on 514) and MariaDB. Data lives in the `db-data` and `vmmon-data` volumes. Update with `docker compose pull && docker compose up -d`; the in-app updater is switched off inside containers. The database schema is created and migrated on start. The Docker setup is new and has had little real-world testing.

## Watchdog: monitor the monitor

[vmmon-watchdog](https://github.com/pellle87/vmmon-watchdog) is a small separate container that you run on another machine or at another site. It asks VM Monitor's health API (`api/v1.php?r=health`, version 3.92 or newer) at an interval and alarms by e-mail, webhook (Slack, Teams, Discord), ntfy, Telegram or SMS if VM Monitor stops answering or if its database, worker, receiver, Zabbix listener or disk has a problem. It comes with a ready-made `docker-compose.yml`, see its README. It has had little real-world testing so far.

## Poller: check another site

[vmmon-poller](https://github.com/pellle87/vmmon-poller) is a small container that you run at another site (for example another office). It runs ping, TCP and URL checks for the devices you assign to it on the **Pollers** page (version 4.31 or newer) and reports the results to VM Monitor over HTTPS with its own key, so only outgoing HTTPS is needed from the remote site. VM Monitor sends an alarm on every notification channel that is set up if a poller stops reporting (time and reminders are set per poller, 4.32 or newer). Releases are signed, and there is a ready-made `docker-compose.yml`, see its README. SNMP and Zabbix devices are still read by the VM Monitor server. It has had little real-world testing so far.

## Updating

- **In the app:** *Update* page → **Check for update**. The latest release is downloaded and shown for
  confirmation; nothing is replaced until you press install.
- **By hand:** download `Vmmon_<version>.zip` from [Releases](https://github.com/pellle87/vmmon/releases) and upload it on the same page.

After an update, restart the background services once so they load the new code:
`sudo systemctl restart vmmon-worker vmmon-zabbix vmmon-recv`

The server needs outbound HTTPS to `api.github.com` and `github.com` for the in-app check.


## License

VM Monitor is free and open source software, licensed under the [GNU Affero General Public License v3.0](LICENSE) (AGPL-3.0). You may use, study, modify and share it, including commercially, as long as modified versions (also when offered as a hosted service) are released under the same license with their source code. Copyright (c) 2026 Per Källström.

## Issues and contributions

Bug reports and ideas are welcome as GitHub issues – please include the version (shown under the **?** button in the top menu).
