<?php

namespace Tests\Support;

use App\Exceptions\AppException;
use Laravel\SerializableClosure\SerializableClosure;
use RuntimeException;

/**
 * Runs each closure in its own PHP process (its own MySQL connection), all
 * released at the same moment by a barrier file (test skill recipe R1).
 * Use it only from files that do NOT use RefreshDatabase: the children cannot
 * see rows inside the parent's open test transaction.
 *
 * Each result is ['ok' => true, 'value' => mixed] or
 * ['ok' => false, 'class' => string, 'code' => ?string, 'message' => string].
 * Return plain values (ids, strings) from the closures, not models.
 *
 * @param  list<\Closure>  $closures
 * @return list<array<string, mixed>>
 */
function race(array $closures, int $timeoutSeconds = 60): array
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'frabrilike-race-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $barrier = $dir.DIRECTORY_SEPARATOR.'go';
    $worker = __DIR__.DIRECTORY_SEPARATOR.'race-worker.php';

    $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'frabrilike_test']);
    $processes = [];

    foreach (array_values($closures) as $i => $closure) {
        $job = $dir.DIRECTORY_SEPARATOR."job{$i}";
        // Drop $this and the Pest test-class scope: that class exists only in this process.
        $portable = \Closure::bind($closure, null, RaceScope::class)
            ?? throw new RuntimeException('Race closures must not use $this.');
        file_put_contents($job, serialize(new SerializableClosure($portable)));
        $process = proc_open([PHP_BINARY, $worker, $job, $barrier], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start a race worker.');
        }
        $processes[] = [$process, $pipes, $job.'.ready'];
    }

    // Wait until every worker has booted Laravel, then release them together.
    $deadline = time() + $timeoutSeconds;
    foreach ($processes as [$process, $pipes, $ready]) {
        while (! file_exists($ready)) {
            if (! proc_get_status($process)['running']) {
                throw new RuntimeException('A race worker exited before it was ready: '
                    .stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            }
            if (time() > $deadline) {
                throw new RuntimeException('A race worker did not start in time.');
            }
            usleep(10_000);
        }
    }
    touch($barrier);

    $results = [];
    foreach ($processes as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $lines = array_values(array_filter(explode("\n", trim((string) $out))));
        $decoded = json_decode((string) end($lines), true);
        if (! is_array($decoded)) {
            throw new RuntimeException("A race worker produced no result. stdout: {$out} stderr: {$err}");
        }
        $results[] = $decoded;
    }

    array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*') ?: []);
    rmdir($dir);

    return $results;
}

/** @internal used by race-worker.php */
function describeRaceFailure(\Throwable $e): array
{
    return [
        'ok' => false,
        'class' => $e::class,
        'code' => $e instanceof AppException ? $e->clientCode() : null,
        'message' => $e->getMessage(),
    ];
}

/** Neutral closure scope that exists in both the test process and the workers. */
final class RaceScope {}
