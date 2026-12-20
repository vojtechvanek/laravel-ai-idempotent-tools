<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('idempotent-tools.connection');
    }

    public function up(): void
    {
        Schema::create(config('idempotent-tools.table'), function (Blueprint $table) {
            $table->id();
            // The lock. A hash, because MySQL would truncate a long key and
            // compare it without regard to case or accents.
            $table->char('key_hash', 64)->unique();
            $table->string('scope');
            $table->text('key');
            $table->char('fingerprint', 64);
            $table->char('claim_id', 32);
            $table->string('status', 16);
            $table->longText('result')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('resolved_at')->nullable();

            $table->index(['status', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('idempotent-tools.table'));
    }
};
