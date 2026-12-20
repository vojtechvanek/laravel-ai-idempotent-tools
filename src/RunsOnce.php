<?php

namespace VojtechVanek\IdempotentTools;

use Illuminate\Container\Container;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Stringable;

/**
 * For a laravel/ai tool with a side effect: implement perform() instead of
 * handle(). Build the key from the business fields that make the action
 * unique, not from the tool call ID, which changes when the model retries.
 *
 * @phpstan-require-implements Tool
 */
trait RunsOnce
{
    abstract protected function idempotencyKey(Request $request): string;

    abstract protected function perform(Request $request): Stringable|string;

    public function handle(Request $request): Stringable|string
    {
        return Container::getInstance()->make(Ledger::class)->run(
            $this->idempotencyScope(),
            $this->idempotencyKey($request),
            $this->fingerprint($request),
            fn () => $this->perform($request),
        );
    }

    /**
     * The tool name rather than the class, so a class can be moved or renamed without losing its claims.
     */
    protected function idempotencyScope(): string
    {
        return ToolNameResolver::resolve($this);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function fingerprint(Request $request): array
    {
        return $request->toArray();
    }
}
