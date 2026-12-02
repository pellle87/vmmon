# Updating

## In the app

**Update** page → **Check for update**. The latest release is downloaded and shown. Nothing is replaced until you press install. The list of changes for each version between yours and the new one is shown before you confirm. The server needs outbound HTTPS to `api.github.com` and `github.com`.

Before files are replaced a backup zip of the old files is made. The backup folder is selectable on the Update page. A folder inside the web root is flagged, because it can then be reached over the web. Backup names carry a random suffix for the same reason. Old backups can be deleted from the page.

Database changes (SQL migrations named after major.minor, for example `4.21.sql`) run automatically as part of the update.

## By hand

Download the zip from [Releases](https://github.com/pellle87/vmmon/releases) and upload it on the same page.

## After an update

Restart the background services once so they load the new code:

```bash
sudo systemctl restart vmmon-worker vmmon-zabbix vmmon-recv
```

## Docker

`docker compose pull && docker compose up -d`.
