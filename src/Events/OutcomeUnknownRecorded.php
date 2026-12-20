<?php

namespace VojtechVanek\IdempotentTools\Events;

use Throwable;
use VojtechVanek\IdempotentTools\Claim;

final readonly class OutcomeUnknownRecorded
{
    public function __construct(
        public Claim $claim,
        public Throwable $exception,
    ) {}
}
