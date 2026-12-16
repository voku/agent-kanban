# Scope and boundaries

**What it is**

- A typed PHP API and a standalone CLI for reading, verifying, rendering and
  safely mutating a board made of Markdown card files.
- A normative card format ([`card-format.md`](card-format.md)).
- A configurable board policy ([`configuration.md`](configuration.md)):
  lanes, statuses, WIP limits, required fields, transitions. Nothing
  project-specific is hard-coded into the engine.
- Optional, credential-free comparison against an external tracker such as
  Jira, and on-demand reading of the issue a card points at
  ([`external-issues.md`](external-issues.md)). You bring the
  adapter; this package ships no network code.
- A stable foundation for a UI, `voku/agent-loop`, or your own tooling, all
  consuming the same typed contracts
  ([`agent-loop-integration.md`](agent-loop-integration.md)).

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

See [`architecture.md`](architecture.md) for the design and
[`PLAN.md`](PLAN.md) for the reasoning behind these boundaries.
