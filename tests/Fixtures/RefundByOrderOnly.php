<?php

namespace VojtechVanek\IdempotentTools\Tests\Fixtures;

use Laravel\Ai\Tools\Request;

class RefundByOrderOnly extends RefundOrder
{
    protected function idempotencyScope(): string
    {
        return 'refunds';
    }

    protected function fingerprint(Request $request): array
    {
        return $request->only('orderId');
    }
}
