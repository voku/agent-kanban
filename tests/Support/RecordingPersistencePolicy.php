<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Support;

use voku\AgentKanban\ExternalIssue\ExternalIssuePersistencePolicy;

/** Refuses what it is told to and records every question, so a test sees what was asked, with which path. */
final class RecordingPersistencePolicy implements ExternalIssuePersistencePolicy
{
    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly ?string $localRefusal = null, private readonly ?string $trackedRefusal = null)
    {
    }

    public function localCopyRefusal(string $system, string $key, string $path): ?string
    {
        $this->asked[] = sprintf('local %s:%s %s', $system, $key, $path);

        return $this->localRefusal;
    }

    public function trackedCopyRefusal(string $system, string $key, string $boardRoot): ?string
    {
        $this->asked[] = sprintf('tracked %s:%s %s', $system, $key, $boardRoot);

        return $this->trackedRefusal;
    }
}
