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
    /** @param string|null $directory a directory outside version control; it must exist before anything is stored */
    public function __construct(
        private readonly ExternalIssueContextProvider $provider,
        private readonly ?string $directory = null,
    ) {
    }

    /** The directory private copies are kept in, or null when none are kept. */
    public function directory(): ?string
    {
        return $this->directory;
    }

    public function read(string $key): ExternalIssueContext
    {
        return $this->provider->issueContext($key);
    }

    /** With `$store` the text and missing attachments are copied first; otherwise only existing copies are listed. */
    public function localCopies(string $cardId, ExternalIssueContext $issue, bool $store): ExternalIssueLocalCopies
    {
        if ($this->directory === null) {
            return new ExternalIssueLocalCopies();
        }
        if ($store) {
            $this->writeText($cardId, $issue);
        }

        $paths = [];
        $missing = 0;
        $failures = [];
        foreach ($issue->attachments as $attachment) {
            if (!$attachment->retrievable) {
                continue;
            }
            $path = $this->directory . '/' . $cardId . '/' . $this->fileName($attachment);
            // An attachment id names unchanging content, so an existing copy is current.
            if (!is_file($path)) {
                ++$missing;
                if (!$store) {
                    continue;
                }
                try {
                    $file = ExternalIssueAttachmentFile::fetch($this->provider, $issue->key, $attachment);
                    $this->ensureDirectory(dirname($path));
                    $file->writeTo($path);
                } catch (Throwable $exception) {
                    $failures[] = $exception->getMessage();

                    continue;
                }
            }
            $paths[$attachment->id] = $path;
        }

        return new ExternalIssueLocalCopies($paths, $missing, $failures);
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
        $clean = static fn (string $name): string => preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? '';
        $id = $clean($attachment->id);
        if ($id !== $attachment->id) {
            $id .= '-' . substr(sha1($attachment->id), 0, 12);
        }

        return ltrim($id . '-' . $clean(basename($attachment->filename)), '.');
    }
}
