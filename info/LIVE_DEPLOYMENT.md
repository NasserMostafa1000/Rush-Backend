# Rush — Live server

Isolated deploy on the Hostinger/CyberPanel box. Does **not** use other project vhosts.

| Item | Value |
|------|--------|
| Server | `187.124.210.152` |
| App path | `/opt/rush-backend` |
| Service | `systemctl status rush-backend` (port **8010**) |
| Database | PostgreSQL only — DB `rush`, user `rush` |
| APK (local) | `E:\Rush\Rush-live-release.apk` |

## Domains (DNS)

Point these **A** records to `187.124.210.152` (no CNAME needed):

| Host | Purpose |
|------|---------|
| `dashboard.rushapp.ae` | Admin Filament + same Laravel app |
| `api.rushapp.ae` | API / webhooks / Swagger (same backend) |

After DNS propagates, issue HTTPS on the server:

```bash
ssh root@187.124.210.152
DOCROOT=/usr/local/lsws/Example/html
for d in dashboard.rushapp.ae api.rushapp.ae; do
  certbot certonly --webroot -w "$DOCROOT" -d "$d" --non-interactive --agree-tos --register-unsafely-without-email --keep-until-expiring
  conf=/usr/local/lsws/conf/vhosts/$d/vhost.conf
  if ! grep -q vhssl "$conf"; then
    cat >> "$conf" <<EOF

vhssl  {
  keyFile                 /etc/letsencrypt/live/$d/privkey.pem
  certFile                /etc/letsencrypt/live/$d/fullchain.pem
  certChain               1
  sslProtocol             24
  enableECDHE             1
  renegProtection         1
  sslSessionCache         1
  enableSpdy              15
}
EOF
  fi
done
/usr/local/lsws/bin/lswsctrl restart
```

Stripe webhook endpoint (after SSL):

`https://api.rushapp.ae/api/v1/webhooks/stripe`  
(or `https://dashboard.rushapp.ae/api/v1/webhooks/stripe`)

## URLs

- **Admin dashboard:** https://dashboard.rushapp.ae/admin  
- **API base:** https://api.rushapp.ae/api/v1  
- **Swagger:** https://api.rushapp.ae/docs  
- **Temp fallback (sslip):** https://rush.187-124-210-152.sslip.io/admin · `/api/v1`  
- **Direct IP (HTTP):** http://187.124.210.152:8010/admin · http://187.124.210.152:8010/api/v1  

`APP_URL` on server is `https://dashboard.rushapp.ae`.

## Accounts

### Admin (Filament)

- Email: `admin@rush.app`
- Password: `RushAdmin@2026`

### Customer (mobile)

- Phone: `+971501234567`
- Name: Demo Person
- OTP: not required on this server (`RUSH_PHONE_OTP_REQUIRED=false`). If prompted: `123456`

### Store (mobile)

- Phone: `+971509998877`
- Name: Demo Store
- OTP: same as customer (not required / demo `123456`)

## APK

Release build pointed at live API:

```text
--dart-define=API_BASE_URL=https://api.rushapp.ae/api/v1
```

(Until DNS+SSL are live, keep using `http://187.124.210.152:8010/api/v1`.)

File: `E:\Rush\Rush-live-release.apk`

## Ops notes

```bash
ssh root@187.124.210.152
systemctl status rush-backend
journalctl -u rush-backend -f
cd /opt/rush-backend && php artisan migrate --force
```

Rebuild APK after API URL changes:

```bash
cd delivery_app
flutter build apk --release --dart-define=API_BASE_URL=https://api.rushapp.ae/api/v1
```
