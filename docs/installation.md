# Installation

How to get Ernest running on a Linux machine with Docker: prerequisites, secrets, the three ways to serve it, the first
account and the first connector. Day-to-day running is in [operations.md](operations.md), problems in
[troubleshooting.md](troubleshooting.md).

> [!WARNING]
> Ernest is a young project. Until version 1.0, an update may change the database schema or stored formats without
> migrating old data: conversations, files or settings may be lost. Back up before updating
> ([operations.md](operations.md#backups)).

## Prerequisites

| What | Why | Where it is set |
|---|---|---|
| Docker Engine with Docker Compose ≥ 2.24 | Everything runs in containers; `env_file` with `path`/`required` needs Compose 2.24 | `compose.yaml` |
| gVisor (`runsc`) registered as a Docker runtime | The `sandbox` service, where the model's commands run, uses `runtime: runsc` | `compose.yaml`, service `sandbox` |
| An OpenRouter API key (optional) | OpenRouter connectors (online, paid) and the voice connectors. Without it, only Ollama connectors work | `OPENROUTER_API_KEY` in `.env.local` |
| An AMD GPU with ROCm (`/dev/kfd`, `/dev/dri`) (optional) | Local models in the `ollama` container. Nothing else depends on it | `compose.yaml`, service `ollama`, profile `ollama` |

At least one of the two model sources (an OpenRouter key or Ollama on an AMD GPU) is needed to chat. The two are
independent: a source that is down only makes its own connectors unavailable (see [connectors.md](connectors.md)).

### gVisor

The sandbox runs commands chosen by the model on files coming from outside (PDFs, archives). gVisor gives it a
user-space kernel: its system calls never reach the host's.

> [!WARNING]
> Without gVisor, `docker compose up` fails on the `sandbox` service, and the `worker` does not start either (it waits
> for the sandbox to be healthy): the whole chat is down.

On Debian or Ubuntu, from gVisor's APT repository (check https://gvisor.dev/docs/user_guide/install/ for the current
instructions):

```bash
curl -fsSL https://gvisor.dev/archive.key | sudo gpg --dearmor -o /usr/share/keyrings/gvisor-archive-keyring.gpg
echo "deb [arch=$(dpkg --print-architecture) signed-by=/usr/share/keyrings/gvisor-archive-keyring.gpg] https://storage.googleapis.com/gvisor/releases release main" | sudo tee /etc/apt/sources.list.d/gvisor.list
sudo apt-get update && sudo apt-get install -y runsc
sudo runsc install && sudo systemctl reload docker
```

`runsc install` registers the runtime in `/etc/docker/daemon.json`. Check it: the kernel printed by
`docker run --rm --runtime=runsc alpine uname -a` is gVisor's, not the host's.

Setting `runtime: runc` on the sandbox would run it without gVisor: it removes the barrier between the model's commands
and the host kernel. Never commit such an override.

### AMD GPU (optional)

ROCm goes through two devices (`/dev/kfd`, `/dev/dri`), not a toolkit as with NVIDIA. The Ollama image does not know
the host's `render` group, so the container is given the numeric IDs of the host's `video` and `render` groups
(`VIDEO_GID`, `RENDER_GID`, defaults `44` and `105`). Read yours with `getent group video render` and export them
(see [Shell-environment overrides](#shell-environment-overrides)).

## Secrets

Each secret is one file of `secrets/` (ignored by git, never in an image), given by Compose to the services that use it
only, at `/run/secrets/<name>`. Symfony reads them through the `*_FILE` variables of `.env`
(`%env(trim:file:…)%`). `bin/secrets` creates the missing ones (32 random bytes in hexadecimal) and never overwrites a
file: run it again at will.

```bash
bin/secrets
```

| File | Given to | Role |
|---|---|---|
| `app_secret` | `php`, `worker` | Symfony's `framework.secret` |
| `mercure_jwt_secret` | `php`, `worker` | Signs the Mercure hub's JWTs (also read by Caddy, `{file.*}` in `frankenphp/Caddyfile`) |
| `harness_database_password` | `php`, `worker`, `postgres` | Password of `harness`, the PostgreSQL role the application connects as |
| `postgres_password` | `postgres` | Password of `app`, the PostgreSQL superuser (`psql`, `pg_dump`, healthcheck) |
| `valkey_password` | `php`, `worker`, `valkey` | Valkey's password (Valkey refuses to start without it) |
| `sandbox_token` | `php`, `worker`, `sandbox` | Bearer token the sandbox asks of every caller except `/health`; no jail mounts `/run` |

> [!WARNING]
> PostgreSQL reads its two passwords only when the `postgres_data` volume is created (`postgres/initdb/`). To change
> one later, see [operations.md](operations.md#the-application-database-role). Compose mounts each secret file on its
> own: after changing one, recreate the services that use it (`docker compose up -d --force-recreate <services>`, with
> no running turn).

## `.env.local`

`.env` is committed and holds defaults only. What is typed by hand goes in `.env.local` (ignored by git), read by `php`
and `worker` only, as an `env_file`:

| Variable | Needed | Role |
|---|---|---|
| `OPENROUTER_API_KEY` | for OpenRouter and voice connectors | One key for every OpenRouter connector |
| `SERVER_NAME` | to serve HTTPS directly | The site's domain name ([Standalone](#standalone-https-by-frankenphp)) |
| `WIKIMEDIA_USER_AGENT` | recommended before going public | `User-Agent` sent to Wikipedia and Wikidata, with a contact of your own (format in `.env`); Wikimedia limits clients without one sooner |
| `CADDY_GLOBAL_OPTIONS` | no | Extra Caddy global options, e.g. `email admin@example.org` for Let's Encrypt's notices |

> [!WARNING]
> `.env.local` is read when a container is created: a change needs `docker compose up -d`, not `restart`. `up -d`
> recreates the worker, so do it with no running turn ([operations.md](operations.md#is-a-turn-running)).

Other variables of `.env` rarely need changing: `MERCURE_URL`, `MERCURE_PUBLIC_URL` (relative on purpose: works on
`localhost` and `127.0.0.1` alike), `MERCURE_RESOURCE_ID`, `MERCURE_JWT_ISSUER`, `OLLAMA_URL`, `SANDBOX_URL`,
`VALKEY_ADDRESS`, `WORKSPACE_DIR`, `APP_TIMEZONE`, `DEFAULT_URI`. PostgreSQL's connection parameters are in
`config/packages/doctrine.yaml` (host `postgres`, database `app`, role `harness`); only the password comes from
`secrets/`.

## Shell-environment overrides

These variables fill the `${…}` of the Compose files. Compose reads them from the **shell environment**, never from
`.env.local` (an `env_file` for the containers only). Export them in the shell profile so that every `docker compose`
command sees them: a variable given to one command only (`VAR=… docker compose up -d`) is lost at the next one, which
recreates the service with the defaults.

| Variable | Default | Role |
|---|---|---|
| `COMPOSE_PROFILES` | — | `ollama` to start the Ollama service |
| `VIDEO_GID`, `RENDER_GID` | `44`, `105` | Host group IDs given to `ollama` |
| `PHP_MEM_LIMIT` | `2g` | Memory cap of `php` (FrankenPHP, and every `docker compose exec php` command) |
| `WORKER_MEM_LIMIT` | `1g` | Memory cap of **each** worker (see [Worker memory](#worker-memory)) |
| `POSTGRES_MEM_LIMIT` | `512m` | Memory cap of `postgres` |
| `VALKEY_MEM_LIMIT` | `256m` | Memory cap of `valkey` (above its `maxmemory 192mb`) |
| `OLLAMA_MEM_LIMIT` | `12g` | Memory cap of `ollama` (model weights are memory-mapped on top of VRAM); holds only with `LLAMA_ARG_NO_HOST` (debt M3) |
| `WORKER_REPLICAS` | `1` | Number of workers, 4 at most (see [architecture/scalability.md](architecture/scalability.md)) |
| `UID`, `GID` | `1000` | Build arguments: the images' user, so files written in `var/` and `workspace/` belong to the host user |
| `PROXY_NETWORK` | `proxy` | The reverse proxy's Docker network ([Behind a proxy](#behind-another-https-proxy)) |
| `TRUSTED_PROXIES` | none, required behind a proxy | The proxy's address or its network's subnet, the only source of `X-Forwarded-*` Symfony believes ([Behind a proxy](#behind-another-https-proxy)) |

```bash
# In ~/.profile, ~/.zshrc…
export COMPOSE_PROFILES=ollama VIDEO_GID=… RENDER_GID=…
```

Check what Compose will use with `docker compose config`. The `sandbox` has fixed limits (2560 MB, 2 CPUs, 3072 PIDs),
sized for four workers. Memory caps have no swap (`memswap_limit` = `mem_limit`): a runaway container is killed alone.

### Worker memory

Three limits, which must stay in this order:

| Limit | Value | Where | Effect |
|---|---|---|---|
| `--memory-limit` | 768M | worker command, `compose.yaml` | The worker stops cleanly **between two messages**; `restart: unless-stopped` brings it back |
| `memory_limit` (PHP) | 896M | worker command (`-d`) | Headroom for the turn that crosses 768M: it finishes |
| `mem_limit` (container) | `WORKER_MEM_LIMIT`, 1g | `compose.yaml` | Never reached by PHP: no OOM kill in the middle of a turn |

Lowering `WORKER_MEM_LIMIT` below about 1g gets the worker killed mid-turn. Raising it means raising the two PHP values
in the worker's command too, keeping the order.

## Three ways to serve Ernest

One `frankenphp/Caddyfile` serves all three; `SERVER_NAME` and the Compose files named choose the mode. In every mode,
`http://php:8080` answers on the Docker networks: the worker publishes to the Mercure hub through it and the healthcheck
reads `/health` there.

| Mode | Compose files | `SERVER_NAME` | Image | Reached at |
|---|---|---|---|---|
| Development | `compose.yaml` + `compose.override.yaml` (read without being named) | empty | `harness-php` (target `dev`: code mounted from the host, `APP_ENV=dev`) | `http://localhost:8080`, this machine only |
| Standalone | `-f compose.yaml -f compose.standalone.yaml` | the domain name | `harness-php-prod` (target `prod`) | `https://<domain>`, HTTP/1.1, HTTP/2, HTTP/3 |
| Behind a proxy | `-f compose.yaml -f compose.proxy.yaml` | empty | `harness-php-prod` | through the proxy |

> [!IMPORTANT]
> A production command always names its Compose files. Without `-f`, Compose adds `compose.override.yaml` and runs the
> development setup. Exporting `COMPOSE_FILE=compose.yaml:compose.standalone.yaml` in the shell avoids repeating them.

The `prod` image carries the code, its dependencies without the dev ones, the compiled assets (`asset-map:compile`) and
the compiled Symfony container (`APP_BUILD_DIR=/app/build`), with PHP's production settings and OPcache sized for the
code (256 MB, 16 MB of interned strings, 20,000 files, timestamps never checked). The cache written at run
time (`APP_CACHE_DIR=/tmp/symfony-cache`) lives in each container's `/tmp`: a new image never reads the previous one's.
`var/` (sessions, synthesized speech, eval results, dev logs) and `workspace/` (the accounts' files) stay mounted from
the host in every mode. In production, Symfony sends HSTS and redirects plain HTTP pages to HTTPS, except `/health`
(see [security.md](security.md)).

### Development

```bash
bin/secrets
# .env.local: OPENROUTER_API_KEY=… (optional)
docker compose up -d        # ends with "dependency failed to start": expected on a fresh clone, see below
docker compose exec php composer install
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
docker compose up -d        # creates the worker, now that php is healthy
```

| Step | Why |
|---|---|
| First `up -d` fails | The worker waits for `php` to be healthy; `php`'s healthcheck calls `/health`, which needs `vendor/`, not committed. On a fresh clone `php` stays unhealthy and the worker is not created |
| `composer install` | Installs `vendor/` and runs `importmap:install` (JavaScript packages in `assets/vendor/`) |
| Migrations before the worker | On start, the worker looks for orphan turns in the `turn` table, which the migrations create |
| Second `up -d`, not `restart` | `restart` ignores `depends_on` and does not create a missing container |

`php` reloads its workers when `src/`, `config/`, `translations/` or `templates/` change (the `watch` lines of
`FRANKENPHP_WORKER_CONFIG` in `compose.override.yaml`); the Messenger worker does not (see
[operations.md](operations.md#after-a-code-change)). Ports are published on `127.0.0.1` only: error pages show code.

### Standalone (HTTPS by FrankenPHP)

The domain must point at the machine, and ports 80 and 443 (TCP **and** UDP) must be reachable from the Internet for
Let's Encrypt's challenges. Caddy obtains and renews the certificate itself, kept in the `caddy_data` volume; port 80
redirects to HTTPS, 443/udp carries HTTP/3.

```bash
bin/secrets   # this machine's own secrets, never another's
# .env.local: SERVER_NAME=ernest.example.org, OPENROUTER_API_KEY, WIKIMEDIA_USER_AGENT
docker compose -f compose.yaml -f compose.standalone.yaml up -d --build
docker compose -f compose.yaml -f compose.standalone.yaml exec php bin/console doctrine:migrations:migrate -n
```

The worker restarts in a loop until the migrations have run (it fails on the missing `turn` table); run them right
after the first `up`. For a first try without hitting Let's Encrypt's rate limits, set
`CADDY_GLOBAL_OPTIONS=acme_ca https://acme-staging-v02.api.letsencrypt.org/directory` in `.env.local`.

Check HTTP/2 and Early Hints (`HTTP/2 103` then `HTTP/2 200`); in the browser's network panel, the protocol is `h3`
from the second load:

```bash
curl -s -o /dev/null -D - --http2 -H 'Sec-Fetch-Dest: document' https://ernest.example.org/login
```

After editing the `Caddyfile`, check it with `frankenphp validate` (`adapt` does not see Mercure hub errors):

```bash
docker compose -f compose.yaml -f compose.standalone.yaml exec php frankenphp validate --config /etc/frankenphp/Caddyfile
```

### Behind another HTTPS proxy

The proxy (Traefik, Caddy, nginx…) ends TLS, speaks HTTP/2 and HTTP/3 to browsers, and sends plain HTTP to
`http://php:8080` over its own Docker network, joined by `php` (`PROXY_NETWORK`, an external network). `SERVER_NAME`
stays empty. The file has commented Traefik labels to adapt. The proxy must pass Early Hints (103) on.

Symfony reads the client's address and scheme from `X-Forwarded-For`, `-Port` and `-Proto` (never `-Host`), sent by the
proxy only: `TRUSTED_PROXIES` (from the shell, required) is the proxy's address, or the subnet of its network. The
address read this way is also what the login throttling counts, so:

- trust as little as possible. The subnet trusts every container of that network: keep only the proxy and Ernest on
  it, or give the proxy a fixed address there and trust that one;
- the proxy must **replace** a client's `X-Forwarded-For`, never add to it. Traefik does so by default (an entry point
  without `forwardedHeaders.insecure`, and without `forwardedHeaders.trustedIPs` unless another proxy stands in front
  of it); so does Caddy. With nginx: `proxy_set_header X-Forwarded-For $remote_addr;`, not
  `$proxy_add_x_forwarded_for`.

```bash
export PROXY_NETWORK=<the proxy's network>
# the subnet of that network, here; or the proxy's fixed address on it
export TRUSTED_PROXIES=$(docker network inspect "$PROXY_NETWORK" -f '{{(index .IPAM.Config 0).Subnet}}')
docker compose -f compose.yaml -f compose.proxy.yaml up -d --build
docker compose -f compose.yaml -f compose.proxy.yaml exec php bin/console doctrine:migrations:migrate -n
```

## Ollama (optional)

The `ollama` service needs `/dev/kfd` and `/dev/dri`, so it starts only with the Compose profile `ollama`. Without it,
`docker compose up -d` works on any machine; Ollama connectors are then unavailable and cannot be added, OpenRouter
keeps working. On a machine with an AMD GPU:

```bash
# In the shell profile, like the other overrides
export COMPOSE_PROFILES=ollama
docker compose up -d ollama
```

Models are not pulled by hand: adding an Ollama connector in the admin (section Connectors) makes the worker download
its model into the `ollama_models` volume, after checking that it fits in the GPU's free memory. Ollama publishes no
port (its API has no authentication); `compose.override.yaml` has a commented example for a debugging session.

## First account and first connector

```bash
docker compose exec php bin/console app:user:create admin@example.org --admin --locale=en --timezone=Europe/Paris
```

The password is asked without echo, 12 characters at least. Without `--admin`, an ordinary account; `--locale` is `en`
or `fr` (default `en`); `--timezone` is an IANA zone (default `UTC`). Later accounts are created in the admin, section
Users (`/admin/users`), possibly without a password: the admin then hands over a reset link
(see [users.md](users.md)).

Then, logged in as the admin (menu "Administration"):

1. **Connectors** (`/admin/connectors`): "Add a connector", OpenRouter or Ollama. An OpenRouter connector's model and
   provider are chosen on the **OpenRouter** page (`/admin/openrouter`): open a model, "Choose" a provider. "Make
   default" picks the connector of new conversations and of the console. See [connectors.md](connectors.md).
2. **Users**, the account's page, "Allowed models": online (paid) models are **denied by default** to every account,
   admins included; local models are allowed. Without a grant, an account only sees local models.
3. Check from the console: `docker compose exec php bin/console agent:ping` (the default connector, `-c <number>` for
   another).

The voice connectors (speech and transcription) are created by themselves and set in the section Voice
(see [voice.md](voice.md)). Token quotas for paid models are in the section Token quotas (see [users.md](users.md)).

## Next

| To | Read |
|---|---|
| Run it day to day: backups, upgrades, logs | [operations.md](operations.md) |
| Fix a problem | [troubleshooting.md](troubleshooting.md) |
| Understand the containers | [architecture/overview.md](architecture/overview.md) |
