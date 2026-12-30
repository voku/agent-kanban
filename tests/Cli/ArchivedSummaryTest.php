<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Cli;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class ArchivedSummaryTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    #[After]
    public function cleanupTempDirs(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testSummaryDerivesDoneCountFromRealArchiveState(): void
    {
        $root = $this->boardWithArchive();

        self::assertSame(0, $this->doneCount($root));

        $dryArchive = $this->runCli(['card', 'archive', 'ABC-1', '--dry-run'], $root);
        self::assertSame(0, $dryArchive['exitCode']);
        self::assertSame(0, $this->doneCount($root));
        self::assertFileExists($root . '/todo/cards/ABC-1.md');

        $archive = $this->runCli(['card', 'archive', 'ABC-1'], $root);
        self::assertSame(0, $archive['exitCode']);
        self::assertSame(1, $this->doneCount($root));
        self::assertFileExists($root . '/todo/archive/ABC-1.md');

        file_put_contents($root . '/todo/archive/ABC-2.md', "# ABC-2: Broken\n\n- **Ticket:** ABC-2\n");
        file_put_contents($root . '/todo/archive/XYZ-1.md', $this->minimalCard('XYZ-1'));
        file_put_contents($root . '/todo/archive/ABC-3.md', $this->minimalCard('ABC-4'));
        file_put_contents($root . '/todo/archive/notes.txt', 'not a card');
        self::assertSame(1, $this->doneCount($root));

        $dryRestore = $this->runCli(['card', 'restore', 'ABC-1', '--dry-run'], $root);
        self::assertSame(0, $dryRestore['exitCode']);
        self::assertSame(1, $this->doneCount($root));
        self::assertFileExists($root . '/todo/archive/ABC-1.md');

        $restore = $this->runCli(['card', 'restore', 'ABC-1', '--by=Lars'], $root);
        self::assertSame(0, $restore['exitCode'], $restore['stdout'] . $restore['stderr']);
        self::assertSame(0, $this->doneCount($root));
        self::assertFileExists($root . '/todo/cards/ABC-1.md');
        self::assertStringContainsString('- **Restored by:** Lars', (string) file_get_contents($root . '/todo/cards/ABC-1.md'));
    }

    public function testArchiveCliRecordsTheDispositionAndRejectsAnUnknownOne(): void
    {
        $root = $this->boardWithArchive();

        $unknown = $this->runCli(['card', 'archive', 'ABC-1', '--disposition=done'], $root);
        self::assertSame(1, $unknown['exitCode']);
        self::assertStringContainsString('Unsupported archive disposition', $unknown['stdout'] . $unknown['stderr']);
        self::assertFileExists($root . '/todo/cards/ABC-1.md');

        $archive = $this->runCli(['card', 'archive', 'ABC-1', '--disposition=completed'], $root);
        self::assertSame(0, $archive['exitCode'], $archive['stdout'] . $archive['stderr']);
        self::assertStringContainsString(
            '- **Archive disposition:** completed',
            (string) file_get_contents($root . '/todo/archive/ABC-1.md'),
        );
    }

    public function testArchiveCliRecordsWhoArchived(): void
    {
        $root = $this->boardWithArchive();

        $archive = $this->runCli(['card', 'archive', 'ABC-1', '--disposition=dropped', '--by', 'lars'], $root);

        self::assertSame(0, $archive['exitCode'], $archive['stdout'] . $archive['stderr']);
        $archived = (string) file_get_contents($root . '/todo/archive/ABC-1.md');
        self::assertStringContainsString('- **Archive disposition:** dropped', $archived);
        self::assertStringContainsString('- **Archived by:** lars', $archived);
    }

    public function testRenderArchivedListsTheArchiveWithWhatItRecorded(): void
    {
        $root = $this->boardWithArchive();
        file_put_contents($root . '/todo/cards/ABC-10.md', $this->minimalCard('ABC-10'));
        file_put_contents($root . '/todo/cards/ABC-2.md', $this->minimalCard('ABC-2'));
        file_put_contents($root . '/todo/cards/ABC-3.md', $this->minimalCard('ABC-3'));
        self::assertSame(0, $this->runCli(['card', 'archive', 'ABC-10'], $root)['exitCode']);
        self::assertSame(0, $this->runCli(['card', 'archive', 'ABC-2', '--disposition=dropped', '--by=Lars'], $root)['exitCode']);
        file_put_contents($root . '/todo/archive/ABC-4.md', "# ABC-4: Broken\n\n- **Ticket:** ABC-4\n");

        $list = $this->archived($root);
        self::assertSame('archived-card-list', $list['type']);
        self::assertSame(2, $list['count']);
        self::assertSame(['ABC-2', 'ABC-10'], array_column($list['cards'], 'id'));
        self::assertSame(
            [['disposition' => 'dropped', 'by' => 'Lars'], ['disposition' => null, 'by' => null]],
            array_column($list['cards'], 'archive'),
        );
        // The revision binds the restore to the card that was shown.
        $revision = $list['cards'][0]['revision'];
        self::assertIsString($revision);
        self::assertSame(3, $this->runCli(['card', 'restore', 'ABC-2', '--expected-revision=' . str_repeat('0', 64)], $root)['exitCode']);
        self::assertSame(0, $this->runCli(['card', 'restore', 'ABC-2', '--by=Lars', '--expected-revision=' . $revision], $root)['exitCode']);
        self::assertSame(['ABC-10'], array_column($this->archived($root)['cards'], 'id'));
    }

    public function testRenderArchivedTakesTheFiltersAndPrintsATable(): void
    {
        $root = $this->boardWithArchive();
        file_put_contents($root . '/todo/cards/ABC-2.md', str_replace('BACKLOG', 'READY', $this->minimalCard('ABC-2')));
        self::assertSame(0, $this->runCli(['card', 'archive', 'ABC-1', '--disposition=completed', '--by=Lars'], $root)['exitCode']);
        self::assertSame(0, $this->runCli(['card', 'archive', 'ABC-2'], $root)['exitCode']);

        self::assertSame(['ABC-2'], array_column($this->archived($root, ['--lane=READY'])['cards'], 'id'));
        self::assertSame(['ABC-1'], array_column($this->archived($root, ['--limit=1'])['cards'], 'id'));
        self::assertSame(
            ['id' => 'ABC-1', 'lane' => 'BACKLOG', 'archive' => ['disposition' => 'completed', 'by' => 'Lars']],
            $this->archived($root, ['--search=abc-1', '--fields=lane'])['cards'][0],
        );
        $table = $this->runCli(['render', '--archived', '--limit=1'], $root)['stdout'];
        self::assertStringContainsString('_1 shown / 2 filtered_', $table);
        self::assertStringContainsString('| ABC-1 | Title | BACKLOG | completed | Lars |', $table);
        self::assertStringNotContainsString('ABC-2', $table);
    }

    public function testABoardWithoutAnArchiveSaysSo(): void
    {
        $root = $this->boardWithArchive();
        self::assertTrue($this->hasArchive($root));
        self::assertSame([], $this->archived($root)['cards']);

        file_put_contents($root . '/todo/kanban.config.json', json_encode(['projectPrefix' => 'ABC'], JSON_THROW_ON_ERROR));
        self::assertFalse($this->hasArchive($root));
        $refused = $this->runCli(['render', '--archived'], $root);
        self::assertSame(5, $refused['exitCode']);
        self::assertStringContainsString('No archiveDirectory is configured', $refused['stdout'] . $refused['stderr']);
    }

    public function testSummaryCountsCaseDistinctDuplicateCardIdOnlyOnce(): void
    {
        $root = $this->boardWithArchive();

        $archive = $this->runCli(['card', 'archive', 'ABC-1'], $root);
        self::assertSame(0, $archive['exitCode']);
        self::assertSame(1, $this->doneCount($root));

        $caseDistinctDuplicate = $root . '/todo/archive/abc-1.md';
        if (file_exists($caseDistinctDuplicate)) {
            self::markTestSkipped('Filesystem is case-insensitive and cannot represent the duplicate filename fixture.');
        }

        file_put_contents($caseDistinctDuplicate, $this->minimalCard('ABC-1'));

        self::assertTrue($this->doneCount($root) === 1);
    }

    private function boardWithArchive(): string
    {
        $dir = sys_get_temp_dir() . '/agent_kanban_archive_summary_' . bin2hex(random_bytes(6));
        mkdir($dir . '/todo/cards', 0o777, true);
        file_put_contents(
            $dir . '/todo/kanban.config.json',
            json_encode(
                ['projectPrefix' => 'ABC', 'archiveDirectory' => 'todo/archive'],
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
            ) . "\n",
        );
        file_put_contents(
            $dir . '/todo/board.md',
            "# Board Metadata\n\n- **Project prefix:** `ABC`\n- **Done count:** 99\n",
        );
        file_put_contents($dir . '/todo/cards/ABC-1.md', $this->minimalCard('ABC-1'));
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function minimalCard(string $id): string
    {
        return "# {$id}: Title\n\n- **Ticket:** {$id}\n- **Lane:** BACKLOG\n";
    }

    /**
     * @param list<string> $filters
     *
     * @return array{type: string, count: int, cards: list<array<string, mixed>>}
     *
     * @phpstan-impure
     */
    private function archived(string $root, array $filters = []): array
    {
        $result = $this->runCli(['render', '--archived', '--format=json', ...$filters], $root);
        self::assertSame(0, $result['exitCode'], $result['stdout'] . $result['stderr']);
        /** @var array{type: string, count: int, cards: list<array<string, mixed>>} $list */
        $list = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);

        return $list;
    }

    private function hasArchive(string $root): bool
    {
        $summary = json_decode($this->runCli(['summary', '--format=json'], $root)['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($summary);
        self::assertIsBool($summary['hasArchive']);

        return $summary['hasArchive'];
    }

    /** @phpstan-impure */
    private function doneCount(string $root): int
    {
        $result = $this->runCli(['summary', '--format=json'], $root);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        $decoded = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('doneCount', $decoded);
        self::assertIsInt($decoded['doneCount']);

        return $decoded['doneCount'];
    }

    /**
     * @param list<string> $args
     *
     * @return array{stdout: string, stderr: string, exitCode: int}
     */
    private function runCli(array $args, string $cwd): array
    {
        $bin = dirname(__DIR__, 2) . '/bin/agent-kanban';
        $args[] = '--root=' . $cwd;
        $command = array_merge(['php', $bin], $args);
        $escaped = implode(' ', array_map('escapeshellarg', $command));

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($escaped, $descriptors, $pipes, $cwd);
        self::assertNotFalse($process);

        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return ['stdout' => $stdout, 'stderr' => $stderr, 'exitCode' => $exitCode];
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
