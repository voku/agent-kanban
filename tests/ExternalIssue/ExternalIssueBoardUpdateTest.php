<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\ExternalIssue;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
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
use voku\AgentKanban\Tests\Support\RecordingPersistencePolicy;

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
        self::assertSame([
            'applied ABC-1 attachments 1 local copies',
            'applied ABC-1 taskBrief',
            'applied ABC-1 status Planned',
            'applied ABC-1 lane READY',
            'applied ABC-2 card BACKLOG: Summary of ABC-2',
            'applied ABC-2 attachments 1 local copies',
        ], $applied);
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

    public function testExternalNamesCannotEndTheBlockAndAnUnchangedIssueStaysUnchanged(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');
        $details = $this->details('A report', commentAuthor: 'x <!-- demo-sync:end -->', filename: 'a <!-- demo-sync:start -->.png');

        self::assertContains('applied ABC-1 taskBrief', $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $details));
        self::assertSame([], $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $details));
        self::assertSame(1, substr_count($this->load('ABC-1')->taskBrief, '> first'));
    }

    #[DataProvider('brokenMarkers')]
    public function testBrokenMarkersAreRefusedInsteadOfDeletingNotes(string $brief): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog', $brief);

        $entries = $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details());

        self::assertSame(['refused ABC-1 taskBrief'], $entries);
        self::assertSame($brief, $this->load('ABC-1')->taskBrief);
    }

    /** @return iterable<string, array{string}> */
    public static function brokenMarkers(): iterable
    {
        yield 'no end' => ["<!-- demo-sync:start -->\nold\n\nMY NOTES"];
        yield 'no start' => ["MY NOTES\n<!-- demo-sync:end -->"];
        yield 'wrong order' => ["<!-- demo-sync:end -->\nMY NOTES\n<!-- demo-sync:start -->"];
        yield 'two blocks' => ["<!-- demo-sync:start -->\na\n<!-- demo-sync:end -->\nMY NOTES\n<!-- demo-sync:start -->\nb\n<!-- demo-sync:end -->"];
    }

    public function testALaneThatNeedsTheBriefAcceptsTheOneWrittenWithTheMove(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog', '');

        foreach (['planned' => false, 'applied' => true] as $state => $apply) {
            $entries = $this->update([$this->issue('ABC-1', 'Planned')], new ExternalIssueUpdateOptions(apply: $apply, refreshBriefs: true), $this->details());
            self::assertContains($state . ' ABC-1 lane READY', $entries);
        }
    }

    public function testARefusedLaneDoesNotHoldTheTextBack(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');

        $entries = $this->update([$this->issue('ABC-1', 'In Test')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details());

        self::assertSame(['applied ABC-1 attachments 1 local copies', 'applied ABC-1 taskBrief', 'refused ABC-1 status In Test', 'refused ABC-1 lane VERIFY'], $entries);
        self::assertStringContainsString('> A report', $this->load('ABC-1')->taskBrief);
    }

    public function testAStatusWithoutALaneIsNotWrittenSoALaterOneStillApplies(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');

        self::assertSame(['noted ABC-1 status On Hold'], $this->update([$this->issue('ABC-1', 'On Hold')], new ExternalIssueUpdateOptions(apply: true)));
        self::assertSame(['applied ABC-1 status Planned', 'applied ABC-1 lane READY'], $this->update([$this->issue('ABC-1', 'Planned')], new ExternalIssueUpdateOptions(apply: true)));
    }

    public function testEveryCardOfOneIssueIsUpdated(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');
        $this->card('ABC-2', 'BACKLOG', 'Backlog');
        foreach (['ABC-1', 'ABC-2'] as $id) {
            file_put_contents($this->root . '/todo/cards/' . $id . '.md', str_replace('- **Format version:**', "- **External issue:** demo:o/r#1\n- **Format version:**", $this->file($id)));
        }

        $entries = $this->update([new ExternalIssueRecord('o/r#1', 'Summary of ABC-1', 'Planned', null)], new ExternalIssueUpdateOptions(apply: true));

        self::assertContains('applied ABC-1 lane READY', $entries);
        self::assertContains('applied ABC-2 lane READY', $entries);
    }

    public function testAnAttachmentThatCannotBeCopiedIsNotedAndThePreviewSettles(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');
        $details = $this->details(filename: 'tool.exe');
        $issues = [$this->issue('ABC-1', 'Backlog')];

        self::assertSame(['noted ABC-1 attachments', 'applied ABC-1 taskBrief'], $this->update($issues, new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $details));
        self::assertStringContainsString('`tool.exe` (only in the tracker)', $this->load('ABC-1')->taskBrief);
        self::assertNotContains('planned ABC-1 taskBrief', $this->update($issues, new ExternalIssueUpdateOptions(refreshBriefs: true), $details));
    }

    public function testLinkSecretsAreRemovedFromEveryCopiedText(): void
    {
        $issue = new ExternalIssueRecord('ABC-2', 'See https://x.example/?token=SECRET2', 'Backlog', null);
        $this->update([$issue], new ExternalIssueUpdateOptions(apply: true, importMissing: true), $this->details('https://x.example/?a=1&amp;token=SECRET1&#38;oauth2_token=SECRET3&sort_key=name'));

        self::assertStringNotContainsString('SECRET', $this->file('ABC-2'));
        self::assertStringContainsString('sort_key=name', $this->file('ABC-2'));
    }

    public function testARefusedImportReportsNoCopies(): void
    {
        $this->useConfig(new BoardConfig('ABC', statusToLane: ['BACKLOG' => ['Other']], externalStatusToLane: ['BACKLOG' => ['Backlog']]));

        self::assertSame(
            ['refused ABC-2 card Summary of ABC-2'],
            $this->update([$this->issue('ABC-2', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, importMissing: true), $this->details()),
        );
        self::assertSame([], glob($this->root . '/details/*'));
    }

    public function testTheHostPolicyRefusesTrackedCopiesBeforeTheIssueIsReadWhileTheLaneStillFollows(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog', summary: 'Old');
        $before = $this->load('ABC-1')->taskBrief;
        $policy = new RecordingPersistencePolicy(trackedRefusal: 'demo:ABC is not a tracked source');
        $issues = [$this->issue('ABC-1', 'Planned'), $this->issue('ABC-2', 'Backlog')];

        $update = new ExternalIssueBoardUpdate($this->config, $this->service(), persistence: $policy, boardRoot: '/board');
        $entries = array_map(
            static fn (ExternalIssueUpdateEntry $entry): string => sprintf('%s %s %s: %s', $entry->state->value, $entry->cardId, $entry->field, $entry->reason ?? ''),
            $update->run($this->repository->loadAll(), $issues, 'demo', new ExternalIssueUpdateOptions(apply: true, importMissing: true, refreshBriefs: true, refreshSummaries: true), $this->details()),
        );

        self::assertSame([
            'refused ABC-1 summary: demo:ABC is not a tracked source',
            'refused ABC-1 taskBrief: demo:ABC is not a tracked source',
            'applied ABC-1 status: ',
            'applied ABC-1 lane: ',
            'refused ABC-2 card: demo:ABC is not a tracked source',
        ], $entries);
        self::assertSame(['tracked demo:ABC-1 /board', 'tracked demo:ABC-1 /board', 'tracked demo:ABC-2 /board'], $policy->asked);
        self::assertSame($before, $this->load('ABC-1')->taskBrief);
        self::assertSame('Old', $this->load('ABC-1')->summary);
        self::assertFileDoesNotExist($this->root . '/todo/cards/ABC-2.md');
        self::assertSame([], glob($this->root . '/details/*'));
    }

    public function testTheHostPolicyRefusesTheDetailsDirectoryAndNamesItsReason(): void
    {
        $this->card('ABC-1', 'BACKLOG', 'Backlog');
        $policy = new RecordingPersistencePolicy(localRefusal: 'the details directory is not ignored by Git');

        $update = new ExternalIssueBoardUpdate($this->config, $this->service(), persistence: $policy, boardRoot: '/board');
        $entries = $update->run($this->repository->loadAll(), [$this->issue('ABC-1', 'Backlog')], 'demo', new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details());

        self::assertSame('the details directory is not ignored by Git', $entries[0]->reason);
        self::assertSame(['tracked demo:ABC-1 /board', 'local demo:ABC-1 ' . realpath($this->root . '/details') . '/ABC-1'], $policy->asked);
        self::assertSame([], glob($this->root . '/details/*'));

        // A preview resolves a details directory that does not exist yet through its parent.
        $policy = new RecordingPersistencePolicy(localRefusal: 'no');
        (new ExternalIssueBoardUpdate($this->config, $this->service(), persistence: $policy, boardRoot: '/board'))
            ->run($this->repository->loadAll(), [$this->issue('ABC-1', 'Backlog')], 'demo', new ExternalIssueUpdateOptions(refreshBriefs: true), $this->details(directory: '/details/../new'));
        self::assertSame(['tracked demo:ABC-1 /board', 'local demo:ABC-1 ' . realpath($this->root) . '/new/ABC-1'], $policy->asked);
    }

    public function testADescriptionThatWasExtendedIsShownAgain(): void
    {
        $old = str_repeat('The template text of every issue. ', 10);
        $this->card('ABC-1', 'BACKLOG', 'Backlog', $old);

        $this->update([$this->issue('ABC-1', 'Backlog')], new ExternalIssueUpdateOptions(apply: true, refreshBriefs: true), $this->details($old . 'NEW REQUIREMENT'));

        self::assertStringContainsString('NEW REQUIREMENT', $this->load('ABC-1')->taskBrief);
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
    private function update(array $issues, ExternalIssueUpdateOptions $options, ?ExternalIssueDetails $details = null, ?RecordingPersistencePolicy $policy = null): array
    {
        return array_map(
            static fn (ExternalIssueUpdateEntry $entry): string => trim(sprintf('%s %s %s %s', $entry->state->value, $entry->cardId ?? $entry->externalKey, $entry->field, $entry->to ?? '')),
            (new ExternalIssueBoardUpdate($this->config, $this->service(), persistence: $policy, boardRoot: '/board'))->run($this->repository->loadAll(), $issues, 'demo', $options, $details),
        );
    }

    /**
     * @param string|null $body null: the issue cannot be read
     * @param list<string> $gaps
     */
    private function details(?string $body = 'A report', array $gaps = [], string $commentAuthor = 'Erika', string $filename = 'shot.png', string $directory = '/details'): ExternalIssueDetails
    {
        $provider = new class ($body, $gaps, $commentAuthor, $filename) implements ExternalIssueContextProvider {
            /** @param list<string> $gaps */
            public function __construct(private readonly ?string $body, private readonly array $gaps, private readonly string $commentAuthor, private readonly string $filename)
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
                    [new ExternalIssueComment('1', $this->commentAuthor, $time, $time, 'first', 'https://tracker.example/c/1')],
                    [new ExternalIssueAttachment('5', $this->filename, 'https://tracker.example/f/5', ExternalIssueAttachment::ORIGIN_ISSUE, true)],
                    gaps: $this->gaps,
                );
            }

            public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string
            {
                return "\x89PNG\r\n\x1a\nimage";
            }
        };

        return new ExternalIssueDetails($provider, $this->root . $directory);
    }
}
