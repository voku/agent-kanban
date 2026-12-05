<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\ExternalIssue;

use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/** A provider that only lists active issues, counting its queries. */
final class ListingIssueProvider implements ExternalIssueProvider
{
    public int $queries = 0;

    /** @param list<string> $keys */
    public function __construct(private readonly array $keys, private readonly bool $fail = false)
    {
    }

    public function systemName(): string
    {
        return 'jira';
    }

    public function fetchActiveIssues(string $query): array
    {
        ++$this->queries;
        if ($this->fail) {
            throw new RuntimeException('tracker unreachable');
        }

        return array_map(static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, '', 'Open', null), $this->keys);
    }
}
