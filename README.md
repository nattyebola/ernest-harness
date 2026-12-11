# Ernest

Ernest is a self-hosted AI assistant that works in a real terminal. Ask a question, join a PDF or a photo, and Ernest
answers with text, maps, 3D scenes, diagrams, formulas, photos, quizzes and charts. When the question needs work on
files or computations, it types bash commands that run in an isolated sandbox, one per conversation.

It is a multi-user web application: accounts, per-account token quotas for paid models, voice input and answers read
aloud, full-text search in one's conversations, 26 themes, and an administration to choose models and providers.

> [!WARNING]
> Ernest is a young project. Until version 1.0, an update may change data formats and lose existing conversations.

## Screenshots

| | |
|---|---|
| ![A map of the countries around the Baltic Sea with their capitals](docs/images/map.webp) | ![A 3D scene of the Sun, the Earth and the Moon explaining a solar eclipse](docs/images/scene.webp) |
| **Maps** drawn by the server from an embedded atlas (theme Flatly) | **3D scenes** that move, drawn with three.js (theme Darkly) |
| ![A multiple-choice quiz on quadratic equations](docs/images/quiz.webp) | ![A sequence diagram of an HTTPS request](docs/images/diagram.webp) |
| **Quizzes and questions with choices** (theme Minty) | **Diagrams** with Mermaid (theme Solar) |
| ![A bar chart made by Python in the sandbox from a CSV file](docs/images/chart.webp) | ![A carousel of free photos of the Great Lakes from Wikipedia](docs/images/images.webp) |
| **Files and charts** made in the terminal (theme Sketchy) | **Photos** from Wikipedia and Wikimedia Commons (theme Lux) |

<p align="center">
  <img src="docs/images/mobile-map.webp" alt="The Baltic Sea map on a phone" width="260">
  <img src="docs/images/mobile-scene.webp" alt="The solar eclipse scene on a phone" width="260">
  <br><em>Designed for phones first (theme Vapor)</em>
</p>

## What it does

- **One interface for every model: a terminal.** The model writes ```` ```shell ```` blocks; each runs in a bubblewrap
  jail inside a gVisor container, with no network and no secrets, in a bash session that persists for the
  conversation. Python with numpy, pandas, matplotlib, openpyxl, pypdf and pillow is there for documents and
  computations, and a `wikipedia "Title"` command checks facts.
- **Rich answers**: maps, 3D scenes, Mermaid diagrams, SVG figures, KaTeX formulas, questions with choices, photo
  carousels. The model writes them as text blocks; the server or the browser draws them, never running the model's code.
- **Attachments**: photos and PDFs are shown to the models that can read them, and stored in the conversation's files.
- **Models through connectors**: OpenRouter (any model, one pinned provider, exact costs) or a local Ollama, chosen and
  compared in the administration.
- **Sharing paid models**: a monthly token envelope split between accounts, a per-turn budget and a monthly dollar
  safety net.
- **Voice**: a microphone button, an optional wake word detected in the browser, and answers read aloud.
- **Measured behaviour**: evals written in Gherkin (English or French phrases) run every model through the same tasks.

## Built with

| Layer | Technology |
|---|---|
| Application | PHP 8.6, Symfony 8.2, [symfony/ai](https://github.com/symfony/ai) (Platform, Agent) |
| Server | FrankenPHP in worker mode, with its Mercure hub; HTTPS, HTTP/2, HTTP/3 and Early Hints |
| Agent loop | Symfony Messenger workers; progress pushed to the page through Mercure |
| Interface | Symfony UX Live Components and Turbo, Bootstrap 5 with Bootswatch themes, AssetMapper (no Node build) |
| Data | PostgreSQL (conversations, full-text search), Valkey (shared caches and locks) |
| Sandbox | gVisor container, one bubblewrap jail per conversation, seccomp |
| Models | OpenRouter, Ollama (optional) |

Everything runs with Docker Compose.

## Getting started

Prerequisites: Docker with Compose, [gVisor](https://gvisor.dev) registered as a Docker runtime (the sandbox requires
it), and an [OpenRouter](https://openrouter.ai) API key (or a local Ollama with an AMD GPU).

For development:

```bash
bin/secrets
docker compose up -d        # ends with "dependency failed to start" on a fresh clone: expected
docker compose exec php composer install
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
docker compose up -d        # creates the worker, now that php is healthy
docker compose exec php bin/console app:user:create you@example.com --admin
```

Then open http://localhost:8080, add a connector in Administration › Connectors and allow it on your account. The full
procedure, and serving Ernest over HTTPS on its own or behind a proxy, is in [docs/installation.md](docs/installation.md).

## Documentation

| Document | Content |
|---|---|
| [Installation](docs/installation.md) | Prerequisites, secrets, development, standalone and behind-a-proxy setups, first account |
| [Operations](docs/operations.md) | Backups, upgrades, logs, day-to-day commands |
| [Troubleshooting](docs/troubleshooting.md) | Symptom, cause, fix |
| [Architecture](docs/architecture/overview.md) | Containers and the life of a turn, then [back](docs/architecture/back.md), [worker](docs/architecture/worker.md), [front](docs/architecture/front.md), [sandbox](docs/architecture/sandbox.md), [scalability](docs/architecture/scalability.md) |
| [Connectors](docs/connectors.md) | Local models (Ollama) and OpenRouter: choice, costs, rate limits, attachments |
| [Users](docs/users.md) | Accounts, rights, token quotas, preferences |
| [Voice](docs/voice.md) | Speech and transcription, wake word |
| [The `run_command` tool](docs/run-command.md) | The terminal protocol, what the model gets back, the `wikipedia` command |
| [System prompt](docs/system-prompt.md) | The default prompt, overrides per connector and language |
| [Rendering](docs/rendering.md) | Maps, 3D scenes, diagrams, formulas, choices, images, and how to add a block |
| [Security](docs/security.md) | Threat model, CSP, sessions, secrets, privacy |
| [Evals](docs/evals.md) | Measuring model behaviour with Gherkin files |
| [Testing](docs/testing.md) | Tests, static analysis, continuous integration |
| [Technical debt](docs/technical-debt.md) | Known compromises and when to revisit them |
| [Possible evolutions](docs/possible-evolutions.md) | Ideas not planned yet |

Contributing? Read [CONTRIBUTING.md](CONTRIBUTING.md); with a coding agent, start with [AGENTS.md](AGENTS.md). To report a
vulnerability, see [SECURITY.md](SECURITY.md).

## License

Ernest is free software under the [GNU Affero General Public License v3.0 or later](LICENSE). Third-party components
keep their own licences: see the `LICENSE` files under `assets/lib/`, and Natural Earth (public domain) for the map
data in `data/natural-earth/`.
