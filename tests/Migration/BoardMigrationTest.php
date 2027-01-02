<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Migration;

use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Cli\CliApplication;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\ValidationException;
use voku\AgentKanban\Migration\BoardMigration;
use voku\AgentKanban\Repository\BoardContextResolver;

final class BoardMigrationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-kanban-migration-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/todo', 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testAConfigurationWrittenByAnEarlierScaffoldIsRefusedAndMigrated(): void
    {
        $this->file('todo/kanban.config.json', '{"projectPrefix":"ABC","cardDirectory":"todo/cards","legacyCardDirectory":"todo/jira","statusToLane":{},"wipLimits":[],"ratio":1.0}');
        $this->file('todo/cards/ABC-1.md', $this->card('ABC-1'));

        try {
            (new BoardContextResolver())->resolve($this->root);
            self::fail('A board of an earlier version must not be read.');
        } catch (ConfigurationException $exception) {
            self::assertStringContainsString('"legacyCardDirectory" is no longer a setting', $exception->getMessage());
            self::assertStringContainsString('agent-kanban migrate', $exception->getMessage());
        }

        $before = $this->files();
        self::assertTrue((new BoardMigration())->plan($this->root)->isNeeded());
        self::assertSame($before, $this->files(), 'A plan writes nothing.');

        (new BoardMigration())->apply($this->root);

        $config = (string) file_get_contents($this->root . '/todo/kanban.config.json');
        self::assertStringNotContainsString('legacyCardDirectory', $config);
        self::assertStringContainsString('"statusToLane": {}', $config);
        self::assertStringContainsString('"wipLimits": []', $config);
        self::assertStringContainsString('"ratio": 1.0', $config);
        self::assertSame(1, (new BoardContextResolver())->resolve($this->root)->repository->loadAll()->count());
        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded(), 'A second run has nothing to do.');
    }

    public function testCardsMoveFromTheOldDirectoryAndOtherFilesStay(): void
    {
        $this->file('todo/board.md', "# Board\n\n- **Project prefix:** ABC\n- **Source:** `todo/jira/*.md`\n");
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));
        $this->file('todo/jira/README.md', 'notes');

        $plan = (new BoardMigration())->apply($this->root);

        self::assertSame(['rewrite-metadata', 'move-card'], array_map(static fn ($step): string => $step->kind, $plan->steps));
        self::assertSame($this->card('ABC-1'), file_get_contents($this->root . '/todo/cards/ABC-1.md'));
        self::assertFileExists($this->root . '/todo/jira/README.md');
        self::assertStringContainsString('`todo/cards/*.md`', (string) file_get_contents($this->root . '/todo/board.md'));
        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded());
    }

    public function testAnEmptyOldDirectoryIsRemoved(): void
    {
        $this->file('jira/ABC-1.md', $this->card('ABC-1'));

        (new BoardMigration())->apply($this->root);

        self::assertDirectoryDoesNotExist($this->root . '/jira');
        self::assertSame('ABC', (new BoardContextResolver())->resolve($this->root)->config->projectPrefix);
    }

    public function testTheOldDirectoryIsRemovedWithItsLastCard(): void
    {
        $this->file('todo/board.md', "- **Project prefix:** ABC\n");
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));

        (new BoardMigration())->apply($this->root);

        self::assertFileExists($this->root . '/todo/cards/ABC-1.md');
        self::assertDirectoryDoesNotExist($this->root . '/todo/jira');
    }

    public function testACardInBothDirectoriesIsAConflictAndNothingChanges(): void
    {
        $this->file('todo/board.md', "- **Project prefix:** ABC\n");
        $this->file('todo/cards/ABC-1.md', $this->card('ABC-1'));
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1', 'DOING'));
        $this->file('todo/jira/ABC-2.md', $this->card('ABC-2'));
        $before = $this->files();

        try {
            (new BoardMigration())->apply($this->root);
            self::fail('A conflict must stop the migration.');
        } catch (ConflictException $exception) {
            self::assertStringContainsString('ABC-1.md exists in todo/jira and in todo/cards', $exception->getMessage());
        }
        self::assertSame($before, $this->files());
    }

    public function testAnArchivedCardDoesNotBecomeLiveAgain(): void
    {
        $this->file('todo/kanban.config.json', '{"projectPrefix":"ABC","archiveDirectory":"todo/archive"}');
        $this->file('todo/archive/ABC-1.md', $this->card('ABC-1'));
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));

        self::assertSame(
            ['ABC-1.md exists in todo/jira and is archived in todo/archive; keep one of them.'],
            (new BoardMigration())->plan($this->root)->conflicts,
        );
    }

    public function testASymbolicLinkIsAConflict(): void
    {
        $this->file('elsewhere.md', $this->card('ABC-1'));
        mkdir($this->root . '/todo/jira');
        symlink($this->root . '/elsewhere.md', $this->root . '/todo/jira/ABC-1.md');

        self::assertStringContainsString('symbolic link', (new BoardMigration())->plan($this->root)->conflicts[0]);
    }

    public function testTheDirectoryOfAnotherBoardIsNotAnOldDirectory(): void
    {
        $this->file('todo/kanban.config.json', (string) json_encode(['boards' => [
            ['id' => 'main', 'projectPrefix' => 'ABC'],
            ['id' => 'jira', 'projectPrefix' => 'JIRA', 'cardDirectory' => 'todo/jira'],
        ]]));
        $this->file('todo/jira/JIRA-1.md', $this->card('JIRA-1'));

        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded());
        self::assertCount(2, (new BoardContextResolver())->resolveAll($this->root));
    }

    public function testTheNotationOf01IsRefusedAndRewritten(): void
    {
        $this->file('todo/kanban.config.json', '{"projectPrefix":"ABC","archiveDirectory":"todo/archive"}');
        $old = "# ABC-1: Old\n\n- **Ticket:** ABC-1\n- **Lane:** READY\n- **Next pull rank:** 3\n\n#### ABC-1: Do it\n\nSteps.\n\n## Handoff / Context\n\nLater.\n";
        $this->file('todo/cards/ABC-1.md', $old);
        $this->file('todo/archive/ABC-9.md', str_replace('ABC-1', 'ABC-9', $old));
        $repository = (new BoardContextResolver())->resolve($this->root)->repository;

        try {
            $repository->load(CardId::fromString('ABC-1'));
            self::fail('The old notation must not be read with the brief missing.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('migrate', $exception->getMessage());
        }

        (new BoardMigration())->apply($this->root);

        $card = $repository->load(CardId::fromString('ABC-1'));
        self::assertSame(3, $card->priority);
        self::assertSame("#### ABC-1: Do it\n\nSteps.", $card->taskBrief);
        self::assertSame('Later.', $card->handoffNotes);
        self::assertSame(3, $repository->findArchived(CardId::fromString('ABC-9'))?->priority);
        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded());
    }

    public function testPriorityWinsOverItsOldName(): void
    {
        $this->file('todo/board.md', "- **Project prefix:** ABC\n");
        $this->file('todo/cards/ABC-1.md', "# T\n\n- **Lane:** BACKLOG\n- **Next pull rank:** 3\n- **Priority:** 1\n- **Status:** x\n");

        (new BoardMigration())->apply($this->root);

        self::assertSame("# T\n\n- **Lane:** BACKLOG\n- **Priority:** 1\n- **Status:** x\n", file_get_contents($this->root . '/todo/cards/ABC-1.md'));
    }

    public function testAFieldIsRecognisedAsTheParserReadsIt(): void
    {
        $this->file('todo/board.md', "- **Project prefix:** ABC\n");
        $this->file('todo/cards/ABC-1.md', "# T\n\n- **Lane:** BACKLOG\n-**Next pull rank :** 3\n- **Status:** x\n");
        $this->file('todo/cards/ABC-2.md', "# T\n\n- **Lane:** BACKLOG\n- ** Priority:** 1\n-  **Next pull rank:** 3\n- **Status:** x\n");
        $this->file('todo/cards/ABC-3.md', "# T\n\n- **Lane:** BACKLOG\n* **Next pull rank:** 3\n- **Status:** x\n");

        $plan = (new BoardMigration())->apply($this->root);

        self::assertSame(['todo/cards/ABC-1.md', 'todo/cards/ABC-2.md'], array_map(static fn ($step): string => $step->path, $plan->steps), 'The parser never read a field after "*".');
        $repository = (new BoardContextResolver())->resolve($this->root)->repository;
        self::assertSame(3, $repository->load(CardId::fromString('ABC-1'))->priority);
        self::assertSame(1, $repository->load(CardId::fromString('ABC-2'))->priority);
    }

    public function testAHeadingInsideTheHandoffStaysThere(): void
    {
        $this->file('todo/board.md', "- **Project prefix:** ABC\n");
        $card = $this->card('ABC-1') . "\n## Handoff / Context\n\nNotes:\n\n#### ABC-1: Example log\n\nContext only.\n";
        $this->file('todo/cards/ABC-1.md', $card);

        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded());
        self::assertStringContainsString('Context only.', (new BoardContextResolver())->resolve($this->root)->repository->load(CardId::fromString('ABC-1'))->handoffNotes);
    }

    public function testAnOldCardIsRewrittenBeforeItMoves(): void
    {
        $this->file('todo/board.md', "- **Project prefix:** ABC\n");
        $this->file('todo/jira/ABC-1.md', "# T\n\n- **Lane:** BACKLOG\n- **Next pull rank:** 3\n- **Status:** x\n");

        $plan = (new BoardMigration())->apply($this->root);

        self::assertSame(['rewrite-card', 'move-card'], array_map(static fn ($step): string => $step->kind, $plan->steps));
        self::assertStringContainsString('**Priority:** 3', (string) file_get_contents($this->root . '/todo/cards/ABC-1.md'));
        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded());
    }

    public function testADirectoryThatWasOnlyAFallbackMovesAsAWhole(): void
    {
        $this->file('cards/ABC-1.md', "# T\n\n- **Lane:** BACKLOG\n- **Next pull rank:** 3\n- **Status:** x\n");
        $this->file('cards/ABC-2.md', $this->card('ABC-2'));
        $this->file('cards/details/ABC-2.png', 'x');
        $this->file('todo/board.md', "- **Project prefix:** ABC\n- **Source:** `cards/*.md`, not `old/cards/*.md`\n");

        $plan = (new BoardMigration())->apply($this->root);

        self::assertSame(['rewrite-metadata', 'rewrite-card', 'move-directory'], array_map(static fn ($step): string => $step->kind, $plan->steps));
        self::assertDirectoryDoesNotExist($this->root . '/cards');
        self::assertFileExists($this->root . '/todo/cards/details/ABC-2.png');
        self::assertStringContainsString('`todo/cards/*.md`, not `old/cards/*.md`', (string) file_get_contents($this->root . '/todo/board.md'));
        self::assertSame(2, (new BoardContextResolver())->resolve($this->root)->repository->loadAll()->count());
        self::assertFalse((new BoardMigration())->plan($this->root)->isNeeded());
    }

    public function testTwoCardsThatWouldBecomeOneAreAConflict(): void
    {
        $this->file('todo/kanban.config.json', (string) json_encode(['boards' => [
            ['id' => 'a', 'projectPrefix' => 'ABC', 'legacyCardDirectory' => 'old-a'],
            ['id' => 'b', 'projectPrefix' => 'ABC', 'legacyCardDirectory' => 'old-b'],
        ]]));
        $this->file('old-a/ABC-1.md', $this->card('ABC-1'));
        $this->file('old-b/ABC-1.md', $this->card('ABC-1'));

        self::assertSame(
            ['old-a/ABC-1.md and old-b/ABC-1.md would both become todo/cards/ABC-1.md; keep one of them.'],
            (new BoardMigration())->plan($this->root)->conflicts,
        );
    }

    public function testNothingIsWrittenThroughASymbolicLinkInThePath(): void
    {
        $outside = $this->root . '-outside';
        mkdir($outside);
        symlink($outside, $this->root . '/linked');
        $this->file('todo/kanban.config.json', '{"projectPrefix":"ABC","cardDirectory":"linked/cards","legacyCardDirectory":"todo/jira"}');
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));

        try {
            self::assertSame(['linked is a symbolic link; replace it with what it points to.'], (new BoardMigration())->plan($this->root)->conflicts);
            self::assertSame(['.', '..'], scandir($outside));
        } finally {
            rmdir($outside);
        }
    }

    public function testARootBehindASymbolicLinkIsMigrated(): void
    {
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));
        $link = $this->root . '-link';
        symlink($this->root, $link);

        try {
            (new BoardMigration())->apply($link);
        } finally {
            unlink($link);
        }
        self::assertFileExists($this->root . '/todo/cards/ABC-1.md');
    }

    public function testAConfigurationReadDirectlyIsRefusedToo(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('agent-kanban migrate');

        BoardConfig::fromArray(['projectPrefix' => 'ABC', 'legacyCardDirectory' => 'todo/jira']);
    }

    public function testTheCommandRefusesABoardSelection(): void
    {
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));

        [$exit, $error] = $this->migrate('--board=one');

        self::assertSame(1, $exit);
        self::assertStringContainsString('every board', is_string($error['message']) ? $error['message'] : '');
        self::assertFileExists($this->root . '/todo/jira/ABC-1.md');
    }

    public function testTheCommandChecksThenMigrates(): void
    {
        $this->file('todo/kanban.config.json', '{"projectPrefix":"ABC","legacyCardDirectory":"todo/jira"}');
        $this->file('todo/jira/ABC-1.md', $this->card('ABC-1'));

        [$exit, $check] = $this->migrate('--check');
        self::assertSame(CliApplication::EXIT_VERIFICATION_FAILED, $exit);
        self::assertSame('board-migration', $check['type']);
        self::assertTrue($check['needed']);
        self::assertFalse($check['applied']);
        self::assertSame(
            ['kind' => 'move-card', 'path' => 'todo/jira/ABC-1.md', 'to' => 'todo/cards/ABC-1.md', 'reason' => 'a board has one card directory'],
            is_array($check['steps']) ? $check['steps'][0] : null,
        );
        self::assertFileExists($this->root . '/todo/jira/ABC-1.md');

        [$exit, $applied] = $this->migrate();
        self::assertSame(CliApplication::EXIT_OK, $exit);
        self::assertTrue($applied['applied']);

        [$exit, $again] = $this->migrate('--check');
        self::assertSame(CliApplication::EXIT_OK, $exit);
        self::assertFalse($again['needed']);
    }

    /** @return array{int, array<mixed>} */
    private function migrate(string ...$options): array
    {
        ob_start();
        $exit = (new CliApplication($this->root))->run(['agent-kanban', 'migrate', '--format=json', ...array_values($options)]);
        $decoded = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$exit, $decoded];
    }

    private function card(string $id, string $lane = 'BACKLOG'): string
    {
        return "# {$id}: Title\n\n- **Ticket:** {$id}\n- **Lane:** {$lane}\n- **Status:** open\n";
    }

    private function file(string $path, string $content): void
    {
        $directory = dirname($this->root . '/' . $path);
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($this->root . '/' . $path, $content);
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . (string) $entry);
            }
            rmdir($path);
        } elseif (is_link($path) || is_file($path)) {
            unlink($path);
        }
    }
}
