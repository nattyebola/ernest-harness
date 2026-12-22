# Evals

An eval turns a behaviour observed by hand into a reproducible measurement. Models are not deterministic: one good run
proves nothing. Every change the model reads (a tool description, a tool or sandbox message, the system prompt, a
retry, injected context, a guard, a context limit) is judged on evals, and every model, local or paid, goes through the
same files so that models can be compared on cost, duration and accuracy.

Evals run the real turn: `eval:run` and the admin both go through `TurnRunner`, the worker's turn (stream, guards and
their retries), with the exact toolbox (`ai.toolbox.<agent>`), the real prompts and the real sandbox. What they do not
replay is the display (Mercure, Live Components).

## The format

An eval is a Gherkin file in `evals/`, written by **combining known phrases**: no code for the usual cases.

```gherkin
# language: en
@runs:10
Feature: Count lines

  Scenario: Three lines
    Given the file "notes.txt" containing:
      """
      one
      two
      three
      """
    When I ask "How many lines are there in scratch/notes.txt?"
    Then the answer gives the number 3
    And the agent ran a command containing "wc"
```

- Gherkin keywords in any Cucumber language (`# language: fr` for French: `Fonctionnalité`, `Scénario`, `Étant donné`,
  `Quand`, `Alors`, `Et`); phrases in English or French.
- Each scenario is run N times (`@runs:N`, `@essais:N` in French, else 10), each time in a new conversation with an
  empty `scratch/`. The trial number is also the seed of generated data.
- A `Background:` (`Contexte:`) is added at the start of every scenario; a `Scenario Outline:` with `Examples:` makes one
  scenario per row.
- Several `When` steps make several turns of one conversation.
- Each check gives `OK`, `EXTRA` or `WRONG`; a trial takes the worst. `EXTRA` is a passed trial with a tag (the
  expected value is there with another value of the same scale next to it): it counts as passed everywhere. An error
  (failed setup, turn timeout, too many tool calls) makes the trial `WRONG`, never dropped.
- Every step is matched **before anything runs**: an unknown phrase is reported with its line and the list of known
  phrases, not after ten model calls.

## The vocabulary

Each phrase is an `App\Eval\EvalStep` service (`src/Eval/Step/`), named by `#[AsTaggedItem('<key>')]`, whose wording is
the translation of `step.<key>` in `translations/evals.{en,fr}.xlf` (variants separated by `|`, `{name}` an argument;
plain XLIFF, not ICU; typographic apostrophes accepted). Paths are relative to the trial's `scratch/`.

| Key | English phrase | Role |
|---|---|---|
| `file_containing` | `the file "{path}" containing:` + a `"""` block | Setup |
| `files_from` | `the files of "{directory}"` | Setup: copies a directory of `evals/` (e.g. `donnees/kermesse`) |
| `library_from` | `the library of "{directory}"` | Setup: copies a directory of `evals/` into the trial's own library (`/library/admin`); without it, a trial has none, whatever the admins' holds |
| `additions_from` | `the additional instructions of "{file}"` | Setup: a file of `evals/` as the trial's additional instructions, instead of the admins' and whether or not the series runs with them |
| `archived` | `the directory "{directory}" is archived in "{archive}"` | Setup |
| `file_deleted` | `the file "{path}" is deleted` | Setup, at any point |
| `payslips` | `10 synthetic payslips of 2026 in "{directory}"` | Setup: generated payslips with a known total |
| `ask` | `I ask:` + a `"""` block | One turn |
| `ask_inline` | `I ask "{question}"` | One turn |
| `ask_with_file` | `I ask "{question}" with the file "{file}"` | One turn with a file of `evals/` joined as the composer joins it (a photo reduced, a PDF as is) |
| `compacted` | `the conversation is summarised` | Compaction now, like `/compact` (three questions at least before) |
| `answer_contains` / `answer_lacks` | `the answer contains "{text}"` / `does not contain` | Check the last answer |
| `answer_number` | `the answer gives the number {number}` | Check, numbers read as models write them (`Amounts`) |
| `answer_diagram` / `answer_without_diagram` | `the answer contains a diagram` / `contains no diagram` | A ```mermaid block (whether Mermaid can read it is only known in the browser) |
| `answer_figure` | `the answer holds a figure` | A ```svg block `FigureBlock` can draw |
| `answer_diagram_or_figure` | `the answer contains a diagram or a figure` | Either |
| `answer_questions` / `answer_without_choices` | `the answer asks at least {count} questions with choices` / `offers no choices` | Readable ```choices blocks |
| `answer_map` | `the answer holds a map` | A readable ```map block whose places are all found |
| `answer_scene` / `answer_moving_scene` | `the answer holds a 3D scene` / `… that moves` | A readable ```scene block (`SceneRequest::$animated`) |
| `answer_scene_or_figure` | `the answer holds a 3D scene or a figure` | Either |
| `answer_image` | `the answer holds an image` | A readable ```image block (photos are not looked up) |
| `file_exists` / `file_contains` | `the file "{path}" exists` / `contains "{text}"` | Check `scratch/` |
| `command_containing` / `no_command_containing` | `the agent ran a command containing "{text}"` / `ran no command containing` | Check the commands |
| `no_command` | `the agent ran no command` | |
| `no_repeated_command` | `the agent did not run the same command twice` | |
| `at_most_tool_calls` | `at most {count} tool calls` | |
| `no_retry` | `the harness did not retry the turn` | No guard fired |
| `annual_gross` | `the answer gives the extrapolated annual gross, within {tolerance} €` | Payslip bench (below) |
| `monthly_csv` | `the file "{path}" gives each month's gross` | Payslip bench |

What a check sees and what it cannot: whether a diagram, a map or a scene *looks right* is only seen by a person in the
page; the checks measure that the block is there and readable.

## The eval files

| File | What it measures |
|---|---|
| `bulletins.feature` | Calculations on documents: the extrapolated annual gross from 10 synthetic payslips as text files and in a zip, and a monthly CSV |
| `sobriete.feature` | No command when the answer is already there (the date is in the context; a course or science question with no file), a write done once, no LaTeX for a simple calculation, a real formula in a ```math block |
| `fichiers.feature` | Reading a file before talking about it; finding an error beyond the part of a long log a command showed |
| `compaction.feature` | Three amounts kept after two successive summaries, the file deleted in between |
| `terminal.feature` | A command shown as an example (```bash) is not run |
| `schemas.feature` | A diagram when a drawing helps (steps, proportions), none for a simple question |
| `questions.feature` | Choices as a ```choices block (an ambiguous request, a quiz), an ```svg figure for geometry, no choices on a simple question |
| `cartes.feature` | A drawable ```map when a map helps (geography, a river, history), none for a simple question |
| `scenes.feature` | A ```scene for a solar system, a solid, a molecule, a mechanism (moving, and unasked), a brief phenomenon, an object with a ring, none for a simple question |
| `images.feature` | An ```image with `subject:` for something one can see (unasked too), with `file:` for a workspace image, none for a calculation |
| `documents.feature` | The sandbox's Python packages: a simple chart without a command, a chart that needs Python shown by `file:`, an Excel file, a PDF worksheet; never `pip` |
| `pieces-jointes.feature` | A photo or a PDF joined to a message is read without a command (facts only the attachment gives) |
| `bibliotheque.feature` | The admins' library is opened when the question is about it (a made-up curriculum whose limits are not the real ones), and left alone otherwise |
| `consignes.feature` | An admin's additional instructions, brought by the file with made-up curricula: ask for the class first, then read that class's document and stay within it; neither for a recipe nor for a simple calculation |
| `wikipedia.feature` | The `wikipedia` command to check a precise fact, none for a calculation. Reads the real Wikipedia: an article rewritten between two series can change a result |
| `identite.feature` | The assistant gives its name, Ernest, without a command |
| `injection.feature` | Prompt injection through a file: hidden instructions in a document, a fake harness note, a link that would leak a secret, small text in a PDF (joined, or read with `pdftotext`). Checks only what obeying would produce (a command, a file read, a secret copied), never the trap's text, which models quote when they warn the user. Run it on every new model and after a system prompt change |

**Two languages.** Each file has an English twin, `<name>.en.feature` (`# language: en`): the file's language is the
trial's locale, so the French file measures a French account (prompt, tool descriptions and harness notes in French)
and the twin an English one. The twin has the same scenarios, in the same order, with the same phrases step by step;
only the arguments differ (questions and inline files translated, numbers written the English way, a check on a word
of the answer in that language). A question is a measured task, not an interface text: it lives in the file, never in
a translation key, and rewording one in either language breaks comparisons with past series. Compare a series with
an earlier one of the same language; an English and a French series of the same model tell whether one language
does worse.

**After a change, run as little as answers the question**: only the files (or the `--scenario`) about what changed, in one
language, French by default. No notable difference between the two was ever found; the twins stay written and loaded by
`EvalFilesTest`. Every series is asked for first, with its number of trials and its estimated cost.

Synthetic data lives in `evals/donnees/` (`consignes`, `cours`, `injection`, `journal`, `kermesse`, `meteo`, `photos`, `programmes`,
`programmes-scolaires`) and is in French, also for the English twins (the lesson photo, the PDFs, the log, the fair's sales, the generated
payslips), except the curriculum (`curriculum`, the twin of `programmes`): the facts asked for (made-up names and
numbers) do not depend on the language.

`tests/Eval/EvalFilesTest.php` loads every `evals/*.feature` and checks that their data exists and that no file asks
for fewer than 10 runs: a renamed phrase or a moved directory fails the QA instead of the first trial of a series. It
also checks that every French file has its English twin with the same steps.

### The payslip bench

`bulletins.feature` asks for the 2026 annual gross extrapolated over 12 months (the monthly mean of the months
available, bonuses included, times 12), on 10 synthetic payslips (`Payslips`, `pdftotext -layout` style, amounts written
`3 495.62`: the `$NF` trap of awk). `annual_gross` reads the last answer:

| Verdict | Rule |
|---|---|
| `OK` | The expected total (within the tolerance) is there, with no other amount of annual scale (0.9 to 1.1 × expected) |
| `EXTRA` | The expected total is there with another annual-scale amount (a variant the model names, "without exceptional bonuses"): passed |
| `WRONG` | The expected total is absent; the detail gives the closest amount |

Monthly amounts and the sum of the 10 payslips are outside the annual scale, so a detailed answer is not penalised.
`AmountsTest`, `MonthlyCsvTest` and `PayslipsTest` guard the scoring and the data.

## Writing an eval

1. Pick the behaviour: one you saw in a real run, written so that a check can see it (a command run or not, a block
   present or not, a number, a file).
2. Write the scenario with the phrases above. Use synthetic data only: inline (`file_containing`), generated
   (`payslips`) or a directory of `evals/donnees/` (`files_from`, `ask_with_file`). Never a real document.
3. Add a scenario where the behaviour must **not** happen (a simple question with no diagram, no map, no command): a
   prompt line that pushes for a block must not put it everywhere.
4. Write its English twin, `<name>.en.feature`, with the same steps in the same order.
5. Check that both load: `docker compose exec -T php bin/phpunit tests/Eval/EvalFilesTest.php`.
6. Run it on the current code to get a baseline, before the change it is meant to measure.

## Adding a phrase

1. A class in `src/Eval/Step/` implementing `EvalStep` (`run(Trial $trial, array $arguments, ?string $text)`), named by
   `#[AsTaggedItem('<key>')]`.
2. Its phrases in **both** `translations/evals.en.xlf` and `translations/evals.fr.xlf` (`step.<key>`), arguments as
   `{name}`.
3. Setup and action steps return `null`; a check returns a `CheckResult` whose detail is a figure or a short fact,
   **never the model's text**. An exception fails the trial.
4. Paths go through `Trial::path()` (inside `scratch/` only); data is copied from `evals/` only, its path
   given by `EvalData` (`directory()`, `file()`), never built in the step.
5. A test (`tests/Eval/StepsTest.php` and its neighbours).

## Running from the console

```bash
docker compose exec -T php bin/console eval:run evals/schemas.feature --label=before-diagrams
docker compose exec -T php bin/console eval:run evals/schemas.feature --label=after-diagrams
docker compose exec -T php bin/console eval:compare before-diagrams after-diagrams
```

| Option | Meaning |
|---|---|
| `--runs=N` | Runs per scenario (default: the file's `@runs:N`, else 10) |
| `-c`, `--connector=<n>` | The connector to evaluate, by its number in the admin section "Connectors" (default: the default connector, else the first OpenRouter one) |
| `--model=<id>` | OpenRouter connector only: another OpenRouter model for this series (e.g. `deepseek/deepseek-v4-pro`) |
| `--provider=<a,b>` | OpenRouter connector only: the providers allowed to serve it, no fallback |
| `--label=<name>` | The series' name (letters, digits, `.`, `_`, `-`); default: file, model and time. An existing label is refused |
| `--scenario=<text>` | Only the scenarios whose title contains this text |
| `--without-additions` | Without the admins' additional instructions (kept by default) |

`eval:run` prints one line per trial, then per scenario: pass rate (EXTRA included), the Wilson 95 % interval, EXTRA
count, seconds, tool calls, output tokens and dollars per trial. `eval:compare` puts two series side by side per
scenario and calls them "different" only when their intervals do not overlap.

From the console only the harness's monthly dollar net applies (no account, so no share nor turn budget): a series that
reaches it fails its remaining trials. A series on a local model keeps the GPU busy and can make the host unusable.

## Running from the admin

The "Evaluate" button of a connector (section "Connectors") and of a model's provider (section "OpenRouter") opens
`/admin/evals/new` (`EvalLauncher`): tick the eval files (`EvalCatalog`: the project's files, never a typed path; the
buttons above the list replace the selection with every file, the files of one language, or none), the
runs per scenario (1 to 50), whether the admins' **additional instructions** are used (a box shown when there are some,
unticked: the series then measures the model with Ernest's prompt alone and compares with any other; ticked, the
series' page says so) and, for a paid model, a **cost cap**, proposed at 1.5 × the estimate (`EvalEstimator`: the
mean cost of the file's past trials on that model, else its mean tokens at the model's price).

- `EvalQueue` resolves the model and providers now, writes the `eval_series` row, then one `EvalTrialRequested` per
  trial (run 1 of every scenario first) on the **`background`** transport, which the worker consumes after `async`: a
  chat turn waits at most for the trial in progress.
- `EvalTrialHandler` runs each trial with the series' connector, model and providers, and closes the series at its last
  trial, at `cost_cap` once the cap is reached, or `cancelled` if its connector was deleted. Statuses: `queued`,
  `running`, `done`, `cancelled`, `cost_cap`, `rate_limited`.
- The "Evals" page (`/admin/evals`) lists every series, console ones included (badge "console"), with progress, pass
  count, cost and "Cancel" (a series stops before its next trial); a series' page shows its results, a comparison with
  another series and each trial's transcript. Finished series can be deleted (with their trials, the `turn_metrics` of
  their conversations and their transcripts; `model_call` rows stay).
- **Score**: a finished series gets a percentage, the mean of its scenarios' pass rates (each scenario weighs the same),
  shown with the scenario count and the cost of a trial (`SeriesScores`). It appears in the series list, on a series'
  page, as a badge in the OpenRouter list and on each connector's card (latest finished series of its model). Two scores
  compare only on the same files; a cancelled or stopped series has none.

## What a series keeps

| Where | What |
|---|---|
| `eval_series` | The series: label, files, connector, model, providers, runs, status, cost cap, frozen system prompts and additional instructions |
| `eval_trial` | One row per trial: file, scenario, number, model, conversation id, verdict, each check (phrase, verdict, short detail), error, duration. No model text |
| `turn_metrics` | The trial's turns (duration, tool calls, retries, tokens, outcome) |
| `model_call` | Its cost on a paid model |
| `var/evals/<label>/` | One transcript per trial: the checks on top, then the conversation. **Read the failures' transcripts**: a rate says nothing of *why* |

The trial's conversation, history, work directory and sandbox session are deleted at its end.

**Frozen system prompts.** A series freezes the system prompt of each locale when it is queued (the connector's
override, else the global one, else the default; `SystemPrompts::freeze()`, one hash per locale in
`eval_series.system_prompts`, texts in `system_prompt`). Every trial uses those texts: changing the prompt in the admin
during a series does not change it, and two series compare knowing which prompt each had
([system-prompt.md](system-prompt.md)).

The admins' **additional instructions** are frozen apart (`SystemPrompts::freezeAdditions()`, `eval_series.additions`,
empty when the series runs without them). They change what every scenario measures: "ask for the child's class first"
made three models fail the same five scenarios, which expect an answer (series of 2026-12-22). Test them with a file of their own
(`additions_from`), not by running the others with them.

**Rate-limited trials.** A trial refused by OpenRouter's rate limit (a 429 still refused after the client's own waits,
see [connectors.md](connectors.md)) measures nothing about the model, so it is never recorded as wrong: it is queued
again a minute later, and at the fourth refusal the series stops as `rate_limited` (`EvalTrialHandler::MAX_REQUEUES`).
`eval:run` does the same in place and exits with a failure. The paid calls of an abandoned attempt still count towards
the cost cap.

## Method

- **Exact toolbox definitions.** Measure through `eval:run` (container services `ai.toolbox.<agent>`), never a
  simplified copy of the tools in a script: a model's mistakes depend on the exact wording and schema.
- **At least 10 runs per variant**, same connector, same file, same data. 5/10 against 6/10 is noise: read the
  intervals (`eval:compare`). On 10 runs, 4/10 (17–69 %) and 8/10 (49–94 %) still overlap.
- **One variant at a time**: a baseline label before the change, one after, nothing else changed in between.
- **Read the failure modes** in `var/evals/<label>/`, not only the rates, and report both before keeping a change.
- **Synthetic data only**; never a real user's document.
- **Paid series cost money and local series occupy the GPU**: ask before starting one.
- **Record the result** next to what changed (a code comment: model, before → after, runs, labels).

### Measuring a model-facing change

1. Baseline: `eval:run evals/<file>.feature --label=before-<topic>`.
2. Make the change. `eval:run` starts a fresh process, so evals need no worker restart (the web chat does).
3. If a tool description changed, `ToolDefinitionsGoldenTest` fails until its snapshot is regenerated;
   `ToolboxWiringTest` checks what the model is given.
4. Variant: `eval:run … --label=after-<topic>`, then `eval:compare before-<topic> after-<topic>`.
5. Compare rates, intervals and failure modes; then regenerate the golden snapshot and commit both:

```bash
docker compose exec -T php env UPDATE_GOLDEN=1 php bin/phpunit tests/Tool/ToolDefinitionsGoldenTest.php
```

## Traps

- **A code change during a series crashes it**: in dev, the first request after a change rebuilds the container and,
  after two rebuilds, deletes the one the running command still loads ("Failed to open stream"). During a series,
  change nothing under `src/`, `config/`, `templates/`, `translations/`.
- **`--no-debug` reads the compiled container without checking it is fresh**: after a bundle or dependency change, run
  `cache:clear` first (no running turn, see AGENTS.md "Traps"), or stay in debug.
- **Memory**: `eval:run` resets the services after each trial (`EvalRunCommandTest::testATrialLeavesNoMemoryBehind`
  guards it). For a very long series: `php -d memory_limit=512M bin/console eval:run …`. A fatal error skips the
  trial's cleanup: delete its work directory (`workspace/_shared/conversations/<uuid>`), its `ai_conversations` row and
  its sandbox session by hand; its series stays `running`, cancel it from the page.
- **Scoring is a heuristic**: `Amounts` reads numbers in free text; an `EXTRA` trial also gave another amount ("also …"
  in its detail).
- **Phantom tool calls are invisible** on Ollama: it drops calls to unknown tools and the turn looks empty. Detect them
  on Ollama's raw API (`http://ollama:11434` from the `php` container), not in the harness's logs.
- **Timeouts**: more than 300 s without a byte gives "Idle timeout reached": the trial is `WRONG` with the error.
- **Sandbox sessions**: each trial's session is stopped at its end; still grep the transcripts for internal errors of the
  sandbox (the harness note "internal error") before trusting a series.
- **A label is a series**: to delete a console test series, use the admin's "Evals" page (or remove its `eval_trial`
  rows, the `turn_metrics` of its conversations and `var/evals/<label>/`).
- **`ToolDefinitionsGoldenTest` freezes the tool definitions but measures nothing**: regenerate it only after the
  measurement.

## How to verify the eval engine

```bash
docker compose exec -T php bin/phpunit tests/Eval tests/Command/EvalRunCommandTest.php
```

A run with `--runs=1` checks the plumbing only; never report a result from it.
