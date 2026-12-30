<?php

declare(strict_types=1);

namespace voku\AgentLearning;

enum Action: string
{
    case NO_DURABLE_LEARNING = 'NO_DURABLE_LEARNING';
    case ADD = 'ADD';
    case DELETE = 'DELETE';
    case REPLACE = 'REPLACE';
    case REJECT = 'REJECT';

    /** A conclusion that nothing must change, or that wording must not come back, changes no guidance. */
    public function canBeApproved(): bool
    {
        return $this !== self::NO_DURABLE_LEARNING && $this !== self::REJECT;
    }
}
