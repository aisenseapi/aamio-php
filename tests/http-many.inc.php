<?php

/**
 * Http::callMany over the network: several reads held at once, the one answered first stops them all, and the others
 * are let go at once, their connections closed, rather than held here until the service answers them. Against
 * held-server.php, a service double in a process of its own that holds reads as the service does and writes down a read
 * whose client went away. From 17 December 2026.
 */

use Aamio\Http;

echo "Http::callMany\n";

$hmFolder = $root . DIRECTORY_SEPARATOR . 'held-server';
mkdir($hmFolder, 0700, true);
$hmProcess = proc_open([PHP_BINARY, __DIR__ . '/held-server.php', $hmFolder], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $hmPipes);
// Stopped however this file ends, a fatal error included: a server left running would hold on to the pipes of whatever
// ran the suite, which then waits for it for ever.
register_shutdown_function(static function () use ($hmFolder, &$hmProcess): void {
    if (!is_resource($hmProcess)) {
        return;
    }
    touch($hmFolder . '/stop');
    for ($try = 0; $try < 20 && proc_get_status($hmProcess)['running']; $try++) {
        usleep(50000);
    }
    if (proc_get_status($hmProcess)['running']) {
        proc_terminate($hmProcess);
    }
});
$hmPort = null;
for ($hmTry = 0; $hmTry < 100 && $hmPort === null; $hmTry++) {
    usleep(50000);
    $hmPort = is_file($hmFolder . '/port') ? (int) file_get_contents($hmFolder . '/port') : null;
}
$check($hmPort !== null && $hmPort > 0, 'Http::callMany: the service double that holds reads is listening', (string) $hmPort);

if ($hmPort !== null && $hmPort > 0) {
    $hmBefore = Http::$override;
    Http::$override = null;
    $hmQuiet = str_repeat('a', 20);
    $hmWakes = str_repeat('b', 20);
    $hmRequest = static fn (string $w): array => ['url' => "http://127.0.0.1:$hmPort/$w/after/0/wait/5", 'headers' => ['X-Limit' => '1'], 'timeout' => 30];
    $hmAnswered = [];
    $hmStarted = hrtime(true) / 1e9;
    try {
        Http::callMany(
            ['quiet' => $hmRequest($hmQuiet), 'wakes' => $hmRequest($hmWakes)],
            $hmStarted + 10,
            static function ($key, int $status, $body) use (&$hmAnswered) {
                $hmAnswered[] = [$key, $status, count($body['messages'] ?? [])];

                return ($body['messages'] ?? []) !== [] ? false : null;
            },
            static function () use ($hmFolder, $hmWakes, $hmStarted): bool {
                // The message comes half a second in, while both reads are held.
                if (hrtime(true) / 1e9 - $hmStarted >= 0.5 && !is_file("$hmFolder/$hmWakes.msg")) {
                    touch("$hmFolder/$hmWakes.msg");
                }

                return false;
            }
        );
    } finally {
        Http::$override = $hmBefore;
    }
    $hmTook = hrtime(true) / 1e9 - $hmStarted;
    $check($hmAnswered === [['wakes', 200, 1]] && $hmTook < 2,
        'Http::callMany: the read answered first stops the others, and it returns at once, not when the quiet one is answered', json_encode([$hmAnswered, $hmTook]));
    $hmGone = '';
    for ($hmTry = 0; $hmTry < 40 && !str_contains($hmGone, $hmQuiet); $hmTry++) {
        usleep(50000);
        $hmGone = is_file("$hmFolder/gone.log") ? (string) file_get_contents("$hmFolder/gone.log") : '';
    }
    $check(str_contains($hmGone, $hmQuiet),
        'Http::callMany: the read let go has its connection closed at once, so the service is not left holding it for nobody', $hmGone);
}

touch($hmFolder . '/stop');
foreach ($hmPipes as $hmPipe) {
    fclose($hmPipe);
}
proc_close($hmProcess);
