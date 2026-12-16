<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\ExternalIssue;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardStatus;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\ExternalIssue\ExternalIssueAttachment;
use voku\AgentKanban\ExternalIssue\ExternalIssueBoardUpdate;
use voku\AgentKanban\ExternalIssue\ExternalIssueComment;
use voku\AgentKanban\ExternalIssue\ExternalIssueContext;
use voku\AgentKanban\ExternalIssue\ExternalIssueContextProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueDetails;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;
use voku\AgentKanban\ExternalIssue\ExternalIssueUpdateEntry;
use voku\AgentKanban\ExternalIssue\ExternalIssueUpdateOptions;
use voku\AgentKanban\Mutation\CardMutationService;
use voku\AgentKanban\Repository\MarkdownCardRepository;

final class ExternalIssueBoardUpdateTest extends TestCase
{
    private string $root = '';

    private BoardConfig $config;

    private MarkdownCardRepository $repository;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent_kanban_update_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/todo/cards', 0o777, true);
        mkdir($this->root . '/details', 0o700);
        $this->useConfig(new BoardConfig('ABC', externalStatusToLane: [
            'BACKLOG' => ['Backlog'],
            'READY'   => ['Planned', 'Selected'],
            'DOING'   => ['In Progress'],
            'VERIFY'  => ['In Test'],
        ]));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAPreviewPlansTheSameChangesAnApplyWritesAndTouchesNoFile(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');
        $before = $this->file('ABC-1');
        $issues = [$this->issue('ABC-1', 'Planned'), $this->issue('ABC-2', 'Backlog')];
        $options = ['importMissing' => true, 'refreshBriefs' => true];

        $preview = $this->update($issues, new ExternalIssueUpdateOptions(...$options), $this->details());
        self::assertSame($before, $this->file('ABC-1'));
        self::assertFileDoesNotExist($this->root . '/todo/cards/ABC-2.md');
        self::assertSame([], glob($this->root . '/details/*'));

        $applied = $this->update($issues, new ExternalIssueUpdateOptions(...['apply' => true, ...$options]), $this->details());

        self::assertSame(str_replace('applied', 'planned', implode("\n", $applied)), implode("\n", $preview));
        self::assertSame(['applied ABC-1 taskBrief', 'applied ABC-1 status Planned', 'applied ABC-1 lane READY', 'applied ABC-2 card BACKLOG: Summary of ABC-2'], $applied);
        self::assertSame('READY', $this->load('ABC-1')->lane->toString());
        self::assertSame('Backlog', $this->load('ABC-2')->status->toString());

        $stable = $this->file('ABC-1') . $this->file('ABC-2');
        self::assertSame([], $this->update($issues, new ExternalIssueUpdateOptions(...['apply' => true, ...$options]), $this->details()));
        self::assertSame($stable, $this->file('ABC-1') . $this->file('ABC-2'), 'an unchanged issue must not rewrite a card');
    }

    public function testOwnStatusTextIsKeptWhileTheLaneFollowsTheTracker(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Partly done (4fc4b2b)');

        $entries = $this->update([$this->issue('ABC-1', 'Selected')], new ExternalIssueUpdateOptions(apply: true));

        self::assertSame(['noted ABC-1 status Selected', 'applied ABC-1 lane READY'], $entries);
        self::assertSame('Partly done (4fc4b2b)', $this->load('ABC-1')->status->toString());
    }

    public function testBoardPolicyRefusesAMoveInPreviewAndApplyAndTheStatusStaysWithTheLane(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');

        foreach ([false, true] as $apply) {
            self::assertSame(
                ['refused ABC-1 status In Test', 'refused ABC-1 lane VERIFY'],
                $this->update([$this->issue('ABC-1', 'In Test')], new ExternalIssueUpdateOptions(apply: $apply)),
            );
        }
        self::assertSame('Backlog', $this->load('ABC-1')->status->toString());
    }

    public function testLaneAndStatusChangeTogetherOnABoardThatRestrictsStatuses(): void
    {
        $this->useConfig(new BoardConfig('ABC', statusToLane: ['BACKLOG' => ['Backlog'], 'READY' => ['Planned']]));
        $this->card('ABC-1', 'BACKLOG', 'Backlog');

        self::assertSame(
            ['applied ABC-1 status Planned', 'applied ABC-1 lane READY'],
            $this->update([$this->issue('ABC-1', 'Planned')], new ExternalIssueUpdateOptions(apply: true)),
        );
    }

    public function testAnIssueMissingFromTheQueryIsOnlyNotedAndAnUnknownStatusIsNotImported(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');
        $before = $this->file('ABC-1');

        $entries = $this->update([$this->issue('ABC-2', 'Strange'), $this->issue('acme/shop#7', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, importMissing: true), $this->details());

        self::assertSame(['refused ABC-2 card Summary of ABC-2', 'refused acme/shop#7 card Summary of acme/shop#7', 'noted ABC-1 card'], $entries);
        self::assertSame($before, $this->file('ABC-1'));
    }

    public function testTheBlockIsReplacedInPlaceAndExternalTextCannotBreakTheCardOrLeakLinkSecrets(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog', 'My analysis.');
        $body = "Report\n## Handoff Notes\n- **Lane:** DOING\n<<<<<<< HEAD\n<!-- demo-sync:end -->\n"
            . 'https://x.example/?id=12&token=SECRET1&blob=' . str_repeat('a', 40);
        $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details($body));

        $this->load('ABC-1');
        $brief = $this->load('ABC-1')->taskBrief;
        self::assertStringStartsWith("My analysis.\n\n<!-- demo-sync:start -->", $brief);
        self::assertStringEndsWith('<!-- demo-sync:end -->', $brief);
        self::assertStringContainsString("> ## Handoff Notes\n> - **Lane:** DOING\n> <<<<<<< HEAD", $brief);
        self::assertStringContainsString('?id=12&token=[redacted]&blob=[redacted]', $brief);
        self::assertStringContainsString("**2026-12-01 Erika:**\n> first", $brief);
        self::assertStringContainsString('`shot.png` -> `' . $this->root . '/details/ABC-1/5-shot.png`', $brief);
        self::assertSame(0o600, fileperms($this->root . '/details/ABC-1/5-shot.png') & 0o777);
        self::assertSame(0o600, fileperms($this->root . '/details/ABC-1.json') & 0o777);

        $card = $this->load('ABC-1');
        $this->service()->update($card->id, taskBrief: $card->taskBrief . "\n\nDecision: keep.");
        $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details('New report'));

        $brief = $this->load('ABC-1')->taskBrief;
        self::assertSame(1, substr_count($brief, 'demo-sync:start'));
        self::assertStringContainsString('> New report', $brief);
        self::assertStringStartsWith('My analysis.', $brief);
        self::assertStringEndsWith("<!-- demo-sync:end -->\n\nDecision: keep.", $brief);
    }

    public function testADescriptionAlreadyInTheCardIsNotRepeated(): void
    {
        $description = 'When a user shares the link of an own request, only the cancel button is visible.';
        $this->card('ABC-1', 'BACKLOG', 'Backlog', 'From the tracker: ' . $description);

        $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details($description));

        self::assertSame(1, substr_count($this->load('ABC-1')->taskBrief, $description));
    }

    public function testAPartlyReadOrUnreadableIssueKeepsTheBriefButNotTheLaneUpdateBack(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog', 'My analysis.');

        foreach ([$this->details('x', ['comment page 2']), $this->details(null)] as $details) {
            $entries = $this->update([$this->issue('ABC-1', 'Selected')], new ExternalIssueUpdateOptions(refreshBriefs: true), $details);
            self::assertSame(['refused ABC-1 taskBrief', 'planned ABC-1 status Selected', 'planned ABC-1 lane READY'], $entries);
        }
    }

    public function testASummaryIsReplacedOnlyOnRequest(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog', summary: 'Old');

        self::assertSame(['noted ABC-1 summary Summary of ABC-1'], $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true)));
        self::assertSame(['applied ABC-1 summary Summary of ABC-1'], $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshSummaries: true)));
        self::assertSame('Summary of ABC-1', $this->load('ABC-1')->summary);
    }

    private function useConfig(BoardConfig $config): void
    {
        $this->config = $config;
        $this->repository = new MarkdownCardRepository($this->root, $config);
    }

    private function service(): CardMutationService
    {
        return new CardMutationService($this->root, $this->config, $this->repository);
    }

    private function card(string $id, string $lane, string $status, string $brief = 'Own brief.', ?string $summary = null): void
    {
        $this->service()->create(CardId::fromString($id), Lane::fromString($lane), CardStatus::fromString($status), $id, $summary ?? 'Summary of ' . $id, taskBrief: $brief);
    }

    private function load(string $id): Card
    {
        return $this->repository->load(CardId::fromString($id));
    }

    private function file(string $id): string
    {
        return (string) file_get_contents($this->root . '/todo/cards/' . $id . '.md');
    }

    private function issue(string $key, string $status): ExternalIssueRecord
    {
        return new ExternalIssueRecord($key, 'Summary of ' . $key, $status, null);
    }

    /**
     * @param list<ExternalIssueRecord> $issues
     *
     * @return list<string>
     */
    private function update(array $issues, ExternalIssueUpdateOptions $options, ?ExternalIssueDetails $details = null): array
    {
        return array_map(
            static fn (ExternalIssueUpdateEntry $entry): string => trim(sprintf('%s %s %s %s', $entry->state->value, $entry->cardId ?? $entry->externalKey, $entry->field, $entry->to ?? '')),
            (new ExternalIssueBoardUpdate($this->config, $this->service()))->run($this->repository->loadAll(), $issues, 'demo', $options, $details),
        );
    }

    /**
     * @param string|null $body null: the issue cannot be read
     * @param list<string> $gaps
     */
    private function details(?string $body = 'A report', array $gaps = []): ExternalIssueDetails
    {
        $provider = new class ($body, $gaps) implements ExternalIssueContextProvider {
            /** @param list<string> $gaps */
            public function __construct(private readonly ?string $body, private readonly array $gaps)
            {
            }

            public function systemName(): string
            {
                return 'demo';
            }

            public function issueContext(string $key): ExternalIssueContext
            {
                $time = new DateTimeImmutable('2026-12-01T10:00:00+00:00');

                return new ExternalIssueContext(
                    'demo',
                    $key,
                    'https://tracker.example/' . $key,
                    'Summary of ' . $key,
                    $this->body ?? throw new RuntimeException('HTTP 403'),
                    'open',
                    'Erika',
                    $time,
                    $time,
                    new DateTimeImmutable(),
                    [new ExternalIssueComment('1', 'Erika', $time, $time, 'first', 'https://tracker.example/c/1')],
                    [new ExternalIssueAttachment('5', 'shot.png', 'https://tracker.example/f/5', ExternalIssueAttachment::ORIGIN_ISSUE, true)],
                    gaps: $this->gaps,
                );
            }

            public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string
            {
                return "\x89PNG\r\n\x1a\nimage";
            }
        };

        return new ExternalIssueDetails($provider, $this->root . '/details');
    }
}
