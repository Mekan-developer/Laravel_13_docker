<?php

/**
 * Stands in for Artisan in CheckRunnerTest, so that a process can break the
 * protocol in every way. The id of the target says what it does. It does not
 * load Laravel, which makes it fast.
 *
 * Arguments: a directory for notes, "monitoring:check", the target, the run.
 */
[, $directory, $command, $target, $run] = $argv;

$note = fn (string $name, string|int|float $value) => file_put_contents("{$directory}/{$target}.{$name}", $value);
$note('pid', getmypid());
$note('arguments', json_encode(array_slice($argv, 2)));
$note('start', microtime(true));

$prefix = 'monitoring-check '.substr($run, strlen('--run=')).' ';
$message = fn (array $data, array $head = []) => $prefix.json_encode([...['version' => 1, 'target' => $target], ...$head, ...$data])."\n";
$ready = $message(['event' => 'ready']);
$result = $message(['event' => 'completed', 'result' => '{"response_time_ms":5,"conditions":[{"key":"unreachable","outcome":"ok","params":[]}],"metrics":[]}']);

match (preg_replace('/-\d+$/', '', $target)) {
    'healthy' => print $ready.$result,
    'windows-lines' => print str_replace("\n", "\r\n", $ready.$result),
    'failed' => print $ready.$message(['event' => 'failed', 'reason' => 'invalid_data', 'origin' => ['exception' => 'App\Broken', 'file' => 'app/Broken.php', 'line' => 7]]),
    'noisy' => (function () use ($ready, $result) {
        // More than a pipe holds, and without the end of a line.
        fwrite(STDERR, str_repeat('secret', 200000));
        echo str_repeat('secret', 200000), "\n", $ready, "secret\n", $result, 'secret';
    })(),
    'in-pieces' => (function () use ($ready, $result) {
        foreach (str_split($ready.$result, 60) as $piece) {
            echo $piece;
            usleep(20000);
        }
    })(),
    'slow-boot' => (function () use ($ready, $result) {
        usleep(1_500_000);
        echo $ready;
        usleep(200_000);
        echo $result;
    })(),
    'busy' => (function () use ($ready, $result) {
        echo $ready;
        usleep(500_000);
        echo $result;
    })(),
    'never-ready' => sleep(30),
    'hanging' => [print $ready, sleep(30)],
    'noisy-forever' => (function () use ($ready) {
        echo $ready;
        for ($until = microtime(true) + 30; microtime(true) < $until; usleep(100)) {
            echo str_repeat('secret', 1000);
        }
    })(),
    'hanging-after-result' => [print $ready.$result, sleep(30)],
    'silent' => null,
    'crashing' => [print $ready, exit(255)],
    'crashing-after-result' => [print $ready.$result, exit(255)],
    'result-without-ready' => print $result,
    'ready-twice' => [print $ready.$ready.$result, sleep(30)],
    'result-twice' => [print $ready.$result.$result, sleep(30)],
    'another-target' => [print $message(['event' => 'ready'], ['target' => 'secret']), sleep(30)],
    'another-version' => [print $message(['event' => 'ready'], ['version' => 2]), sleep(30)],
    'another-run' => print str_replace($prefix, 'monitoring-check 0199aaaa-bbbb-7ccc-8ddd-000000000000 ', $ready.$result),
    'invalid-json' => [print $ready.$prefix."{secret\n", sleep(30)],
    'endless-message' => [print $ready.$prefix.str_repeat('secret', 20000), sleep(30)],
};

$note('end', microtime(true));
