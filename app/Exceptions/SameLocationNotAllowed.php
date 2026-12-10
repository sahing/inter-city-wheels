<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a One Way trip uses the same pickup and destination location.
 */
class SameLocationNotAllowed extends RuntimeException
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
    ) {
        parent::__construct('Pickup and destination cannot be the same location for One Way trips.');
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}
