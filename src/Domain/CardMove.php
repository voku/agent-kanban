<?php

declare(strict_types=1);

namespace voku\AgentKanban\Domain;

/**
 * Who last moved a card between lanes, and from which lane, when the move named someone.
 *
 * `card move --actor=<name>` (and a claim that moves the card to DOING) records `- **Moved by:** <name>` and
 * `- **Moved from:** <previous lane>`; a move without an actor removes both, so they never describe an earlier move.
 * The board records what it was given; whether the name stands for a human decision is the consuming workflow's
 * judgement.
 */
final class CardMove
{
    /** The card metadata label that stores who last moved the card. */
    public const string MOVED_BY_LABEL = 'Moved by';

    /** The card metadata label that stores the lane the card left in that named move. */
    public const string MOVED_FROM_LABEL = 'Moved from';

    private function __construct()
    {
    }

    /** The recorded mover of the card's last lane move, or null when that move named nobody. */
    public static function movedBy(Card $card): ?string
    {
        return self::field($card, self::MOVED_BY_LABEL);
    }

    /** The lane the card left in its last named move, or null when that move named nobody. */
    public static function movedFrom(Card $card): ?Lane
    {
        $lane = self::field($card, self::MOVED_FROM_LABEL);

        return $lane === null || self::movedBy($card) === null ? null : Lane::fromString($lane);
    }

    private static function field(Card $card, string $label): ?string
    {
        $value = trim($card->extensionFields[$label] ?? '');

        return $value === '' ? null : $value;
    }
}
