<?php

/*
| Child process for Tests\Support\race(). Boots the app against the test
| database, signals it is ready, waits for the barrier, runs one closure and
| prints the result as the last line of stdout. Never run by hand.
*/

use Illuminate\Contracts\Console\Kernel;

use function Tests\Support\describeRaceFailure;

[, $job, $barrier] = $argv;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/race.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Same guard as Tests\TestCase: never touch a database that is not a _test one.
if (! str_ends_with((string) config('database.connections.mysql.database'), '_test')) {
    fwrite(STDOUT, "\n".json_encode(['ok' => false, 'class' => 'Guard', 'code' => null, 'message' => 'not a _test database'])."\n");
    exit(1);
}

$closure = unserialize(file_get_contents($job))->getClosure();
touch($job.'.ready');

while (! file_exists($barrier)) {
    usleep(1_000);
}

try {
    $result = ['ok' => true, 'value' => $closure()];
} catch (Throwable $e) {
    $result = describeRaceFailure($e);
}

fwrite(STDOUT, "\n".json_encode($result)."\n");
