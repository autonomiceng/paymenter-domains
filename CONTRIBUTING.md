# Contributing

Domains is a native Paymenter server extension for registering, transferring, renewing and managing domains through Enom and NameSilo. Agree on scope before changing runtime, billing or UI behavior.

Start with the [runtime entry points](Domains/README.md), [extension conventions](docs/paymenter-extension-conventions.md) and [verification guide](docs/testing.md). Put new runtime code in the [feature folder](docs/design/layout.md) that owns the decision. Keep offline tests in `tests/`, development tools in `scripts/` and design decisions in `docs/design/`.

Use native Paymenter billing and extension interfaces. Changes involving registrar spending must cover funding, ownership, concurrent jobs, price changes, definite failures, and uncertain outcomes. Domain mutations require authorization and bounded, sanitized provider input/output. Keep internal costs out of unauthorized views and all secrets out of logs.

Use synthetic examples, reserved names (`example.com`, `example.net`, `example.org`, `*.example`, `*.test`), and documentation IP ranges in public material. Keep `.local/`, `.scratch/`, credentials, customer data, and operational evidence untracked. Before committing, inspect the full staged diff and file list; `.gitignore` does not protect files added with `git add -f`.

Open focused pull requests with the problem, resulting behavior, verification performed, and remaining limits. Use Conventional Commits and the maintainer-configured author, committer, and signing settings. Preserve existing MIT notices in adapted source.

Before committing, run the tests your change affects: list them with `python3 scripts/affected.py --files <changed paths> --suite <suite>` for each suite in `tests/suites.json` plus `native`, then pass them to `scripts/test.py --only`. [Verification](docs/testing.md) covers setup. CI checks repository hygiene, synthetic offline PHP suites and the native tests a change affects; every native test runs nightly. Run the UI or package checks when changing views or the runtime archive. Describe unrun checks explicitly; synthetic tests do not establish extension compatibility or provider acceptance.
