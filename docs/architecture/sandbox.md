# Sandbox and workspace

Read before touching `sandbox/`, `src/Sandbox/`, `src/Workspace/`, the `sandbox` service in `compose.yaml`, or anything
that resolves a path chosen by the model. How the model types commands and what it reads back is in
[run-command.md](../run-command.md); how far the jails scale is in [scalability.md](scalability.md).

## Purpose

The model writes bash command lines and picks paths: nothing it writes is trusted. Its commands run only in the
`sandbox` container, each conversation in its own bubblewrap jail with a persistent bash session. Defence in depth, each
layer assuming the one before may give way:

| Layer | What it prevents | Where |
|---|---|---|
| Shape of the request | A free-form account or conversation, an oversized command, a limit raised | `sandbox/server.php` |
| Caller token | Any caller but `php` and `worker` | `sandbox/server.php`, secret `sandbox_token` |
| Mount namespace of the jail | Reading another account, another conversation, the application's code; writing outside `scratch/` (`Read-only file system`) | `src/Sandbox/Jail.php` |
| The command's seccomp filter | Creating a symlink, a nested jail, a mount | `src/Sandbox/JailFilter.php` |
| rlimits and the process watch | Memory, CPU, file size; fork bombs (64 processes per jail, 1024 for the sandbox) | `Jail` |
| Quota of `scratch/` | Filling the host's disk (archive bomb, `yes > f`) | `Jail` |
| Cleaned output | Host paths and the conversation UUID (visible e.g. in `/proc/self/mountinfo`) | `sandbox/server.php` |
| gVisor (`runtime: runsc`) | System calls reaching the host kernel | `compose.yaml` |
| `internal` network, `--unshare-all` | Internet, Ollama, the database; no network at all inside a jail | `compose.yaml`, `Jail` |
| Container | `read_only`, `cap_drop: ALL`, `no-new-privileges`, 2.5 GB, `pids_limit` 3072, 2 CPUs, `init: true` | `compose.yaml` |
| Container seccomp profile | Docker's default plus `clone`, `unshare`, `mount`, `umount2`, `pivot_root` (what bwrap needs without `CAP_SYS_ADMIN`); the command loses them again through its own filter | `sandbox/seccomp.json` |

Paths are the model's own business inside the jail: the mount namespace is the boundary, not a path check. `PathGuard`
confines the files panel only (see "PathGuard").

## The container

- Image `harness-sandbox`, built from `sandbox/Dockerfile` (`php:8.6.0-cli-alpine3.24`, pinned like every image), runs
  as `user` (UID/GID from the build args `UID`/`GID`, default 1000, so that files in `workspace/` belong to the host
  user), home `/work`.
- Served by PHP's built-in server: `php -S 0.0.0.0:8080 … /srv/sandbox/server.php`, `PHP_CLI_SERVER_WORKERS=6`. Each
  request runs `server.php` afresh: nothing is kept in PHP between requests, and a worker is held for the whole request,
  lock waits included.
- Runtime `runsc` (gVisor, required on the host), network `sandbox` only (`internal: true`: no route out; only `php` and
  `worker` are also attached to it), no published port, no `env_file` nor `environment`.
- Its one secret is `sandbox_token` (`/run/secrets/sandbox_token`), the bearer token it asks of every caller. No jail
  mounts `/run` (`Jail::SYSTEM` binds `/usr`, `/bin`, `/sbin`, `/lib`, `/etc` only), so the model never reads it.
- `read_only: true` with a 256 MB tmpfs on `/tmp` (locks and session files only; each jail mounts its own `/tmp`).
- `init: true` reaps what the jails leave behind: `php -S` as PID 1 does not, and zombies pile up until nothing can fork.
- `pids_limit: 3072` counts host processes: gVisor's systrap platform adds about 2 host pids per jailed process, in a
  pool that never shrinks until the container restarts. Over the limit the whole sandbox dies and restarts silently:
  keep it above about 2 × 1024 plus a margin.

### Mounts

| Host | Container | Mode |
|---|---|---|
| `./workspace` | `/workspace` | rw (each jail sees one account; only its `scratch/` is writable) |
| `./sandbox` | `/srv/sandbox` | ro |
| `./src/Workspace` | `/srv/app/Workspace` | ro |
| `./src/Sandbox` | `/srv/app/Sandbox` | ro |
| `./library` | `/srv/library` | ro (the documents shipped with Ernest) |

**Directories only, never single files**: a single-file bind mount keeps the inode it was given, and an editor or
`sed -i` that replaces the file leaves the sandbox on the old version without warning.

### Code loaded without `vendor/`

`server.php` and `watch.php` load `App\Sandbox\*` and `App\Workspace\*` through `sandbox/autoload.php` (one
`spl_autoload_register`) from `/srv/app/`, no Composer. That code must stay **plain PHP**: no `mb_*` (no mbstring in the image), no intl, no `use Symfony\…`,
`Doctrine\…` nor `Psr\…`, only `App\Sandbox\*` and `App\Workspace\Path*`. Guarded by `SandboxClassesArePureTest`. A new
class used by the sandbox goes under `src/Sandbox/` (or `src/Workspace/Path*`); anything else is not mounted, which is an
HTTP 500 "Internal error of the sandbox.". This is also why `src/Sandbox/` and `PathGuard` use native file functions
rather than symfony/filesystem.

## HTTP API (`sandbox/server.php`)

Every route but `GET /health` needs `Authorization: Bearer <token>`: 401 without it, 503 if the sandbox has no token
file. The `sandbox.client` scoped client (`config/packages/framework.yaml`, `SANDBOX_URL`, `auth_bearer` from
`SANDBOX_TOKEN_FILE`, `timeout` = `max_duration` = 90 s) sends it.

| Route | Body | Answer |
|---|---|---|
| `GET /health` | | `{"status": "ok"}` (healthcheck) |
| `POST /bash` | `root`, `conversation`, `command`, `timezone?`, `timeout?`, `quota_bytes?`, `session?`, `library?` | the result below |
| `POST /session/stop` | `conversation`, `interrupt?` | `{"stopped": bool}` |
| anything else | | 404 |

`POST /bash` fields, each checked for its shape (the caller is trusted, but a free-form root or conversation would be an
escape):

| Field | Value |
|---|---|
| `root` | `users/<digits>` or `_shared` (relative to `/workspace`) |
| `conversation` | a lowercase UUID, or `null` (no `scratch/`, nothing writable, no session) |
| `command` | 1 to 10 000 bytes, not blank, no NUL byte |
| `timezone` | a known identifier, `UTC` by default (the jail's `TZ`) |
| `timeout`, `quota_bytes` | optional, may only lower 30 s and 500 MB |
| `session` | `false` by default; `true` needs a conversation (`Jail::runInSession()`, else `Jail::run()`) |
| `library` | `_library`, `_shared/conversations/<uuid>-library` or `null` (no `/library/admin`) |

The answer: `exit_code`, `stdout`, `stderr`, `truncated`, `timed_out`, `quota_stopped`, `processes_stopped`,
`scratch_bytes`, `quota_bytes`, `quota_exceeded`, `writes_blocked`, `session` (`started`, `continued`, `restarted` or
`null`), `session_ended` (the shell is gone after this command). Errors are `{"error": "…"}`, the message in English for
the logs: 400 for a refused request, 503 when the sandbox is busy (`JailBusy`), 500 for an internal error (logged by
`php -S`). The sandbox speaks no language: an error the model can act on also carries a `code` (`busy`, `full`,
`command_invalid`, `workdir_invalid`; `JailBusy::$reason`, `JailRefusal::$reason`) that the worker tells it in the
turn's language.

Before answering, `server.php` cleans both streams: the account's host directory becomes `.` (or disappears before a
`/`), `conversations/<uuid>` becomes `scratch`, and **NUL bytes become U+FFFD** (a binary file read with `cat`, `find
-print0`: PostgreSQL refuses NUL in the stored history), like the invalid UTF-8 that `json_encode` substitutes.

`php -S` has its own time limit (30 s without a `php.ini`): `server.php` raises it to `Jail::REQUEST_SECONDS` + 5 s, or
a command reaching its own 30 s would die with an HTML fatal error the worker reads as "the sandbox does not answer".

`POST /session/stop` (`Tool\SandboxSessions`: `stop()` at the end of each eval trial and from `ConversationDeleter`,
`interrupt()` from `RunCommand` when the user stops the turn) takes the conversation's lock, so it waits for that
conversation's running command, and answers 503 after 40 s. With `interrupt: true` it kills the jail at once without any
lock; the running command's own request sees its shell die and answers immediately with `session_ended`. A failure is
logged on the `agent` channel, never thrown: the idle stop ends the shell anyway.

Manual call, from the `php` container (the sandbox has no published port):

```bash
docker compose exec -T php sh -c 'curl -s -X POST http://sandbox:8080/bash \
  -H "Authorization: Bearer $(cat /run/secrets/sandbox_token)" \
  -d "{\"root\":\"_shared\",\"conversation\":null,\"command\":\"ls -la\"}"'
```

On a fresh clone `root: "_shared"` answers 400 "Workspace not found." until `workspace/_shared/` exists (created on
first use, e.g. by `agent:chat` without `--user`). A session opened by hand (`"session": true`) lives 10 minutes; `exit`
ends it at once.

## The jail (`Jail`)

`bwrap --unshare-all --die-with-parent --new-session`, started through `prlimit`, with:

- `/usr`, `/bin`, `/sbin`, `/lib`, `/etc` read-only, a fresh `/proc`, a fresh `/dev` remounted read-only (its devices
  still work) with a 16 MB tmpfs on `/dev/shm` (Python's `multiprocessing` keeps its locks there), a 64 MB tmpfs on
  `/tmp`;
- the **account bound whole** at `/work` (`Jail::HOME`): a file added, removed or replaced in the account shows at once
  without restarting the session; a link inside it stays a link, resolved in the jail where only the account is mounted;
- the **library** read-only, outside the account: `/library/ernest` (shipped, `/srv/library`) and `/library/admin` (the
  request's `library`), each folder in one bind, so a document added shows at once; a missing one is left out;
- an empty read-only 4 KB tmpfs over `/work/conversations` (the other conversations' work directories), mounted before
  `scratch/` so that nothing leads there; the jail therefore sees an empty `conversations/` (tests expect it in `ls -A`);
- the conversation's work directory bound over `/work/scratch` (the mount point is an empty `scratch` directory that
  `prepareAccount()` leaves at the top of the account; the files panel hides that name and refuses to create it);
- then `/work` and the jail's root remounted read-only (not recursively: hence the tmpfs's own remount). bwrap makes the
  root and `/dev` as tmpfs without a size: writable, a file there would escape the quota, never reach the user and
  could fill the container's memory;
- `--chdir /work`, `--clearenv` and an ordinary environment: `PATH`, `HOME=/work`, `USER`/`LOGNAME=user`, `SHELL=/bin/bash`,
  `LANG`/`LC_ALL=C.UTF-8`, `TZ` (the account's timezone), `TMPDIR=/tmp`, `TERM=dumb`, `PAGER=cat`, plus what the Python packages need:
  `PYTHONDONTWRITEBYTECODE=1`, `OPENBLAS_NUM_THREADS=1` (numpy hangs at import otherwise), `MPLCONFIGDIR=/tmp`,
  `MPLBACKEND=Agg`, `XDG_CACHE_HOME=/tmp` (fontconfig warned under every chart otherwise).

bwrap gets its arguments and the seccomp program through pipes (`--args 3 --seccomp 4`), so the account and UUID are not
in `ps`, and reports through `--json-status-fd 5` (the jail's pid namespace, then its exit code). `CommandRunner` starts
processes with an argv (`proc_open`, never a shell on the PHP side), extra input descriptors, non-blocking reads, a
timeout, an output cap and a periodic watch.

`prepareAccount()` refuses (400) a `conversations` or `scratch` entry that is a link or not a directory, and creates the
work directory on first use (as `Workspace` does on the worker side).

### Seccomp filter of the command (`JailFilter`)

Classic BPF for x86_64 (any other architecture, and the x32 ABI, is killed), installed by bwrap on the command only,
once the jail is built: EPERM for symlink creation, namespace and mount calls and `clone` with namespace flags; `clone3`
answers ENOSYS (its flags are out of the filter's reach; libc falls back to `clone`). Symlinks are forbidden because a
link planted in `scratch/` leads nowhere inside the jail but would be followed by the application from the host side
(download, "keep in my files", the Wikipedia file written by the worker).

### Limits

| Limit | Value | Where |
|---|---|---|
| Wall time of a command | 30 s | `Jail::MAX_TIMEOUT` |
| CPU time | `prlimit --cpu`: 30 s per command without a session; in a session the soft limit is raised before each command to the shell's used CPU + 30 s, hard limit 300 s for the shell's whole life | `Jail::SESSION_CPU_SECONDS`, `SESSION_LOOP` |
| Address space | 512 MB per process (the least that imports numpy, pandas and matplotlib) | `prlimit --as`, `Jail::$memoryBytes` |
| File size | 100 MB, set **inside** the jail (`--fsize=0` before bwrap kills bwrap itself with SIGXFSZ); SIGXFSZ ignored by the shell | `prlimit --fsize` |
| Processes | 64 per jail, counted in its process tree every 0.1 s during a command (over: killed, `processes_stopped`); 1024 for the whole sandbox | `Jail::MAX_PROCESSES`, `prlimit --nproc` |
| Jail `/tmp` | 64 MB tmpfs | `Jail::$tmpBytes` |
| Jail `/dev/shm` | 16 MB tmpfs | `Jail::$shmBytes` |
| Raw output | 100 000 bytes (over: killed, `truncated`) | `Jail::$maxOutputBytes` |
| `scratch/` quota | 500 MB, counted before, every 0.5 s during and after each command (over: killed, `quota_stopped`); the next commands run with a file size limit of 0 (`File too large`), `rm` still works. Between a session's commands, its `SessionWatch` kills it once over the quota and still growing by 16 MB | `Jail::MAX_QUOTA`, `SessionWatch::GROWTH_BYTES` |
| Live sessions | 16; a new one stops the least recently used idle session, 503 if all 16 are running a command | `Jail::MAX_SESSIONS` |
| Idle session | stopped after 10 minutes | `Jail::SESSION_IDLE_SECONDS` |
| One request | 80 s, lock waits, start (5 s), command and stop (5 s) together; past it, 503 at once | `Jail::REQUEST_SECONDS` |
| Worker → sandbox HTTP | 90 s (`timeout` and `max_duration`), a net if the container stops answering | `sandbox.client` |

Notes on these limits:

- **`prlimit --nproc` counts every process of the account**, not of the jail: all jails and `php -S` run as `user`.
  Hence 1024 for all (64 × 16) and a per-jail count of its own process tree (parents read in `/proc/*/stat`, starting
  from the `child-pid` of bwrap's status). A fork bomb still fills the 1024 before the watch kills it, and gVisor takes
  a few seconds to tear it down: meanwhile other jails cannot fork.
- **The quota is polled, not enforced by the filesystem**: one command can overshoot it by what it writes in half a
  second, once. A background job (`cmd &`) keeps writing once its command has answered: each session has a watch of
  its own (`App\Sandbox\SessionWatch`, `sandbox/watch.php`, started with it outside the jail, detached), which reads
  `scratch/` every 2 s and kills the session once it is over the quota and has grown by more than 16 MB since (not as
  soon as it is over: the model must be able to delete files in it). The next command says so (`quota_stopped` if one
  was running, else `session: restarted`). Each count walks `scratch/` (a cost proportional to its number of files); every entry counts at least
  one 4 KB block, and an unreadable directory counts as over quota.
- **An rlimit cannot exclude the shell**: what a command starts inherits about 30 s of CPU, and a command may raise its
  own soft limit up to 300 s.

## The persistent session (`Jail::runInSession()`)

One bash per conversation, kept between commands like a terminal window (`cd`, variables and functions persist).
`RunCommand` always asks for it when there is a conversation; `Jail::run()` (one jail per command, under the sandbox's
lock from start to end) serves calls without a conversation and the application's own commands (`pdfinfo` by
`Attachment\PdfPages`, which counts a joined PDF's pages without parsing it in `php`).

- **Start**: under the sandbox's lock, detached (`setsid -f`), until the shell prints its ready marker. bwrap's
  `--json-status-fd` cannot tell that the jail is ready (its first line comes right after the `clone`, before the jail
  is set up), and jails started together sometimes fail to set up their network namespace under gVisor: starts are
  serialized.
- **A command**: written to the session's FIFO as `nonce NUL command NUL`; the shell (`SESSION_LOOP`) raises its CPU
  soft limit, runs it with `eval` in the same shell, stdin closed (a command reading stdin would swallow the next one),
  then prints a marker with the nonce and the exit code. Output goes through pipes to a `cat` outside the jail (a file
  size limit of 0 would block the output itself). The jail is watched during the command: processes every 0.1 s, the
  quota every 0.5 s.
- **State lives on the container's tmpfs only**: `/tmp/sessions/<conversation>/{in, out, err, pid, arguments, status,
  used, quota, stopped}`, the lock `/tmp/sessions/<conversation>.lock`, the marker `/tmp/sessions/<conversation>.seen`, and
  `/tmp/jail.lock`. Nothing about a session is in the database; a sandbox restart loses every session and the next
  command starts a new one.
- **Restarted** (`session: "restarted"`, else `started` for a first start) when none is alive or bwrap's arguments
  changed: the `arguments` file holds the arguments plus the device and inode of each bind source, since a bind mount
  holds the inode it was given (another timezone, the account's folder or the work directory deleted and created again).
- **Ended during the command** (`session_ended`, exit code -1, or the shell's own after `exit`): timeout, output over
  100 KB, quota, too many processes, or a dead shell. The outer bwrap is killed under the sandbox's lock (without it
  past `STOP_SECONDS`) and the session's files are removed.
- **Stopped while idle or to make room**: every command, when the sandbox's lock is free, stops the sessions idle for
  10 minutes; a 17th session stops the least recently used idle one (`used` file, to the microsecond).

### How the model is told

`RunCommand` turns the answer into notes the model reads, in the turn's language (see
[run-command.md](../run-command.md)):
`restarted` adds "new bash session: current directory and variables reset" before the output; `session_ended` adds
"the bash session was stopped: the next command starts from scratch" after it. A session stopped while idle or to make
room is detected through the `.seen` marker: touched by each command that does not end the session, removed when one
does and by `POST /session/stop`, swept after a day. A start where the marker exists answers `restarted`. Past a day
without a command, or after a sandbox restart (the tmpfs is lost), the new start is silent (`started`).

## Locks

Two `flock` locks, polled every 50 ms, each wait bounded by what remains of the request's 80 s (at most 40 s), then
`JailBusy` → 503 with the code `busy`:

| Lock | Held around | Order |
|---|---|---|
| `/tmp/sessions/<conversation>.lock` | A command sent to the conversation's session; `/session/stop` without `interrupt` | always first |
| `/tmp/jail.lock` | Starting or stopping a jail; a whole `Jail::run()` | second |

Commands of different conversations run side by side; one conversation's commands run in order; starts wait for each
other.

- **Never take a lock twice in one request**: `flock` locks belong to an open file description, so a second `fopen` +
  `flock` of the same file in the same process waits for itself. `stopSession()` takes none (its callers hold them),
  `stopUnderLock()` takes the sandbox's.
- **The session's FIFO is opened read-write** (`fopen($directory.'/in', 'r+')`): a write-only open waits for a
  reader, forever if the jail died just before (an interruption, `SessionWatch`), holding the conversation's lock.
- **Lock files are opened close-on-exec** (`fopen($file, 'ce')` in `Jail::tryLock()`): otherwise every `proc_open`
  started under a lock passes the descriptor to the jail, where the model's shell could `flock` it and block every jail
  start. Any new descriptor opened before a `proc_open` needs `e` too. Guarded by
  `SessionTest::testTheJailInheritsNoDescriptorOfTheSandbox`.
- **Never read `/proc/*/ns/*` in the sandbox**: under gVisor, a `readlink` of a pid namespace being torn down (a jail
  ending, a fork bomb killed) panics the sentry and the whole sandbox dies silently, every session with it. The process
  watch reads `/proc/*/stat` only.

## Workspace layout on disk

`WORKSPACE_DIR` (`./workspace` on the host, `/workspace` in the sandbox):

```text
workspace/
├── users/<id>/                 an account's files (the jail's /work, read-only)
│   ├── conversations/<uuid>/   a conversation's work directory, the model's scratch/, deleted with it
│   ├── scratch/                empty mount point of the alias, hidden by the files panel
│   └── …                       the user's own files and folders
├── _library/                   the admins' reference documents (the jail's /library/admin, read-only)
└── _shared/                    same layout, for a turn without an account (console without --user)
```

- `Workspace` (worker and `php` side): `directoryOf()`, `conversationDirectoryOf()`, `root()` and `workDirectory()`
  (created on first use), `relativeRoot()` (`users/10`, `_shared`: what the sandbox receives), `guardFor()`,
  `scopeGuard()`, `accountGuard()`.
- `WorkspaceScope`: the current account and conversation, set and reset by `AgentTurnHandler` / `agent:chat`
  (`ResetInterface` as a safety net).
- **The model never sees the conversation UUID**: its work directory is bound as `scratch/`, and `server.php` rewrites
  ids in the output. Files joined to a message in the composer are stored in `scratch/` too, so the model reaches them
  with its commands (see [run-command.md](../run-command.md)).

## The library

Reference documents the model reads and never writes (`Workspace\Library`, admin section "Library", `/admin/library`):

| Shelf (`LibraryShelf`) | On the disk | In the jail | Changed by |
|---|---|---|---|
| `Ernest` | `library/` in the repository (in the production image too) | `/library/ernest` | a commit only |
| `Admin` | `workspace/_library/` | `/library/admin` | the admins, in the file manager |

- **The model is told the file names only**, with every call (`Context\LibraryContextInputProcessor`, `context.library`):
  every path, or past `Library::MAX_LINES` (60) the first-level folders with their number of files. An empty library
  adds nothing. Clear names matter: they are all the model has to decide to open a document.
- **Not secret**: users have no page for it, but the agent may quote it. Never put a password or personal data there.
- **The shipped shelf is read-only in `WorkspaceFiles`** (`FileScope::readOnly()`), not only in the page. The admins'
  shelf may change during a turn (some account is always at work): a command may then find a document gone.
- **A turn without an account never sees the admins' shelf** (evals, `agent:chat` without `--user`): an eval's result
  does not depend on the installation. A trial gets its own with the `library_from` phrase, in
  `_shared/conversations/<uuid>-library`, deleted with it.
- To ship a document: add it under `library/`, in text (Markdown), with a name that says its subject; run the evals.

## PathGuard and the files panel

`Workspace\PathGuard` (plain PHP) confines the files panel (`WorkspaceFiles`, in `php`: list, upload, download, new
folder, rename, move, keep, delete, zip), never the model:

- `resolve()`: no `../`, no link out, no other conversation; `scratch/` is the alias of the conversation's work
  directory, and does not exist outside a conversation.
- `resolveDirectory()`: a place or a visible folder inside one, reached without any link (what is opened, uploaded
  into, moved into).
- `resolveEntry()`: a visible file or folder reached without any link, never a place nor `conversations/` (what rename,
  move, keep and delete may change); `resolveFile()` is its files-only form.
- `relative()`, `placeOf()`, `isPlace()`; constants `CONVERSATIONS` and `SCRATCH`, shared with `Jail` and `server.php`.

Paths are never trimmed ("a.txt " is another file than "a.txt"); the listing shows regular files and folders only (no
link, hidden entry, FIFO nor socket); `conversations/` and `scratch/` are hidden at the account's root only (a
`photos/scratch` folder is the user's); an unreadable file is left out of a zip.

**Mount points are checked then bound by path** (`scratch/`, `conversations/` in `prepareAccount()`): one swapped for a
link in between would be resolved inside the jail, `conversations/` already covered. Keep binding the account whole:
listing its entries one by one would restart every session at each change of the account. Known limitations of this
domain are listed in [technical-debt.md](../technical-debt.md).

## The image

`sandbox/Dockerfile`, an ordinary Linux box so that the model uses what it already knows:

- GNU coreutils, grep, findutils, sed, gawk, diffutils, file, patch, util-linux-misc (`column`, `prlimit`), bash, less;
- archives: libarchive-tools (`bsdtar`: zip, tar, 7z, rar), zip, 7zip; PDF: poppler-utils (`pdftotext`, `pdfinfo`);
- jq, sqlite3, tzdata, php (the image's CLI), python3;
- bubblewrap;
- no network client (no curl, no Composer, no pip).

**Python packages** are Alpine `py3-*` packages: numpy, pandas, matplotlib, openpyxl, pypdf, pillow, shapely, reportlab,
beautifulsoup4, chardet, dateutil, defusedxml (odfpy's dependency). **odfpy** (OpenDocument, pandas' `.ods` reader) is
the only package from pip: version and SHA-256 pinned (`--require-hashes --no-deps`), installed with a virtual `.pip`
package set that is deleted afterwards, so pip is not in the image. The jail has no network: what is in the image is all
there is, and the system prompt forbids `pip`.

**Adding a package**:

1. Its Alpine `py3-*` package in `sandbox/Dockerfile` (pip only when Alpine lacks it, version and hash pinned, pip
   removed afterwards, like odfpy).
2. The list in the system prompt (`agent.assistant.system`, `prompts` domain, en + fr).
3. An import (and a real use) in `PythonPackagesTest`.
4. `evals/documents.feature` before and after (see [evals.md](../evals.md)); check it still imports under the 512 MB
   address-space limit.

**`sandbox/bin/wikipedia`** (copied to `/usr/local/bin`) is the only script of ours in the jail: it never fetches
anything, it prints how to write a `wikipedia "Title"` call (exit code 2) when the application did not read the call
itself. No other helper scripts: the model does everything in plain bash, and a helper comes back only when the evals
show it is needed.

## Changing the sandbox

| Change | Action |
|---|---|
| `sandbox/server.php`, `src/Sandbox/`, `src/Workspace/Path*` | live in the sandbox (mounted, read at each request) |
| `src/Tool/`, `src/Terminal/`, `src/Wikipedia/`, `src/Workspace/` | `docker compose restart worker` (no running turn: see AGENTS.md, Traps) |
| `sandbox/Dockerfile`, `sandbox/seccomp.json`, the `sandbox` service | `docker compose build sandbox` and/or `docker compose up -d --no-deps sandbox`, only when asked; recreate `sandbox-test` too |

Images are pinned: upgrading `php:…-cli-alpine…` is a new tag, `docker compose build --pull sandbox`, then the sandbox
tests.

## Tests

| Test | What | Where it runs |
|---|---|---|
| `tests/Sandbox/JailTest.php` | bwrap arguments (account bound whole, `conversations/` covered before `scratch/`, read-only at the end), a lock wait bounded by the request's deadline | anywhere (plain PHP) |
| `tests/Sandbox/JailFilterTest.php` | seccomp verdicts (a small BPF interpreter) | anywhere |
| `tests/Sandbox/CommandRunnerTest.php` | no shell, timeout, truncation, extra inputs, watch | anywhere |
| `tests/Sandbox/SandboxClassesArePureTest.php` | purity of every file the sandbox can autoload | anywhere |
| `tests/Workspace/WorkspaceTest.php`, `PathGuardTest.php` | per-account and per-conversation isolation, links, hidden entries, places, names never trimmed | anywhere (temporary directory) |
| `tests/Sandbox/Server/*Test.php` (`#[Group('sandbox')]`, base `SandboxTestCase`) | the real jail over HTTP: `IsolationTest`, `ToolsTest`, `LimitsTest`, `QuotaTest`, `SessionTest`, `LongCommandTest`, `PythonPackagesTest`, `ConcurrencyTest`, `SessionCapTest`, `RequestsTest` | `php` container only, against `sandbox-test`; skipped when unreachable |

The integration tests run against **`sandbox-test`** (`compose.override.yaml`, profile `sandbox-test`): the same image,
jail and limits as `sandbox` (`extends`), but its `/workspace` is `var/test/sandbox-workspace`, never the real
`workspace/`. That bind mount is never created by Docker (`create_host_path: false`): it would belong to root and the
tests could not write their fake accounts.

```bash
mkdir -p var/test/sandbox-workspace && docker compose --profile sandbox-test up -d sandbox-test
docker compose exec -T php vendor/bin/paratest --processes=6 --group sandbox
docker compose --profile sandbox-test stop sandbox-test
```

- "Skipped" means the sandbox was not reached: it proves nothing.
- Each test draws its own fake accounts (`users/9` + 9 digits) and conversation ids, deleted afterwards, and stops its
  sessions in `tearDown()`. `SandboxTestCase` sends the bearer token read from `SANDBOX_TOKEN_FILE`.
- ParaTest runs classes side by side, as conversations run; every test holds a shared lock (symfony/lock `FlockStore`,
  resource `harness-sandbox-tests`), and `EXCLUSIVE` classes hold it alone: `SessionCapTest` (it fills the sandbox) and
  `ConcurrencyTest` (it measures durations).
- `composer qa:quick` skips these tests; run `composer qa` when a sandbox path changed (see [testing.md](../testing.md)).
