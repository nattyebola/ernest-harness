# Voice

Read before touching `src/Voice/`, `Model\VoiceConnectors`, `OpenRouter\OpenRouterVoiceModels`,
`src/OpenRouter/Transcription/`, `assets/controllers/speech_controller.js`, `assets/controllers/microphone_controller.js`
or `assets/microphone/`. Rules: [AGENTS.md](../AGENTS.md) (a voice connector is never a chat model).

Ernest reads its answers aloud (🔊 on each bubble) and takes questions spoken into the microphone, with an optional wake
word. Both go through OpenRouter, so voice needs `OPENROUTER_API_KEY`, and follows the account's right to paid models.

## The two voice connectors

| Connector | Type | Does |
|---|---|---|
| Speech | `ConnectorType::Speech` | Answers read aloud (and the admin's voice samples) |
| Transcription | `ConnectorType::Transcription` | Questions spoken into the microphone |

- Same table as the chat connectors, shown in the admin section "Voice" (`/admin/voice`,
  `Twig\Components\VoiceConnectorList`). **Exactly one of each**, created at first use by `Model\VoiceConnectors` with
  `app.voice` (`config/services.yaml`: Voxtral TTS with the voice `fr_marie_neutral` and Voxtral transcription, provider
  `mistral/eu`), `CREATED_BY` = `harness`. **Never deleted, turned off instead** (`Connector::isDeletable()` false).
- No agent (`ConnectorType::agent()` throws), platform `openrouter`. `ConnectorRepository::ordered()`/`findByKey()` leave
  them out, so conversations, accounts, evals and the console never see them.
- The admin picks the model, the provider and (speech) the default voice among OpenRouter's public lists
  (`GET /api/v1/audio/speech/models`, `/api/v1/audio/transcriptions/models`, kept a day in `openrouter.cache`, the
  previous list kept on failure; a provider that publishes no voice list accepts any voice id). Prices are shown only:
  the model's from `GET /api/v1/models?output_modalities=speech|transcription`, each provider's from its endpoints (10
  minutes), unit inferred by `OpenRouter\VoicePrice`.
- **"Listen"** plays a short sentence with the chosen model, provider and voice before saving it (`Voice\VoiceSamples`,
  `admin.voice.sample_text` in the admin's language), served by `Admin\VoiceSampleController`
  (`GET /admin/voice/sample`: 404 for a voice OpenRouter does not list, 429 at the dollar limit, 502 when OpenRouter
  fails). One MP3 per model, provider, voice and text in `app.voice_samples_dir` (`var/voice/samples`): hearing it again
  costs nothing.
- Each account picks its own voice and its reading and transcription preferences in "My preferences"
  ([users.md](users.md)).

Who gets voice: `Voice\AccountSpeech` and `Voice\AccountTranscription` (connector on, with a model, a provider and for
speech a voice, and `Sharing::takesPart()`: the account may use a paid model). `AccountSpeech` also picks the voice:
`User::$voice` if the connector's provider still lists it, else the connector's, without a word.

## Answers read aloud

| Step | Where | What |
|---|---|---|
| What is read | `Voice\TurnSpeech`, `TranscriptEntry::spokenMarkdown()` | The bubble's **last text** only: the texts after its last command, not what the model announced before them |
| As sentences | `Voice\SpokenText` | Markdown parsed by league/commonmark (core + tables). Code and tables become a short translated sentence (`speech.code`, `speech.table`, `messages` domain); a block shown as something other than code says what it is (`AnswerBlock::spoken()`: "a diagram", "a formula" for a ```math block, a question's answers); bare addresses become `speech.link`. Unicode maths and amounts are read as written |
| In chunks | `SpokenText::CHUNK` = 300 | Whole sentences up to about 300 characters; a sentence over 600 is cut between words. Raise `SpokenText::VERSION` when a change alters what a bubble is read as (the browser keeps each chunk a day under a URL carrying it) |
| Synthesis | `Voice\SpeechSynthesizer` | symfony/ai's OpenRouter platform: `OpenRouterModelCatalog` answers a model of the speech list with the bridge's `SpeechModel`, sent by its `Speech\ModelClient` (`POST /api/v1/audio/speech`, `voice`, `response_format: mp3`, `provider.only` = the pinned one) |
| Kept on disk | `app.speech_dir` | `var/voice/speech/<account>/<conversation>/<turn>-<n>-<hash of model, provider, voice, text>.mp3`: each chunk synthesized once, at its first request, under a lock (`TurnSpeech::LOCK_TTL` 30 s; another request waits `LOCK_WAIT` 8 s at most, then 503). Deleted with the conversation (`ConversationDeleter`) or the account (`UserManager`) |
| Served | `ConversationSpeechController`, route `chat_speech` (`GET /conversations/{id}/turns/{turn}/speech/{index}`) | Owner only and `AccountSpeech::allows()`, else 403; 404 past the last chunk; 429 at a sharing limit; 502 when OpenRouter fails; 503 while another request synthesizes it |
| Played | `speech_controller.js` | One player for the page: fetches the next chunk while the current one plays, so they follow each other without a gap; starting a bubble stops the other one; a Live re-render does not cut it. A running turn's hidden marker lets its bubble be read without a click once over, when the account wants it (`SpeechAutoplay`) |

Every wait stays under PHP's 30 s request limit (its fatal error would skip `finally`): audio calls are bounded by
`OpenRouterAudioClient` (20 s, idle 10 s), the lock wait by 8 s.

## Microphone

symfony/ai's OpenRouter bridge has no transcription client, so `OpenRouter\OpenRouterPlatform` **decorates
`ai.platform.openrouter`** (one platform for every OpenRouter call, never a second one): `OpenRouterModelCatalog`
answers a model of the transcription list with `OpenRouter\Transcription\TranscriptionModel`, which the decorator sends
to its own `Transcription\ModelClient` (`POST v1/audio/transcriptions`, JSON `input_audio` with the base64 audio and its
short format, `language`, `provider.only`); `Transcription\ResultConverter` returns the text and the exact `usage.cost`.
Every other model goes to the bridge's platform unchanged, with the same events.

| Piece | What |
|---|---|
| Button | `microphone_controller.js` (MediaRecorder; `chat/_microphone.html.twig`), left of "Send": one touch starts, one stops; stops by itself after 60 s (`MAX_SECONDS`), recorded at 64 kbit/s (`BITS_PER_SECOND`: about 480 KB a minute, where a browser's own default can go over the endpoint's 1 MB); Escape cancels. The audio is sent as recorded (webm/opus, mp4, ogg), never converted |
| Endpoint | `TranscriptionController`, route `chat_transcription` (`POST /transcription`): multipart `audio` plus `conversation` or, before the conversation exists, `connector`; header `X-Microphone` required (a cross-site page cannot send it without a refused preflight). 403 without the microphone or for another account's conversation, 415 not audio, 422 missing or over 1 MB (`MAX_BYTES`), 429 rate limit (`transcriptions`, 10 a minute) or sharing limit, 502 when OpenRouter fails; JSON `{text, call}` or `{error}` |
| Text | `Voice\Transcriber`: the account's language, hesitations removed by `Voice\Fillers` (interjections that are never a word of a question, French and English, prudent on purpose) |
| Then | `User::$transcriptionAction`: `send` right away (default; once a running turn ends, by hand: the text waits in the text area) or `edit` (placed in the text area) |
| Privacy | The audio lives in the request only, never kept |

The transcription's `ModelCall` id travels in the composer's hidden field `transcriptions`; `MessageSender::send()`
attaches the account's unsent transcriptions to the new turn. That brings its cost under the bubble it was sent with,
and tells the page the question was spoken (reading aloud "after a question spoken into the microphone").

## Costs

Voice calls are recorded in `model_call` like any OpenRouter call ([connectors.md](connectors.md), "Exact costs"),
`kind` `speech` or `transcription`, and converted **into tokens** so that they come out of the account's share
(`Voice\VoiceTokens`):

- speech: cost ÷ the **output price** per token of the conversation's model (its pinned provider's price, else the
  model's; for a local model, the default connector's, else the first OpenRouter connector's), in `completion_tokens`;
  first an estimate, recomputed when `GenerationCostHandler` reads the exact cost;
- transcription: exact cost ÷ the **input price** of the conversation's model (or of the model chosen for a conversation
  not created yet), in `prompt_tokens`.

Both count in the account's share and in the "$" of the bubble read or sent (`ModelCallRepository::voiceOf()`), never in
a turn's budget (it is over, or not started). A transcription never sent counts in the share only. `SharingGuard` checks
voice calls without the turn budget, for `CurrentConversation::owner()`. The page updates the "$" and "Context" as soon
as a chunk is synthesized, then again at the exact cost.

## Wake word

"Okay Nabu" turns the microphone on hands-free, detected **in the browser only**: nothing is sent before the word.

- A **long press** on the microphone button (600 ms, `LONG_PRESS_MS`; or Enter/Space held) turns listening on, another
  one turns it off. A plain touch keeps its usual behaviour.
- Detection: microWakeWord in WebAssembly (`assets/lib/micro-wakeword4j-*`, models in
  `assets/lib/micro-wake-word-models-v2/`: `okay_nabu` and a voice activity model `vad`), fed 10 ms frames of 16 kHz
  audio by an AudioWorklet (`assets/microphone/capture_worklet.js`) and run in a module **Web Worker**
  (`assets/microphone/wake_word_worker.js`). The library's loader builds functions with `new Function`, which the page's
  CSP never allows: the worker script is an asset served without a CSP, so it runs under its own policy while the page
  keeps its own.
- Cutoff `WAKE_CUTOFF` 0.9 instead of the manifest's 0.97 (tuned for English voices, which missed with French ones).
- After the word, recording starts on the same microphone and stops by itself after 1.5 s of silence following speech
  (`SILENCE_MS`), or is cancelled when nobody speaks within 5 s (`NO_SPEECH_MS`); 60 s at most. Then the same
  transcription as the button.
- Listening pauses while a turn runs, while an answer is read aloud (the speaker could wake it: `speech:change` event
  from `speech_controller.js`) and while the tab is hidden; it survives Turbo visits between conversations and stops on
  a page without a composer or on reload.

## Devices

Browsers give the microphone only to a secure context: `https://`, or `http://localhost`. Over plain HTTP on a local
network, phones and tablets get no microphone; serve Ernest over HTTPS ([installation.md](installation.md)) or reach it
through an SSH tunnel so that the device sees `localhost`. Reading aloud works everywhere.

## How to verify

```bash
docker compose exec -T php bin/phpunit tests/Voice
```

A real run needs a paid model granted to a synthetic `*@example.test` account and the voice connectors turned on; a
recorded sample can stand in for the microphone. Check 375, 768 and 1280 px, then delete the account (its answers read
aloud go with it).
