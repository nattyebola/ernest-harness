# Architecture overview

Ernest runs as a handful of Docker containers on one machine. A chat turn never runs inside an HTTP request: the site
queues it in Messenger, a worker runs it, and the browser follows it live through Mercure, re-rendering Live
Components from the server.

Other architecture documents:

| Document | Covers |
|---|---|
| [back.md](back.md) | Entities and PostgreSQL, full-text search, Valkey pools and locks, rate limiters, `model_call` and `turn_metrics`, the context window, translations, secrets |
| [worker.md](worker.md) | The agent loop: Messenger transports, `AgentTurnHandler`, `TurnRunner`, guards, input processors, the `turn` table, live updates |
| [scalability.md](scalability.md) | What scales and what does not: workers, sandbox limits, shared state |
| [front.md](front.md) | Templates, Live Components, assets, `LivePublisher` on the browser side |
| [sandbox.md](sandbox.md) | The `sandbox` container, jails, sessions |

Domain documents: [connectors](../connectors.md), [run-command](../run-command.md), [rendering](../rendering.md),
[voice](../voice.md), [users](../users.md), [system prompt](../system-prompt.md), [security](../security.md),
[installation](../installation.md), [operations](../operations.md).

## Containers and networks

```mermaid
flowchart LR
    browser["Browser"] -- "HTTPS or HTTP" --> php
    browser -. "SSE (Mercure)" .-> php

    subgraph defaultnet["network: default"]
        php["php<br/>FrankenPHP + Mercure hub"]
        worker["worker<br/>messenger:consume async background"]
        postgres["postgres<br/>PostgreSQL 19"]
        valkey["valkey<br/>cache pools, locks"]
        ollama["ollama (optional)<br/>local models"]
    end

    subgraph sandboxnet["network: sandbox (internal)"]
        sandbox["sandbox<br/>php -S under gVisor"]
    end

    php --> postgres
    php --> valkey
    worker --> postgres
    worker --> valkey
    worker -- "POST /bash" --> sandbox
    php -- "POST /bash (agent:chat, evals)" --> sandbox
    worker -- "publish (http://php:8080)" --> php
    worker -- "/api/chat" --> ollama
    php -- "admin: models" --> ollama
    worker -. "HTTPS" .-> openrouter["OpenRouter API"]
    worker -. "HTTPS" .-> wikimedia["Wikipedia / Wikidata"]
```

| Service | Image | Role | Networks |
|---|---|---|---|
| `php` | `harness-php` (target `dev`) or `harness-php-prod` (target `prod`), FrankenPHP with PHP 8.6 in worker mode | The site, the built-in Mercure hub, the console (`agent:chat`, `eval:run`, QA run here) | `default`, `sandbox` (plus the proxy's network behind a proxy) |
| `worker` | same image as `php` | `messenger:consume async background`: the agent loop and everything queued (see [worker.md](worker.md)) | `default`, `sandbox` |
| `sandbox` | `harness-sandbox` (`sandbox/Dockerfile`), `runtime: runsc` (gVisor), own seccomp profile | Runs the model's commands, one bubblewrap jail and one persistent bash session per conversation ([sandbox.md](sandbox.md)) | `sandbox` only |
| `postgres` | `postgres:19.0-alpine3.23` | Entities, conversation histories, the Messenger queue ([back.md](back.md)) | `default` |
| `valkey` | `valkey/valkey:9.2.2-alpine3.25` | Shared cache pools and locks, no persistence ([back.md](back.md#valkey-cache-pools-and-locks)) | `default` |
| `ollama` | `ollama/ollama:<version>-rocm`, Compose profile `ollama` | Local models on an AMD GPU; optional, started only with `COMPOSE_PROFILES=ollama` exported in the shell ([connectors](../connectors.md)) | `default` |

- The `sandbox` network is `internal: true`: no route out. The sandbox reaches neither the Internet, nor Ollama, nor the
  database. Only `php` and `worker` join it (`php` for `agent:chat` and the console).
- Only `php` publishes ports: `127.0.0.1:8080` in development, 80/443/443-udp when Ernest serves HTTPS itself, none
  behind a proxy. Ollama publishes none (its API has no authentication).
- The Mercure hub is a Caddy module inside `php`, not a container: the worker publishes to it over HTTP
  (`MERCURE_URL=http://php:8080/.well-known/mercure`), the browser subscribes on the public address. The SSE connection
  is held by Caddy (Go), never by a PHP thread.
- Every image is pinned to an exact version (see AGENTS.md, Rules).
- Hardening (`worker`, `sandbox`, `valkey`): `read_only`, `cap_drop: ALL`, `no-new-privileges`, tmpfs for `/tmp`. The
  worker mounts the code read-only; it writes only `var/` and `workspace/`.
- Secrets are Compose secrets mounted at `/run/secrets/<name>` in the services that use them only
  ([back.md](back.md#secrets)).
- Memory is capped per container (`*_MEM_LIMIT` from the shell, no swap): see [scalability.md](scalability.md#memory).
- Healthchecks: `php` reads `GET /health` (`HealthController`, 204, public, session-free); `worker` checks the age of its
  heartbeat file (`/tmp/worker-heartbeat`, under 90 s); `sandbox` its own `/health`; `postgres` `pg_isready`; `valkey`
  `valkey-cli ping`; `ollama` `ollama list`. Docker does not restart an unhealthy container: the status is for
  `docker compose ps` and monitoring.
- Docker's own logs are bounded per container (3 files of 10 MB, `x-logging` in `compose.yaml`); `var/log/` keeps 7 days.

## One turn, end to end

Three processes take part: a FrankenPHP worker thread of `php` for each short request (send, Live re-render), the
Mercure hub (also in `php`), and the `worker` container (a PHP CLI process, not FrankenPHP) for the turn itself. They
share only PostgreSQL, Valkey and the hub.

```mermaid
sequenceDiagram
    participant B as Browser
    participant P as php (FrankenPHP)
    participant H as Mercure hub (in php)
    participant D as PostgreSQL
    participant V as Valkey
    participant W as worker
    participant M as Model (OpenRouter or Ollama)
    participant S as sandbox

    B->>P: LiveAction NewConversation::send or ConversationView::send
    P->>D: MessageSender::send: one transaction, conversation, turn row (queued), AgentTurn message
    P-->>B: redirect, or re-rendered ConversationView with the question
    B->>H: SSE subscription (private topic, JWT cookie)
    D->>W: AgentTurn delivered
    W->>D: claim the turn (queued -> running), stop check, availability
    loop each model call
        W->>D: heartbeat
        W->>H: live_render signal (turn, context, files)
        W->>M: input processors, then streamed call
        loop text tick, at most every 200 ms
            M-->>W: text deltas
            W->>V: TurnProgress::text (turns.cache)
            W->>H: live_render signal for TurnAnswer (ids only, no HTML)
            H-->>B: SSE event
            B->>P: Live re-render of TurnAnswer
            P-->>B: HTML of the text being written
        end
        opt a shell block or a native tool call
            W->>D: heartbeat
            W->>S: run_command: POST /bash
            S-->>W: output, stored with its round
        end
    end
    W->>W: guards, a retry runs the agent again
    W->>D: turn_metrics row, then the turn's final status
    W->>H: live_render signal (conversation, files, context, list)
    H-->>B: SSE event, those components re-render from the server
```

1. The first message goes through the Live Component `NewConversation::send()` (it creates the conversation, then
   redirects to it), the next ones through `ConversationView::send()`. Both ask
   `Chat\MessageSender::refusal()` (a turn still active, the sharing limits, the `chat_turns` rate limiter), then call
   `send()`, which writes the conversation, its `turn` row and the `Message\AgentTurn` message in one transaction.
2. The worker's `MessageHandler\AgentTurnHandler` claims the turn and runs it through
   `Chat\TurnRunner` with a `LiveTurnObserver` ([worker.md](worker.md)).
3. The observer writes the turn's progress (`Chat\TurnProgress`) and `Chat\LivePublisher` publishes a private Turbo
   Stream `live_render` signal: the ids of the Live Components to re-render, never HTML. The browser
   (`assets/turbo/live_render.js`) asks each targeted component to re-render from the server ([front.md](front.md)).
4. When the subscription (re)opens, the page re-renders the catch-up components from the server, so a signal missed
   during a cut costs nothing. The hub keeps no history.

Why the turn runs in a worker, not in the request: a turn lasts from seconds to many minutes. Inside a request it
would hold a FrankenPHP thread and die with the connection (a phone going to sleep) or with a code reload. FrankenPHP's
`mercure_publish()` exists only in the web server, so the worker publishes with an HTTP POST to the hub.

`agent:chat` runs the same turn synchronously in the `php` container, without Messenger nor Mercure
([worker.md](worker.md#agentchat)).

## Where code lives in `src/`

| Namespace | Content |
|---|---|
| `Attachment/` | Photos and PDFs joined to a question: reduction (`PhotoReducer`), description, sending them to the model (`AttachmentsInputProcessor`, `AttachmentNormalizer`) |
| `Chat/` | Turn plumbing: `MessageSender`, `TurnRunner`, `TurnProgress`, `TurnHeartbeat`, `TurnStopper`, `TurnCloser`, `OrphanTurnReaper`, `LivePublisher`, `TranscriptBuilder`, `ConversationSearch`, `ConversationDeleter`; guards in `Chat/Guard/` |
| `Clock/` | `UninterruptedClock` (sleeps that survive SIGALRM), localized dates |
| `Command/` | Console commands: `agent:chat`, `agent:ping`, `mercure:ping`, `app:user:create`, `app:workspace:prune`, `app:maps:build`, `eval:run`, `eval:compare` |
| `Context/` | The context window: compaction, summaries, tool-result eviction, token estimate and calibration, injected context (clock, work directory), message store schema |
| `Controller/` | Thin web controllers (conversations, files, speech, transcription, profile, security, health, CSP reports) and `Admin/` |
| `DependencyInjection/` | `OpenRouterContractPass` (the OpenRouter platform's normalizers) |
| `Entity/`, `Repository/` | Doctrine entities and their repositories ([back.md](back.md#entities)) |
| `Eval/` | The eval engine: Gherkin loader, phrases (`Step/`), runner, series ([evals](../evals.md)) |
| `EventListener/` | Cross-cutting listeners: Early Hints, worker and turn heartbeats, orphan reaper, user locale, tool tracer |
| `Form/` | Symfony forms and form extensions |
| `Image/` | Photos of ```image blocks from Wikipedia and Wikidata ([rendering](../rendering.md)) |
| `Map/` | ```map blocks drawn from the embedded Natural Earth atlas ([rendering](../rendering.md)) |
| `Markdown/` | Markdown rendering, answer blocks (`Markdown/Block/`, `AnswerBlocks`) ([rendering](../rendering.md)) |
| `Message/`, `MessageHandler/` | Messenger messages and their handlers ([worker.md](worker.md#messenger-transports)) |
| `Messenger/` | `FailedMessages`: the admin section "Failures" |
| `Model/` | Connectors, model catalog, availability, Ollama models and downloads ([connectors](../connectors.md)) |
| `OpenRouter/` | OpenRouter catalogue, billing, rate limits, payload checks, prompt cache ([connectors](../connectors.md)) |
| `Sandbox/` | Plain PHP loaded by the sandbox container, without `vendor/` (`Jail`, `JailFilter`, `CommandRunner`) ([sandbox.md](sandbox.md)) |
| `Scene/` | ```scene blocks read by the server ([rendering](../rendering.md)) |
| `Security/` | Conversation voter, password reset |
| `Sharing/` | Token quotas for paid models, `SharingGuard` ([users](../users.md)) |
| `SystemPrompt/` | System prompt overrides and their hashes ([system prompt](../system-prompt.md)) |
| `Terminal/` | ```shell blocks turned into `run_command` calls ([run-command](../run-command.md)) |
| `Theme/` | Bootswatch themes, Google Fonts import removal |
| `Tool/` | The single tool `RunCommand` ([run-command](../run-command.md)) |
| `Twig/` | Twig extensions and the Live/Twig Components (`Twig/Components/`) ([front.md](front.md)) |
| `User/` | `UserManager` (accounts) |
| `Voice/` | Answers read aloud, questions spoken into the microphone ([voice](../voice.md)) |
| `Wikipedia/` | The `wikipedia "Title"` terminal command ([run-command](../run-command.md)) |
| `Workspace/` | Account and conversation directories, `PathGuard` (shared with the sandbox), the file manager, the library of reference documents |

## Three ways to serve Ernest, one Caddyfile

`frankenphp/Caddyfile` serves every mode; `SERVER_NAME` (in `.env.local`) and the Compose files named choose between
them. Commands and setup: [operations](../operations.md) and [installation](../installation.md).

| Mode | Compose files | `SERVER_NAME` | What changes |
|---|---|---|---|
| Development | `compose.yaml` + `compose.override.yaml` (read without being named) | empty | Image target `dev`, code mounted, workers reloaded on code change (`FRANKENPHP_WORKER_CONFIG` holds the `watch` lines), `http://127.0.0.1:8080` |
| On its own | `-f compose.yaml -f compose.standalone.yaml` | the domain | Caddy's automatic HTTPS (Let's Encrypt), HTTP/1.1, HTTP/2 and HTTP/3; ports 80, 443, 443/udp; certificates kept in the `caddy_data` volume |
| Behind a proxy | `-f compose.yaml -f compose.proxy.yaml` (`PROXY_NETWORK`, `TRUSTED_PROXIES`) | empty | The proxy ends TLS and speaks plain HTTP to `php:8080`; `SYMFONY_TRUSTED_PROXIES` is that proxy only (X-Forwarded-For/-Port/-Proto) |

- `compose.yaml` alone is the production base: image target `prod` (code, `--no-dev` dependencies, compiled assets and
  container in the image), `APP_ENV=prod`, no published port. Never run it without `-f`: Compose would add
  `compose.override.yaml` and run the development setup.
- The site block is `{$SERVER_NAME} http://:8080`: `http://php:8080` always answers inside Docker, for the worker's
  Mercure publications and the healthcheck.
- **The Mercure hub is named** (`name ernest`). With `SERVER_NAME` set, the site is two Caddy servers (:443 and :8080),
  each provisioning the `mercure` block; Mercure refuses two unnamed hubs, and one name makes them share one hub, so an
  update published on :8080 reaches browsers subscribed on :443. Check a Caddyfile change with
  `frankenphp validate`; `frankenphp adapt` does not provision the hub and misses that error.
- Hub settings: `transport local` (no history), JWT issuer and key from `secrets/mercure_jwt_secret`, cookie
  `__Secure-mercure_access_token` (`mercure_access_token` in development, plain HTTP: `MERCURE_COOKIE_NAME`), fixed
  `resource_identifier` (the same token works on `localhost` and `127.0.0.1`), no anonymous subscribers. Topics and cookies: [security](../security.md).

## Early Hints

`EventListener\EarlyHintsListener` sends a `103 Early Hints` on page navigations (`GET` with
`Sec-Fetch-Dest: document`), after the firewall (priority 7) so the account's theme is known: the Bootswatch
stylesheet(s) of the theme and those `importmap('app')` preloads, nothing else. It uses Symfony's `sendEarlyHints()`
through `ControllerHelper` (symfony/web-link); under the CLI it does nothing.

- **Never a module in the 103**: it arrives before the import map, so the module's imports are fetched without their
  version (404) and Firefox refuses the map; no module runs. It is a race, seen on some machines only. The page's
  `modulepreload` links, after the map, are enough.
- PHP copies a 103's headers into the final response; the listener removes `Link` afterwards: the hints belong to the
  103 only.
- Browsers read a 103 over HTTP/2 or HTTP/3 only. Behind a proxy, the proxy must pass it on.

```bash
curl -s -i -H 'Sec-Fetch-Dest: document' http://localhost:8080/login
# 103 Early Hints first, then the 200; neither Link header holds a modulepreload
```

## How to verify

```bash
docker compose ps                                   # every service healthy, worker included
docker compose exec -T php bin/console mercure:ping # publish to the hub
docker compose exec -T php bin/console agent:ping   # one model call on the default connector (-c <key> for another)
docker compose exec -T php curl -s -o /dev/null -w '%{http_code}' http://localhost:8080/health   # 204
docker compose exec -T php frankenphp validate --config /etc/frankenphp/Caddyfile
```
