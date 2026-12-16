# Operations

Running Ernest day to day: commands, restarts, backups, upgrades, logs, health. Installation is in
[installation.md](installation.md), problems in [troubleshooting.md](troubleshooting.md). Commands run from the project's
root on the host; in production, add the Compose files (`-f compose.yaml -f compose.standalone.yaml`, or
`compose.proxy.yaml`) to every `docker compose` command.

## Everyday commands

| Need | Command |
|---|---|
| Start, or apply a change of a Compose file or `.env.local` | `docker compose up -d` (recreates the worker if needed: no running turn) |
| Containers and their health | `docker compose ps` |
| Follow the agent loop | `docker compose logs -f worker` |
| Symfony console | `docker compose exec php bin/console …` |
| Chat from the console | `docker compose exec php bin/console agent:chat --user=<email>` (`-c <number>`: a connector of the section Connectors) |
| One-sentence model check | `docker compose exec php bin/console agent:ping` (`-c <number>`) |
| Mercure hub check | `docker compose exec php bin/console mercure:ping` |
| PostgreSQL shell | `docker compose exec postgres psql -U app app` |
| Failed Messenger messages | Admin section Failures (`/admin/failures`), or `bin/console messenger:failed:show` |

## Is a turn running?

A turn is one row of the `turn` table. Before restarting the worker, clearing the cache or changing dependencies, check
that no turn is queued or running, and that no Ollama model is downloading (see AGENTS.md, Traps):

```bash
docker compose exec -T php bin/console dbal:run-sql "SELECT id, status FROM turn WHERE status IN ('queued', 'running')"
docker compose exec -T php bin/console dbal:run-sql "SELECT COUNT(*) FROM connector WHERE pending_model IS NOT NULL"
```

In the interface, a running turn shows "Ernest is thinking…" above the composer; a download shows a progress bar in
the section Connectors. A download cut by a restart is handed out again by Messenger an hour later.

What a restart in the middle of a turn does: stopping the worker (`stop`, `restart`, `up -d`, a host reboot) waits for
the message in progress, up to `stop_grace_period: 6m` (`pcntl` lets `messenger:consume` end on SIGTERM). `docker
compose stop -t 0 worker` cuts at once and leaves an orphan turn: once its heartbeat is 90 s old, `OrphanTurnReaper` (at
the worker's start, then every 10 s) marks it failed, as does a new message, a stop or a deletion in its conversation.
It is never run again: when Messenger hands its message out an hour later, the claim skips it. See
[architecture/worker.md](architecture/worker.md).

## After a code change

| Container | Reloads code by itself? | Why |
|---|---|---|
| `php` (dev) | yes: `src/**/*.php`, `config/**/*.{yaml,php}`, `translations/*.xlf`, `templates/**/*.twig` | `watch` lines of `FRANKENPHP_WORKER_CONFIG` (`compose.override.yaml`); a `Caddyfile` change needs `docker compose restart php` |
| `worker` | **no** | `messenger:consume` keeps the code it loaded; its command comes from `compose.yaml` (`up -d` to change it) |
| `sandbox` | yes, for `sandbox/server.php` and `src/Sandbox/` | `php -S` reads them again on each request |

`src/Workspace/` is loaded by the sandbox **and** by `php` and the worker: a change there needs a worker restart too.
A `sandbox/Dockerfile` change needs `docker compose build sandbox`, then `up -d sandbox`; `sandbox/seccomp.json` needs
`up -d sandbox`.

The order, always:

1. no running turn ([above](#is-a-turn-running));
2. `cache:clear`, or the Composer command (`composer install/require/update` run `cache:clear` through auto-scripts);
3. `docker compose restart worker`.

```bash
docker compose exec php bin/console cache:clear
docker compose restart worker
```

A worker running during a `cache:clear` crashes on the compiled container it `require()`s: the model reads an internal
error note, retries once, then tells the user a technical problem prevents it from working.

`cache:clear` only clears the code's cache (`var/cache/`, or `APP_CACHE_DIR` in production). The shared cache pools
and locks are in Valkey; `docker compose restart valkey` empties them all, with no running turn (a running turn loses
its partial text, held locks are gone). One pool: `bin/console cache:pool:clear <pool>` (e.g. `ratelimits.cache` to
forget an OpenRouter rate limit, `openrouter.cache` to read the model catalogue again). To look inside:

```bash
docker compose exec valkey sh -c 'REDISCLI_AUTH="$(cat /run/secrets/valkey_password)" valkey-cli -n 0 info keyspace'
```

## Backups

What holds data:

| What | Where | How to back it up |
|---|---|---|
| Accounts, conversations and their history, connectors, settings, costs, the Messenger queue | PostgreSQL, volume `postgres_data` | `pg_dump` (below) |
| The accounts' files, the conversations' work directories and the admins' library | `workspace/` on the host | Copy the directory (no running turn, so no command writes to it) |
| Synthesized speech, eval results, sessions | `var/` on the host | Optional: losing it loses cached audio and eval reports, and logs users out |
| Secrets | `secrets/`, `.env.local` | Keep a copy somewhere safe: PostgreSQL's passwords must match the volume |
| Cache pools and locks | Valkey, in memory | Nothing: lost at each restart by design |

> [!WARNING]
> Never copy the `postgres_data` volume while `postgres` runs: the copy may be inconsistent.

Backup and restore go through the `app` superuser, over the container's socket:

```bash
# Hot backup: a consistent snapshot, the stack keeps running
docker compose exec -T postgres pg_dump -U app -Fc app > var/backup.dump
```

```bash
# Restore: replaces the whole database. No running turn, worker stopped
docker compose stop worker
docker compose exec -T postgres pg_restore -U app -d app --clean --if-exists < var/backup.dump
docker compose start worker
```

Everything created after the dump (accounts, conversations, turns) is lost by a restore.

## The application database role

The site, the worker and the tests connect as `harness`: neither superuser nor able to create roles, owner of the `app`
database and of everything in its `public` schema, `CREATEDB` for the test databases (`app_test*`). `app` is the
superuser, for `psql`, `pg_dump` and the healthcheck only. A migration that needs more than an owner has (an untrusted
extension, a server setting) is refused; never reconnect the application as `app` to get around it.

The role is set by `postgres/initdb/10-harness-role.sh`, which the image runs alone on a new volume. Run it by hand on an
existing volume (role missing, password changed, objects created by `app`); it deletes nothing and can be run again:

1. write the new password into `secrets/harness_database_password` (in place, or `bin/secrets` if the file is missing),
   then `docker compose up -d --force-recreate --no-deps postgres` (Compose mounts the file when the container is
   created);
2. `docker compose exec -T postgres /docker-entrypoint-initdb.d/10-harness-role.sh`;
3. with no running turn, `docker compose up -d --force-recreate --no-deps php worker` (their open connections keep the
   former password).

The superuser's password (`secrets/postgres_password`) is read on a new volume only: change it with
`ALTER USER app PASSWORD '…'` in `psql`, then write the same value into the file.

## Upgrading Ernest

> [!WARNING]
> Until version 1.0, an update may drop data instead of migrating it. Back up first.

Development (code mounted):

```bash
git pull
# no running turn
docker compose exec php composer install          # runs cache:clear
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
docker compose restart worker
```

Production (code in the image): the new image brings its own compiled container and an empty run-time cache, so no
`cache:clear` is needed.

```bash
git pull
docker compose -f compose.yaml -f compose.standalone.yaml build --pull php
# no running turn
docker compose -f compose.yaml -f compose.standalone.yaml up -d
docker compose -f compose.yaml -f compose.standalone.yaml exec php bin/console doctrine:migrations:migrate -n
docker compose -f compose.yaml -f compose.standalone.yaml restart worker
```

Schema changes go through Doctrine migrations only. If `compose.yaml` changed, read the diff: a new secret needs
`bin/secrets` before `up -d`.

## Pinned images

Every image is pinned to an exact version: nothing changes by surprise, but security fixes do not arrive by themselves
either. Check for new releases now and then, read their release notes, then:

| Image | Where the tag is | Then |
|---|---|---|
| FrankenPHP (PHP) and Composer | `Dockerfile` | `docker compose build --pull php`, test suite ([testing.md](testing.md)), `up -d` |
| phpredis (a release candidate, see [technical-debt.md](technical-debt.md)) | `Dockerfile`, `pie install`; PIE itself is pinned there too (`ghcr.io/php/pie:<version>-bin`) | `docker compose build php`, test suite, `up -d` |
| Sandbox (`php:…-cli-alpine…`), its Alpine packages, `odfpy` (version and SHA-256) | `sandbox/Dockerfile` | `docker compose build --pull sandbox`, `up -d sandbox`, sandbox tests |
| PostgreSQL | `compose.yaml`, service `postgres` | Minor: new tag, `docker compose pull postgres`, `up -d` with no running turn. Major: `pg_dump`, then `pg_restore` into a new volume |
| Valkey | `compose.yaml`, service `valkey` | No running turn, `docker compose pull valkey`, `up -d valkey` (the restart empties it) |
| Ollama | `compose.yaml`, service `ollama` | `docker compose pull ollama`, `up -d ollama` with no running turn; a new version may serve models differently; check that `LLAMA_ARG_NO_HOST` still reaches llama-server (debt M3) |

`up -d` recreates the worker when its image changed: only with no running turn.

## Logs

| Where | What |
|---|---|
| `docker compose logs <service>` | Each container's output, bounded to 3 files of 10 MB per container (`x-logging` in `compose.yaml`) |
| Worker output (`-vv`) | Every message handled, and the `agent` channel (one line per tool call and model call) shown without `-v` |
| `var/log/dev-YYYY-MM-DD.log` (development) | Everything at debug level, one file a day, 7 kept |
| `stderr` as JSON (production) | `fingers_crossed`: nothing until an error, then the 50 messages before it; deprecations on their own stream |

Channels of our own (`config/packages/monolog.yaml`):

| Channel | Fed by | Read it when |
|---|---|---|
| `agent` | `ToolCallTracer` and the agent loop | A turn misbehaves: which commands ran, which model calls were made |
| `openrouter` | `OpenRouterPayloads` | OpenRouter's answers no longer match what Ernest reads (one warning per unexpected field); compare with `bin/console app:openrouter:contract` ([connectors.md](connectors.md#checking-openrouters-api)) |
| `csp` | `CspReportController` | A page breaks in the browser: Content-Security-Policy violations |
| `deprecation` | PHP and Symfony | Before an upgrade |

## Healthchecks

| Service | Check | Interval |
|---|---|---|
| `php` | `GET http://localhost:8080/health` (`HealthController`, 204, no session) | 10 s, `start_period` 30 s |
| `worker` | Age of `/tmp/worker-heartbeat` under 90 s, touched at each loop and every 30 s during a message (`--keepalive=30`) | 30 s, `start_period` 60 s |
| `sandbox` | Its own `GET /health` (no token needed) | 10 s |
| `postgres` | `pg_isready -U app -d app` | 5 s |
| `valkey` | `valkey-cli ping` | 5 s |
| `ollama` | `ollama list` | 10 s |

Docker does not restart an unhealthy container: health is for `depends_on` (the worker waits for `php`, `postgres`,
`valkey` and `sandbox` to be healthy; `php` for `postgres` and `valkey`), `docker compose ps` and monitoring.

## Memory and processes

Memory caps per container, no swap: see [installation.md](installation.md#shell-environment-overrides) for the variables
and [installation.md](installation.md#worker-memory) for the worker's three limits. The worker also stops by itself,
always between two messages, every hour (`--time-limit=3600`) or above 768M; `restart: unless-stopped` brings it back.
`docker stats` shows live use.

Several workers: `WORKER_REPLICAS` exported in the shell (4 at most, each with its own `WORKER_MEM_LIMIT`), then
`docker compose up -d --no-deps worker`; see [architecture/scalability.md](architecture/scalability.md).
`docker compose restart worker` restarts them all.

## Failed messages

A message the worker could not finish (a turn, an eval trial, a photo lookup, a cost read again, an Ollama download)
goes to the `failed` transport. Nothing is retried by itself (`max_retries: 0`): a turn costs tokens and is not
idempotent. The admin section Failures (`/admin/failures`) lists them (type, transport, date, exception, never the
content) and deletes them; its count is a badge on the admin menu. A failed turn has already left its note in its
conversation. For a message that is safe to run again, `bin/console messenger:failed:retry` stays available from the
console. Orphan turns never reach this transport (see [above](#is-a-turn-running)).

## The `sandbox-test` service

The sandbox's integration tests talk to `sandbox-test` (`compose.override.yaml`, profile `sandbox-test`): the same
image, jail, limits and token as `sandbox`, but its `/workspace` is `var/test/sandbox-workspace`, so a test never writes
next to real accounts nor takes their process budget. It starts on demand only; without it those tests are skipped.

```bash
mkdir -p var/test/sandbox-workspace && docker compose --profile sandbox-test up -d sandbox-test
docker compose --profile sandbox-test stop sandbox-test
```

The directory must exist before (Docker would create it as root, and the tests could not write to it). See
[testing.md](testing.md).

## Housekeeping

| Task | How |
|---|---|
| Work directories of console conversations without `--user` | `bin/console app:workspace:prune` deletes those of `workspace/_shared/conversations/` untouched for 30 days (`--days=N`, `--dry-run`); an account's go with their conversation or account |
| Data left by a test run | Delete the `*@example.test` accounts (their conversations and files go with them) and the run's `turn_metrics` rows by `conversation_id`; `model_call` rows stay (the money was spent) |
| Ended turns | The `turn` table keeps them a day, then deletes them |
| Ollama after `docker compose stop ollama` | Stays stopped, even after a reboot (`restart: unless-stopped`): `docker compose start ollama` |
