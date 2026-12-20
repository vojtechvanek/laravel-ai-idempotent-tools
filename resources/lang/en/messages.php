<?php

// These lines are read by the model in place of a tool result. Each one says
// what happened and what to do next, so the model has no reason to retry.

return [

    'already_done' => 'This action already ran earlier and was not repeated. Its original result: :result',

    'conflict' => 'Refused: the action [:key] is already claimed with different arguments, so it was not run. Do not retry; ask the user how to proceed.',

    'in_progress' => 'The action [:key] has been in progress since :since and has not finished yet. It was not started a second time. Do not retry now; tell the user it is still being processed.',

    'outcome_unknown' => 'Outcome unknown: the action [:key] was started at :since but no result was recorded. It may or may not have happened. It was NOT run again. Do not retry it; tell the user it needs to be checked.',

    'not_claimed' => 'The action [:key] could not be claimed because another attempt was finishing at the same moment. It was not run here. Tell the user; do not retry immediately.',

];
