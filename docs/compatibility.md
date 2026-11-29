# Compatibility

- Below the board root, `todo/cards/` (preferred) and `todo/jira/` (legacy) are
  both read; `todo/cards/` wins in full when both exist. Existing 0.x card
  files, including the legacy `Fit` and `Next pull rank` fields, keep parsing
  without migration.
- Reading a card file never silently rewrites it into a new format.
- Since 0.3.0 the standalone CLI defaults to `<cwd>/.agent-loop` instead of
  `<cwd>`. There is no fallback to the old location; move `todo/` once or pass
  `--root`. See [`UPGRADING.md`](../UPGRADING.md).
- The pre-1.0 `TodoBoardSource`/`TodoBoardVerifier`/`TodoBoardCli` PHP classes
  and their generated-Markdown-based CLI are **removed**, not deprecated. This
  project has one known consumer (`voku/agent-loop`) and the maintainer chose a
  clean break. `UPGRADING.md` lists the direct replacement for each removed
  class and CLI command.

The card-level rules are in
[`card-format.md`](card-format.md#backward-compatibility-with-0x-cards).
