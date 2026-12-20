<?php

namespace VojtechVanek\IdempotentTools\Stores;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use VojtechVanek\IdempotentTools\Claim;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;
use VojtechVanek\IdempotentTools\Status;

class InMemoryClaimStore implements ClaimStore
{
    /** @var array<string, Claim> */
    private array $claims = [];

    public function claim(string $scope, string $key, string $fingerprint): ?Claim
    {
        $hash = Claim::hash($scope, $key);

        if (isset($this->claims[$hash])) {
            return null;
        }

        return $this->claims[$hash] = new Claim($scope, $key, $fingerprint, Str::random(32), Status::Running, Carbon::now());
    }

    public function find(string $scope, string $key): ?Claim
    {
        return $this->claims[Claim::hash($scope, $key)] ?? null;
    }

    public function complete(Claim $claim, string $result): bool
    {
        return $this->owns($claim) && $this->replace($claim, Status::Done, $result, null);
    }

    public function markUnknown(Claim $claim, string $error): bool
    {
        return $this->owns($claim) && $this->replace($claim, Status::Unknown, null, $error);
    }

    public function release(Claim $claim): bool
    {
        if (! $this->owns($claim)) {
            return false;
        }

        unset($this->claims[Claim::hash($claim->scope, $claim->key)]);

        return true;
    }

    public function resolve(string $scope, string $key, string $result, bool $force = false): bool
    {
        $claim = $this->find($scope, $key);

        return $claim !== null
            && ($force || $claim->status !== Status::Done)
            && $this->replace($claim, Status::Done, $result, $claim->error);
    }

    public function forget(string $scope, string $key, bool $force = false): bool
    {
        $claim = $this->find($scope, $key);

        if ($claim === null || (! $force && $claim->status === Status::Done)) {
            return false;
        }

        unset($this->claims[Claim::hash($scope, $key)]);

        return true;
    }

    public function pending(DateTimeInterface $runningSince): array
    {
        return array_values(array_filter($this->claims, fn (Claim $claim): bool => match ($claim->status) {
            Status::Unknown => true,
            Status::Running => $claim->startedAt <= $runningSince,
            Status::Done => false,
        }));
    }

    public function prune(DateTimeInterface $finishedBefore): int
    {
        $kept = array_filter($this->claims, fn (Claim $claim): bool => $claim->status !== Status::Done
            || $claim->finishedAt >= $finishedBefore);

        $pruned = count($this->claims) - count($kept);
        $this->claims = $kept;

        return $pruned;
    }

    /**
     * @return list<Claim>
     */
    public function all(): array
    {
        return array_values($this->claims);
    }

    private function owns(Claim $claim): bool
    {
        $current = $this->find($claim->scope, $claim->key);

        return $current !== null
            && $current->claimId === $claim->claimId
            && $current->status === Status::Running;
    }

    private function replace(Claim $claim, Status $status, ?string $result, ?string $error): bool
    {
        $this->claims[Claim::hash($claim->scope, $claim->key)] = new Claim(
            $claim->scope,
            $claim->key,
            $claim->fingerprint,
            $claim->claimId,
            $status,
            $claim->startedAt,
            $result,
            $error,
            Carbon::now(),
        );

        return true;
    }
}
