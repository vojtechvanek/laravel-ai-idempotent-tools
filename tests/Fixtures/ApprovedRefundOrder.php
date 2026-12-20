<?php

namespace VojtechVanek\IdempotentTools\Tests\Fixtures;

use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;

class ApprovedRefundOrder extends RefundOrder implements Approvable
{
    use InteractsWithApprovals;

    public function name(): string
    {
        return 'RefundOrder';
    }
}
