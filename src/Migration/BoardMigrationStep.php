<?php

declare(strict_types=1);

namespace voku\AgentKanban\Migration;

/** One file the migration changes. Paths are relative to the board root when the file is below it. */
final readonly class BoardMigrationStep
{
    public const string REWRITE_CONFIG = 'rewrite-config';
    public const string REWRITE_METADATA = 'rewrite-metadata';
    public const string MOVE_CARD = 'move-card';
    public const string MOVE_DIRECTORY = 'move-directory';
    public const string REWRITE_CARD = 'rewrite-card';

    /**
     * @param self::* $kind
     * @param string $source the absolute path of the file as it is now
     * @param string|null $target the absolute path it moves to, or null when it stays
     * @param string|null $content its new content, or null when that stays
     * @param string|null $original the content the new one was made from
     */
    public function __construct(
        public string $kind,
        public string $path,
        public string $reason,
        public string $source,
        public ?string $target = null,
        public ?string $content = null,
        public ?string $to = null,
        public ?string $original = null,
    ) {
    }

    /** @return array{kind: string, path: string, to: string|null, reason: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'path' => $this->path, 'to' => $this->to, 'reason' => $this->reason];
    }
}
