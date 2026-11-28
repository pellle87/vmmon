#!/bin/bash
# Roles: web | worker | recv | zabbix. Persistent data lives in the /data volume.
set -e
ROLE="${1:-web}"; APP=/var/www/vmmon; DATA=/data
: "${VMMON_DB_HOST:=db}" "${VMMON_DB_PORT:=3306}" "${VMMON_DB_NAME:=vmmon}" "${VMMON_DB_USER:=vmmon}"
export VMMON_DB_HOST VMMON_DB_PORT VMMON_DB_NAME VMMON_DB_USER VMMON_DB_PASS
echo "$ROLE" > /tmp/vmmon-role
log(){ echo "vmmon-container[$ROLE]: $*" >&2; }
[ -n "${VMMON_DB_PASS:-}" ] || { log "VMMON_DB_PASS is not set"; exit 1; }
MY=(mariadb --skip-ssl -h"$VMMON_DB_HOST" -P"$VMMON_DB_PORT" -u"$VMMON_DB_USER" -p"$VMMON_DB_PASS" "$VMMON_DB_NAME")

# ---- persistent state: encryption key and downloaded icons
mkdir -p "$DATA/icons" "$DATA/chkicons-lib"
if [ -z "${VMMON_SECRET_KEY:-}" ]; then
  [ -s "$DATA/secret_key" ] || { head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$DATA/secret_key"; chmod 600 "$DATA/secret_key"; }
  export VMMON_SECRET_KEY="$(cat "$DATA/secret_key")"
fi
link_dir(){ # $1 = path inside the app, $2 = path in /data
  if [ ! -L "$1" ]; then mkdir -p "$(dirname "$1")"; [ -d "$1" ] && cp -an "$1/." "$2/" 2>/dev/null || true; rm -rf "$1"; ln -s "$2" "$1"; fi; }
link_dir "$APP/assets/icons" "$DATA/icons"; link_dir "$APP/assets/chkicons/lib" "$DATA/chkicons-lib"
chown -R www-data:www-data "$DATA"

# ---- wait for the database
for i in $(seq 1 120); do "${MY[@]}" -e 'SELECT 1' >/dev/null 2>&1 && break; [ "$i" = 120 ] && { log "the database does not answer"; exit 1; }; sleep 1; done

CUR=$(grep -o "VMMON_VERSION','[0-9.]*" "$APP/config.php" | grep -o '[0-9.]*$')
gt(){ [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -1)" = "$1" ]; }
setv(){ "${MY[@]}" -e "INSERT INTO settings(k,v) VALUES('dk_dbver','$1') ON DUPLICATE KEY UPDATE v=VALUES(v)"; }
if [ "$ROLE" = web ]; then
  if [ -z "$("${MY[@]}" -N -e "SHOW TABLES LIKE 'users'")" ]; then
    log "empty database – importing the schema ($CUR)"; tail -n +3 "$APP/sql/schema.sql" | "${MY[@]}"; setv "$CUR"
  else
    REC=$("${MY[@]}" -N -e "SELECT v FROM settings WHERE k='dk_dbver'" 2>/dev/null || true)
    if [ -z "$REC" ]; then
      log "WARNING: existing database without a recorded schema version – assuming it is already at $CUR. If it comes from an older version run the matching sql/*.sql files manually."; setv "$CUR"
    else
      for f in $(ls "$APP"/sql/[0-9]*.sql 2>/dev/null | sort -V); do v=$(basename "$f" .sql)
        if gt "$v" "$REC" && ! gt "$v" "$CUR"; then log "migration sql/$v.sql"; "${MY[@]}" --force < "$f" || log "WARNING: sql/$v.sql reported errors (repeated statements are expected)"; fi
      done; setv "$CUR"
    fi
  fi
else
  for i in $(seq 1 180); do [ "$("${MY[@]}" -N -e "SELECT v FROM settings WHERE k='dk_dbver'" 2>/dev/null || true)" = "$CUR" ] && break; sleep 1; done
fi

case "$ROLE" in
  web)
    php-fpm -F & FPM=$!; nginx -g 'daemon off;' & NGX=$!
    trap 'kill $FPM $NGX 2>/dev/null' TERM INT
    wait -n; kill $FPM $NGX 2>/dev/null; exit 1 ;;
  worker) cd "$APP"; exec runuser -u www-data -- php "$APP/worker.php" ;;
  recv)   cd "$APP"; exec runuser -u www-data -- php "$APP/recv.php" ;;
  zabbix) cd "$APP"; exec runuser -u www-data -- php "$APP/zbx-active.php" ;;
  *) log "unknown role '$ROLE' (web | worker | recv | zabbix)"; exit 2 ;;
esac
