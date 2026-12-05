<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/**
 * What one provider observed about the issue a card points at. `$status` is null when the card is not compared
 * against this provider (its explicit reference names another system).
 */
final readonly class CardIssueObservation
{
    /** The card carries an explicit `External issue` reference to this provider's system. */
    public const string BASIS_EXPLICIT_REFERENCE = 'explicit_reference';

    /** The card has no explicit reference; its card id is used as the issue key. */
    public const string BASIS_CARD_ID = 'card_id';

    /** The card's explicit reference names a different system. */
    public const string BASIS_OTHER_SYSTEM = 'other_system';

    /** The status came from {@see ExternalIssueStatusLookup::issueStatus()}. */
    public const string SOURCE_STATUS_LOOKUP = 'status_lookup';

    /** The key was returned by {@see ExternalIssueProvider::fetchActiveIssues()}. */
    public const string SOURCE_ACTIVE_QUERY = 'active_query';

    /** The key was absent from the active query, which proves neither closure nor activity. */
    public const string SOURCE_ABSENT_FROM_QUERY = 'absent_from_query';

    public function __construct(
        public string $cardId,
        public string $system,
        public string $key,
        public string $basis,
        public ?ExternalIssueStatus $status,
        public ?string $source,
    ) {
    }
}
