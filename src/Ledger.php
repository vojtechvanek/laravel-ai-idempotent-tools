<?php

namespace VojtechVanek\IdempotentTools;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Stringable;
use Throwable;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;
use VojtechVanek\IdempotentTools\Events\OutcomeUnknownRecorded;
use VojtechVanek\IdempotentTools\Events\RepeatPrevented;
use VojtechVanek\IdempotentTools\Exceptions\NotPerformed;
use VojtechVanek\IdempotentTools\Exceptions\OutcomeUnknown;
use VojtechVanek\IdempotentTools\Stores\InMemoryClaimStore;

/**
 * Runs a side effect at most once per scope and key.
 *
 * The key is claimed with a committed row before the effect runs. A claim
 * without a result is never taken over: nothing can tell a crashed worker
 * from a slow one, so a person decides what happened.
 */
class Ledger
{
    private const POLL_MILLISECONDS = 200;

    private const MAX_SCOPE_LENGTH = 255;

    public function __construct(
        private ClaimStore $store,
        private Dispatcher $events,
        private ExceptionHandler $exceptions,
        private Translator $translator,
        private Repository $config,
    ) {}

    public static function fake(): InMemoryClaimStore
    {
        $container = Container::getInstance();
        $container->instance(ClaimStore::class, $store = new InMemoryClaimStore);
        $container->make(Repository::class)->set('idempotent-tools.wait', 0);

        return $store;
    }

    /**
     * @param  array<array-key, mixed>  $fingerprint
     * @param  Closure(): (Stringable|string)  $perform
     */
    public function run(string $scope, string $key, array $fingerprint, Closure $perform): string
    {
        if (strlen($scope) > self::MAX_SCOPE_LENGTH) {
            throw new InvalidArgumentException('An idempotency scope may not be longer than '.self::MAX_SCOPE_LENGTH.' bytes.');
        }

        $fingerprint = Fingerprint::of($fingerprint);
        $claim = $this->store->claim($scope, $key, $fingerprint);

        if ($claim === null) {
            $existing = $this->waitForOutcome($scope, $key, $fingerprint);

            if ($existing !== null) {
                return $this->answerRepeat($existing, $fingerprint);
            }

            // The holder released its claim, so its effect did not happen and one more attempt is safe.
            $claim = $this->store->claim($scope, $key, $fingerprint);
        }

        if ($claim === null) {
            return $this->translator->get('idempotent-tools::messages.not_claimed', ['key' => $key]);
        }

        return $this->perform($claim, $perform);
    }

    /**
     * @param  Closure(): (Stringable|string)  $perform
     */
    private function perform(Claim $claim, Closure $perform): string
    {
        try {
            $result = $perform();
        } catch (NotPerformed|ValidationException $exception) {
            $this->write($claim, 'release', fn (): bool => $this->store->release($claim));

            throw $exception;
        } catch (Throwable $exception) {
            // Any other failure may have come after the effect, so the claim stays.
            $this->write($claim, 'mark as unknown', fn (): bool => $this->store->markUnknown($claim, $this->describe($exception)));
            $this->events->dispatch(new OutcomeUnknownRecorded($claim, $exception));

            if (! $exception instanceof OutcomeUnknown) {
                throw $exception;
            }

            // Returned, not thrown: a failed tool call invites the model to try again.
            return $this->message(Answer::OutcomeUnknown, $claim);
        }

        // Cast outside the try: a result that cannot be rendered must not release the claim.
        $result = (string) $result;

        // The effect has happened, so a failed write must not turn it into a failed tool call.
        $this->write($claim, 'complete', fn (): bool => $this->store->complete($claim, $result));

        return $result;
    }

    private function waitForOutcome(string $scope, string $key, string $fingerprint): ?Claim
    {
        $polls = (int) ceil((int) $this->config->get('idempotent-tools.wait') * 1000 / self::POLL_MILLISECONDS);

        while (true) {
            $existing = $this->store->find($scope, $key);

            $mayStillFinish = $existing !== null
                && $existing->status === Status::Running
                && $existing->fingerprint === $fingerprint
                && ! $this->isStale($existing);

            if (! $mayStillFinish || $polls-- <= 0) {
                return $existing;
            }

            Sleep::for(self::POLL_MILLISECONDS)->milliseconds();
        }
    }

    private function answerRepeat(Claim $existing, string $fingerprint): string
    {
        $answer = match (true) {
            $existing->fingerprint !== $fingerprint => Answer::Conflict,
            $existing->status === Status::Done => Answer::AlreadyDone,
            $existing->status === Status::Running && ! $this->isStale($existing) => Answer::InProgress,
            default => Answer::OutcomeUnknown,
        };

        $this->events->dispatch(new RepeatPrevented($existing, $answer));

        return $this->message($answer, $existing);
    }

    private function isStale(Claim $claim): bool
    {
        return $claim->startedAt->diffInSeconds(Carbon::now()) >= (int) $this->config->get('idempotent-tools.stale_after');
    }

    private function message(Answer $answer, Claim $claim): string
    {
        return $this->translator->get("idempotent-tools::messages.{$answer->value}", [
            'key' => $claim->key,
            'since' => $claim->startedAt->toIso8601String(),
            'result' => $claim->result ?? '',
        ]);
    }

    private function describe(Throwable $exception): string
    {
        return $exception instanceof OutcomeUnknown
            ? $exception->getMessage()
            : $exception::class.': '.$exception->getMessage();
    }

    /**
     * @param  Closure(): bool  $write
     */
    private function write(Claim $claim, string $action, Closure $write): void
    {
        try {
            if (! $write()) {
                $this->exceptions->report(new RuntimeException(
                    "Could not {$action} the idempotency claim [{$claim->scope}] [{$claim->key}]: it was resolved or removed while the tool was running."
                ));
            }
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);
        }
    }
}
