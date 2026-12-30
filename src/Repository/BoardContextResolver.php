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

        throw new ConfigurationException(
            'Could not determine the project prefix. Provide --config=<path>, '
            . 'add "- **Project prefix:** X" to todo/board.md or board.md, or add a '
            . 'kanban.config.json with a "projectPrefix" key.',
        );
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
     * Every configured board in the order of the configuration, with the one `$boardId` selects.
     *
     * @return non-empty-list<BoardListEntry>
     */
    public function boards(
        string $defaultRootPath,
        ?string $rootOption = null,
        ?string $configOption = null,
        ?string $boardId = null,
    ): array {
        $rootPath = $rootOption === '/' ? '/' : ($rootOption !== null ? rtrim($rootOption, '/') : $defaultRootPath);
        $configPath = $configOption ?? self::configPath($rootPath);
        if ($configPath === null) {
            $single = $this->resolveConfig($rootPath, null, $boardId);

            return [new BoardListEntry($single->id ?? $single->projectPrefix, $single->title, $single->projectPrefix, true, true)];
        }

        (new BoardMigration())->assertCurrent($rootPath, $configOption);
        $multi = BoardConfig::multiFromJsonFile($configPath);
        $default = BoardConfig::selectBoard($multi, null, $configPath);
        $selected = BoardConfig::selectBoard($multi, $boardId, $configPath);
        $entries = [];
        foreach ($multi['boards'] as $key => $config) {
            $key = (string) $key;
            $entries[] = new BoardListEntry($key, $config->title, $config->projectPrefix, $key === $default, $key === $selected);
        }

        return $entries;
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

        throw new ConfigurationException(
            'Could not determine the project prefix. Provide --config=<path>, '
            . 'add "- **Project prefix:** X" to todo/board.md or board.md, or add a '
            . 'kanban.config.json with a "projectPrefix" key.',
        );
    }

    private function resolveConfigOrNull(string $rootPath, ?string $configOption, ?string $boardId = null): ?BoardConfig
    {
        return $this->resolveConfigResolutionOrNull($rootPath, $configOption, $boardId)['config'] ?? null;
    }

    /**
     * @return array{config: BoardConfig, mode: BoardConfigurationMode, source_path: string|null}|null
     */
    private function resolveConfigResolutionOrNull(
        string $rootPath,
        ?string $configOption,
        ?string $boardId = null,
    ): ?array {
        (new BoardMigration())->assertCurrent($rootPath, $configOption);

        $configPath = $configOption ?? self::configPath($rootPath);
        if ($configPath !== null) {
            return [
                'config' => BoardConfig::fromJsonFile($configPath, $boardId),
                'mode' => BoardConfigurationMode::JSON,
                'source_path' => $configPath,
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
                ];
            }
        }

        $inferred = ProjectPrefixInference::infer($rootPath);
        if ($inferred !== null) {
            return [
                'config' => BoardConfig::default($inferred),
                'mode' => BoardConfigurationMode::INFERRED,
                'source_path' => null,
            ];
        }

        return null;
    }
}
