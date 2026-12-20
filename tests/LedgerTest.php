<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use VojtechVanek\IdempotentTools\Answer;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;
use VojtechVanek\IdempotentTools\Events\OutcomeUnknownRecorded;
use VojtechVanek\IdempotentTools\Events\RepeatPrevented;
use VojtechVanek\IdempotentTools\Exceptions\NotPerformed;
use VojtechVanek\IdempotentTools\Exceptions\OutcomeUnknown;
use VojtechVanek\IdempotentTools\Fingerprint;
use VojtechVanek\IdempotentTools\Stores\InMemoryClaimStore;
use VojtechVanek\IdempotentTools\Tests\Fixtures\RefundOrder;

const FIELDS = ['orderId' => 'A-1001', 'amount' => 490];

function crashedClaim(): void
{
    store()->claim('RefundOrder', 'refund:A-1001', Fingerprint::of(FIELDS));
}

it('runs the effect and stores its result', function () {
    expect(refund())->toBe('Refunded.')
        ->and(RefundOrder::$refunds)->toBe(1)
        ->and(claims()->value('status'))->toBe('done')
        ->and(claims()->value('result'))->toBe('Refunded.');
});

it('answers a repeat with the stored result instead of running again', function () {
    Event::fake([RepeatPrevented::class]);
    refund();

    expect(refund())->toBe('This action already ran earlier and was not repeated. Its original result: Refunded.')
        ->and(RefundOrder::$refunds)->toBe(1);

    Event::assertDispatched(fn (RepeatPrevented $event) => $event->answer === Answer::AlreadyDone
        && $event->claim->key === 'refund:A-1001');
});

it('treats reordered fields and integral floats as the same action', function () {
    refund();

    expect(refund(['amount' => 490.0, 'orderId' => 'A-1001']))->toStartWith('This action already ran earlier');
});

it('refuses the same key with different arguments', function (array $fields) {
    Event::fake([RepeatPrevented::class]);
    refund();

    expect(refund($fields))->toContain('already claimed with different arguments')
        ->and(RefundOrder::$refunds)->toBe(1);

    Event::assertDispatched(fn (RepeatPrevented $event) => $event->answer === Answer::Conflict);
})->with([
    'another amount' => [['orderId' => 'A-1001', 'amount' => 4900]],
    'a numeric string' => [['orderId' => 'A-1001', 'amount' => '490']],
    'an extra null field' => [['orderId' => 'A-1001', 'amount' => 490, 'note' => null]],
]);

it('keeps keys of different scopes apart', function () {
    refund(scope: 'RefundOrder');
    refund(scope: 'CancelOrder');

    expect(RefundOrder::$refunds)->toBe(2);
});

it('tells long, case-variant and accent-variant keys apart', function (string $first, string $second) {
    refund(key: $first);
    refund(key: $second);

    expect(RefundOrder::$refunds)->toBe(2)
        ->and(claims()->pluck('key')->all())->toEqualCanonicalizing([$first, $second]);
})->with([
    'case' => ['refund:a-1001', 'refund:A-1001'],
    'accent' => ['refund:zakaznik', 'refund:zákazník'],
    'trailing space' => ['refund:A-1001', 'refund:A-1001 '],
    'long' => [str_repeat('k', 5000).'1', str_repeat('k', 5000).'2'],
]);

it('rejects a scope that would not fit its column', function () {
    refund(scope: str_repeat('s', 256));
})->throws(InvalidArgumentException::class);

it('does not claim when the fingerprint cannot be encoded', function () {
    expect(fn () => refund(['amount' => NAN]))->toThrow(JsonException::class)
        ->and(claims()->count())->toBe(0);
});

it('casts a Stringable result', function () {
    $result = ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, fn () => str('Refunded.'));

    expect($result)->toBe('Refunded.')
        ->and(claims()->value('result'))->toBe('Refunded.');
});

it('keeps the claim when the tool throws after the effect', function () {
    Event::fake([OutcomeUnknownRecorded::class]);

    $failing = fn () => ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, function () {
        RefundOrder::$refunds++;

        throw new RuntimeException('could not write the audit log');
    });

    expect($failing)->toThrow(RuntimeException::class, 'could not write the audit log')
        ->and(claims()->value('status'))->toBe('unknown')
        ->and(claims()->value('error'))->toBe('RuntimeException: could not write the audit log')
        ->and(refund())->toStartWith('Outcome unknown')
        ->and(RefundOrder::$refunds)->toBe(1);

    Event::assertDispatched(fn (OutcomeUnknownRecorded $event) => $event->exception instanceof RuntimeException
        && $event->claim->key === 'refund:A-1001');
});

it('releases the claim when the tool says the effect was not performed', function () {
    $declined = fn () => ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, function () {
        throw new NotPerformed('card declined', previous: new RuntimeException('402'));
    });

    expect($declined)->toThrow(NotPerformed::class, 'card declined')
        ->and(claims()->count())->toBe(0)
        ->and(refund())->toBe('Refunded.');
});

it('releases the claim on a validation error', function () {
    $invalid = fn () => ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, function () {
        throw ValidationException::withMessages(['amount' => 'The amount must be positive.']);
    });

    expect($invalid)->toThrow(ValidationException::class)
        ->and(claims()->count())->toBe(0);
});

it('returns a message with the real start time when the tool reports an unknown outcome', function () {
    Event::fake([OutcomeUnknownRecorded::class]);
    $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));

    $answer = ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, function () {
        $this->travel(30)->seconds();

        throw new OutcomeUnknown('payment API timed out');
    });

    expect($answer)->toStartWith('Outcome unknown')->toContain('2026-12-20T10:00:00+00:00')
        ->and(claims()->value('status'))->toBe('unknown')
        ->and(claims()->value('error'))->toBe('payment API timed out')
        ->and(refund())->toStartWith('Outcome unknown')
        ->and(RefundOrder::$refunds)->toBe(0);

    Event::assertDispatched(OutcomeUnknownRecorded::class);
});

it('reports a young running claim as in progress, after waiting for it', function () {
    Sleep::fake();
    Event::fake([RepeatPrevented::class]);
    crashedClaim();

    expect(refund())->toContain('has been in progress since')->toContain('+00:00')
        ->and(RefundOrder::$refunds)->toBe(0);

    Sleep::assertSleptTimes(25);
    Event::assertDispatched(fn (RepeatPrevented $event) => $event->answer === Answer::InProgress);
});

it('does not wait when waiting is disabled', function () {
    Sleep::fake();
    config(['idempotent-tools.wait' => 0]);
    crashedClaim();

    expect(refund())->toContain('has been in progress since');

    Sleep::assertNeverSlept();
});

it('hands the loser of a double click the result once the winner finishes', function () {
    Sleep::fake();
    $winner = store()->claim('RefundOrder', 'refund:A-1001', Fingerprint::of(FIELDS));
    Sleep::whenFakingSleep(fn () => store()->complete($winner, 'Refunded.'));

    expect(refund())->toBe('This action already ran earlier and was not repeated. Its original result: Refunded.')
        ->and(RefundOrder::$refunds)->toBe(0);

    Sleep::assertSleptTimes(1);
});

it('claims again when the holder releases its claim during the wait', function () {
    Sleep::fake();
    $holder = store()->claim('RefundOrder', 'refund:A-1001', Fingerprint::of(FIELDS));
    Sleep::whenFakingSleep(fn () => store()->release($holder));

    expect(refund())->toBe('Refunded.')
        ->and(RefundOrder::$refunds)->toBe(1);
});

it('says the action could not be claimed when the retry loses as well', function () {
    app()->instance(ClaimStore::class, new class extends InMemoryClaimStore
    {
        public function claim(string $scope, string $key, string $fingerprint): null
        {
            return null;
        }
    });

    expect(refund())->toStartWith('The action [refund:A-1001] could not be claimed')
        ->and(RefundOrder::$refunds)->toBe(0);
});

it('never takes over a stale running claim', function () {
    Sleep::fake();
    Event::fake([RepeatPrevented::class]);
    crashedClaim();
    $this->travel(10)->minutes();

    expect(refund())->toStartWith('Outcome unknown')->toContain('NOT run again')
        ->and(RefundOrder::$refunds)->toBe(0)
        ->and(claims()->value('status'))->toBe('running');

    Sleep::assertNeverSlept();
    Event::assertDispatched(fn (RepeatPrevented $event) => $event->answer === Answer::OutcomeUnknown);
});

it('returns the result and reports the error when storing the result fails', function () {
    Exceptions::fake();
    Sleep::fake();
    app()->instance(ClaimStore::class, new class extends InMemoryClaimStore
    {
        public function complete($claim, string $result): bool
        {
            throw new RuntimeException('database has gone away');
        }
    });

    expect(refund())->toBe('Refunded.')
        ->and(refund())->toContain('has been in progress since')
        ->and(RefundOrder::$refunds)->toBe(1);

    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'database has gone away');
});

it('does not let a slow worker overwrite a claim that a person resolved meanwhile', function () {
    Exceptions::fake();

    $result = ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, function () {
        store()->resolve('RefundOrder', 'refund:A-1001', 'Checked by hand: refunded.');

        return 'Refunded.';
    });

    expect($result)->toBe('Refunded.')
        ->and(claims()->value('result'))->toBe('Checked by hand: refunded.');

    Exceptions::assertReported(fn (RuntimeException $exception) => str_contains($exception->getMessage(), 'resolved or removed while the tool was running'));
});

it('does not let a slow worker touch a claim that was forgotten and claimed again', function () {
    Exceptions::fake();

    ledger()->run('RefundOrder', 'refund:A-1001', FIELDS, function () {
        store()->forget('RefundOrder', 'refund:A-1001');
        crashedClaim();

        return 'Refunded.';
    });

    expect(claims()->value('status'))->toBe('running')
        ->and(claims()->value('result'))->toBeNull();

    Exceptions::assertReported(RuntimeException::class);
});

it('refuses to claim inside an open transaction', function () {
    DB::transaction(fn () => refund());
})->throws(LogicException::class, 'inside an open database transaction');

it('claims on its own connection while the default one is in a transaction', function () {
    config(['database.connections.claims' => config('database.connections.'.config('database.default'))]);
    config(['idempotent-tools.connection' => 'claims']);

    DB::transaction(fn () => refund());
    DB::transaction(fn () => refund());

    expect(RefundOrder::$refunds)->toBe(1)
        ->and(DB::connection('claims')->table(config('idempotent-tools.table'))->value('status'))->toBe('done');
});
