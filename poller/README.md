# VM Monitor poller

A small container for a second location (for example another office). It runs **ping, TCP and URL checks** for the devices
assigned to it on the VM Monitor server and reports the results over HTTPS with its own key. Only outgoing HTTPS is needed
from the poller to VM Monitor; nothing has to be opened towards the remote network.

1. In VM Monitor open **Pollers** (menu behind the VM Monitor icon), add a poller and copy the key (shown once).
2. Assign the devices at that location to the poller in the list below.
3. Start the container at the remote location (see `docker-compose.yml`, `VMMON_URL` and `POLLER_KEY`).

Notes
- Devices assigned to a poller are not checked by the VM Monitor server for ping, TCP and URL. SNMP, Zabbix and other sources are still read by the server, so those devices must be reachable from it (for example over VPN).
- A device is reported down after the same number of missed pings as on the server (setting "missed pings in a row").
- If the poller stops reporting for 3 minutes VM Monitor writes an error to the log and sends the normal notifications (e-mail, Telegram, webhook, Signal); a message is sent again when it is back.
- Results are kept for up to 5000 checks if VM Monitor cannot be reached and are sent when it is back.
- The container needs `NET_RAW` for ping. `POLLER_VERIFY_TLS=0` accepts a self-signed certificate.
- Health check: `php /app/poller.php --health`.
