<?php

declare(strict_types=1);

namespace voku\AgentKanban\Domain;

/**
 * Who brought a card back out of the archive, when the restore named someone.
 *
 * `card restore --by=<name>` records `- **Restored by:** <name>` on the live card. A restore without a name removes
 * it, so it never describes an earlier restore; a lane move keeps it, because the card is still the one that was
 * brought back; a new archive removes it. The board records what it was given; whether the name stands for a human
 * decision is the consuming workflow's judgement.
 */
final class CardRestore
{
    /** The card metadata label that stores who restored the card from the archive. */
    public const string RESTORED_BY_LABEL = 'Restored by';

    private function __construct()
    {
    }

    /** The recorded restorer of the card, or null when the card was not restored by a named restore. */
    public static function restoredBy(Card $card): ?string
    {
        $value = trim($card->extensionFields[self::RESTORED_BY_LABEL] ?? '');

        return $value === '' ? null : $value;
    }
}
