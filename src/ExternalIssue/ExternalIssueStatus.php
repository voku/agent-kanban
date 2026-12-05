<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/**
 * An issue's status as the tracker states it explicitly, translated by the host's adapter. `Unknown` means the
 * tracker gave no authoritative answer for that key (not found, not readable, or not decided); it is never closure.
 */
enum ExternalIssueStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Unknown = 'unknown';
}
