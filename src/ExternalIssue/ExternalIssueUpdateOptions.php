<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/** What one {@see ExternalIssueBoardUpdate} may do. The default previews lane and status changes. */
final readonly class ExternalIssueUpdateOptions
{
    public function __construct(
        public bool $apply = false,
        public bool $importMissing = false,
        public bool $refreshBriefs = false,
        public bool $refreshSummaries = false,
        public string $actor = 'external-update',
    ) {
    }
}
