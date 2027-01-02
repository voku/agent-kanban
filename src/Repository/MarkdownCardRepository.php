<?php

declare(strict_types=1);

namespace voku\AgentKanban\Repository;

use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardCollection;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Exception\IoException;
use voku\AgentKanban\Exception\NotFoundException;
use voku\AgentKanban\Exception\ValidationException;

final class MarkdownCardRepository
{
    private const string FILENAME_PATTERN = '/^([A-Za-z][A-Za-z0-9]*-[0-9]+)\.md$/';

    private readonly CardParser $parser;
    private readonly CardSerializer $serializer;
    private readonly string $normalizedRootPath;

    public function __construct(
        private readonly string $rootPath,
        private readonly BoardConfig $config,
        ?CardParser $parser = null,
        ?CardSerializer $serializer = null,
    ) {
        $this->parser = $parser ?? new CardParser();
        $this->serializer = $serializer ?? new CardSerializer();

        $root = realpath($rootPath);
        if ($root === false || !is_dir($root)) {
            throw new IoException(
                sprintf('Board root does not exist or is not a directory: %s', $rootPath),
                path: $rootPath,
            );
        }

        $this->normalizedRootPath = rtrim(str_replace('\\', '/', $root), '/');
    }

    public function resolveCardDirectory(): ?string
    {
        return is_dir($this->absolutePath($this->config->cardDirectory)) ? $this->config->cardDirectory : null;
    }

    public function directoryForNewCard(): string
    {
        $resolved = $this->resolveCardDirectory();
        if ($resolved !== null) {
            return $resolved;
        }

        return $this->config->cardDirectory;
    }

    public function archivedCount(): int
    {
        return count($this->loadArchived());
    }

    /**
     * The archived cards of this board, ordered by their number, read-only. A file that is not a readable card of
     * this board under its own name is left out. A card says nothing about being archived except in its archive
     * fields, see {@see ArchiveDisposition}.
     *
     * @return list<Card>
     */
    public function loadArchived(): array
    {
        if ($this->config->archiveDirectory === null) {
            return [];
        }

        $directory = $this->absolutePath($this->config->archiveDirectory);
        if (!is_dir($directory)) {
            return [];
        }

        $this->assertNoSymlinkComponents($directory);
        $files = glob($directory . '/*.md');
        if ($files === false) {
            throw new IoException('Could not list archived card files.', path: $directory);
        }

        sort($files);

        $cards = [];
        foreach ($files as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }

            $filenameId = $this->fallbackIdFromFilename($file);
            if ($filenameId === null || !str_starts_with($filenameId, $this->config->projectPrefix . '-')) {
                continue;
            }

            try {
                $card = $this->parseFile($file);
            } catch (ValidationException) {
                continue;
            }

            if ($card->id->toString() !== $filenameId || isset($cards[$filenameId])) {
                continue;
            }

            $cards[$filenameId] = $card;
        }
        uksort($cards, strnatcmp(...));

        return array_values($cards);
    }

    /** @return list<string> */
    public function listCardFiles(): array
    {
        $directory = $this->resolveCardDirectory();
        if ($directory === null) {
            return [];
        }

        $files = glob($this->absolutePath($directory) . '/*.md');
        if ($files === false) {
            throw new IoException('Could not list card files.', path: $this->absolutePath($directory));
        }

        sort($files);

        return $files;
    }

    public function loadAll(): CardCollection
    {
        $cards = [];
        foreach ($this->listCardFiles() as $file) {
            $cards[] = $this->parseFile($file);
        }

        return CardCollection::fromArray($cards);
    }

    public function loadAllLenient(): CardLoadResult
    {
        $cards = [];
        $failures = [];
        $seenIds = [];

        foreach ($this->listCardFiles() as $file) {
            try {
                $card = $this->parseFile($file);
            } catch (ValidationException $exception) {
                $failures[] = new CardLoadFailure(
                    $this->relativePath($file),
                    $exception->getMessage(),
                    // The parser does not know which card a malformed file was meant to be. Its name does,
                    // when it is a valid card id (ABC-007.md is not); any other *.md in the directory names no card.
                    $exception->cardId ?? CardId::tryFromString($this->fallbackIdFromFilename($file) ?? '')?->toString(),
                    $exception->field,
                );

                continue;
            }

            $id = $card->id->toString();
            if (isset($seenIds[$id])) {
                $failures[] = new CardLoadFailure(
                    $this->relativePath($file),
                    sprintf('Duplicate card ID "%s" (already defined in %s).', $id, $seenIds[$id]),
                    $id,
                );

                continue;
            }

            $seenIds[$id] = $this->relativePath($file);
            $cards[] = $card;
        }

        return new CardLoadResult(CardCollection::fromArray($cards), $failures);
    }

    public function load(CardId $id): Card
    {
        $path = $this->findExistingPath($id);
        if ($path === null) {
            throw new NotFoundException(sprintf('Card not found: %s', $id), cardId: $id->toString());
        }

        return $this->parseFile($path);
    }

    public function exists(CardId $id): bool
    {
        return $this->findExistingPath($id) !== null;
    }

    public function findExistingPath(CardId $id): ?string
    {
        $candidate = $this->pathForNewCard($id);

        return is_file($candidate) && !is_link($candidate) ? $candidate : null;
    }

    /**
     * Whether the identity is already taken by a live card or by an
     * archived one. Archived cards keep their ID: reusing it would make `verify` report an
     * `archive-conflict` only after the damage is done.
     */
    public function isIdentityOccupied(CardId $id): bool
    {
        if ($this->exists($id)) {
            return true;
        }
        if ($this->config->archiveDirectory === null) {
            return false;
        }

        $archived = $this->absolutePath($this->config->archiveDirectory . '/' . $id->toString() . '.md');

        return is_file($archived) || is_link($archived);
    }

    /**
     * Read one archived card, read-only; null when the board has no archive, the
     * id was never archived, or the archived entry is a symlink (followed no
     * more than {@see findExistingPath()} follows one for a live card).
     *
     * The card is parsed and validated exactly like {@see load()}: a malformed
     * archived file fails, it is never returned half-read. Being returned from
     * this method is the archived marker; the Card itself carries no archive
     * state, and nothing here restores, moves or rewrites the file.
     */
    public function findArchived(CardId $id): ?Card
    {
        if ($this->config->archiveDirectory === null) {
            return null;
        }

        $archived = $this->absolutePath($this->config->archiveDirectory . '/' . $id->toString() . '.md');
        if (!is_file($archived) || is_link($archived)) {
            return null;
        }

        return $this->parseFile($archived);
    }

    /**
     * The disposition recorded when the card was archived, read-only.
     *
     * Null when the card is not archived (or the board has no archive) and when it was
     * archived without a disposition, which every archive before 0.4.10 was: consumers must
     * not read null as "completed". A stored value that is not a known disposition throws
     * a {@see \voku\AgentKanban\Exception\ValidationException}, so a consumer fails closed.
     */
    public function archivedDisposition(CardId $id): ?ArchiveDisposition
    {
        $card = $this->findArchived($id);
        $value = $card?->extensionFields[ArchiveDisposition::FIELD_LABEL] ?? null;

        return $value === null ? null : ArchiveDisposition::fromString($value);
    }

    /**
     * Who the archive of this card named (`card archive --by`), or null when the card is not archived or the archive
     * named nobody. The value is what the archive recorded, not a verified identity.
     */
    public function archivedBy(CardId $id): ?string
    {
        $value = $this->findArchived($id)?->extensionFields[ArchiveDisposition::ARCHIVED_BY_LABEL] ?? null;
        if ($value === null) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    public function pathForNewCard(CardId $id): string
    {
        return $this->absolutePath($this->config->cardDirectory . '/' . $id->toString() . '.md');
    }

    public function readRaw(string $absolutePath): string
    {
        $this->assertPathInsideRoot($absolutePath);
        $this->assertNoSymlinkComponents($absolutePath);

        $content = file_get_contents($absolutePath);
        if ($content === false) {
            throw new IoException(sprintf('Could not read card file: %s', $absolutePath), path: $absolutePath);
        }

        return $content;
    }

    public function serialize(Card $card): string
    {
        return $this->serializer->serialize($card);
    }

    public function atomicWrite(
        string $absolutePath,
        string $content,
        ?CardRevision $expectedRevision = null,
        bool $mustNotExist = false,
    ): void {
        $this->assertPathInsideRoot($absolutePath);
        $this->assertNoSymlinkComponents($absolutePath);
        $this->ensureSafeDirectory(dirname($absolutePath));

        $lockPath = $this->lockPathFor($absolutePath);
        $lock = $this->acquireLock($lockPath);
        try {
            clearstatcache(true, $absolutePath);
            $this->assertNoSymlinkComponents($absolutePath);

            if ($mustNotExist && file_exists($absolutePath)) {
                throw new ConflictException(
                    sprintf('Card file already exists: %s', $this->relativePath($absolutePath)),
                    cardId: $this->cardIdFromPath($absolutePath),
                );
            }

            $this->assertExpectedRevision($absolutePath, $expectedRevision);
            $this->replaceAtomically($absolutePath, $content);
        } finally {
            $this->releaseLock($lock, $lockPath);
        }
    }

    public function moveFile(
        string $absoluteFrom,
        string $absoluteTo,
        ?CardRevision $expectedRevision = null,
    ): void {
        $this->assertPathInsideRoot($absoluteFrom);
        $this->assertPathInsideRoot($absoluteTo);
        $this->assertNoSymlinkComponents($absoluteFrom);
        $this->assertNoSymlinkComponents($absoluteTo);
        $this->ensureSafeDirectory(dirname($absoluteTo));

        $lockPath = $this->lockPathFor($absoluteFrom);
        $lock = $this->acquireLock($lockPath);
        try {
            $this->assertNoSymlinkComponents($absoluteFrom);
            $this->assertNoSymlinkComponents($absoluteTo);

            if (file_exists($absoluteTo)) {
                throw new ConflictException(
                    sprintf('Destination already exists: %s', $this->relativePath($absoluteTo)),
                    cardId: $this->cardIdFromPath($absoluteFrom),
                );
            }

            $this->assertExpectedRevision($absoluteFrom, $expectedRevision);

            if (!rename($absoluteFrom, $absoluteTo)) {
                throw new IoException(
                    sprintf('Could not move %s to %s', $absoluteFrom, $absoluteTo),
                    path: $absoluteFrom,
                );
            }
        } finally {
            $this->releaseLock($lock, $lockPath);
        }
    }

    /**
     * For a directory of the board that a card just left. Git keeps no empty directory: without this file, a clone of a
     * board whose last card was archived has no card directory, and its verification fails.
     */
    public function keepDirectoryInGit(string $directory): void
    {
        $this->assertPathInsideRoot($directory);
        // The lock of another card that is leaving at the same moment is gone soon.
        $left = preg_grep('/^(?:\.{1,2}|\..+\.lock)$/D', scandir($directory) ?: ['unreadable'], PREG_GREP_INVERT);
        if ($left === []) {
            // The card is moved already, so a failure here is none of the move.
            @file_put_contents($directory . '/' . BoardConfigurationWriter::KEEP_FILE, '');
        }
    }

    public function deleteFile(string $absolutePath): void
    {
        $this->assertPathInsideRoot($absolutePath);
        $this->assertNoSymlinkComponents($absolutePath);

        if (is_file($absolutePath) && !unlink($absolutePath)) {
            throw new IoException(sprintf('Could not delete card file: %s', $absolutePath), path: $absolutePath);
        }
    }

    private function assertExpectedRevision(string $path, ?CardRevision $expected): void
    {
        if ($expected === null) {
            return;
        }

        if (!is_file($path)) {
            throw new ConflictException(
                sprintf('Card file disappeared before mutation: %s', $this->relativePath($path)),
                cardId: $this->cardIdFromPath($path),
                expectedRevision: $expected->toString(),
            );
        }

        $current = str_replace(["\r\n", "\r"], "\n", $this->readRaw($path));
        $actual = CardRevision::fromContent($current);
        if (!$expected->equals($actual)) {
            throw new ConflictException(
                sprintf('Card changed before mutation: %s', $this->relativePath($path)),
                cardId: $this->cardIdFromPath($path),
                expectedRevision: $expected->toString(),
                actualRevision: $actual->toString(),
            );
        }
    }

    private function replaceAtomically(string $target, string $content): void
    {
        $temporaryPath = dirname($target)
            . '/.' . basename($target)
            . '.' . bin2hex(random_bytes(6))
            . '.tmp';

        $handle = fopen($temporaryPath, 'x');
        if ($handle === false) {
            throw new IoException(sprintf('Could not create temporary file: %s', $temporaryPath), path: $temporaryPath);
        }

        $complete = false;
        try {
            $this->writeAll($handle, $content, $temporaryPath);
            if (!fflush($handle)) {
                throw new IoException(sprintf('Could not flush temporary file: %s', $temporaryPath), path: $temporaryPath);
            }
            $complete = true;
        } finally {
            fclose($handle);
            if (!$complete && is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }

        if (!rename($temporaryPath, $target)) {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }

            throw new IoException(sprintf('Could not atomically replace card file: %s', $target), path: $target);
        }
    }

    /** @param resource $handle */
    private function writeAll($handle, string $content, string $path): void
    {
        $offset = 0;
        $length = strlen($content);

        while ($offset < $length) {
            $written = fwrite($handle, substr($content, $offset));
            if ($written === false || $written === 0) {
                throw new IoException(
                    sprintf('Could not completely write temporary file: %s', $path),
                    path: $path,
                );
            }

            $offset += $written;
        }
    }

    private function lockPathFor(string $absolutePath): string
    {
        return dirname($absolutePath) . '/.' . basename($absolutePath) . '.lock';
    }

    /**
     * Acquires an exclusive lock on $lockPath, safe against the classic
     * flock()-then-unlink() race: a lock file removed by whoever last held
     * it can be recreated (a new inode) by a third process while a second
     * process is still blocked waiting on the old, now-orphaned inode's
     * flock(). That second process would then believe it holds the lock
     * while a fourth process concurrently holds a lock on the new inode.
     * We close that gap by re-checking, once flock() returns, that the
     * path still points at the inode we locked — retrying against the
     * current path if not.
     *
     * @return resource
     */
    private function acquireLock(string $lockPath)
    {
        while (true) {
            if (is_link($lockPath)) {
                throw new IoException(sprintf('Refusing to lock through a symlink: %s', $lockPath), path: $lockPath);
            }

            $lock = fopen($lockPath, 'c');
            if ($lock === false) {
                throw new IoException(sprintf('Could not open lock file: %s', $lockPath), path: $lockPath);
            }

            if (!flock($lock, LOCK_EX)) {
                fclose($lock);

                throw new IoException(sprintf('Could not lock card file: %s', $lockPath), path: $lockPath);
            }

            $heldStat = fstat($lock);
            clearstatcache(true, $lockPath);
            $pathStat = is_file($lockPath) ? stat($lockPath) : false;

            if ($heldStat !== false
                && $pathStat !== false
                && $pathStat['dev'] === $heldStat['dev']
                && $pathStat['ino'] === $heldStat['ino']
            ) {
                return $lock;
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param resource $lock */
    private function releaseLock($lock, string $lockPath): void
    {
        // Unlink while still holding the exclusive lock, so any process
        // already blocked on this same inode's flock() will, upon
        // acquiring it, see the inode/path mismatch in acquireLock() and
        // retry rather than proceed under a false sense of exclusivity.
        if (is_file($lockPath)) {
            unlink($lockPath);
        }

        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private function ensureSafeDirectory(string $directory): void
    {
        $this->assertPathInsideRoot($directory);
        $relative = ltrim(substr(str_replace('\\', '/', $directory), strlen($this->normalizedRootPath)), '/');
        $current = $this->normalizedRootPath;

        foreach (array_filter(explode('/', $relative), static fn (string $part): bool => $part !== '') as $part) {
            $current .= '/' . $part;

            if (is_link($current)) {
                throw new IoException(sprintf('Refusing to use symlinked directory: %s', $current), path: $current);
            }

            if (!file_exists($current) && !mkdir($current, 0o777) && !is_dir($current)) {
                throw new IoException(sprintf('Could not create card directory: %s', $current), path: $current);
            }

            if (!is_dir($current)) {
                throw new IoException(sprintf('Path component is not a directory: %s', $current), path: $current);
            }
        }
    }

    private function assertNoSymlinkComponents(string $absolutePath): void
    {
        $this->assertPathInsideRoot($absolutePath);
        $relative = ltrim(substr(str_replace('\\', '/', $absolutePath), strlen($this->normalizedRootPath)), '/');
        $current = $this->normalizedRootPath;

        foreach (explode('/', $relative) as $part) {
            if ($part === '') {
                continue;
            }

            $current .= '/' . $part;
            if (is_link($current)) {
                throw new IoException(sprintf('Refusing to follow symlinked path: %s', $current), path: $current);
            }

            if (!file_exists($current)) {
                break;
            }
        }
    }

    private function assertPathInsideRoot(string $absolutePath): void
    {
        $normalized = str_replace('\\', '/', $absolutePath);
        if ($normalized !== $this->normalizedRootPath
            && !str_starts_with($normalized, $this->normalizedRootPath . '/')) {
            throw new IoException(sprintf('Path escapes the board root: %s', $absolutePath), path: $absolutePath);
        }
    }

    private function absolutePath(string $relativePath): string
    {
        return $this->normalizedRootPath . '/' . $relativePath;
    }

    private function cardIdFromPath(string $path): ?string
    {
        $basename = basename($path, '.md');

        return preg_match('/^[A-Za-z][A-Za-z0-9]*-[0-9]+$/', $basename) === 1
            ? strtoupper($basename)
            : null;
    }

    private function fallbackIdFromFilename(string $file): ?string
    {
        return preg_match(self::FILENAME_PATTERN, basename($file), $matches) === 1
            ? strtoupper($matches[1])
            : null;
    }

    private function parseFile(string $file): Card
    {
        return $this->parser->parse(
            $this->readRaw($file),
            $this->relativePath($file),
            $this->fallbackIdFromFilename($file),
        );
    }

    private function relativePath(string $absolutePath): string
    {
        $normalized = str_replace('\\', '/', $absolutePath);
        if (str_starts_with($normalized, $this->normalizedRootPath . '/')) {
            return substr($normalized, strlen($this->normalizedRootPath) + 1);
        }

        return $normalized;
    }
}
