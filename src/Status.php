<?php

namespace VojtechVanek\IdempotentTools;

enum Status: string
{
    case Running = 'running';
    case Done = 'done';
    case Unknown = 'unknown';
}
