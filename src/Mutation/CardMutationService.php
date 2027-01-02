<?php

declare(strict_types=1);

namespace voku\AgentKanban\Mutation;

use DateTimeImmutable;
use DateTimeZone;
use voku\AgentKanban\Board;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardCollection;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\Domain\CardRestore;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Domain\CardStatus;
use voku\AgentKanban\Domain\Claim;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\NotFoundException;
use voku\AgentKanban\Exception\ValidationException;
use voku\AgentKanban\Repository\CardParser;
use voku\AgentKanban\Repository\MarkdownCardRepository;
use voku\AgentKanban\Transition\TransitionPolicy;
use voku\AgentKanban\Transition\TransitionResult;
use voku\AgentKanban\Verification\BoardVerifier;

final class CardMutationService
{
    private readonly TransitionPolicy $transitionPolicy;
    private readonly CardParser $parser;

    public function __construct(
        private readonly string $rootPath,
        private readonly BoardConfig $config,
        private readonly MarkdownCardRepository $repository,
        ?TransitionPolicy $transitionPolicy = null,
    ) {
        $this->transitionPolicy = $transitionPolicy ?? new TransitionPolicy($config);
        $this->parser = new CardParser();
    }

    public function create(
        CardId $id,
        Lane $lane,
        CardStatus $status,
        string $title,
        string $summary = '',
        bool $dryRun = false,
        string $taskBrief = '',
        string $nextAction = '',
        string $validation = '',
    ): MutationResult {
        if (!$this->config->supportsLane($lane)) {
            throw new ValidationException(sprintf('Unsupported lane "%s".', $lane), field: 'lane', cardId: $id->toString());
        }
        $this->assertStaysInItsSection($id, ['taskBrief' => $taskBrief]);
        if ($this->repository->isIdentityOccupied($id)) {
            throw new ConflictException(
                sprintf('Card ID %s is already taken by an active or archived card.', $id),
                cardId: $id->toString(),
            );
        }

        $now = new DateTimeImmutable();
        $card = new Card(
            id: $id,
            title: $title !== '' ? $title : $id->toString(),
            lane: $lane,
            status: $status,
            domain: null,
            assignee: null,
            createdAt: $now,
            createdAtRaw: $now->format(DATE_ATOM),
            updatedAt: $now,
            updatedAtRaw: $now->format(DATE_ATOM),
            summary: $summary,
            nextAction: $nextAction,
            validation: $validation,
            priority: null,
            wave: '',
            taskBrief: $taskBrief,
            handoffNotes: '',
            claim: null,
            externalIssue: null,
            formatVersion: $this->config->formatVersion,
            extensionFields: [],
            extraSectionsRaw: '',
            revision: CardRevision::fromContent(''),
            sourceFile: '',
        );

        $serialized = $this->repository->serialize($card);
        $revision = CardRevision::fromContent($serialized);
        $path = $this->repository->pathForNewCard($id);
        $card = $this->withRevisionAndSource($card, $revision, $path);
        $this->assertCardCanBePersisted($card);

        if (!$dryRun) {
            $this->repository->atomicWrite($path, $serialized, mustNotExist: true);
        }

        return new MutationResult('create', $card, null, $revision, $dryRun, [], ['*'], $now);
    }

    /**
     * Changes the fields that are given; null leaves a field as it is.
     *
     * @param list<string> $clear fields to empty, every optional one except title and status
     */
    public function update(
        CardId $id,
        ?string $title = null,
        ?CardStatus $status = null,
        ?string $domain = null,
        ?string $assignee = null,
        ?string $summary = null,
        ?string $nextAction = null,
        ?string $validation = null,
        ?int $priority = null,
        ?string $wave = null,
        ?string $taskBrief = null,
        ?string $handoffNotes = null,
        ?CardRevision $expectedRevision = null,
        bool $dryRun = false,
        array $clear = [],
    ): MutationResult {
        $given = [
            'domain' => $domain, 'assignee' => $assignee, 'summary' => $summary, 'nextAction' => $nextAction,
            'validation' => $validation, 'priority' => $priority, 'wave' => $wave, 'taskBrief' => $taskBrief,
            'handoffNotes' => $handoffNotes,
        ];
        foreach ($clear as $field) {
            if (!array_key_exists($field, $given)) {
                throw new ValidationException(sprintf('The card field "%s" cannot be cleared.', $field), field: $field, cardId: $id->toString());
            }
            if ($given[$field] !== null) {
                throw new ValidationException(sprintf('The card field "%s" is both set and cleared.', $field), field: $field, cardId: $id->toString());
            }
        }
        $cleared = static fn (string $field): bool => in_array($field, $clear, true);
        $summary = $cleared('summary') ? '' : $summary;
        $nextAction = $cleared('nextAction') ? '' : $nextAction;
        $validation = $cleared('validation') ? '' : $validation;
        $wave = $cleared('wave') ? '' : $wave;
        $taskBrief = $cleared('taskBrief') ? '' : $taskBrief;
        $handoffNotes = $cleared('handoffNotes') ? '' : $handoffNotes;

        $this->assertStaysInItsSection($id, ['taskBrief' => $taskBrief, 'handoffNotes' => $handoffNotes]);
        [$current, $currentRevision] = $this->loadCurrent($id);
        $this->assertRevision($id, $currentRevision, $expectedRevision);

        $changed = [];
        $this->recordChange($changed, 'title', $title, $current->title);
        $this->recordChange($changed, 'status', $status?->toString(), $current->status->toString());
        $this->recordChange($changed, 'domain', $domain, $current->domain);
        $this->recordChange($changed, 'assignee', $assignee, $current->assignee);
        $this->recordChange($changed, 'summary', $summary, $current->summary);
        $this->recordChange($changed, 'nextAction', $nextAction, $current->nextAction);
        $this->recordChange($changed, 'validation', $validation, $current->validation);
        $this->recordChange($changed, 'priority', $priority, $current->priority);
        $this->recordChange($changed, 'wave', $wave, $current->wave);
        $this->recordChange($changed, 'taskBrief', $taskBrief, $current->taskBrief);
        $this->recordChange($changed, 'handoffNotes', $handoffNotes, $current->handoffNotes);
        foreach (['domain' => $current->domain, 'assignee' => $current->assignee, 'priority' => $current->priority] as $field => $value) {
            if ($cleared($field) && $value !== null) {
                $changed[] = $field;
            }
        }

        $now = new DateTimeImmutable();
        $updated = $current->with(
            title: $title,
            status: $status,
            domain: $domain,
            assignee: $assignee,
            updatedAt: $now,
            summary: $summary,
            nextAction: $nextAction,
            validation: $validation,
            priority: $priority,
            wave: $wave,
            taskBrief: $taskBrief,
            handoffNotes: $handoffNotes,
            clearDomain: $cleared('domain'),
            clearAssignee: $cleared('assignee'),
            clearPriority: $cleared('priority'),
        );

        return $this->writeUpdatedCard('update', $current, $updated, $currentRevision, $dryRun, [], $changed, $now);
    }

    /**
     * `$status`, `$summary` and `$taskBrief` change in the same write, for a board that allows the new status only in
     * the new lane, or that requires the brief there.
     */
    public function move(
        CardId $id,
        Lane $to,
        ?string $actor = null,
        ?CardRevision $expectedRevision = null,
        bool $dryRun = false,
        ?CardStatus $status = null,
        ?string $summary = null,
        ?string $taskBrief = null,
    ): MutationResult {
        $this->assertStaysInItsSection($id, ['taskBrief' => $taskBrief]);
        $actor = $this->attributionName($actor, 'actor');
        [$current, $currentRevision] = $this->loadCurrent($id);
        $this->assertRevision($id, $currentRevision, $expectedRevision);
        $this->transitionPolicy->validate($current->lane, $to);

        $now = new DateTimeImmutable();
        // A request for the lane the card is already in moves nothing, so the last mover stays recorded.
        $fields = $to->equals($current->lane) ? $current->extensionFields : $this->withMover($current, $actor);
        $result = $this->writeUpdatedCard(
            'move',
            $current,
            $current->with(lane: $to, status: $status, updatedAt: $now, summary: $summary, taskBrief: $taskBrief, extensionFields: $fields),
            $currentRevision,
            $dryRun,
            [],
            [
                'lane',
                ...array_keys(array_filter(['status' => $status, 'summary' => $summary, 'taskBrief' => $taskBrief], static fn (mixed $value): bool => $value !== null)),
                ...($fields === $current->extensionFields ? [] : [CardMove::MOVED_BY_LABEL, CardMove::MOVED_FROM_LABEL]),
            ],
            $now,
        );

        $transition = new TransitionResult(
            $current->lane,
            $to,
            $currentRevision,
            $result->newRevision,
            $actor,
            $now,
            $result->warnings,
            ['lane'],
        );

        return new MutationResult(
            $result->operation,
            $result->card,
            $result->previousRevision,
            $result->newRevision,
            $result->dryRun,
            $result->warnings,
            $result->changedFields,
            $result->timestamp,
            $transition,
        );
    }

    public function claim(
        CardId $id,
        string $actor,
        ?DateTimeImmutable $expiresAt = null,
        bool $moveToDoing = false,
        ?CardRevision $expectedRevision = null,
        bool $dryRun = false,
    ): MutationResult {
        [$current, $currentRevision] = $this->loadCurrent($id);
        $this->assertRevision($id, $currentRevision, $expectedRevision);

        $now = new DateTimeImmutable();
        if ($current->claim !== null && !$current->claim->isExpired($now) && $current->claim->actor !== $actor) {
            throw new ConflictException(
                sprintf('Card %s is already claimed by "%s".', $id, $current->claim->actor),
                cardId: $id->toString(),
            );
        }

        $lane = $current->lane;
        $warnings = [];
        $changedFields = ['claim'];
        if ($moveToDoing) {
            $doing = Lane::fromString('DOING');
            if ($this->transitionPolicy->canTransition($current->lane, $doing)) {
                $lane = $doing;
                $changedFields[] = 'lane';
            } else {
                $warnings[] = sprintf(
                    'Card %s could not move to DOING on claim: no configured transition from %s.',
                    $id,
                    $current->lane,
                );
            }
        }

        $claim = new Claim($actor, $now, $expiresAt, $currentRevision);
        $fields = $current->extensionFields;
        if (!$lane->equals($current->lane)) {
            // A claim that moves the card is a move by the claiming actor.
            $fields = $this->withMover($current, $this->attributionName($actor, 'actor'));
            $changedFields[] = CardMove::MOVED_BY_LABEL;
            $changedFields[] = CardMove::MOVED_FROM_LABEL;
        }
        $updated = $current->with(lane: $lane, claim: $claim, updatedAt: $now, extensionFields: $fields);

        return $this->writeUpdatedCard(
            'claim',
            $current,
            $updated,
            $currentRevision,
            $dryRun,
            $warnings,
            $changedFields,
            $now,
        );
    }

    public function release(
        CardId $id,
        string $actor,
        ?CardRevision $expectedRevision = null,
        bool $dryRun = false,
    ): MutationResult {
        [$current, $currentRevision] = $this->loadCurrent($id);
        $this->assertRevision($id, $currentRevision, $expectedRevision);

        if ($current->claim === null) {
            throw new ValidationException(sprintf('Card %s is not claimed.', $id), field: 'claim', cardId: $id->toString());
        }
        if ($current->claim->actor !== $actor) {
            throw new ConflictException(
                sprintf('Card %s is claimed by "%s", not "%s".', $id, $current->claim->actor, $actor),
                cardId: $id->toString(),
            );
        }

        $now = new DateTimeImmutable();

        return $this->writeUpdatedCard(
            'release',
            $current,
            $current->with(clearClaim: true, updatedAt: $now),
            $currentRevision,
            $dryRun,
            [],
            ['claim'],
            $now,
        );
    }

    /**
     * Move a card to the archive. With a disposition, the archived file records why the card
     * left the board (`- **Archive disposition:** completed|dropped`); the card is rewritten in
     * place first and then moved, so a failed move leaves a live card, never a duplicate.
     */
    public function archive(
        CardId $id,
        ?CardRevision $expectedRevision = null,
        bool $dryRun = false,
        ?ArchiveDisposition $disposition = null,
        ?string $archivedBy = null,
    ): MutationResult {
        $archivedBy = $this->attributionName($archivedBy, 'archived by');
        if ($this->config->archiveDirectory === null) {
            throw new ConfigurationException('No archiveDirectory is configured for this board.');
        }

        [$current, $currentRevision] = $this->loadCurrent($id);
        $this->assertRevision($id, $currentRevision, $expectedRevision);
        $source = $this->repository->findExistingPath($id)
            ?? throw new NotFoundException(sprintf('Card not found: %s', $id), cardId: $id->toString());
        $destination = $this->rootPath . '/' . $this->config->archiveDirectory . '/' . $id->toString() . '.md';

        $archived = $current;
        $archivedRevision = $currentRevision;
        $serialized = null;
        $recorded = [
            ...($disposition === null ? [] : [ArchiveDisposition::FIELD_LABEL => $disposition->value]),
            ...($archivedBy === null ? [] : [ArchiveDisposition::ARCHIVED_BY_LABEL => $archivedBy]),
        ];
        // The archive fields describe this archive only: a value left on the card by an earlier one is dropped, and so
        // is the name of an earlier restore, which no longer describes an archived card.
        $fields = $current->extensionFields;
        unset(
            $fields[ArchiveDisposition::FIELD_LABEL],
            $fields[ArchiveDisposition::ARCHIVED_BY_LABEL],
            $fields[CardRestore::RESTORED_BY_LABEL],
            $fields[CardRestore::RESTORED_AT_LABEL],
        );
        $fields = [...$fields, ...$recorded];
        if ($fields !== $current->extensionFields) {
            $archived = $current->with(extensionFields: $fields);
            $serialized = $this->repository->serialize($archived);
            $archivedRevision = CardRevision::fromContent($serialized);
        }

        if (!$dryRun) {
            // An archived card already there refuses the archive before anything is written: the live card stays as it was.
            if (file_exists($destination)) {
                throw new ConflictException(
                    sprintf('Destination already exists: %s/%s.md', $this->config->archiveDirectory, $id->toString()),
                    cardId: $id->toString(),
                );
            }
            // The archive fields go into the live card first, then the card moves: a failure leaves a live card that
            // a retry archives, never an archived card without its disposition or archiver.
            if ($serialized !== null) {
                $this->repository->atomicWrite($source, $serialized, $currentRevision);
            }
            $this->repository->moveFile($source, $destination, $archivedRevision);
            $this->repository->keepDirectoryInGit(dirname($source));
        }

        $now = new DateTimeImmutable();
        $card = $this->withRevisionAndSource($archived, $archivedRevision, $destination);

        return new MutationResult(
            'archive',
            $card,
            $currentRevision,
            $archivedRevision,
            $dryRun,
            [],
            ['*', ...array_keys($recorded)],
            $now,
        );
    }

    /**
     * Move a card back out of the archive. The archive fields are removed. With a name, the live card records who
     * restored it and when (`- **Restored by:** <name>`, `- **Restored at:** <UTC time>`, see {@see CardRestore});
     * without one, neither stays on it.
     */
    public function restore(
        CardId $id,
        ?CardRevision $expectedRevision = null,
        bool $dryRun = false,
        ?string $restoredBy = null,
    ): MutationResult {
        $restoredBy = $this->attributionName($restoredBy, 'restored by');
        if ($this->config->archiveDirectory === null) {
            throw new ConfigurationException('No archiveDirectory is configured for this board.');
        }

        $archivedPath = $this->rootPath . '/' . $this->config->archiveDirectory . '/' . $id->toString() . '.md';
        if (!is_file($archivedPath)) {
            throw new NotFoundException(sprintf('Card %s is not in the archive.', $id), cardId: $id->toString());
        }

        $current = $this->parser->parse($this->repository->readRaw($archivedPath), $this->relativePath($archivedPath), $id->toString());
        $currentRevision = $current->revision;
        $this->assertRevision($id, $currentRevision, $expectedRevision);
        $newPath = $this->repository->pathForNewCard($id);

        // A restored card is live again: the reason it was archived no longer applies. A named restore records who
        // brought it back; an unnamed one leaves no name, not even an earlier restore's.
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $recorded = $restoredBy === null ? [] : [
            CardRestore::RESTORED_BY_LABEL => $restoredBy,
            CardRestore::RESTORED_AT_LABEL => $now->format(DATE_ATOM),
        ];
        $withoutRestorer = $current->extensionFields;
        unset($withoutRestorer[CardRestore::RESTORED_BY_LABEL], $withoutRestorer[CardRestore::RESTORED_AT_LABEL]);
        // Staged in the archive first: the restore name, with the archive fields still in place.
        $stagedFields = [...$withoutRestorer, ...$recorded];
        $staged = null;
        $stagedRevision = $currentRevision;
        if ($stagedFields !== $current->extensionFields) {
            $staged = $this->repository->serialize($current->with(extensionFields: $stagedFields));
            $stagedRevision = CardRevision::fromContent($staged);
        }
        $fields = $stagedFields;
        unset($fields[ArchiveDisposition::FIELD_LABEL], $fields[ArchiveDisposition::ARCHIVED_BY_LABEL]);
        $restored = $current;
        $restoredRevision = $currentRevision;
        $serialized = null;
        if ($fields !== $current->extensionFields) {
            $restored = $current->with(extensionFields: $fields);
            $serialized = $this->repository->serialize($restored);
            $restoredRevision = CardRevision::fromContent($serialized);
        }
        $card = $this->withRevisionAndSource($restored, $restoredRevision, $newPath);
        $this->assertCardCanBePersisted($card);

        if (!$dryRun) {
            // An active card already there refuses the restore before anything is written: the archived card stays as
            // it was.
            if (file_exists($newPath)) {
                throw new ConflictException(
                    sprintf('Destination already exists: %s/%s.md', $this->config->cardDirectory, $id->toString()),
                    cardId: $id->toString(),
                );
            }
            // The restore name and time go into the archived card first, then the card moves, then the archive
            // fields are removed. A failed move leaves the archived card with its archive fields, which a retry
            // restores (the staged restore fields stay on it until then; the retry replaces or removes them); a
            // failure after the move leaves a live card that already names who restored it and when.
            if ($staged !== null) {
                $this->repository->atomicWrite($archivedPath, $staged, $currentRevision);
            }
            $this->repository->moveFile($archivedPath, $newPath, $stagedRevision);
            if ($serialized !== null && $serialized !== $staged) {
                $this->repository->atomicWrite($newPath, $serialized, $stagedRevision);
            }
            $this->repository->keepDirectoryInGit(dirname($archivedPath));
        }

        return new MutationResult('restore', $card, $currentRevision, $restoredRevision, $dryRun, [], ['*', ...array_keys($recorded)], $now);
    }

    /** @return array{0: Card, 1: CardRevision} */
    private function loadCurrent(CardId $id): array
    {
        $card = $this->repository->load($id);

        return [$card, $card->revision];
    }

    private function assertRevision(CardId $id, CardRevision $actual, ?CardRevision $expected): void
    {
        if ($expected !== null && !$expected->equals($actual)) {
            throw new ConflictException(
                sprintf('Card %s has revision %s, expected %s.', $id, $actual, $expected),
                cardId: $id->toString(),
                expectedRevision: $expected->toString(),
                actualRevision: $actual->toString(),
            );
        }
    }

    /**
     * A name the board records as attribution: trimmed, one non-empty line of at most 200 characters, so it cannot
     * inject another card field. Null stays null.
     */
    private function attributionName(?string $name, string $field): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = trim($name);
        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1 || mb_strlen($name) > 200) {
            throw new ValidationException(sprintf('The %s name must be one non-empty line of at most 200 characters.', $field), field: $field);
        }

        return $name;
    }

    /**
     * The card's fields with `Moved by` and `Moved from` describing this move from the card's current lane, or
     * without both when the move named nobody, so they never describe an earlier move.
     *
     * @return array<string, string>
     */
    private function withMover(Card $card, ?string $actor): array
    {
        $fields = $card->extensionFields;
        unset($fields[CardMove::MOVED_BY_LABEL], $fields[CardMove::MOVED_FROM_LABEL]);

        return $actor === null ? $fields : [
            ...$fields,
            CardMove::MOVED_BY_LABEL => $actor,
            CardMove::MOVED_FROM_LABEL => $card->lane->toString(),
        ];
    }

    /**
     * @param list<string> $warnings
     * @param list<string> $changedFields
     */
    private function writeUpdatedCard(
        string $operation,
        Card $current,
        Card $updated,
        CardRevision $previousRevision,
        bool $dryRun,
        array $warnings,
        array $changedFields,
        DateTimeImmutable $timestamp,
    ): MutationResult {
        $path = $this->repository->findExistingPath($current->id) ?? $this->repository->pathForNewCard($current->id);
        $serialized = $this->repository->serialize($updated);
        $newRevision = CardRevision::fromContent($serialized);
        $finalCard = $this->withRevisionAndSource($updated, $newRevision, $path);
        $this->assertCardCanBePersisted($finalCard);

        if (!$dryRun) {
            $this->repository->atomicWrite($path, $serialized, $previousRevision);
        }

        return new MutationResult(
            $operation,
            $finalCard,
            $previousRevision,
            $newRevision,
            $dryRun,
            $warnings,
            $changedFields,
            $timestamp,
        );
    }

    private function assertCardCanBePersisted(Card $card): void
    {
        $report = (new BoardVerifier())->verify(new Board(
            config: $this->config,
            cards: CardCollection::fromArray([$card]),
            cardDirectory: $this->config->cardDirectory,
        ));

        foreach ($report->errors() as $violation) {
            if ($violation->cardId !== $card->id->toString()) {
                continue;
            }

            throw new ValidationException(
                $violation->message,
                cardFile: $violation->file,
                field: $violation->field,
                cardId: $violation->cardId,
            );
        }
    }

    private function withRevisionAndSource(Card $card, CardRevision $revision, string $sourceFile): Card
    {
        return new Card(
            id: $card->id,
            title: $card->title,
            lane: $card->lane,
            status: $card->status,
            domain: $card->domain,
            assignee: $card->assignee,
            createdAt: $card->createdAt,
            createdAtRaw: $card->createdAtRaw,
            updatedAt: $card->updatedAt,
            updatedAtRaw: $card->updatedAtRaw,
            summary: $card->summary,
            nextAction: $card->nextAction,
            validation: $card->validation,
            priority: $card->priority,
            wave: $card->wave,
            taskBrief: $card->taskBrief,
            handoffNotes: $card->handoffNotes,
            claim: $card->claim,
            externalIssue: $card->externalIssue,
            formatVersion: $card->formatVersion,
            extensionFields: $card->extensionFields,
            extraSectionsRaw: $card->extraSectionsRaw,
            revision: $revision,
            sourceFile: $this->relativePath($sourceFile),
        );
    }

    /**
     * A line `## …` starts the next section of the card file, so a text that holds one would come back cut off.
     *
     * @param array<string, string|null> $texts
     */
    private function assertStaysInItsSection(CardId $id, array $texts): void
    {
        foreach ($texts as $field => $text) {
            if ($text !== null && preg_match('/(?:^|[\r\n])(## [^\r\n]*)/', $text, $match) === 1) {
                throw new ValidationException(
                    sprintf('The line "%s" would start a new section of the card and cut the text off there. Use "### " for a heading inside the text.', $match[1]),
                    field: $field,
                    cardId: $id->toString(),
                );
            }
        }
    }

    /** @param list<string> $changed */
    private function recordChange(
        array &$changed,
        string $field,
        string|int|null $newValue,
        string|int|null $currentValue,
    ): void {
        if ($newValue !== null && $newValue !== $currentValue) {
            $changed[] = $field;
        }
    }

    private function relativePath(string $absolutePath): string
    {
        if (str_starts_with($absolutePath, $this->rootPath . '/')) {
            return substr($absolutePath, strlen($this->rootPath) + 1);
        }

        return $absolutePath;
    }
}
