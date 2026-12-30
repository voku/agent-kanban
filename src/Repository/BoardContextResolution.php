<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

use InvalidArgumentException;

/**
 * Owner-resolved board context plus the configuration evidence that produced it.
 */
final readonly class BoardContextResolution
{
    /** @param list<BoardListEntry> $boards every configured board, read together with the context, in the order of the configuration */
    public function __construct(
        public BoardContext $context,
        public BoardConfigurationMode $configurationMode,
        public ?string $configurationSourcePath,
        public array $boards = [],
    ) {
        if ($configurationMode === BoardConfigurationMode::INFERRED && $configurationSourcePath !== null) {
            throw new InvalidArgumentException('Inferred board configuration must not name a source path.');
        }

        if ($configurationMode !== BoardConfigurationMode::INFERRED && ($configurationSourcePath === null || $configurationSourcePath === '')) {
            throw new InvalidArgumentException('File-backed board configuration must name its source path.');
        }
    }
}
