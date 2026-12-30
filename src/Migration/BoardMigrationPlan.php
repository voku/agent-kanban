<?php

declare(strict_types=1);

namespace voku\AgentKanban\Migration;

/** What has to change before this version reads the board, and what stands in the way of doing it. */
final readonly class BoardMigrationPlan
{
    /**
     * @param list<BoardMigrationStep> $steps
     * @param list<string> $conflicts each needs a human; while there is one, nothing is changed
     */
    public function __construct(public array $steps, public array $conflicts)
    {
    }

    public function isNeeded(): bool
    {
        return $this->steps !== [] || $this->conflicts !== [];
    }

    /** @return array{needed: bool, steps: list<array{kind: string, path: string, to: string|null, reason: string}>, conflicts: list<string>} */
    public function toArray(): array
    {
        return [
            'needed' => $this->isNeeded(),
            'steps' => array_map(static fn (BoardMigrationStep $step): array => $step->toArray(), $this->steps),
            'conflicts' => $this->conflicts,
        ];
    }
}
