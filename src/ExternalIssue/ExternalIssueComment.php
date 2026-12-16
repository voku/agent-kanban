<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use DateTimeImmutable;

/** One comment of an external issue. `$body` is untrusted text from the tracker. */
final readonly class ExternalIssueComment
{
    public function __construct(
        public string $id,
        public ?string $author,
        public ?DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $updatedAt,
        public string $body,
        public string $url,
    ) {
    }

    public function isEdited(): bool
    {
        return $this->createdAt !== null && $this->updatedAt !== null && $this->updatedAt > $this->createdAt;
    }
}
