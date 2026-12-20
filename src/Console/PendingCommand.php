<?php

namespace VojtechVanek\IdempotentTools\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use VojtechVanek\IdempotentTools\Claim;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;

class PendingCommand extends Command
{
    protected $signature = 'idempotent-tools:pending
        {--older-than= : Minutes a running claim must be old to be listed (default: idempotent-tools.stale_after)}
        {--fail : Exit with a non-zero status when anything is listed}';

    protected $description = 'List tool actions whose outcome is unknown and has to be checked by a person';

    public function handle(ClaimStore $store): int
    {
        $claims = $store->pending(Carbon::now()->subSeconds($this->minimumRunningAge()));

        if ($claims === []) {
            $this->components->info('Nothing to check.');

            return self::SUCCESS;
        }

        $this->table(['Scope', 'Key', 'Status', 'Started', 'Error'], array_map(fn (Claim $claim): array => [
            $claim->scope,
            $claim->key,
            $claim->status->value,
            $claim->startedAt->toIso8601String(),
            $claim->error ?? '',
        ], $claims));

        $this->line('Check each one in the real system, then run:');
        $this->line('  php artisan idempotent-tools:resolve <scope> <key> --done="what happened"');
        $this->line('  php artisan idempotent-tools:resolve <scope> <key> --forget');

        return $this->option('fail') ? self::FAILURE : self::SUCCESS;
    }

    private function minimumRunningAge(): int
    {
        $minutes = $this->option('older-than');

        return $minutes === null
            ? (int) config('idempotent-tools.stale_after')
            : (int) $minutes * 60;
    }
}
