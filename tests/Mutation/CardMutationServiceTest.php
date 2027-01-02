<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Mutation;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\Domain\CardRestore;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Domain\CardStatus;
use voku\AgentKanban\Domain\Claim;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Exception\AgentKanbanException;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\ValidationException;
use voku\AgentKanban\Mutation\CardMutationService;
use voku\AgentKanban\Repository\MarkdownCardRepository;

final class CardMutationServiceTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    #[After]
    public function cleanupTempDirs(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testCreateWritesFileInPreferredDirectory(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);

        $result = $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString('Backlog'), 'Title', 'Summary');

        self::assertFalse($result->dryRun);
        self::assertNull($result->previousRevision);
        self::assertFileExists($root . '/todo/cards/ABC-1.md');
        self::assertStringContainsString('Summary', $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testCreateConflictsIfCardAlreadyExists(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');

        $this->expectException(ConflictException::class);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T2');
    }

    public function testCreateRejectsLaneInvalidCardBeforeWriting(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);

        try {
            $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T');
            self::fail('Expected ValidationException.');
        } catch (ValidationException $exception) {
            self::assertSame('ABC-1', $exception->cardId);
            self::assertSame('taskBrief', $exception->field);
        }

        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
    }

    public function testMoveRejectsLaneInvalidCardBeforeWriting(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $before = $this->readFile($root . '/todo/cards/ABC-1.md');

        try {
            $service->move(CardId::fromString('ABC-1'), Lane::fromString('READY'));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $exception) {
            self::assertSame('ABC-1', $exception->cardId);
            self::assertSame('taskBrief', $exception->field);
        }

        self::assertSame($before, $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testDryRunNeverWrites(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T', 'Original');

        $result = $service->update(CardId::fromString('ABC-1'), summary: 'Changed', dryRun: true);

        self::assertTrue($result->dryRun);
        self::assertStringContainsString('Original', $this->readFile($root . '/todo/cards/ABC-1.md'));
        self::assertStringNotContainsString('Changed', $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testUpdateOnlyTouchesProvidedFields(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'Title', 'Summary');

        $result = $service->update(CardId::fromString('ABC-1'), priority: 5);

        self::assertSame(['priority'], $result->changedFields);
        self::assertSame('Title', $result->card->title);
        self::assertSame('Summary', $result->card->summary);
        self::assertSame(5, $result->card->priority);
    }

    public function testUpdateEmptiesTheNamedFields(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'Title', 'Summary', taskBrief: 'Brief');
        $service->update($id, domain: 'shop', assignee: 'ann', nextAction: 'Go', validation: 'true', priority: 5, wave: 'w1', handoffNotes: 'Notes');

        $all = ['domain', 'assignee', 'summary', 'nextAction', 'validation', 'priority', 'wave', 'taskBrief', 'handoffNotes'];
        $result = $service->update($id, title: 'New title', clear: $all);

        self::assertEqualsCanonicalizing(['title', ...$all], $result->changedFields);
        $card = $service->update($id)->card;
        self::assertSame('New title', $card->title);
        self::assertSame([null, null, null], [$card->domain, $card->assignee, $card->priority]);
        self::assertSame(['', '', '', '', '', ''], [$card->summary, $card->nextAction, $card->validation, $card->wave, $card->taskBrief, $card->handoffNotes]);
        self::assertSame([], $service->update($id, clear: $all)->changedFields);
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function refusedClears(): iterable
    {
        yield 'a title' => [[], ['title']];
        yield 'an unknown field' => [[], ['nope']];
        yield 'a field that is also set' => [['summary' => 'x'], ['summary']];
        yield 'the brief a READY card needs' => [[], ['taskBrief']];
    }

    /**
     * @param array<string, string> $set
     * @param list<string> $clear
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedClears')]
    public function testARefusedClearWritesNothing(array $set, array $clear): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('READY'), CardStatus::fromString(''), 'Title', 'Summary', taskBrief: 'Brief');
        $before = $this->readFile($root . '/todo/cards/ABC-1.md');

        try {
            $service->update($id, summary: $set['summary'] ?? null, clear: $clear);
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
            self::assertSame($before, $this->readFile($root . '/todo/cards/ABC-1.md'));
        }
    }

    public function testATextWithASectionHeadingIsRefusedInsteadOfCutOff(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $id = CardId::fromString('ABC-1');
        $lane = Lane::fromString('BACKLOG');
        $status = CardStatus::fromString('');
        $text = "Intro\n\n### Fine\n\n - ## not at the start\n##no space\n✅## in the line";
        $service->create($id, $lane, $status, 'Title', taskBrief: $text);
        self::assertSame($text, $service->update($id, handoffNotes: $text)->card->taskBrief);
        $before = $this->readFile($root . '/todo/cards/ABC-1.md');

        foreach ([
            static fn () => $service->update($id, taskBrief: "Intro\r\n## Details\r\nLost"),
            static fn () => $service->update($id, handoffNotes: '## Details'),
            static fn () => $service->move($id, Lane::fromString('READY'), taskBrief: "Intro\n## Details"),
            static fn () => $service->create(CardId::fromString('ABC-2'), $lane, $status, 'Title', taskBrief: "Intro\n## Details"),
        ] as $write) {
            try {
                $write();
                self::fail('Expected ValidationException.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('"## Details" would start a new section', $exception->getMessage());
            }
        }
        self::assertSame($before, $this->readFile($root . '/todo/cards/ABC-1.md'));
        self::assertFileDoesNotExist($root . '/todo/cards/ABC-2.md');
    }

    public function testExpectedRevisionConflict(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $before = file_get_contents($root . '/todo/cards/ABC-1.md');

        try {
            $service->update(CardId::fromString('ABC-1'), summary: 'x', expectedRevision: CardRevision::fromContent('stale'));
            self::fail('Expected ConflictException.');
        } catch (ConflictException $exception) {
            self::assertSame('ABC-1', $exception->cardId);
            self::assertNotNull($exception->expectedRevision);
            self::assertNotNull($exception->actualRevision);
        }

        self::assertSame($before, file_get_contents($root . '/todo/cards/ABC-1.md'));
    }

    public function testOriginalFileIsPreservedWhenValidationFails(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T', 'Original');
        $before = file_get_contents($root . '/todo/cards/ABC-1.md');

        try {
            $service->move(CardId::fromString('ABC-1'), Lane::fromString('VERIFY'));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
            // expected
        }

        self::assertSame($before, file_get_contents($root . '/todo/cards/ABC-1.md'));
    }

    public function testMoveProducesTransitionResult(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(
            CardId::fromString('ABC-1'),
            Lane::fromString('BACKLOG'),
            CardStatus::fromString(''),
            'T',
            taskBrief: 'Brief',
        );

        $result = $service->move(CardId::fromString('ABC-1'), Lane::fromString('READY'), actor: 'codex');

        self::assertNotNull($result->transition);
        self::assertSame('BACKLOG', $result->transition->previousLane->toString());
        self::assertSame('READY', $result->transition->newLane->toString());
        self::assertSame('codex', $result->transition->actor);
    }

    public function testClaimThenConflictingClaimByAnotherActor(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');
        $service->claim(CardId::fromString('ABC-1'), 'codex');

        $this->expectException(ConflictException::class);
        $service->claim(CardId::fromString('ABC-1'), 'other-agent');
    }

    public function testClaimBySameActorIsIdempotent(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');
        $service->claim(CardId::fromString('ABC-1'), 'codex');

        $result = $service->claim(CardId::fromString('ABC-1'), 'codex');
        self::assertSame('codex', $result->card->claim?->actor);
    }

    public function testExpiredClaimMayBeReplaced(): void
    {
        $root = $this->tempBoard();
        $config = BoardConfig::default('ABC');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');

        $card = $repository->load($id);
        $expiredClaim = new Claim(
            'codex',
            new \DateTimeImmutable('-2 hours'),
            new \DateTimeImmutable('-1 hour'),
            $card->revision,
        );
        $claimedCard = $card->withClaim($expiredClaim);
        $path = $repository->findExistingPath($id);
        self::assertNotNull($path);
        $repository->atomicWrite($path, $repository->serialize($claimedCard), $card->revision);

        $result = $service->claim($id, 'other-agent');
        self::assertSame('other-agent', $result->card->claim?->actor);
    }

    public function testReleaseByWrongActorConflicts(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');
        $service->claim(CardId::fromString('ABC-1'), 'codex');

        $this->expectException(ConflictException::class);
        $service->release(CardId::fromString('ABC-1'), 'someone-else');
    }

    public function testReleaseUnclaimedCardIsValidationError(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');

        $this->expectException(ValidationException::class);
        $service->release(CardId::fromString('ABC-1'), 'codex');
    }

    public function testMoveToDoingOnClaim(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');

        $result = $service->claim(CardId::fromString('ABC-1'), 'codex', moveToDoing: true);

        self::assertSame('DOING', $result->card->lane->toString());
        self::assertSame(['claim', 'lane', CardMove::MOVED_BY_LABEL, CardMove::MOVED_FROM_LABEL], $result->changedFields);
        self::assertSame('READY', CardMove::movedFrom($result->card)?->toString());
        self::assertSame('codex', CardMove::movedBy($result->card), 'a claim that moves the card is a move by the claimant');
    }

    public function testAMoveRecordsItsActorAndAMoveWithoutOneRemovesIt(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');

        $moved = $service->move($id, Lane::fromString('DOING'), actor: '  Lars  ');

        self::assertSame('Lars', CardMove::movedBy($moved->card));
        self::assertSame('READY', CardMove::movedFrom($moved->card)?->toString());
        self::assertSame(['lane', CardMove::MOVED_BY_LABEL, CardMove::MOVED_FROM_LABEL], $moved->changedFields);
        self::assertStringContainsString('- **Moved by:** Lars', $this->readFile($root . '/todo/cards/ABC-1.md'));
        self::assertStringContainsString('- **Moved from:** READY', $this->readFile($root . '/todo/cards/ABC-1.md'));

        $unnamed = $service->move($id, Lane::fromString('VERIFY'));

        self::assertNull(CardMove::movedBy($unnamed->card), 'an unnamed move never keeps the mover of an earlier move');
        self::assertNull(CardMove::movedFrom($unnamed->card));
        self::assertStringNotContainsString('Moved', $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testAMoveToTheCardsOwnLaneKeepsTheLastMover(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');
        $service->move($id, Lane::fromString('DOING'), actor: 'Lars');

        foreach (['Kim', null] as $actor) {
            $stay = $service->move($id, Lane::fromString('DOING'), actor: $actor);

            self::assertSame('Lars', CardMove::movedBy($stay->card), 'the card did not move');
            self::assertSame('READY', CardMove::movedFrom($stay->card)?->toString());
            self::assertSame(['lane'], $stay->changedFields);
        }
    }

    public function testAMultiLineMoverIsRefusedBeforeTheCardChanges(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');
        $before = $this->readFile($root . '/todo/cards/ABC-1.md');

        foreach (['   ', "Lars\n- **Lane:** DONE"] as $actor) {
            try {
                $service->move($id, Lane::fromString('DOING'), actor: $actor);
                self::fail('Expected ValidationException.');
            } catch (ValidationException) {
            }
        }

        self::assertSame($before, $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testClaimWithoutMoveToDoingOnlyReportsClaimAsChanged(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('READY'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');

        $result = $service->claim(CardId::fromString('ABC-1'), 'codex');

        self::assertSame(['claim'], $result->changedFields);
    }

    public function testArchiveRequiresConfiguredDirectory(): void
    {
        $root = $this->tempBoard();
        $service = $this->service($root);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');

        $this->expectException(ConfigurationException::class);
        $service->archive(CardId::fromString('ABC-1'));
    }

    public function testArchiveAndRestoreRoundTrip(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);

        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive(CardId::fromString('ABC-1'));

        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
        self::assertFileExists($root . '/todo/archive/ABC-1.md');

        $service->restore(CardId::fromString('ABC-1'));

        self::assertFileExists($root . '/todo/cards/ABC-1.md');
        self::assertFileDoesNotExist($root . '/todo/archive/ABC-1.md');
    }

    /** Git keeps no empty directory, and a clone without the card directory fails the verification. */
    public function testArchivingTheLastCardKeepsTheCardDirectoryInGit(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $service = new CardMutationService($root, $config, new MarkdownCardRepository($root, $config));
        foreach (['ABC-1', 'ABC-2'] as $id) {
            $service->create(CardId::fromString($id), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        }

        $service->archive(CardId::fromString('ABC-1'));
        self::assertFileDoesNotExist($root . '/todo/cards/.gitkeep');

        // Another card leaves at the same moment: its lock is still there.
        touch($root . '/todo/cards/.ABC-1.md.lock');
        $service->archive(CardId::fromString('ABC-2'));
        self::assertFileExists($root . '/todo/cards/.gitkeep');

        $service->restore(CardId::fromString('ABC-1'));
        self::assertFileDoesNotExist($root . '/todo/archive/.gitkeep');
        $service->restore(CardId::fromString('ABC-2'));
        self::assertSame(['.', '..', '.gitkeep'], scandir($root . '/todo/archive'));
    }

    public function testArchiveWithDispositionRecordsItAndRestoreRemovesIt(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');

        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $result = $service->archive($id, disposition: ArchiveDisposition::COMPLETED);

        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
        self::assertStringContainsString('- **Archive disposition:** completed', $this->readFile($root . '/todo/archive/ABC-1.md'));
        self::assertSame(ArchiveDisposition::COMPLETED, $repository->archivedDisposition($id));
        self::assertSame(CardRevision::fromContent($this->readFile($root . '/todo/archive/ABC-1.md'))->toString(), $result->newRevision->toString());

        $service->restore($id);

        self::assertNull($repository->archivedDisposition($id));
        self::assertStringNotContainsString('Archive disposition', $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testArchiveRecordsWhoArchivedAndRestoreRemovesIt(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');

        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        self::assertNull($repository->archivedBy($id));
        $result = $service->archive($id, disposition: ArchiveDisposition::DROPPED, archivedBy: '  Lars  ');

        $archived = $this->readFile($root . '/todo/archive/ABC-1.md');
        self::assertStringContainsString('- **Archived by:** Lars', $archived);
        self::assertSame('Lars', $repository->archivedBy($id));
        self::assertSame(ArchiveDisposition::DROPPED, $repository->archivedDisposition($id));
        self::assertSame(['*', ArchiveDisposition::FIELD_LABEL, ArchiveDisposition::ARCHIVED_BY_LABEL], $result->changedFields);
        self::assertSame(CardRevision::fromContent($archived)->toString(), $result->newRevision->toString());

        $service->restore($id);

        self::assertNull($repository->archivedBy($id));
        self::assertStringNotContainsString('Archived by', $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    /**
     * The archive fields are written before the card moves. Before, the card moved first and the fields were written
     * into the archive after it: a failed write there (here: the archive's lock path is taken) left an archived card
     * without its disposition or archiver, which a retry could no longer find.
     */
    public function testTheArchiveFieldsAreWrittenBeforeTheCardMoves(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        mkdir($root . '/todo/archive/.ABC-1.md.lock', 0o775, true);

        $service->archive($id, disposition: ArchiveDisposition::COMPLETED, archivedBy: 'Lars');

        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
        self::assertSame('Lars', $repository->archivedBy($id));
        self::assertSame(ArchiveDisposition::COMPLETED, $repository->archivedDisposition($id));
    }

    /** A move that fails after the fields were written leaves a live card; the retry archives it with its fields. */
    public function testAFailedArchiveLeavesALiveCardThatARetryArchives(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        // The archive directory cannot be used: a file stands in its place.
        if (is_dir($root . '/todo/archive')) {
            rmdir($root . '/todo/archive');
        }
        file_put_contents($root . '/todo/archive', '');

        try {
            $service->archive($id, disposition: ArchiveDisposition::DROPPED, archivedBy: 'Lars');
            self::fail('The archive must fail while its directory is unusable.');
        } catch (AgentKanbanException) {
        }
        self::assertFileExists($root . '/todo/cards/ABC-1.md', 'the card stays on the board');

        unlink($root . '/todo/archive');
        mkdir($root . '/todo/archive', 0o775, true);
        $service->archive($id, disposition: ArchiveDisposition::DROPPED, archivedBy: 'Lars');

        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
        self::assertSame('Lars', $repository->archivedBy($id));
        self::assertSame(ArchiveDisposition::DROPPED, $repository->archivedDisposition($id));
    }

    public function testAnExistingArchivedCardRefusesTheArchiveBeforeAnyWrite(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $live = $this->readFile($root . '/todo/cards/ABC-1.md');
        if (!is_dir($root . '/todo/archive')) {
            mkdir($root . '/todo/archive', 0o775, true);
        }
        file_put_contents($root . '/todo/archive/ABC-1.md', "# ABC-1: Older\n\n- **Lane:** BACKLOG\n- **Status:**\n");

        try {
            $service->archive($id, disposition: ArchiveDisposition::COMPLETED, archivedBy: 'Lars');
            self::fail('An archived card already there must refuse the archive.');
        } catch (ConflictException) {
        }

        self::assertSame($live, $this->readFile($root . '/todo/cards/ABC-1.md'), 'the live card is untouched');
    }

    public function testANamedRestoreRecordsWhoRestoredTheCard(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id, disposition: ArchiveDisposition::COMPLETED, archivedBy: 'Lars');

        $before = new \DateTimeImmutable('-1 second');
        $result = $service->restore($id, restoredBy: '  Ada  ');
        $after = new \DateTimeImmutable('+1 second');

        $live = $this->readFile($root . '/todo/cards/ABC-1.md');
        self::assertStringContainsString('- **Restored by:** Ada', $live);
        self::assertStringNotContainsString('Archived by', $live);
        self::assertStringNotContainsString('Archive disposition', $live);
        self::assertSame('Ada', CardRestore::restoredBy($repository->load($id)));
        $restoredAt = CardRestore::restoredAt($repository->load($id));
        self::assertNotNull($restoredAt);
        self::assertSame('+00:00', $restoredAt->format('P'));
        self::assertGreaterThanOrEqual($before, $restoredAt);
        self::assertLessThanOrEqual($after, $restoredAt);
        self::assertSame(['*', CardRestore::RESTORED_BY_LABEL, CardRestore::RESTORED_AT_LABEL], $result->changedFields);
        self::assertSame(CardRevision::fromContent($live)->toString(), $result->newRevision->toString());
    }

    public function testTheRestoreNameSurvivesAMoveAndANewArchiveOrUnnamedRestoreRemovesIt(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T', taskBrief: 'Brief');
        $service->archive($id);
        $service->restore($id, restoredBy: 'Lars');

        $restoredAt = CardRestore::restoredAt($repository->load($id));
        self::assertNotNull($restoredAt);

        $service->move($id, Lane::fromString('READY'), actor: 'Ada');
        self::assertSame('Lars', CardRestore::restoredBy($repository->load($id)));
        self::assertEquals($restoredAt, CardRestore::restoredAt($repository->load($id)));

        $service->archive($id, disposition: ArchiveDisposition::DROPPED, archivedBy: 'Ada');
        self::assertStringNotContainsString('Restored by', $this->readFile($root . '/todo/archive/ABC-1.md'));
        self::assertStringNotContainsString('Restored at', $this->readFile($root . '/todo/archive/ABC-1.md'));

        // A restore name left on an archived card (written by hand) does not survive an unnamed restore.
        $archived = $this->readFile($root . '/todo/archive/ABC-1.md');
        file_put_contents($root . '/todo/archive/ABC-1.md', str_replace("- **Format version:** 1\n", "- **Format version:** 1\n- **Restored by:** Someone earlier\n- **Restored at:** 2026-01-01T00:00:00+00:00\n", $archived));
        self::assertSame('Someone earlier', CardRestore::restoredBy($repository->findArchived($id) ?? throw new \LogicException('archived card')));
        $service->restore($id);
        self::assertNull(CardRestore::restoredBy($repository->load($id)));
        self::assertNull(CardRestore::restoredAt($repository->load($id)));
        self::assertStringNotContainsString('Restored by', $this->readFile($root . '/todo/cards/ABC-1.md'));
        self::assertStringNotContainsString('Restored at', $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testTheRestoreTimeIsReadOnlyWithANameAndAValidTime(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC');
        $repository = new MarkdownCardRepository($root, $config);
        $card = static fn (string $fields): string => "# ABC-1: T\n\n- **Ticket:** ABC-1\n- **Lane:** BACKLOG\n- **Status:**\n" . $fields;
        $id = CardId::fromString('ABC-1');

        file_put_contents($root . '/todo/cards/ABC-1.md', $card("- **Restored by:** Lars\n- **Restored at:** 2026-12-10T18:00:00+00:00\n"));
        self::assertEquals(new \DateTimeImmutable('2026-12-10T18:00:00+00:00'), CardRestore::restoredAt($repository->load($id)));

        file_put_contents($root . '/todo/cards/ABC-1.md', $card("- **Restored by:** Lars\n- **Restored at:** yesterday\n"));
        self::assertNull(CardRestore::restoredAt($repository->load($id)));

        file_put_contents($root . '/todo/cards/ABC-1.md', $card("- **Restored at:** 2026-12-10T18:00:00+00:00\n"));
        self::assertNull(CardRestore::restoredAt($repository->load($id)));
    }

    public function testAnInvalidRestoreNameRestoresNothing(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id);

        foreach (['', "Lars\n- **Lane:** DOING", str_repeat('x', 201)] as $name) {
            try {
                $service->restore($id, restoredBy: $name);
                self::fail('Expected ValidationException.');
            } catch (ValidationException) {
            }
        }

        self::assertFileExists($root . '/todo/archive/ABC-1.md');
        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
    }

    public function testADryRunNamedRestoreWritesNothing(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id);
        $archived = $this->readFile($root . '/todo/archive/ABC-1.md');

        $result = $service->restore($id, dryRun: true, restoredBy: 'Lars');

        self::assertSame('Lars', CardRestore::restoredBy($result->card));
        self::assertSame($archived, $this->readFile($root . '/todo/archive/ABC-1.md'));
        self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
    }

    /** A failure after the card moved leaves a live card that already names who restored it. */
    public function testARestoreThatFailsAfterTheMoveLeavesALiveCardNamingTheRestorer(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id, disposition: ArchiveDisposition::COMPLETED, archivedBy: 'Lars');
        // The live card cannot be rewritten once it has moved: its lock path is taken.
        mkdir($root . '/todo/cards/.ABC-1.md.lock', 0o775, true);

        // The failed fopen() of the lock path warns before the repository throws; the warning is the expected failure.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $service->restore($id, restoredBy: 'Ada');
            self::fail('Expected the rewrite of the live card to fail.');
        } catch (AgentKanbanException) {
        } finally {
            restore_error_handler();
        }

        self::assertFileDoesNotExist($root . '/todo/archive/ABC-1.md');
        self::assertSame('Ada', CardRestore::restoredBy($repository->load($id)));
        self::assertNotNull(CardRestore::restoredAt($repository->load($id)));
    }

    /** A move that fails leaves the archived card with its archive fields; a retry restores it. */
    public function testARestoreWhoseMoveFailsKeepsTheArchivedCardAndARetryRestoresIt(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id, disposition: ArchiveDisposition::COMPLETED, archivedBy: 'Lars');
        // The card directory cannot be used: a file stands in its place.
        unlink($root . '/todo/cards/.gitkeep');
        rmdir($root . '/todo/cards');
        file_put_contents($root . '/todo/cards', '');

        try {
            $service->restore($id, restoredBy: 'Ada');
            self::fail('Expected the move to fail.');
        } catch (AgentKanbanException) {
        }

        self::assertSame(ArchiveDisposition::COMPLETED, $repository->archivedDisposition($id));
        self::assertSame('Lars', $repository->archivedBy($id));

        unlink($root . '/todo/cards');
        mkdir($root . '/todo/cards', 0o775);
        $service->restore($id, restoredBy: 'Ada');

        $live = $this->readFile($root . '/todo/cards/ABC-1.md');
        self::assertSame('Ada', CardRestore::restoredBy($repository->load($id)));
        self::assertStringNotContainsString('Archive disposition', $live);
        self::assertStringNotContainsString('Archived by', $live);
    }

    public function testARefusedRestoreKeepsTheArchiveFields(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id, disposition: ArchiveDisposition::COMPLETED, archivedBy: 'Lars');
        $archived = $this->readFile($root . '/todo/archive/ABC-1.md');
        // Someone recreates the active card while the archived one still exists.
        file_put_contents($root . '/todo/cards/ABC-1.md', "# ABC-1: Recreated\n\n- **Lane:** BACKLOG\n- **Status:**\n");

        try {
            $service->restore($id, restoredBy: 'Ada');
            self::fail('Expected ConflictException.');
        } catch (ConflictException) {
        }

        self::assertSame($archived, $this->readFile($root . '/todo/archive/ABC-1.md'));
        self::assertSame('Lars', $repository->archivedBy($id));
        self::assertSame(ArchiveDisposition::COMPLETED, $repository->archivedDisposition($id));
    }

    public function testARefusedArchiveLeavesTheActiveCardUnchanged(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $active = $this->readFile($root . '/todo/cards/ABC-1.md');
        mkdir($root . '/todo/archive', 0o775, true);
        file_put_contents($root . '/todo/archive/ABC-1.md', "# ABC-1: Older archive\n\n- **Lane:** DONE\n- **Status:**\n");

        try {
            $service->archive($id, disposition: ArchiveDisposition::DROPPED, archivedBy: 'Lars');
            self::fail('Expected ConflictException.');
        } catch (ConflictException) {
        }

        self::assertSame($active, $this->readFile($root . '/todo/cards/ABC-1.md'));
    }

    public function testAnArchiveDropsArchiveFieldsAnEarlierArchiveLeftOnTheCard(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $path = $root . '/todo/cards/ABC-1.md';
        file_put_contents($path, str_replace('- **Lane:**', "- **Archived by:** Someone else\n- **Archive disposition:** dropped\n- **Lane:**", $this->readFile($path)));
        self::assertStringContainsString('Archived by', $this->readFile($path));

        $service->archive($id, disposition: ArchiveDisposition::COMPLETED);

        self::assertNull($repository->archivedBy($id), 'the archiver of an earlier archive is not carried over');
        self::assertSame(ArchiveDisposition::COMPLETED, $repository->archivedDisposition($id));
    }

    public function testAnArchiveWithoutANameRecordsNoArchiver(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');

        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id, disposition: ArchiveDisposition::COMPLETED);

        self::assertNull($repository->archivedBy($id));
        self::assertStringNotContainsString('Archived by', $this->readFile($root . '/todo/archive/ABC-1.md'));
    }

    public function testAnEmptyOrMultiLineArchiverIsRefusedBeforeAnythingMoves(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');

        foreach (['   ', "Lars\n- **Lane:** DONE"] as $name) {
            try {
                $service->archive($id, archivedBy: $name);
                self::fail('An invalid archiver name must be refused.');
            } catch (ValidationException) {
            }
            self::assertFileExists($root . '/todo/cards/ABC-1.md');
            self::assertFileDoesNotExist($root . '/todo/archive/ABC-1.md');
        }
    }

    public function testArchiveWithoutDispositionLeavesItUnknown(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');

        self::assertNull($repository->archivedDisposition($id));
        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        self::assertNull($repository->archivedDisposition($id));
        $service->archive($id);

        self::assertNull($repository->archivedDisposition($id));
        self::assertStringNotContainsString('Archive disposition', $this->readFile($root . '/todo/archive/ABC-1.md'));
    }

    public function testAnUnknownStoredDispositionFailsClosed(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');

        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive($id, disposition: ArchiveDisposition::DROPPED);
        self::assertSame(ArchiveDisposition::DROPPED, $repository->archivedDisposition($id));
        $path = $root . '/todo/archive/ABC-1.md';
        file_put_contents($path, str_replace('**Archive disposition:** dropped', '**Archive disposition:** done', $this->readFile($path)));

        $this->expectException(ValidationException::class);
        $repository->archivedDisposition($id);
    }

    public function testDryRunArchiveWithDispositionWritesNothing(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $id = CardId::fromString('ABC-1');

        $service->create($id, Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $before = $this->readFile($root . '/todo/cards/ABC-1.md');
        $result = $service->archive($id, dryRun: true, disposition: ArchiveDisposition::COMPLETED);

        self::assertTrue($result->dryRun);
        self::assertSame($before, $this->readFile($root . '/todo/cards/ABC-1.md'));
        self::assertFileDoesNotExist($root . '/todo/archive/ABC-1.md');
    }

    public function testArchivedCardReportsTheArchiveDirectoryAsItsSourceFile(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);

        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $result = $service->archive(CardId::fromString('ABC-1'));

        self::assertSame('todo/archive/ABC-1.md', $result->card->sourceFile);
    }

    public function testRestoredCardReportsTheActiveDirectoryAsItsSourceFile(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);

        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive(CardId::fromString('ABC-1'));
        $result = $service->restore(CardId::fromString('ABC-1'));

        self::assertSame('todo/cards/ABC-1.md', $result->card->sourceFile);
    }

    public function testRestoreConflictsWhenActiveCardAlreadyExists(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);

        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive(CardId::fromString('ABC-1'));
        // The deliberately inconsistent state (same ID active and archived) is built directly: create() must never produce it.
        self::assertTrue(copy($root . '/todo/archive/ABC-1.md', $root . '/todo/cards/ABC-1.md'));

        $this->expectException(ConflictException::class);
        $service->restore(CardId::fromString('ABC-1'));
    }

    public function testCreateRejectsAnIdThatBelongsToAnArchivedCard(): void
    {
        $root = $this->tempBoard();
        $config = new BoardConfig('ABC', archiveDirectory: 'todo/archive');
        $repository = new MarkdownCardRepository($root, $config);
        $service = new CardMutationService($root, $config, $repository);
        $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'T');
        $service->archive(CardId::fromString('ABC-1'));

        foreach ([false, true] as $dryRun) {
            try {
                $service->create(CardId::fromString('ABC-1'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'Again', dryRun: $dryRun);
                self::fail('create() over an archived ID must conflict (dryRun=' . var_export($dryRun, true) . ').');
            } catch (ConflictException) {
                self::assertFileDoesNotExist($root . '/todo/cards/ABC-1.md');
            }
        }

        $service->create(CardId::fromString('ABC-2'), Lane::fromString('BACKLOG'), CardStatus::fromString(''), 'Free ID still works');
        self::assertFileExists($root . '/todo/cards/ABC-2.md');
    }

    private function service(string $root): CardMutationService
    {
        $config = BoardConfig::default('ABC');

        return new CardMutationService($root, $config, new MarkdownCardRepository($root, $config));
    }

    private function readFile(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content);

        return $content;
    }

    private function tempBoard(): string
    {
        $dir = sys_get_temp_dir() . '/agent_kanban_mutation_test_' . bin2hex(random_bytes(6));
        mkdir($dir . '/todo/cards', 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }

        rmdir($dir);
    }
}
