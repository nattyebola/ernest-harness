# The worker and the agent loop

A chat turn runs in the `worker` container, a PHP CLI process consuming Messenger messages, never in an HTTP request
([overview.md](overview.md#one-turn-end-to-end)). This document follows a turn from its message to its end. The model
side (connectors, OpenRouter, costs) is in [connectors](../connectors.md); the terminal and `run_command` in
[run-command](../run-command.md); the page side in [front.md](front.md).

## Messenger transports

`config/packages/messenger.yaml`; each message names its transport with `#[AsMessage]` on its class (`src/Message/`).
All transports are Doctrine queues in PostgreSQL (`MESSENGER_TRANSPORT_DSN=doctrine://default`); in tests, `async` and
`background` are `in-memory://`.

| Transport | Messages | Handler |
|---|---|---|
| `async` | `AgentTurn` (a chat turn) | `AgentTurnHandler` |
| `async` | `OllamaPullRequested`, `OllamaModelDeletionRequested` (a turn waits for a download) | `OllamaPullHandler`, `OllamaModelDeletionHandler` ([connectors](../connectors.md)) |
| `async` | `GenerationCostRequested` (delayed: 2 min for speech, 90 s for a cut stream) | `GenerationCostHandler`: reads an estimated call's exact cost from OpenRouter, asks again up to 15 times |
| `background` | `EvalTrialRequested` (one eval trial queued from the admin) | `EvalTrialHandler` ([evals](../evals.md)) |
| `background` | `BankImagesRequested` (photo subjects Wikimedia did not give in time, retried 1 to 5 minutes later) | `BankImagesHandler` ([rendering](../rendering.md)) |
| `failed` | every message that failed | none: read and deleted in "Failures" |

- The worker runs
  `php -d memory_limit=896M bin/console messenger:consume async background -vv --time-limit=3600 --memory-limit=768M --keepalive=30`.
  **`async` is read before `background`**: a chat turn waits at most for the message in progress, never for the
  queue of slow work.
- **`max_retries: 0` everywhere**: a turn costs tokens and is not idempotent (its question is already stored), a trial
  costs tokens, a photo lookup queues its own retry. A failure goes straight to `failed`.
- `--memory-limit=768M` stops the worker cleanly between two messages (`restart: unless-stopped` brings it back);
  `memory_limit=896M` leaves headroom for the turn that crosses 768M; the container's limit is above both. Raising
  `WORKER_MEM_LIMIT` means raising the other two in the same order.
- Stopping the worker waits for the message in progress (`pcntl` in the image, `stop_grace_period: 6m`, above a model
  call's 300 s `max_duration`); `docker compose stop -t 0 worker` cuts at once and leaves an orphan turn.
- The worker does not reload code: `docker compose restart worker` after a change, never during a running turn (see
  AGENTS.md, Traps).

### Failed messages ("Failures")

`Messenger\FailedMessages` reads the `failed` transport through Messenger's receiver API (at most the 100 oldest, shown
newest first) for the admin section "Failures" (`Admin\FailureController`, `/admin/failures`); their count is a badge
on that menu entry. Messages are **deleted, never retried from the site** (a turn is not idempotent, a trial costs
tokens), and their content is never shown. From the console:
`bin/console messenger:failed:show` and `messenger:failed:remove`.

## From the send to the claim

**One turn at a time per conversation**: at most one of its turns is queued or running, whatever the number of workers.
The partial unique index `turn_one_active` guarantees it, and a message sent meanwhile is refused, not queued.

`Chat\MessageSender` serves the three forms that send a message (`NewConversation`, `ConversationView`, `ChoicesForm`):

1. **`refusal()`** says why a message would not go, as the suffix of the `chat.*` text shown: `busy` (after reaping the
   conversation's own orphan, so that a dead worker holds it 90 s at most), a sharing limit, `rate_limited`. In that
   order: a refused message never uses up the account's budget of messages. The text and the chosen files stay in the
   form ([front.md](front.md)).
2. **`send()`** stores the attachments, then **in one transaction** writes the conversation, its transcriptions, the
   turn's row (`TurnRepository::add()`, an `INSERT … ON CONFLICT DO NOTHING`) and the `AgentTurn` message, which carries
   the turn's id only: the question, the choices answered and the `scratch/` paths of the photos and PDFs to show the
   model are on the row. Two sends at the same moment are decided by the index: the second one waits for the first
   one's commit, then gets `ConversationBusyException`, shown as `busy`. A send that fails leaves nothing: no empty
   conversation, no turn no worker would take, no file. After the commit, a signal (`LivePublisher::CONVERSATION`) shows
   the question and blocks the composer on the conversation's other pages.

`MessageHandler\AgentTurnHandler::__invoke()`:

1. **Claim** (`TurnRepository::claim()`, one conditional UPDATE queued → running). Refused for a turn stopped while
   queued, taken by another worker, already ended as an orphan or lost turn, or deleted with its conversation: the
   message is skipped, logged, and nothing lands in "Failures". Then the heartbeat starts (`TurnHeartbeat::start()`).
2. Moves the queue's bubbles up (`TurnQueuePublisher::started()`).
3. **Not run at all**: a stop asked right as it was claimed (its note first), or a connector turned off, unavailable or
   taken away from the account (`ModelAvailability::isAvailableFor()`, ends `failed`). `TurnCloser::endUnrun()`, no
   exception; the model is never called.
4. Sets `CurrentConversation` and `WorkspaceScope` (commands run in the owner's folder, with this conversation's
   directory as `scratch/`).
5. Runs the turn: `TurnRepository::begin()` records `stored_before` (the history's length before the turn), the question
   is marked (`TurnMarker::question()`: turn id, choices answered, attachments described), then `TurnRunner::run()`
   with a `LiveTurnObserver`.
6. **On failure**: `TurnFailure::kindOf()`, the one place that classifies an exception (worker, console, metrics):
   `LimitReached` → its sharing kind, `TurnStopped` → `stopped` or `model_off`, a context overflow → `context_full`,
   anything else → `failed`. Only the last one is thrown again (the message goes to `failed`). `turn_metrics` also tells
   `tool_limit` apart (`TurnOutcome::ofError()`), shown as `failed`.
7. **`finally`**: looks up the photos of the ```image subjects the answers name (`BankImages::prepare()`, before the
   page shows the answers as final), ends the turn (`TurnCloser::close()`, refused when the reaper already did: its
   verdict stays), signals the conversation, files, context and conversation list, resets the scope and the current
   conversation.

### Ending a turn: `TurnCloser`

`Chat\TurnCloser` is the only code that ends a turn; a new reason to end one calls it.

- `close()`: **one transaction** for the row's final status (`TurnProgress::finish()`, conditional) and, on a failure,
  the note that closes the history (`Chat\FailedTurn`: an assistant message marked `harness_failure`, text
  `agent.turn_failed.<kind>` in `prompts`, read by the model next turn). The row is what keeps the conversation busy:
  no other turn starts before the history is closed, a process killed in between leaves neither, and a refused end
  touches no history, which may be the next turn's by then. A history that cannot be closed, or a turn that failed
  before it stored its question, shows the note of the row instead (`TurnProgress::lastFailure()`).
- `endUnrun()`: the same for a turn `TurnRunner` did not run to its end (stopped or lost while queued, its model
  unavailable, its worker dead), plus its `turn_metrics` row, the page's signal and the queue's.

## `TurnRunner`: one turn

`Chat\TurnRunner::run(AgentInterface, TurnRequest, TurnObserver)` is the only code that runs a turn: the worker,
`agent:chat` and the evals call it, so the evals measure what users get. **A change to what a turn does goes here,
never in one caller**; a new observer hook is a method of `TurnObserver`.

- `TurnRequest`: connector key, conversation id, question, `storedBefore`, locale, time zone. The runner chooses the
  request's connector in `ModelChoice` when nobody chose before (the console and evals choose first) and resets it
  after.
- The turn runs inside `LocaleSwitcher::runWithLocale()`; the agent (`ai.agent.open_router` or `ai.agent.ollama`, one
  per connector type, `max_tool_calls: 30`) is called with `['stream' => true]` and its stream consumed inside.
- Returns a `TurnResult`: every text of the last agent call (a blank line between two model calls, so that a block after an
  announcement is still a block for the guards), the last model call's text, the retries, tool calls,
  `Usage` summed from the stored answers, outcome, duration.
- Records the `turn_metrics` row, failed turns included (a failure is recorded, then thrown again)
  ([back.md](back.md#model_call-and-turn_metrics)). `SentSystemPrompt` notes the hash of the system prompt the first
  model call actually sent.
- The caller keeps what is its own: the turn's row and heartbeat, availability, `WorkspaceScope`,
  `FailedTurn`, display.

| Observer | Caller | Does |
|---|---|---|
| `Chat\LiveTurnObserver` | `AgentTurnHandler` | Beats before each model call and tool, writes `TurnProgress`, signals the page, reads the stop request |
| `Command\ConsoleTurnObserver` | `agent:chat` | Prints each retry's "Harness check" line; the answer is printed at the end; never stops a turn |
| `Eval\SilentTurnObserver` | evals | Nothing: an eval reads the result and `turn_metrics` |

### Guards and retries

After the agent call, the guards check the answer. A guard implements `Chat\Guard\AnswerGuard`
(`check(GuardedTurn): ?GuardRetry`), named and ordered by `#[AsTaggedItem('<name>', priority: …)]`, injected by
`#[AutowireIterator(AnswerGuard::TAG, indexAttribute: 'name')]`. Each guard runs **at most once**, highest priority
first, within a shared budget of `TurnRunner::MAX_RETRIES` (2) retries; a retry runs the agent again and the next
guards check the new answer.

| Guard (name, priority) | Refuses | Retry prompt (`prompts`) |
|---|---|---|
| `EmptyAnswer` (`empty_answer`, 20) | An empty text without tool call; a second empty answer shows as a note | `agent.retry.empty_answer` |
| `UngroundedAmounts` (`ungrounded_amounts`, 10) | Amounts no tool output nor user message showed, in a turn that called a tool; never inside ```map or ```scene blocks, and only the labels of an ```svg one (not its tags); off while the model sees a joined photo or PDF | `agent.retry.ungrounded` |
| `UndrawableMaps` (`undrawable_maps`, 5) | A closed ```map block that is unreadable or names unknown places | `agent.retry.undrawable_maps` |
| `UndrawableScenes` (`undrawable_scenes`, 4) | A closed ```scene block that is unreadable | `agent.retry.undrawable_scenes` |

- A retry is a user message marked `harness_guard: <name>` (`TurnRetry`): the thread shows it as a note and folds the
  refused answer into it, `turn_metrics` counts it under its name, `UngroundedAmounts` never takes it as a source.
- **A new guard** = one class plus its thread note `chat.guard.<name>` (`messages`, en + fr); the runner, the thread,
  the metrics and the console read its name. A guard changes model behaviour: [evals](../evals.md).
- Up to 3 agent calls per turn, each with up to 30 tool calls. Tokens are bounded by the sharing limits
  (`SharingGuard`), time is not.

### Stopping a turn

`Chat\TurnStopper` serves two callers: the composer's Stop button or Escape (`ConversationView::stop()`) and an admin
turning a connector off (`TurnStopper::stopTurnsOn()`, every conversation with a turn active on it). It ends a turn
whose worker died (`OrphanTurnReaper::reapSilent()`), else writes `turn.stop_requested` with its kind (`stopped` or
`model_off`, the first one kept), only while the turn is queued or running. Cooperative, never a killed process:

- **Queued**: the site ends it at once (`TurnCloser::endUnrun()`, status `stopped`); a worker that later picks up its
  message cannot claim it.
- **Running**: `TurnRunner` asks `TurnObserver::stopKind()` (null: go on) before the first call, before a retry and on
  every progress of the execution (request sent, each streamed delta, tool call); `LiveTurnObserver` reads the row at
  most every 200 ms, afresh before each model call and tool. Then `$execution->cancel()` closes the HTTP response being
  read and the runner throws `TurnStopped` **before** the guards (a cancelled stream often ends empty). A tool about to
  run is skipped; a running command is interrupted through `StopSignal` (`RunCommand` polls the sandbox in 0.25 s steps
  and kills the conversation's shell). The question and finished tool rounds stay in the history; the text being written
  is dropped.
- A cancelled stream never reaches its last chunk: its `model_call` row is settled later from OpenRouter
  (`GenerationCostRequested`, 90 s).

## Input processors

Before each model call, symfony/ai runs the input processors (`#[AsInputProcessor]`), highest priority first. Untargeted
processors apply to every agent; targeted ones name the agent service.

| Priority | Class | Agents | What |
|---|---|---|---|
| 20 | `Model\ConnectorInputProcessor` | both | The current connector's model and, for OpenRouter, the pinned providers (no fallback) |
| 10 | `Context\CompactionInputProcessor` | all | Summarizes old turns above the threshold, saves the bag |
| 0 | `Context\OllamaGenerationLimitInputProcessor` | `ollama` | `num_predict` 4096 |
| 0 | `OpenRouter\PromptCacheInputProcessor` | `open_router` | `cache_control: {type: ephemeral}`; the system prompt gets its own cache point (`CachedSystemMessageNormalizer`) |
| −20 | `SystemPrompt\SystemPromptOverrideInputProcessor` | all | The overridden system prompt, or the default with the additional instructions, if any |
| −30 | symfony/ai's `SystemPromptInputProcessor` | all | The translated default, unless the bag already has a system prompt |
| −40 | `SystemPrompt\SentSystemPromptInputProcessor` | all | Notes the system prompt sent, for `turn_metrics` |
| −50 | `Context\SummaryInjectionInputProcessor` | all | System + summary (+ last answer) + uncovered messages (a copy) |
| −55 | `Attachment\AttachmentsInputProcessor` | `open_router` | Photos and PDFs joined to the questions, for a model that reads them (at most the 4 latest) |
| −59 | `Context\LibraryContextInputProcessor` | all | The names of the library's documents, same place; nothing when it is empty |
| −60 | `Context\ClockContextInputProcessor` | all | Date and time, appended to the last user message |
| −61 | `Context\WorkspaceContextInputProcessor` | all | The work directory, same place |
| −62 | `Terminal\TerminalInstructionsInputProcessor` | all | How to type commands, same place |

Injected context goes into the last user message, never the system prompt, so the provider's prefix cache holds.
Attachments come before it for the same reason. Another agent of a type would need its own targeted attributes
(`OllamaGenerationLimitInputProcessor`, `PromptCacheInputProcessor`, `AttachmentsInputProcessor`).

Around the call, event listeners: `Sharing\SharingGuard` (`InvocationEvent`, priority 100, before every model call:
throws `LimitReached`), `Context\ToolResultEvictionListener` (`InvocationEvent`), `OpenRouter\OpenRouterBillingListener`
(`ResultEvent`: OpenRouter's exact cost), `OpenRouter\ModelCallRecorder` (`ResultConvertedEvent`: one `model_call` row),
`Terminal\TerminalBlockListener` and `TerminalStreamListener` (the first ```shell block becomes a `run_command` call),
`EventListener\ToolCallTracer` (channel `agent`). HTTP decorators: `OpenRouterRateLimitedClient`,
`OllamaStrictContextClient`. Details: [connectors](../connectors.md), [run-command](../run-command.md),
[back.md](back.md#the-context-window-srccontext).

## The `turn` table

One row per turn sent from the site (`Entity\Turn`, `Repository\TurnRepository`). Ended rows are kept a day.

| Column | Meaning |
|---|---|
| `status` | `TurnStatus`: `queued`, `running` (claimed), `finished`, `failed`, `stopped` |
| `question`, `answers`, `attachments` | The question; the choices it answers, if any (`ChoiceAnswers`); the photos and PDFs joined to it |
| `failure` | Why it ended without an answer (a `TurnFailure` kind). Whether the page still has to show it, and with the question, is read from the history (`TurnProgress::lastFailure()`) |
| `stored_before` | Where the turn starts in the history (null until it begins) |
| `stop_requested` | `stopped` or `model_off` |
| `queued_at`, `started_at`, `finished_at`, `heartbeat_at` | Dates |

Index `turn_one_active`: unique on `conversation_id` where the status is `queued` or `running`.

**Every change is one conditional UPDATE, never a read-then-write**: `claim()` only while queued, `begin()`, `beat()`
only while running, `requestStop()` only while active, `finish(…, $from)` only from the given statuses (running by
default; queued for a stop or a lost turn). So the site, the workers and the reaper never overwrite each other: a
worker that comes back after an orphan verdict cannot rewrite it.

Where the rest of a turn's state lives:

| Where | What | Written by |
|---|---|---|
| `turn` | Status, question, `stored_before`, stop request, failure, heartbeat | site (send, stop), worker (claim, begin, beats, end), `OrphanTurnReaper` |
| `turns.cache` (Valkey) | The text being written and the calls announced, up to five writes a second, deleted at the end | worker |
| `messenger_messages` | The `AgentTurn` message, written in the same transaction as the row; never read by the harness | site, worker |
| `turn_metrics` | One row per turn, at the end or `recordUnrun()` | worker, site (stop while queued) |

`Chat\TurnProgress` holds the live text and what combines it with the row or the history (`state()`, `active()`,
`partialText()`, `finish()`, `lastFailure()`); what only concerns the row goes through `TurnRepository`.
`Chat\TurnQueue` / `TurnQueuePublisher` read the queue from the `turn` table (queued turns by `queued_at`, then id, plus
the running ones) and tell each waiting bubble how many turns are ahead; republished when a worker takes a turn, when a
queued turn is stopped or deleted with its conversation, and when an orphan is reaped.

### Heartbeat, orphans and lost turns

- **Heartbeat** (`Chat\TurnHeartbeat`): writes `turn.heartbeat_at`. It beats before each model call and tool
  (`LiveTurnObserver`) and on every SIGALRM (`EventListener\TurnHeartbeatListener` on `ConsoleAlarmEvent`), which also
  comes during a model call that blocks for minutes. It never throws (it may run from a signal handler).
- **Orphan** = running without a heartbeat for 90 s (`TurnHeartbeat::SILENCE`, a killed or frozen worker).
  `OrphanTurnReaper::reap()`, triggered by `EventListener\OrphanTurnReaperListener` at worker start then every 10 s
  (busy or idle, only in a worker consuming `async`), ends it with `TurnCloser::endUnrun()`, only if it is still silent
  at that moment. With one worker the reaper only runs between two messages: what an orphan would hold up (a new
  message, a stop, a deletion) reaps its conversation's first (`reapSilent()`). The orphan's message, handed out again
  by Messenger after `redeliver_timeout` (1 h), is skipped by the claim. A worker that comes back after the verdict
  stops at its next stop check and ends nothing.
- **Lost** = queued for 15 s (`OrphanTurnReaper::LOST_AFTER`) while the worker has been idle for 5 s (no message
  on any of its transports; just after its last one, another worker may hold the turn's message and not have claimed it
  yet), which wakes up every 10 s at least (`get_notify_timeout`, `messenger.yaml`): its message was unreadable or
  deleted from "Failures". Failed with its question as the note. Never detected by reading Messenger's tables.
  Until then its conversation is busy; Stop ends it at once.
- The same pass deletes rows of turns ended more than a day ago (`OrphanTurnReaper::KEEP_ENDED`).

### The SIGALRM keepalive

`--keepalive=30` makes `messenger:consume` raise a SIGALRM every 30 s, even in the middle of a turn. It drives the turn
heartbeat above, touches the worker's heartbeat file (`EventListener\WorkerHeartbeatListener`, also on each loop:
`app.worker_heartbeat`, read by the container's healthcheck) and lets the Doctrine transport refresh `delivered_at` of
the message in progress (otherwise redelivered to another worker after an hour).

**The signal cuts PHP's `sleep()`/`usleep()` short.** Code the worker runs waits through `ClockInterface::sleep()`,
whose service is `Clock\UninterruptedClock` (it resumes until the deadline). HttpClient survives the signal.

## Live updates: `TurnProgress` and `LivePublisher`

`Chat\LiveTurnObserver` (one object per turn) writes the turn's progress and asks `Chat\LivePublisher` to signal the
page:

- **Before each model call**: beat, `TurnProgress::roundSaved()` (the stored round now shows from the history, the text
  being written restarts), one signal for the turn, its text (`TurnAnswer`), the context gauge and the files.
- **Before each tool**: beat, `toolAnnounced()`, one signal for the turn.
- **Text tick**, at most every 200 ms (`PUBLISH_INTERVAL`): `TurnProgress::text()` into `turns.cache`, then a signal for
  `TurnAnswer` only (`#turn-answer-<turn id>`), plus the whole `Turn` at the first text of each model call (its bubble
  may not exist yet). **Never signal `Turn` on every tick**: its render costs the size of the turn, five times a second;
  `TurnAnswer` reads `TurnProgress::state()` alone.

`LivePublisher::refresh($conversation, ...$targets)` publishes a private Turbo Stream `live_render` (the ids of the Live
Components to re-render, no HTML) on `ConversationTopic::of()` (`https://harness.local/users/<owner id>/conversations/<uuid>`,
a name never resolved) through an HTTP POST to the hub. Targets: `CONVERSATION`, `FILES`, `FILE_MANAGER`, `CONTEXT`,
`CONVERSATIONS`, `turn()`, `turnAnswer()`. A failed delivery (a Mercure `RuntimeException`: `php` restarting) is logged
on channel `agent` ("Mercure signal lost") and never fails the turn: the page catches up when it reconnects. Any other
exception (an invalid JWT) still throws; never swallow more. Tool rows are keyed by the `ToolCall` object
(`elementId()`, a `WeakMap`), never by id (Ollama restarts ids at 0). Browser side: [front.md](front.md).

## `agent:chat`

`bin/console agent:chat` runs the same turn synchronously in the `php` container, without Messenger nor Mercure:
`TurnRunner` with a `ConsoleTurnObserver`. It sets `CurrentConversation` and `WorkspaceScope` itself and closes failures
with `FailedTurn`.

```bash
docker compose exec php bin/console agent:chat --user=someone@example.test
# options: -c <connector key>, --conversation=<id>, --locale=en|fr (without --user),
#          --model=<OpenRouter id> --provider=<a,b> (another OpenRouter model, no fallback)
# interactive commands: /status, /compact, /new, /quit
```

Without `-c`, the default connector (chosen in the admin section "Connectors", else the first OpenRouter one). It does
not look up photos and is never stopped by the site (Ctrl+C ends it). `agent:ping` sends one message and prints the
answer and tokens. A code change during a long console command can crash it in development (see AGENTS.md, Traps).

## How to verify

```bash
docker compose exec -T php bin/phpunit tests/Chat tests/Context tests/Terminal tests/Model
docker compose exec -T php bin/console dbal:run-sql "SELECT status, COUNT(*) FROM turn GROUP BY status"
docker compose exec -T php bin/console messenger:failed:show
docker compose logs worker      # and var/log/dev-<YYYY-MM-DD>.log, channel agent
```
