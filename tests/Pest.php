<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;
use VojtechVanek\IdempotentTools\Ledger;
use VojtechVanek\IdempotentTools\Tests\Fixtures\RefundOrder;
use VojtechVanek\IdempotentTools\Tests\TestCase;

uses(TestCase::class)->beforeEach(fn () => RefundOrder::$refunds = 0)->in(__DIR__);

function ledger(): Ledger
{
    return app(Ledger::class);
}

function store(): ClaimStore
{
    return app(ClaimStore::class);
}

function claims(): Builder
{
    return DB::connection(config('idempotent-tools.connection'))->table(config('idempotent-tools.table'));
}

function refund(array $fields = ['orderId' => 'A-1001', 'amount' => 490], string $key = 'refund:A-1001', string $scope = 'RefundOrder'): string
{
    return ledger()->run($scope, $key, $fields, function () {
        RefundOrder::$refunds++;

        return 'Refunded.';
    });
}
