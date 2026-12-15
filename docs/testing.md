# Testing and QA

How to run the tests and the static analysis, how the test environment is isolated, and the conventions a new test
follows. A change is done when `composer qa` is green, its tests exercise it the way a caller would, and a real run
with synthetic data went through (see AGENTS.md, "Working method").

## Running

Everything runs in the `php` container (`-T`: no TTY). The container must be running.

```bash
docker compose exec -T php composer qa          # everything, before a commit
docker compose exec -T php composer qa:quick    # the same without the sandbox integration tests
```

| Script | What it does |
|---|---|
| `composer qa` | `lint`, `cs`, `stan`, `rector`, `test`, in that order (about 45 s, most of it the sandbox tests) |
| `composer qa:quick` | The same with `test:quick`: what to run while working, unless a sandbox path changed (`sandbox/`, `src/Sandbox/`, `src/Workspace/`, `tests/Sandbox/`, the Compose files) |
| `composer lint` | `lint:container`, `lint:yaml config --parse-tags`, `lint:twig templates`, `lint:xliff translations`, `debug:translation en\|fr --only-missing` (a key missing in one language fails), `composer validate --strict`, `composer audit` |
| `composer cs` | php-cs-fixer `check --diff` |
| `composer stan` | PHPStan, level max |
| `composer rector` | Rector, dry run |
| `composer test` | Deletes `/dev/shm/harness-tests` (files left by a crash), then `vendor/bin/paratest --processes=6` |
| `composer test:quick` | The same, `--exclude-group sandbox` |
| `composer test:ci` | The same as `test`, with `--fail-on-skipped` (what CI runs) |
| `composer fix` | Applies Rector, then php-cs-fixer (writes files) |

One file, one test or one group, in a single process:

```bash
docker compose exec -T php bin/phpunit tests/Chat/Guard/UngroundedAmountsTest.php
docker compose exec -T php bin/phpunit --filter testArchivesCannotWriteOutsideScratch
docker compose exec -T php bin/phpunit --group sandbox
```

`composer audit` runs in QA: a new advisory can fail an unrelated change; report it rather than bypass it.

## The test environment

`phpunit.dist.xml` forces `APP_ENV=test`, `memory_limit` 256M, and fails on any deprecation, notice or warning. It
forces `OPENROUTER_API_KEY` to a fake value: a container created with `.env.local` has the real key in its environment,
which would win over `.env.test` (and an empty key would make OpenRouter connectors unavailable). Every HTTP request is
answered by `App\Tests\MockOllama` (`framework.http_client.mock_response_factory`): no test reaches Ollama, OpenRouter
or Wikimedia. Messenger's `async` and `background` are `in-memory://`, read through Symfony's `MessengerAssertionsTrait`
(`assertQueuedMessageCount()`, `getQueuedMessages()`), which counts the messages of every request of the test, not
only the last; Twig runs with `strict_variables`. Tests read the `php` container's
secret files (`/run/secrets/*`), so a container created before `bin/secrets` cannot run them.

### Isolation

Tests run in parallel (ParaTest, 6 processes) and in any order. Three PHPUnit extensions (`phpunit.dist.xml`) give each
test a clean state:

| What | How |
|---|---|
| **Database** | Each process has its own PostgreSQL database, `app_test<TEST_TOKEN>` (`dbname_suffix` in `config/packages/doctrine.yaml`), built once by `TestDatabase::prepare()` (`tests/bootstrap.php`) and migrated again only when the hash of `migrations/*.php` changes. dama/doctrine-test-bundle opens a transaction before each test and rolls it back after: **a test never cleans the database** |
| **Valkey** | Each process has its own Valkey database (`VALKEY_ADDRESS` in `.env.test`: number `TEST_TOKEN`, 15 without ParaTest; 0 is the application's), emptied before each test (`TestValkey`, `TestValkeyExtension`). Cache pools and locks live there, outside the transaction. `TestValkey::connection()` reads or deletes a key (a lock's key is its resource name) |
| **Files** | Each test gets its own directory in RAM, `/dev/shm/harness-tests/<pid>-<n>/`, with `workspace/`, `evals/` and `voice/` (`TestFiles`, `TestFilesExtension`); `WORKSPACE_DIR` and `TEST_FILES_DIR` point to it; it is deleted after the test. `TestFiles::directory()` gives it. `/dev/shm` is 64 MB in the container |

Other fixed points: the GPU is a fixture (`app.gpu_sysfs` → `tests/fixtures/gpu`); the rate limiters (`chat_turns`,
`transcriptions`, `csp_reports`) use a non-autoconfigured `ArrayAdapter` in test, living one kernel: a test that
exhausts one calls `$client->disableReboot()`. `framework.test` also sets the mock session storage and the lowest
password hashing costs.

### The sandbox group

The integration tests of the bash jail (`tests/Sandbox/Server/`, `#[Group('sandbox')]`, base class `SandboxTestCase`)
run against the real sandbox image, in a service of their own, **`sandbox-test`** (`compose.override.yaml`, profile
`sandbox-test`, `SANDBOX_URL` in `.env.test`). Its `/workspace` is `var/test/sandbox-workspace`, never the real
workspace. Start it on demand:

```bash
mkdir -p var/test/sandbox-workspace && docker compose --profile sandbox-test up -d sandbox-test
```

When it does not answer, the group is skipped. **A skipped sandbox test proves nothing**: run the group with
`sandbox-test` up before trusting a change to the sandbox. The classes run side by side with random fake accounts; a
class with `EXCLUSIVE` (the session cap, concurrency) holds a file lock alone.

## Helpers

| Helper | Use |
|---|---|
| `App\Tests\MockOllama` | Answers every HTTP request and records them (`$requests`): Ollama (models on disk, pulls, loaded VRAM, its registry), OpenRouter (catalogue, providers, chat answers with `usage.cost`, speech and transcription, generation costs, credits), Wikimedia. Static state: reset by the tests that change it |
| `App\Tests\UsesConnectors` | Trait: `ollama()`, `openRouter()`, `addConnector()` add a connector and return its key; every connector is deleted after the test |
| `App\Tests\TestTranslator` | The real translator with `translations/*.xlf`: tests assert the real texts |
| `Symfony\AI\Agent\MockAgent` | A scripted agent (`AgentTurnHandlerTest`, `TurnRunnerTest`) |
| `App\Tests\Chat\RecordingTurnObserver` | Records what `TurnRunner` tells its observer |
| `App\Tests\Context\RecordingSummarizer` | Records summary prompts instead of calling a model |
| `Symfony\Component\Mercure\MockHub` | Captures published updates |
| `InteractsWithLiveComponents` | Live Components as the browser uses them: `createLiveComponent()`, `call()`, `submitForm()`, `render()` |
| `tests/Markdown/Blocks.php` | Every answer block type, built without the container |
| `WebTestCase` / `KernelTestCase` / `TestCase` | HTTP, container services, pure classes (sandbox classes are plain `TestCase`) |

## Conventions

- **Test like a caller**: an HTTP request for a controller, a service call for a service, the toolbox from the
  container for tool wiring, the real sandbox for sandbox behaviour. Never "it didn't throw".
- **Test names are English sentences describing a behaviour**: `testArchivesCannotWriteOutsideScratch`.
- **Synthetic data only**: reserved domains for accounts (`@example.com` in fixtures, `*@example.test` for real runs),
  fabricated files. Never a real user's document, never anything under `workspace/users/`.
- **Files through `TestFiles::directory()`**, never `sys_get_temp_dir()`, and through `symfony/filesystem` and
  `symfony/finder` like the application.
- **Clean up what lives outside the per-test state** (static properties, the sandbox's fake accounts) in `tearDown()`;
  the database, Valkey and the test's directory clean themselves.
- **A bug found in a real run gets a test that reproduces the real case.**
- A column typed `uuid` refuses a value that is not one: tests write turn ids such as `0193d1a0-0000-7000-8000-…`.

## Guard tests

Some tests guard a project rule rather than a feature; when one fails, fix the code, not the test.

| Test | Guards |
|---|---|
| `tests/Theme/EverythingThroughBootstrapTest.php` | No `confirm()`/`alert()`/`prompt()`, no browser validation, no `title` attribute |
| `tests/Theme/IconsTest.php` | Icons through ux-icons, committed, never fetched |
| `tests/Theme/NewTabLinksTest.php` | A link opening a new tab says so |
| `tests/Theme/ScrollContainersTest.php` | A wide table scrolls in a positioned container |
| `tests/Theme/ReadableButtonsTest.php`, `ThemesTest.php`, `GoogleFontsImportRemoverTest.php` | Contrast of our buttons on every theme, dark themes, no Google Fonts |
| `tests/Tool/ToolboxWiringTest.php` | The tools the model is given (`ai.toolbox.<agent>`), no `enum` in `run_command`'s schema |
| `tests/Tool/ToolDefinitionsGoldenTest.php` | A snapshot of the tool definitions sent to the model: regenerated with `UPDATE_GOLDEN=1` only after an eval measurement ([evals.md](evals.md)) |
| `tests/Markdown/AnswerBlocksTest.php` | `tests/Markdown/Blocks.php` lists the container's answer blocks |
| `tests/Markdown/CodeHighlightExtensionTest.php` | Code is shown exactly as written |
| `tests/Eval/EvalFilesTest.php` | Every eval file loads, its data exists, 10 runs at least |
| `tests/Sandbox/Server/PythonPackagesTest.php` | The sandbox's Python packages |
| `tests/Isolation/DatabaseRoleTest.php` | The application connects as a role that is not a superuser |

## Static analysis and style

| Tool | Configuration |
|---|---|
| PHPStan | `phpstan.dist.neon`: level max on `src/`, `tests/`, `sandbox/`, `evals/`, `migrations/`; reads the dev container (`var/cache/dev/App_KernelDevDebugContainer.xml`); 2 processes at most, 512 MB each; cache in `var/cache/phpstan` |
| Rector | `rector.php`: PHP sets from `composer.json`, Symfony and PHPUnit sets from `composer.lock`, attributes, dead code, code quality, type declarations; same paths; 2 processes, jobs of 4 files (memory, with a cold cache as in CI); cache in `var/cache/rector` |
| php-cs-fixer | `.php-cs-fixer.dist.php`: `@Symfony`, everything but `var/` and `workspace/`; `setUnsupportedPhpVersionAllowed(true)` (its "supports PHP syntax only up to PHP 8.5" warning is expected, see [technical-debt.md](technical-debt.md)); 2 processes |

**PHPStan and Rector need the compiled dev container**: if it is missing, run `bin/console cache:warmup` first. Never
`cache:clear` while a turn runs (see AGENTS.md, "Traps").

The `php` container is capped at 2 GB: that is why every tool runs 2 processes and ParaTest 6 processes of 256 MB.

## Traps

- **Inside a transaction, PostgreSQL's `NOW()` stays at the transaction's start**: a test that needs time to pass in the
  database cannot run in the rolled back transaction. It would be `#[SkipDatabaseRollback]` and empty, in a `finally`,
  every table it wrote. Locks expire in Valkey in real time, so waiting for a lock needs none of this.
- **A SQL error aborts the test's transaction**: every later statement fails with "current transaction is aborted",
  destructors included (a lock releasing itself). Read the first error.
- **Only state outside the per-test isolation can leak** between tests: static properties (`MockOllama`), files written
  elsewhere, the sandbox. Check isolation with a random order; a failing seed replays:

```bash
docker compose exec -T php vendor/bin/paratest --processes=6 --order-by=random
docker compose exec -T php vendor/bin/paratest --processes=6 --order-by=random --random-order-seed=<seed>
```

- **`createLiveComponent()` turns exception catching off** on the client: to assert a 403, a 422 or a redirect made by
  an exception listener, call `$this->client->catchExceptions(true)` after creating the component.
- **Translations**: a key missing in en or fr fails `composer lint`.

## Continuous integration

`.github/workflows/ci.yml` runs the QA on GitHub Actions on every push and pull request, in the development Compose
setup, so with the same images, services and memory caps as a developer's machine:

1. installs gVisor, an exact release checked against its SHA-512 (`GVISOR_RELEASE`, `GVISOR_SHA512`: raise them
   together with the hosts');
2. creates `var/` (or Docker would create it as root for its mount) and throwaway secret files (`bin/secrets`); no
   secret of the repository is used, no model is called;
3. builds `php` (target dev) and `sandbox` with the runner's `UID`/`GID`, then `composer install`;
4. starts `php` and `sandbox-test` (`--wait`: until healthy), warms the dev cache for PHPStan and Rector;
5. runs `lint`, `cs`, `stan`, `rector`, then `test:ci`: `test` with `--fail-on-skipped`, so an unreachable sandbox
   fails the run instead of skipping its group. On failure, the services' logs are printed.

Actions are pinned to a commit SHA, not to a tag. A new push to a branch cancels the run still going on it.
`composer audit` runs too: a new advisory fails a push that changed nothing (see "Running").

There is no git hook locally: run `composer qa` (or `qa:quick` when no sandbox path changed) yourself before a commit.
