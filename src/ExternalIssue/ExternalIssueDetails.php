<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use Throwable;
use voku\AgentKanban\Exception\IoException;

/**
 * Reads whole issues for {@see ExternalIssueBoardUpdate}. With a directory it also keeps a private local copy (full
 * text as JSON and the attachments), for agents that work without access to the tracker.
 */
final class ExternalIssueDetails
{
    /** @var array<string, string> card id => message for attachments that could not be copied */
    private array $failures = [];

    /** @param string|null $directory an existing directory outside version control */
    public function __construct(
        private readonly ExternalIssueContextProvider $provider,
        private readonly ?string $directory = null,
    ) {
    }

    public function read(string $key): ExternalIssueContext
    {
        return $this->provider->issueContext($key);
    }

    /**
     * The local path of each attachment that has, or with `$store` gets, a copy.
     *
     * @return array<string, string> attachment id => path
     */
    public function localCopies(string $cardId, ExternalIssueContext $issue, bool $store): array
    {
        if ($this->directory === null) {
            return [];
        }
        if ($store) {
            $this->writeText($cardId, $issue);
        }

        $paths = [];
        foreach ($issue->attachments as $attachment) {
            if (!$attachment->retrievable || ($attachment->size ?? 0) > ExternalIssueAttachmentFile::MAX_BYTES) {
                continue;
            }
            $path = $this->directory . '/' . $cardId . '/' . $this->fileName($attachment);
            // An attachment id names unchanging content, so an existing copy is current.
            if ($store && !is_file($path)) {
                try {
                    $file = ExternalIssueAttachmentFile::fetch($this->provider, $issue->key, $attachment);
                    $this->ensureDirectory(dirname($path));
                    $file->writeTo($path);
                } catch (Throwable $exception) {
                    $this->failures[$cardId] = ltrim(($this->failures[$cardId] ?? '') . '; ' . $exception->getMessage(), '; ');

                    continue;
                }
            }
            $paths[$attachment->id] = $path;
        }

        return $paths;
    }

    public function attachmentFailure(string $cardId): ?string
    {
        return $this->failures[$cardId] ?? null;
    }

    private function writeText(string $cardId, ExternalIssueContext $issue): void
    {
        $directory = (string) $this->directory;
        $json = json_encode(
            ['card' => $cardId, 'issue' => (new ExternalIssueContextRenderer())->toArray($issue, true)],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";
        // tempnam() creates the file readable by its owner only.
        $temporary = tempnam($directory, $cardId . '.');
        if ($temporary === false) {
            throw new IoException('Could not create a file in ' . $directory, $directory);
        }
        if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $directory . '/' . $cardId . '.json')) {
            @unlink($temporary);

            throw new IoException('Could not write issue details to ' . $directory, $directory);
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new IoException('Could not create directory ' . $directory, $directory);
        }
    }

    /** The attachment id keeps two files of the same name apart. */
    private function fileName(ExternalIssueAttachment $attachment): string
    {
        return ltrim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $attachment->id . '-' . basename($attachment->filename)) ?? '', '.');
    }
}
