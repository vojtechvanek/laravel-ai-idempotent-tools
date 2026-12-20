<?php

namespace VojtechVanek\IdempotentTools\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use VojtechVanek\IdempotentTools\RunsOnce;

class RefundOrder implements Tool
{
    use RunsOnce;

    public static int $refunds = 0;

    public function description(): string
    {
        return 'Refund an order to the customer.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'orderId' => $schema->string()->required(),
            'amount' => $schema->integer()->required(),
        ];
    }

    protected function idempotencyKey(Request $request): string
    {
        return 'refund:'.$request['orderId'];
    }

    protected function perform(Request $request): string
    {
        self::$refunds++;

        return "Refunded {$request['amount']} for order {$request['orderId']}.";
    }
}
