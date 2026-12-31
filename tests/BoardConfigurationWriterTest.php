<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Repository\BoardConfigurationWriter;
use voku\AgentKanban\Repository\BoardContextResolver;

final class BoardConfigurationWriterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-kanban-config-writer-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root, 0o775, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testWritesConventionalConfigurationThroughOwnerBoundary(): void
    {
        $writer = new BoardConfigurationWriter();
        $config = new BoardConfig(projectPrefix: 'ABC', archiveDirectory: 'todo/archive');

        self::assertTrue($writer->writeConventionalIfMissing($this->root, $config));
        self::assertSame(
            $this->root . '/todo/kanban.config.json',
            $writer->conventionalPath($this->root),
        );

        $resolved = (new BoardContextResolver())->resolve($this->root);
        self::assertSame('ABC', $resolved->config->projectPrefix);
        self::assertSame('todo/archive', $resolved->config->archiveDirectory);
    }

    public function testExistingConfigurationIsNeverOverwritten(): void
    {
        $writer = new BoardConfigurationWriter();
        self::assertTrue($writer->writeConventionalIfMissing($this->root, BoardConfig::default('ABC')));
        self::assertFalse($writer->writeConventionalIfMissing($this->root, BoardConfig::default('OTHER')));

        $resolved = (new BoardContextResolver())->resolve($this->root);
        self::assertSame('ABC', $resolved->config->projectPrefix);
    }

    public function testBootstrapCreatesArchivableOwnerStorage(): void
    {
        $context = (new BoardConfigurationWriter())->bootstrapConventional($this->root, 'ABC');

        self::assertSame('ABC', $context->config->projectPrefix);
        self::assertNotNull($context->config->archiveDirectory);
        self::assertDirectoryExists($this->root . '/' . $context->config->cardDirectory);
        self::assertDirectoryExists($this->root . '/' . $context->config->archiveDirectory);
    }

    public function testBootstrapLeavesNoDirectoryThatGitWouldDrop(): void
    {
        $writer = new BoardConfigurationWriter();
        $context = $writer->bootstrapConventional($this->root, 'ABC');
        self::assertNotNull($context->config->archiveDirectory);
        $keep = $this->root . '/' . $context->config->cardDirectory . '/.gitkeep';
        self::assertFileExists($keep);
        self::assertFileExists($this->root . '/' . $context->config->archiveDirectory . '/.gitkeep');
        self::assertCount(0, $context->repository->loadAll());
        self::assertSame([], $context->repository->loadArchived());

        // A board that was set up before gets the file, and one that is there stays as it is.
        file_put_contents($keep, 'mine');
        unlink($this->root . '/' . $context->config->archiveDirectory . '/.gitkeep');
        $writer->bootstrapConventional($this->root, 'ABC');
        self::assertStringEqualsFile($keep, 'mine');
        self::assertFileExists($this->root . '/' . $context->config->archiveDirectory . '/.gitkeep');
    }

    public function testRepeatedBootstrapUsesExistingConfigurationAsAuthority(): void
    {
        $writer = new BoardConfigurationWriter();
        $first = $writer->bootstrapConventional($this->root, 'ABC');
        $second = $writer->bootstrapConventional($this->root, 'OTHER');

        self::assertSame('ABC', $first->config->projectPrefix);
        self::assertSame('ABC', $second->config->projectPrefix);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path . '/' . $entry;
            is_dir($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }
}
