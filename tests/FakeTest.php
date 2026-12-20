<?php

use Illuminate\Support\Facades\DB;
use VojtechVanek\IdempotentTools\Exceptions\NotPerformed;
use VojtechVanek\IdempotentTools\Exceptions\OutcomeUnknown;
use VojtechVanek\IdempotentTools\Ledger;
use VojtechVanek\IdempotentTools\Status;
use VojtechVanek\IdempotentTools\Tests\Fixtures\RefundOrder;

it('works inside a transaction and leaves the database alone', function () {
    $store = Ledger::fake();

    DB::transaction(function () {
        refund();
        refund();
    });

    expect(RefundOrder::$refunds)->toBe(1)
        ->and(claims()->count())->toBe(0)
        ->and($store->all())->toHaveCount(1)
        ->and($store->find('RefundOrder', 'refund:A-1001')->status)->toBe(Status::Done);
});

it('follows the same rules as the database store', function () {
    $store = Ledger::fake();

    ledger()->run('RefundOrder', 'unknown', [], fn () => throw new OutcomeUnknown('timeout'));
    rescue(fn () => ledger()->run('RefundOrder', 'declined', [], fn () => throw new NotPerformed('declined')), report: false);
    refund(key: 'done');

    expect($store->find('RefundOrder', 'unknown')->status)->toBe(Status::Unknown)
        ->and($store->find('RefundOrder', 'declined'))->toBeNull()
        ->and(refund(['amount' => 1], key: 'done'))->toContain('different arguments')
        ->and($store->resolve('RefundOrder', 'done', 'changed'))->toBeFalse()
        ->and($store->resolve('RefundOrder', 'unknown', 'Checked: refunded.'))->toBeTrue()
        ->and(refund([], key: 'unknown'))->toContain('Checked: refunded.')
        ->and($store->pending(now()))->toBeEmpty()
        ->and($store->prune(now()->addDay()))->toBe(2);
});
