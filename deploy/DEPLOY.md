# Wyrm-ng — VPS deploy runbook (HTTP test on 143.95.190.255)

> **Insecure test deploy.** The backend is served over plain **HTTP** and the
> ESP32 tunnel uses a self-signed certificate the firmware does not verify. The
> device's enrollment key and all proxy traffic cross the public internet in the
> clear. Fine for a functional test; **do not leave it running as real
> production.** For production, put a domain + TLS (Let's Encrypt) in front and
> build the production firmware (`esp32s3-prod`).

Claude prepared everything below. **You** run the steps that need the VPS
password — Claude does not log into the server.

## 0. What Claude already did
- `deploy/.env` — production secrets generated (DB/Redis passwords, `APP_KEY`),
  `APP_URL`/panel host set to the VPS IP, and the **same enrollment key as the
  firmware**. Keep this file private.
- `deploy/deploy.sh` — installs Docker, makes the gateway's self-signed tunnel
  cert, builds and starts everything.
- Bundle `wyrm-ng-deploy.tgz` (in the project root) — `backend/`, `gateway/`,
  `deploy/` only, without `node_modules`, `vendor`, `.pio`, or the local SQLite.

## 1. Upload the bundle (run in your terminal; type the root password when asked)
```sh
cd /c/Users/Vinicius/Documents/espproxy
scp -P 22022 wyrm-ng-deploy.tgz root@143.95.190.255:/root/
```

## 2. SSH in and deploy
```sh
ssh -p 22022 root@143.95.190.255
# then, on the VPS:
mkdir -p ~/wyrm-ng && tar xzf ~/wyrm-ng-deploy.tgz -C ~/wyrm-ng
cd ~/wyrm-ng
bash deploy/deploy.sh
```
The first run compiles the Docker images (a few minutes). It ends by printing
the panel URL and the admin-user command.

## 3. Create your admin login (prints the password once — only in your SSH session)
```sh
docker compose -f deploy/docker-compose.yml --env-file deploy/.env \
  exec backend php artisan rg:create-user admin@example.com
```

## 4. Open the panel
`http://143.95.190.255/admin` — sign in with the user from step 3.

## Ports the VPS must allow (open them in your provider's firewall if it has one)
| Port | Purpose |
|------|---------|
| 80   | admin panel + device API (HTTP) |
| 7443 | ESP32 tunnel (devices connect here) |
| 8090 | request-forwarding API — `POST /v1/fetch` (put behind Cloudflare) |
| 8443 | HTTP/HTTPS (CONNECT) forward proxy |
| 1080 | SOCKS5 proxy |
| 22022| SSH |

`deploy.sh` opens these in `ufw` automatically **only if ufw is already active**
(and always allows 22022 first, so you won't be locked out). Many VPS providers
also have a separate firewall in their control panel — open the same ports there.

## After the test
Rotate the VPS root password (it was shared in chat) and switch to SSH keys.
Tear down with:
```sh
docker compose -f deploy/docker-compose.yml --env-file deploy/.env down
```
