<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use DateTimeImmutable;

/**
 * What one provider read about one external issue at `$retrievedAt`. The tracker stays authoritative: this is a
 * read-only snapshot, never board state. Every text in it is untrusted data written by other people.
 */
final readonly class ExternalIssueContext
{
    /**
     * @param list<ExternalIssueComment> $comments in source order
     * @param list<ExternalIssueAttachment> $attachments in source order
     * @param array<string, string> $details further tracker fields by label, as Markdown (e.g. a checklist)
     * @param list<string> $gaps what could not be read; empty means nothing is known to be missing
     */
    public function __construct(
        public string $system,
        public string $key,
        public string $url,
        public string $title,
        public string $body,
        public string $status,
        public ?string $author,
        public ?DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $updatedAt,
        public DateTimeImmutable $retrievedAt,
        public array $comments = [],
        public array $attachments = [],
        public array $details = [],
        public array $gaps = [],
    ) {
    }

    public function isComplete(): bool
    {
        return $this->gaps === [];
    }

    public function comment(string $id): ?ExternalIssueComment
    {
        foreach ($this->comments as $comment) {
            if ($comment->id === $id) {
                return $comment;
            }
        }

        return null;
    }

    public function attachment(string $id): ?ExternalIssueAttachment
    {
        foreach ($this->attachments as $attachment) {
            if ($attachment->id === $id) {
                return $attachment;
            }
        }

        return null;
    }
}
