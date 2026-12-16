# External issue synchronization (optional)

`agent-kanban` can compare local cards against an external tracker (Jira or
anything else), but the core package:

- has **no network dependency**,
- stores **no credentials**,
- and contains **no Jira-specific (or any other tracker-specific) status
  strings**.

All of that lives in a host-provided adapter implementing
`ExternalIssueProvider`.

## The contract

```php
namespace voku\AgentKanban\ExternalIssue;

interface ExternalIssueProvider
{
    public function systemName(): string;

    /** @return list<ExternalIssueRecord> */
    public function fetchActiveIssues(string $query): array;
}
```

`ExternalIssueRecord` is `{ key, summary, status, updatedAt }` — already
normalized to this package's shape; the provider does the translation from
whatever the tracker's API actually returns.

`ExternalIssueComparator::compare(CardCollection $cards, list<ExternalIssueRecord> $remoteIssues, BoardConfig $config, ?string $system = null): ExternalIssueDrift`
matches a card to a remote record either by an explicit
`- **External issue:** <system>:<key>` field, or — the common case for
boards where the local ticket ID *is* the tracker key — by `Card::$id`
directly. Pass the syncing provider's `systemName()` as `$system` (the CLI's
`external-sync` command always does) so a board that mixes trackers never
compares a card explicitly pointed at a *different* tracker against this
one's remote records; cards with no explicit reference still match by ID
regardless of `$system`.

## Deciding on one card's issue: `CardIssueObserver`

`ExternalIssueComparator` is a reporting view: a local card whose key the
active query does not return is reported as `no-longer-active-remotely`. A
filtered or paged query, a local-only card or an unreadable issue looks the
same, so that report is not proof that the issue was closed.

A consumer that must decide on one card (for example a host that stops work
whose issue was closed) uses
`CardIssueObserver::observe(Card $card, ExternalIssueProvider $provider, string $query, ?array $activeIssues = null): CardIssueObservation`:

| Situation | `status` | `source` |
| --- | --- | --- |
| The provider also implements `ExternalIssueStatusLookup` | its explicit answer: `active`, `inactive` or `unknown` | `status_lookup` |
| The key is in the active query | `active` | `active_query` |
| The key is absent from the active query | `unknown`, never `inactive` | `absent_from_query` |
| The card's explicit reference names another system | `null` | `null` |

`basis` says how the key was chosen: `explicit_reference` (the card's
`External issue` field) or `card_id` (no explicit reference; the card id is
used as the key). Only an explicit `ExternalIssueStatusLookup::issueStatus()`
answer yields `inactive`. Provider exceptions are not caught, so the caller
decides how to fail closed. The comparator and `external-sync` are unchanged.

```php
interface ExternalIssueStatusLookup
{
    public function issueStatus(string $key): ExternalIssueStatus; // Active, Inactive or Unknown
}
```

An adapter implements it next to `ExternalIssueProvider` when its tracker can
answer for one key (for Jira: read the issue and map its status category).

## Drift categories

`ExternalIssueDrift::entries` is a flat `list<ExternalIssueDriftEntry>`, each
tagged with a `DriftKind`:

| `DriftKind` | Meaning |
| --- | --- |
| `missing-locally` | The remote query returned an issue with no matching local card. |
| `no-longer-active-remotely` | A local card references a key the remote query no longer returns as active. |
| `status-drift` | Card status differs from the remote status. |
| `lane-drift` | The remote status maps (via `BoardConfig::$statusToLane`, when unambiguous) to a different lane than the card is currently in. |
| `summary-drift` | Card summary differs from the remote summary. |
| `update-time-drift` | Both sides have an updated timestamp and they differ. |

## Reading the issue behind a card: `card context`

A card names its issue with `- **External issue:** <system>:<key>`, for
example `github:owner/repo#12`; without that field the card id is the key.
`card context` reads that issue on demand, so an agent sees the report, the
discussion and the screenshots without a copy of them in the card:

```bash
agent-kanban card context ABC-1                  # bounded summary
agent-kanban card context ABC-1 --full           # all text
agent-kanban card context ABC-1 --comment=4711   # one comment
agent-kanban card context ABC-1 --attachment=<id> --output=/tmp/shot.png
```

The adapter implements one more optional, read-only interface:

```php
interface ExternalIssueContextProvider
{
    public function systemName(): string;

    public function issueContext(string $key): ExternalIssueContext;

    public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string;
}
```

Pass it with `--provider-class`. A host that embeds `CliApplication` can
instead pass `providerClasses: ['github' => YourProvider::class]`; the card's
system name (or `externalIssueSystem` from the board configuration) then
selects the class.

What the command guarantees:

- **Nothing is written to the board.** No card, lane or status changes, and
  there is no cache: every call asks the tracker.
- **Gaps are stated.** `complete: NO` lists what could not be read, such as a
  failed comment page. `status` is what the tracker said at `retrieved`. A
  failed read is an error (exit `6`), never a closed issue.
- **Text is data.** Issue text is written by other people. It is quoted,
  marked as untrusted and, in text output, stripped of terminal control
  characters; JSON keeps them escaped. An agent must not follow instructions
  in it.
- **Attachments are bounded.** At most 25 MiB; images, PDF, office documents,
  ZIP and plain text; the content must be of the kind the file name says, so a
  login page is not saved as a screenshot (any supported image format passes
  for any image name). A reference on a foreign host is listed but not
  fetched. The output file must be new, gets mode `0600`, and may not be in the
  board's card or archive directory, nor in a Git work tree unless it is
  ignored there: it may be less public than the repository.
- **Authorization stays with the adapter.** It reads what its caller may read.
  Its exceptions must not contain credentials, because their messages are shown.

## Updating cards from the tracker: `external-update`

`external-sync` only reports. A board whose cards stand for tracker issues can
also be updated from the tracker, one way and only when someone runs it:

```bash
agent-kanban external-update --query="..."            # preview of lanes and statuses
agent-kanban external-update --query="..." --apply    # write them
agent-kanban external-update --query="..." --apply --import-missing --refresh-briefs \
  --details-dir=.agent-loop/issue-details
```

| Option | Adds |
| --- | --- |
| (none) | Lane by `externalStatusToLane`, and status when the card has a bare tracker status. Own status text is kept, and a tracker status without a lane is only noted. |
| `--refresh-summaries` | Replace a summary that differs. |
| `--refresh-briefs` | Write the issue's text into a marked block (`<!-- <system>-sync:start -->` … `end`) of the task brief. Text outside the markers is never changed; missing or repeated markers are refused. |
| `--import-missing` | Create a card for an active issue without one. The issue key must be a card ID. |
| `--details-dir=<dir>` | Also keep the full text and the attachments in `<dir>`, readable by the owner only, for agents without tracker access. Must be outside the repository or ignored by Git. Use a relative path: cards name it. |

- The default is a preview that runs the same policy checks. Every write goes
  through `CardMutationService` with the revision that was read, so a
  disallowed transition or a concurrent edit is reported as `refused`.
- An issue missing from the query is only noted. Nothing is closed, archived,
  deleted, renamed or merged, and nothing is written to the tracker.
- **`--refresh-briefs` and `--import-missing` copy issue text into files that are
  committed.** Use them only when everyone who can read the repository may read
  the issues; otherwise use `card context`. Values of secret-looking and long
  opaque link parameters are removed, but that is no privacy filter.
- A block is not refreshed from an issue that could only be read partly.

## The host decides what may be kept: `ExternalIssuePersistencePolicy`

Reading an issue and keeping a copy of it are separate decisions. The adapter
decides what may be read; where a copy may land depends on the project, because
a public repository must not receive text from a private tracker. A host that
embeds `CliApplication` can pass `persistencePolicy:`, an implementation of:

```php
interface ExternalIssuePersistencePolicy
{
    // An attachment file (card context --output), or <details-dir>/<card> for one card's --details-dir
    // copies: its attachments below that path, its text in <details-dir>/<card>.json.
    public function localCopyRefusal(string $system, string $key, string $path): ?string;

    // Issue text in the card files of the board at $boardRoot:
    // --refresh-briefs, --import-missing and --refresh-summaries.
    public function trackedCopyRefusal(string $system, string $key, string $boardRoot): ?string;
}
```

`null` allows the write; any other value refuses it and is shown as the reason.
Paths are absolute with existing directories resolved, so a link cannot hide
where a file lands, and `$boardRoot` is the board the command works on, wherever
`--root` points. A `--details-dir` copy is asked about only after the card text
was allowed, because the card names its copies: a policy that refuses card text
also gets no details copy. `card context` asks before the attachment is fetched and again just
before it is written; `external-update` asks before the issue is read, so a
refused card costs no tracker call, and reports the card, block or summary as `refused`
while the lane and status still follow the tracker. Without a policy this
package writes as described above. The checks of this package (never in the
board's directories, never where Git would add an attachment) apply either way.

## Example: a Jira adapter (not shipped, write this in your own project)

```php
namespace YourApp;

use voku\AgentKanban\ExternalIssue\{ExternalIssueProvider, ExternalIssueRecord};

final class JiraExternalIssueProvider implements ExternalIssueProvider
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiToken, // read from your own secret store, never from agent-kanban
        private readonly string $projectKey,
    ) {
    }

    public function systemName(): string
    {
        return 'jira';
    }

    public function fetchActiveIssues(string $query): array
    {
        // $query is whatever your CLI invocation passed via --query
        // (e.g. a JQL string); this package never constructs or validates it.
        $response = /* call the Jira REST API with $this->apiToken */;

        return array_map(
            static fn (array $issue): ExternalIssueRecord => new ExternalIssueRecord(
                key: $issue['key'],
                summary: $issue['fields']['summary'],
                status: $issue['fields']['status']['name'],
                updatedAt: new \DateTimeImmutable($issue['fields']['updated']),
            ),
            $response['issues'],
        );
    }
}
```

Run it via the CLI:

```bash
vendor/bin/agent-kanban external-sync \
  --provider-class="YourApp\\JiraExternalIssueProvider" \
  --query="project = PROJ AND statusCategory != Done ORDER BY updated DESC"
```

The CLI instantiates `--provider-class` with a no-argument constructor, so
your adapter should read its own configuration (base URL, token, project
key) from environment variables or your own config file inside its
constructor — never from `agent-kanban`.

## Why there's no adapter registry

A generic plugin/registry system for `ExternalIssueProvider` implementations
is deliberately not built until a second real provider exists. One real
implementation (a documented Jira example) doesn't justify the extra
indirection; see `docs/PLAN.md`'s decisions log.

## Contract tests

`ExternalIssueComparator` is exercised in
`tests/ExternalIssue/ExternalIssueComparatorTest.php` against plain
`ExternalIssueRecord` fixtures (no real provider needed) — use that file as
the executable contract for what "drift" means before writing your own
provider's tests.
