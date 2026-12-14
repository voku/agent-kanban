<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

/**
 * One card file that failed to parse, captured for `agent-kanban verify`
 * instead of aborting the whole board load. See
 * {@see MarkdownCardRepository::loadAllLenient()}.
 *
 * `cardId` is the id the duplicate check names, or, for a file that does not
 * parse, the id its file name has when that is a valid card id (`ABC-12.md`,
 * reported upper-case as for a card). That is the file name's id, not the
 * `Ticket` the content declares, and it does not say that a card with this id
 * can be loaded. It is null for any other file name, such as `README.md` or
 * `ABC-007.md`.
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
