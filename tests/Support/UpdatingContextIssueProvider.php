<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Support;

use voku\AgentKanban\ExternalIssue\ExternalIssueAttachment;
use voku\AgentKanban\ExternalIssue\ExternalIssueContext;
use voku\AgentKanban\ExternalIssue\ExternalIssueContextProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;

/** {@see UpdatingIssueProvider} that can also read the issue, for `--refresh-briefs` and `--import-missing`. */
final class UpdatingContextIssueProvider implements ExternalIssueProvider, ExternalIssueContextProvider
{
    public function systemName(): string
    {
        return 'demo';
    }

    public function fetchActiveIssues(string $query): array
    {
        return (new UpdatingIssueProvider())->fetchActiveIssues($query);
    }

    public function issueContext(string $key): ExternalIssueContext
    {
        return (new ContextIssueProvider())->issueContext($key);
    }

    public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string
    {
        return (new ContextIssueProvider())->fetchAttachment($key, $attachment, $maxBytes);
    }
}
