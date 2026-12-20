<?php

namespace VojtechVanek\IdempotentTools;

/**
 * What a repeated call is told. The value is the key of the lang line.
 */
enum Answer: string
{
    case AlreadyDone = 'already_done';
    case Conflict = 'conflict';
    case InProgress = 'in_progress';
    case OutcomeUnknown = 'outcome_unknown';
}
