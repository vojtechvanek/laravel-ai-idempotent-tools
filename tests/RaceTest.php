<?php

use Illuminate\Support\Facades\DB;

const RACE_TIMEOUT_SECONDS = 20;

function waitForFiles(array $files): bool
{
    $deadline = microtime(true) + RACE_TIMEOUT_SECONDS;

    while (array_filter($files, fn (string $file) => ! file_exists($file)) !== []) {
        if (microtime(true) > $deadline) {
            return false;
        }

        usleep(5_000);
    }

    return true;
}

it('runs the effect once when two processes claim the key at the same moment', function () {
    $directory = sys_get_temp_dir().'/idempotent-tools-race-'.getmypid();
    mkdir($directory);
    $start = "{$directory}/start";
    $effects = "{$directory}/effects";

    // Each child must open its own connection; a forked PDO handle is shared with the parent.
    DB::purge();
    $children = [];

    try {
        foreach (['first', 'second'] as $name) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                $this->fail('Could not fork.');
            }

            if ($pid === 0) {
                try {
                    touch("{$directory}/{$name}.ready");
                    waitForFiles([$start]);

                    $answer = ledger()->run('RefundOrder', 'refund:A-1001', ['amount' => 490], function () use ($effects) {
                        file_put_contents($effects, getmypid().PHP_EOL, FILE_APPEND | LOCK_EX);
                        usleep(300_000);

                        return 'Refunded.';
                    });
                } catch (Throwable $exception) {
                    $answer = $exception::class.': '.$exception->getMessage();
                } finally {
                    file_put_contents("{$directory}/{$name}.answer", $answer ?? 'no answer');
                    // SIGKILL, so the child does not run the test runner's shutdown and print a second report.
                    posix_kill(getmypid(), SIGKILL);
                }
            }

            $children[$name] = $pid;
        }

        expect(waitForFiles(["{$directory}/first.ready", "{$directory}/second.ready"]))->toBeTrue();
        touch($start);

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $answers = array_map(
            fn (string $name) => is_file("{$directory}/{$name}.answer") ? file_get_contents("{$directory}/{$name}.answer") : 'child died',
            array_keys($children),
        );
        sort($answers);

        expect(is_file($effects) ? file($effects) : [])->toHaveCount(1)
            ->and($answers)->toBe([
                'Refunded.',
                'This action already ran earlier and was not repeated. Its original result: Refunded.',
            ])
            ->and(claims()->count())->toBe(1);
    } finally {
        foreach ($children as $pid) {
            posix_kill($pid, SIGKILL);
        }

        array_map(unlink(...), glob("{$directory}/*") ?: []);
        rmdir($directory);
    }
})->skip(
    ! function_exists('pcntl_fork') || ! function_exists('posix_kill'),
    'Needs the pcntl and posix extensions.',
);
