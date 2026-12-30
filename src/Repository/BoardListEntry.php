<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

/** One configured board, as `--board` names it. */
final readonly class BoardListEntry
{
    public function __construct(
        public string $id,
        public ?string $title,
        public string $projectPrefix,
        public bool $isDefault,
        public bool $isSelected,
    ) {
    }
}
