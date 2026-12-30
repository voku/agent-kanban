# Compatibility

Until 1.0 a breaking change needs no deprecation period. There are no fallbacks
for an earlier layout: this version reads the current one, and refuses the rest
with a message that names the command to run.

- **On-disk data** is brought along by `agent-kanban migrate`. `BoardMigration`
  is the only code that knows an earlier layout. A change of the on-disk format
  adds its step there, together with the check that refuses the old form.
- **The check is automatic.** Every command resolves the board through
  `BoardContextResolver`, which refuses a board of an earlier version (exit code
  5). `migrate --check` lists the steps and changes nothing.
- **Reading never writes.** Only `migrate` migrates.
- **PHP classes and CLI commands** that were replaced are removed, not
  deprecated. [`UPGRADING.md`](../UPGRADING.md) names each replacement.
