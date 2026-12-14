# Rush on OpenLiteSpeed (LSAPI) — live setup since 2026-12-14

Rush (`dashboard.rushapp.ae`, `api.rushapp.ae`) is served directly by OpenLiteSpeed
through LSAPI (`lsphp83`), not proxied to `php artisan serve`.
Only the two Rush vhosts were changed; other sites on the server are untouched.

## Files on the server
| What | Path |
|---|---|
| Rush vhosts | `/usr/local/lsws/conf/vhosts/{dashboard,api}.rushapp.ae/vhost.conf` |
| Rush-only PHP/OPcache ini | `/etc/rush-php.d/99-rush-opcache.ini` |
| Old artisan-serve workers (fallback, no traffic) | `/etc/systemd/system/rush-backend.service.d/workers.conf` |
| Backups of every step | `/root/rush-backups/litespeed-*`, `/root/rush-backups/opcache-*` |

In `httpd_config.conf` the two Rush `virtualHost` blocks use `restrained 0`
(docRoot `/opt/rush-backend/public` is outside `/home/<vhost>`).

## Vhost essentials
- `docRoot /opt/rush-backend/public`, `indexFiles index.php`
- `extprocessor lsphp_rush`: type `lsapi`, path `/usr/local/lsws/lsphp83/bin/lsphp`,
  `maxConns 12`, `PHP_LSAPI_CHILDREN=12` (4 CPU cores — more children thrash the CPU),
  `PHP_INI_SCAN_DIR=/usr/local/lsws/lsphp83/etc/php.d:/etc/rush-php.d`,
  `extUser/extGroup rushweb`
- `scripthandler: add lsapi:lsphp_rush php`
- Rewrite: pass `Authorization` header, then everything that is not a file/dir → `index.php`
- `websocket /app/ → 127.0.0.1:8095` (Reverb) and the ACME challenge context kept as before

## Rush OPcache (`/etc/rush-php.d/99-rush-opcache.ini`)
```
opcache.max_accelerated_files=65000   ; project has ~17.5k PHP files (default cap was 10k)
opcache.memory_consumption=384
opcache.interned_strings_buffer=32
opcache.validate_timestamps=1
opcache.revalidate_freq=2
realpath_cache_size=4096K
realpath_cache_ttl=600
```

## Permissions
PHP runs as system user `rushweb`. `storage/` and `bootstrap/cache/` are group `rushweb`,
group-writable, setgid, with default ACLs (`setfacl -d -m u:rushweb:rwX`) so files created
later by root (queue worker, artisan) stay writable by the web user.

## Every deploy MUST end with
```
cd /opt/rush-backend
/usr/local/lsws/lsphp83/bin/php artisan migrate --force
/usr/local/lsws/lsphp83/bin/php artisan optimize        # config + routes + events + views
systemctl restart rush-queue
/usr/local/lsws/bin/lswsctrl restart                     # reload PHP workers
```
Routes are cached: a new route is invisible until `artisan optimize` runs.

## Measured (2000 requests, 100 concurrent, `GET /api/v1/auth/me`)
| Setup | req/s | failures |
|---|---|---|
| artisan serve, 1 worker (before) | 27 | 0 |
| LSAPI 12 children + route/event/view cache | 51 | 0 |
| + Rush OPcache sizing (current) | 65 | 0 |

~60 ms PHP per request (full Laravel + Filament boot). Next step for thousands of
concurrent trips: Laravel Octane (boot once) or more CPU cores.

## Roll back to the old proxy setup
```
B=$(ls -dt /root/rush-backups/litespeed-* | tail -1)
cp $B/httpd_config.conf /usr/local/lsws/conf/httpd_config.conf
cp $B/dashboard.rushapp.ae.vhost.conf /usr/local/lsws/conf/vhosts/dashboard.rushapp.ae/vhost.conf
cp $B/api.rushapp.ae.vhost.conf /usr/local/lsws/conf/vhosts/api.rushapp.ae/vhost.conf
/usr/local/lsws/bin/lswsctrl restart
```
(`rush-backend` = artisan serve on :8010 is still running for this.)
