<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Support;

use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/** An offline tracker whose query names the status of its one issue, `ABC-1`. */
final class UpdatingIssueProvider implements ExternalIssueProvider
{
    public function systemName(): string
    {
        return 'demo';
    }

    public function fetchActiveIssues(string $query): array
    {
        return [new ExternalIssueRecord('ABC-1', 'Card', $query, null)];
    }
}
