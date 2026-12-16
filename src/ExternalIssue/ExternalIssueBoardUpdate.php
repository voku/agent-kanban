<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use RuntimeException;
use Throwable;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardCollection;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardStatus;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Mutation\CardMutationService;

/**
 * Brings cards in line with the active issues of an external tracker, one way: the tracker is only read. It runs when
 * a person calls it, previews by default, and writes through {@see CardMutationService}, so board policy and
 * concurrent edits refuse a change instead of being bypassed. Cards are never deleted, renamed, merged or archived.
 */
final readonly class ExternalIssueBoardUpdate
{
    public function __construct(
        private BoardConfig $config,
        private CardMutationService $mutations,
        private ExternalIssueBrief $brief = new ExternalIssueBrief(),
        private ?ExternalIssuePersistencePolicy $persistence = null,
        private string $boardRoot = '',
    ) {
    }

    /**
     * @param list<ExternalIssueRecord> $issues
     * @param ExternalIssueDetails|null $details needed to import cards or refresh briefs
     *
     * @return list<ExternalIssueUpdateEntry>
     */
    public function run(CardCollection $cards, array $issues, string $system, ExternalIssueUpdateOptions $options, ?ExternalIssueDetails $details = null): array
    {
        $cardsByKey = [];
        $cardIdsBySummary = [];
        foreach ($cards->all() as $card) {
            $key = ExternalIssueComparator::externalKey($card, $system);
            if ($key !== null) {
                $cardsByKey[$key][] = $card;
            }
            $cardIdsBySummary[ExternalIssueBrief::normalize($card->summary !== '' ? $card->summary : $card->title)][] = $card->id->toString();
        }

        $entries = [];
        $seen = [];
        foreach ($issues as $issue) {
            if (isset($seen[$issue->key])) {
                continue;
            }
            $seen[$issue->key] = true;
            foreach ($cardsByKey[$issue->key] ?? [] as $card) {
                array_push($entries, ...$this->updateCard($card, $issue, $system, $options, $details));
            }
            if (isset($cardsByKey[$issue->key])) {
                continue;
            }

            $sameSummary = $cardIdsBySummary[ExternalIssueBrief::normalize($issue->summary)] ?? [];
            array_push($entries, ...$this->importIssue($issue, $system, $options, $details, $sameSummary));
        }

        foreach ($cardsByKey as $key => $keyCards) {
            foreach (isset($seen[$key]) ? [] : $keyCards as $card) {
                $entries[] = new ExternalIssueUpdateEntry(ExternalIssueUpdateState::Noted, (string) $key, $card->id->toString(), 'card', reason: 'not returned by the active query; this does not prove that the issue is closed');
            }
        }

        return $entries;
    }

    /**
     * @param list<string> $sameSummary
     *
     * @return list<ExternalIssueUpdateEntry>
     */
    private function importIssue(ExternalIssueRecord $issue, string $system, ExternalIssueUpdateOptions $options, ?ExternalIssueDetails $details, array $sameSummary): array
    {
        $summary = ExternalIssueBrief::singleLine($issue->summary);
        $duplicate = $sameSummary === [] ? null : 'same summary as ' . implode(', ', $sameSummary);
        if (!$options->importMissing || $details === null) {
            return [new ExternalIssueUpdateEntry(ExternalIssueUpdateState::Noted, $issue->key, null, 'card', to: $summary, reason: $duplicate ?? 'no card for this issue')];
        }

        $cardId = CardId::tryFromString($issue->key);
        $lane = $this->laneFor($issue->status);
        $refusal = match (true) {
            $cardId === null => sprintf('the key is no card ID; create a card with "External issue: %s:%s" instead', $system, $issue->key),
            $lane === null   => sprintf('no lane is configured for status "%s"', ExternalIssueBrief::singleLine($issue->status)),
            default          => null,
        };
        if ($cardId === null || $lane === null) {
            return [new ExternalIssueUpdateEntry(ExternalIssueUpdateState::Refused, $issue->key, null, 'card', to: $summary, reason: $refusal)];
        }

        $id = $cardId->toString();
        $persistenceRefusal = $this->persistenceRefusal($system, $issue->key, $id, $details);
        if ($persistenceRefusal !== null) {
            return [new ExternalIssueUpdateEntry(ExternalIssueUpdateState::Refused, $issue->key, $id, 'card', to: $summary, reason: $persistenceRefusal)];
        }
        $copies = null;
        try {
            $context = $details->read($issue->key);
            $create = function (bool $store) use ($cardId, $lane, $issue, $summary, $context, $details, $id, &$copies): void {
                $copies = $details->localCopies($id, $context, $store);
                $this->mutations->create(
                    $cardId,
                    Lane::fromString($lane),
                    CardStatus::fromString(ExternalIssueBrief::singleLine($issue->status)),
                    $summary,
                    $summary,
                    dryRun: !$store,
                    taskBrief: $this->brief->merge(null, $context, $copies->paths),
                    nextAction: 'Review the imported issue before implementation.',
                );
            };
            // Policy is checked before anything is copied, so a refused import leaves no files behind.
            $create(false);
            if ($options->apply) {
                $create(true);
            }
            $entry = new ExternalIssueUpdateEntry($this->done($options), $issue->key, $id, 'card', to: $lane . ': ' . $summary, reason: $duplicate);
        } catch (Throwable $exception) {
            $entry = new ExternalIssueUpdateEntry(ExternalIssueUpdateState::Refused, $issue->key, $id, 'card', to: $summary, reason: $exception->getMessage());
            $copies = null;
        }

        return [$entry, ...$this->copyEntries($issue->key, $id, $copies, $options)];
    }

    /** @return list<ExternalIssueUpdateEntry> */
    private function updateCard(Card $card, ExternalIssueRecord $issue, string $system, ExternalIssueUpdateOptions $options, ?ExternalIssueDetails $details): array
    {
        $id = $card->id->toString();
        $entries = [];
        $entry = static function (ExternalIssueUpdateState $state, string $field, ?string $from = null, ?string $to = null, ?string $reason = null) use (&$entries, $issue, $id): void {
            $entries[] = new ExternalIssueUpdateEntry($state, $issue->key, $id, $field, $from, $to, $reason);
        };

        $summary = ExternalIssueBrief::singleLine($issue->summary);
        $localSummary = $card->summary !== '' ? $card->summary : $card->title;
        $newSummary = null;
        if (ExternalIssueBrief::normalize($summary) !== ExternalIssueBrief::normalize($localSummary)) {
            $summaryRefusal = $options->refreshSummaries ? $this->persistence?->trackedCopyRefusal($system, $issue->key, $this->boardRoot) : null;
            if ($summaryRefusal !== null) {
                $entry(ExternalIssueUpdateState::Refused, 'summary', $localSummary, $summary, $summaryRefusal);
            } elseif ($options->refreshSummaries && $summary !== '') {
                $newSummary = $summary;
            } else {
                $entry(ExternalIssueUpdateState::Noted, 'summary', $localSummary, $summary);
            }
        }

        $newBrief = null;
        if ($options->refreshBriefs && $details !== null) {
            $copies = null;
            try {
                $persistenceRefusal = $this->persistenceRefusal($system, $issue->key, $id, $details);
                if ($persistenceRefusal !== null) {
                    throw new RuntimeException($persistenceRefusal);
                }
                $context = $details->read($issue->key);
                if (!$context->isComplete()) {
                    throw new RuntimeException('the issue could only be read partly, so the current block is kept: ' . implode('; ', $context->gaps));
                }
                // Broken markers are refused before anything is copied.
                $this->brief->merge($card, $context);
                $copies = $details->localCopies($id, $context, $options->apply);
                $brief = $this->brief->merge($card, $context, $copies->paths);
                $newBrief = $brief === $card->taskBrief ? null : $brief;
            } catch (Throwable $exception) {
                // The lane and status below do not depend on the issue text.
                $entry(ExternalIssueUpdateState::Refused, 'taskBrief', reason: $exception->getMessage());
            }
            array_push($entries, ...$this->copyEntries($issue->key, $id, $copies, $options));
        }

        $status = ExternalIssueBrief::singleLine($issue->status);
        $localStatus = $card->status->toString();
        $newStatus = null;
        if ($localStatus !== $status) {
            $keptBecause = match (true) {
                !$this->isTrackerStatus($status)                                => 'the board configures no lane for this tracker status',
                $localStatus !== '' && !$this->isTrackerStatus($localStatus) => 'the card has its own status text, which is kept',
                default                                                         => null,
            };
            if ($keptBecause === null) {
                $newStatus = $status;
            } else {
                $entry(ExternalIssueUpdateState::Noted, 'status', $localStatus, $status, $keptBecause);
            }
        }
        $lane = $this->laneFor($issue->status);
        $localLane = $card->lane->toString();
        $newLane = $lane === $localLane ? null : $lane;

        // One write for everything, so the preview checks exactly what an apply writes. When policy refuses the lane or
        // status, the text is still worth having on its own.
        $refusal = $this->write($card, $options, $newLane, $newStatus, $newSummary, $newBrief);
        $positionState = $refusal === null ? $this->done($options) : ExternalIssueUpdateState::Refused;
        $textRefusal = $refusal;
        if ($refusal !== null && ($newLane !== null || $newStatus !== null)) {
            $textRefusal = $this->write($card, $options, null, null, $newSummary, $newBrief);
        }
        $textState = $textRefusal === null ? $this->done($options) : ExternalIssueUpdateState::Refused;

        if ($newSummary !== null) {
            $entry($textState, 'summary', $localSummary, $newSummary, $textRefusal);
        }
        if ($newBrief !== null) {
            $entry($textState, 'taskBrief', reason: $textRefusal);
        }
        if ($newStatus !== null) {
            $entry($positionState, 'status', $localStatus, $newStatus, $refusal);
        }
        if ($newLane !== null) {
            $entry($positionState, 'lane', $localLane, $newLane, $refusal);
        }

        return $entries;
    }

    /**
     * The host's persistence policy for copying this issue's text into its card and, with a details directory, into
     * that directory. Asked before the issue is read, so a refused write costs no tracker call.
     */
    private function persistenceRefusal(string $system, string $key, string $cardId, ExternalIssueDetails $details): ?string
    {
        if ($this->persistence === null) {
            return null;
        }
        $directory = $details->directory();
        if ($directory !== null) {
            // A preview does not create the directory, so its parent is resolved instead.
            $parent = realpath(dirname($directory));
            $directory = (realpath($directory) ?: ($parent === false ? $directory : $parent . '/' . basename($directory))) . '/' . $cardId;
        }

        return $this->persistence->trackedCopyRefusal($system, $key, $this->boardRoot)
            ?? ($directory === null ? null : $this->persistence->localCopyRefusal($system, $key, $directory));
    }

    /** @return string|null why the change was refused; null when it was made, or with a preview would be */
    private function write(Card $card, ExternalIssueUpdateOptions $options, ?string $lane, ?string $status, ?string $summary, ?string $taskBrief): ?string
    {
        try {
            $cardStatus = $status === null ? null : CardStatus::fromString($status);
            if ($lane !== null) {
                $this->mutations->move($card->id, Lane::fromString($lane), $options->actor, $card->revision, !$options->apply, $cardStatus, $summary, $taskBrief);
            } elseif ($cardStatus !== null || $summary !== null || $taskBrief !== null) {
                $this->mutations->update($card->id, status: $cardStatus, summary: $summary, taskBrief: $taskBrief, expectedRevision: $card->revision, dryRun: !$options->apply);
            }

            return null;
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }
    }

    /** @return list<ExternalIssueUpdateEntry> */
    private function copyEntries(string $key, string $cardId, ?ExternalIssueLocalCopies $copies, ExternalIssueUpdateOptions $options): array
    {
        $entries = [];
        $copied = $copies === null ? 0 : $copies->missing - count($copies->failures);
        if ($copied > 0) {
            $entries[] = new ExternalIssueUpdateEntry($this->done($options), $key, $cardId, 'attachments', to: $copied . ' local copies');
        }
        if ($copies !== null && $copies->failures !== []) {
            $entries[] = new ExternalIssueUpdateEntry(ExternalIssueUpdateState::Noted, $key, $cardId, 'attachments', reason: 'not copied: ' . implode('; ', $copies->failures));
        }

        return $entries;
    }

    private function done(ExternalIssueUpdateOptions $options): ExternalIssueUpdateState
    {
        return $options->apply ? ExternalIssueUpdateState::Applied : ExternalIssueUpdateState::Planned;
    }

    private function laneFor(string $status): ?string
    {
        return ExternalIssueComparator::lanesByStatus($this->config)[mb_strtolower(ExternalIssueBrief::singleLine($status))] ?? null;
    }

    /** A status such as "Done in 4fc4b2b" is a note of the card's authors; only a bare tracker status is replaced. */
    private function isTrackerStatus(string $status): bool
    {
        $map = $this->config->externalStatusToLane === [] ? $this->config->statusToLane : $this->config->externalStatusToLane;

        return in_array(mb_strtolower($status), array_map(mb_strtolower(...), array_merge(...array_values($map))), true);
    }
}
