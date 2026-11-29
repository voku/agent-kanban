# agent-kanban

[![Build Status](https://github.com/voku/agent-kanban/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-kanban/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-kanban/v/stable)](https://packagist.org/packages/voku/agent-kanban)
[![Total Downloads](https://poser.pugx.org/voku/agent-kanban/downloads)](https://packagist.org/packages/voku/agent-kanban)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-kanban/d/monthly)](https://packagist.org/packages/voku/agent-kanban)
[![License](https://poser.pugx.org/voku/agent-kanban/license)](https://packagist.org/packages/voku/agent-kanban)
[![PHP Version Require](https://poser.pugx.org/voku/agent-kanban/require/php)](https://packagist.org/packages/voku/agent-kanban)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-kanban?style=flat-square)](https://github.com/voku/agent-kanban/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/voku/agent-kanban?style=flat-square)](https://github.com/voku/agent-kanban/network/members)

**Your coding agent does not have to overwrite the board blindly: every card is a plain Markdown file, every change to an existing card can be pinned to the revision it read, and every outcome is an exit code.**

You get:

- **Stale writes refused.** `card update`, `move`, `claim`, `release`, `archive` and `restore` accept `--expected-revision=<sha256>`; on a mismatch the command exits `3` (conflict) before the file is touched.
- **Outcomes a script can check.** Documented exit codes `0`–`6` (`verify` exits `4` on failure) and versioned JSON; `--fields=` and `--compact` keep it small enough for a model's context.
- **Deterministic files.** Fixed field order, normalized newlines and one trailing newline, so card diffs stay small and reviewable in a pull request. No database, no server, no LLM: only PHP 8.3+ and `ext-mbstring`.

> Part of [Agent Loop](https://github.com/voku/agent-loop) — a deterministic, local-first workflow for coding agents: approved Contracts, explicit next actions, evidence before "done". This package owns board and card semantics.

```bash
composer require voku/agent-kanban
```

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

## How it works

- One card = one Markdown file with `- **Field:** value` bullets
  ([format spec](docs/card-format.md)). Humans edit it by hand; agents use the CLI or PHP API.
- Lanes, statuses, WIP limits, required fields and allowed transitions come from
  [`BoardConfig`](docs/configuration.md); nothing project-specific is hard-coded.
- Mutations write atomically under a per-card lock and compare a SHA-256 revision of the bytes
  they read ([concurrency](docs/concurrency.md)).
- The package never starts or talks to an agent. A card moving lanes does not approve a
  Contract or prove validation passed ([boundaries](docs/boundaries.md)).

## Documentation

| I want to… | Read |
| --- | --- |
| Write or review a card file | [`docs/card-format.md`](docs/card-format.md) |
| Configure lanes, WIP limits and transitions | [`docs/configuration.md`](docs/configuration.md) |
| Look up a command, option or exit code | [`docs/cli.md`](docs/cli.md) |
| Parse the JSON output, or keep it small for an agent | [`docs/json-format.md`](docs/json-format.md), [`docs/cli.md#keeping-json-output-small`](docs/cli.md#keeping-json-output-small) |
| Use the board from PHP | [`docs/php-api.md`](docs/php-api.md) |
| Understand revisions, claims and atomic writes | [`docs/concurrency.md`](docs/concurrency.md) |
| See what this package is and is not | [`docs/boundaries.md`](docs/boundaries.md), [`docs/architecture.md`](docs/architecture.md) |
| Compare cards with Jira or another tracker | [`docs/external-issues.md`](docs/external-issues.md) |
| Plug the board into `voku/agent-loop` | [`docs/agent-loop-integration.md`](docs/agent-loop-integration.md) |
| Upgrade from 0.x or a root-level `todo/` | [`UPGRADING.md`](UPGRADING.md), [`docs/compatibility.md`](docs/compatibility.md) |
| Fix an error message | [`docs/troubleshooting.md`](docs/troubleshooting.md) |
| Browse every page | [`docs/README.md`](docs/README.md) |
| Follow releases or contribute | [`CHANGELOG.md`](CHANGELOG.md), [`CONTRIBUTING.md`](CONTRIBUTING.md), [`SECURITY.md`](SECURITY.md) |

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
composer ci   # validate --strict + PHPUnit + PHPStan (max level) + php-cs-fixer check, as in CI
```

Individual scripts and where each concern lives: [`docs/development.md`](docs/development.md).
See [`CONTRIBUTING.md`](CONTRIBUTING.md) before opening a pull request.

## License

MIT — see [LICENSE](LICENSE).
