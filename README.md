# Idempotent tools for the Laravel AI SDK

[![tests](https://github.com/vojtechvanek/laravel-ai-idempotent-tools/actions/workflows/tests.yml/badge.svg)](https://github.com/vojtechvanek/laravel-ai-idempotent-tools/actions/workflows/tests.yml)

Makes a [laravel/ai](https://github.com/laravel/ai) tool with a side effect run at most once per business key, even when the job is retried, the approval is submitted twice, or the model calls the tool again.

## The problem

Your support agent has a `RefundOrder` tool. The tool calls the payment API, the refund goes through, and the queue worker is killed before the job finishes. The queue retries the job, the agent runs again, the model asks for the same refund, and the customer is refunded twice.

The same happens when a user double-clicks Approve on a tool that needs approval, and when the model repeats a tool call under a new call ID. Nothing in the tool itself knows the refund has already happened.

Reproduced on laravel/ai 1.6 with a small Laravel app, a fake model and the same tool with and without the trait:

| Situation | Without the package | With the package |
| --- | --- | --- |
| Approve clicked twice | 2 refunds | 1 refund |
| Worker killed after the refund, job retried | 2 refunds | 1 refund |

## Installation

```bash
composer require vojtechvanek/laravel-ai-idempotent-tools

php artisan vendor:publish --tag=idempotent-tools-migrations
php artisan migrate
```

Requires PHP 8.3+, Laravel 12 or 13 and laravel/ai 1.4+.

## Usage

Add the `RunsOnce` trait to the tool, move the body of `handle()` to `perform()`, and say what makes the action unique:

```php
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use VojtechVanek\IdempotentTools\RunsOnce;

class RefundOrder implements Tool
{
    use RunsOnce;

    protected function idempotencyKey(Request $request): string
    {
        return 'refund:'.$request['orderId'];
    }

    protected function perform(Request $request): string
    {
        $refund = Payments::refund($request['orderId'], $request['amount']);

        return "Refunded {$refund->amount} to order {$request['orderId']}.";
    }

    // description() and schema() as usual
}
```

Build the key from business fields, not from the tool call ID. A model that retries the same refund sends a new call ID, and the key must stay the same.

The key defines what counts as the same action. `refund:A-1001` allows one refund per order, ever. If an order may be refunded in parts, put what makes each part distinct into the key, such as the ID of the refund request.

Before `perform()` runs, the package inserts and commits a claim row for the key. Only the call that inserted the row runs the effect.

### What a repeat is told

A repeated call does not run `perform()`. The model receives one of these as the tool result:

| Stored state | Tool result |
| --- | --- |
| Done | `This action already ran earlier and was not repeated. Its original result: Refunded 490 to order A-1001.` |
| Started recently, no result yet | `The action [refund:A-1001] has been in progress since 2026-12-20T10:00:00+00:00 and has not finished yet. It was not started a second time. ...` |
| No result, and old or failed | `Outcome unknown: the action [refund:A-1001] was started at 2026-12-20T10:00:00+00:00 but no result was recorded. It may or may not have happened. It was NOT run again. ...` |

Before answering "in progress", a repeat waits up to `wait` seconds for the first call to finish, so the second click of a double click normally gets the stored result.

A repeat of the key with different arguments is refused with `already claimed with different arguments`. By default all arguments are compared. To compare only some, override `fingerprint()`:

```php
protected function fingerprint(Request $request): array
{
    return ['orderId' => $request['orderId'], 'amount' => (int) $request['amount']];
}
```

The comparison ignores key order and treats `490` and `490.0` as equal. It does not treat `490` and `"490"` as equal, nor a missing field and a field set to `null`. Cast in `fingerprint()` if your model is not consistent.

The texts live in a lang file you can publish with `--tag=idempotent-tools-lang`.

### Scope

Keys are unique per scope. The scope defaults to the tool name the model sees, so `refund:A-1001` in `RefundOrder` does not collide with the same key in another tool. Override `idempotencyScope()` when two tools must share one key space.

### When the tool fails

An unexpected exception keeps the key claimed until a person resolves it, because it may have been thrown after the effect. Throw `NotPerformed` from the paths where you know nothing happened.

| `perform()` throws | Claim | Why |
| --- | --- | --- |
| `NotPerformed` | released | You are certain nothing happened, for example the card was declined. The action may be attempted again. |
| `ValidationException` | released | The arguments were rejected before the effect. laravel/ai returns the errors to the model. |
| `OutcomeUnknown` | kept as unknown | You cannot tell, for example the payment API timed out. The model gets the "outcome unknown" text instead of an error. |
| anything else | kept as unknown, rethrown | The exception may have come after the effect. |

```php
use VojtechVanek\IdempotentTools\Exceptions\NotPerformed;
use VojtechVanek\IdempotentTools\Exceptions\OutcomeUnknown;

try {
    $refund = Payments::refund($orderId, $amount);
} catch (CardDeclined $exception) {
    throw new NotPerformed('The card was declined.', previous: $exception);
} catch (ConnectionException $exception) {
    throw new OutcomeUnknown('The payment API timed out.', previous: $exception);
}
```

## Resolving unknown outcomes

A claim without a result is never run again automatically. A crashed worker and a slow one look the same from outside, so a person checks the real system and records what happened.

```bash
php artisan idempotent-tools:pending
php artisan idempotent-tools:resolve RefundOrder refund:A-1001 --done="Refund of 490 confirmed in the bank."
php artisan idempotent-tools:resolve RefundOrder refund:A-1001 --forget
```

`pending` lists every unknown claim, and running claims older than `stale_after`. `--done` stores your text as the result that later repeats receive; the original error stays on the row. `--forget` deletes the claim so the action may run again, and asks for confirmation in production.

Both refuse to touch a claim that is already done unless you pass `--force`, which also skips the production confirmation.

To be told when something needs checking, schedule the command, which exits non-zero with `--fail`, or listen for the events:

```php
Schedule::command('idempotent-tools:pending --fail')
    ->hourly()
    ->onFailure(fn () => Log::critical('Tool actions with an unknown outcome need checking.'));
```

| Event | Dispatched when |
| --- | --- |
| `Events\OutcomeUnknownRecorded` | a claim is kept as unknown after an exception |
| `Events\RepeatPrevented` | a repeated call is answered without running; `$event->answer` says how |

## Testing

`RefreshDatabase` wraps each test in a transaction, and the package refuses to claim inside one. Call the fake to keep claims in memory instead:

```php
use VojtechVanek\IdempotentTools\Ledger;

it('refunds an order once', function () {
    $claims = Ledger::fake();

    RefundAgent::fake([
        new ToolCall('call_1', 'RefundOrder', ['orderId' => 'A-1001', 'amount' => 490]),
        new ToolCall('call_2', 'RefundOrder', ['orderId' => 'A-1001', 'amount' => 490]),
        'Done.',
    ]);

    (new RefundAgent)->prompt('Refund order A-1001');

    expect(Refund::count())->toBe(1)
        ->and($claims->all())->toHaveCount(1);
});
```

## Configuration

```bash
php artisan vendor:publish --tag=idempotent-tools-config
```

| Key | Default | Meaning |
| --- | --- | --- |
| `connection` | `null` (default connection) | Database connection for the claims table. Also `IDEMPOTENT_TOOLS_CONNECTION`. |
| `table` | `idempotent_tool_claims` | Table name, read by the migration and the store. |
| `wait` | `5` | Seconds a repeat waits for a running claim to finish. `0` disables waiting. |
| `stale_after` | `300` | Seconds after which a claim without a result is reported as "outcome unknown" instead of "in progress". Set it above the longest run of your slowest tool. |

## Guarantees and limits

**What it guarantees.** For one scope and key, `perform()` starts at most once for as long as the claim row exists. This holds across processes and servers that share the database.

**It is at-most-once, not exactly-once.** If the process dies after the claim and before the effect, the effect never happened and the claim remains. The package cannot know that, so it reports "outcome unknown" and waits for a person.

**The retention window is yours.** Claims are kept until you delete them. `php artisan idempotent-tools:prune --days=90` deletes done claims older than 90 days, and after that the same key may run again. Unknown and running claims are never pruned. The stored result is the tool's output in plain text, so treat the table like any other place that may hold personal data.

**It stops the second effect, not the second model turn.** The retried job still calls the model and pays for the tokens. The model then receives the stored result in place of a new effect.

**Why not `Cache::lock()` or a unique index in the tool.** A lock expires and leaves no trace after a crash, so the retry runs the effect again. A bare unique index stops the duplicate but gives the model a database error, which it reads as a reason to retry. The package adds the stored result, the unknown state and the message the model receives.

**It does not make the external call idempotent.** If your payment provider accepts an idempotency key, send one as well. The two protect against different failures.

**Not for `AgentTool` or sub-agent tools.** The trait wraps `handle()`, and laravel/ai streams sub-agents through `stream()`, which would bypass it. Guard the side-effecting tools inside the sub-agent instead.

**Databases.** SQLite, MySQL 8 and PostgreSQL 16 run in CI; MariaDB 11 was tested locally. SQL Server is not supported, because Laravel has no `insertOrIgnore` for it. The key is stored as a SHA-256 hash under the unique index, so long keys and keys that differ only in case or accents stay distinct on every engine.

**Transactions.** A claim made inside an open transaction would be invisible to other workers and would vanish on rollback while the refund stayed. The package throws a `LogicException` in that case. If your tools run inside transactions, give the claims a separate connection:

```php
// config/database.php: a second entry with the same settings as your main connection
'claims' => ['driver' => 'mysql', /* ... */],
```

```dotenv
IDEMPOTENT_TOOLS_CONNECTION=claims
```

A separate connection is the right choice for external effects such as payments and emails. It is the wrong choice when the effect is a write to your own database inside the caller's transaction: if that transaction rolls back, the write is gone and the claim still says done.

## Related work

**[laravel/ai #1299](https://github.com/laravel/ai/pull/1299)** (open at the time of writing) claims approved tool calls in the conversation store before a resume runs them. It fixes the double approval inside the SDK, for every approvable tool, with no change to the tool. It is keyed by the tool call ID, so it does not cover a queue retry of a tool that needs no approval, or a model repeating the call under a new ID. If it is merged, use both: this package covers the cases a call ID cannot.

**[obaid/laravel-clutch](https://github.com/obaid/laravel-clutch)** is an agent harness with durable sessions, resumable runs, approvals and budgets. It includes an idempotency ledger with a similar design, for tools passed through `Clutch::policy()`, and currently requires laravel/ai 0.11. Choose it when you want the whole runtime. This package does one thing and works with a plain laravel/ai agent.

## License

MIT. See [LICENSE](LICENSE).
