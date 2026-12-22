# Troubleshooting

Symptom, cause, fix. First look: `docker compose ps`, `docker compose logs -f worker`, and in development the day's
`var/log/dev-YYYY-MM-DD.log` (see [operations.md](operations.md#logs)). Several fixes restart the worker or recreate
containers: do it with no running turn ([operations.md](operations.md#is-a-turn-running)). Messages written for the
model (tool results, sandbox errors) are in the account's language; they are quoted here in English.

## Startup

| Symptom | Cause | Fix |
|---|---|---|
| First `docker compose up -d` on a fresh clone: "dependency failed to start", no worker | Expected in development: the worker waits for `php` to be healthy, and `/health` needs `vendor/` | `composer install`, migrations, then `docker compose up -d` again, not `restart` ([installation.md](installation.md#development)) |
| `up` fails on `sandbox` (runtime `runsc`), the worker does not start, the chat is down | gVisor missing on the host | Install gVisor ([installation.md](installation.md#gvisor)) |
| `up` refuses to start: "secret … file … not found", or "no such file" on `./secrets/…` | Files of `secrets/` missing | `bin/secrets`, then `docker compose up -d` |
| `valkey` exits: "secrets/valkey_password is missing: run bin/secrets" | Empty or missing secret | `bin/secrets`, then `docker compose up -d` |
| Worker restarting in a loop right after a production install | Migrations not run yet: the worker fails on the missing `turn` table | `bin/console doctrine:migrations:migrate -n` |
| Nothing arrives live in the page (answers appear only after a reload) | `secrets/mercure_jwt_secret` changed without recreating `php` and `worker` (Compose mounts each file on its own) | `docker compose up -d --force-recreate php worker` |
| Same, and `/.well-known/mercure` answers 401 | The subscription cookie's name differs from the hub's: mercure-bundle sets `__Secure-mercure_access_token`, or `mercure_access_token` in debug; the hub reads `MERCURE_COOKIE_NAME` (the `__Secure-` name by default) | Production: `APP_DEBUG` off and `MERCURE_COOKIE_NAME` unset. Development: `docker compose up -d --no-deps php`, so that the container gets the variable of `compose.override.yaml` |
| Model commands fail, the sandbox answers 401 or 503 "The sandbox token is missing." (worker log) | `secrets/sandbox_token` changed without recreating `php`, `worker` and `sandbox` | `docker compose up -d --force-recreate php worker sandbox` |
| `docker compose exec ollama …`: "service "ollama" is not running" | Profile `ollama` not in the shell | `export COMPOSE_PROFILES=ollama` in the shell profile, then `docker compose up -d ollama` ([installation.md](installation.md#ollama-optional)) |
| Ollama has no access to the GPU | Host `video`/`render` group IDs differ from the defaults (`44`/`105`) | `getent group video render`, then `export VIDEO_GID=… RENDER_GID=…` in the shell profile |
| `docker compose ps` shows the worker `unhealthy` | Its heartbeat (`/tmp/worker-heartbeat`) is older than 90 s: the process is stuck. Docker does not restart it | `docker compose logs worker`, then `docker compose restart worker` |
| A `.env.local` change has no effect | `restart` does not read `env_file` again | `docker compose up -d` |
| A `*_MEM_LIMIT`, `*_GID` or `WORKER_REPLICAS` override is ignored | Put in `.env.local`: Compose does not read it to fill the Compose files | `export …` in the shell profile; check with `docker compose config` |
| An override works once, then is lost | Given to one command only (`VAR=… docker compose up -d`): the next command recreates the service with the defaults | `export …` in the shell profile |
| A production command starts the development setup (port 8080, code mounted) | Compose files not named: Compose added `compose.override.yaml` | Always `-f compose.yaml -f compose.standalone.yaml` (or `compose.proxy.yaml`), or export `COMPOSE_FILE` |
| No certificate in standalone mode | DNS not pointing at the machine, or ports 80/443 not reachable; or Let's Encrypt's rate limit after many tries | `docker compose logs php`; try with `CADDY_GLOBAL_OPTIONS=acme_ca <staging URL>` ([installation.md](installation.md#standalone-https-by-frankenphp)) |
| Browsers stay on HTTP/2 | Port 443/udp not published or blocked | `compose.standalone.yaml` publishes it; open UDP 443 in the firewall |
| A `Caddyfile` change breaks the Mercure hub, though `frankenphp adapt` passes | `adapt` does not provision the hub | `frankenphp validate --config /etc/frankenphp/Caddyfile` |

## Models and accounts

| Symptom | Cause | Fix |
|---|---|---|
| "No model is available for your account. Ask an administrator." | Every connector turned off, unavailable, or not allowed for the account | Section Connectors; the account's page, "Allowed models" |
| An OpenRouter model missing from the model choice | Online models are denied by default to every account, admins included | The account's page, "Allowed models" |
| `agent:chat`: "Connector "…" is not in the catalog, is disabled, its service does not answer or it is not allowed for this account." | Same, or no OpenRouter key, or Ollama stopped | Allow it, or `-c <number>` of another connector |
| Every connector of one kind "Unavailable", adding one greyed out | Ollama does not answer (probed every 30 s), or no `OPENROUTER_API_KEY` | Start Ollama (`docker compose start ollama`, profile `ollama`), or set the key and `docker compose up -d` |
| A conversation asks to choose another model | Its connector was turned off or is no longer allowed for the account | Choose another model on the page |
| "The model was turned off by an administrator during this answer." | Connector turned off during the turn: queued turns stop at once, a running one at its next stop check | Turn it back on in the section Connectors |
| A turn ends with a note about the share, the turn budget or the monthly budget | Token quota reached (see [users.md](users.md)) | Section Token quotas, or the account's shares |
| Calls slow down after an OpenRouter 429 | The rate limit learned from the first 429 is kept a day per model; each call waits for its slot | Wait; to forget a limit OpenRouter raised: `bin/console cache:pool:clear ratelimits.cache` |
| OpenRouter's model list stays old or "unavailable" | OpenRouter did not answer; the previous list is kept | "Refresh" on the OpenRouter page later |
| An Ollama download "failed", or the connector keeps its former model | The model does not fit in the GPU's free memory, or the name is unknown to Ollama's library | Read the reason on the connector's card; choose a smaller model |

## Chat

| Symptom | Cause | Fix |
|---|---|---|
| "Ernest is thinking…" stays while the worker is idle | The page's Mercure subscription was cut and not reopened | Reload the page; if it comes back, look for `live_render failed` in the browser console |
| "Ernest is thinking…" stays after a worker restart | Orphan turn: marked failed once its heartbeat is 90 s old (at the worker's start, then every 10 s) | Wait: the turn becomes "This turn failed." |
| "Queued" stays while the worker is idle | The turn's message is unreadable (in Failures) or was deleted there | Stop it, or wait: about 25 s after sending, once the worker is idle, the turn fails |
| "Ernest has not finished answering…" on send, or the send button stays disabled | One turn at a time per conversation; after a worker's death, its turn is still taken for a running one for 90 s | Wait for the answer, or stop it; the text stays in the composer |
| "Queued: N requests ahead of yours" | One worker by default: turns run one after another | Wait, or more workers ([architecture/scalability.md](architecture/scalability.md)) |
| "Too many messages in a row: wait a minute before sending again." | Limiter `chat_turns`: 10 turns a minute per account, sliding window, first and later messages together | Wait a minute |
| "This turn failed. Try again in a moment." | An exception in the turn, an orphan turn, or a model call over 300 s (`max_duration`) | Section Failures (or `messenger:failed:show`), then the worker's logs |
| "The model's context is full…" | The request is longer than the model's window (Ollama runs in strict context mode) | A new conversation, or a narrower request |
| "An answer is still being written: try again once it is finished." on delete | A turn runs in the conversation | Wait for the turn to end, or stop it |
| A formula stays as LaTeX code | Only a ` ```math ` block is rendered, once the turn is over; `$…$`, `\(…\)`, `\[…\]` stay text; or KaTeX could not read the block | Wait for the end of the turn; otherwise rephrase |

## Agent answers

| Symptom | Cause | Fix |
|---|---|---|
| The model says a technical problem prevents it from working (it read the internal error note) | The worker ran during a `cache:clear`; or the sandbox answered 500 (`docker compose logs sandbox`) | `docker compose restart worker`; order: `cache:clear`, **then** restart |
| The chat keeps the old behaviour after a code change | The worker does not reload code (`src/Workspace/` included) | `docker compose restart worker` |
| "The model gave no answer, even after a retry." | The model stopped after thinking, with neither text nor command | Send again or rephrase |
| Empty answers after a tool description change (Ollama) | Ollama silently drops calls to unknown tools | Measure the description with the exact toolbox ([evals.md](evals.md)) |
| "Answer redone: amounts worked out by hand", then a second answer | Guard `UngroundedAmounts`: figures found in no command output | Normal: Ernest asked the model to compute them in the terminal |
| "[aucun fichier : -name ne compare que le NOM du fichier…]" | `find -name` matches file names, not directories | Normal: the hint tells the model to use `-path` |
| The context gauge drops from one turn to the next (local model) | Ollama counts only tokens outside its KV cache; local models are estimated | Known; see [technical-debt.md](technical-debt.md) |

## Sandbox

| Symptom | Cause | Fix |
|---|---|---|
| "the sandbox does not answer (…)" | `sandbox` stopped or unhealthy | `docker compose ps`, `docker compose logs sandbox` |
| "[Harness note: this command could not run because of an internal error of the harness …]" | An exception in `sandbox/server.php` or in `RunCommand` | `docker compose logs sandbox`, `docker compose logs worker` |
| A `sandbox/Dockerfile` change has no effect | The image is not rebuilt by itself | `docker compose build sandbox`, then `docker compose up -d sandbox` |
| "The sandbox is busy with another command, try again in a moment." | The conversation's (or the sandbox's) lock was held longer than the request could wait | The model may retry; otherwise send again |
| "(command interrupted: over 30 s)" | 30 s per command | A narrower command |
| "(command stopped: over 64 processes at once)" | 64 processes per jail | A command that forks less |
| "(output cut at 100 KB: narrow the command)" | 100 KB of output per command | A narrower command |
| "[scratch/ is over its 500 MB quota …]" or "(command stopped: scratch/ went over its 500 MB quota)" | 500 MB quota on the conversation's `scratch/` | Delete files (`rm`): writing works again |
| "(new bash session: current directory and variables reset)" | The session was stopped (10 min idle, more than 16 live sessions, the account's time zone changed, its folder replaced) | Normal: the model does its `cd` again |
| "[the bash session was stopped: the next command starts afresh …]" | The command ended the session (timeout, output, quota, processes, `exit`) | Normal: the next command starts a fresh shell |
| "Read-only file system" | A write outside `scratch/`, `/tmp` and `/dev/shm`: the rest of the jail, the account's files included, is read-only | Write in `scratch/` |
| A PDF yields no text | `pdftotext` does not read scanned PDFs (no OCR) | Known limitation |
| The whole sandbox restarts silently | Its PID limit (3072) reached | `docker compose logs sandbox`; see [architecture/sandbox.md](architecture/sandbox.md) |

## Resources

| Symptom | Cause | Fix |
|---|---|---|
| Ollama killed while loading a model | `OLLAMA_MEM_LIMIT` (12g) too low for that model | `export OLLAMA_MEM_LIMIT=…` in the shell profile, `docker compose up -d ollama` |
| Desktop applications OOM-killed while Ollama runs, though `docker stats` shows little memory for it | `LLAMA_ARG_NO_HOST` missing from the service (debt M3): with ROCm the model's processor part sits in pinned memory outside the container's cap | Restore it in `compose.yaml`, `docker compose up -d --no-deps ollama` |
| The desktop freezes or its session restarts while a local model loads (`amdgpu: Not enough memory for command submission` in `journalctl -k`) | The model filled the VRAM the desktop shares; Ollama reserves nothing for it | Stop Ollama (`docker compose stop ollama`); choose a smaller model |
| A command in `php` killed (test suite, static analysis) | `PHP_MEM_LIMIT` (2g) | Raise it from the shell; watch with `docker stats` |
| The local model keeps the GPU's memory | Ollama keeps a model 5 min after use | Turning its connector off unloads it at once |
| Worker OOM-killed in the middle of a turn | `WORKER_MEM_LIMIT` lowered below about 1g, or raised without the PHP values: the order 768M < 896M < `mem_limit` is broken | Restore the order ([installation.md](installation.md#worker-memory)) |
| The worker restarts by itself | Normal: every hour or above 768M, between two messages | Nothing |
| Valkey refuses writes ("OOM command not allowed") | `maxmemory 192mb` reached with `noeviction` | `docker compose restart valkey` with no running turn; look at what grows (`info keyspace`) |

## Database

| Symptom | Cause | Fix |
|---|---|---|
| A restored backup is inconsistent | The `postgres_data` volume was copied while `postgres` ran | Back up with `pg_dump` ([operations.md](operations.md#backups)) |
| `php` and `worker` do not start, "dependency failed to start" on `postgres` | `secrets/postgres_password` empty when the volume was created | `bin/secrets`, then `docker compose up -d` |
| "password authentication failed for user "app"" | `secrets/postgres_password` changed after the volume was created: PostgreSQL keeps the former one | Put the former value back, or `ALTER USER app PASSWORD '…'` in `psql` |
| "password authentication failed for user "harness"", or `postgres` stops on "/run/secrets/harness_database_password is missing" | `secrets/harness_database_password` missing or changed; the image runs `postgres/initdb/` only on a new volume | Run the role script again ([operations.md](operations.md#the-application-database-role)) |
| A migration fails with a permission error | It needs more than the database owner `harness` has | Rewrite the migration; never connect the application as `app` |
| In a test: "current transaction is aborted" | An earlier SQL error aborted the transaction | Read the first error ([testing.md](testing.md)) |
