<?php

namespace VojtechVanek\IdempotentTools\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;

class ResolveCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'idempotent-tools:resolve
        {scope : The scope shown by idempotent-tools:pending, by default the tool name}
        {key : The idempotency key}
        {--done= : What really happened; later repeats receive this text as the result}
        {--forget : The effect did not happen; remove the claim so the action may run again}
        {--force : Also change a claim that is already done, and skip the confirmation in production}';

    protected $description = 'Record what really happened to a tool action with an unknown outcome';

    public function handle(ClaimStore $store): int
    {
        $outcome = $this->option('done');
        $forget = (bool) $this->option('forget');

        if (is_string($outcome) === $forget) {
            $this->components->error('Pass exactly one of --done="what happened" or --forget.');

            return self::INVALID;
        }

        $scope = $this->text('scope');
        $key = $this->text('key');
        $force = (bool) $this->option('force');

        if ($forget && ! $this->confirmToProceed('Forgetting a claim allows the action to run again')) {
            return self::FAILURE;
        }

        $changed = is_string($outcome)
            ? $store->resolve($scope, $key, $outcome, $force)
            : $store->forget($scope, $key, $force);

        if ($changed) {
            $this->components->info($forget ? 'Forgotten. The action may run again.' : 'Resolved.');

            return self::SUCCESS;
        }

        $this->components->error($store->find($scope, $key) === null
            ? "No claim found for scope [{$scope}] and key [{$key}]."
            : 'That claim is already done. Pass --force to change it anyway.');

        return self::FAILURE;
    }

    private function text(string $argument): string
    {
        $value = $this->argument($argument);

        return is_string($value) ? $value : '';
    }
}
