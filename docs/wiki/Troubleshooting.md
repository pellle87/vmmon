# Troubleshooting

| Problem | Where to look |
| --- | --- |
| A page returns HTTP 500 after an update | The web server's error log. Restart the services and report the version |
| Nothing is polled or graphs stand still | The worker: `systemctl status vmmon-worker`, and History → Server Logs, source Worker |
| "fping is not installed" in the log | `sudo apt install fping`, then check `sudo -u www-data fping -C 1 -q -t 500 127.0.0.1`. In an unprivileged container raw sockets may be blocked |
| No syslog or traps arrive | `vmmon-recv` is running and UDP 514/162 is open. Behind Docker NAT the sender may show as the gateway |
| Wrong client address in the API token list or logs | **Trusted proxies** is wrong. It should hold only the reverse proxy's address |
| An API token gets 403 | The token is restricted to IP addresses and the request came from another one. The log line shows both addresses |
| Notifications are not sent | Is the channel switched on? Use the test button. History → Alerts says why a notification was or was not sent |
| An administrator is sent to Profile on every page | Enforced two-step verification is on. Set up TOTP or a passkey |
| The update check fails | The server needs outbound HTTPS to github.com and api.github.com |
| The browser reports CSP problems | History → Server Logs → source CSP. See [Security](Security) |

When asking for help, include the version (the **?** button), what you did and the relevant log lines.
