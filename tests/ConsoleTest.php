<?php

use VojtechVanek\IdempotentTools\Exceptions\OutcomeUnknown;
use VojtechVanek\IdempotentTools\Fingerprint;
use VojtechVanek\IdempotentTools\Tests\Fixtures\RefundOrder;

function unknownRefund(string $key = 'refund:A-1001'): void
{
    ledger()->run('RefundOrder', $key, [], fn () => throw new OutcomeUnknown('payment API timed out'));
}

it('lists unknown claims whatever their age, and running claims only when old', function () {
    unknownRefund('refund:unknown');
    store()->claim('RefundOrder', 'refund:young', Fingerprint::of([]));

    $this->artisan('idempotent-tools:pending')
        ->expectsOutputToContain('refund:unknown')
        ->doesntExpectOutputToContain('refund:young')
        ->assertSuccessful();

    $this->travel(10)->minutes();

    $this->artisan('idempotent-tools:pending')
        ->expectsOutputToContain('refund:young')
        ->assertSuccessful();
});

it('lists young running claims when asked to', function () {
    store()->claim('RefundOrder', 'refund:young', Fingerprint::of([]));

    $this->artisan('idempotent-tools:pending', ['--older-than' => 0])
        ->expectsOutputToContain('refund:young');
});

it('exits non-zero for a scheduled check only when something is pending', function () {
    $this->artisan('idempotent-tools:pending', ['--fail' => true])
        ->expectsOutputToContain('Nothing to check.')
        ->assertSuccessful();

    unknownRefund();

    $this->artisan('idempotent-tools:pending', ['--fail' => true])->assertFailed();
});

it('records the real outcome and keeps the original error', function () {
    unknownRefund();

    $this->artisan('idempotent-tools:resolve', ['scope' => 'RefundOrder', 'key' => 'refund:A-1001', '--done' => 'Refund 490 found in the bank.'])
        ->assertSuccessful();

    expect(refund([]))->toContain('Refund 490 found in the bank.')
        ->and(RefundOrder::$refunds)->toBe(0)
        ->and(claims()->value('error'))->toBe('payment API timed out')
        ->and(claims()->value('resolved_at'))->not->toBeNull();
});

it('forgets a claim so the action may run again', function () {
    unknownRefund();

    $this->artisan('idempotent-tools:resolve', ['scope' => 'RefundOrder', 'key' => 'refund:A-1001', '--forget' => true])
        ->assertSuccessful();

    expect(refund([]))->toBe('Refunded.');
});

it('asks before forgetting in production', function () {
    unknownRefund();
    $this->app['env'] = 'production';

    $this->artisan('idempotent-tools:resolve', ['scope' => 'RefundOrder', 'key' => 'refund:A-1001', '--forget' => true])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed()
        ->run();

    // Back to testing, or the migration rollback after the test asks for confirmation too.
    $this->app['env'] = 'testing';

    expect(claims()->count())->toBe(1);
});

it('changes a done claim only with --force', function (array $option) {
    refund();
    $arguments = ['scope' => 'RefundOrder', 'key' => 'refund:A-1001', ...$option];

    $this->artisan('idempotent-tools:resolve', $arguments)
        ->expectsOutputToContain('already done')
        ->assertFailed();

    expect(claims()->value('result'))->toBe('Refunded.');

    $this->artisan('idempotent-tools:resolve', [...$arguments, '--force' => true])->assertSuccessful();

    expect(claims()->value('result'))->not->toBe('Refunded.');
})->with([
    '--done' => [['--done' => 'Reversed by the bank.']],
    '--forget' => [['--forget' => true]],
]);

it('fails for a missing claim', function () {
    $this->artisan('idempotent-tools:resolve', ['scope' => 'RefundOrder', 'key' => 'refund:missing', '--done' => 'x'])
        ->expectsOutputToContain('No claim found')
        ->assertFailed();
});

it('requires exactly one of --done and --forget', function (array $options) {
    unknownRefund();

    $this->artisan('idempotent-tools:resolve', ['scope' => 'RefundOrder', 'key' => 'refund:A-1001', ...$options])
        ->assertExitCode(2);

    expect(claims()->value('status'))->toBe('unknown');
})->with([
    'neither' => [[]],
    'both' => [['--done' => 'x', '--forget' => true]],
]);

it('prunes only done claims older than the given number of days', function () {
    refund(key: 'refund:old');
    unknownRefund('refund:old-unknown');
    $this->travel(31)->days();
    refund(key: 'refund:recent');

    $this->artisan('idempotent-tools:prune', ['--days' => 30])
        ->expectsOutputToContain('Pruned 1 done claims.')
        ->assertSuccessful();

    expect(claims()->pluck('key')->all())->toEqualCanonicalizing(['refund:old-unknown', 'refund:recent']);
});

it('does not prune without a retention window', function (array $options) {
    refund();

    $this->artisan('idempotent-tools:prune', $options)->assertExitCode(2);

    expect(claims()->count())->toBe(1);
})->with([
    'missing' => [[]],
    'zero' => [['--days' => 0]],
    'not a number' => [['--days' => 'all']],
]);
