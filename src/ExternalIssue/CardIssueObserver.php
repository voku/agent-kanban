<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use voku\AgentKanban\Domain\Card;

/**
 * Observes whether the issue one card points at is still active, for consumers that must decide on it (for example a
 * host that stops work on an issue closed remotely). Unlike {@see ExternalIssueComparator}, whose reporting semantics
 * stay unchanged, absence from a filtered or paged active query is reported as {@see ExternalIssueStatus::Unknown},
 * never as closure: only an explicit {@see ExternalIssueStatusLookup} answer yields
 * {@see ExternalIssueStatus::Inactive}.
 *
 * Provider exceptions are not caught, so the caller decides how to fail closed.
 */
final class CardIssueObserver
{
    /**
     * @param list<ExternalIssueRecord>|null $activeIssues the provider's answer for $query when the caller already
     *                                                       fetched it; fetched here when null and needed
     */
    public function observe(Card $card, ExternalIssueProvider $provider, string $query, ?array $activeIssues = null): CardIssueObservation
    {
        $system = $provider->systemName();
        $reference = $card->externalIssue;
        $cardId = $card->id->toString();
        if ($reference !== null && $reference->system !== $system) {
            return new CardIssueObservation($cardId, $system, $reference->key, CardIssueObservation::BASIS_OTHER_SYSTEM, null, null);
        }
        $key = $reference === null ? $cardId : $reference->key;
        $basis = $reference === null ? CardIssueObservation::BASIS_CARD_ID : CardIssueObservation::BASIS_EXPLICIT_REFERENCE;

        if ($provider instanceof ExternalIssueStatusLookup) {
            return new CardIssueObservation($cardId, $system, $key, $basis, $provider->issueStatus($key), CardIssueObservation::SOURCE_STATUS_LOOKUP);
        }

        foreach ($activeIssues ?? $provider->fetchActiveIssues($query) as $issue) {
            if ($issue->key === $key) {
                return new CardIssueObservation($cardId, $system, $key, $basis, ExternalIssueStatus::Active, CardIssueObservation::SOURCE_ACTIVE_QUERY);
            }
        }

        return new CardIssueObservation($cardId, $system, $key, $basis, ExternalIssueStatus::Unknown, CardIssueObservation::SOURCE_ABSENT_FROM_QUERY);
    }
}
