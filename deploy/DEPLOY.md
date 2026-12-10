# Wyrm-ng — deploy runbook (any Linux server)

Deploys the whole stack with Docker Compose: PostgreSQL + Redis + Laravel
backend + scheduler + Go gateway + nginx. Works on any fresh Ubuntu/Debian VPS
(or any host with Docker). Run every command **on the server**, over SSH.

> **Two flavours.** The default below is an **HTTP test** deploy: the panel is
> served over plain HTTP and the ESP32 tunnel uses a self-signed certificate the
> *dev* firmware does not verify. Good for bringing a server up quickly. For
> **production**, put a domain + TLS in front and build the production firmware
> (`esp32s3-prod`) — see "Going to production" at the end.

## 1. Get the code onto the server

```sh
# install git + openssl if needed:  sudo apt-get update && sudo apt-get install -y git openssl
git clone https://github.com/vnxdtzip/wyrm-ng.git
cd wyrm-ng
```

(Docker itself is installed automatically by `deploy/deploy.sh` in step 3.)

## 2. Create deploy/.env (the secrets — never committed)

```sh
cp deploy/.env.example deploy/.env
nano deploy/.env
```

Fill in, at minimum:

| Variable | What to put |
|---|---|
| `POSTGRES_PASSWORD` | a strong password — `openssl rand -hex 24` |
| `REDIS_PASSWORD` | a strong password — `openssl rand -hex 24` |
| `APP_KEY` | `base64:` + 32 random bytes — `echo "base64:$(openssl rand -base64 32)"` |
| `RG_DEVICE_ENROLL_KEY` | `openssl rand -hex 32` — **must match the firmware's `RG_ENROLL_KEY`** |
| `APP_URL` | how you reach the panel, e.g. `http://SERVER_IP` (add `:PORT` if not 80) |
| `HTTP_PORT` | host port for the panel (use `80`; default in the file is `8080`) |
| `RG_GATEWAY_PUBLIC_HOST` | the server's public IP or proxy domain (devices + clients use it) |
| `SANCTUM_STATEFUL_DOMAINS` | same host you browse the panel from (IP or domain), or login 419s |

> **Reusing existing ESP32 devices?** Set `RG_DEVICE_ENROLL_KEY` to the *same*
> value already flashed into your firmware. A new key means you must reflash the
> devices (and point them at the new server — see step 7).

## 3. Build and start

```sh
bash deploy/deploy.sh
```

It installs Docker if missing, generates the gateway's self-signed tunnel
certificate (into `deploy/gateway-certs/`), builds the images (first run takes a
few minutes) and starts everything. It also opens the ports in `ufw` if `ufw`
is already active. It finishes by printing the panel URL and the admin command.

Check the services are up:

```sh
docker compose -f deploy/docker-compose.yml --env-file deploy/.env ps
```

`postgres`/`redis` should be *healthy*, `backend`/`scheduler`/`gateway`/`nginx`
*running*, and `migrate` *exited (0)* (it runs the migrations once and stops).

## 4. Create your admin login (password shown once, in your SSH session)

```sh
docker compose -f deploy/docker-compose.yml --env-file deploy/.env \
  exec backend php artisan rg:create-user admin@example.com
```

## 5. Open the panel

`http://SERVER_IP/admin` (or your `APP_URL`) — sign in with the user from step 4.

## 6. Open the firewall ports

| Port | Purpose |
|------|---------|
| 80 (or your `HTTP_PORT`) | admin panel + device API |
| 7443 | ESP32 tunnel (devices connect here) |
| 8090 | request-forwarding API — `POST /v1/fetch` (put behind Cloudflare) |
| 8443 | HTTP/HTTPS (CONNECT) forward proxy |
| 1080 | SOCKS5 proxy |
| 22 (or your SSH port) | SSH |

`deploy.sh` adds these to `ufw` when it is active. If your provider has its own
firewall (AWS security group, Oracle/GCP/Hetzner panel, etc.), open the same
ports there too.

## 7. Point your ESP32 devices at the new server

In `firmware/include/local_config.h` set the gateway/API host to the new
server and flash:

```c
#define RG_LOCAL_API_URL      "http://SERVER_IP"        // backend / device API
#define RG_LOCAL_GATEWAY_HOST "SERVER_IP"               // tunnel :7443
#define RG_ENROLL_KEY         "<same as RG_DEVICE_ENROLL_KEY>"
```

The device enrolls itself and appears in the panel under **Devices**.

## Updating the deployment later

```sh
cd wyrm-ng
git pull
docker compose -f deploy/docker-compose.yml --env-file deploy/.env up -d --build
```

Migrations run automatically (the `migrate` service) on each `up`.

## Tear down

```sh
docker compose -f deploy/docker-compose.yml --env-file deploy/.env down
# add -v to also delete the database and Redis volumes (irreversible)
```

## Going to production (don't leave the HTTP test exposed)

- **Domain + TLS**: put a reverse proxy with a real certificate (Let's Encrypt,
  or Cloudflare) in front of the panel/API, and use a valid certificate for the
  gateway tunnel on `RG_GATEWAY_PUBLIC_HOST` instead of the self-signed one in
  `deploy/gateway-certs/`.
- **Production firmware**: build `esp32s3-prod`, which only connects over HTTPS
  and verifies the certificate (the dev build skips verification).
- **DDoS**: the request-forwarding API (`:8090`) is a single HTTP endpoint and
  can sit behind Cloudflare. The proxy ports (`:8443`, `:1080`) and the tunnel
  (`:7443`) are exposed directly on the server.
- Use SSH keys (not passwords) and keep `deploy/.env` private.
