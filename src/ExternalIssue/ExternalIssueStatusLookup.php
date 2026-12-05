<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/**
 * Optional companion of {@see ExternalIssueProvider}: an adapter that can ask the tracker about one issue key
 * implements it, so a consumer gets an explicit status instead of reading "absent from the active query" as closure.
 * Like the provider, it is host-supplied; this package performs no network call and holds no credentials.
 */
interface ExternalIssueStatusLookup
{
    /**
     * The tracker's explicit status for one key. Return {@see ExternalIssueStatus::Unknown} when the tracker gives no
     * authoritative answer; throw when it cannot be reached, so the caller can fail closed.
     */
    public function issueStatus(string $key): ExternalIssueStatus;
}
