<?php

namespace VojtechVanek\IdempotentTools\Contracts;

use DateTimeInterface;
use VojtechVanek\IdempotentTools\Claim;

interface ClaimStore
{
    /**
     * Returns null when the key is already claimed.
     */
    public function claim(string $scope, string $key, string $fingerprint): ?Claim;

    public function find(string $scope, string $key): ?Claim;

    /**
     * Each of the three writes below affects only the caller's own running
     * claim and returns false when that claim is gone.
     */
    public function complete(Claim $claim, string $result): bool;

    public function markUnknown(Claim $claim, string $error): bool;

    public function release(Claim $claim): bool;

    public function resolve(string $scope, string $key, string $result, bool $force = false): bool;

    public function forget(string $scope, string $key, bool $force = false): bool;

    /**
     * Unknown claims, and running claims started at or before the given time.
     *
     * @return list<Claim>
     */
    public function pending(DateTimeInterface $runningSince): array;

    public function prune(DateTimeInterface $finishedBefore): int;
}
