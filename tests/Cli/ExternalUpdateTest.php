<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Cli;

use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Cli\CliApplication;
use voku\AgentKanban\Tests\Support\ContextIssueProvider;
use voku\AgentKanban\Tests\Support\RecordingPersistencePolicy;
use voku\AgentKanban\Tests\Support\UpdatingContextIssueProvider;
use voku\AgentKanban\Tests\Support\UpdatingIssueProvider;

final class ExternalUpdateTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent_kanban_external_update_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/todo/cards', 0o777, true);
        file_put_contents($this->root . '/todo/kanban.config.json', json_encode([
            'projectPrefix'        => 'ABC',
            'externalIssueSystem'  => 'demo',
            'externalStatusToLane' => ['BACKLOG' => ['Backlog'], 'READY' => ['Planned'], 'VERIFY' => ['In Test']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->card(), "# ABC-1: Card\n\n- **Ticket:** ABC-1\n- **Lane:** BACKLOG\n- **Status:** Backlog\n\n## Agent Task Brief\nBrief\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testItPreviewsByDefaultAndWritesOnlyWithApply(): void
    {
        $before = file_get_contents($this->card());

        [$exit, $stdout] = $this->runCli(['--query=Planned']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('nothing is written without --apply', $stdout);
        self::assertStringContainsString('[planned] ABC-1 lane: BACKLOG -> READY', $stdout);
        self::assertSame($before, file_get_contents($this->card()));

        [$exit, $stdout] = $this->runCli(['--query=Planned', '--apply', '--actor=lars', '--format=json']);
        self::assertSame(0, $exit);
        $decoded = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('external-issue-update', $decoded['type']);
        self::assertTrue($decoded['applied']);
        $card = (string) file_get_contents($this->card());
        self::assertStringContainsString('- **Lane:** READY', $card);
        self::assertStringContainsString('- **Moved by:** lars', $card);
    }

    public function testARefusedChangeHasItsOwnExitCode(): void
    {
        [$exit, $stdout] = $this->runCli(['--query=In Test']);

        self::assertSame(CliApplication::EXIT_CONFLICT, $exit);
        self::assertStringContainsString('[refused] ABC-1 lane: BACKLOG -> VERIFY (Cannot move from BACKLOG to VERIFY', $stdout);
    }

    public function testDetailsNeedAProviderThatReadsThemAndADirectoryOutsideTheBoard(): void
    {
        [$exit, $stdout] = $this->runCli(['--refresh-briefs', '--format=json']);
        self::assertSame(CliApplication::EXIT_CONFIGURATION_ERROR, $exit);
        self::assertStringContainsString('does not implement ExternalIssueContextProvider', $stdout);

        [$exit, $stdout] = $this->runCli(['--refresh-briefs', '--details-dir=' . $this->root . '/todo/cards', '--format=json']);
        self::assertSame(CliApplication::EXIT_USAGE_ERROR, $exit);
        self::assertStringContainsString('must not be inside the board', $stdout);

        symlink($this->root . '/todo/cards', $this->root . '/link');
        [$exit, $stdout] = $this->runCli(['--refresh-briefs', '--details-dir=' . $this->root . '/link', '--format=json']);
        self::assertSame(CliApplication::EXIT_USAGE_ERROR, $exit);
        self::assertStringContainsString('must not be inside the board', $stdout);

        [$exit, $stdout] = $this->runCli(['--provider-class=' . ContextIssueProvider::class, '--format=json']);
        self::assertSame(CliApplication::EXIT_CONFIGURATION_ERROR, $exit);
        self::assertStringContainsString('does not implement ExternalIssueProvider', $stdout);
    }

    private function card(): string
    {
        return $this->root . '/todo/cards/ABC-1.md';
    }

    public function testTheHostPolicyIsAskedWithTheBoardTheCommandWritesTo(): void
    {
        $before = file_get_contents($this->card());
        $policy = new RecordingPersistencePolicy(trackedRefusal: 'not a tracked source');

        // The command works on the board --root names, not on the host's default board.
        $board = $this->root . '/other';
        mkdir($board);
        rename($this->root . '/todo', $board . '/todo');
        $application = new CliApplication($this->root, providerClasses: ['demo' => UpdatingIssueProvider::class], persistencePolicy: $policy);
        ob_start();
        try {
            $exit = $application->run(['agent-kanban', 'external-update', '--root=' . $board, '--query=Planned', '--apply', '--refresh-briefs', '--provider-class=' . UpdatingContextIssueProvider::class]);
        } finally {
            $stdout = (string) ob_get_clean();
        }

        self::assertSame(CliApplication::EXIT_CONFLICT, $exit);
        self::assertStringContainsString('[refused] ABC-1 taskBrief (not a tracked source)', $stdout);
        self::assertSame(['tracked demo:ABC-1 ' . realpath($board)], $policy->asked);
        $card = (string) file_get_contents($board . '/todo/cards/ABC-1.md');
        self::assertStringContainsString("## Agent Task Brief\nBrief\n", $card);
        self::assertNotSame($before, $card);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function runCli(array $arguments, ?RecordingPersistencePolicy $policy = null): array
    {
        $application = new CliApplication($this->root, providerClasses: ['demo' => UpdatingIssueProvider::class], persistencePolicy: $policy);
        ob_start();
        try {
            $exit = $application->run(['agent-kanban', 'external-update', ...$arguments]);
        } finally {
            $stdout = (string) ob_get_clean();
        }

        return [$exit, $stdout];
    }
}
