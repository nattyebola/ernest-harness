# Connectors

Read before touching `config/packages/ai.yaml`, `Entity\Connector`, `src/Model/`, `src/OpenRouter/` or
`src/Attachment/`. Rules: [AGENTS.md](../AGENTS.md), "Models and connectors".

The models Ernest offers are **connectors** an admin sets up in the admin section "Connectors" (`/admin/connectors`),
never installed models nor lines of `ai.yaml`. A chat connector is OpenRouter (online, paid) or the local Ollama (free);
several of each may exist, and a connector's model is chosen once the connector is added. The voice connectors (speech,
transcription) live in the same table but are described in [voice.md](voice.md).

## Pieces

| Piece | Where | What |
|---|---|---|
| Connector | `Entity\Connector` (table `connector`) | Type, model (null until chosen), pinned providers (OpenRouter), `enabled` switch, `default` flag, `pseudonym`, `pendingModel` and `failure` (Ollama downloads), `systemPrompt` override (embeddable `SystemPromptOverride`), `voice` (speech only), who changed it last |
| Types | `Model\ConnectorType` | `openrouter`, `ollama`, `speech`, `transcription`; `agent()` (the ai.yaml agent, throws for a voice type), `platform()`, `isLocal()`, `isVoice()`, `chat()` |
| Agents | `config/packages/ai.yaml` | `open_router` and `ollama`, one per chat type: same prompt (`&assistant_prompt`), same single tool (`&assistant_tools`), same message store, `max_tool_calls: 30`. Their `model` is a placeholder |
| Model of a call | `Model\ConnectorInputProcessor` (priority 20, both agents) | Puts the current connector's model on the call and, for OpenRouter, the `provider` option (its pinned providers, no fallback) |
| Current choice | `Model\ModelChoice` (state), read through `Model\ModelSelection` | Which connector, and possibly which other model and providers (console), this call goes through. `TurnRunner` chooses the turn's connector and resets it after; the console commands and the evals choose first. One answer for the agent call, the compaction summary, the context window, the sharing guard and the metrics; `connectorFor()` gives the connector a model is called through |
| Catalog | `Model\ModelCatalog` | The chat connectors that have a model, in the order they were added: key, type, agent, model, providers, platform; `labelOf()` (the pseudonym, else model · providers; Twig `model_label()`) for users, `adminLabelOf()` ("pseudonym (model · providers)"; `model_admin_label()`) for the admin and the console |
| Admin actions | `Model\Connectors` | `add()`, `chooseOpenRouter()`, `download()`, `cancelDownload()`, `makeDefault()`, `rename()`, `delete()`, `deleteUnusedModel()`, `unusedModels()` |
| Availability | `Model\ModelAvailability`, `Model\ConnectorBackends` | See "Availability" |
| Admin UI | `Twig\Components\ConnectorList`, `OpenRouterCatalog`, `Admin\ConnectorController` | Section "Connectors" (cards) and section "OpenRouter" (`/admin/openrouter`) |

A connector's **key** (its id as a string) is what conversations, `User::$modelAccess`, eval series and trials and
`turn_metrics` store (column `agent`, a name older than connectors). `ConnectorRepository::ordered()` and `findByKey()`
return chat connectors only, so nothing that lists models ever sees a voice connector.

A connector's **pseudonym** is what users see instead of the model (composer, conversation header, "model unavailable"
alert): at most `Connector::PSEUDONYM_LENGTH` (40) characters, unique among chat connectors case ignored, blank = none
(`Connectors::rename()` returns `PSEUDONYM_TOO_LONG` or `PSEUDONYM_TAKEN`). The technical name shows in the admin only.
Each card also shows the score of the last finished eval series of its model ([evals.md](evals.md)).

## In the admin

- **Add**: "Add an OpenRouter connector" opens the section "OpenRouter" for it, where a provider of a model is chosen
  ("Choose"; refused for a model or provider without tools: `OpenRouterModelList::assertServesTheTerminal()`). "Add an
  Ollama connector" opens a field for a model name of Ollama's library, downloaded by the worker (see "Local (Ollama)").
  A connector without a model is offered to nobody.
- **Change the model**: "Choose the model" on the card. Its conversations use the new model from their next model call.
- **Default**: "Make default" (`Connectors::makeDefault()`, one at most). `ModelCatalog::defaultName()` returns it,
  else the first OpenRouter connector, else the first connector; a connector whose service is down is passed over and
  the next one in that order stands in. It is the model of `agent:chat`, `agent:ping` and `eval:run` without `-c`, and a
  new conversation's preselected model when the account may use it (otherwise the first model available to the account).
- **Turn off**: the `enabled` switch (`ModelAvailability::setEnabled()`) makes the connector unavailable to everyone and
  stops its queued and running turns (`TurnStopper::stopTurnsOn()`, see
  [architecture/worker.md](architecture/worker.md)); turning an Ollama connector off unloads its model from VRAM
  (`OllamaMemory`).
- **Delete**: refused while a turn of one of its conversations is queued or running, and while an open eval series uses
  it. Its conversations keep the key, show "removed model" and ask for another one at their next message; every
  account's right to it is forgotten. A voice connector is never deleted (`Connectors::delete()` throws, the controller
  answers 404).

A new connector type (another platform) is a case of `ConnectorType`, an ai.yaml platform and agent, and the input
processors that target an agent by name (below). Untargeted input processors apply to every agent automatically.

## Availability

A chat connector is usable by an account when three things hold (`ModelAvailability`):

| Level | Decided by | Code |
|---|---|---|
| Global switch | An admin, section "Connectors" | `Connector::$enabled` |
| Its service answers | `ConnectorBackends::isUp()` | Ollama: `GET /api/version`, 2 s timeout, verdict kept 30 s (10 s after a failure) in the Valkey pool `backends.cache`, shared by site, worker and console. OpenRouter (and voice): `OPENROUTER_API_KEY` not empty |
| The account's right | An admin, the account's page | `User::$modelAccess`; by default local allowed, online refused (see [users.md](users.md)) |

`isEnabled()` combines the first two. The two kinds are independent: a stopped Ollama or a missing key makes only that
type's connectors unavailable everywhere (model choice, turns skipped by `AgentTurnHandler`, console, evals); the
section "Connectors" greys out adding that type with a note and marks its connectors "Unavailable"; the other kind keeps
working.

## Local (Ollama)

The `ollama` Compose service is optional (profile `ollama`: `COMPOSE_PROFILES=ollama` exported in the shell where the
host has a supported AMD GPU; ROCm image, memory capped by `OLLAMA_MEM_LIMIT`). Without it, Ernest runs on OpenRouter
alone. The cap holds because `LLAMA_ARG_NO_HOST=1` keeps llama.cpp's buffers in the container's memory (debt M3), and
`oom_score_adj: 1000` makes Ollama the kernel's first victim if the host runs out of memory anyway. The VRAM rule
below is the only guard for the GPU: Ollama reserves no VRAM for the desktop, and a model it accepts can fill the card.
Local models are free, allowed to every account by default and never limited by the token quotas. They are noticeably
weaker than current OpenRouter models at terminal work (exploring files, chaining commands, writing the
answer blocks), so OpenRouter is the default; run the evals before relying on one ([evals.md](evals.md)).

### Downloads

`Connectors::download()` checks the name (`OllamaModels::NAME_PATTERN`; a name starting with a host must start with
`hf.co` or `huggingface.co`, `OllamaModels::HOSTS`), makes it Ollama's own (`qwen3` → `qwen3:latest`; a name of
Ollama's registry is lowercased, since the registry ignores the case: `OpenLLM-France/X:8B` → `openllm-france/x:8b`;
a Hugging Face name keeps its case; names are compared with `OllamaModels::isSame()`, case ignored, as Ollama does on
its disk), checks the VRAM
rule, sets `Connector::$pendingModel` and dispatches `Message\OllamaPullRequested` on the `async` transport: the worker
downloads it (`MessageHandler\OllamaPullHandler`, `/api/pull` streamed, idle timeout 120 s, no maximum duration), so a
chat turn waits for a download to finish. Progress is written at most once a second to `downloads.cache`
(`OllamaDownloads`) and shown on the card.

At the end, a model without the `tools` capability is refused (`Connector::NO_TOOLS`) and deleted again; otherwise the
connector switches and its former model leaves the disk unless another connector (or an open eval series) uses it.
The switch is one conditional UPDATE (`WHERE pending_model = <model>`): a cancel ("Cancel" on the card), another name or
a deletion made meanwhile wins, and what was downloaded is deleted if unused. The handler never throws: a failure lands
in `Connector::$failure`. While any turn runs or waits on a local model, deleting a model is put off by a minute
(`OllamaModelDeletionRequested`). Models on Ollama's disk that no connector uses are listed at the bottom of the page,
with "Delete".

A worker restart cuts a download; Messenger hands the message out again after its `redeliver_timeout` (1 hour) and the
pull resumes, unless the download was cancelled meanwhile. Check for running downloads before restarting the worker
(AGENTS.md, "No running turn").

### VRAM rule

A model is downloaded only if it fits **alone** in the VRAM Ollama may use (Ollama swaps models), estimated before the
download (`Model\OllamaFit` → `Model\VramCheck`):

- need = size at Ollama's registry (`OllamaRegistry`: manifest layers, `registry.ollama.ai` or the host the name starts
  with) × `ratio` + `overhead_mib` (`app.ollama_vram`: 1.2 and 2048, room for the context and compute buffers);
- available = GPU total − used + what Ollama's loaded models take (`OllamaMemory::vramInUse()`: Ollama unloads them for
  another one), read in the amdgpu sysfs (`GpuMemory`, `app.gpu_sysfs`; AMD only).

Verdicts: `fits`, `too_big`, `unknown_model` (404 at the registry), `registry_unreachable` (refused too), `gpu_unknown`
(no readable GPU: allowed). The available VRAM shows at the top of the page; the link under the name field opens
Ollama's library filtered on models with tools and the largest size bucket (8, 16, 32 or 64 GB) the GPU's total holds.
The number of Ollama connectors is not capped otherwise.

### Strict context and limits

- `Model\OllamaStrictContextClient` decorates `ollama.chat.client` and adds `truncate: false`, `shift: false` to every
  `/api/chat`: Ollama otherwise truncates a long request and drops half the context mid-generation without a word. An
  overflow is an error, shown as "context full" (`Context\ContextOverflow`).
- `Context\OllamaGenerationLimitInputProcessor` (targets the `ollama` agent **by name**) sets `num_predict` 4096; another
  Ollama agent would need its own attribute.
- `ollama.chat.client`: `timeout` and `max_duration` 300 s (`config/packages/framework.yaml`).
- The context window of every Ollama model is `OLLAMA_CONTEXT_LENGTH` (`compose.yaml`), which must equal the `default`
  of `app.context_windows` (`config/services.yaml`), or the gauge and thresholds count on another window.
- Ollama silently drops calls to unknown tools and restarts tool call ids at 0 in each response (AGENTS.md, "Traps").

## OpenRouter

One API key for every OpenRouter connector (`OPENROUTER_API_KEY` in `.env.local`). Platform `openrouter` in `ai.yaml`,
HTTP client `openrouter.client` (`timeout` and `max_duration` 300 s), catalogue `App\OpenRouter\OpenRouterModelCatalog`
(`model_catalog.service`), fed by `OpenRouterModelList`: `GET /api/v1/models` kept a day in the Valkey pool
`openrouter.cache` (the previous list kept if a refresh fails, unknown modalities ignored; with the key, OpenRouter lists
only the models the account's privacy settings allow). A model's providers (`/api/v1/models/{id}/endpoints`) are kept 10
minutes.

- **Model and provider** are chosen in the section "OpenRouter": one provider pinned, no fallback (another provider may
  serve a more quantized model). The choice applies to every call of the connector, compaction summaries included.
- **Context window**: the pinned provider's, as OpenRouter gives it (`OpenRouterModelList::contextWindow()`, the
  smallest of the pinned ones), unless `app.context_windows` names the model (a cap). Read through `ContextWindows`.
- **Another model for one run**: `agent:chat`, `agent:ping` and `eval:run` take `-c <connector>`; `agent:chat` and
  `eval:run` also take, for an OpenRouter connector, `--model=<OpenRouter id>` and `--provider=<list>` (comma-separated,
  no fallback), which pass in front of the connector's own model for that run (`ModelChoice`):

```bash
docker compose exec php bin/console agent:chat -c 1 --model=deepseek/deepseek-v4-pro --provider=deepseek
docker compose exec -T php bin/console eval:run evals/fichiers.feature -c 1 --model=<id> --provider=<provider>
```

### The "OpenRouter" admin page

`Twig\Components\OpenRouterCatalog` (`/admin/openrouter`): the account's balance and the month's spend at the top
(`OpenRouterAccount`, `/api/v1/credits` and `/api/v1/key` with the ordinary key, kept 5 minutes), then the models that
accept tools, 15 per page in a bordered table, compared on **one turn of Ernest**:

- **The typical turn** (`TurnProfiles`): average input tokens, cached share, output tokens and model calls of the
  answered turns of OpenRouter models in `turn_metrics` over 30 days; `app.turn_profile` while fewer than 50 such turns
  exist. A model with 20 turns of its own keeps the typical tokens but uses its own cached share and measured duration.
- **A turn is the mean over the providers the filters keep** (`ProviderFilter`), never the cheapest provider: tools
  always, then filters on the page and in the URL, defaults in `app.provider_filter` (`minimum_bits: 8`, unknown
  precision accepted; `minimum_uptime: 99.0`; `maximum_seconds: 25.0`, a turn estimated from the provider's median
  latency and throughput; `premium_tiers: false`, the "fast" and "priority" tiers out; 0 turns a limit off). Every
  provider of the catalogue is read for it (`endpointsOf()`, in parallel).
- **Columns**: intelligence (Artificial Analysis Intelligence Index, relayed by OpenRouter, shown with its attribution),
  cost of a turn (list and real price), intelligence per cent with a "best at its price" mark (no cheaper model has a
  better index), duration (measured, else estimated), throughput, latency, context. The list and a model's providers
  sort by their column headers (asc/desc, unknown values last). A model's providers show their turn, intelligence per
  cent and why they are set aside.
- **The estimated duration is approximate**: calls × median latency + output ÷ median throughput, averaged over the
  providers kept (`TurnProfile::estimatedSeconds()`). It overestimates measured turns by 15 to 60 % and ignores the
  time commands take; no correction factor is applied until enough paid models have measured turns to calibrate one
  (`TurnMetricsRepository::answeredTotalsPerModel()`).
- "Evaluate" queues an eval series for a model ([evals.md](evals.md)).

### Exact costs

Every call billed by OpenRouter gets a `model_call` row with OpenRouter's exact `usage.cost`, never an estimate from a
price list:

1. `OpenRouter\OpenRouterBillingListener` (symfony/ai's `ResultEvent`, right after the HTTP call) swaps in
   `OpenRouterResultConverter`, which fills the generic converter's `yieldChunkMetadata()` extension point: cost, real
   provider and generation id land in the result metadata (`openrouter`), then on the stored assistant message.
2. `OpenRouter\ModelCallRecorder` (`ResultConvertedEvent`) writes one `ModelCall` row per call, with the worker's account,
   conversation and turn as plain ids (none from the console), so that totals survive deletions. A failed write is
   logged and never breaks the turn. `model_call.kind`: `chat`, `speech` or `transcription`. It also records each chat
   call's size as sent (`sent_chars`, `SentSize`), which `TokenCalibration` uses to count the context from the
   provider's figures ([architecture/back.md](architecture/back.md)).
3. **Streams**: the row is written at the first chunk (estimated at 0, with the generation id) and settled by the last
   one (`ModelCall::settle()`). A stream cut by "Stop" or an error never gets there: `Message\GenerationCostRequested`
   (delayed 90 s) reads its cost and tokens from `GET /api/v1/generation`.
4. **Speech**: OpenRouter gives a speech call's cost only minutes later, so its row is first an estimate
   (`OpenRouterSpeechResultConverter`: price per character × characters, `ModelCall::$estimated`), then corrected by
   `MessageHandler\GenerationCostHandler` (`GenerationCostRequested` delayed 2 minutes, asked again every 2 minutes, 15
   attempts; then the estimate stays, with a warning on the `agent` channel).

`agent:ping` deletes the history it stored; its cost stays recorded. Rows are never deleted with test data: the money
was spent.

### Real price

OpenRouter adds nothing per token: it takes a fee on each credit top-up, and VAT applies to credits and fee. The admin
shows list prices and the **real price** (`OpenRouter\OpenRouterBilling`), and every "$" shows the real price
([users.md](users.md)):

```text
real = list price × (1 + max(fee_rate, fee_minimum / top_up)) × (1 + vat_rate)
```

Configured in `app.openrouter.billing` (`config/services.yaml`; the API does not give these figures): `fee_rate` 0.055,
`fee_minimum` 0.80 (dollars), `vat_rate` 0.20, `top_up` 10.0 (the usual top-up, in dollars). With these values the
minimum fee wins: × 1.08 × 1.20 = × 1.296.

### Prompt cache

Every call of the `open_router` agent asks for the prompt cache, for every model (some providers cache only when asked,
others cache anyway and ignore the request):

- `OpenRouter\PromptCacheInputProcessor` (targets `open_router` **by name**) sets `cache_control: {type: ephemeral}` at
  the top of the request: a cache point on the last block, read back by the next call of the same turn (5 minutes).
- With that option, `OpenRouter\CachedSystemMessageNormalizer` sends the system prompt as one text block with its own
  cache point, read back by the next turns. That is why injected context goes into the last user message, never the
  system prompt ([system-prompt.md](system-prompt.md)).
- Compaction summaries do not ask for it (sent once). The normalizers are wired into the platform's contract by
  `DependencyInjection\OpenRouterContractPass` (see [technical-debt.md](technical-debt.md)).

Cached tokens still count as tokens in the quotas: the cache lowers dollars, not a share's tokens.

### Learned rate limit

Nothing tells OpenRouter's per-model limit before a 429, so the first 429 teaches it:

- `OpenRouter\OpenRouterRateLimitedClient` decorates `openrouter.client`. On a 429 it reads the per-minute limit
  (`RateLimitNotice`: `X-RateLimit-Limit` in the headers or `error.metadata.headers`, else "limited to N requests per
  minute" in the message), stores it for a day per model in the Valkey pool `ratelimits.cache` (`OpenRouterRateLimits`,
  shared by site, worker and console), empties the bucket, waits the longer of the 429's hint (`Retry-After`,
  `X-RateLimit-Reset`, else 60 s) and the retry's slot, and sends the call again, 3 times at most. A wait over 120 s
  (a daily cap) is not waited: the 429 reaches symfony/ai.
- Once a limit is known, every call waits for its slot in a token bucket (burst = limit / 10, then evenly spaced).
- A 429 is not a turn: OpenRouter neither processed nor billed it, so resending is safe; turns themselves are never
  retried. An eval trial still refused is queued again a minute later, never recorded as wrong.
- Built on `AsyncResponse` (symfony/ai wraps the client in an `EventSourceHttpClient`): never read the response inside
  `request()`.

`OpenRouter\OpenRouterAudioClient` (also a decorator) bounds the audio calls (`v1/audio/speech`,
`v1/audio/transcriptions`), made while a page waits: `max_duration` 20 s, idle timeout 10 s.

### Watching the API's shape

OpenRouter's answers are watched, not trusted. Every reader declares the shape it reads (a Validator `Collection` with
extra fields allowed, `shape()` next to the reader: `OpenRouterModel`, `OpenRouterEndpoint`, `OpenRouterPricing`,
`VoiceModel`, private shapes in `OpenRouterAccount`, `OpenRouterVoiceModels`, `GenerationCostHandler`,
`OpenRouterResultConverter`, `Transcription\ResultConverter`) and passes fresh answers (never cached ones) to
`OpenRouter\OpenRouterPayloads` (`check()`, `checkEach()`, `unexpected()`), which logs one warning per field and per
check on the `openrouter` channel and changes nothing. A new reader does the same.

### Checking OpenRouter's API

OpenRouter publishes no changelog nor deprecation policy; its OpenAPI spec (`https://openrouter.ai/openapi.json`) is
the only machine-readable source. Now and then (never in CI: any change of the spec would fail a push), by hand:

1. **The documented side**: `bin/console app:openrouter:contract` downloads the spec, flattens the operations Ernest
   calls into one line per field (`OpenRouter\OpenApiContract`: type, `required`, `deprecated`, short enums;
   descriptions dropped) and diffs it with the committed reference `config/openrouter/contract.txt`. It fails when they
   differ. Sort each change:
   - **breaking**: an operation missing or deprecated; a field a reader uses removed, renamed, of another type, no
     longer `required` or deprecated; a request field newly `required`; an enum value Ernest sends removed. Find the
     reader in the table below and `grep` the field;
   - **opportunity**: a new field or operation that would resolve a debt or replace a guess (an estimate, a default);
   - **noise**: anything else.

   Once reviewed (and the breaking ones fixed), `--update` writes the new reference, committed with the change.
2. **What really arrived**: the warnings of the `openrouter` log channel (above), e.g.
   `grep -h "openrouter.WARNING" var/log/dev-*.log | sort | uniq -c | sort -rn`. Each is an API change the spec did not
   announce, or a shape that asks for too much. Response headers (`X-Generation-Id`, `X-RateLimit-*`) are not in the
   spec: the logs are their only watch.
3. **symfony/ai's bridge**: `composer outdated 'symfony/ai-*'`, then the release notes of `ai-open-router-platform`,
   `ai-generic-platform` and `ai-platform`: a feature the bridge now supports may replace our own code (debts D1, M2).
   Upgrade on purpose, following the `cache:clear` order of [AGENTS.md](../AGENTS.md#traps-not-to-repeat).

When a reader starts calling a new operation, add it to `OpenApiContract::OPERATIONS` and to this table, then
regenerate the reference in the same change.

| Operation | Read by |
|---|---|
| `GET /models` (also `?output_modalities=speech\|transcription`) | `OpenRouterModelList`, `OpenRouterModel`, `OpenRouterPricing`, `OpenRouterVoiceModels::prices()` |
| `GET /models/{author}/{slug}/endpoints` | `OpenRouterModelList::endpoints()`, `OpenRouterEndpoint`, `OpenRouterPercentiles`, `ProviderFilter`, `OpenRouterVoiceModels::providerPrices()`, `VoicePrice` |
| `GET /credits`, `GET /key` | `OpenRouterAccount`, `OpenRouterBalance` |
| `GET /generation` | `MessageHandler\GenerationCostHandler` |
| `GET /audio/speech/models`, `GET /audio/transcriptions/models` | `OpenRouterVoiceModels`, `VoiceModel` |
| `POST /audio/speech` | the bridge's `Speech\ModelClient`, `OpenRouterSpeechResultConverter` |
| `POST /audio/transcriptions` | `Transcription\ModelClient`, `Transcription\ResultConverter` |
| `POST /chat/completions` | the bridge (`ai-open-router-platform`, `ai-generic-platform`), `OpenRouterResultConverter`, `PromptCacheInputProcessor`, `CachedSystemMessageNormalizer`, `Model\ConnectorInputProcessor`, `OpenRouterRateLimitedClient`, `RateLimitNotice` |

### Photos and PDFs shown to the model

A photo (JPEG, PNG, WebP) or PDF joined in the composer is stored in the conversation's `scratch/` **and** shown to the
model when the model can read it; the file manager stores without showing. An eye on the attachment's chip says so.

| Step | Class | What |
|---|---|---|
| Can the model read it? | `Attachment\ReadableKinds` | From the model's input modalities in OpenRouter's catalogue; none for a local model (it gets the file name only, in the question) nor for a model the catalogue does not know |
| Reduce a photo | `Attachment\PhotoReducer` (in `php`, GD) | Turned upright, reduced to `MAX_SIDE` 1 600 px, re-encoded without metadata; refused when it cannot be (never kept with its position data) |
| Count PDF pages | `Attachment\PdfPages` | `pdfinfo` run in the sandbox (a PDF is never parsed in `php`); `Attachment::MAX_PDF_PAGES` 20 |
| Reference in the history | `Attachment` (`harness_attachments` metadata) | Path, media type, SHA-256: never the base64 in `ai_conversations` |
| Send | `Attachment\AttachmentsInputProcessor` (−55, `open_router` agent only) | Reads each file again at every call, after its question's text: the `Attachment::MAX_SENT` (4) latest, a cache point on the latest, a file changed or gone since it was joined left out (SHA-256). Before the injected context, so the prefix stays cacheable. Written in OpenRouter's format by `AttachmentNormalizer` |
| Count | `TokenEstimator` | 1 600 tokens a photo, 2 000 a PDF page |

While the model sees an attachment, the `UngroundedAmounts` guard checks nothing (the model reads amounts no tool can
show; see [architecture/worker.md](architecture/worker.md)).

## How to verify

```bash
docker compose exec -T php bin/phpunit tests/Model tests/OpenRouter tests/Attachment
docker compose exec -T php bin/console agent:ping -c <key>   # one model call, its tokens and cost
```

Logs: channel `agent` (calls, rate limits, cost corrections) and `openrouter` (unexpected answer shapes) in
`var/log/dev-<YYYY-MM-DD>.log`.
