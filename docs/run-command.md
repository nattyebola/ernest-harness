# The terminal: `run_command`

Read before touching `src/Tool/`, `src/Terminal/`, `src/Wikipedia/`, the `run_command` tool or anything the model reads
back from a command. Where commands run (the jail, its limits, the sandbox's HTTP API) is in
[architecture/sandbox.md](architecture/sandbox.md); the rule itself ("the terminal is the only way the model acts") is in
AGENTS.md, Rules.

## The protocol seen from the model

The model works like someone at a terminal: it writes its text, ends its message with a ```shell block, gets the output
back, and carries on. Every model, local or OpenRouter, gets the same single tool and the same instructions.

````text
I'll look at the archive first.
```shell
bsdtar -tf scratch/archive.zip | head -20
```
````

- **Only ```shell runs.** A ```bash or ```sh block, a ```text block or a block without a language is an example shown
  to the user (a lesson, a command to copy), never run.
- **One block per message, the first one.** The text is cut right after its closing fence: whatever the model writes
  past it (often an output it imagines) is dropped and stays out of the history.
- **The model may also call `run_command` natively** (a JSON tool call). Both forms go through the same toolbox.
- **One persistent bash per conversation**: `cd`, variables and functions persist from one command to the next, until
  the session is restarted (the model is told, see below).
- At most 30 commands per agent call (`max_tool_calls: 30` in `config/packages/ai.yaml`).

What tells the model all this:

| Text | Where | Sent |
|---|---|---|
| `context.terminal` | `prompts` domain (en + fr) | appended to the last user message by `Terminal\TerminalInstructionsInputProcessor` (priority −62), copy only |
| `context.library` | `prompts` domain | appended by `Context\LibraryContextInputProcessor` (−59): the documents at `/library`, when there are some |
| `context.workdir` | `prompts` domain | appended by `Context\WorkspaceContextInputProcessor` (−61): `scratch/` is the only writable place, the user gets the files from the "Files" panel |
| The tools and Python packages available, the `wikipedia` command, no `pip` | system prompt `agent.assistant.system` (`prompts`) | see [system-prompt.md](system-prompt.md) |
| The `run_command` description and parameter | `#[AsTool]` and the docblock of `Tool\RunCommand` | the tool definition of every call |

## From a block to a tool call (`src/Terminal/`)

| Class | Role |
|---|---|
| `TerminalBlock` | Finds the first ```shell block of a text (`^```shell\n … \n^```$`, multiline); keeps the command as typed and the byte offset just after the closing fence. A blank block is not a command. |
| `TerminalBlockListener` | On symfony/ai's `ResultConvertedEvent`, only for calls that offer `run_command` (a compaction summary has no tools). A whole result (`agent:chat`): the text is cut after the block and a `ToolCallResult` is added (`MultiPartResult`). A stream (the worker): attaches a `TerminalStreamListener`. A result that already calls a tool is left as is. |
| `TerminalStreamListener` | When the streamed text closes a block, emits a `ToolCallComplete` right after it and skips every later text and tool-call delta of the message. If the model emits a native tool call before any block closes, that call is the message's call and the text is no longer converted. Some models type the block **and** call the tool for the same command: without this, the command ran twice. |
| `TerminalInstructionsInputProcessor` | Appends `context.terminal` (above). |

The call is a real `ToolCall` (`TerminalBlockListener::call()`, id `terminal-<16 hex>`, never the model's ids: Ollama
restarts them at 0 in every response), so the agent loop runs it through the toolbox like any call: tracer
(`ToolCallTracer`, channel `agent`), live display, eviction, history. The thread shows the command as a row of the turn's
bubble (see [architecture/front.md](architecture/front.md)).

## The tool

`App\Tool\RunCommand`, the only entry of `&assistant_tools` in `ai.yaml` (both agents, `open_router` and `ollama`).

- **In the turn's language**: `#[AsTool(description: 'tool.run_command.description')]` and the `@param` docblock
  (`tool.run_command.command`) hold keys of the `prompts` translation domain. `Tool\TranslatedToolbox`, a decorator of
  every toolbox (`#[AsTagDecorator('ai.toolbox')]`), translates a tool's description and its parameters' descriptions
  at each `getTools()`, since the locale changes from one turn to the next. A new tool only needs its keys in
  `translations/prompts+intl-icu.*.xlf` (ICU: a literal `{` or `}` goes between apostrophes, as the JSON call example
  does).
- **Schema**: one required string parameter, `command` ("Bash command line, for example …"). No `enum`, no other
  property.
- **Description**: the command runs in an isolated Linux without network; typing a ```shell block is the simplest way
  (a ```bash block is only shown); it names the tool ("THIS tool, run_command") and gives a complete call example
  (`run_command with {"command": "bsdtar -xf scratch/archive.zip …"}`); the read-only workspace, the persistent shell,
  `scratch/` as the only writable place (always written in full); the tools (coreutils, grep, sed, gawk, find, jq,
  sqlite3, python3, php, bsdtar, zip, 7z, `pdftotext -layout`, `date` in the user's timezone); computations through awk
  or python3, never by heart, and how to read amounts with a thousands separator ("3 237,00"); the limits (30 s, 100 KB
  of output, quota of `scratch/`).
- **Effect hints**: `destructiveHint: true`, not read-only, not idempotent (`rm` works in `scratch/`). Nothing asks for
  approval: the jail is the boundary.
- `ToolboxWiringTest` checks the tool list, the hints and the schema (no `enum`, the call example present);
  `ToolDefinitionsGoldenTest` freezes the exact definitions the model receives, per language
  (`tests/Tool/golden/tool-definitions.json`).
  Changing the description means measuring first, then
  `UPDATE_GOLDEN=1 php bin/phpunit tests/Tool/ToolDefinitionsGoldenTest.php`.

### One call, in order

1. `Workspace::workDirectory()` creates the account's directory and the conversation's work directory.
2. `Wikipedia\WikipediaCommand::prepare()` reads the start of the line (see "Wikipedia"): a call alone is answered here,
   without the sandbox; a call followed by an operator is rewritten.
3. `POST /bash` on `sandbox.client` with `root` (`Workspace::relativeRoot()`), `conversation`, the command, the
   account's timezone (else `APP_TIMEZONE`) and `session: true` when there is a conversation.
4. While waiting, every 0.25 s, `Chat\StopSignal` is checked: once the user stops the turn, `SandboxSessions::interrupt()`
   kills the conversation's shell and the sandbox answers at once (`session_ended`). Each wait opens a new `stream()`:
   the real client streams a response no further after a timeout chunk.
5. The answer is formatted (below), plus a hint when relevant.

## What the model gets back

`RunCommand::format()` builds one text, in this order. Every note is a key of the `prompts` domain (`tool.output.*`),
in the turn's language; numbers are passed as strings, since ICU would format them by locale ("1 050"). Quoted here in
English:

| Part | When |
|---|---|
| `(new bash session: current directory and variables reset)` | first line, when the session was `restarted` (stopped while idle, to make room, after `exit`, or another timezone) |
| `(command interrupted: over 30 s)` | timeout |
| `(command stopped: scratch/ went over its N MB quota)` | killed by the quota |
| `(command stopped: over 64 processes at once)` | killed by the process watch |
| `(output cut at 100 KB: narrow the command)` | raw output over 100 000 bytes |
| stdout, or `(no output)` | always |
| `[errors]` then stderr | when stderr is not empty |
| `[exit code N]` | always (`grep` returns 1 when it finds nothing: not a failure) |
| `[scratch/ is over its N MB quota …]` | `scratch/` over quota: no more writes until files are deleted |
| `[the bash session was stopped: …]` | the session ended during the command: the next one starts afresh |

**Fitting to the context**: stdout is fitted to 15 % of the model's window (`ContextWindows::toolOutputBudget()`, in
characters through the model's calibrated characters per token). Runs of 3 or more blanks (pdftotext's columns) become
2 spaces, with a note to write ` +` between words in a pattern (a pattern copied from the compressed output would find
nothing in the file); over the budget, the output is cut at a whole line with a note (lines shown out of total, advice:
`grep -c`, `-m N`, `head`, awk). The last round of tool results is never evicted, so one oversized output would overflow
the window and fail the turn: hence the budget. Older results may be replaced by a `context.evicted` note when the
context fills up (see [architecture/back.md](architecture/back.md)).

**Hint**: a `find … -name …` that succeeded with no output gets a note that `-name` compares the file's name only, never
its folders, with a `-path` example.

**Errors**:

| Cause | The model reads |
|---|---|
| The sandbox answered an error with a `code` the model can act on: `busy`, `full` (503), `command_invalid`, `workdir_invalid` (400) | `Tool\ToolException`: the translated `tool.error.<code>` (e.g. "The sandbox is busy with another command, try again in a moment.") |
| The sandbox cannot be reached (HTTP failure, 90 s) | `ToolException`: `tool.error.unreachable` ("the sandbox does not answer (…)") |
| Any other sandbox error (a 500, a refusal without a code: a mistake of the harness), or any other exception in `RunCommand` | `Tool\InternalFailure`: the translated note `agent.tool.internal_failure` (`prompts`): an internal error, not a missing file; run the command once more, else tell the user. The cause stays in the logs. |

Never let symfony/ai's generic "An error occurred" reach the model: it concludes that the files do not exist. A
`ToolException` message reaches the model as is: never an absolute path nor a secret in it.

## Wikipedia

The jail has no network, the worker does. `wikipedia "Title"` at the **start** of a command is fetched by the worker
before the jail; anywhere else the line reaches the jail as typed.

```bash
wikipedia "Eiffel Tower"                    # overview: source, introduction, sections
wikipedia "Eiffel Tower" | grep -i height   # the whole article piped to the rest of the line
```

**Syntax** (`Wikipedia\WikipediaCommandLine::parse()`): optional blanks, `wikipedia`, blanks, then one argument: `"…"`
(no `$`, backquote, backslash nor new line), `'…'`, or a bare word (none of `"'|;&<>()$`\` nor blanks); then the end of
the line or an operator (`|`, `;`, `&`, `>`, a new line). Nothing else of the line is parsed: parsing bash (quotes,
`$(…)`, `&&`) in a security barrier is a trap. Titles over 255 bytes are refused.

**What happens** (`Wikipedia\WikipediaCommand`):

1. A conversation is required (the article is written in `scratch/`).
2. `WikipediaArticles` looks in the reader's language (the turn's locale), then English
   (`WikipediaArticles::languages()`): the exact title with redirects, else the first search result; never a
   disambiguation page nor anything outside the article namespace. Text from TextExtracts (`explaintext`, sections as
   `== Title ==` lines). Requests go through `wikimedia.client` (`User-Agent`, Wikimedia's rate limit, shared with the
   images of ```image blocks).
3. `WikipediaPage` drops the sections left empty (references, galleries), adds a 4-line header (title, source URL,
   CC BY-SA 4.0, the day it was read) and the worker writes `scratch/wikipedia/<Name>.txt` with
   `Filesystem::dumpFile()` (temporary file then rename). The name keeps letters, digits and `_` (spaces become `_`),
   100 characters at most; when another character went or the title was cut, `-` and 8 hex characters of the title's
   SHA-256 follow, so "C++" and "C" never share a file.
4. **Alone**, the call is answered by the worker, exit code 0, no request to the sandbox: source, the file's absolute
   path and line count, the introduction (4 000 characters at most, cut at a line), the sections, and a `sed`/`grep`
   example. **Followed by an operator**, the start is replaced by `cat '/work/scratch/wikipedia/<Name>.txt'` (absolute:
   the session may have changed directory) and the rest runs in the jail as typed. The history and the thread keep the
   command as the model typed it.
5. Not found, Wikimedia down, or `scratch/wikipedia` (or the file) being a link or the wrong kind of entry: a
   `ToolException` the model reads (`tool.wikipedia.*`). The file's header and the overview are in the turn's language
   too, the article in its own.

The worker writes into `scratch/` from outside the jail, so it would follow a link: the jail cannot create one
(`JailFilter`), and a link is refused anyway. The file has the jail's UID: the model can rewrite or delete it.

**Anywhere else** (`cd scratch && wikipedia X`, two words unquoted), `sandbox/bin/wikipedia` in the image prints a
marker on stderr (`WikipediaCommandLine::USAGE`, exit code 2) that `RunCommand` replaces with how to write the call
(`tool.wikipedia.usage`), so the model never meets a bare "command not found".

The system prompt asks for the command to check a precise fact the model is not sure of, never for what it knows;
`evals/wikipedia.feature` measures it.

## Files joined to a message

A file joined in the composer is stored in the conversation's `scratch/` by `Chat\MessageSender::send()`, and the
question ends with a line naming it (`Attached file: scratch/x.pdf`, in the account's language). The model reads it with
its commands like any other file (`pdftotext`, python3…). Photos and PDFs may also be shown to the model as such when its
connector reads them (see [connectors.md](connectors.md)); a PDF's page count is read by `pdfinfo` in the sandbox
(`Attachment\PdfPages`, `POST /bash` without a session). Files the model writes in `scratch/` appear in the "Files"
panel, and an image it made can be shown with an ```image block with `file:` (see [rendering.md](rendering.md)).

## Guards that look at commands

Guards run after the answer (see [architecture/worker.md](architecture/worker.md)). Those that depend on commands:

- `Chat\Guard\UngroundedAmounts`: in a turn that called a tool, amounts in the answer that no tool output nor user
  message showed send the model back (`agent.retry.ungrounded`); tool outputs, awk's bare numbers included, are the
  sources. Off while the model sees a joined photo or PDF.
- `Chat\Guard\EmptyAnswer`: an empty text without a tool call (a local model stopping after thinking) is retried once.

## Lesson: tool schemas and small models

A tool's name, description and JSON schema are a prompt. An earlier `run_command` schema listed the allowed
sub-commands as an `enum`: a small local model then invented one phantom tool per command instead of calling
`run_command`. Ollama silently drops calls to unknown tools, so the turn looked like an empty answer, invisible
to the application. Hence the current shape: one free `command` string, the tool's name repeated in its description,
and a complete call example. `ToolboxWiringTest` guards against an `enum` coming back.

Any change to a tool description, a tool error or a note the model reads is measured with the evals on the **exact
toolbox definitions** (`ai.toolbox.<agent>`), never simplified tools, over at least 10 runs per variant (see
[evals.md](evals.md)), before `ToolDefinitionsGoldenTest`'s snapshot is regenerated.

## Tests

| Test | What |
|---|---|
| `tests/Terminal/TerminalBlockTest.php`, `TerminalBlockListenerTest.php` | which blocks run, the text cut after the block, a native call kept, a stream converted once |
| `tests/Terminal/TerminalProtocolTest.php` | a command typed in a block runs through the toolbox |
| `tests/Tool/RunCommandTest.php` | the request sent, formatting, quota and process notes, session notes, output fitting, hints, interruption on stop, `wikipedia` alone, piped, in English, not found, Wikimedia down, a link refused, no conversation (mocked HTTP, `FakeWikimedia`) |
| `tests/Tool/InternalFailureNoteTest.php` | the translated internal-failure note |
| `tests/Tool/ToolboxWiringTest.php`, `ToolDefinitionsGoldenTest.php` | the tool list and schema, the frozen definitions |
| `tests/Wikipedia/*Test.php` | the start of a line read or left to the jail, empty sections dropped, the file's header, the overview |
| `tests/Sandbox/Server/ToolsTest.php` | in the real jail: `wikipedia` elsewhere in a line explained, the article read by its absolute path |

```bash
docker compose exec -T php bin/phpunit tests/Terminal tests/Tool tests/Wikipedia
```
