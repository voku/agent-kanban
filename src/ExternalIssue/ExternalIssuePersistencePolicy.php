<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/**
 * Optional, host-supplied decision whether tracker content may be written into files (#89). Reading an issue is the
 * adapter's authorization; writing its text or attachments somewhere is a separate decision that belongs to the
 * project, because the destination may be more public than the tracker. Without a policy this package writes as
 * before; with one, each write below asks first and a refusal stops that write.
 */
interface ExternalIssuePersistencePolicy
{
    /**
     * May a file from the tracker (an attachment, or the private copy kept with `--details-dir`) be written at
     * `$path`? `$path` is absolute, with its directory resolved. Return null to allow, or the reason shown when not.
     */
    public function localCopyRefusal(string $system, string $key, string $path): ?string;

    /**
     * May the issue's text be written into the board's own card files, by `external-update --refresh-briefs`,
     * `--import-missing` or `--refresh-summaries`? Card files are usually committed. Return null to allow, or the reason shown when not.
     */
    public function trackedCopyRefusal(string $system, string $key): ?string;
}
