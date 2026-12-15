# Users and token quotas

Read before touching `Entity\User`, `src/User/`, `src/Sharing/`, the admin sections "Users" and "Token quotas", or
"My preferences". Rules: [AGENTS.md](../AGENTS.md) (`SharingGuard` checks every model call).

## Accounts and roles

| Role | Can |
|---|---|
| `ROLE_USER` | Everything outside `/admin`: conversations, "My files", "My preferences" |
| `ROLE_ADMIN` (includes `ROLE_USER`) | The administration (`/admin/...`, `access_control` in `config/packages/security.yaml`); every admin Live Component also carries `#[IsGranted('ROLE_ADMIN')]`, since Live requests go to `/_components` |

There is no public sign-up. Accounts are created:

- **from the console**, the only way to create the first account:

  ```bash
  docker compose exec php bin/console app:user:create admin@example.test --admin --locale=en --timezone=Europe/Paris
  ```

  The password is asked without echo (`SymfonyStyle`, never an argument), at least `UserManager::MIN_PASSWORD_LENGTH`
  (12) characters;
- **in the admin** (section "Users", `/admin/users/new`, `UserForm`/`UserAdminType`): email, administrator, language,
  time zone, models allowed, token shares, and an optional password. Left blank (a new account included), the account
  gets a random password nobody knows and chooses its own through a **reset link** the admin creates on its page and
  hands over (`PasswordResetLink`: Symfony's login link, 5 hours, used once, void once the password changes). Details:
  [security.md](security.md).

`User\UserManager` is the single entry point to create, update and delete accounts. It refuses to remove the last
administrator (role or deletion, under a lock across processes) and to delete oneself. Deleting an account is refused
while a turn runs in one of its conversations; otherwise it removes its conversations (rows and histories), its rights,
its workspace directory and its answers read aloud. `model_call` and `turn_metrics` keep plain ids and survive. The
admin can also read an account's conversation list (`/admin/users/{id}/conversations`).

## Who may use which model

`Model\ModelAvailability` combines the connector's state ([connectors.md](connectors.md), "Availability") with the
account's right:

- **local models (Ollama) are allowed by default**, **online (paid) models are refused until granted**;
- `User::$modelAccess` holds the exceptions an admin decided (connector key => allowed or not); each checkbox of the
  account's form is an explicit decision (`setAllowedFor()`); deleting a connector forgets its key everywhere.

A new conversation preselects the default connector when the account may use it, else the first model available to it.
Taking a model away from an account does not stop a running turn; its next turn fails with a note.

## Token quotas

Paid models are shared **in tokens**, so that everyone sees what they take from a common envelope; costs are still
shown in dollars. Three limits, set in the admin section "Token quotas" (`/admin/quotas`, `SharingForm`, entity
`SharingSetting`; defaults in `app.sharing`, `config/services.yaml`):

| Limit | Default (`app.sharing`) | Meaning |
|---|---|---|
| Monthly envelope | `monthly_tokens: 10000000` | Tokens per calendar month (UTC), split between the accounts that may use at least one paid model (`Sharing::takesPart()`), in proportion to their shares |
| Turn budget | `turn_tokens: 1000000` | Tokens one turn may use (a looping model stops long before a share is gone) |
| Safety net | `monthly_dollars: 10.0` | Real price spent by the whole of Ernest this month, console included (tokens do not bound dollars when a dearer model is chosen) |

- **Shares**: `User::$tokenShares` (account form), 1 by default (equal parts); 2 = twice an account with 1; 0 = no paid
  model call.
- **Tokens** = sent + received, cached included, from `model_call` (only calls billed through OpenRouter count). The
  turn budget counts `chat` rows only (`ModelCallRepository::tokensOfTurn()`); voice calls count in the share
  ([voice.md](voice.md)).
- **Check**: `Sharing\SharingGuard` listens to symfony/ai's `InvocationEvent` (priority 100), dispatched before the
  HTTP request of **every** model call (agent rounds, guard retries, compaction summaries, voice). `Sharing::check()`
  tests the harness's dollars, then the account's share, then the turn's tokens, and throws `Sharing\LimitReached`
  before anything is sent. Local models are never checked; the console has no account, so only the dollars apply there.
  At most one call goes over a limit: the one that crossed it, whose tokens are known only once it is answered.
- **End of the turn**: `AgentTurnHandler` (and `agent:chat`) close the turn with `FailedTurn` of the limit's kind
  (`TurnFailure::SHARE_SPENT`, `TURN_BUDGET`, `HARNESS_BUDGET`): a note in the thread (`chat.*`) and a note for the model
  in the history (`agent.turn_failed.<kind>`, `prompts` domain). `ConversationCompactor` lets `LimitReached` through
  instead of carrying on uncompacted.
- **Before queuing**: `MessageSender::refusal()` (`Sharing::refusal()`) refuses a new message at once when the dollars
  or the account's share are spent (the turn budget is not checked: a new turn has used nothing), before the rate limit
  is consumed.

The section "Token quotas" also lists each account's share, what it used and its real cost, what is left to share and,
from the 2nd of the month, a projection at the month's pace (`Sharing\Forecast`: what will be left on the last day, or
the day the envelope runs out). Tokens are shown in dollars too, as an estimate (`Sharing\TokenPrice`: the average real
price of the paid calls of the last 30 days, else the input price of the first OpenRouter connector's model).

## What a user sees

- **The "$"** at the foot of a turn's bubble (`templates/chat/_usage.html.twig`), only where there is a cost (never for
  a local model), shows three lines on hover, tap or click:
  1. tokens;
  2. minutes of a reference oven on (`Chat\Energy`, Twig filter `oven_minutes`; `app.energy`: one estimated rate of
     `wh_per_thousand_tokens: 0.3` for every token and an `oven_watts: 1200.0` oven; sources in `config/services.yaml`);
  3. the real price, OpenRouter's fee and VAT included ([connectors.md](connectors.md), "Real price").
- **"Context"** in the composer (`ContextButton`, a Bootstrap dropup, never a tooltip): the context gauge, what the
  conversation cost (paid calls only), and the account's share of the month with its dollar and oven equivalents,
  alerting from 80 % (`ShareStatus::ALERT`). Re-rendered before each model call, at the end of a turn and when a cost
  changes outside a turn (a reading aloud, a corrected estimate).

## Preferences

"My preferences" (`/profile`, `ProfileForm`; password at `/profile/password`), per account:

| Preference | Field | Values |
|---|---|---|
| Language | `User::$locale` | `en`, `fr` (`User::LOCALES`); the agent speaks it |
| Time zone | `User::$timezone` | IANA name; the clock context of each turn uses it |
| Theme | `User::$theme` | A Bootswatch theme (`Theme\Themes`); null follows the system: Flatly in light mode, Darkly in dark mode |
| Voice | `User::$voice` | A voice of the speech connector; null or no longer offered: the connector's |
| Answers read aloud | `User::$speechAutoplay` | `never`, `microphone` (after a question spoken into the microphone, default), `always` |
| After a transcription | `User::$transcriptionAction` | `send` (default) or `edit` (placed in the text area) |

The voice preferences show only to accounts that may use voice ([voice.md](voice.md)). Visitors pick a language under
the login form.

## Rate limit on new turns

`framework.rate_limiter.chat_turns` (`config/packages/rate_limiter.yaml`): 10 turns a minute per account, sliding
window, one budget consumed by `MessageSender::refusal()` for every message (`NewConversation`, `ConversationView`,
`ChoicesForm`), once nothing else refuses it. The `transcriptions` limiter does the same for the microphone (10 a
minute).

## How to verify

```bash
docker compose exec -T php bin/phpunit tests/Sharing
```

A real run with a synthetic `*@example.test` account: lower the turn budget in "Token quotas", run a turn with a few
commands and check its note; then restore the limits and delete the account.
