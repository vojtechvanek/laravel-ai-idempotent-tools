<?php

return [

    // Use a separate connection if your tools run inside transactions on the
    // default one: a claim must be committed before the side effect starts.
    'connection' => env('IDEMPOTENT_TOOLS_CONNECTION'),

    'table' => 'idempotent_tool_claims',

    // Seconds a repeated call waits for a running claim to finish, so the
    // loser of a double click gets the stored result. 0 disables waiting.
    'wait' => 5,

    // Seconds after which a claim without a result stops being reported as
    // "in progress" and becomes "outcome unknown".
    'stale_after' => 300,

];
