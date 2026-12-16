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
     * May a file from the tracker be written at `$path`? Asked for an attachment from `card context --output`, with
     * the file's path, and for the private copies of `external-update --details-dir`, with `<details-dir>/<card>`:
     * the card's attachments go below it and its text to `<details-dir>/<card>.json`. `$path` is absolute, with existing directories resolved. A details copy is asked only after
     * {@see trackedCopyRefusal()} allowed the card text, because the card names its copies. Return null to allow, or
     * the reason shown when not.
     */
    public function localCopyRefusal(string $system, string $key, string $path): ?string;

    /**
     * May the issue's text be written into the card files of the board at `$boardRoot`, by `external-update
     * --refresh-briefs`, `--import-missing` or `--refresh-summaries`? Card files are usually committed. `$boardRoot`
     * is the resolved board root the command works on, which `--root` may have moved. Return null to allow, or the
     * reason shown when not.
     */
    public function trackedCopyRefusal(string $system, string $key, string $boardRoot): ?string;
}
