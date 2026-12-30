<?php

declare(strict_types=1);

namespace voku\AgentKanban\Migration;

use JsonException;
use stdClass;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\IoException;
use voku\AgentKanban\Repository\BoardContextResolver;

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
        $layout = $this->layout($rootPath, $configPath);
        $steps = $layout->steps;
        foreach ($this->boards($rootPath, $configPath) as $board) {
            foreach (array_filter([$board['cards'], $board['archive']]) as $directory) {
                foreach ($this->cardFiles($rootPath . '/' . $directory) as $file) {
                    $content = $this->upgraded($file);
                    if ($content !== null) {
                        $steps[] = new BoardMigrationStep(
                            BoardMigrationStep::REWRITE_CARD,
                            $directory . '/' . basename($file),
                            'the card uses the notation of 0.1',
                            $file,
                            content: $content,
                        );
                    }
                }
            }
        }

        return new BoardMigrationPlan($steps, $layout->conflicts);
    }

    /**
     * Carries out the current plan and returns it. Cards go first and the configuration last, so a run that was
     * interrupted leaves a board that still needs the migration, and the next run finishes it.
     */
    public function apply(string $rootPath, ?string $configPath = null): BoardMigrationPlan
    {
        $plan = $this->plan($rootPath, $configPath);
        if ($plan->conflicts !== []) {
            throw new ConflictException('The board was not migrated, nothing was changed: ' . implode(' ', $plan->conflicts));
        }

        $directories = [];
        foreach ($plan->steps as $step) {
            if ($step->target !== null) {
                $this->ensureDirectory(dirname($step->target));
                if (file_exists($step->target)) {
                    throw new ConflictException(sprintf('%s appeared during the migration; run it again.', $step->target));
                }
                if (!rename($step->source, $step->target)) {
                    throw new IoException(sprintf('Could not move %s to %s.', $step->source, $step->target), path: $step->source);
                }
                $directories[dirname($step->source)] = true;
            }
            if ($step->content !== null) {
                $this->write($step->target ?? $step->source, $step->content);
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
        $boards = $this->boards($rootPath, $configPath);
        foreach ($boards as $board) {
            foreach ($board['old'] as $old) {
                foreach ($this->cardFiles($rootPath . '/' . $old) as $file) {
                    $name = basename($file);
                    if (count($boards) > 1 && !str_starts_with(strtoupper($name), $board['prefix'] . '-')) {
                        continue;
                    }
                    $target = $rootPath . '/' . $board['cards'] . '/' . $name;
                    if (is_link($file) || is_link(dirname($file))) {
                        $conflicts[] = sprintf('%s/%s is a symbolic link; replace it with the card itself.', $old, $name);
                    } elseif (file_exists($target) || is_link($target)) {
                        $conflicts[] = sprintf('%s exists in %s and in %s; keep one of them.', $name, $old, $board['cards']);
                    } elseif ($board['archive'] !== null && file_exists($rootPath . '/' . $board['archive'] . '/' . $name)) {
                        $conflicts[] = sprintf('%s exists in %s and is archived in %s; keep one of them.', $name, $old, $board['archive']);
                    } else {
                        $renamed[$old . '/'] = $board['cards'] . '/';
                        $steps[] = new BoardMigrationStep(
                            BoardMigrationStep::MOVE_CARD,
                            $old . '/' . $name,
                            'a board has one card directory',
                            $file,
                            $target,
                            $this->upgraded($file),
                            $board['cards'] . '/' . $name,
                        );
                    }
                }
            }
        }
        foreach ($renamed === [] ? [] : ['todo/board.md', 'board.md'] as $metadata) {
            $content = is_file($rootPath . '/' . $metadata) ? $this->read($rootPath . '/' . $metadata) : '';
            $updated = preg_replace_callback(
                '/^- \*\*Source:\*\*.*$/m',
                static fn (array $line): string => strtr($line[0], $renamed),
                $content,
            ) ?? $content;
            if ($updated !== $content) {
                $steps[] = new BoardMigrationStep(
                    BoardMigrationStep::REWRITE_METADATA,
                    $metadata,
                    '"Source" names the old card directory',
                    $rootPath . '/' . $metadata,
                    content: $updated,
                );
            }
        }

        $config = BoardContextResolver::configPath($rootPath, $configPath);
        $content = $config === null ? null : $this->configWithoutRemovedKey($config);
        if ($config !== null && $content !== null) {
            $steps[] = new BoardMigrationStep(
                BoardMigrationStep::REWRITE_CONFIG,
                str_starts_with($config, $rootPath . '/') ? substr($config, strlen($rootPath) + 1) : $config,
                sprintf('"%s" is no longer a setting', self::REMOVED_KEY),
                $config,
                content: $content,
            );
        }

        return new BoardMigrationPlan($steps, $conflicts);
    }

    /**
     * The boards as the previous version resolved them: `cards` is the directory that stays, `old` are the directories
     * it read as well.
     *
     * @return list<array{prefix: string, cards: string, old: list<string>, archive: string|null}>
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
            $boards[] = ['prefix' => is_string($prefix) ? $prefix : '', 'cards' => $cards, 'old' => [$old], 'archive' => $archive];
            $used[$cards] = true;
            $used[$archive ?? $cards] = true;
        }

        foreach ($boards as $index => $board) {
            $old = $board['old'][0];
            // These two were read only when neither of the others existed.
            if (!is_dir($rootPath . '/' . $board['cards']) && !is_dir($rootPath . '/' . $old)) {
                $fallbacks = $board['cards'] === BoardConfig::DEFAULT_CARD_DIRECTORY ? ['cards'] : [];
                if ($old === self::OLD_DEFAULT_DIRECTORY && ($fallbacks === [] || !is_dir($rootPath . '/cards'))) {
                    $fallbacks = ['jira'];
                }
                $board['old'] = $fallbacks;
            }
            $boards[$index]['old'] = [];
            foreach ($board['old'] as $directory) {
                if (!isset($used[$directory])) {
                    $boards[$index]['old'][] = $directory;
                }
            }
        }

        return $boards;
    }

    private function directory(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && !str_contains($value, "\0") && !str_contains('/' . $value . '/', '/../')
            ? $value
            : null;
    }

    /** @return list<string> the files named like a card, links included */
    private function cardFiles(string $directory): array
    {
        $files = is_dir($directory) ? glob($directory . '/*.md') : [];

        return array_values(array_filter(
            $files === false ? [] : $files,
            static fn (string $file): bool => preg_match('/^[A-Za-z][A-Za-z0-9]*-[0-9]+\.md$/', basename($file)) === 1,
        ));
    }

    private function upgraded(string $file): ?string
    {
        if (is_link($file)) {
            return null;
        }
        $content = $this->read($file);
        $upgraded = CardUpgrade::upgrade($content, strtoupper(basename($file, '.md')));

        return $upgraded === $content ? null : $upgraded;
    }

    private function configWithoutRemovedKey(string $path): ?string
    {
        // Objects, not arrays: an empty object must not be written back as an empty list.
        $config = json_decode($this->read($path));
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

    private function ensureDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new IoException(sprintf('Refusing to use symlinked board directory: %s', $directory), path: $directory);
        }
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new IoException(sprintf('Could not create board directory: %s', $directory), path: $directory);
        }
    }

    private function write(string $path, string $content): void
    {
        $temporary = $path . '.migrate.' . bin2hex(random_bytes(6));
        $mode = fileperms($path);
        if (file_put_contents($temporary, $content) !== strlen($content)
            || ($mode !== false && !chmod($temporary, $mode & 0o777))
            || !rename($temporary, $path)
        ) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new IoException(sprintf('Could not write %s.', $path), path: $path);
        }
    }
}
