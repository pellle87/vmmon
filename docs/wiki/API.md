# API

A read-only REST/JSON API at `/api/v1.php?r=<resource>`.

## Tokens

**Configuration → API → Create token.** The token is shown once. Send it as `Authorization: Bearer vmm_…`. Tokens can be disabled and deleted. The list shows when and from which address each was last used.

### Restrict a token to IP addresses

Each token can be limited to certain addresses. Enter single addresses or networks separated by spaces or commas, for example `10.0.0.5 192.168.1.0/24 fd00::/8` (IPv4 and IPv6). An empty field means any address. A request from another address gets HTTP 403 and a log line that shows both the address that was seen and the raw connection address. The list can be changed per token at any time.

The address used is the client address as VM Monitor sees it. Behind a reverse proxy, set **Trusted proxies** correctly. Put only the proxy's own address there. If a client's own address is listed as a trusted proxy, VM Monitor trusts what that client claims in `X-Forwarded-For` and the shown address can be wrong.

## Health endpoint

`api/v1.php?r=health` returns the state of the database, worker, receiver, Zabbix listener and free disk. It is used by the [watchdog](https://github.com/pellle87/vmmon-watchdog).

```json
{"status":"ok","app_version":"4.21","services":{"database":{"ok":true},"worker":{"ok":true,"age":12}}}
```
