# AGENTS.md

Entry point for coding agents and contributors. Ernest is a self-hosted AI assistant that works in a sandboxed bash
terminal: Symfony 8.2 + symfony/ai, FrankenPHP (PHP 8.6, worker mode), Messenger, Mercure, Symfony UX, PostgreSQL,
Valkey, models through OpenRouter or a local Ollama, and a gVisor sandbox.

This file holds the rules, one line each, so that decisions are not re-litigated and traps are not repeated. How
things work lives in `docs/`: **read the relevant document before touching its domain** (index at the bottom).

## Start of session

- Read `docs/technical-debt.md` (known compromises, with IDs) and the document of the domain you will touch.
- Everything runs in Docker: `docker compose exec -T php <command>` (`-T`: no TTY, works from hooks and agents). Never
  `docker compose up/down/build` without being asked; the only routine restart is `docker compose restart worker` after a
  code change, under the conditions in "Traps".

## Working method

- **Submit architecture choices before coding**: options, trade-offs, recommendation first. If something is ambiguous
  or may break existing behaviour, ask instead of deciding.
- **A feature is done when it has tests that exercise it the way a caller would** (HTTP request for a controller,
  service call for a service, the real sandbox for sandbox code), not "it didn't throw".
- **Then a real run** (browser or `agent:chat`) with synthetic data and `*@example.test` accounts, deleted afterwards.
- **Mobile first**: every front change is designed for a phone first (375 px), then tablet (768) and desktop (1280);
  base styles for a phone, `min-width` queries to enhance (never a `max-width` override); its real run checks the three
  widths (no horizontal scroll, touch targets, nothing shown on hover only).
- **Every front change goes through Modern Web Guidance** (`npx -y modern-web-guidance@latest search|retrieve`): before
  coding, search and retrieve the guides of the pattern touched and of its discipline (`accessibility`, `forms`,
  `color`, `performance`, `security`…), then check the change against them. Browser policy: Baseline Widely available,
  newer features only with the guide's fallback. The rules of this file win over a guide: what they forbid is set aside,
  never half-applied. A defect of a theme, of Bootstrap or of another library that could only be fixed by patching or
  working around it is out of scope; a defect of our own use or configuration of a library is ours. `legacy-scan` skips
  `.twig` (copy templates as `.html` to scan them).
- **Debt register updated in the same change** that introduces or resolves a compromise (see "Technical debt").
- **An upgrade reads every change of the versions it skips**, whatever is upgraded (PHP package, JS asset, Docker
  image, model): CHANGELOG, UPGRADE and release notes, exhaustively, not only the BC breaks. Then list what our code can
  now simplify or improve (a new attribute or option replacing hand-written code, an upstream fix making a workaround
  or a debt entry obsolete, a new test helper) and propose it before applying.
- **Docs checked at the end of every change, on top of QA**: grep `AGENTS.md`, `docs/` and `README.md` for what the
  change touched (class, command, option, limit, route) and fix what became wrong, in the same change.
- **No backward compatibility until 1.0**: change formats, metadata markers and schemas freely; never write code that
  reads the old ones, drop outdated data instead of migrating it (the README warns that an update may lose data).
  Schema changes still go through Doctrine migrations; ask before deleting data that may be kept.
- **Commit only when asked.** Run `composer qa` before a commit (`qa:quick` skips the ~40 s sandbox tests when no
  sandbox path changed); CI runs it on every push. Details: `docs/testing.md`.

## Code reuse

- **Search before coding**: before writing a feature, look for code that already does the same thing or nearly
  (class, service, interface, template) and reuse or extend it rather than creating another. The framework first: an
  existing component or mechanism beats hand-written code.
- **Rule of three**: the second time a need comes back (same shape of code, same kind of tool or feature), say so. The
  third time, propose to factor it: a common interface, a registry, a factory, a strategy, a shared template…
- **Propose before imposing**: when a pattern seems useful, name it, say in one sentence why (what it avoids
  duplicating, what it makes easier to add), and wait for agreement before restructuring existing code. New code that
  follows a pattern already in place applies it directly.
- **No over-engineering**: no abstraction for a single case nor for a need that is only imagined.
- **Keep a trace**: every abstraction created (interface, registry, pattern) is recorded in this file or in the domain
  document, with how to add a new case, so that it is reused rather than recreated.
- **Review in passing**: when a task touches several implementations of the same kind that share no interface, say so
  (with what factoring them would cost), even if not asked.

## Rules

### Naming and languages

- **The application is called Ernest** in everything people see (`app.name`, interface and admin texts, the
  assistant's own name in the system prompt); "harness" stays the name of the code, the Docker images, the translation
  keys and of the model-facing notes of the `prompts` domain (`[Note du harness : …]`): changing those changes model
  behaviour (evals first).
- **Code, comments, docblocks, logs, exceptions, test names and documentation are in English.**
- **Everything users and the model read goes through the translation files** (`translations/*.xlf`, ICU XLIFF, en + fr,
  more languages possible): interface texts, system prompt, retries, injected context, tool descriptions and tool and
  sandbox messages; never a hard-coded string in a template, a form or a flash. The agent speaks the account's locale
  (`LocaleSwitcher::runWithLocale`). Changing a model-facing text changes model behaviour: run the evals.
- **A tool's description and its parameters' are `prompts` keys**, translated per turn by `Tool\TranslatedToolbox`
  (decorates every toolbox); **the sandbox speaks no language**: an error the model can act on carries a `code`, a
  message a marker, and the worker translates them (`RunCommand`). Details: `docs/run-command.md`.

### Models and connectors

- **symfony/ai (Platform + Agent + Bundle), never a vendor SDK**: changing provider = changing bridge, not code.
- **One ai.yaml agent per connector type** (`open_router`, `ollama`; `ConnectorType::agent()`), never one per model;
  **one interface and one tool set for every model**. Details: `docs/connectors.md`.
- **A voice connector (speech, transcription) is never a conversation's, an account's or an eval's model**
  (`ConnectorRepository::ordered()`/`findByKey()` return chat connectors only). Details: `docs/voice.md`.
- **The connector a model is called through comes from `ModelSelection::connectorFor()`**, never written again.
- **Model call costs are OpenRouter's exact `usage.cost`**, read through symfony/ai's `ResultEvent`
  (`OpenRouterBillingListener`), never by patching the bridge; recorded in `model_call` with plain ids.
- **The context is counted from the provider's figures** (`TokenCalibration`), never a fixed per-model ratio in config.
- **Every OpenRouter agent call asks for the prompt cache**, for every model, never a list of models that need it.
- **Every turn leaves a `turn_metrics` row with no text**, account/conversation/turn as plain ids; its outcome is
  technical only, never a judgement of the answer.
- **The system prompt is overridden by `SystemPromptOverrideInputProcessor`, never by replacing symfony/ai's
  `SystemPromptInputProcessor`**; an empty prompt is refused. Details: `docs/system-prompt.md`.
- **`Sharing\SharingGuard` checks every model call** (agent rounds, retries, compaction) on `InvocationEvent`; never
  call a paid model around it. Details: `docs/users.md`.
- **Explicit tool list in `ai.yaml`** (`&assistant_tools`), never `tools: true`: a new tool must not be enabled by
  accident.
- **No automatic retry of a turn** (`max_retries: 0`): a turn costs tokens and is not idempotent. Only a 429, neither
  processed nor billed, is sent again (`OpenRouterRateLimitedClient`).
- **Every reader of an OpenRouter answer declares the shape it reads** (a Validator `Collection`, `shape()` next to the
  reader) and passes fresh answers to `OpenRouterPayloads`; `bin/console app:openrouter:contract` diffs OpenRouter's
  OpenAPI spec against the committed reference for the operations it lists (by hand, never in CI).
- **Evals are Gherkin files written with a vocabulary of phrases** (en + fr, `translations/evals.*`); a new phrase is a
  small `EvalStep` class. **Every eval file has an English twin** (`<name>.en.feature`, same steps, guarded by
  `EvalFilesTest`); its questions live in the file, never in translation keys. Every model goes through them.
  **After a change, propose a targeted series**: only the files or scenarios concerned, in one language (French by
  default), and always ask before running it. Details:
  `docs/evals.md`.
- **Ollama runs in strict context mode** (`truncate`/`shift` false): an overflow is an error, never a silent truncation.

### The terminal and the sandbox

- **The terminal is the only way the model acts**: only a ```shell block runs (a ```bash or ```sh block is an example
  shown to the user), through the single `run_command` tool; no other tool. Details: `docs/run-command.md`.
- **Wikipedia is a command of the terminal** (`wikipedia "Title"`, fetched by the worker before the jail), never a
  second tool.
- **The library (`/library`) is read-only for the model and never secret** (the agent may quote it): admins' documents in
  `workspace/_library/`, shipped ones in `library/`; evals never see the admins'. Facts go there, behaviour in the
  system prompt's additional instructions. Details: `docs/architecture/sandbox.md`.
- **The model never sees the conversation UUID**: its directory is bound as `scratch/` (`Jail`), ids are rewritten in
  the output (`sandbox/server.php`, `PathGuard`).
- **A new Python package in the sandbox** needs the Dockerfile, the prompt line (en + fr), `PythonPackagesTest` and
  `evals/documents.feature` (and its `.en` twin) before and after; never `pip` at runtime (no network). Details:
  `docs/architecture/sandbox.md`.
- **A photo joined to a message is reduced in `php`, never in the sandbox**, and refused when it cannot be; the history
  keeps a reference, never the base64.

### Turns and the worker

- **A turn's state is one row of the `turn` table; every change is one conditional UPDATE** (`TurnRepository`), never a
  read-then-write. Details: `docs/architecture/worker.md`.
- **One queued or running turn per conversation** (index `turn_one_active`): a message sent meanwhile is refused with
  its text and files kept (`MessageSender::refusal()`), never queued behind.
- **A turn ends through `TurnCloser` only** (status and history note in one transaction), its failure named by
  `TurnFailure::kindOf()` only.

### Answers and rendering

- **The thread's layout never depends on how the model answers**: one bubble per turn with every agent text in order;
  never tell an "announcement" from an "answer" by the model's habits, never hide model text. Display fixes over
  protocol changes, which need evals.
- **A fenced block shown as something other than code implements `Markdown\Block\AnswerBlock`** (`BrowserBlock` or
  `ServerBlock`), listed only by `AnswerBlocks`; never a new `in()`, `has_*()` or `match` on languages elsewhere.
- **Questions with choices and figures are text blocks, never tools**; a tool only if the blocks fail in real use.
- **Maps are drawn from the embedded Natural Earth data**, never tiles nor anything loaded from a third party; raise
  `MapRenderer::VERSION` when a change alters how a map looks.
- **A 3D scene is drawn from the server's reading of the block** (`SceneRequest`), never from the model's text, never
  `eval`; the prompt states general rules only, never a rule about one subject.
- **Wikimedia (`WikipediaImages::THUMBNAIL_HOSTS`) is the only host the browser loads images from**; bank images are
  never shown to the model.
- Details of every block: `docs/rendering.md`.

### Front

- **Live Components for the whole UI**; worker-pushed updates stay Turbo Streams over Mercure. Kept as plain Twig: the
  login page, `DeleteButton`, read-only lists.
- **No hand-written Stimulus controller unless necessary**, i.e. no built-in UX/Turbo/Live way exists.
- **Everything through Bootstrap**: never `confirm()`, `alert()`, `prompt()`, browser validation bubbles nor a `title`
  attribute (`data-turbo-confirm`, `novalidate`, Bootstrap tooltips). Guarded by `EverythingThroughBootstrapTest`.
- **Bootswatch themes are vendor files**, never patched nor overridden; our markup and CSS adapt. Only exception:
  their Google Fonts import is removed (`GoogleFontsImportRemover`, privacy).
- **Icons are Bootstrap Icons through symfony/ux-icons**, imported into `assets/icons/bi/` and committed, never fetched
  at runtime (`iconify.on_demand: false`); no hand-copied `<svg>`. Guarded by `IconsTest`.
- **The administration has one URL per section**; failed Messenger messages are read and deleted in "Failures", never
  retried from the site.
- **Scripts are allowed by the per-response CSP nonce only** (`csp_nonce('script')`): never an inline handler nor
  another origin. Details: `docs/security.md`.
- Details: `docs/architecture/front.md`.

### Infrastructure

- **Docker images are pinned to exact versions**: upgrade on purpose (release notes, new tag, `docker compose build
  --pull`, `composer qa`, sandbox tests), never back to a floating tag.
- **PostgreSQL only**, schema through Doctrine migrations; the application connects as the role `harness` (owner, not
  superuser): a migration needing more than an owner has is refused, never solved by connecting as the superuser.
- **A new shared cache pool uses `cache.adapter.valkey`**, never `doctrine_dbal`; Valkey stays `noeviction` without
  persistence (an eviction could drop a held lock).
- **Secrets are Compose secrets, one file each in `secrets/`** (`bin/secrets`), read through
  `%env(trim:file:<NAME>_FILE)%`; `.env` is committed with defaults only; never open `secrets/` nor `.env.local`.

## Traps not to repeat

- **The worker raises a SIGALRM every 30 s** (`messenger:consume --keepalive=30`), which cuts PHP's `sleep()`/`usleep()`
  short: wait through `ClockInterface::sleep()`, never `sleep()`/`usleep()` in code the worker runs.
- **The Messenger worker does not reload code**: `docker compose restart worker` after a change (the `php` container
  reloads by itself in development).
- **Never restart the worker during a running turn**: check "No running turn" below first, or ask.
- **A production command names its Compose files** (`-f compose.yaml -f compose.standalone.yaml`, or
  `compose.proxy.yaml`): without `-f`, Compose adds `compose.override.yaml` and runs the development setup.
- **`cache:clear` crashes a running turn**, and `composer require/install/update` run it: **1.** no running turn,
  **2.** `cache:clear` or the composer command, **3.** `docker compose restart worker`.
- **A code change crashes a running console command** (`eval:run`, `agent:chat`) after two container rebuilds in dev.
  During a long series, change nothing under `src/`, `config/`, `templates/`, `translations/`.
- **No running turn** = `docker compose exec -T php bin/console dbal:run-sql "SELECT COUNT(*) FROM turn WHERE status IN
  ('queued', 'running')"` returns 0, and no Ollama download either (`SELECT COUNT(*) FROM connector WHERE pending_model IS
  NOT NULL` returns 0). Check both before any `cache:clear`, dependency change or worker restart.
- **A single-file bind mount keeps the old inode**: an editor or `sed -i` replaces the file and the container keeps the
  old version. Mount directories.
- **Reproduce model behaviour with the exact toolbox definitions** (`ai.toolbox.<agent>`) and the real prompts, never
  simplified tools; **measure on ≥ 10 runs**: one run proves nothing.
- **Never use a real user's document** in tests, evals or runs; never open, list or extract anything under
  `workspace/users/`. Synthetic data only.
- **Delete test data after a real run**: accounts, conversations (row + `ai_conversations` history), work directories,
  and their `turn_metrics` rows (`model_call` rows stay: the money was spent).
- **Ollama silently drops calls to unknown tools**: an "empty answer" may be a phantom tool call.
- **Ollama restarts tool call ids at 0 in every response**: never identify a call by its id across a conversation.
- **Evals go through `TurnRunner`** (`eval:run`), which runs the worker's turn.
- **Running local models and evals on the GPU can make the host unusable**: ask before starting a local eval series.
- **`docker compose up -d worker` may recreate `php` too**: use `docker compose up -d --no-deps worker`.
- **`.env.local` and `secrets/` are read when a container is created**: a change needs `docker compose up -d`
  (`--force-recreate` for a secret file), to be asked first.
- **Compose overrides (`COMPOSE_PROFILES`, `VIDEO_GID`, `RENDER_GID`, `*_MEM_LIMIT`, `WORKER_REPLICAS`,
  `PROXY_NETWORK`, `TRUSTED_PROXIES`) come from the
  shell environment**, never from `.env.local`.
- **Back up with `pg_dump`**, never by copying the `postgres_data` volume while the service runs.
- **Inside a transaction, PostgreSQL's `NOW()` stays at the transaction's start**: tests run in a rolled back
  transaction, so a test that waits for time to pass in the database needs `#[SkipDatabaseRollback]` and to empty what
  it wrote in a `finally`. Valkey is emptied before each test (`TestValkey`).
- **An error inside a PostgreSQL transaction aborts it**: every later statement fails until the rollback, so read the
  first error. A value of the wrong type (a non-UUID in a `uuid` column) is such an error.
- **Memory is capped per container**; QA runs inside `php` (2 GB).
- **Inject the message store by its plain type** (`MessageStoreInterface $store`): symfony/ai registers an alias
  `MessageStoreInterface $conversations` pointing to a non-existent service, so never name that parameter
  `$conversations` nor use `#[Target('conversations')]`.
- **`.dockerignore` is an allowlist**: a new `COPY` in the `Dockerfile` needs its source allowed there.

## Technical debt

Every workaround or deliberate compromise (unsupported-version flags, missing extensions, beta dependencies, dev-only
security shortcuts, hard-coded machine-specific values) is recorded in `docs/technical-debt.md` in the same change that
introduces it: what, why, when to resolve it, how to verify. When a change resolves an entry, remove it and mention its
ID in the commit message. Idiomatic framework usage is not debt. Code comments cite entries as `debt <ID>`.

## Symfony conventions

Follow https://symfony.com/doc/current/best_practices.html (check `composer.json` and `symfony.lock` for versions and
installed recipes).

- **PHP attributes for framework metadata** (`#[Route]`, `#[AsCommand]`, `#[AsEventListener]`, `#[AsMessageHandler]`,
  `#[AsTool]`, `#[AsInputProcessor]`, `#[AsAlias]`, `#[Autowire]`, `#[Target]`). No YAML/XML routing; a YAML service
  definition is the last resort.
- **Declarative style whenever an attribute exists**: `#[IsGranted]` (Live Components included), `#[CurrentUser]`,
  `#[AsMessage]`, `#[Cache]`, `#[MapUploadedFile]`, `#[MapRequestPayload]`, `#[MapQueryString]` rather than imperative
  code or YAML. Imperative code only where the attribute cannot express the case or weakens it (e.g. `#[Ask]` for a
  password would make it a command-line argument), said in a comment.
- **Use the framework**: Form, Validator, Serializer, Messenger, Security voters, Lock, RateLimiter, HttpClient scoped
  clients. **Audited framework tools whenever possible** rather than native functions or hand-written code; an exception
  only where they cannot be used, said in a comment. Outside a controller, `AbstractController`'s helpers are in
  `ControllerHelper` (`#[AutowireMethodOf('controller.helper')]`): look there before rewriting one.
- **Files through Filesystem and Finder** (`readFile`, `dumpFile`, `tempnam`, `touch`; tests in `TestFiles::directory()`),
  never `file_get_contents`/`file_put_contents`/`unlink`/`rename`/`copy`/`mkdir`/`glob`/`scandir`. Exceptions:
  `src/Sandbox/` and `PathGuard` (loaded by the sandbox without `vendor/`), and what the components do not do
  (`realpath()`, `is_link()`, `ftruncate()`, `ZipArchive`, the sysfs glob of `GpuMemory`, the exclusive creation of
  `WorkspaceFiles::claim()`).
- **Time through `ClockInterface`** (`now()` in entities, `$clock->sleep()`; `hrtime()` only for monotonic durations);
  random strings through `ByteString::fromRandom()` or symfony/uid; HTTP bodies through `toArray()`; Turbo Streams
  through `TurboStream`; console questions through `SymfonyStyle`; cross-process locks through symfony/lock; processes
  through symfony/process (outside the sandbox).
- **A component used directly is declared in `composer.json`** (`require-dev` when only tests use it), never relied on
  through another package.
- **Strings through symfony/string (`u()`) for text typed by people or read from config; text from the model, its
  tools or files stays on `mb_*`/`preg_*`**: `u()` normalizes to NFC, counts graphemes and throws on invalid UTF-8.
- Constructor property promotion; `readonly` for services, DTOs and value objects.
- **No state in shared services** (FrankenPHP and Messenger workers are long-running): turn state is set and cleared by
  the caller, with `ResetInterface` as a safety net.
- **New capability**: `composer require <package>` and let the Flex recipe configure it; never hand-edit
  `config/bundles.php`. Ask first (new dependency) and follow the `cache:clear` order in "Traps".
- **Schema changes**: `bin/console doctrine:migrations:diff` then `doctrine:migrations:migrate`, never
  `doctrine:schema:update`. maker-bundle is not installed: hand-write the code.
- Style: `@Symfony` php-cs-fixer ruleset; PHPStan level max; Rector.

## Discover, don't guess

Framework APIs change and symfony/ai is in beta: look things up instead of relying on memory.

- `bin/console about`, `debug:router`, `debug:container`, `debug:autowiring <name>`, `debug:config <bundle>`,
  `config:dump-reference <bundle>`, `debug:event-dispatcher`.
- Read the installed source under `vendor/` (especially `vendor/symfony/ai-*`).
- On failure: `var/log/dev-<YYYY-MM-DD>.log` (channel `agent` for the agent loop), `docker compose logs worker`.

## Documents

| Document | Read before touching |
|---|---|
| `docs/installation.md` | `compose*.yaml`, `Dockerfile`, `.env`, `bin/secrets`, `frankenphp/` |
| `docs/architecture/overview.md` | containers, networks, the request → worker → Mercure flow, where code lives in `src/` |
| `docs/architecture/back.md` | entities, migrations, `src/Chat/`, `src/Context/`, Valkey pools, PostgreSQL |
| `docs/architecture/worker.md` | `TurnRunner`, `AgentTurnHandler`, `src/Chat/Guard/`, the `turn` table, Messenger transports |
| `docs/architecture/front.md` | `templates/`, `assets/`, `src/Twig/`, `LivePublisher`, `translations/` |
| `docs/architecture/sandbox.md` | `sandbox/`, `src/Sandbox/`, `src/Workspace/` |
| `docs/architecture/scalability.md` | `WORKER_REPLICAS`, jail limits, locks |
| `docs/connectors.md` | `config/packages/ai.yaml`, `Entity\Connector`, `src/Model/`, `src/OpenRouter/` |
| `docs/users.md` | accounts, token quotas, `src/Sharing/` |
| `docs/voice.md` | `src/Voice/`, speech and transcription connectors, wake word |
| `docs/run-command.md` | `src/Tool/`, `src/Terminal/`, `src/Wikipedia/`, `run_command` |
| `docs/system-prompt.md` | the `prompts` translation domain, system prompt overrides |
| `docs/rendering.md` | `src/Markdown/`, `src/Map/`, `src/Scene/`, `src/Image/` |
| `docs/security.md` | `nelmio_security.yaml`, sessions, password reset, CSP |
| `docs/evals.md` | `evals/`, `src/Eval/`, `translations/evals.*`, any tool description, system prompt or guard change |
| `docs/testing.md` | `tests/`, `composer.json` scripts, CI, PHPStan/Rector/CS config |
| `docs/operations.md` | backups, upgrades, logs |
| `docs/troubleshooting.md` | a problem at startup or in use |
| `docs/technical-debt.md` | any compromise |
| `docs/possible-evolutions.md` | ideas not planned |
