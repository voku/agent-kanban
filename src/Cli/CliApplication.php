<?php

declare(strict_types=1);

namespace voku\AgentKanban\Cli;

use Composer\InstalledVersions;
use DateTimeImmutable;
use Throwable;
use voku\AgentKanban\Board;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardIdGenerator;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Domain\CardStatus;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Exception\AgentKanbanException;
use voku\AgentKanban\Exception\ConfigurationException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\ExternalProviderException;
use voku\AgentKanban\Exception\NotFoundException;
use voku\AgentKanban\Exception\ValidationException;
use voku\AgentKanban\ExternalIssue\ExternalIssueAttachmentFile;
use voku\AgentKanban\ExternalIssue\ExternalIssueBoardUpdate;
use voku\AgentKanban\ExternalIssue\ExternalIssueBrief;
use voku\AgentKanban\ExternalIssue\ExternalIssueComparator;
use voku\AgentKanban\ExternalIssue\ExternalIssueContextProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueContextRenderer;
use voku\AgentKanban\ExternalIssue\ExternalIssueDetails;
use voku\AgentKanban\ExternalIssue\ExternalIssuePersistencePolicy;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueUpdateEntry;
use voku\AgentKanban\ExternalIssue\ExternalIssueUpdateOptions;
use voku\AgentKanban\ExternalIssue\ExternalIssueUpdateState;
use voku\AgentKanban\Migration\BoardMigration;
use voku\AgentKanban\Mutation\CardMutationService;
use voku\AgentKanban\Mutation\MutationResult;
use voku\AgentKanban\Query\BoardQueryService;
use voku\AgentKanban\Rendering\BoardRenderer;
use voku\AgentKanban\Rendering\JsonBoardRenderer;
use voku\AgentKanban\Rendering\RenderOptions;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentKanban\Repository\BoardMetadata;
use voku\AgentKanban\Verification\BoardVerificationContext;
use voku\AgentKanban\Verification\BoardVerifier;
use voku\AgentKanban\Verification\VerificationReport;

/**
 * The `agent-kanban` command-line entry point. Every command here is a thin
 * shell around the typed services (`BoardQueryService`, `BoardRenderer`,
 * `BoardVerifier`, `CardMutationService`, ...) — no business logic lives in
 * this class itself. See `docs/cli.md` for the full command reference,
 * option list, and exit-code table.
 *
 * @phpstan-import-type ParsedArgs from ArgvParser
 */
final class CliApplication
{
    public const int EXIT_OK = 0;

    public const int EXIT_USAGE_ERROR = 1;

    public const int EXIT_NOT_FOUND = 2;

    public const int EXIT_CONFLICT = 3;

    public const int EXIT_VERIFICATION_FAILED = 4;

    public const int EXIT_CONFIGURATION_ERROR = 5;

    public const int EXIT_EXTERNAL_PROVIDER_ERROR = 6;

    /** @var list<string> */
    private const array GLOBAL_OPTIONS = ['format', 'root', 'config', 'compact', 'board'];

    /** @var array<string, list<string>> */
    private const array COMMAND_OPTIONS = [
        'summary'       => [],
        'render'        => ['lanes', 'lane', 'domain', 'assignee', 'status', 'search', 'limit', 'fields', 'archived'],
        'verify'        => [],
        'next-pull'     => ['fields'],
        'lane'          => ['fields'],
        'external-sync' => ['provider-class', 'query'],
        'external-update' => ['provider-class', 'query', 'apply', 'import-missing', 'refresh-briefs', 'refresh-summaries', 'details-dir', 'actor'],
    ];

    /** @var array<string, list<string>> */
    private const array CARD_SUBCOMMAND_OPTIONS = [
        'show'    => ['fields'],
        'context' => ['provider-class', 'full', 'comment', 'attachment', 'output'],
        'create'  => ['title', 'lane', 'status', 'summary', 'next', 'validation', 'brief', 'dry-run', 'generate-id'],
        'update'  => [
            'title', 'status', 'domain', 'assignee', 'summary', 'next', 'validation',
            'priority', 'wave', 'brief', 'handoff', 'clear', 'dry-run', 'expected-revision',
        ],
        'move'    => ['to', 'actor', 'dry-run', 'expected-revision'],
        'claim'   => ['by', 'expires', 'move-to-doing', 'dry-run', 'expected-revision'],
        'release' => ['by', 'dry-run', 'expected-revision'],
        'archive' => ['dry-run', 'expected-revision', 'disposition', 'by'],
        'restore' => ['dry-run', 'expected-revision', 'by'],
    ];

    /** @var array<string, string> option of `card update` => card field, for the fields a card may have empty */
    private const array CLEARABLE_OPTIONS = [
        'domain' => 'domain', 'assignee' => 'assignee', 'summary' => 'summary', 'next' => 'nextAction',
        'validation' => 'validation', 'priority' => 'priority', 'wave' => 'wave', 'brief' => 'taskBrief',
        'handoff' => 'handoffNotes',
    ];

    /**
     * @param array<string, string> $providerClasses external system name (as in `External issue: <system>:<key>`) =>
     *                                               provider class the embedding host ships; `--provider-class`
     *                                               overrides it. This package itself ships none.
     * @param ExternalIssuePersistencePolicy|null $persistencePolicy the embedding host's decision whether tracker
     *                                                               content may be written into files; null writes
     *                                                               as without a host
     */
    public function __construct(
        private readonly string $defaultRootPath,
        private readonly BoardContextFactory $contextFactory = new BoardContextFactory(),
        private readonly array $providerClasses = [],
        private readonly ?ExternalIssuePersistencePolicy $persistencePolicy = null,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $tokens = array_slice($argv, 1);

        if ($tokens === [] || $tokens[0] === 'help' || in_array('--help', $tokens, true) || in_array('-h', $tokens, true)) {
            $this->printHelp();

            return self::EXIT_OK;
        }

        if ($tokens === ['--version']) {
            echo 'agent-kanban ' . (InstalledVersions::getPrettyVersion('voku/agent-kanban') ?? 'unknown') . "\n";

            return self::EXIT_OK;
        }

        $output = null;

        try {
            // Inside the boundary on purpose: ArgvParser rejects malformed
            // tokens by throwing, and those rejections have to be reported
            // through reportError() like any other, not escape as a fatal.
            $parsed = ArgvParser::parse($tokens);
            $positional = $parsed['positional'];
            $command = $positional[0] ?? '';

            $output = OutputOptions::fromArgs($parsed);
            if ($command === 'migrate') {
                return $this->cmdMigrate($parsed, $output);
            }
            if ($command !== 'card' && !array_key_exists($command, self::COMMAND_OPTIONS)) {
                return $this->cmdUnknown($command);
            }
            $boardId = ArgvParser::stringOption($parsed, 'board');
            $context = $this->contextFactory->create(
                $this->defaultRootPath,
                ArgvParser::stringOption($parsed, 'root'),
                ArgvParser::stringOption($parsed, 'config'),
                $boardId,
            );

            if (array_key_exists($command, self::COMMAND_OPTIONS)) {
                $this->assertAllowedOptions($parsed, self::COMMAND_OPTIONS[$command], $command);
            }

            return match ($command) {
                'summary'       => $this->cmdSummary($context, $output),
                'render'        => $this->cmdRender($context, $parsed, $output),
                'verify'        => $this->cmdVerifyAll($parsed, $boardId, $context, $output),
                'next-pull'     => $this->cmdNextPull($context, $output),
                'lane'          => $this->cmdLane($context, $positional[1] ?? '', $output),
                'card'          => $this->cmdCard($context, $positional, $parsed, $output),
                'external-sync' => $this->cmdExternalSync($context, $parsed, $output),
                'external-update' => $this->cmdExternalUpdate($context, $parsed, $output),
            };
        } catch (AgentKanbanException $exception) {
            return $this->reportError($exception, $output ?? OutputOptions::errorFallbackFromTokens($tokens));
        }
    }

    /**
     * Runs before any board is resolved: a board that needs this command cannot be.
     *
     * @param ParsedArgs $parsed
     */
    private function cmdMigrate(array $parsed, OutputOptions $output): int
    {
        $this->assertAllowedOptions($parsed, ['check'], 'migrate');
        if (isset($parsed['options']['board'])) {
            throw new ValidationException('Option --board is not valid for "migrate": it always migrates every board of the configuration.');
        }
        $root = ArgvParser::stringOption($parsed, 'root');
        $root = $root === null ? $this->defaultRootPath : ($root === '/' ? '/' : rtrim($root, '/'));
        $config = ArgvParser::stringOption($parsed, 'config');
        if ($config !== null && !is_file($config)) {
            throw new ConfigurationException(sprintf('Config file not found: %s', $config), configPath: $config);
        }
        $check = ArgvParser::boolOption($parsed, 'check');
        $migration = new BoardMigration();
        $plan = $check ? $migration->plan($root, $config) : $migration->apply($root, $config);

        if ($output->isJson()) {
            echo (new JsonBoardRenderer())->encode([
                'schemaVersion' => JsonBoardRenderer::SCHEMA_VERSION,
                'type' => 'board-migration',
                'generatedAt' => (new DateTimeImmutable())->format('Y-m-d\TH:i:sP'),
                'applied' => !$check && $plan->isNeeded(),
                ...$plan->toArray(),
            ], $output->compact);
        } else {
            foreach ($plan->steps as $step) {
                echo $this->sanitizeForOutput(sprintf('%s: %s%s (%s)', $step->kind, $step->path, $step->to === null ? '' : ' -> ' . $step->to, $step->reason)) . "\n";
            }
            foreach ($plan->conflicts as $conflict) {
                echo 'CONFLICT: ' . $this->sanitizeForOutput($conflict) . "\n";
            }
            echo match (true) {
                !$plan->isNeeded() => "The board is current; nothing to migrate.\n",
                $check => "Nothing was changed. Run the command without --check to migrate the board.\n",
                default => "The board was migrated. Review the changed files and commit them.\n",
            };
        }

        return $check && $plan->isNeeded() ? self::EXIT_VERIFICATION_FAILED : self::EXIT_OK;
    }

    private function cmdUnknown(string $command): int
    {
        fwrite(STDERR, sprintf("Unknown command: \"%s\". Run \"agent-kanban help\" for usage.\n", $command));

        return self::EXIT_USAGE_ERROR;
    }

    private function cmdSummary(BoardContext $context, OutputOptions $output): int
    {
        $board = $this->loadBoard($context);
        $renderer = new BoardRenderer();
        $json = new JsonBoardRenderer();

        echo match ($output->format) {
            OutputFormat::Json               => $json->encode($json->summaryToArray($board, $context->boards), $output->compact),
            OutputFormat::Markdown, OutputFormat::Text => $renderer->renderSummary($board) . "\n" . $renderer->renderWipHealth($board) . "\n",
        };

        return self::EXIT_OK;
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cmdRender(BoardContext $context, array $parsed, OutputOptions $output): int
    {
        $board = $this->loadBoard($context);
        $options = new RenderOptions(
            lanes: $this->parseLaneList(ArgvParser::stringOption($parsed, 'lanes') ?? ArgvParser::stringOption($parsed, 'lane')),
            domain: ArgvParser::stringOption($parsed, 'domain'),
            assignee: ArgvParser::stringOption($parsed, 'assignee'),
            status: ArgvParser::stringOption($parsed, 'status'),
            search: ArgvParser::stringOption($parsed, 'search'),
            limit: ArgvParser::intOption($parsed, 'limit', 0),
        );

        $renderer = new BoardRenderer();

        if (ArgvParser::boolOption($parsed, 'archived')) {
            if ($context->config->archiveDirectory === null) {
                throw new ConfigurationException('No archiveDirectory is configured for this board.');
            }
            $cards = $renderer->filterCards($context->repository->loadArchived(), $options);
            if ($options->lanes !== []) {
                $cards = array_values(array_filter($cards, static fn (Card $card): bool => in_array($card->lane->toString(), $options->lanes, true)));
            }
            $shown = $options->limit > 0 ? array_slice($cards, 0, $options->limit) : $cards;
            if ($output->isJson()) {
                $json = new JsonBoardRenderer();
                echo $json->encode($json->archivedCardsToEnvelope($shown, $output->fields), $output->compact);
            } else {
                echo $renderer->renderArchived($shown, count($cards), $options);
            }

            return self::EXIT_OK;
        }

        if ($output->isJson()) {
            $query = new BoardQueryService($board);
            $lanes = $options->lanes === [] ? $board->config->lanes : $options->lanes;

            $cards = [];
            foreach ($lanes as $lane) {
                $laneCards = $renderer->filterCards($query->byLane($lane), $options);
                $cards = array_merge($cards, $options->limit > 0 ? array_slice($laneCards, 0, $options->limit) : $laneCards);
            }

            $json = new JsonBoardRenderer();
            echo $json->encode($json->cardsToEnvelope($cards, $output->fields), $output->compact);

            return self::EXIT_OK;
        }

        echo $renderer->renderFiltered($board, $options);

        return self::EXIT_OK;
    }

    /**
     * Verifying only the default board reported success over a fraction of the
     * configured scope: a repository with three boards got one green line and
     * two unchecked card directories. Unless a board is named explicitly, every
     * configured board is verified and the worst exit code wins.
     *
     * @param array{options: array<string, string|bool>, positional: list<string>} $parsed
     */
    private function cmdVerifyAll(array $parsed, ?string $boardId, BoardContext $context, OutputOptions $output): int
    {
        if ($boardId !== null) {
            return $this->cmdVerify($context, $output);
        }

        $contexts = $this->contextFactory->createAll(
            $this->defaultRootPath,
            ArgvParser::stringOption($parsed, 'root'),
            ArgvParser::stringOption($parsed, 'config'),
        );
        if (count($contexts) <= 1) {
            return $this->cmdVerify($context, $output);
        }

        if ($output->isJson()) {
            $allViolations = [];
            foreach ($contexts as $boardContext) {
                $report = $this->runVerification($boardContext);
                foreach ($report->violations as $violation) {
                    $allViolations[] = $violation;
                }
            }
            $combinedReport = new VerificationReport($allViolations);
            $json = new JsonBoardRenderer();
            echo $json->encode($json->verificationReportToArray($combinedReport), $output->compact);

            return $combinedReport->isValid() ? self::EXIT_OK : self::EXIT_VERIFICATION_FAILED;
        }

        $exit = self::EXIT_OK;
        foreach ($contexts as $id => $boardContext) {
            echo 'Board "' . $id . '":' . "\n";
            $boardExit = $this->cmdVerify($boardContext, $output);
            if ($boardExit !== self::EXIT_OK) {
                $exit = $boardExit;
            }
        }

        return $exit;
    }

    private function runVerification(BoardContext $context): VerificationReport
    {
        $lenient = $context->repository->loadAllLenient();
        $board = new Board($context->config, $lenient->cards, $context->repository->resolveCardDirectory() ?? $context->config->cardDirectory);
        $verificationContext = $this->buildVerificationContext($context);

        return (new BoardVerifier())->verify($board, $lenient->failures, $verificationContext);
    }

    private function cmdVerify(BoardContext $context, OutputOptions $output): int
    {
        $report = $this->runVerification($context);

        if ($output->isJson()) {
            $json = new JsonBoardRenderer();
            echo $json->encode($json->verificationReportToArray($report), $output->compact);
        } else {
            if ($report->isValid()) {
                echo "Board verification passed.\n";
            } else {
                fwrite(STDERR, "Board verification failed.\n");
            }

            foreach ($report->violations as $violation) {
                $line = sprintf('[%s] %s: %s', strtoupper($violation->severity->value), $violation->code->value, $violation->message);
                fwrite($violation->severity->value === 'error' ? STDERR : STDOUT, $line . "\n");
            }
        }

        return $report->isValid() ? self::EXIT_OK : self::EXIT_VERIFICATION_FAILED;
    }

    private function cmdNextPull(BoardContext $context, OutputOptions $output): int
    {
        $board = $this->loadBoard($context);
        $candidates = (new BoardQueryService($board))->nextPullCandidates();

        if ($output->isJson()) {
            $json = new JsonBoardRenderer();
            echo $json->encode($json->cardsToEnvelope($candidates, $output->fields), $output->compact);

            return self::EXIT_OK;
        }

        echo (new BoardRenderer())->renderNextPullCandidates($board) . "\n";

        return self::EXIT_OK;
    }

    private function cmdLane(BoardContext $context, string $laneName, OutputOptions $output): int
    {
        if ($laneName === '') {
            fwrite(STDERR, "Usage: agent-kanban lane <LANE>\n");

            return self::EXIT_USAGE_ERROR;
        }

        $board = $this->loadBoard($context);
        $lane = Lane::fromString($laneName);
        if (!$context->config->supportsLane($lane)) {
            throw new ValidationException(
                sprintf('Unknown lane "%s". Configured lanes: %s.', $lane, implode(', ', $context->config->lanes)),
                field: 'lane',
            );
        }

        $cards = (new BoardQueryService($board))->byLane($lane);

        if ($output->isJson()) {
            $json = new JsonBoardRenderer();
            echo $json->encode($json->cardsToEnvelope($cards, $output->fields), $output->compact);

            return self::EXIT_OK;
        }

        echo (new BoardRenderer())->renderLane($board, $lane) . "\n";

        return self::EXIT_OK;
    }

    /**
     * Uses the board's Git worktree, not the caller's current directory.
     * Detached HEAD, missing Git, and non-repositories keep random-only IDs.
     */
    private function gitBranchName(string $rootPath): ?string
    {
        [$exitCode, $stdout] = $this->runGit($rootPath, ['symbolic-ref', '--quiet', '--short', 'HEAD']);
        $branch = trim($stdout);

        return $exitCode !== 0 || $branch === '' ? null : $branch;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string} exit code (-1 when Git could not be started) and STDOUT
     */
    private function runGit(string $directory, array $arguments): array
    {
        $environment = getenv();

        // Git hooks and automation may export another repository's location.
        // Keep PATH/HOME and other process settings, but never inherit Git's
        // repository selection or injected config into this board-root lookup.
        foreach (array_keys($environment) as $key) {
            if (in_array($key, [
                'GIT_DIR', 'GIT_WORK_TREE', 'GIT_COMMON_DIR', 'GIT_INDEX_FILE',
                'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES',
                'GIT_NAMESPACE', 'GIT_CEILING_DIRECTORIES', 'GIT_CONFIG',
                'GIT_CONFIG_PARAMETERS', 'GIT_CONFIG_COUNT',
            ], true) || str_starts_with($key, 'GIT_CONFIG_KEY_') || str_starts_with($key, 'GIT_CONFIG_VALUE_')) {
                unset($environment[$key]);
            }
        }

        $pipes = [];
        $process = @proc_open(
            ['git', '-C', $directory, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: $environment,
        );

        if (!is_resource($process)) {
            return [-1, ''];
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout];
    }

    /**
     * @param list<string> $positional
     * @param ParsedArgs $parsed
     */
    private function cmdCard(BoardContext $context, array $positional, array $parsed, OutputOptions $output): int
    {
        $subcommand = $positional[1] ?? '';
        $cardIdValue = $positional[2] ?? '';
        $generateId = $subcommand === 'create'
            && (!isset($positional[2]) || ArgvParser::boolOption($parsed, 'generate-id'));

        if ($generateId) {
            if (isset($positional[2])) {
                fwrite(STDERR, "card create takes either an explicit <ID> or --generate-id, not both.\n");

                return self::EXIT_USAGE_ERROR;
            }
            $cardIdValue = (new CardIdGenerator())
                ->generate(
                    $context->config->projectPrefix,
                    $context->repository->isIdentityOccupied(...),
                    $this->gitBranchName($context->rootPath),
                )
                ->toString();
        }

        if ($subcommand === '' || $cardIdValue === '') {
            fwrite(STDERR, "Usage: agent-kanban card <show|context|create|update|move|claim|release|archive|restore> <ID> [options]\n");

            return self::EXIT_USAGE_ERROR;
        }

        if (array_key_exists($subcommand, self::CARD_SUBCOMMAND_OPTIONS)) {
            $this->assertAllowedOptions($parsed, self::CARD_SUBCOMMAND_OPTIONS[$subcommand], 'card ' . $subcommand);
        }

        $id = CardId::fromString($cardIdValue);
        $dryRun = ArgvParser::boolOption($parsed, 'dry-run');
        $expectedRevisionValue = ArgvParser::stringOption($parsed, 'expected-revision');
        $expectedRevision = $expectedRevisionValue !== null ? CardRevision::fromHex($expectedRevisionValue) : null;

        return match ($subcommand) {
            'show'    => $this->cardShow($context, $id, $output),
            'context' => $this->cardContext($context, $id, $parsed, $output),
            'create'  => $this->cardCreate($context, $id, $parsed, $dryRun, $output),
            'update'  => $this->cardUpdate($context, $id, $parsed, $expectedRevision, $dryRun, $output),
            'move'    => $this->cardMove($context, $id, $parsed, $expectedRevision, $dryRun, $output),
            'claim'   => $this->cardClaim($context, $id, $parsed, $expectedRevision, $dryRun, $output),
            'release' => $this->cardRelease($context, $id, $parsed, $expectedRevision, $dryRun, $output),
            'archive' => $this->cardArchive($context, $id, $parsed, $expectedRevision, $dryRun, $output),
            'restore' => $this->cardRestore($context, $id, $parsed, $expectedRevision, $dryRun, $output),
            default   => $this->cmdUnknown('card ' . $subcommand),
        };
    }

    private function cardShow(BoardContext $context, CardId $id, OutputOptions $output): int
    {
        $card = $context->repository->load($id);

        if ($output->isJson()) {
            $json = new JsonBoardRenderer();
            echo $json->encode($json->cardToEnvelope($card, $output->fields), $output->compact);

            return self::EXIT_OK;
        }

        echo (new BoardRenderer())->renderCard($card) . "\n";

        return self::EXIT_OK;
    }

    /**
     * Reads the external issue a card points at, on demand and read-only: nothing is written to the board.
     *
     * @param ParsedArgs $parsed
     */
    private function cardContext(BoardContext $context, CardId $id, array $parsed, OutputOptions $output): int
    {
        $full = ArgvParser::boolOption($parsed, 'full');
        $commentId = ArgvParser::stringOption($parsed, 'comment');
        $attachmentId = ArgvParser::stringOption($parsed, 'attachment');
        $outputPath = ArgvParser::stringOption($parsed, 'output');
        if (($full ? 1 : 0) + ($commentId !== null ? 1 : 0) + ($attachmentId !== null ? 1 : 0) > 1) {
            throw new ValidationException('Use only one of --full, --comment and --attachment.', cardId: $id->toString());
        }
        if (($attachmentId === null) !== ($outputPath === null)) {
            throw new ValidationException('--attachment=<id> and --output=<new file> belong together.', field: 'output', cardId: $id->toString());
        }
        if ($outputPath !== null) {
            $this->assertOutsideBoard($context, $outputPath);
        }

        $card = $context->repository->load($id);
        $reference = $card->externalIssue;
        $providerClass = $this->providerClass($parsed, $reference->system ?? $context->config->externalIssueSystem, 'card context');
        if (!is_subclass_of($providerClass, ExternalIssueContextProvider::class)) {
            throw new ConfigurationException(sprintf('Class "%s" does not implement ExternalIssueContextProvider.', $providerClass));
        }
        $provider = $this->callProvider($providerClass, static fn (): ExternalIssueContextProvider => new $providerClass());
        $system = $provider->systemName();
        if ($reference !== null && $reference->system !== $system) {
            throw new ConfigurationException(sprintf('Card %s points at "%s", but the provider reads "%s".', $id, $reference->toString(), $system));
        }

        $issue = $this->callProvider($system, static fn () => $provider->issueContext($reference->key ?? $id->toString()));
        $renderer = new ExternalIssueContextRenderer();

        if ($attachmentId !== null && $outputPath !== null) {
            $attachment = $issue->attachment($attachmentId)
                ?? throw new NotFoundException(sprintf('Issue %s has no attachment "%s".', $issue->key, $attachmentId), cardId: $id->toString());
            $this->assertPersistenceAllows($system, $issue->key, $outputPath, $id);
            $file = $this->callProvider($system, static fn () => ExternalIssueAttachmentFile::fetch($provider, $issue->key, $attachment));
            // The tracker took its time; a directory replaced meanwhile must not redirect the file.
            $this->assertOutsideBoard($context, $outputPath);
            $this->assertPersistenceAllows($system, $issue->key, $outputPath, $id);
            $file->writeTo($outputPath);
            if ($output->isJson()) {
                echo $this->contextEnvelope('external-issue-attachment', [
                    'card'     => $id->toString(),
                    'id'       => $attachment->id,
                    'url'      => $attachment->url,
                    'mimeType' => $file->mimeType,
                    'size'     => strlen($file->bytes),
                    'path'     => $outputPath,
                ], $output);
            } else {
                echo sprintf("%s (%s, %d bytes)\n", $outputPath, $file->mimeType, strlen($file->bytes));
            }

            return self::EXIT_OK;
        }

        if ($commentId !== null) {
            $comment = $issue->comment($commentId)
                ?? throw new NotFoundException(sprintf('Issue %s has no readable comment "%s".', $issue->key, $commentId), cardId: $id->toString());
            echo $output->isJson()
                ? $this->contextEnvelope('external-issue-comment', [
                    'card'    => $id->toString(),
                    'trust'   => ExternalIssueContextRenderer::UNTRUSTED_NOTICE,
                    'comment' => $renderer->commentToArray($comment),
                ], $output)
                : ExternalIssueContextRenderer::UNTRUSTED_NOTICE . "\n" . $renderer->renderComment($comment) . "\n";

            return self::EXIT_OK;
        }

        echo $output->isJson()
            ? $this->contextEnvelope('external-issue-context', ['card' => $id->toString(), 'issue' => $renderer->toArray($issue, $full)], $output)
            : $renderer->renderText($issue, $full);

        return self::EXIT_OK;
    }

    /** @param array<string, mixed> $data */
    private function contextEnvelope(string $type, array $data, OutputOptions $output): string
    {
        // JSON cannot carry the malformed UTF-8 a provider may hand over.
        array_walk_recursive($data, static function (mixed &$value): void {
            $value = is_string($value) ? mb_scrub($value, 'UTF-8') : $value;
        });

        return (new JsonBoardRenderer())->encode([
            'schemaVersion' => JsonBoardRenderer::SCHEMA_VERSION,
            'type'          => $type,
            'generatedAt'   => (new DateTimeImmutable())->format('Y-m-d\TH:i:sP'),
            ...$data,
        ], $output->compact);
    }

    /** The host's persistence policy for one attachment file; the path is resolved, so no link hides where it lands. */
    private function assertPersistenceAllows(string $system, string $key, string $outputPath, CardId $id): void
    {
        if ($this->persistencePolicy === null) {
            return;
        }
        $directory = realpath(dirname($outputPath));
        if ($directory === false) {
            throw new ValidationException(sprintf('Output directory does not exist: %s', dirname($outputPath)), field: 'output');
        }
        $refusal = $this->persistencePolicy->localCopyRefusal($system, $key, $directory . '/' . basename($outputPath));
        if ($refusal !== null) {
            throw new ValidationException($refusal, field: 'output', cardId: $id->toString());
        }
    }

    /** A file from the tracker may be less public than the board: never next to the cards, never where Git would add it. */
    private function assertOutsideBoard(BoardContext $context, string $outputPath): void
    {
        $directory = realpath(dirname($outputPath));
        if ($directory === false) {
            throw new ValidationException(sprintf('Output directory does not exist: %s', dirname($outputPath)), field: 'output');
        }
        $this->assertPrivateLocation($context, $directory, basename($outputPath));
    }

    /** @param string $directory the resolved directory, so that no symbolic link hides where a file lands */
    private function assertPrivateLocation(BoardContext $context, string $directory, string $file): void
    {
        foreach ([$context->config->cardDirectory, $context->config->archiveDirectory] as $boardDirectory) {
            $boardPath = $boardDirectory === null ? false : realpath($context->rootPath . '/' . $boardDirectory);
            if ($boardPath !== false && str_starts_with($directory . '/', $boardPath . '/')) {
                throw new ValidationException('The output must not be inside the board\'s card or archive directory.', field: 'output');
            }
        }

        // Git must say that the file is ignored. Any other answer, also a failure, counts as "would be added".
        if ($this->isInsideWorkTree($directory) && $this->runGit(is_dir($directory) ? $directory : dirname($directory), ['check-ignore', '--quiet', '--', $directory . '/' . $file])[0] !== 0) {
            throw new ValidationException('The output must be outside the repository or ignored by Git.', field: 'output');
        }
    }

    private function isInsideWorkTree(string $directory): bool
    {
        for ($parent = $directory; ; $parent = dirname($parent)) {
            if (file_exists($parent . '/.git')) {
                return true;
            }
            if ($parent === dirname($parent)) {
                return false;
            }
        }
    }

    /**
     * @param ParsedArgs $parsed
     *
     * @return class-string
     */
    private function providerClass(array $parsed, ?string $system, string $command): string
    {
        $providerClass = ArgvParser::stringOption($parsed, 'provider-class') ?? ($system === null ? null : $this->providerClasses[$system] ?? null);
        if ($providerClass === null) {
            throw new ConfigurationException(sprintf(
                '%s requires --provider-class=<Fully\\Qualified\\ClassName>%s.',
                $command,
                $system === null ? '' : sprintf('; no provider is built in for "%s"', $system),
            ));
        }
        if (!class_exists($providerClass)) {
            throw new ConfigurationException(sprintf('Class "%s" does not exist or is not autoloadable.', $providerClass));
        }

        return $providerClass;
    }

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function callProvider(string $providerName, callable $call): mixed
    {
        try {
            return $call();
        } catch (AgentKanbanException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new ExternalProviderException($exception->getMessage(), $providerName);
        }
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardCreate(BoardContext $context, CardId $id, array $parsed, bool $dryRun, OutputOptions $output): int
    {
        $laneValue = ArgvParser::stringOption($parsed, 'lane', 'BACKLOG') ?? 'BACKLOG';
        $statusValue = ArgvParser::stringOption($parsed, 'status', '') ?? '';
        $title = ArgvParser::stringOption($parsed, 'title', '') ?? '';
        $summary = ArgvParser::stringOption($parsed, 'summary', '') ?? '';
        $nextAction = ArgvParser::stringOption($parsed, 'next', '') ?? '';
        $validation = ArgvParser::stringOption($parsed, 'validation', '') ?? '';
        $taskBrief = ArgvParser::stringOption($parsed, 'brief', '') ?? '';

        $service = $this->mutationService($context);
        $result = $service->create(
            id: $id,
            lane: Lane::fromString($laneValue),
            status: CardStatus::fromString($statusValue),
            title: $title,
            summary: $summary,
            dryRun: $dryRun,
            taskBrief: $taskBrief,
            nextAction: $nextAction,
            validation: $validation,
        );

        return $this->reportMutation($result, $output);
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardUpdate(BoardContext $context, CardId $id, array $parsed, ?CardRevision $expectedRevision, bool $dryRun, OutputOptions $output): int
    {
        $statusValue = ArgvParser::stringOption($parsed, 'status');
        $service = $this->mutationService($context);
        $result = $service->update(
            $id,
            title: ArgvParser::stringOption($parsed, 'title'),
            status: $statusValue !== null ? CardStatus::fromString($statusValue) : null,
            domain: ArgvParser::stringOption($parsed, 'domain'),
            assignee: ArgvParser::stringOption($parsed, 'assignee'),
            summary: ArgvParser::stringOption($parsed, 'summary'),
            nextAction: ArgvParser::stringOption($parsed, 'next'),
            validation: ArgvParser::stringOption($parsed, 'validation'),
            priority: ArgvParser::intOptionOrNull($parsed, 'priority'),
            wave: ArgvParser::stringOption($parsed, 'wave'),
            taskBrief: ArgvParser::stringOption($parsed, 'brief'),
            handoffNotes: ArgvParser::stringOption($parsed, 'handoff'),
            expectedRevision: $expectedRevision,
            dryRun: $dryRun,
            clear: $this->fieldsToClear($parsed, $id),
        );

        return $this->reportMutation($result, $output);
    }

    /**
     * `--clear=next,priority` names the fields as the options that set them.
     *
     * @param ParsedArgs $parsed
     *
     * @return list<string>
     */
    private function fieldsToClear(array $parsed, CardId $id): array
    {
        $names = ArgvParser::stringOption($parsed, 'clear');
        if ($names === null) {
            return [];
        }
        $fields = [];
        foreach (array_map(trim(...), explode(',', $names)) as $name) {
            $fields[] = self::CLEARABLE_OPTIONS[$name] ?? throw new ValidationException(
                sprintf('--clear cannot empty "%s". It takes: %s.', $name, implode(', ', array_keys(self::CLEARABLE_OPTIONS))),
                field: 'clear',
                cardId: $id->toString(),
            );
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardMove(BoardContext $context, CardId $id, array $parsed, ?CardRevision $expectedRevision, bool $dryRun, OutputOptions $output): int
    {
        $to = ArgvParser::stringOption($parsed, 'to');
        if ($to === null) {
            throw new ValidationException('card move requires --to=<LANE>.', field: 'to', cardId: $id->toString());
        }

        $service = $this->mutationService($context);
        $result = $service->move($id, Lane::fromString($to), ArgvParser::stringOption($parsed, 'actor'), $expectedRevision, $dryRun);

        return $this->reportMutation($result, $output);
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardClaim(BoardContext $context, CardId $id, array $parsed, ?CardRevision $expectedRevision, bool $dryRun, OutputOptions $output): int
    {
        $actor = ArgvParser::stringOption($parsed, 'by');
        if ($actor === null) {
            throw new ValidationException('card claim requires --by with an actor value.', field: 'by', cardId: $id->toString());
        }

        $expiresValue = ArgvParser::stringOption($parsed, 'expires');
        $expiresAt = $expiresValue !== null ? new DateTimeImmutable($expiresValue) : null;

        $service = $this->mutationService($context);
        $result = $service->claim(
            $id,
            $actor,
            $expiresAt,
            ArgvParser::boolOption($parsed, 'move-to-doing'),
            $expectedRevision,
            $dryRun,
        );

        return $this->reportMutation($result, $output);
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardRelease(BoardContext $context, CardId $id, array $parsed, ?CardRevision $expectedRevision, bool $dryRun, OutputOptions $output): int
    {
        $actor = ArgvParser::stringOption($parsed, 'by');
        if ($actor === null) {
            throw new ValidationException('card release requires --by with an actor value.', field: 'by', cardId: $id->toString());
        }

        $service = $this->mutationService($context);
        $result = $service->release($id, $actor, $expectedRevision, $dryRun);

        return $this->reportMutation($result, $output);
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardArchive(BoardContext $context, CardId $id, array $parsed, ?CardRevision $expectedRevision, bool $dryRun, OutputOptions $output): int
    {
        $dispositionValue = ArgvParser::stringOption($parsed, 'disposition');
        $disposition = $dispositionValue === null ? null : ArchiveDisposition::fromString($dispositionValue);
        $service = $this->mutationService($context);
        $result = $service->archive($id, $expectedRevision, $dryRun, $disposition, ArgvParser::stringOption($parsed, 'by'));

        return $this->reportMutation($result, $output);
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cardRestore(BoardContext $context, CardId $id, array $parsed, ?CardRevision $expectedRevision, bool $dryRun, OutputOptions $output): int
    {
        $service = $this->mutationService($context);
        $result = $service->restore($id, $expectedRevision, $dryRun, ArgvParser::stringOption($parsed, 'by'));

        return $this->reportMutation($result, $output);
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cmdExternalSync(BoardContext $context, array $parsed, OutputOptions $output): int
    {
        $providerClass = $this->providerClass($parsed, $context->config->externalIssueSystem, 'external-sync');
        if (!is_subclass_of($providerClass, ExternalIssueProvider::class)) {
            throw new ConfigurationException(sprintf('Class "%s" does not implement ExternalIssueProvider.', $providerClass));
        }

        $provider = new $providerClass();

        $query = ArgvParser::stringOption($parsed, 'query', '') ?? '';

        try {
            $issues = $provider->fetchActiveIssues($query);
        } catch (Throwable $exception) {
            throw new ExternalProviderException($exception->getMessage(), $provider->systemName());
        }

        $board = $this->loadBoard($context);
        $drift = (new ExternalIssueComparator())->compare($board->cards, $issues, $context->config, $provider->systemName());

        if ($output->isJson()) {
            $entries = array_map(static fn ($entry): array => $entry->toArray(), $drift->entries);
            echo (new JsonBoardRenderer())->encode([
                'schemaVersion' => JsonBoardRenderer::SCHEMA_VERSION,
                'type'          => 'external-issue-drift',
                'generatedAt'   => (new DateTimeImmutable())->format('Y-m-d\TH:i:sP'),
                'system'        => $provider->systemName(),
                'count'         => count($entries),
                'entries'       => $entries,
            ], $output->compact);

            return self::EXIT_OK;
        }

        if ($drift->isEmpty()) {
            echo 'No drift detected between local cards and ' . $provider->systemName() . ".\n";

            return self::EXIT_OK;
        }

        foreach ($drift->entries as $entry) {
            echo sprintf(
                "[%s] %s%s: %s -> %s\n",
                $entry->kind->value,
                $entry->externalKey,
                $entry->cardId !== null ? ' (' . $entry->cardId . ')' : '',
                $entry->localValue ?? '-',
                $entry->remoteValue ?? '-',
            );
        }

        return self::EXIT_OK;
    }

    /**
     * @param ParsedArgs $parsed
     */
    private function cmdExternalUpdate(BoardContext $context, array $parsed, OutputOptions $output): int
    {
        $options = new ExternalIssueUpdateOptions(
            apply: ArgvParser::boolOption($parsed, 'apply'),
            importMissing: ArgvParser::boolOption($parsed, 'import-missing'),
            refreshBriefs: ArgvParser::boolOption($parsed, 'refresh-briefs'),
            refreshSummaries: ArgvParser::boolOption($parsed, 'refresh-summaries'),
            actor: ArgvParser::stringOption($parsed, 'actor', 'external-update') ?? 'external-update',
        );
        $readsDetails = $options->importMissing || $options->refreshBriefs;
        $detailsDirectory = ArgvParser::stringOption($parsed, 'details-dir');
        if ($detailsDirectory !== null) {
            if (!$readsDetails) {
                throw new ValidationException('--details-dir requires --import-missing or --refresh-briefs.', field: 'details-dir');
            }
            $detailsDirectory = rtrim($detailsDirectory, '/');
            $parent = realpath(dirname($detailsDirectory));
            $resolved = realpath($detailsDirectory);
            if ($parent === false || ($resolved === false && is_link($detailsDirectory))) {
                throw new ValidationException(sprintf('Directory does not exist: %s', dirname($detailsDirectory)), field: 'details-dir');
            }
            $this->assertPrivateLocation($context, $resolved === false ? $parent . '/' . basename($detailsDirectory) : $resolved, 'attachment');
            if ($options->apply && !is_dir($detailsDirectory) && !mkdir($detailsDirectory, 0o700) && !is_dir($detailsDirectory)) {
                throw new ConfigurationException(sprintf('Could not create directory %s.', $detailsDirectory));
            }
        }

        $providerClass = $this->providerClass($parsed, $context->config->externalIssueSystem, 'external-update');
        if (!is_subclass_of($providerClass, ExternalIssueProvider::class)) {
            throw new ConfigurationException(sprintf('Class "%s" does not implement ExternalIssueProvider.', $providerClass));
        }
        if ($readsDetails && !is_subclass_of($providerClass, ExternalIssueContextProvider::class)) {
            throw new ConfigurationException(sprintf('Class "%s" does not implement ExternalIssueContextProvider, which --import-missing and --refresh-briefs need.', $providerClass));
        }
        $provider = $this->callProvider($providerClass, static fn (): ExternalIssueProvider => new $providerClass());
        $system = $provider->systemName();
        $issues = $this->callProvider($system, static fn (): array => $provider->fetchActiveIssues(ArgvParser::stringOption($parsed, 'query', '') ?? ''));

        $entries = (new ExternalIssueBoardUpdate($context->config, $this->mutationService($context), persistence: $this->persistencePolicy, boardRoot: realpath($context->rootPath) ?: $context->rootPath))->run(
            $context->repository->loadAll(),
            $issues,
            $system,
            $options,
            $readsDetails && $provider instanceof ExternalIssueContextProvider ? new ExternalIssueDetails($provider, $detailsDirectory) : null,
        );
        $refused = array_filter($entries, static fn (ExternalIssueUpdateEntry $entry): bool => $entry->state === ExternalIssueUpdateState::Refused);

        if ($output->isJson()) {
            echo $this->contextEnvelope('external-issue-update', [
                'system'      => $system,
                'applied'     => $options->apply,
                'remoteCount' => count($issues),
                'entries'     => array_map(static fn (ExternalIssueUpdateEntry $entry): array => $entry->toArray(), $entries),
            ], $output);
        } else {
            echo sprintf("%s: %d active issue(s) in %s\n", $options->apply ? 'Update' : 'Preview, nothing is written without --apply', count($issues), $system);
            foreach ($entries as $entry) {
                echo ExternalIssueBrief::singleLine(sprintf(
                    '[%s] %s %s%s%s',
                    $entry->state->value,
                    $entry->cardId ?? $entry->externalKey,
                    $entry->field,
                    $entry->to === null ? '' : ': ' . ($entry->from === null ? '' : $entry->from . ' -> ') . $entry->to,
                    $entry->reason === null ? '' : ' (' . $entry->reason . ')',
                )) . "\n";
            }
        }

        return $refused === [] ? self::EXIT_OK : self::EXIT_CONFLICT;
    }

    private function loadBoard(BoardContext $context): Board
    {
        $cards = $context->repository->loadAll();

        return new Board(
            $context->config,
            $cards,
            $context->repository->resolveCardDirectory() ?? $context->config->cardDirectory,
            $context->repository->archivedCount(),
        );
    }

    private function buildVerificationContext(BoardContext $context): BoardVerificationContext
    {
        $archivedCardIds = [];
        if ($context->config->archiveDirectory !== null) {
            $files = glob($context->rootPath . '/' . $context->config->archiveDirectory . '/*.md') ?: [];
            foreach ($files as $file) {
                if (preg_match('/^([A-Za-z][A-Za-z0-9]*-[0-9]+)\.md$/', basename($file), $matches) === 1) {
                    $archivedCardIds[] = strtoupper($matches[1]);
                }
            }
        }

        $otherPrefixes = [];
        $otherDirectories = [];
        try {
            $allConfigs = (new BoardContextResolver())->resolveAll($context->rootPath);
            if (count($allConfigs) > 1) {
                foreach ($allConfigs as $other) {
                    if ($other->config->id !== $context->config->id && $other->config->projectPrefix !== $context->config->projectPrefix) {
                        $otherPrefixes[] = $other->config->projectPrefix;
                        $otherDirectories[] = $other->config->cardDirectory;
                    }
                }
            }
        } catch (\Throwable) {
        }

        $indexPath = is_file($context->rootPath . '/board.md')
            ? $context->rootPath . '/board.md'
            : $context->rootPath . '/TODO.md';
        $indexContent = is_file($indexPath) ? file_get_contents($indexPath) : false;
        if ($indexContent !== false && $otherDirectories !== []) {
            $cardDir = $context->repository->resolveCardDirectory() ?? $context->config->cardDirectory;
            if (!str_contains($indexContent, $cardDir . '/')) {
                foreach ($otherDirectories as $otherDir) {
                    if (str_contains($indexContent, $otherDir . '/')) {
                        $indexContent = false;
                        break;
                    }
                }
            }
        }

        $candidateMetadataPaths = [];
        if ($context->config->id !== null) {
            $candidateMetadataPaths[] = $context->rootPath . '/todo/' . $context->config->id . '-board.md';
            $candidateMetadataPaths[] = $context->rootPath . '/todo/board-' . $context->config->id . '.md';
            $candidateMetadataPaths[] = $context->rootPath . '/' . $context->config->id . '-board.md';
        }
        $candidateMetadataPaths[] = $context->rootPath . '/todo/' . $context->config->projectPrefix . '-board.md';
        $candidateMetadataPaths[] = $context->rootPath . '/board.md';
        $candidateMetadataPaths[] = $context->rootPath . '/todo/board.md';

        $metadataPath = null;
        foreach ($candidateMetadataPaths as $candidate) {
            if (is_file($candidate)) {
                $metadataPath = $candidate;
                break;
            }
        }

        $boardMetadata = $metadataPath !== null ? BoardMetadata::fromFile($metadataPath) : null;
        if ($boardMetadata !== null && $otherPrefixes !== []) {
            if ($boardMetadata->projectPrefix !== null && in_array($boardMetadata->projectPrefix, $otherPrefixes, true)) {
                $boardMetadata = null;
            } elseif ($boardMetadata->source !== null) {
                foreach ($otherDirectories as $otherDir) {
                    if (str_contains($boardMetadata->source, $otherDir)) {
                        $boardMetadata = null;
                        break;
                    }
                }
            }
        }

        return new BoardVerificationContext(
            archivedCardIds: $archivedCardIds,
            boardMetadata: $boardMetadata,
            indexContent: $indexContent === false ? null : $indexContent,
            cardDirectory: $context->repository->resolveCardDirectory(),
            cardDirectoryMissing: $context->repository->resolveCardDirectory() === null,
        );
    }

    private function mutationService(BoardContext $context): CardMutationService
    {
        return new CardMutationService($context->rootPath, $context->config, $context->repository);
    }

    private function reportMutation(MutationResult $result, OutputOptions $output): int
    {
        if ($output->isJson()) {
            echo (new JsonBoardRenderer())->encode(array_merge(
                ['schemaVersion' => JsonBoardRenderer::SCHEMA_VERSION, 'type' => 'mutation-result', 'generatedAt' => (new DateTimeImmutable())->format('Y-m-d\TH:i:sP')],
                $result->toArray(),
            ), $output->compact);

            return self::EXIT_OK;
        }

        echo sprintf(
            "%s %s: %s -> %s%s\n",
            $result->operation,
            $result->card->id->toString(),
            $result->previousRevision?->toString() ?? '(new)',
            $result->newRevision->toString(),
            $result->dryRun ? ' (dry run, not written)' : '',
        );

        foreach ($result->warnings as $warning) {
            fwrite(STDERR, 'WARNING: ' . $warning . "\n");
        }

        return self::EXIT_OK;
    }

    /**
     * @param ParsedArgs $parsed
     * @param list<string> $allowed
     */
    private function assertAllowedOptions(array $parsed, array $allowed, string $commandLabel): void
    {
        $permitted = array_merge(self::GLOBAL_OPTIONS, $allowed);
        foreach (array_keys($parsed['options']) as $name) {
            if (!in_array($name, $permitted, true)) {
                throw new ValidationException(sprintf('Option --%s is not valid for "%s".', $name, $commandLabel));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function parseLaneList(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        $lanes = [];
        foreach (explode(',', $value) as $lane) {
            $trimmed = trim($lane);
            if ($trimmed !== '') {
                $lanes[] = strtoupper($trimmed);
            }
        }

        return $lanes;
    }

    private function reportError(AgentKanbanException $exception, OutputOptions $output): int
    {
        $message = $this->sanitizeForOutput($exception->getMessage());
        if ($exception instanceof ExternalProviderException) {
            // May quote the tracker, whose text must not look like further output lines.
            $message = trim(preg_replace('/\s+/u', ' ', $message) ?? '');
        }
        $exitCode = match (true) {
            $exception instanceof NotFoundException           => self::EXIT_NOT_FOUND,
            $exception instanceof ConflictException            => self::EXIT_CONFLICT,
            $exception instanceof ConfigurationException       => self::EXIT_CONFIGURATION_ERROR,
            $exception instanceof ExternalProviderException    => self::EXIT_EXTERNAL_PROVIDER_ERROR,
            default                                             => self::EXIT_USAGE_ERROR,
        };

        if ($output->isJson()) {
            echo (new JsonBoardRenderer())->encode(array_merge(
                [
                    'schemaVersion' => JsonBoardRenderer::SCHEMA_VERSION,
                    'type'          => $exception instanceof ConflictException ? 'conflict-error' : 'error',
                    'generatedAt'   => (new DateTimeImmutable())->format('Y-m-d\TH:i:sP'),
                    'exception'     => (new \ReflectionClass($exception))->getShortName(),
                    'message'       => $message,
                ],
                $this->exceptionContext($exception),
            ), $output->compact);

            return $exitCode;
        }

        fwrite(STDERR, 'ERROR: ' . $message . "\n");

        return $exitCode;
    }

    /**
     * @return array<string, string|null>
     */
    private function exceptionContext(AgentKanbanException $exception): array
    {
        return match (true) {
            $exception instanceof ValidationException => ['cardId' => $exception->cardId, 'field' => $exception->field],
            $exception instanceof ConflictException => [
                'cardId'           => $exception->cardId,
                'expectedRevision' => $exception->expectedRevision,
                'actualRevision'   => $exception->actualRevision,
            ],
            $exception instanceof NotFoundException => ['cardId' => $exception->cardId],
            default => [],
        };
    }

    private function sanitizeForOutput(string $message): string
    {
        return ExternalIssueContextRenderer::printable($message);
    }

    private function printHelp(): void
    {
        $script = 'agent-kanban';
        echo <<<HELP
            Usage: {$script} <command> [options]
            Value-taking long options accept both --name=value and --name value.

            Commands:
              help                                Show this help and exit 0.
              --version                           Show the installed version and exit 0.
              summary                             Board summary (lane counts, WIP health).
              render [filters]                    Render lanes with optional filters.
              verify                              Verify board integrity; the exit codes are listed below.
              migrate [--check]                   Bring a board of an earlier version to the current layout.
                                                  --check changes nothing and exits 4 when that is needed.
              next-pull                           Cards with a configured pull priority, ranked.
              lane <LANE>                         Cards in one lane.
              card show <ID>                      Show one card.
              card context <ID> [--provider-class=<FQCN>] [--full | --comment=<id> | --attachment=<id> --output=<new file>]
                                                  Read the external issue the card points at; writes nothing to the board.
              card create [<ID>|--generate-id] --title=... [--lane=] [--status=] [--summary=] [--next=] [--validation=] [--brief=]
              card update <ID> [--title=] [--status=] [--domain=] [--assignee=] [--summary=]
                                                   [--next=] [--validation=] [--priority=] [--wave=]
                                                   [--brief=] [--handoff=] [--clear=<field,...>]
              card move <ID> --to=<LANE> [--actor=]
              card claim <ID> --by=<actor> [--expires=<ISO8601>] [--move-to-doing]
              card release <ID> --by=<actor>
              card archive <ID> [--disposition=completed|dropped] [--by=<name>]
              card restore <ID> [--by=<name>]
              external-sync --provider-class=<FQCN> [--query=...]
              external-update [--provider-class=<FQCN>] [--query=...] [--apply] [--import-missing]
                              [--refresh-briefs] [--refresh-summaries] [--details-dir=<dir>] [--actor=<name>]
                                                  Bring cards in line with the tracker's active issues; a preview without --apply.

            Render filters:
              --lanes=A,B  --domain=  --assignee=  --status=  --search=  --limit=N
              --archived                    The cards of the archive instead of the board.

            JSON output size (render, lane, next-pull, card show):
              --fields=a,b,c                Emit only these card fields ("id" is
                                            always included). Requires --format=json.
              --compact                     Drop pretty-print whitespace.
                                            Requires --format=json.

            Global options:
              --format=text|markdown|json   Output format (default: text).
              --dry-run                     Preview a mutation without writing.
              --expected-revision=<sha256>  Optimistic-concurrency check for mutations.
              --root=<path>                 Board root (default: <cwd>/.agent-loop).
              --config=<path>               Explicit BoardConfig JSON file.
              --board=<id>                  Board to act on when several are configured.
                                            Without it, verify covers every board.

            Exit codes: 0 ok, 1 usage/validation error, 2 not found, 3 conflict,
            4 verification failed, 5 configuration error, 6 external provider error.
            Full reference: https://github.com/voku/agent-kanban/blob/main/docs/cli.md

            HELP;
    }
}
