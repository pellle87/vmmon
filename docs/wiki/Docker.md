# Docker

An image is published on every release: `ghcr.io/pellle87/vmmon:<version>` and `:latest` (amd64 and arm64).

```bash
curl -O https://raw.githubusercontent.com/pellle87/vmmon/main/docker-compose.yml
curl -O https://raw.githubusercontent.com/pellle87/vmmon/main/.env.example && cp .env.example .env   # set the passwords
docker compose up -d
```

Open `http://<host>:8080` and create the admin account.

## Services

| Service | Role |
| --- | --- |
| `db` | MariaDB 11 |
| `web` | The web interface (port 8080) |
| `worker` | The background polling. Needs `NET_RAW` for ping |
| `recv` | SNMP traps (UDP 162) and syslog (UDP/TCP 514) |
| `zabbix` | Optional listener for Zabbix active agents. Start with `docker compose --profile zabbix up -d` |

Data lives in the `db-data` and `vmmon-data` volumes. The schema is created and migrated when the containers start.

## Tuning

* Put the database volume on SSD. VM Monitor writes measurements all the time.
* `DB_BUFFER_POOL` in `.env` (default 512M). Give the database roughly 25–50 % of the memory you can spare.
* Set `TZ` in `.env`. The default is UTC, which makes times in alerts and logs differ from local time.
* Limit the container log size in `/etc/docker/daemon.json`: `{"log-driver":"json-file","log-opts":{"max-size":"10m","max-file":"3"}}`.
* Keep the retention of logs and syslog under Configuration reasonable. Firewall syslog is usually what makes the database grow.
* Syslog and traps are published by `recv`. Behind Docker NAT the source address can show up as the Docker gateway. Check that the Source column in Syslog shows the real device, or try `network_mode: host` for `recv`.

## Updating and backups

`docker compose pull && docker compose up -d`. The in-app updater is switched off in containers.

Back up both volumes: a `mariadb-dump` of the database and a copy of `vmmon-data`.
