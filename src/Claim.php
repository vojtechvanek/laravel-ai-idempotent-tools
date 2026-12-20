<?php

namespace VojtechVanek\IdempotentTools;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final readonly class Claim
{
    public function __construct(
        public string $scope,
        public string $key,
        public string $fingerprint,
        public string $claimId,
        public Status $status,
        public CarbonInterface $startedAt,
        public ?string $result = null,
        public ?string $error = null,
        public ?CarbonInterface $finishedAt = null,
    ) {}

    public static function hash(string $scope, string $key): string
    {
        return hash('sha256', $scope."\0".$key);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            scope: $row['scope'],
            key: $row['key'],
            fingerprint: $row['fingerprint'],
            claimId: $row['claim_id'],
            status: Status::from($row['status']),
            startedAt: Carbon::parse($row['started_at']),
            result: $row['result'],
            error: $row['error'],
            finishedAt: $row['finished_at'] === null ? null : Carbon::parse($row['finished_at']),
        );
    }
}
