<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

use voku\AgentKanban\Exception\ExternalProviderException;
use voku\AgentKanban\Exception\IoException;
use voku\AgentKanban\Exception\ValidationException;

/**
 * One attachment whose bytes were fetched through a provider and checked: not larger than {@see self::MAX_BYTES}, and
 * really of a supported type. A login or error page a server sends instead of a screenshot is therefore refused.
 */
final readonly class ExternalIssueAttachmentFile
{
    public const int MAX_BYTES = 26_214_400;

    /** @var array<string, string> signature => MIME type */
    private const array SIGNATURES = [
        "\x89PNG\r\n\x1a\n"                => 'image/png',
        "\xFF\xD8\xFF"                     => 'image/jpeg',
        'GIF87a'                           => 'image/gif',
        'GIF89a'                           => 'image/gif',
        '%PDF-'                            => 'application/pdf',
        "PK\x03\x04"                       => 'application/zip',
        "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" => 'application/x-ole-storage',
    ];

    /** @var array<string, list<string>> content type family => file name extensions */
    private const array EXTENSIONS = [
        'image/'                    => ['png', 'jpg', 'jpeg', 'gif', 'webp'],
        'application/pdf'           => ['pdf'],
        'application/zip'           => ['zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'],
        'application/x-ole-storage' => ['doc', 'xls', 'ppt', 'msg'],
        'text/plain'                => ['txt', 'log', 'csv', 'json', 'xml', 'md', 'yml', 'yaml', 'sql', 'diff', 'patch', 'eml'],
    ];

    private function __construct(
        public ExternalIssueAttachment $attachment,
        public string $bytes,
        public string $mimeType,
    ) {
    }

    public static function fetch(ExternalIssueContextProvider $provider, string $key, ExternalIssueAttachment $attachment): self
    {
        $system = $provider->systemName();
        if (!$attachment->retrievable) {
            throw new ExternalProviderException(sprintf('Attachment "%s" is not served by %s itself and is not fetched; open its URL yourself.', $attachment->id, $system), $system);
        }
        if ($attachment->size !== null && $attachment->size > self::MAX_BYTES) {
            throw self::tooLarge($attachment, $system);
        }

        $bytes = $provider->fetchAttachment($key, $attachment, self::MAX_BYTES);
        if (strlen($bytes) > self::MAX_BYTES) {
            throw self::tooLarge($attachment, $system);
        }

        $mimeType = self::detect($bytes);
        $extension = strtolower(pathinfo($attachment->filename, PATHINFO_EXTENSION));
        $expected = null;
        foreach (self::EXTENSIONS as $family => $extensions) {
            if (in_array($extension, $extensions, true)) {
                $expected = $family;
            }
        }
        // Without a known extension only a recognised binary signature says what the content is.
        $supported = $expected === null
            ? $extension === '' && $mimeType !== null && $mimeType !== 'text/plain'
            : $mimeType !== null && str_starts_with($mimeType, $expected);
        if (!$supported || $mimeType === null) {
            throw new ExternalProviderException(
                sprintf('Attachment "%s" (%s) is not a supported file type, or its content does not match its name.', $attachment->id, $attachment->filename),
                $system,
            );
        }

        return new self($attachment, $bytes, $mimeType);
    }

    /** Writes a new file only its owner can read. An existing file is never overwritten. */
    public function writeTo(string $path): void
    {
        if (file_exists($path) || is_link($path)) {
            throw new ValidationException(sprintf('Output file already exists: %s', $path), field: 'output');
        }
        if (!is_dir(dirname($path))) {
            throw new ValidationException(sprintf('Output directory does not exist: %s', dirname($path)), field: 'output');
        }

        $previousMask = umask(0o077);
        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($previousMask);
        }
        if ($handle === false) {
            throw new IoException(sprintf('Could not create output file: %s', $path), $path);
        }

        $written = fwrite($handle, $this->bytes);
        fclose($handle);
        if ($written !== strlen($this->bytes)) {
            unlink($path);

            throw new IoException(sprintf('Could not write output file: %s', $path), $path);
        }
    }

    private static function tooLarge(ExternalIssueAttachment $attachment, string $system): ExternalProviderException
    {
        return new ExternalProviderException(sprintf('Attachment "%s" is larger than the limit of %d bytes.', $attachment->id, self::MAX_BYTES), $system);
    }

    private static function detect(string $bytes): ?string
    {
        foreach (self::SIGNATURES as $signature => $mimeType) {
            if (str_starts_with($bytes, $signature)) {
                return $mimeType;
            }
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return $bytes !== '' && !str_contains($bytes, "\0") ? 'text/plain' : null;
    }
}
