<?php

namespace VojtechVanek\IdempotentTools\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;

class PruneCommand extends Command
{
    protected $signature = 'idempotent-tools:prune
        {--days= : Delete done claims that finished more than this many days ago}';

    protected $description = 'Delete old done claims; a pruned action may run again';

    public function handle(ClaimStore $store): int
    {
        $days = $this->option('days');

        if (! is_numeric($days) || (int) $days < 1) {
            $this->components->error('Pass --days= with a whole number of at least 1.');

            return self::INVALID;
        }

        $pruned = $store->prune(Carbon::now()->subDays((int) $days));

        $this->components->info("Pruned {$pruned} done claims.");

        return self::SUCCESS;
    }
}
