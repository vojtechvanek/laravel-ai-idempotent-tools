<?php

namespace VojtechVanek\IdempotentTools\Exceptions;

use RuntimeException;

/**
 * Thrown by a tool that is certain its side effect did not happen, such as a
 * declined card. The claim is released so the action may be attempted again.
 */
class NotPerformed extends RuntimeException {}
