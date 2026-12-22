# System prompt

Read before touching the `prompts` translation domain (`translations/prompts+intl-icu.*.xlf`), `src/SystemPrompt/`, the
admin section "System prompt", or any text the model reads. Rules: [AGENTS.md](../AGENTS.md) (overrides never replace
symfony/ai's processor; a model-facing text change runs the evals).

## The default prompt

The system prompt is the translation key `agent.assistant.system` in the `prompts` domain (ICU XLIFF, en + fr), named in
`config/packages/ai.yaml` (`&assistant_prompt`, `enable_translation: true`) for both agents. symfony/ai translates it at
call time, so the caller wraps the call in `LocaleSwitcher::runWithLocale()` with the account's locale, and consumes the
lazy result **inside** it, or the prompt comes out in the wrong language.

What it asks for, in order:

| Part | Asks |
|---|---|
| Identity | The assistant is Ernest, a files and code assistant; always answers in the account's language, concisely |
| Workspace | A bash terminal; the user's folder read-only, `scratch/` writable |
| Python | The packages installed in the sandbox, nothing else, never `pip` (no network); a chart of a few given values stays a Mermaid diagram, matplotlib is for data read from a file, shown with an ```image block `file:` |
| Wikipedia | `wikipedia "Title"` at the start of a command, to check a precise fact, never for what the model knows; say when the answer comes from it ([run-command.md](run-command.md)) |
| Exploring | List, search, then read before answering; never make up file contents; when a search finds nothing, read a representative file and search again with its words |
| Refused command | Do not retry it; tell the user what it wanted to do |
| Maths | Unicode in text (`12 × 7 = 84`, `x²`, `√2`); LaTeX only in a ```math block, never inline nor between dollar signs |
| Diagrams | A ```mermaid block whenever a drawing helps |
| Figures | An SVG in a ```svg block for geometry or exact measures |
| Maps | The ```map block's keywords and how to name places (coordinates for anything but countries, regions, ranges, rivers, national capitals) |
| 3D scenes | A ```scene block, even unasked, for what moves or is understood in volume; its shapes, options and formulas of `t` |
| Photos | An ```image block, even unasked, for something one can see (`subject:` = the exact Wikipedia title, `caption:`), none for a notion, phenomenon, event or calculation; the model never sees the image |
| Choices | A ```choices block after a clarifying question, then end the message |
| Quizzes | Each question followed by its own ```choices block, never showing the answer |

The blocks themselves are described in [rendering.md](rendering.md); the terminal in [run-command.md](run-command.md).
A new Python package needs its prompt line in both languages (AGENTS.md, "The terminal and the sandbox").

## Other model-facing texts

Everything else the model reads is in the same domain, in both languages:

| Keys | Used by |
|---|---|
| `context.library`, `context.clock`, `context.workdir`, `context.terminal` | The injected context (below) |
| `context.summary`, `summary.request`, `agent.summarizer.system` | Compaction: the summary sent in place of old turns, and the summarizer's own prompt |
| `context.evicted` | The one-line note replacing an old tool result |
| `agent.retry.*` | The guards' retry prompts ([architecture/worker.md](architecture/worker.md)) |
| `agent.turn_failed.*` | The note a failed turn leaves in the history (`failed`, `context_full`, `stopped`, `model_off`, `share_spent`, `turn_budget`, `harness_budget`) |
| `agent.tool.internal_failure` | What the model reads when a command fails inside Ernest rather than in bash |

The notes say "harness" (`[Harness note: …]`, `[Note du harness : …]`): the model-facing name stays "harness" on
purpose, changing it changes model behaviour.

## The injected context

What changes at every call never goes into the system prompt: it would break the provider's prefix cache (the system
prompt carries its own cache point, [connectors.md](connectors.md), "Prompt cache"). It is appended to the **last user
message** of the copy sent, never stored:

| Priority | Input processor | Adds |
|---|---|---|
| −50 | `Context\SummaryInjectionInputProcessor` | The compaction summary (and the last answer copied verbatim) to the system message, then the uncovered messages |
| −55 | `Attachment\AttachmentsInputProcessor` | Photos and PDFs joined to the questions, for a model that reads them |
| −59 | `Context\LibraryContextInputProcessor` | The reference documents the model can read, nothing without any (`context.library`, [sandbox](architecture/sandbox.md#the-library)) |
| −60 | `Context\ClockContextInputProcessor` | Date and time in the account's time zone (`context.clock`) |
| −61 | `Context\WorkspaceContextInputProcessor` | The work directory, `scratch/` (`context.workdir`) |
| −62 | `Terminal\TerminalInstructionsInputProcessor` | How to type commands (`context.terminal`) |

`Context\PromptOverhead` counts the resolved system prompt, the tool definitions and this context in the token
estimate.

## Overrides

The prompt can be overridden per language, globally and per chat connector, in the admin section "System prompt":

- `/admin/system-prompt`: the global override (`Entity\SystemPromptSetting`, one row), with the default shown for
  reference;
- `/admin/system-prompt/{id}`: a connector's (`Connector::$systemPrompt`, embeddable `SystemPromptOverride`), every chat
  connector listed in the same section.

Both are edited by the Live Component `SystemPromptForm`: an "Override" box, then one text per language. Unticked, the
texts are kept but none applies. **No empty prompt**: ticked without any text is refused.

**Resolution** (`SystemPrompt\SystemPrompts::override()`, `effective()`), in the call's language, the first that applies:

1. the prompts an eval series froze when it was queued (`ModelChoice::freezeSystemPrompts()`);
2. the connector's override;
3. the global override;
4. the translated default.

A language left blank at a level takes the level above.

**Additional instructions** (`SystemPromptSetting::$additions`, one text per language, in the form of `/admin/system-prompt`)
follow whichever prompt of levels 2 to 4 applies, for every connector. They are the way to set rules ("check the level in
the curriculum") without copying the default, which keeps following Ernest's updates. `SystemPrompts::override()` adds
them, so the hashes of the turns and the context estimate hold them without any other mechanism; an eval series freezes
them apart, or leaves them out ([evals](evals.md#what-a-series-keeps)). A blank language
gets nothing. The prompt says how to behave; facts go in the [library](architecture/sandbox.md#the-library).

**How it is applied**: `SystemPrompt\SystemPromptOverrideInputProcessor` (priority −20, every agent) adds the override,
if any, to the sent copy; symfony/ai's own `SystemPromptInputProcessor` (−30) adds the translated default only when the
bag has no system message yet, so it skips a bag that has an override. The stored history never holds a system message,
so each call starts without one. Never replace symfony/ai's processor.

## Hashes

Prompt texts are kept once, by SHA-256, in the `system_prompt` table (`SystemPrompts::remember()`, through DBAL so that
two processes keeping the same text do not close a worker's entity manager):

- `turn_metrics.system_prompt`: the prompt the turn's first model call actually sent (`SystemPrompt\SentSystemPrompt`,
  noted by `SentSystemPromptInputProcessor` at −40, after the override and the default, before the summary), else the
  one in effect at the end of the turn. A change made in the admin during a turn does not blur the measure.
- `eval_series.system_prompts`: one hash per locale, frozen at queue time (`SystemPrompts::freeze()`), so that every
  trial of a series runs with the same prompt even if an admin edits it meanwhile ([evals.md](evals.md));
  `eval_series.additions`: the same for the additional instructions, empty when it runs without them.

## Writing prompt instructions

A prompt line changes what every model does on every turn. What holds:

- **A concrete example works better than a template with placeholders.** Given `shape: name | …`, models copied the
  template literally (`shape: Sun`); given `sphere: Earth | size 2 | color primary`, they wrote valid blocks. Show one
  real, complete instance of the format.
- **General rules, never a rule about one subject.** "When the question is about something that moves or is understood
  in volume, add a 3D scene" covers mechanisms, orbits and molecules alike; a line about one example fixes that example
  and nothing else, and the prompt grows without end.
- **Keep both languages in step**: every rule and example exists in en and fr.
- **Measure, do not judge on one run**: an eval before and after, on the default model, at least 10 runs per scenario
  ([evals.md](evals.md)). `evals/identite.feature` checks the assistant's name; each block has its own feature file.
  An override is measured the same way: queue a series from the admin, it freezes the prompt.

## How to verify

```bash
docker compose exec -T php bin/phpunit tests/SystemPrompt
docker compose exec -T php bin/console eval:run evals/identite.feature --runs=10
```
