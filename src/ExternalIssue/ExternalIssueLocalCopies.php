<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/** The local attachment copies of one issue. */
final readonly class ExternalIssueLocalCopies
{
    /**
     * @param array<string, string> $paths attachment id => path of an existing copy
     * @param int $missing attachments without a copy when the call started
     * @param list<string> $failures why a missing attachment could not be copied
     */
    public function __construct(
        public array $paths = [],
        public int $missing = 0,
        public array $failures = [],
    ) {
    }
}
