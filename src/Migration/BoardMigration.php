<?php

declare(strict_types=1);

namespace voku\AgentKanban\Migration;

use JsonException;
use stdClass;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\IoException;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentKanban\Repository\MarkdownCardRepository;

/**
 * Brings a board of an earlier 0.x version to the current layout: one card directory per board, no
 * `legacyCardDirectory` in the configuration, and cards in the current notation.
 *
 * This is the only place that knows the old layout. Everything else reads the current one and refuses the rest with
 * {@see assertCurrent()}, so that a board is never shown with cards missing.
 */
final readonly class BoardMigration
{
    public const string HINT = 'Run "agent-kanban migrate", or "agent-loop setup migrate" in an Agent Loop project. '
        . 'With --check either one only says what it would change.';

    private const string REMOVED_KEY = 'legacyCardDirectory';
    private const string OLD_DEFAULT_DIRECTORY = 'todo/jira';

    /**
     * The configuration goes last, because it names the old directory. The metadata goes first: once the cards have
     * moved, nothing else would show that its line is an old one.
     */
    private const array ORDER = [
        BoardMigrationStep::REWRITE_METADATA => 0,
        BoardMigrationStep::REWRITE_CARD => 1,
        BoardMigrationStep::MOVE_DIRECTORY => 2,
        BoardMigrationStep::MOVE_CARD => 3,
        BoardMigrationStep::REWRITE_CONFIG => 4,
    ];

    /** Refuses a board whose configuration or card directories are from an earlier version. Reads no card. */
    public function assertCurrent(string $rootPath, ?string $configPath = null): void
    {
        $plan = $this->layout($rootPath, $configPath);
        if ($plan->isNeeded()) {
            throw new ConfigurationException(
                sprintf(
                    'This board has the layout of an earlier version (%s). %s',
                    $plan->steps !== [] ? $plan->steps[0]->path . ': ' . $plan->steps[0]->reason : $plan->conflicts[0],
                    self::HINT,
                ),
                configPath: BoardContextResolver::configPath($rootPath, $configPath),
            );
        }
    }

    public function plan(string $rootPath, ?string $configPath = null): BoardMigrationPlan
    {
        $rootPath = self::root($rootPath);
        $layout = $this->layout($rootPath, $configPath);
        $rewrites = [];
        $conflicts = $layout->conflicts;
        foreach ($this->boards($rootPath, $configPath) as $board) {
            foreach (array_filter([$board['cards'], $board['archive'], ...$board['old'], ...$board['fallback']]) as $directory) {
                foreach ($this->cardFiles($rootPath . '/' . $directory, $board['ownPrefix']) as $file) {
                    $path = $directory . '/' . basename($file);
                    $original = is_link($file) ? '' : $this->read($file);
                    $content = CardUpgrade::upgrade($original, strtoupper(basename($file, '.md')));
                    if ($content === $original || isset($rewrites[$path])) {
                        continue;
                    }
                    $link = $this->link($rootPath, $path);
                    if ($link !== null) {
                        $conflicts[] = $link;
                    }
                    $rewrites[$path] = new BoardMigrationStep(
                        BoardMigrationStep::REWRITE_CARD,
                        $path,
                        'the card uses the notation of 0.1',
                        $file,
                        content: $content,
                        original: $original,
                    );
                }
            }
        }

        $steps = [...$layout->steps, ...array_values($rewrites)];
        usort($steps, static fn (BoardMigrationStep $a, BoardMigrationStep $b): int => self::ORDER[$a->kind] <=> self::ORDER[$b->kind]);

        return new BoardMigrationPlan($steps, array_values(array_unique($conflicts)));
    }

    /**
     * Carries out the current plan and returns it. Every step leaves a board that is either complete or still needs the
     * migration, so the next run finishes one that was interrupted. A file that was changed since it was planned is not
     * overwritten.
     */
    public function apply(string $rootPath, ?string $configPath = null): BoardMigrationPlan
    {
        $rootPath = self::root($rootPath);
        $plan = $this->plan($rootPath, $configPath);
        if ($plan->conflicts !== []) {
            throw new ConflictException('The board was not migrated, nothing was changed: ' . implode(' ', $plan->conflicts));
        }

        $repository = new MarkdownCardRepository($rootPath, new BoardConfig('MIGRATION'));
        $directories = [];
        foreach ($plan->steps as $step) {
            if ($step->kind === BoardMigrationStep::MOVE_DIRECTORY && $step->target !== null) {
                $this->moveDirectory($step->source, $step->target);
            } elseif ($step->target !== null) {
                $repository->moveFile($step->source, $step->target);
                $directories[dirname($step->source)] = true;
            } elseif ($step->content !== null && $step->original !== null) {
                if (str_starts_with($step->source, $rootPath . '/')) {
                    $repository->atomicWrite($step->source, $step->content, CardRevision::fromContent(str_replace(["\r\n", "\r"], "\n", $step->original)));
                } else {
                    $this->writeOutside($step->source, $step->content, $step->original);
                }
            }
        }
        foreach (array_keys($directories) as $directory) {
            // Anything that is no card stays where it is, and so does its directory.
            if (scandir($directory) === ['.', '..']) {
                rmdir($directory);
            }
        }

        return $plan;
    }

    /** Everything but the cards that only change their content: this part is cheap enough to ask on every load. */
    private function layout(string $rootPath, ?string $configPath): BoardMigrationPlan
    {
        $steps = [];
        $conflicts = [];
        $renamed = [];
        $sources = [];
        foreach ($this->boards($rootPath, $configPath) as $board) {
            foreach ([...$board['old'], ...$board['fallback']] as $old) {
                foreach ($this->cardFiles($rootPath . '/' . $old, $board['ownPrefix']) as $file) {
                    $name = basename($file);
                    $path = $old . '/' . $name;
                    $to = $board['cards'] . '/' . $name;
                    $target = $rootPath . '/' . $to;
                    $link = $this->link($rootPath, $path) ?? $this->link($rootPath, $to);
                    $other = $sources[$to] ?? $path;
                    $sources[$to] = $other;
                    if ($link !== null) {
                        $conflicts[] = $link;
                    } elseif ($other !== $path) {
                        $conflicts[] = sprintf('%s and %s would both become %s; keep one of them.', $other, $path, $to);
                    } elseif (file_exists($target)) {
                        $conflicts[] = sprintf('%s exists in %s and in %s; keep one of them.', $name, $old, $board['cards']);
                    } elseif ($board['archive'] !== null && file_exists($rootPath . '/' . $board['archive'] . '/' . $name)) {
                        $conflicts[] = sprintf('%s exists in %s and is archived in %s; keep one of them.', $name, $old, $board['archive']);
                    } elseif (($renamed[$old . '/'] ?? $board['cards'] . '/') !== $board['cards'] . '/' && $board['fallback'] !== []) {
                        $conflicts[] = sprintf('%s holds the cards of several boards; give each board its own directory.', $old);
                    } elseif ($board['fallback'] !== []) {
                        // The old directory was read only while the new one did not exist, so it has to move in one go:
                        // a card left behind would never be found again.
                        $steps[$old] = new BoardMigrationStep(
                            BoardMigrationStep::MOVE_DIRECTORY,
                            $old,
                            'the cards of a board are in ' . $board['cards'],
                            $rootPath . '/' . $old,
                            $rootPath . '/' . $board['cards'],
                            to: $board['cards'],
                        );
                    } else {
                        $steps[$path] = new BoardMigrationStep(
                            BoardMigrationStep::MOVE_CARD,
                            $path,
                            'a board has one card directory',
                            $file,
                            $target,
                            to: $to,
                        );
                    }
                    $renamed[$old . '/'] ??= $board['cards'] . '/';
                }
            }
        }
        foreach ($renamed === [] ? [] : ['todo/board.md', 'board.md'] as $metadata) {
            $content = is_file($rootPath . '/' . $metadata) ? $this->read($rootPath . '/' . $metadata) : '';
            $names = implode('|', array_map(static fn (string $directory): string => preg_quote($directory, '~'), array_keys($renamed)));
            $updated = preg_replace_callback(
                '/^- \*\*Source:\*\*.*$/m',
                static fn (array $line): string => preg_replace_callback(
                    '~(?<![\w./-])(?:' . $names . ')~',
                    static fn (array $directory): string => $renamed[$directory[0]],
                    $line[0],
                ) ?? $line[0],
                $content,
            ) ?? $content;
            if ($updated !== $content) {
                $link = $this->link($rootPath, $metadata);
                if ($link !== null) {
                    $conflicts[] = $link;
                }
                $steps[$metadata] = new BoardMigrationStep(
                    BoardMigrationStep::REWRITE_METADATA,
                    $metadata,
                    '"Source" names the old card directory',
                    $rootPath . '/' . $metadata,
                    content: $updated,
                    original: $content,
                );
            }
        }

        $config = BoardContextResolver::configPath($rootPath, $configPath);
        $original = $config === null ? '' : $this->read($config);
        $content = $config === null ? null : $this->configWithoutRemovedKey($config, $original);
        if ($config !== null && $content !== null) {
            $inside = str_starts_with($config, $rootPath . '/');
            $path = $inside ? substr($config, strlen($rootPath) + 1) : $config;
            $link = $inside ? $this->link($rootPath, $path) : (is_link($config) ? $config . ' is a symbolic link; replace it with the file itself.' : null);
            if ($link !== null) {
                $conflicts[] = $link;
            }
            $steps[] = new BoardMigrationStep(
                BoardMigrationStep::REWRITE_CONFIG,
                $path,
                sprintf('"%s" is no longer a setting', self::REMOVED_KEY),
                $config,
                content: $content,
                original: $original,
            );
        }
        $steps = array_values($steps);
        usort($steps, static fn (BoardMigrationStep $a, BoardMigrationStep $b): int => self::ORDER[$a->kind] <=> self::ORDER[$b->kind]);

        return new BoardMigrationPlan($steps, array_values(array_unique($conflicts)));
    }

    /** The root without symbolic links, as {@see MarkdownCardRepository} compares paths with it. */
    private static function root(string $rootPath): string
    {
        $resolved = realpath($rootPath);

        return $resolved === false ? $rootPath : $resolved;
    }

    /** What to do about the first part of a path below the root that is a symbolic link, or null. */
    private function link(string $rootPath, string $path): ?string
    {
        $current = '';
        foreach (explode('/', $path) as $part) {
            $current .= ($current === '' ? '' : '/') . $part;
            if (is_link($rootPath . '/' . $current)) {
                return $current . ' is a symbolic link; replace it with what it points to.';
            }
        }

        return null;
    }

    /**
     * The boards as the previous version resolved them: `cards` is the directory that stays, `old` is one it always read
     * as well, and `fallback` is one it read only while neither of the others existed. `ownPrefix` is set when there are
     * several boards; each of them then takes only its own cards from these directories.
     *
     * @return list<array{ownPrefix: string|null, cards: string, old: list<string>, fallback: list<string>, archive: string|null}>
     */
    private function boards(string $rootPath, ?string $configPath): array
    {
        $config = BoardContextResolver::configPath($rootPath, $configPath);
        $decoded = $config === null ? [] : json_decode($this->read($config), true);
        if (!is_array($decoded)) {
            return [];
        }
        $entries = isset($decoded['boards']) && is_array($decoded['boards']) ? $decoded['boards'] : [$decoded];

        $boards = [];
        $used = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $cards = $this->directory($entry['cardDirectory'] ?? null) ?? BoardConfig::DEFAULT_CARD_DIRECTORY;
            $archive = $this->directory($entry['archiveDirectory'] ?? null);
            $old = $this->directory($entry[self::REMOVED_KEY] ?? null)
                ?? (isset($entry['cardDirectory']) ? $cards : self::OLD_DEFAULT_DIRECTORY);
            $prefix = $entry['projectPrefix'] ?? null;
            $boards[] = [
                'ownPrefix' => count($entries) > 1 && is_string($prefix) ? strtoupper($prefix) : null,
                'cards' => $cards,
                'old' => [$old],
                'fallback' => [],
                'archive' => $archive,
            ];
            $used[$cards] = true;
            $used[$archive ?? $cards] = true;
        }

        foreach ($boards as $index => $board) {
            $old = $board['old'][0];
            if (!is_dir($rootPath . '/' . $board['cards']) && !is_dir($rootPath . '/' . $old)) {
                $fallbacks = $board['cards'] === BoardConfig::DEFAULT_CARD_DIRECTORY ? ['cards'] : [];
                if ($old === self::OLD_DEFAULT_DIRECTORY && ($fallbacks === [] || !is_dir($rootPath . '/cards'))) {
                    $fallbacks = ['jira'];
                }
                foreach ($fallbacks as $directory) {
                    if (!isset($used[$directory])) {
                        $boards[$index]['fallback'][] = $directory;
                    }
                }
            }
            $boards[$index]['old'] = isset($used[$old]) ? [] : [$old];
        }

        return $boards;
    }

    private function directory(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && !str_contains($value, "\0") && !str_contains('/' . $value . '/', '/../')
            ? $value
            : null;
    }

    /** @return list<string> the files named like a card (of that project, if one is given), links included */
    private function cardFiles(string $directory, ?string $prefix): array
    {
        $files = is_dir($directory) ? glob($directory . '/*.md') : [];

        return array_values(array_filter(
            $files === false ? [] : $files,
            static fn (string $file): bool => preg_match('/^[A-Za-z][A-Za-z0-9]*-[0-9]+\.md$/', basename($file)) === 1
                && ($prefix === null || str_starts_with(strtoupper(basename($file)), $prefix . '-')),
        ));
    }

    private function configWithoutRemovedKey(string $path, string $content): ?string
    {
        // Objects, not arrays: an empty object must not be written back as an empty list.
        $config = json_decode($content);
        if (!$config instanceof stdClass) {
            return null;
        }
        $changed = false;
        $boards = $config->boards ?? null;
        foreach ([$config, ...(is_array($boards) || $boards instanceof stdClass ? array_values((array) $boards) : [])] as $board) {
            if ($board instanceof stdClass && property_exists($board, self::REMOVED_KEY)) {
                unset($board->{self::REMOVED_KEY});
                $changed = true;
            }
        }
        if (!$changed) {
            return null;
        }

        try {
            return json_encode(
                $config,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            ) . "\n";
        } catch (JsonException $exception) {
            throw new ConfigurationException(sprintf('Could not rewrite %s: %s', $path, $exception->getMessage()), configPath: $path);
        }
    }

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new IoException(sprintf('Could not read %s.', $path), path: $path);
        }

        return $content;
    }

    private function moveDirectory(string $source, string $target): void
    {
        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0o775, true) && !is_dir($parent)) {
            throw new IoException(sprintf('Could not create board directory: %s', $parent), path: $parent);
        }
        if (file_exists($target)) {
            throw new ConflictException(sprintf('%s appeared during the migration; run it again.', $target));
        }
        if (!rename($source, $target)) {
            throw new IoException(sprintf('Could not move %s to %s.', $source, $target), path: $source);
        }
    }

    /** A configuration outside the board root, where the repository and its locks do not reach. */
    private function writeOutside(string $path, string $content, string $original): void
    {
        $temporary = $path . '.migrate.' . bin2hex(random_bytes(6));
        $mode = fileperms($path);
        try {
            if (file_put_contents($temporary, '') !== 0
                || ($mode !== false && !chmod($temporary, $mode & 0o777))
                || file_put_contents($temporary, $content) !== strlen($content)
            ) {
                throw new IoException(sprintf('Could not write %s.', $temporary), path: $temporary);
            }
            if ($this->read($path) !== $original) {
                throw new ConflictException(sprintf('%s was changed during the migration; run it again.', $path));
            }
            if (!rename($temporary, $path)) {
                throw new IoException(sprintf('Could not write %s.', $path), path: $path);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
