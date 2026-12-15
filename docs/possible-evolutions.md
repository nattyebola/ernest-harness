# Possible evolutions

Ideas that are not planned. Each one lists what it would bring and what has to be settled before writing code.
Anything that changes what the model reads needs eval runs ([evals.md](evals.md)); architecture choices are submitted
before coding ([AGENTS.md](../AGENTS.md#working-method)).

## Reasoning effort

Let the admin or the user set how much a model reasons. Today Ernest sends nothing (neither `reasoning` to OpenRouter
nor `think` to Ollama): every model follows its own default. Ernest already knows whether a model accepts `reasoning`
(`OpenRouterModel::$supportedParameters`).

To settle:
- **Where it is set**: per connector in the admin, per conversation in the composer, or both.
- **Values**: "model default" (nothing sent), then `low` / `medium` / `high` for OpenRouter; for Ollama only on/off
  (`think`), except a few models that accept levels. Hidden or disabled for a model that does not accept it.
- **How it is sent**: an input processor like `ConnectorInputProcessor`, after checking in `vendor/symfony/ai-*` that
  the OpenRouter and Ollama bridges pass the option through.
- **Cost**: reasoning tokens are billed as output tokens, so they count in the share, the per-turn budget and the "$";
  a high effort can exhaust a per-turn budget quickly.
- **Display**: whether the reasoning is shown in the bubble (it is not today).
- **Metrics**: record the effort in `turn_metrics` and in eval series, like the system prompt's hash, to compare.

## Sub-agents

An agent exposed to another one (symfony/ai's `Subagent`), e.g. a "researcher" that explores the workspace and returns
only a summary, to protect the main agent's context. (`MultiAgent` routes a whole message to a specialised agent: it
does not protect the context.)

To settle:
- **Interface**: `Subagent` is a tool, against "the terminal is the only interface". Options: a second tool, a block
  recognised by `src/Terminal/` (e.g. ```` ```research ````), or a sandbox command that calls Ernest back. Preferred
  lead: a block of the terminal protocol.
- **Its terminal**: the conversation's bash session (shared state) or a second jail, read-only or not; one command at a
  time per conversation (the conversation lock).
- **Outside `TurnRunner`**: `Subagent::__invoke()` calls `$agent->call()` without streaming (no retries, no turn
  guards). Check that the terminal protocol works without streaming and that `SharingGuard` and `ModelCallRecorder`
  see its calls.
- **Cost**: a sub-agent multiplies a turn's tokens; the per-turn budget is reached sooner.
- **Display**: what to show of its activity in the bubble (`TurnProgress`, `LivePublisher` do not know it).
- **Model**: the main agent's or a cheaper one.
- **Lossy summary**: the main agent can no longer check figures; at least, raw results written to `scratch/`.
- **Evals**: a scenario that shows the gain (a workspace large enough to overflow the context today).

## Steering the agent during its turn

A message sent during a turn would be read by the model at its next round, right after its commands' results, instead
of waiting for the end of the turn (today the composer refuses it until then, and keeps the text). **Blocked upstream**: symfony/ai does not let a
message be added between two rounds (`Execution\Runner` keeps its own copy of the messages). Requested in
[symfony/ai#2869](https://github.com/symfony/ai/issues/2869), pull request
[symfony/ai#3014](https://github.com/symfony/ai/pull/3014) (event `BeforeToolRoundContinuation`, also useful to compact
during a turn). Once merged and upgraded on purpose: an `#[AsEventListener]` adds the conversation's pending messages,
the message store records them, the thread shows them in place. A decorator of the platform that re-inserts messages is
ruled out (a second history the store and the thread would not see).

To settle: which messages steer the turn and which stay a next turn, the display in the running bubble, the effect on
`turn_metrics`; evals where the model reads a user message in the middle of its work.

## Docker Model Runner instead of Ollama

The local model is tied to Ollama's own API (strict context `OllamaStrictContextClient`, generation limit
`OllamaGenerationLimitInputProcessor`, VRAM `OllamaMemory`, `ContextOverflow`, `HealthController`). Docker Model Runner
offers models as pinned OCI artefacts, a `models:` block in Compose, an OpenAI-compatible API and symfony/ai's
`dockermodelrunner` bridge. Blocked while it does not support ROCm (or a proven Vulkan backend) on recent AMD GPUs.
Prototype: a Model Runner service next to `ollama`, the same model, evals on ≥ 10 runs; a request longer than the window
must return an error, never be truncated.

## MCP

External tools through symfony/ai's MCP support. It could also serve the `wikipedia` command without the model seeing
the difference: the terminal stays the only interface.

## Long-term memory / RAG

symfony/ai's Store component, configured but empty. Reference documents chosen by the admins are read as files instead
([the library](architecture/sandbox.md#the-library)); an account's own files already outlive its conversations.

## An all-in-one sandbox

Replace the home-made sandbox (gVisor container, bubblewrap jails, sessions, quotas and the process guard of
`src/Sandbox/`) with a solution that does all of it as one piece. It would take over the limits listed as debts X1 to
X4 ([technical-debt.md](technical-debt.md)).

## Scalability

Measure before changing anything: the number of simultaneous users aimed at, the duration and memory of a real turn
(`docker stats`), PostgreSQL writes per second during two turns; then lift the bottlenecks in order (workers W0, then the
sandbox X1 to X4). See [architecture/scalability.md](architecture/scalability.md).

## More languages

The interface, the system prompt and the evals' vocabulary exist in English and French (`translations/*.xlf`). Another
language means a new set of translation files, the system prompt in that language (measured by evals), and the stemmer
configuration of the full-text search ([architecture/back.md](architecture/back.md)).

## Eval leads

- An ambiguous question is answered with a ```` ```choices ```` clarifying question only part of the time.
- A formula is not always put in a ```` ```math ```` block (the quadratic formula is sometimes written in Unicode):
  the order of the system prompt's sections may matter.
- In 3D scenes, the `on` option (an object carried by another) is rarely chosen spontaneously.
- The eval files are written in French; English examples would help English-speaking contributors.
