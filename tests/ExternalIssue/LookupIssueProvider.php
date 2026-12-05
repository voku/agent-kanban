<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\ExternalIssue;

use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatusLookup;

/** A provider that also answers per-key status lookups, recording the keys it was asked about. */
final class LookupIssueProvider implements ExternalIssueProvider, ExternalIssueStatusLookup
{
    /** @var list<string> */
    public array $asked = [];

    public int $queries = 0;

    /** @param array<string, ExternalIssueStatus> $statuses */
    public function __construct(private readonly array $statuses)
    {
    }

    public function systemName(): string
    {
        return 'jira';
    }

    public function fetchActiveIssues(string $query): array
    {
        ++$this->queries;

        return [];
    }

    public function issueStatus(string $key): ExternalIssueStatus
    {
        $this->asked[] = $key;

        return $this->statuses[$key] ?? ExternalIssueStatus::Unknown;
    }
}
