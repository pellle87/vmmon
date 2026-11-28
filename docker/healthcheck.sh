#!/bin/bash
# Container healthcheck. web: the login page answers. worker/recv/zabbix: the process has written its heartbeat to the database recently.
ROLE=$(cat /tmp/vmmon-role 2>/dev/null || echo web)
case "$ROLE" in
  web) curl -fsS -o /dev/null --max-time 8 http://127.0.0.1/login.php ;;
  worker|recv|zabbix)
    case "$ROLE" in worker) K=worker_beat;; recv) K=recv_beat;; *) K=zbx_active_beat;; esac
    AGE=$(mariadb --skip-ssl -h"${VMMON_DB_HOST:-db}" -P"${VMMON_DB_PORT:-3306}" -u"${VMMON_DB_USER:-vmmon}" -p"$VMMON_DB_PASS" "${VMMON_DB_NAME:-vmmon}" -N -e "SELECT UNIX_TIMESTAMP()-CAST(v AS UNSIGNED) FROM settings WHERE k='$K'" 2>/dev/null) || exit 1
    # no heartbeat recorded: the role may be switched off in Settings, so only the running container counts
    [ -z "$AGE" ] && exit 0
    [ "$AGE" -lt 180 ] ;;
  *) exit 0 ;;
esac
