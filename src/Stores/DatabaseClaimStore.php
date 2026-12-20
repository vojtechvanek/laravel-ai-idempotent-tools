<?php

namespace VojtechVanek\IdempotentTools\Stores;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;
use VojtechVanek\IdempotentTools\Claim;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;
use VojtechVanek\IdempotentTools\Status;

class DatabaseClaimStore implements ClaimStore
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ?string $connection,
        private string $table,
    ) {}

    public function claim(string $scope, string $key, string $fingerprint): ?Claim
    {
        // An uncommitted claim is invisible to other workers and disappears
        // on rollback, while the side effect it guarded stays done.
        if ($this->connection()->transactionLevel() > 0) {
            throw new LogicException("The idempotency claim for [{$key}] would be made inside an open database transaction. Run the tool outside of it, or set idempotent-tools.connection to a separate connection.");
        }

        $claim = new Claim($scope, $key, $fingerprint, Str::random(32), Status::Running, Carbon::now());

        $inserted = $this->table()->insertOrIgnore([
            'key_hash' => Claim::hash($scope, $key),
            'scope' => $scope,
            'key' => $key,
            'fingerprint' => $fingerprint,
            'claim_id' => $claim->claimId,
            'status' => $claim->status->value,
            'started_at' => $claim->startedAt,
        ]);

        return $inserted === 1 ? $claim : null;
    }

    public function find(string $scope, string $key): ?Claim
    {
        // Asked right after losing an insert, when a replica may not have the winner's row yet.
        $row = $this->row($scope, $key)->useWritePdo()->first();

        return $row === null ? null : Claim::fromRow((array) $row);
    }

    public function complete(Claim $claim, string $result): bool
    {
        return $this->finish($claim, ['status' => Status::Done->value, 'result' => $result]);
    }

    public function markUnknown(Claim $claim, string $error): bool
    {
        return $this->finish($claim, ['status' => Status::Unknown->value, 'error' => $error]);
    }

    public function release(Claim $claim): bool
    {
        return $this->owned($claim)->delete() === 1;
    }

    public function resolve(string $scope, string $key, string $result, bool $force = false): bool
    {
        $now = Carbon::now();

        return $this->unresolved($scope, $key, $force)->update([
            'status' => Status::Done->value,
            'result' => $result,
            'finished_at' => $now,
            'resolved_at' => $now,
        ]) === 1;
    }

    public function forget(string $scope, string $key, bool $force = false): bool
    {
        return $this->unresolved($scope, $key, $force)->delete() === 1;
    }

    public function pending(DateTimeInterface $runningSince): array
    {
        $rows = $this->table()
            ->where('status', Status::Unknown->value)
            ->orWhere(fn (Builder $running) => $running
                ->where('status', Status::Running->value)
                ->where('started_at', '<=', $runningSince))
            ->orderBy('started_at')
            ->get();

        return array_values($rows->map(fn (object $row): Claim => Claim::fromRow((array) $row))->all());
    }

    public function prune(DateTimeInterface $finishedBefore): int
    {
        return $this->table()
            ->where('status', Status::Done->value)
            ->where('finished_at', '<', $finishedBefore)
            ->delete();
    }

    /**
     * @param  array<string, string>  $outcome
     */
    private function finish(Claim $claim, array $outcome): bool
    {
        return $this->owned($claim)->update([...$outcome, 'finished_at' => Carbon::now()]) === 1;
    }

    /**
     * The claim id keeps a slow worker from overwriting a claim that was
     * resolved or forgotten, and possibly claimed again, in the meantime.
     */
    private function owned(Claim $claim): Builder
    {
        return $this->row($claim->scope, $claim->key)
            ->where('claim_id', $claim->claimId)
            ->where('status', Status::Running->value);
    }

    private function unresolved(string $scope, string $key, bool $force): Builder
    {
        return $this->row($scope, $key)->unless($force, fn (Builder $query) => $query
            ->whereIn('status', [Status::Running->value, Status::Unknown->value]));
    }

    private function row(string $scope, string $key): Builder
    {
        return $this->table()->where('key_hash', Claim::hash($scope, $key));
    }

    private function table(): Builder
    {
        return $this->connection()->table($this->table);
    }

    private function connection(): ConnectionInterface
    {
        return $this->connections->connection($this->connection);
    }
}
