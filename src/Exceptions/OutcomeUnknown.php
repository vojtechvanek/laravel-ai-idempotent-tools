<?php

namespace VojtechVanek\IdempotentTools\Exceptions;

use RuntimeException;

/**
 * Thrown by a tool that cannot tell whether its side effect happened, such as
 * a payment request that timed out. The claim is kept.
 */
class OutcomeUnknown extends RuntimeException {}
