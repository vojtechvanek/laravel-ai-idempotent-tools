# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - 2026-12-20

### Added

- `RunsOnce` trait that runs a laravel/ai tool at most once per scope and business key.
- Claim-before-effect ledger with a database store for SQLite, MySQL, MariaDB and PostgreSQL.
- Answers for repeated calls: stored result, in progress, outcome unknown, conflict.
- `NotPerformed` and `OutcomeUnknown` exceptions to release or keep a claim explicitly.
- `idempotent-tools:pending`, `idempotent-tools:resolve` and `idempotent-tools:prune` commands.
- `OutcomeUnknownRecorded` and `RepeatPrevented` events.
- `Ledger::fake()` with an in-memory store for tests.

[Unreleased]: https://github.com/vojtechvanek/laravel-ai-idempotent-tools/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/vojtechvanek/laravel-ai-idempotent-tools/releases/tag/v0.1.0
