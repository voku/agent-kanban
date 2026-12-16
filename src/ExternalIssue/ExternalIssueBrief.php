<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Exception\ValidationException;

/**
 * The generated part of a task brief: a marked block with the external issue's text. Everything outside the markers
 * belongs to the card's authors and is never changed.
 */
final class ExternalIssueBrief
{
    private const int MAX_TEXT_LENGTH = 4000;

    /** Shorter descriptions match almost any card, so they are always shown. */
    private const int COPY_DETECTION_MIN_LENGTH = 40;

    /**
     * The card's brief with a current block for `$issue`: an existing block is replaced in place, otherwise the block
     * is appended. Broken or repeated markers are refused.
     *
     * @param array<string, string> $localPaths attachment id => path of the local copy
     */
    public function merge(?Card $card, ExternalIssueContext $issue, array $localPaths = []): string
    {
        $start = $this->marker($issue->system, 'start');
        $end = $this->marker($issue->system, 'end');
        $taskBrief = $card->taskBrief ?? '';
        $before = trim($taskBrief);
        $after = '';
        $startAt = strpos($taskBrief, $start);
        $endAt = strpos($taskBrief, $end);
        if ($startAt !== false || $endAt !== false) {
            // Without one clear block nobody can tell generated text from notes, and a guess would delete notes.
            if ($startAt === false || $endAt === false || $endAt < $startAt || substr_count($taskBrief, $start) !== 1 || substr_count($taskBrief, $end) !== 1) {
                throw new ValidationException(sprintf('The task brief must have exactly one "%s" followed by one "%s"; repair the markers by hand.', $start, $end), field: 'taskBrief');
            }
            $before = trim(substr($taskBrief, 0, $startAt));
            $after = trim(substr($taskBrief, $endAt + strlen($end)));
        }

        $ownText = $card === null ? '' : implode("\n", [$card->summary, $card->nextAction, $before, $after, $card->handoffNotes, $card->extraSectionsRaw]);
        // Any external value, not only the text, could otherwise contain a marker and end the block early.
        $content = preg_replace('/<!--(\s*[a-z0-9-]+-sync:)/i', '<!- -$1', $this->content($issue, $ownText, $localPaths)) ?? '';
        $block = $start . "\n" . $content . "\n" . $end;

        return implode("\n\n", array_filter([$before, $block, $after], static fn (string $part): bool => $part !== ''));
    }

    /** Lower case words only, so formatting and punctuation do not hide an equal text. */
    public static function normalize(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(mb_scrub($text, 'UTF-8'))) ?? '');
    }

    /** One line of tracker text without control characters and link credentials, safe for a card field or a report. */
    public static function singleLine(string $text): string
    {
        $text = preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($text, 'UTF-8')) ?? '';

        return trim(self::redact(ExternalIssueContextRenderer::printable($text)));
    }

    private static function redact(string $text): string
    {
        $value = '[^\s)\]&"\'<>]';
        $text = preg_replace('/([?&#;](?:[\w.-]*(?:token|password|secret|signature|(?:api|access|private|auth)[_-]?key)|jwt|auth|key)=)' . $value . '+/i', '$1[redacted]', $text) ?? '';

        // Any long opaque parameter value may be a capability URL.
        return preg_replace('/([?&#;][\w.-]+=)' . $value . '{24,}/', '$1[redacted]', $text) ?? '';
    }

    /** @param array<string, string> $localPaths */
    private function content(ExternalIssueContext $issue, string $ownText, array $localPaths): string
    {
        $updated = $issue->updatedAt === null ? '' : ' (updated ' . $issue->updatedAt->format('Y-m-d') . ')';
        $lines = [
            '### ' . $issue->system . ' ' . self::singleLine($issue->key) . $updated,
            '_Generated from the external issue; the next update overwrites changes in this block. ' . ExternalIssueContextRenderer::UNTRUSTED_NOTICE . '_',
            '',
            'Link: ' . trim(preg_replace('/\s+/u', ' ', ExternalIssueContextRenderer::printable($issue->url)) ?? ''),
        ];
        foreach ($issue->gaps as $gap) {
            $lines[] = 'Missing: ' . self::singleLine($gap);
        }

        array_push($lines, '', '#### Description', match (true) {
            trim($issue->body) === ''                        => '_The issue has no description._',
            $this->isAlreadyInCard($issue->body, $ownText) => '_Already in the card text above or below._',
            default                                        => $this->quote($issue->body),
        });
        foreach ($issue->details as $label => $value) {
            array_push($lines, '', '#### ' . self::singleLine($label), $this->quote($value));
        }

        if ($issue->comments !== []) {
            array_push($lines, '', sprintf('#### Comments (%d)', count($issue->comments)));
            foreach ($issue->comments as $comment) {
                array_push(
                    $lines,
                    '',
                    sprintf('**%s %s:**', $comment->createdAt?->format('Y-m-d') ?? '-', self::singleLine($comment->author ?? 'unknown author')),
                    $this->quote($comment->body),
                );
            }
        }

        if ($issue->attachments !== []) {
            array_push($lines, '', '#### Attachments');
            foreach ($issue->attachments as $attachment) {
                $path = $localPaths[$attachment->id] ?? null;
                $lines[] = '- `' . str_replace('`', '', self::singleLine($attachment->filename)) . '`'
                    . ($path === null ? ' (only in the tracker)' : ' -> `' . $path . '` (local copy, not in the repository)');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Quoting every line keeps external text from adding a card section, a bullet field or a merge conflict marker.
     * Credentials in links are removed, because the card is committed.
     */
    private function quote(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim(mb_scrub($text, 'UTF-8')));
        $text = ExternalIssueContextRenderer::printable($text);
        $text = self::redact($text);
        if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            $text = mb_substr($text, 0, self::MAX_TEXT_LENGTH) . "\n[shortened; the full text is in the tracker]";
        }

        return preg_replace('/[ \t]+$/m', '', '> ' . str_replace("\n", "\n> ", $text)) ?? '';
    }

    private function isAlreadyInCard(string $text, string $ownText): bool
    {
        $needle = self::normalize($text);

        return mb_strlen($needle) >= self::COPY_DETECTION_MIN_LENGTH
            && str_contains(self::normalize($ownText), $needle);
    }

    private function marker(string $system, string $position): string
    {
        return sprintf('<!-- %s-sync:%s -->', trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($system)) ?? '', '-'), $position);
    }
}
