<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

use voku\AgentKanban\Config\BoardConfig;

/**
 * Last-resort project-prefix detection: when neither an explicit config nor `todo/board.md` says what the prefix is,
 * take it from the first card in the default card directory.
 */
final class ProjectPrefixInference
{
    public static function infer(string $rootPath): ?string
    {
        $files = glob($rootPath . '/' . BoardConfig::DEFAULT_CARD_DIRECTORY . '/*.md');
        foreach ($files === false ? [] : $files as $file) {
            if (preg_match('/^([A-Za-z][A-Za-z0-9]*)-[0-9]+\.md$/', basename($file), $matches) === 1) {
                return strtoupper($matches[1]);
            }
        }

        return null;
    }
}
