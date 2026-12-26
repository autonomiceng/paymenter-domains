# Contributing

Agree on scope in an issue before you change runtime, billing or page behavior.

Start with [AGENTS.md](AGENTS.md): where code lives and which page to read for your change. Use Paymenter's own
billing and extension interfaces ([conventions](docs/paymenter-extension-conventions.md)). A change that spends at a
registrar must handle funding, ownership, concurrent jobs, price changes, definite failures and unknown outcomes. Keep
registrar costs out of pages that may not show them, and every secret out of logs.

Public material uses synthetic examples: reserved names (`example.com`, `example.net`, `example.org`, `*.example`,
`*.test`) and documentation IP ranges. Keep `.local/`, `.scratch/`, credentials, customer data and operational
evidence out of git. Check the full staged diff before you commit: `.gitignore` does not stop `git add -f`.

Before a commit, run the tests the change affects ([testing](docs/testing.md)). In the pull request, say what was
wrong, what it does now, which checks you ran and which you did not. Give each commit a short subject that says what changes, and use the
maintainer-configured author, committer and signing settings. Keep existing MIT notices in adapted source.
