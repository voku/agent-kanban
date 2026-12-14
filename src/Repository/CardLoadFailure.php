<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

/**
 * One card file that failed to parse, captured for `agent-kanban verify`
 * instead of aborting the whole board load. See
 * {@see MarkdownCardRepository::loadAllLenient()}.
 *
 * `cardId` is the id the failure is about: the one the parser or the duplicate
 * check names, else the one the file name has when it has the card-file shape
 * (`ABC-12.md`, reported upper-case as for a card). It is null for a file whose
 * name is not a card file name, such as `README.md`.
 */
final readonly class CardLoadFailure
{
    public function __construct(
        public string $file,
        public string $message,
        public ?string $cardId = null,
        public ?string $field = null,
    ) {
    }
}
