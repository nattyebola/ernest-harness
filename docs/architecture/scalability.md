# Scalability

Ernest is sized for one machine and a handful of accounts. This document says what can grow, how, and where the
ceilings are. The mechanisms themselves: [worker.md](worker.md), [back.md](back.md), [sandbox.md](sandbox.md).

## Summary

| Part | Today | Can grow to | Ceiling |
|---|---|---|---|
| Web (`php`) | one node, FrankenPHP worker mode | more threads on the same node | one web node: built-in Mercure hub, file sessions, local `workspace/` and `var/voice/` |
| Workers | 1 (`WORKER_REPLICAS`) | 4 | the sandbox is sized for 4 jails at work at once |
| Sandbox | one container | larger limits on the same container | 16 live sessions, 1024 processes for all jails |
| PostgreSQL | one service | one service | not the bottleneck: MVCC, SKIP LOCKED queue |
| Valkey | one service, 192 MB | more `maxmemory` | `noeviction`: full means writes refused |
| OpenRouter | learned rate limit per model | whatever OpenRouter grants | the account's limit, shared by every process |

## Workers

**One worker by default**: the turns of every conversation run one after the other, and a slow turn (dozens of
commands) makes everyone wait. For a remote model the worker spends most of a turn waiting for HTTP: the worker, not
the provider, is the bottleneck. Eval trials and photo lookups share it, on `background`, read after `async`: a chat
turn waits at most for the message in progress.

`WORKER_REPLICAS=2` (up to 4) runs several workers. Set it from the shell, like the other Compose overrides, then
recreate the worker alone (ask first; see AGENTS.md, Traps):

```bash
WORKER_REPLICAS=2 docker compose up -d --no-deps worker
```

What makes several workers safe:

- **A turn is claimed once**: `TurnRepository::claim()` is one conditional UPDATE (queued → running). Two workers never
  run the same turn; a redelivered message is skipped.
- **One turn at a time per conversation, in send order**: the Valkey lock `conversation-<id>`; a second turn of the same
  conversation waits for it (beating meanwhile, so it is never taken for an orphan). Got first by a later turn, the
  lock is released again while a turn sent before it is running and alive (`TurnRepository::hasLiveTurnBefore()`). Turns
  of different conversations run side by side, and so do their commands in the sandbox.
- **The queue is read in send order** (`TurnQueue`, from the `turn` table), and each bubble knows how many turns are
  ahead of it.
- **Orphans** are failed by any worker's reaper; a frozen worker coming back cannot overwrite the verdict.
- Eval series: trials of one series may run on two workers; results are written under the `eval-series-<label>` lock.

Costs of more workers: each replica gets `WORKER_MEM_LIMIT`; two workers can call Ollama at once on a single GPU (Ollama
swaps models). Not covered: a worker deleting an Ollama model another worker or a console session is still using after
a replacement ([connectors](../connectors.md)). Testing two consumers by hand: `messenger:consume async --limit=1` in
`php` next to the worker.

## Sandbox

One `sandbox` container serves every worker and console ([sandbox.md](sandbox.md) for the jails themselves).

| Limit | Value | Where |
|---|---|---|
| Live bash sessions (one per conversation) | 16; over it, the least recently used idle one is stopped (503 if all work); stopped after 10 min idle | `Jail::MAX_SESSIONS`, `SESSION_IDLE_SECONDS` |
| Processes per jail | 64, counted in its process tree every 0.1 s during its commands; over it, the jail is killed | `Jail::MAX_PROCESSES` |
| Processes for all jails | 1024 = 64 × 16 (`prlimit --nproc`: every jail runs under the same account) | `Jail` |
| Container | 2560 MB, 2 CPUs, `pids_limit: 3072` (gVisor adds about two host pids per jailed process) | `compose.yaml` |
| Address space per process | 512 MB (enough for numpy, pandas, matplotlib) | `Jail` |
| PHP server workers | 6 (`PHP_CLI_SERVER_WORKERS`): one per harness worker, plus the healthcheck and session stops | `sandbox/Dockerfile` |
| One request in the jail | 80 s, lock waits included, under the worker's 90 s HTTP timeout | `Jail::REQUEST_SECONDS`, `framework.yaml` |

Locks, in the sandbox's tmpfs: **one per conversation** (`<conversation>.lock`, around its commands) and **one for the
whole sandbox** (`/tmp/jail.lock`, around starting and stopping a jail). Commands of different conversations therefore
run in parallel; only jail starts and stops are serialized. A command without a conversation holds the sandbox lock for
its whole duration (rare).

The sizing assumes 4 jails at work at once. Beyond 4 workers or 16 conversations active within 10 minutes: raise
`MAX_SESSIONS` with the process budget, `mem_limit` and `pids_limit` together, or split into several sandboxes with each
conversation routed to its own (a session is disposable: restarted, the model is told). A fork bomb can reach the
shared 1024 before the per-jail guard kills it, briefly blocking forks in other jails. See
[technical debt](../technical-debt.md).

## Shared state

- **PostgreSQL** holds everything durable and the Messenger queue. The site, the workers and the console write
  concurrently; nothing there limits the number of workers.
- **Valkey** is shared by the site, every worker and the console: cache pools (`turns.cache` takes up to five writes a
  second per running turn), the rate-limiter states and every lock. One instance, `maxmemory 192mb`, `noeviction`, no
  persistence: a full Valkey refuses writes (locks included) instead of evicting. `maps.cache` is the only pool that
  grows with use, which is why its maps expire after a day. A restart drops partial texts and held locks; the `turn`
  table alone decides who runs a turn ([back.md](back.md#valkey-cache-pools-and-locks)).
- **Mercure** is built into `php`, with no history: one hub per web node. Several web nodes would need an external hub.
- **Sessions** are files in `var/sessions/`, and user files live in the local `workspace/`: both tie the site to one
  node.

## OpenRouter rate limit

Nothing tells the limit before a 429, so the first 429 teaches it (`X-RateLimit-Limit`, else its message), kept a day per
model in `ratelimits.cache`. Since that pool is in Valkey, **every process shares the limit**: each later call waits for
its slot in a token bucket (burst = limit / 10), a 429 is waited out and the call sent again (3 times at most; a wait
over 120 s, a daily cap, is not waited). Adding workers does not add OpenRouter capacity. An eval trial still refused is
queued again a minute later, then the series stops. Details: [connectors](../connectors.md).

Wikimedia is spaced the same way, one bucket for the whole harness (limiter `wikimedia`, burst 5 then 2 a second).

## Memory

Every container has a memory cap and no swap (`memswap_limit` = `mem_limit`), so a runaway container is killed alone
instead of freezing the host. The caps come from the shell environment, never from `.env.local`:

| Container | Variable | Default | Notes |
|---|---|---|---|
| `php` | `PHP_MEM_LIMIT` | 2 GB | FrankenPHP, plus QA runs (PHPStan, PHPUnit) |
| `worker` | `WORKER_MEM_LIMIT` | 1 GB, per replica | keep `memory_limit` (896M) and `--memory-limit` (768M) below it, in that order |
| `sandbox` | none | 2560 MB | sized for 4 working jails |
| `postgres` | `POSTGRES_MEM_LIMIT` | 512 MB | |
| `valkey` | `VALKEY_MEM_LIMIT` | 256 MB | above its 192 MB `maxmemory` |
| `ollama` | `OLLAMA_MEM_LIMIT` | 12 GB | memory-mapped weights on top of VRAM; a bigger model needs more; holds only with `LLAMA_ARG_NO_HOST` (debt M3), and `oom_score_adj: 1000` |

## Known limits

- One worker by default; four at most without resizing the sandbox.
- One web node (hub, sessions, files).
- Sandbox process and session budgets shared by every jail; limits by rlimits, not cgroups (gVisor delegates none).
- The OpenRouter rate limit is learned per model after a first 429.

Each one, with when to act and how to verify: [technical debt](../technical-debt.md).
