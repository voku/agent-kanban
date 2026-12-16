<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

/** One line of an {@see ExternalIssueBoardUpdate} report. */
final readonly class ExternalIssueUpdateEntry
{
    public function __construct(
        public ExternalIssueUpdateState $state,
        public string $externalKey,
        public ?string $cardId,
        public string $field,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $reason = null,
    ) {
    }

    /** @return array{state: string, externalKey: string, cardId: string|null, field: string, from: string|null, to: string|null, reason: string|null} */
    public function toArray(): array
    {
        return [
            'state'       => $this->state->value,
            'externalKey' => $this->externalKey,
            'cardId'      => $this->cardId,
            'field'       => $this->field,
            'from'        => $this->from,
            'to'          => $this->to,
            'reason'      => $this->reason,
        ];
    }
}
