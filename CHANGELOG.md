# Changelog

All notable changes to this project will be documented in this file.

## 0.6.7 - 2027-01-02

### Fixed

- Archiving the last card of a board leaves a `.gitkeep` in the card directory. Git keeps no empty directory, so a fresh clone had none and failed `verify`. The same holds for the archive when its last card is restored.

## 0.6.6 - 2027-01-02

### Added

- `agent-kanban --version` prints the installed version.

### Fixed

- The error for a missing project prefix names the full path of the configuration file to create and its content, and for an Agent Loop project the setup command. Before, it named paths without their directory.
- An unknown command is reported as unknown (exit code 1) in a project without a board too. Before, the error was about the missing board.
- `missing-card-directory` says how to repair it: create the directory and commit a `.gitkeep` in it.
- `help` prints the GitHub address of the command reference, because `docs/` is not in the installed package.

## 0.6.5 - 2027-01-02

### Fixed

- `render --search` also finds a card by its title, its next action and its wave, as `BoardQueryService::search()` does, for the board and for the archive. Before, a search for a word of the title found nothing. The table of a filtered board shows the title.

## 0.6.4 - 2026-12-31

### Fixed

- `BoardConfigurationWriter::bootstrapConventional()` puts a `.gitkeep` into the card and archive directories. Git keeps no empty directory, so a clone of a new project had none and failed `verify` with `missing-card-directory`. A project that is set up already gets the files with the next bootstrap, for example `agent-loop setup scaffold`.

## 0.6.3 - 2026-12-30

### Added

- `render --archived` lists the archived cards of a board with the disposition and the name each was archived with; `MarkdownCardRepository::loadArchived()` and `JsonBoardRenderer::archivedCardsToEnvelope()` do the same in PHP. Until now an archived card could only be restored by someone who knew its id.
- `summary --format=json` says in `hasArchive` whether the board has an archive, so that a caller does not offer a command the board refuses.

## 0.6.2 - 2026-12-30

### Added

- `summary --format=json` lists the configured boards in `boards`, with the id `--board` takes, the default board and the one the summary is about. `BoardContextResolver::resolveWithProvenance()` returns the same list in `boards`. Until now a reader had to parse `kanban.config.json` to know which boards there are.

## 0.6.1 - 2026-12-30

### Added

- `card update --clear=<field,...>` empties optional fields; `CardMutationService::update()` takes them as `clear:`. Until now a field that was set could not be emptied, because an option without a value is refused.

### Fixed

- A task brief or handoff text with a line that starts with `## ` is refused. That line starts the next section of the card file, so everything from it on was missing from the text the next time the card was read.

## 0.6.0 - 2026-12-30

### Added

- The JSON of `summary` names the allowed lane moves in `transitions`, so a user interface can offer `card move` without repeating the board's rules.
- `agent-kanban migrate` brings a board of an earlier version to the current layout; `--check` only lists the steps and exits 4 when there are any. `Migration\BoardMigration` offers the same to a host (`plan()`, `apply()`, `assertCurrent()`).
- A board that needs the migration is refused with exit code 5 and the command to run, by every command and by `BoardContextResolver`; `BoardConfig::fromArray()` refuses the removed setting as well. A single card in the notation of 0.1 is refused as any other invalid card is: exit code 4 from `verify`, 1 from the other commands.

### Removed

- **Breaking:** the second, "legacy" card directory. A board has one `cardDirectory`; `todo/jira/`, `cards/` and `jira/` are no longer read as a fallback. `legacyCardDirectory`, `BoardConfig::LEGACY_CARD_DIRECTORY`, `BoardVerificationContext::$bothCardDirectoriesExist` and the `source-directory-ambiguity` violation are gone; `BoardConfig::PREFERRED_CARD_DIRECTORY` is now `DEFAULT_CARD_DIRECTORY`.
- **Breaking:** reading `Next pull rank` as `Priority`, and a `#### <ID>:` block as the task brief. See [UPGRADING.md](UPGRADING.md#to-06).

## 0.5.9 - 2026-12-18

### Changed

- The Composer dist archive no longer ships development-only files: `.claude/`, `.release/`, `AGENTS.md`, `CODE_OF_CONDUCT.md`, `CONTRIBUTING.md`, `Makefile`, `SECURITY.md`, `docs/` and `renovate.json` are marked `export-ignore`. The documentation stays in the repository on GitHub; `bin/agent-kanban`, `src/`, `README.md`, `CHANGELOG.md`, `UPGRADING.md` and `LICENSE` still ship.

## 0.5.8 - 2026-12-16

### Added

- `ExternalIssuePersistencePolicy`, an optional host decision whether tracker content may be written into files. `CliApplication` accepts it as `persistencePolicy:` and asks it before `card context --attachment --output` writes a file (with the resolved path, before the fetch and again before the write) and before `external-update` copies issue text into the cards of the board it works on (`--refresh-briefs`, `--import-missing`, `--refresh-summaries`; the policy gets the resolved board root) and, once that is allowed, into one card's directory under `--details-dir`. A refusal names the host's reason and writes nothing; the lane and status update is not held back. Without a policy nothing changes (#89).

### Fixed

- `docs/external-issues.md` no longer claims that voku/agent-loop registers a provider for `agent-loop board`; it does not yet.

## 0.5.7 - 2026-12-16

### Added

- `card context <ID>` reads the external issue a card points at, on demand and read-only: description, comments in source order and attachment references, with author, times and URL. The default is a bounded summary; `--full`, `--comment=<id>` and `--attachment=<id> --output=<new file>` show the rest. Gaps are named instead of implied away, tracker text is marked as untrusted and quoted, and an attachment is checked for size and type and written with mode `0600`, never where Git would add it. The host supplies the adapter through the new optional interface `ExternalIssueContextProvider`; this package still has no network code and no credentials (#89).
- `CliApplication` accepts `providerClasses` (system name => provider class) from an embedding host, so `--provider-class` can be omitted for `card context` and `external-sync`.
- `external-update` brings cards in line with the tracker's active issues, one way and only when run: lanes and statuses by default, with `--refresh-summaries`, `--refresh-briefs` (a marked block in the task brief) and `--import-missing` on request. It previews unless `--apply` is given, keeps own status text and own brief text, writes through `CardMutationService`, and reports what board policy or a concurrent edit refused. `external-sync` is unchanged (#89).
- `externalStatusToLane` in the board configuration maps tracker statuses to lanes without restricting the status text of cards, as `statusToLane` does.
- `CardMutationService::move()` accepts `status`, `summary` and `taskBrief` and writes them together with the lane.

## 0.5.6 - 2026-12-14

### Fixed

- `MarkdownCardRepository::loadAllLenient()` names the card of a file that fails to parse: `CardLoadFailure::cardId` is the id the file name has when that is a valid card id (`ABC-12.md` gives `ABC-12`, reported upper-case as for a card). Before, it was `null` for every parse failure, so a consumer that lists tasks by card id had to read the id out of the path itself, as agent-loop's `workflow status --all` did. A file in the card directory whose name is not a valid card id, such as `README.md` or `ABC-007.md`, still has no `cardId`. The `verify` violation for a file that fails to parse carries the same id (voku/agent-loop#1689).

## 0.5.5 - 2026-12-10

### Added

- `card restore <ID> --by=<name>` records who brought the card back out of the archive as `- **Restored by:** <name>` and when as `- **Restored at:** <UTC ISO-8601>` on the live card; `CardMutationService::restore(..., restoredBy:)` does the same. `CardRestore::restoredBy(Card): ?string` and `CardRestore::restoredAt(Card): ?DateTimeImmutable` read them (`restoredAt` is null without a name or with a time that is not `DATE_ATOM`). A restore without a name removes both, so they never describe an earlier restore. A lane move keeps them, because the card is still the one that was brought back, and a new archive removes them. The time lets a consumer order the restore against its own records: agent-loop can tell a restore after a Run's close from a card a later close left behind. An empty, multi-line or longer than 200 characters name is refused before anything moves. The name is written into the archived card before it moves and the archive fields are removed after it. A move that fails therefore leaves the archived card with its disposition and archiver, which a retry restores, and a failure after the move leaves a live card that already names who restored it and when. An active card already in place refuses the restore before anything is written. The board stores the name and judges nothing. agent-loop can then tell a card a human restored after its Run closed from one a failed archive left behind, and leave it on the board instead of archiving it again (voku/agent-loop#1406, maintainer decision A).

## 0.5.4 - 2026-12-10

### Fixed

- `card archive` writes `Archive disposition` and `Archived by` into the live card before it moves the card into the archive, as its documentation already said. Before, the card moved first and the fields were written into the archive afterwards: a failed write there left an archived card without its disposition or archiver, and a retry could not find it. Now a failure leaves the card on the board, and a retry archives it with its fields. An archived card already at the destination refuses the archive before anything is written. agent-ui's named archive goes through this path (voku/agent-ui#258).

## 0.5.3 - 2026-12-10

### Added

- `card move <ID> --to=<LANE> --actor=<name>` records who moved the card as `- **Moved by:** <name>` and the lane it left as `- **Moved from:** <lane>`; `CardMove::movedBy(Card): ?string` and `CardMove::movedFrom(Card): ?Lane` read them. A move without an actor removes both, so they never describe an earlier move. A claim that moves the card to DOING records the claimant the same way. A move to the lane the card is already in keeps the last mover. An empty, multi-line or longer than 200 characters actor is refused before the card changes. The board stores the name and judges nothing. agent-loop uses it to leave a card a named human moved out of DOING where the human put it (voku/agent-loop#1406).

## 0.5.2 - 2026-12-09

### Added

- `card archive <ID> --by=<name>` records who archived a card as `- **Archived by:** <name>` in the archived file, next to the optional disposition. In PHP: `CardMutationService::archive(..., archivedBy: <name>)`, and `MarkdownCardRepository::archivedBy(CardId): ?string` reads it back. An empty, multi-line or longer than 200 characters name is refused before the card moves, and `restore` removes the field together with the disposition. The board stores the name and judges nothing: agent-loop can let a named human's archive close the governed Run, which is a decision Loop owns (voku/agent-loop#1406).

### Fixed

- `card archive` and `card restore` now move the card before they write its archive fields. A refused move, for example a card that already exists at the destination, therefore leaves both files as they were. Before, a refused `restore` had already removed `Archive disposition` from the archived card. An archive also drops archive fields an earlier archive left on the card, so `Archived by` always names this archive's human or is absent.

## 0.5.1 - 2026-12-08

### Added

- `CardId::tryFromString(string $value): ?self` returns null where `fromString()` throws, for callers that must treat "no card ID" as an expected answer. An example is a task id that may or may not name a card (voku/agent-loop#1607). Both methods share one private validation, so the format, the normalisation, the NUL check and the `PHP_INT_MAX` limit cannot drift apart.

## 0.5.0 - 2026-12-05

### Added

- `CardIssueObserver::observe()` reports whether the issue one card points at is still active, as a typed `CardIssueObservation` (`status`, `basis`, `source`). Absence from a filtered or paged active query is `unknown`, never closure; only the new optional adapter interface `ExternalIssueStatusLookup::issueStatus(string $key): ExternalIssueStatus` (`active`, `inactive`, `unknown`) yields `inactive`. A card whose explicit reference names another system is not observed, and a card without an explicit reference is marked `basis: card_id`. `ExternalIssueComparator` and `external-sync` keep their reporting semantics (voku/agent-loop#1479).

### Changed

- `agent-kanban --help` states the real standalone `--root` default, `<cwd>/.agent-loop`, as `docs/cli.md` now does too. No behaviour changed.
- The README now leads with the deterministic guarantees, and its reference material moved into `docs/` (`boundaries.md`, `compatibility.md`, `development.md`, `docs/README.md`).

## 0.4.11 - 2026-11-29

### Fixed

- `card archive --disposition=completed|dropped` works from the CLI. 0.4.10 added the option to `card archive` but not to the parser's list of known options, so the CLI refused it with "Unknown option: --disposition."; only the PHP API (`CardMutationService::archive(..., disposition:)`) worked. A CLI test now covers the option and an unknown value.

## 0.4.10 - 2026-11-29

### Added

- `card archive <ID> --disposition=completed|dropped` records why a card left the board, as `- **Archive disposition:** …` in the archived file (`CardMutationService::archive(..., disposition:)`, enum `ArchiveDisposition`). `MarkdownCardRepository::archivedDisposition(CardId): ?ArchiveDisposition` reads it: null when the card is not archived or was archived without a disposition (every earlier archive), so a consumer never reads an old archive as completed; an unknown stored value throws `ValidationException`. `card restore` removes the field. A consumer such as voku/agent-loop can tell finished work kept on record from dropped or unknown work (voku/agent-loop#1325).

## 0.4.9 - 2026-11-28

### Added

- `MarkdownCardRepository::findArchived(CardId): ?Card` reads one archived card, read-only, through the same parser and validation as `load()`. It returns null when the board has no `archiveDirectory`, when the id was never archived, or when the archived entry is a symlink. A malformed archived file fails instead of being returned partly read. Before, consumers could only count archived cards (`archivedCount()`), so a host such as agent-ui had to show "not found" for an archived task or parse `todo/archive/*.md` itself (#64).

## 0.4.8 - 2026-11-08

### Changed

- Generate default and `--generate-id` card IDs as an unchanged `PREFIX-NUMBER` using a 20-bit truncated SHA-256 of the board worktree's Git branch name and a 43-bit cryptographically random suffix. Different branches have stable numeric namespaces; independent worktrees sharing a branch still get fresh random suffixes. Detached HEAD, no Git, or non-Git roots retain the previous fully random 63-bit fallback; inherited repository-local Git environment overrides are excluded from branch detection, and explicit and existing IDs are unchanged. Document the reduced per-branch collision budget and test real Git worktrees.

## 0.4.7 - 2026-11-07

### Fixed

- Generate collision-resistant card IDs by default when `card create` omits an explicit ID, so normal follow-up creation in independent Git branches cannot accidentally reuse the same next sequential number. Preserve explicit external/legacy IDs and `--generate-id`; the two-worktree Git merge regression now exercises the default path.

## 0.4.6 - 2026-10-24

### Security

- Refuse lock acquisition through a symlinked lock path so lock creation cannot be redirected outside the board root.

### Fixed

- `card create <ID>` (`CardMutationService::create`) now rejects an ID that belongs to an archived card, using the same `MarkdownCardRepository::isIdentityOccupied` check as generated IDs, instead of silently creating a second card that `verify` later reports as `archive-conflict`. Active and legacy duplicates keep conflicting. Restore semantics are unchanged. Fixes #50.

## 0.4.5 - 2026-10-18

### Added

- `CardIdGenerator` and `agent-kanban card create --generate-id`: collision-resistant card IDs for boards without an external ticket authority. The number is a uniformly random positive 63-bit integer from the system CSPRNG, never derived from the board's current maximum, so independent Git branches created from the same base no longer pick the same `PREFIX-NUMBER` (and then collide on `<ID>.md` or on every task-linked record outside the board). The ID keeps the existing `PREFIX-NUMBER` shape; existing IDs, card files and external ticket IDs are unchanged, an explicit `<ID>` still works, and combining it with `--generate-id` is a usage error. Generation never hands out an ID already taken locally by an active, legacy or archived card, fails after a bounded number of attempts, and refuses to run on a 32-bit PHP build instead of silently shrinking the ID space. Documented in `docs/card-format.md` ("Choosing a card ID").

### Fixed

- `CardId` no longer silently saturates a number above `PHP_INT_MAX`: `PREFIX-9223372036854775808` is now rejected as an invalid ID instead of being accepted with a wrong `number`.
- A card file that still contains unresolved Git merge-conflict markers (`<<<<<<<` / `>>>>>>>` at the start of a line) is now rejected when read, and `verify` reports it as the new stable violation code `unresolved-merge-conflict` and exits non-zero. Previously `verify` printed "Board verification passed." for a board in the middle of an `add/add` merge conflict. `=======` is not checked because it is also a valid Markdown setext underline.

## 0.4.4 - 2026-09-06

### Added

- `BoardConfigurationWriter::bootstrapConventional()` now owns the complete
  conventional empty-board bootstrap: it creates an archive-capable default
  configuration when needed, resolves any existing configuration as authority,
  and initializes the resolved card/archive storage without exposing those
  private directories to embedding consumers.
- Bootstrap directory creation rejects symlink and non-directory path
  components instead of silently traversing them.

## 0.4.3 - 2026-09-06

### Added

- `BoardConfigurationWriter` gives embedding consumers an owner-controlled way
  to create the conventional board configuration from a validated `BoardConfig`.
  Consumers no longer need to spell or serialize `todo/kanban.config.json`, and
  existing configuration is never overwritten by bootstrap calls.

### Fixed

- The multi-board JSON verification regression now narrows the decoded
  `violations` field before counting it, restoring PHPStan-max cleanliness on
  the exact released source without changing runtime behavior.

## 0.4.2 - 2026-09-05

### Added

- `BoardContextResolver::resolveWithProvenance()` and
  `resolveOptionalWithProvenance()` expose the configuration evidence already
  used during canonical board resolution. Embedding consumers receive a typed
  `BoardConfigurationMode` (`json`, `metadata`, or `inferred`) plus the exact
  winning config/metadata source path when one exists, without reconstructing
  Kanban-private paths themselves. Existing `resolve()` and `resolveOptional()`
  behavior remains unchanged.

## 0.4.1 - 2026-09-05

### Added

- `BoardContextResolver::resolveOptional()` gives embedding consumers a typed
  optional-board contract: it returns `null` only when no config, board metadata,
  or card-prefix evidence resolves a board, while malformed existing board
  configuration still fails with `ConfigurationException`. Consumers no longer
  need to reconstruct private board paths or match resolver error text merely to
  distinguish "no board here" from "broken board".

## 0.4.0 - 2026-09-04

### Added

- Flat and custom board directory layouts: `kanban.config.json` and `board.md`
  may live at the repository root without a `todo/` subdirectory, with `cards/`
  and `jira/` fallback resolution in `MarkdownCardRepository` and
  `ProjectPrefixInference`. Verification violation messages no longer hardcode
  `todo/board.md` and `TODO.md`.

### Fixed

- `verify` now covers every configured board instead of only the default one,
  and `--board` is a known global option. Multi-board support existed in the
  library and the UI, but `ArgvParser` rejected `--board` as unknown and
  `CliApplication` never passed a board id to `BoardContextFactory::create()`.
  A repository with three configured boards reported one "Board verification
  passed." line while two card directories were never read, so a broken card on
  a non-default board still exited 0. The worst exit code across boards now
  wins. **Expect previously-hidden violations to surface on non-default boards.**
- A board that names its own `cardDirectory` no longer inherits the global
  `todo/jira` default as its `legacyCardDirectory`. In a multi-board config that
  path is another board's directory, so a board whose configured directory was
  missing silently read, verified and would have written that other board's
  cards under the wrong project prefix. An explicit `legacyCardDirectory` is
  still honored, and a conventional board keeps the `todo/cards` -> `todo/jira`
  migration fallback.
- Verifying a board whose configured card directory does not exist is now a
  `missing-card-directory` error. It previously loaded zero cards and reported
  "Board verification passed." - success over none of its scope, the same false
  green this release fixes for unvisited boards.
- A board whose preferred and legacy card directories are the same path is no
  longer reported as ambiguous against itself ('Both "todo/jira" and
  "todo/jira" exist').
- Board metadata (`board.md`) and index (`TODO.md`) verification in multi-board
  repositories now scopes metadata and index checks to matching boards, preventing
  false-positive prefix or directory inconsistency errors on non-default boards
  when a default board metadata file exists.

### Changed

- Add a memory limit to the `phpstan` Composer script and fix php-cs-fixer
  docblock formatting.

## 0.3.4 - 2026-09-01

### Fixed

- Repair the multi-board configuration static contract introduced in 0.3.3: keep untrusted optional `id`/`title` inputs correctly typed until runtime validation, expose the already-enforced non-empty board set to PHPStan, and remove the resulting dead null guard. Runtime behavior is unchanged.

### Validation

- Exact-head PHP 8.3, 8.4 and 8.5 CI passes, including PHPUnit, PHPStan, coding style, Composer validation and the clean installed consumer.

## 0.3.3 - 2026-09-01

### Added

- `BoardConfig` & `BoardContextResolver`: Added multi-board support. `todo/kanban.config.json` can now configure multiple boards under a `"boards"` array and specify a `"defaultBoard"`. `BoardContextResolver::resolveAll()` resolves all configured boards, and `BoardContextResolver::resolve()` supports resolving a specific board by board ID or project prefix.

## 0.3.2 - 2026-08-17

### Fixed

- Value-taking long CLI options now accept both `--name=value` and
  `--name value`, so delegated callers such as `agent-loop board` use the
  same option grammar as the umbrella workflow commands. Strict validation
  for unknown, duplicate, boolean, empty and missing option values remains
  unchanged.
- CLI help and validation messages now describe that two-form contract
  without implying that the equals form is mandatory.

## 0.3.1 - 2026-08-16

### Added

- `card create` accepts `--brief=<text>`, so a card can be created atomically
  with the task brief required by its target lane.

### Fixed

- Card mutations now reuse the board verifier before persistence and reject
  candidate state that would immediately make the board verifier-invalid.
  This closes the split-brain where a mutation could report success and the
  next `verify` would reject the written card.
- READY cards can therefore be created in one write when all required fields
  are supplied, while create/move/claim/release/restore cannot silently
  introduce card-local verifier errors.

## 0.3.0 - 2026-08-15

### Changed

- **Breaking:** the standalone CLI default workspace moves from `<cwd>` to
  `<cwd>/.agent-loop`, so the default board directory moves from `todo/` to
  `.agent-loop/todo/`. There is deliberately no hidden fallback or dual-read;
  callers that keep a custom/legacy location must pass `--root` explicitly.
  The typed PHP APIs remain explicit about their root and therefore do not
  inherit this CLI-only migration. See `UPGRADING.md`.
- Release tags can now be requested deterministically through
  `.release/<version>.json`, bound to an exact candidate SHA. This matches the
  release mechanism used by the sibling agent packages instead of relying on
  an unrecorded manual tag step.

### Added

- `--fields=<a,b,c>` for the commands that emit card objects (`render`,
  `lane`, `next-pull`, `card show`): emit only the named card fields instead
  of the complete card object. Cuts the dominant cost of feeding board JSON to
  a coding agent, which is the unbounded `taskBrief`/`handoffNotes` prose and
  the 64-character `revision` digest repeated for every card.
- `--compact` (any command, `--format=json` only): emit JSON without
  pretty-print indentation and newlines.
- `Rendering\CardFieldSelection`, and optional `CardFieldSelection`/`compact`
  arguments on `JsonBoardRenderer::cardToArray()`, `cardToEnvelope()`,
  `cardsToEnvelope()` and `encode()`, so the same reduction is available to
  PHP callers.
- `Cli\OutputOptions`, the typed value object carrying a command's format,
  compact flag and field selection.

Both options are additive. `schemaVersion` is unchanged: a reduced card object
is a documented subset of the existing `card` shape — same envelope, same
canonical key order — not a new shape. Output for callers that pass neither
option is byte-for-byte unchanged. `id` is always emitted, whether or not it
was named. Both options are rejected with exit code `1` when used without
`--format=json`, as is an unknown, repeated or empty field name, rather than
being silently ignored.

See `docs/cli.md` ("Keeping JSON output small"), `docs/json-format.md`
("Reduced card objects") and `docs/agent-loop-integration.md` ("Reading a
board without spending the context window").

### Fixed

- A malformed option token (`--fields`, `--fields=`, `--limit`, `--bogus=1`,
  `--compact=yes`, a repeated option, ...) escaped the CLI as an uncaught
  exception: a raw stack trace on STDERR and exit code `255`, instead of the
  documented `ValidationException` behavior of a clean message and exit code
  `1`. `ArgvParser::parse()` ran outside `CliApplication::run()`'s error
  boundary; it now runs inside it, and `--format=json` is honored for these
  errors too, so a JSON-only consumer gets a JSON `error` document rather than
  a stack trace. Present since 0.2.0 and not specific to the new options.

## 0.2.1 - 2026-07-13

- Handle additional case for empty priority in CardParser

## 0.2.0 — 2026-07-12

... typed engine, safe mutations, JSON output, CLI rewrite

This is a large architectural rework building toward a stable 1.0 API,
**including breaking changes**: the pre-1.0 `TodoBoardSource`/
`TodoBoardVerifier`/`TodoBoardCli` classes and the CLI commands built on them
are removed outright rather than kept as deprecated facades, since this
project has one known consumer (`voku/agent-loop`) and a clean break was
judged better than carrying the old generated-Markdown architecture forward.
See `docs/PLAN.md` for the full rationale and `UPGRADING.md` for a
class-by-class and command-by-command migration guide.

The on-disk board format is unchanged and fully backward compatible — see
"Compatibility" below.

### Added

- A typed domain model (`Domain\Card`, `CardId`, `Lane`, `CardStatus`,
  `CardRevision`, `Claim`, `ExternalIssueRef`, `CardCollection`) parsed
  directly from card files — no intermediate generated Markdown.
- `Config\BoardConfig`: project prefix, lanes, status-to-lane mapping, WIP
  limits, required fields per lane, transitions, format version, archive
  directory, external-issue system name. Nothing project-specific is
  hard-coded in the engine anymore.
- `Repository\CardParser` / `CardSerializer`: a formally specified,
  deterministic card format (`docs/card-format.md`) with stable field order,
  newline normalization, and documented invalid-input behavior. Unknown
  bullet fields (e.g. the legacy `Fit` field) round-trip losslessly as
  extension fields.
- `Repository\MarkdownCardRepository`: strict (`loadAll()`) and lenient
  (`loadAllLenient()`) loading, atomic writes (`atomicWrite()`), atomic
  moves (`moveFile()`, used by archive/restore), symlink-safe.
- `Query\BoardQueryService`: typed board queries (summary, by lane/status/
  assignee/domain, search, next-pull candidates, blocked cards, WIP health)
  over parsed cards — never over rendered Markdown.
- `Rendering\BoardRenderer` (Markdown, generic — no hard-coded project
  policy prose) and `Rendering\JsonBoardRenderer` (versioned JSON; see
  `docs/json-format.md`).
- `Verification\BoardVerifier`: structured `VerificationReport` of
  `Violation`s with a stable `ViolationCode`, `Severity`, and card/field/file
  context. Never writes to STDOUT/STDERR. Covers duplicate card IDs, invalid
  filenames/prefixes, unsupported lanes, invalid status-to-lane mappings,
  missing required fields/task briefs, invalid timestamps, malformed/
  duplicate metadata, invalid WIP counts, invalid claims, invalid transition
  states, board-metadata inconsistencies, stale/incompatible format
  versions, archive conflicts, and source-directory ambiguity.
- `Transition\TransitionPolicy` / `TransitionResult`: configurable,
  validated lane-to-lane moves, decoupled from file writing.
- `Mutation\CardMutationService` / `MutationResult`: atomic, conflict-aware
  `create`/`update`/`move`/`claim`/`release`/`archive`/`restore`, all
  supporting `dryRun` and an optional `expectedRevision` (SHA-256-based
  optimistic concurrency). The original file is preserved on any failure.
- A small, deliberately non-distributed claim model (`Domain\Claim`): a
  current non-expired claim can't be silently replaced; expired claims can.
- `ExternalIssue\ExternalIssueProvider` / `ExternalIssueComparator`: a
  generic, credential-free, network-free contract for comparing local cards
  against an external tracker, replacing the Jira-specific logic previously
  built into the CLI. See `docs/external-issues.md`.
- A rewritten CLI (`Cli\CliApplication`) that delegates to the above:
  `help`, `summary`, `render`, `verify`, `next-pull`, `lane`,
  `card show/create/update/move/claim/release/archive/restore`,
  `external-sync`, with `--format=text|markdown|json`, `--dry-run`,
  `--expected-revision`, `--root`, `--config`, and documented, stable exit
  codes. See `docs/cli.md`.
- Full documentation set: `docs/architecture.md`, `card-format.md`,
  `configuration.md`, `cli.md`, `php-api.md`, `json-format.md`,
  `concurrency.md`, `external-issues.md`, `agent-loop-integration.md`,
  `troubleshooting.md`, plus `UPGRADING.md`, `CONTRIBUTING.md`,
  `SECURITY.md`.
- PHPStan at `max` level and php-cs-fixer, both passing on `src/` and
  `tests/`; `composer cs-check` / `cs-fix` scripts; CI matrix across PHP
  8.3/8.4/8.5 plus a clean-Composer-install verification job.
- A comprehensive test suite (unit, filesystem/concurrency integration, CLI
  subprocess, and compatibility tests) — see `docs/PLAN.md`'s VERIFY section
  for what was actually run and how.
- Hardened concurrency and path safety in `MarkdownCardRepository`: writes
  and moves take an exclusive per-card-file lock (`flock()`) and re-check
  the expected revision *while holding it*, so the file cannot change
  between that check and the write from another process using the
  repository API; lock files are removed after use without reintroducing
  the classic `flock()`-then-`unlink()` race (see `docs/concurrency.md`).
  Every path the repository touches is confined to the board root and
  checked component-by-component for symlinks, not just at the final
  segment. `BoardConfig` rejects an absolute, `..`-containing, or
  NUL-byte-containing configured directory outright (see
  `docs/configuration.md`).
- `Cli\ArgvParser` now rejects unknown options, duplicate options, a
  missing value on a non-boolean option, a value on a boolean flag, and a
  non-integer value where an integer is required, instead of silently
  falling back to a default. `CliApplication` additionally validates
  options against a per-command allow-list, so e.g. `summary --actor=x` or
  `verify --title=x` are rejected rather than silently ignored, even though
  `--actor`/`--title` are valid options for other commands. See
  `docs/cli.md`.

### Changed

- `bin/agent-kanban` now runs `Cli\CliApplication` instead of the removed
  `TodoBoardCli`. See `UPGRADING.md` for the full command mapping.

### Removed (breaking)

- **`TodoBoardSource`, `TodoBoardVerifier`, `TodoBoardCli`, `TodoBoardCard`,
  `TodoBoardRenderOptions`, and `JiraIssueProvider` are deleted**, not
  deprecated. Each has a direct typed-engine replacement documented in
  `UPGRADING.md` with a before/after code example. These classes generated
  and then re-parsed a large project-specific Markdown document — exactly
  the architecture pattern this release removes — and hard-coded German
  Jira status names, a fixed WIP limit of `3`, and required section
  headings from that one rendered template. None of that exists anywhere in
  the new engine; equivalent behavior is available as host `BoardConfig`
  (`docs/configuration.md`) or host documentation, never as an engine
  invariant.
- **CLI commands `ticket`, `context`, `brief`, and `jira-sync`** (and
  `jira-sync`'s `--jql` option) are removed rather than kept as aliases. Use
  `card show`, `card show` (includes the task brief), and
  `external-sync --provider-class=... --query=...` respectively — see
  `UPGRADING.md`.
- The generated-Markdown-as-internal-database pattern: nothing in this
  package parses its own rendered output anymore.

### Compatibility (unchanged)

- The on-disk card format is fully backward compatible: `todo/cards/`
  (preferred) and `todo/jira/` (legacy) are both still read, existing 0.x
  card files (including the legacy `Fit` field, `Next pull rank` field, and
  `dd.mm.YYYY` timestamp format) parse unchanged, and no card file is ever
  silently rewritten by reading it. Only the PHP classes and CLI commands
  built *around* that format changed.

## 0.1.0 - 2026-06-22

- add support for preferred card directory (`todo/cards`) over legacy
  (`todo/jira`)
