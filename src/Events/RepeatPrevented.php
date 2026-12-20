<?php

namespace VojtechVanek\IdempotentTools\Events;

use VojtechVanek\IdempotentTools\Answer;
use VojtechVanek\IdempotentTools\Claim;

final readonly class RepeatPrevented
{
    public function __construct(
        public Claim $claim,
        public Answer $answer,
    ) {}
}
