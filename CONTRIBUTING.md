# Contributing to Ernest

Thank you for your interest. Ernest is a young project maintained in spare time: issues and pull requests are welcome,
and answered on a best-effort basis.

## Before you start

- **Read [AGENTS.md](AGENTS.md)**. It is written for coding agents, but its rules are the project's rules for everyone:
  how to work, what not to do, and which document to read before touching each part of the code.
- **For anything larger than a fix, open an issue first** to discuss the approach: architecture choices are agreed on
  before code is written.
- **Security issues are never reported in public**: see [SECURITY.md](SECURITY.md).

## Development setup

Follow [docs/installation.md](docs/installation.md#development). Everything runs in Docker; commands go through
`docker compose exec php …`.

## Making a change

- **Tests that exercise the change the way a caller would**: an HTTP request for a controller, a service call for a
  service, the real sandbox for sandbox code ([docs/testing.md](docs/testing.md)).
- **`composer qa` passes** before you push: linters, coding style, PHPStan, Rector and the tests. CI runs it on every
  push.
- **Texts people and the model read go through the translation files**, in English and French
  (`translations/*.xlf`). A change to a text the model reads (system prompt, tool description, harness notes) changes
  its behaviour: say how you measured it ([docs/evals.md](docs/evals.md)).
- **Front changes are designed for phones first**, then checked at 768 and 1280 px.
- **Documentation follows the code**: update `AGENTS.md`, `docs/` and the README in the same change when something
  they describe changes. A deliberate compromise goes into [docs/technical-debt.md](docs/technical-debt.md).
- **Synthetic data only** in tests, evals and screenshots: never a real person's document.
- Code, comments and documentation are in English.

## Pull requests

- One subject per pull request, with what changes and why; link the issue it resolves.
- Keep the history readable: a pull request may be squashed when merged.

## Licence

Ernest is licensed under the [GNU Affero General Public License v3.0 or later](LICENSE). By contributing, you agree
that your contribution is licensed under the same terms.
