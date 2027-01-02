<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Migration\BoardMigration;

/**
 * Resolves the board root/configuration contract for embedding consumers.
 *
 * Resolution order matches the CLI contract: explicit config, conventional
 * todo/kanban.config.json, board metadata, then existing-card prefix inference.
 */
final readonly class BoardContextResolver
{
    private const string DEFAULT_CONFIG_FILE = 'todo/kanban.config.json';

    /** The configuration file of a board: the given one, else the first conventional one that exists. */
    public static function configPath(string $rootPath, ?string $configOption = null): ?string
    {
        if ($configOption !== null) {
            return is_file($configOption) ? $configOption : null;
        }
        foreach ([self::DEFAULT_CONFIG_FILE, 'kanban.config.json'] as $file) {
            if (is_file($rootPath . '/' . $file)) {
                return $rootPath . '/' . $file;
            }
        }

        return null;
    }

    public function resolve(
        string $defaultRootPath,
        ?string $rootOption = null,
        ?string $configOption = null,
        ?string $boardId = null,
    ): BoardContext {
        return $this->resolveWithProvenance($defaultRootPath, $rootOption, $configOption, $boardId)->context;
    }

    public function resolveWithProvenance(
        string $defaultRootPath,
        ?string $rootOption = null,
        ?string $configOption = null,
        ?string $boardId = null,
    ): BoardContextResolution {
        $resolution = $this->resolveOptionalWithProvenance($defaultRootPath, $rootOption, $configOption, $boardId);
        if ($resolution !== null) {
            return $resolution;
        }

        throw $this->missingProjectPrefix($rootOption ?? $defaultRootPath);
    }

    public function resolveOptional(
        string $defaultRootPath,
        ?string $rootOption = null,
        ?string $configOption = null,
        ?string $boardId = null,
    ): ?BoardContext {
        return $this->resolveOptionalWithProvenance($defaultRootPath, $rootOption, $configOption, $boardId)?->context;
    }

    public function resolveOptionalWithProvenance(
        string $defaultRootPath,
        ?string $rootOption = null,
        ?string $configOption = null,
        ?string $boardId = null,
    ): ?BoardContextResolution {
        $rootPath = $rootOption === '/' ? '/' : ($rootOption !== null ? rtrim($rootOption, '/') : $defaultRootPath);
        $resolvedConfig = $this->resolveConfigResolutionOrNull($rootPath, $configOption, $boardId);
        if ($resolvedConfig === null) {
            return null;
        }

        $config = $resolvedConfig['config'];

        return new BoardContextResolution(
            new BoardContext(
                $rootPath,
                $config,
                new MarkdownCardRepository($rootPath, $config),
            ),
            $resolvedConfig['mode'],
            $resolvedConfig['source_path'],
            $resolvedConfig['boards'],
        );
    }

    /**
     * @return array<string, BoardContext>
     */
    public function resolveAll(
        string $defaultRootPath,
        ?string $rootOption = null,
        ?string $configOption = null,
    ): array {
        $rootPath = $rootOption === '/' ? '/' : ($rootOption !== null ? rtrim($rootOption, '/') : $defaultRootPath);
        $configs = $this->resolveAllConfigs($rootPath, $configOption);

        $result = [];
        foreach ($configs as $key => $config) {
            $result[$key] = new BoardContext(
                $rootPath,
                $config,
                new MarkdownCardRepository($rootPath, $config),
            );
        }

        return $result;
    }

    /**
     * @return array<string, BoardConfig>
     */
    private function resolveAllConfigs(string $rootPath, ?string $configOption): array
    {
        (new BoardMigration())->assertCurrent($rootPath, $configOption);

        $configPath = $configOption ?? self::configPath($rootPath);
        if ($configPath !== null) {
            return BoardConfig::multiFromJsonFile($configPath)['boards'];
        }

        $single = $this->resolveConfig($rootPath, null, null);
        $key = $single->id ?? $single->projectPrefix;

        return [$key => $single];
    }

    private function resolveConfig(string $rootPath, ?string $configOption, ?string $boardId = null): BoardConfig
    {
        $config = $this->resolveConfigOrNull($rootPath, $configOption, $boardId);
        if ($config !== null) {
            return $config;
        }

        throw $this->missingProjectPrefix($rootPath);
    }

    private function resolveConfigOrNull(string $rootPath, ?string $configOption, ?string $boardId = null): ?BoardConfig
    {
        return $this->resolveConfigResolutionOrNull($rootPath, $configOption, $boardId)['config'] ?? null;
    }

    /**
     * @return array{config: BoardConfig, mode: BoardConfigurationMode, source_path: string|null, boards: non-empty-list<BoardListEntry>}|null
     */
    private function resolveConfigResolutionOrNull(
        string $rootPath,
        ?string $configOption,
        ?string $boardId = null,
    ): ?array {
        (new BoardMigration())->assertCurrent($rootPath, $configOption);

        $configPath = $configOption ?? self::configPath($rootPath);
        if ($configPath !== null) {
            $multi = BoardConfig::multiFromJsonFile($configPath);
            $default = BoardConfig::selectBoard($multi, null, $configPath);
            $selected = BoardConfig::selectBoard($multi, $boardId, $configPath);
            $boards = [];
            foreach ($multi['boards'] as $key => $board) {
                $key = (string) $key;
                $boards[] = new BoardListEntry($key, $board->title, $board->projectPrefix, $key === $default, $key === $selected);
            }

            return [
                'config' => $multi['boards'][$selected],
                'mode' => BoardConfigurationMode::JSON,
                'source_path' => $configPath,
                'boards' => $boards,
            ];
        }

        $metadataPaths = [
            $rootPath . '/todo/board.md',
            $rootPath . '/board.md',
        ];
        foreach ($metadataPaths as $metadataPath) {
            if (!is_file($metadataPath)) {
                continue;
            }

            $metadata = BoardMetadata::fromFile($metadataPath);
            if ($metadata->projectPrefix !== null) {
                return [
                    'config' => BoardConfig::default($metadata->projectPrefix),
                    'mode' => BoardConfigurationMode::METADATA,
                    'source_path' => $metadataPath,
                    'boards' => [$this->onlyBoard($metadata->projectPrefix)],
                ];
            }
        }

        $inferred = ProjectPrefixInference::infer($rootPath);
        if ($inferred !== null) {
            return [
                'config' => BoardConfig::default($inferred),
                'mode' => BoardConfigurationMode::INFERRED,
                'source_path' => null,
                'boards' => [$this->onlyBoard($inferred)],
            ];
        }

        return null;
    }

    private function missingProjectPrefix(string $rootPath): ConfigurationException
    {
        $message = sprintf(
            'Could not determine the project prefix. Create %s/%s with {"projectPrefix":"ABC"} (ABC is your own prefix), '
            . 'or name an existing configuration with --config=<path>.',
            rtrim($rootPath, '/'),
            self::DEFAULT_CONFIG_FILE,
        );
        if (basename($rootPath) === '.agent-loop') {
            $message .= ' In an Agent Loop project run: agent-loop setup scaffold --prefix=ABC';
        }

        return new ConfigurationException($message);
    }

    private function onlyBoard(string $projectPrefix): BoardListEntry
    {
        return new BoardListEntry($projectPrefix, null, $projectPrefix, true, true);
    }
}
