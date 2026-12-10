<?php

declare(strict_types=1);

namespace voku\AgentKanban\Domain;

use voku\AgentKanban\Exception\ValidationException;

/**
 * Why an archived card left the board, recorded when it is archived.
 *
 * `completed` keeps the card as finished work; `dropped` records that the work
 * was abandoned. A card archived without a disposition (every archive before
 * 0.4.10) has none: consumers must not read that as either outcome.
 */
enum ArchiveDisposition: string
{
    /** The card metadata label that stores the disposition in the archived file. */
    public const string FIELD_LABEL = 'Archive disposition';

    /**
     * The card metadata label that stores who archived the card, when the archive named someone. The board records
     * the name it was given; whether that name stands for a human decision is the consuming workflow's judgement.
     */
    public const string ARCHIVED_BY_LABEL = 'Archived by';

    case COMPLETED = 'completed';
    case DROPPED = 'dropped';

    public static function fromString(string $value): self
    {
        return self::tryFrom(trim($value)) ?? throw new ValidationException(
            sprintf(
                'Unsupported archive disposition "%s"; supported values are %s.',
                addcslashes(trim($value), "\0..\37\177"),
                implode(', ', array_map(static fn (self $case): string => $case->value, self::cases())),
            ),
            field: 'archive disposition',
        );
    }
}
