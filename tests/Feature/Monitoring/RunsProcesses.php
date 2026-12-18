<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Support\Facades\File;

/**
 * For tests whose processes leave notes in a directory, such as their id.
 */
trait RunsProcesses
{
    private string $directory;

    private function createDirectory(): void
    {
        $this->directory = sys_get_temp_dir().'/monitoring-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    private function deleteDirectory(): void
    {
        File::deleteDirectory($this->directory);
    }

    private function waitFor(callable $condition, float $seconds = 30): void
    {
        $until = microtime(true) + $seconds;

        while (! $condition()) {
            if (microtime(true) > $until) {
                $this->fail("It did not happen within {$seconds} seconds.");
            }

            usleep(20000);
        }

        $this->addToAssertionCount(1);
    }

    private function assertProcessEnds(int $pid, float $seconds): void
    {
        $this->assertGreaterThan(0, $pid);
        $this->waitFor(fn () => ! $this->isRunning($pid), $seconds);
    }

    private function isRunning(int $pid): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            exec("tasklist /NH /FI \"PID eq {$pid}\"", $output);

            return str_contains(implode($output), " {$pid} ");
        }

        // A process that ended stays a zombie until its parent, or init, asks for it.
        $status = @file_get_contents("/proc/{$pid}/status");

        return $status !== false && ! str_contains($status, "State:\tZ");
    }
}
