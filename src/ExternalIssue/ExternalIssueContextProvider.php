<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/**
 * Optional, read-only companion of {@see ExternalIssueProvider}: an adapter that can read one whole issue (text,
 * comments, attachment references) implements it. Like the provider it is host-supplied; this package performs no
 * network call and holds no credentials.
 */
interface ExternalIssueContextProvider
{
    /** The same identifier as {@see ExternalIssueProvider::systemName()}, e.g. `"github"`. */
    public function systemName(): string;

    /**
     * Throw when the issue itself cannot be read. When only a part is missing (a comment page, for example), return
     * the rest and name the gap in {@see ExternalIssueContext::$gaps}.
     */
    public function issueContext(string $key): ExternalIssueContext;

    /**
     * The bytes of one attachment this provider listed for the issue. Implementations contact only hosts the tracker
     * itself serves files from, never an arbitrary URL found in issue text, and stop reading after `$maxBytes`.
     * Throw when the content is missing, not accessible or too large.
     */
    public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string;
}
