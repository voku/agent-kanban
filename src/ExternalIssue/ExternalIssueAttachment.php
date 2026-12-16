<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/**
 * A file or image an external issue refers to. `$retrievable` is false for a reference the provider lists for
 * completeness but does not fetch, such as an image on a foreign host.
 */
final readonly class ExternalIssueAttachment
{
    /** The issue as a whole, for trackers that do not attach a file to one text. */
    public const string ORIGIN_ISSUE = 'issue';

    /** The issue's description. */
    public const string ORIGIN_BODY = 'body';

    /** Prefix of a comment origin, followed by the comment id. */
    public const string ORIGIN_COMMENT_PREFIX = 'comment:';

    public function __construct(
        public string $id,
        public string $filename,
        public string $url,
        public string $origin,
        public bool $retrievable,
        public ?string $mimeType = null,
        public ?int $size = null,
    ) {
    }
}
