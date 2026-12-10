<?php

declare(strict_types=1);

namespace voku\AgentKanban\Domain;

use DateTimeImmutable;

/**
 * Who brought a card back out of the archive, when the restore named someone.
 *
 * `card restore --by=<name>` records `- **Restored by:** <name>` and `- **Restored at:** <UTC ISO-8601>` on the live
 * card, together. A restore without a name removes both, so they never describe an earlier restore; a lane move keeps
 * them, because the card is still the one that was brought back; a new archive removes them. The time lets a consumer
 * order the restore against its own records, such as a close that happened after it. The board records what it was given; whether the name stands for a human
 * decision is the consuming workflow's judgement.
 */
final class CardRestore
{
    /** The card metadata label that stores who restored the card from the archive. */
    public const string RESTORED_BY_LABEL = 'Restored by';

    /** The card metadata label that stores when that named restore happened, in UTC (`DATE_ATOM`). */
    public const string RESTORED_AT_LABEL = 'Restored at';

    private function __construct()
    {
    }

    /** The recorded restorer of the card, or null when the card was not restored by a named restore. */
    public static function restoredBy(Card $card): ?string
    {
        return self::field($card, self::RESTORED_BY_LABEL);
    }

    /**
     * When the card's named restore happened, or null when the card was not restored by a named restore or the recorded
     * time is missing or not an ISO-8601 (`DATE_ATOM`) time.
     */
    public static function restoredAt(Card $card): ?DateTimeImmutable
    {
        $value = self::field($card, self::RESTORED_AT_LABEL);
        if ($value === null || self::restoredBy($card) === null) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);

        return $time === false || DateTimeImmutable::getLastErrors() !== false ? null : $time;
    }

    private static function field(Card $card, string $label): ?string
    {
        $value = trim($card->extensionFields[$label] ?? '');

        return $value === '' ? null : $value;
    }
}
