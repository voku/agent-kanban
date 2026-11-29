# agent-kanban

[![Build Status](https://github.com/voku/agent-kanban/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-kanban/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-kanban/v/stable)](https://packagist.org/packages/voku/agent-kanban)
[![Total Downloads](https://poser.pugx.org/voku/agent-kanban/downloads)](https://packagist.org/packages/voku/agent-kanban)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-kanban/d/monthly)](https://packagist.org/packages/voku/agent-kanban)
[![License](https://poser.pugx.org/voku/agent-kanban/license)](https://packagist.org/packages/voku/agent-kanban)
[![PHP Version Require](https://poser.pugx.org/voku/agent-kanban/require/php)](https://packagist.org/packages/voku/agent-kanban)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-kanban?style=flat-square)](https://github.com/voku/agent-kanban/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/voku/agent-kanban?style=flat-square)](https://github.com/voku/agent-kanban/network/members)

**A strict PHP library and CLI for Git-native Kanban boards that humans and coding agents share: one Markdown file per card.**

- Cards are plain Markdown you can read, edit and review in a pull request.
- Parsing, verification and serialization are deterministic; mutations are conflict-aware.
- Every read command can emit versioned JSON for coding agents and CI.
- Local-first and offline: no database, no server, no LLM or agent provider dependency.

Part of the [Agent Loop](https://github.com/voku/agent-loop) toolchain: owns board and card semantics; consumed by `voku/agent-loop` and `voku/agent-ui`.

## Contents

- [Install](#install)
- [Quickstart](#quickstart)
- [Card file format](#card-file-format)
- [CLI](#cli)
- [PHP API](#php-api)
- [Scope and boundaries](#scope-and-boundaries)
- [Compatibility](#compatibility)
- [Documentation](#documentation)
- [Part of the Agent Loop toolchain](#part-of-the-agent-loop-toolchain)
- [Development](#development)

## Install

```bash
composer require voku/agent-kanban
```

Requires PHP 8.3+ and `ext-mbstring`. No other runtime dependencies.

## Quickstart

The standalone CLI uses `<cwd>/.agent-loop` as its workspace, so the default
board lives in `.agent-loop/todo/cards/`. Create one card and the board works:

```bash
mkdir -p .agent-loop/todo/cards
cat > .agent-loop/todo/cards/ABC-1.md <<'MD'
# ABC-1: Set up the board

- **Ticket:** ABC-1
- **Lane:** READY
- **Status:** Selected
- **Summary:** First card on the new board.
- **Priority:** 1

## Agent Task Brief
Nothing to do yet — this is just the first card.
MD

vendor/bin/agent-kanban summary
vendor/bin/agent-kanban verify
vendor/bin/agent-kanban card claim ABC-1 --by=codex --move-to-doing
```

Output (timestamps differ; revision hashes shortened here):

```text
## Summary

| Lane | Count |
| --- | ---: |
| BACKLOG | 0 |
| READY | 1 |
| DOING | 0 |
| VERIFY | 0 |
| BLOCKED | 0 |

_Total: 1 active card(s); 0 done/archived. Format version: 1._
## WIP Health

_No WIP limits configured._

Board verification passed.

claim ABC-1: f1e9a8bb…59e4 -> b5ec5cc5…b2a5
```

No `board.md` and no config file are required: the project prefix `ABC` is
inferred from the card filename. Add a `.agent-loop/todo/kanban.config.json`
once you want custom lanes, WIP limits or required fields
(see [`docs/configuration.md`](docs/configuration.md)). To keep a board
somewhere else, for example a historical `todo/` at the repository root, pass
`--root=<path>` (see [`UPGRADING.md`](UPGRADING.md)).

## Card file format

```markdown
# ITPNG-123: Implement secure form validation

- **Ticket:** ITPNG-123
- **Lane:** READY
- **Status:** Selected
- **Domain:** Security
- **Assignee:** Lars Moelleken
- **Updated:** 2026-06-09T11:32:00+00:00
- **Summary:** Short summary of the work.
- **Next:** Write unit tests for the validator.
- **Validation:** Run make test_unit.
- **Priority:** 1
- **Wave:** Wave 1

## Handoff / Context
Additional context notes for whoever picks this up next.

## Agent Task Brief
#### ITPNG-123: Implement secure form validation
Details an agent needs before starting.
```

Metadata is `- **Field:** value` bullets; serialization is deterministic.
Full field reference, escaping rules and invalid-input behavior:
[`docs/card-format.md`](docs/card-format.md).

## CLI

| Command | Purpose |
| --- | --- |
| `summary` | Lane counts and WIP health |
| `verify` | Board integrity check (exit code `4` on failure) |
| `render [--lanes=A,B] [--domain=] [--assignee=] [--status=] [--search=] [--limit=N]` | Filtered lane rendering |
| `next-pull` | Cards with a configured pull priority, ranked |
| `lane <LANE>` | Cards in one lane |
| `card show <ID>` | One card |
| `card create`, `card update`, `card move --to=<LANE>` | Edit cards |
| `card claim <ID> --by=<actor> [--move-to-doing]`, `card release <ID> --by=<actor>` | Claim and release work |
| `card archive <ID> [--disposition=completed\|dropped]`, `card restore <ID>` | Archive and restore |
| `external-sync --provider-class=<FQCN>` | Compare against an external tracker through your own adapter |

Global options include `--format=text|markdown|json`, `--dry-run`,
`--expected-revision=<sha256>` (optimistic concurrency), `--root=<path>`,
`--config=<path>` and `--board=<id>`. Exit codes: `0` ok, `1` usage/validation
error, `2` not found, `3` conflict, `4` verification failed, `5` configuration
error, `6` external provider error. Run `vendor/bin/agent-kanban help` or see
[`docs/cli.md`](docs/cli.md) for the full reference.

### Small JSON for coding agents

A full card object carries every field, including the unbounded task brief.
When the reader is a language model, `--fields=` and `--compact` cut a listing
down to what the caller actually reads:

```bash
vendor/bin/agent-kanban next-pull --format=json --fields=lane,status,priority --compact
```

```json
{"schemaVersion":1,"type":"card-list","generatedAt":"2026-07-12T09:00:00+00:00","count":1,"cards":[{"id":"ITPNG-123","lane":"READY","status":"Selected","priority":1}]}
```

The reduced document is a documented subset of the same `card` shape (same
`schemaVersion`, envelope and key order, `id` always present), so one parser
handles both. See [`docs/json-format.md`](docs/json-format.md).

## PHP API

The PHP API is always explicit about its root path; it does not inherit the
CLI's `.agent-loop` default.

```php
use voku\AgentKanban\Board;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Repository\MarkdownCardRepository;
use voku\AgentKanban\Query\BoardQueryService;
use voku\AgentKanban\Verification\BoardVerifier;

$config = BoardConfig::default('ITPNG');
$repository = new MarkdownCardRepository($rootPath, $config);
$board = new Board($config, $repository->loadAll(), $repository->resolveCardDirectory());

$next = (new BoardQueryService($board))->nextPullCandidates();

$report = (new BoardVerifier())->verify($board);
if (!$report->isValid()) {
    foreach ($report->errors() as $violation) {
        // $violation->code, ->message, ->severity, ->cardId, ->field, ->file
    }
}
```

Mutating a card:

```php
use voku\AgentKanban\Mutation\CardMutationService;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\Lane;

$mutation = new CardMutationService($rootPath, $config, $repository);
$result = $mutation->move(CardId::fromString('ITPNG-123'), Lane::fromString('DOING'), actor: 'codex');
// $result->newRevision, $result->transition, ...
```

Full API tour: [`docs/php-api.md`](docs/php-api.md).

## Scope and boundaries

**What it is**

- A typed PHP API and a standalone CLI for reading, verifying, rendering and
  safely mutating a board made of Markdown card files.
- A normative card format ([`docs/card-format.md`](docs/card-format.md)).
- A configurable board policy ([`docs/configuration.md`](docs/configuration.md)):
  lanes, statuses, WIP limits, required fields, transitions. Nothing
  project-specific is hard-coded into the engine.
- Optional, credential-free comparison against an external tracker such as
  Jira ([`docs/external-issues.md`](docs/external-issues.md)). You bring the
  adapter; this package ships no network code.
- A stable foundation for a UI, `voku/agent-loop`, or your own tooling, all
  consuming the same typed contracts
  ([`docs/agent-loop-integration.md`](docs/agent-loop-integration.md)).

**What it is not**

- Not an agent execution platform: it does not start, run or talk to LLMs or
  coding agents.
- Not a UI, and not a database (no SQLite/Postgres/server, no event sourcing,
  no WebSockets).
- Not Git worktree orchestration or PR automation.
- Not session memory, Recall compilation, Learning extraction or cross-package
  workflow governance; that is `voku/agent-loop`'s job.
- A card moving lanes does not approve a Contract, authorize edits, or prove
  that validation passed.

See [`docs/architecture.md`](docs/architecture.md) for the design and
[`docs/PLAN.md`](docs/PLAN.md) for the reasoning behind these boundaries.

## Compatibility

- Below the board root, `todo/cards/` (preferred) and `todo/jira/` (legacy) are
  both read; `todo/cards/` wins in full when both exist. Existing 0.x card
  files, including the legacy `Fit` and `Next pull rank` fields, keep parsing
  without migration.
- Reading a card file never silently rewrites it into a new format.
- Since 0.3.0 the standalone CLI defaults to `<cwd>/.agent-loop` instead of
  `<cwd>`. There is no fallback to the old location; move `todo/` once or pass
  `--root`. See [`UPGRADING.md`](UPGRADING.md).
- The pre-1.0 `TodoBoardSource`/`TodoBoardVerifier`/`TodoBoardCli` PHP classes
  and their generated-Markdown-based CLI are **removed**, not deprecated. This
  project has one known consumer (`voku/agent-loop`) and the maintainer chose a
  clean break. `UPGRADING.md` lists the direct replacement for each removed
  class and CLI command.

## Documentation

- [`docs/architecture.md`](docs/architecture.md) — data flow and design
- [`docs/card-format.md`](docs/card-format.md) — the card file specification
- [`docs/configuration.md`](docs/configuration.md) — `BoardConfig` reference
- [`docs/cli.md`](docs/cli.md) — full CLI command/option/exit-code reference
- [`docs/php-api.md`](docs/php-api.md) — PHP API tour
- [`docs/json-format.md`](docs/json-format.md) — versioned JSON output shapes
- [`docs/concurrency.md`](docs/concurrency.md) — transitions, claims, atomic writes
- [`docs/external-issues.md`](docs/external-issues.md) — optional Jira-style sync
- [`docs/agent-loop-integration.md`](docs/agent-loop-integration.md) — integrating with `voku/agent-loop`
- [`docs/troubleshooting.md`](docs/troubleshooting.md) — common errors and fixes
- [`UPGRADING.md`](UPGRADING.md) — breaking changes and migrations
- [`CHANGELOG.md`](CHANGELOG.md), [`CONTRIBUTING.md`](CONTRIBUTING.md), [`SECURITY.md`](SECURITY.md)

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| [agent-loop](https://github.com/voku/agent-loop) | Task Contracts, lifecycle, next actions, validation and review gates |
| **[agent-kanban](https://github.com/voku/agent-kanban)** | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| [agent-map](https://github.com/voku/agent-map) | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans |
| [agent-graph](https://github.com/voku/agent-graph) | Deterministic SQLite graph index and runtime |
| [agent-recall-compiler](https://github.com/voku/agent-recall-compiler) | Bounded task context (Recall) and prompt recipes |
| [agent-learning](https://github.com/voku/agent-learning) | Reviewable findings, proposals and durable guidance |
| [agent-skills](https://github.com/voku/agent-skills) | Portable engineering skills for coding agents |
| [agent-ui](https://github.com/voku/agent-ui) | Local server-rendered control plane for humans |
| [agent-decision](https://github.com/voku/agent-decision) | Experimental bounded, advisory-only decision helper |
| [agent-dotfiles](https://github.com/voku/agent-dotfiles) | Shell dotfiles for non-interactive agent shells |

## Development

```bash
composer install
composer test       # PHPUnit
composer phpstan    # PHPStan, max level
composer cs-check   # php-cs-fixer, dry-run
composer cs-fix     # php-cs-fixer, apply fixes
composer ci         # validate --strict + test + phpstan + cs-check, as in CI
```

Where to make repository changes:

| Concern | Source of truth |
| --- | --- |
| Card data and its format | [`src/Domain/`](src/Domain/) and [card format](docs/card-format.md) |
| Board policy and configuration | [`src/Config/`](src/Config/) and [configuration](docs/configuration.md) |
| Safe mutations and conflicts | [`src/Mutation/`](src/Mutation/) and [concurrency](docs/concurrency.md) |
| Queries, validation and verification | [`src/Query/`](src/Query/), [`src/Verification/`](src/Verification/) and [`src/Board.php`](src/Board.php) |
| CLI / typed consumers | [`src/Cli/`](src/Cli/), [CLI guide](docs/cli.md) and [PHP API](docs/php-api.md) |

See [`CONTRIBUTING.md`](CONTRIBUTING.md) before opening a pull request.

## License

MIT — see [LICENSE](LICENSE).
