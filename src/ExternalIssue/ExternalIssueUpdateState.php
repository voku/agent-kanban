<?php

declare(strict_types=1);

namespace voku\AgentKanban\ExternalIssue;

enum ExternalIssueUpdateState: string
{
    /** A difference the update reports and never changes. */
    case Noted = 'noted';

    /** Preview: `--apply` would write this. */
    case Planned = 'planned';

    case Applied = 'applied';

    /** Board policy, a concurrent edit or the tracker prevented the change; the card is as it was. */
    case Refused = 'refused';
}
