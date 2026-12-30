<?php

declare(strict_types=1);

namespace voku\AgentKanban\Migration;

/**
 * The two card notations of 0.1 that are no longer read, and how each is written now. The parser refuses a card this
 * class would change, so an old card is never read with a part of it missing.
 */
final class CardUpgrade
{
    /** @return string the content in the current notation; the same string when nothing has to change */
    public static function upgrade(string $content, string $cardId): string
    {
        return self::briefHeading(self::pullRank($content), $cardId);
    }

    /**
     * `Next pull rank` was the name of `Priority`. When a card has both, `Priority` was the one that counted. The
     * patterns accept what {@see \voku\AgentKanban\Repository\BulletMetadata} reads as such a field, and nothing else.
     */
    private static function pullRank(string $content): string
    {
        $boundary = strpos($content, "\n## ");
        $metadata = $boundary === false ? $content : substr($content, 0, $boundary);
        $label = '/^([ \t]*-[ \t]*\*\*[ \t]*)Next pull rank([ \t]*:\*\*)/m';
        if (preg_match($label, $metadata) !== 1) {
            return $content;
        }
        $rest = substr($content, strlen($metadata));
        if (preg_match('/^[ \t]*-[ \t]*\*\*[ \t]*Priority[ \t]*:\*\*/m', $metadata) === 1) {
            return preg_replace('/^[ \t]*-[ \t]*\*\*[ \t]*Next pull rank[ \t]*:\*\*.*(?:\r\n|\n|\r|\z)/m', '', $metadata) . $rest;
        }

        return preg_replace($label, '${1}Priority${2}', $metadata) . $rest;
    }

    /**
     * The brief began at `#### <ID>:` and ran to the next `## ` heading. It has a heading of its own now. The same line
     * inside the handoff section belongs to the handoff.
     */
    private static function briefHeading(string $content, string $cardId): string
    {
        if (preg_match('/^## +Agent Task Brief\s*$/m', $content) === 1) {
            return $content;
        }
        $section = '';
        preg_match_all('/^(?:## +(?<section>.*)|####\s*' . preg_quote($cardId, '/') . ':.*)$/m', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            if (isset($match['section'])) {
                $section = trim($match['section'][0]);
            } elseif ($section !== 'Handoff / Context') {
                $offset = $match[0][1];

                return substr($content, 0, $offset) . "## Agent Task Brief\n\n" . substr($content, $offset);
            }
        }

        return $content;
    }
}
