<?php

declare(strict_types=1);

/**
 * The local status: the shared vectors, the owner that writes it, and the command line that reads it. Nothing here
 * leaves 127.0.0.1, and no home is opened but the ones made under the temporary directory.
 *
 *   php tests/local_status.php [--heartbeat]
 *
 * --heartbeat adds the part that waits ten seconds for an idle server to write again.
 */
require __DIR__ . '/bootstrap.php';

use Aamio\AddonManifest;
use Aamio\AddonProcess;
use Aamio\Contact;
use Aamio\Gate;
use Aamio\Http;
use Aamio\LocalStatus;
use Aamio\McpServer;
use Aamio\Pokes;
use Aamio\Runtime;
use Aamio\Storage;
use Aamio\TransportProcess;

$checks = 0;
function checkStatus(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    ++$checks;
}

// What PHP says and nobody silenced, kept: a reader or a writer that warns has failed, whatever it answered. False
// hands each one on to PHP, so error_get_last() goes on saying what Storage::replace reads from it.
$diagnostics = [];
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $text, string $file, int $line) use (&$diagnostics): bool {
    if ((error_reporting() & $level) !== 0) {
        $diagnostics[] = $text . ' (' . basename($file) . ':' . $line . ')';
    }

    return false;
});

function canonicalStatus(mixed $value): mixed
{
    if (is_array($value)) {
        ksort($value);

        return array_map('canonicalStatus', $value);
    }

    return $value;
}

function readStatusJson(string $text): array
{
    return json_decode($text, true, 32, JSON_THROW_ON_ERROR);
}

/** One command of the command line on $home: what it answered on standard output, as JSON. $said is what it wrote to standard error. */
function statusCli(string $home, array $args, int $code = 0, ?string $prepend = null, ?string &$said = null): array
{
    $command = [PHP_BINARY];
    if ($prepend !== null) {
        array_push($command, '-d', 'auto_prepend_file=' . $prepend);
    }
    $process = proc_open([...$command, __DIR__ . '/../bin/aamio', '--home', $home, ...$args],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    checkStatus(proc_close($process) === $code, implode(' ', $args) . ' exit code: ' . $err);
    $said = (string) $err;

    return $out === '' ? [] : readStatusJson($out);
}

function clearStatusFixture(string $dir): void
{
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            clearStatusFixture($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

/** Until $done says so or $seconds have passed: whether it did. */
function statusWait(callable $done, float $seconds): bool
{
    $until = hrtime(true) / 1e9 + $seconds;
    while (!$done()) {
        if (hrtime(true) / 1e9 >= $until) {
            return false;
        }
        usleep(50000);
    }

    return true;
}

/** The exit code of a process that ends within $seconds, or null. Asked once: before PHP 8.3 only the first answer after the end holds it. */
function statusExit($process, float $seconds): ?int
{
    $until = hrtime(true) / 1e9 + $seconds;
    do {
        $info = proc_get_status($process);
        if (!$info['running']) {
            return $info['exitcode'];
        }
        usleep(50000);
    } while (hrtime(true) / 1e9 < $until);

    return null;
}

$vectors = readStatusJson(file_get_contents(__DIR__ . '/local_status_vectors.json'));
$byId = array_column($vectors['reader'], null, 'id');
$missing = ['state' => 'unknown', 'reason' => 'no_snapshot'];
$unreadable = ['state' => 'unknown', 'reason' => 'unreadable'];
// A snapshot of an owner that runs now, of another generation than any made here, and one that said goodbye.
$running = static function () use ($byId): string {
    return json_encode(['observed_at' => time(), 'steady_s' => hrtime()[0]] + readStatusJson($byId['v1_current']['input_utf8']), JSON_THROW_ON_ERROR);
};
$stopped = $byId['v1_stop']['input_utf8'];
$foreign = readStatusJson($stopped)['generation'];
$working = ['id' => 'm-held', 'status' => 'working', 'to' => 'someone', 'created_at' => time()];
$nowhere = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$root = sys_get_temp_dir() . '/aamio-status-' . bin2hex(random_bytes(10));
mkdir($root, 0700);
$home = $root . '/home';
$path = $home . '/' . LocalStatus::FILE;
putenv('AAMIO_HOME=' . $home);
putenv('AAMIO_ADDONS');
Http::$override = static function (): never {
    throw new LogicException('unexpected HTTP');
};
try {
    $addon = $root . '/disabled.php';
    file_put_contents($addon, '<?php throw new RuntimeException("add-on was loaded");');
    putenv('AAMIO_ADDONS=' . $addon);
    checkStatus(statusCli($home, ['status', '--json']) === $missing
        && !file_exists($home), 'no owner or home created, no add-ons loaded');
    statusCli($home, ['status', '--monitor'], 2);
    statusCli($home, ['status', '--json=0'], 2);
    statusCli($home, ['--monitor', 'status', '--json'], 2);
    statusCli($home, ['status', '--json', 'more'], 2);
    putenv('AAMIO_ADDONS');
    statusCli($home, ['whoami', '--monitor'], 2);
    // --monitor and --json are switches of the commands that have them, and of no other. On any other command line
    // the word after one of them is its value, as it always was: read as switches everywhere, that word became a
    // word of the command, also for an add-on's command with an option of the name (a review of 14 December 2026).
    statusCli($home, ['whoami', '--monitor', 'word'], 2, null, $said);
    checkStatus(str_contains($said, 'whoami does not take --monitor'), 'a word after --monitor is no word of another command: ' . $said);
    statusCli($home, ['send', 'someone', '--json', 'words'], 2, null, $said);
    checkStatus(str_contains($said, 'send takes TO TEXT'), 'a word after --json is no word of another command: ' . $said);
    statusCli($home, ['serve', '--monitor', 'word'], 2, null, $said);
    checkStatus(str_contains($said, 'serve takes no arguments'), '--monitor is a switch of the command that has it: ' . $said);
    checkStatus(!file_exists($home), 'invalid invocation never creates home');
    $runtime = new Runtime($home);
    checkStatus(!file_exists($path), 'monitor off by default');

    // ------------------------------------------------------------------------------------------ the shared vectors
    checkStatus(count($vectors['reader']) === 168 && count($vectors['writer']) === 2, 'the vectors hold 168 reader cases and 2 writer cases');
    $nested = 0;
    foreach ($vectors['reader'] as $case) {
        if (!($case['missing'] ?? false)) {
            $text = $case['input_utf8'] ?? hex2bin($case['input_hex']);
            file_put_contents($path, str_pad($text, $case['pad_to_bytes'] ?? 0));
        } elseif (file_exists($path)) {
            unlink($path);
        }
        // The clocks as the case gives them, fractions and all: flooring them is the reader's.
        $got = LocalStatus::read($home, $case['wall_s'], $case['steady_s']);
        checkStatus(canonicalStatus(readStatusJson(json_encode($got, JSON_THROW_ON_ERROR))) === canonicalStatus(readStatusJson($case['expected_utf8'])), $case['id']);
        $nested += str_starts_with($case['id'], 'nested_') ? 1 : 0;
    }
    // A number that begins with a minus sign is no count, -0 no more than -1, and input nested hundreds of levels
    // deep is unreadable without a word from PHP (a review of 14 December 2026).
    checkStatus(isset($byId['minus_zero_sequence'], $byId['minus_zero_send_counter']) && $nested >= 5, 'the cases with a minus sign and the deeply nested ones were among them');
    checkStatus($diagnostics === [], 'no reader case made PHP say anything: ' . implode(' | ', $diagnostics));
    echo count($vectors['reader']) . " shared reader cases passed\n";
    if (file_exists($path)) {
        unlink($path);
    }
    $steps = 0;
    foreach ($vectors['writer'] as $case) {
        $writer = new LocalStatus($runtime, false, $case['generation']);
        foreach ($case['steps'] as $step) {
            ++$steps;
            foreach ($step['sends'] as $send) {
                $writer->sent(...$send);
            }
            $wall = $case['wall_s'] + $step['elapsed_s'];
            $steady = $case['steady_s'] + $step['elapsed_s'];
            if ($step['action'] === 'close') {
                $writer->close($wall, $steady);
            } else {
                $writer->sample($case['observations'], $wall, $steady);
            }
            clearstatcache(true, $path);
            $got = file_exists($path) ? readStatusJson(file_get_contents($path)) : null;
            checkStatus(canonicalStatus($got) === canonicalStatus($step['expected_write']), $case['id'] . ' step ' . $steps);
            if ($got !== null) {
                unlink($path);
            }
        }
    }
    checkStatus($steps === 8 && $diagnostics === [], 'all 8 writer steps ran, and none made PHP say anything: ' . implode(' | ', $diagnostics));
    echo "$steps shared writer steps passed\n";

    // A failing write does not disturb an owner. The next healthy sample resumes with a sequence gap.
    mkdir($path, 0700);
    $began = hrtime(true);
    $runtime->startMonitoring();
    // It runs in the owner's only thread. Given the two seconds every other file of the home is given on Windows, a
    // name that could not be replaced held the owner for all of them, at every sample (a review of 14 December 2026).
    checkStatus((hrtime(true) - $began) / 1e9 < 0.75, 'a sample whose file cannot be replaced returns at once');
    checkStatus(is_dir($path) && glob($path . '.*.tmp') === [], 'failed replacement preserves target and cleans temporary');
    rmdir($path);
    $runtime->monitor->sample();
    $current = LocalStatus::read($home);
    checkStatus($current['state'] === 'current' && $current['sequence'] === 2 && $current['presence'] === 'off'
        && $current['transports'] === null && $current['carry'] === null && $current['wake'] === null, 'private snapshot, no services started');
    if (PHP_OS_FAMILY !== 'Windows') {
        checkStatus((fileperms($path) & 0777) === 0600, 'private file mode');
    }
    $before = file_get_contents($path);
    putenv('AAMIO_ADDONS=' . $addon);
    $reading = statusCli($home, ['status', '--json']);
    checkStatus($reading['state'] === 'current' && $reading['generation'] === $current['generation']
        && file_get_contents($path) === $before, 'read-only CLI beside locked owner with broken add-on');
    putenv('AAMIO_ADDONS');
    $posts = [];
    foreach (['exact', 'different-board', 'old-entry', 'legacy', 'unanswered', 'expired'] as $id) {
        $posts[$id] = ['id' => $id, 'key' => 'private-key-marker', 'text' => 'secret words', 'expire_at' => time() + ($id === 'expired' ? -20 : 120)];
    }
    $runtime->saveJson(Pokes::FILE, ['pokes' => $posts]);
    $action = Contact::actionKey($runtime->keys->hash, rtrim($runtime->board->host, '/'), 'exact');
    $runtime->outbox = [['action_key' => $action, 'status' => 'attempted'],
        ['action_key' => 'old', 'action_kind' => 'contact_reply', 'post_id' => 'different-board', 'to_key' => 'private-key-marker', 'status' => 'unknown']];
    $runtime->effects = ['e1' => ['action_kind' => 'contact_reply', 'post_id' => 'legacy'],
        'e2' => ['action_kind' => 'contact_reply', 'post_id' => 'old-entry', 'to_key' => 'different'],
        'e3' => ['action_kind' => 'other', 'post_id' => 'unanswered']];
    $runtime->monitor->sent('unknown-medium-name', 'confirmed', 111, 4.5);
    $runtime->monitor->sent('unknown-medium-name', 'confirmed', 11, 5.5);
    $runtime->monitor->sent('lan', 'rejected', 11, 100);
    $runtime->monitor->sample();
    $raw = file_get_contents($path);
    $row = readStatusJson($raw);
    checkStatus($row['pokes'] === ['live' => 5, 'unanswered' => 1], 'first reply reservations across aliases and old effects');
    checkStatus($row['outbox'] === ['pending' => 2, 'unknown' => 2], 'uncertain operations');
    checkStatus(array_keys($row['sends']) === ['other'] && $row['sends']['other']['confirmed_ms'] === 10
        && $row['sends']['other']['bytes'] === 122, 'round ties to even, exclude refusals');
    checkStatus(!preg_match('/private-key-marker|secret words|unknown-medium-name|different-board|old-entry/', $raw), 'no identity, body, post or binding leaks');

    $runtime->close();
    $runtime->monitor->sample();
    checkStatus(LocalStatus::read($home)['state'] === 'stopped', 'stopped before releasing the lock');
    $next = new Runtime($home);
    $next->startMonitoring(true);
    $new = LocalStatus::read($home);
    checkStatus($new['version'] === 1 && $new['sequence'] === 1 && $new['generation'] !== $current['generation']
        && $new['listeners']->lan === 'requested', 'new generation on restart and LAN request only');
    $runtime->close();
    $runtime->monitor->sample();
    checkStatus(LocalStatus::read($home)['generation'] === $new['generation'], 'old owner never overwrites new generation');
    $next->close();

    // ------------------------------------------------------------------------- what is missing, what is unreadable
    // The reader opens one name in the home it is given. Nothing at the name, or no directory on the way to it, is
    // no_snapshot, and a home that is itself a file is such a way: it read as unreadable here and as no_snapshot
    // elsewhere. Something at the name that is no regular file is unreadable, and is neither followed nor waited on
    // (a review of 14 December 2026).
    $kinds = $root . '/kinds';
    mkdir($kinds, 0700);
    file_put_contents($kinds . '/a-file', 'not a home');
    checkStatus(LocalStatus::read($kinds . '/a-file') === $missing && statusCli($kinds . '/a-file', ['status', '--json']) === $missing, 'a home that is a file is no way to a snapshot: no_snapshot');
    checkStatus(LocalStatus::read($kinds . '/nowhere/deeper') === $missing && !file_exists($kinds . '/nowhere'), 'a home that is not there is no_snapshot, and is not made');
    mkdir($kinds . '/directory/' . LocalStatus::FILE, 0700, true);
    checkStatus(LocalStatus::read($kinds . '/directory') === $unreadable, 'a directory at the name is unreadable');
    file_put_contents($kinds . '/elsewhere.json', $stopped);
    mkdir($kinds . '/regular', 0700);
    copy($kinds . '/elsewhere.json', $kinds . '/regular/' . LocalStatus::FILE);
    checkStatus((LocalStatus::read($kinds . '/regular')['state'] ?? null) === 'stopped', 'the same bytes in a regular file at the name are read');
    mkdir($kinds . '/link', 0700);
    if (@symlink($kinds . '/elsewhere.json', $kinds . '/link/' . LocalStatus::FILE)) {
        checkStatus(LocalStatus::read($kinds . '/link') === $unreadable, 'a link at the name is never followed');
    } else {
        echo "a link at the name: not tried, a symbolic link cannot be made here\n";
    }
    if (function_exists('posix_mkfifo')) {
        mkdir($kinds . '/pipe', 0700);
        checkStatus(posix_mkfifo($kinds . '/pipe/' . LocalStatus::FILE, 0600), 'a pipe at the name was made');
        $began = hrtime(true);
        checkStatus(LocalStatus::read($kinds . '/pipe') === $unreadable && (hrtime(true) - $began) / 1e9 < 1.0, 'a pipe at the name is unreadable, and is never waited on');
    } else {
        // A device needs rights no test has. It is told from a regular file by the same two looks as a pipe.
        echo "a pipe at the name: not tried, there is no posix_mkfifo here\n";
    }
    if (PHP_OS_FAMILY === 'Windows') {
        // A home on the network is never asked for. /\host\share is one as much as \\host\share: it passed the look
        // at the first two characters, and the network was asked for it (a review of 14 December 2026).
        foreach (['\\\\127.0.0.1\\aamio-none\\home', '//127.0.0.1/aamio-none/home', '/\\127.0.0.1\\aamio-none\\home', '\\/127.0.0.1/aamio-none/home'] as $network) {
            $began = hrtime(true);
            checkStatus(LocalStatus::read($network) === $unreadable && (hrtime(true) - $began) / 1e9 < 0.2, 'a home on the network is not asked for: ' . $network);
        }
    } else {
        // Elsewhere two slashes are the root: such a home is a local one, and is read.
        checkStatus((LocalStatus::read('/' . $kinds . '/regular')['state'] ?? null) === 'stopped', 'two slashes first are the root where no network path is written so');
    }
    checkStatus(LocalStatus::read('file://' . str_replace('\\', '/', $kinds) . '/regular') === $unreadable, 'a home given as a URL is not opened through a wrapper');
    checkStatus($diagnostics === [], 'none of these made PHP say anything: ' . implode(' | ', $diagnostics));

    // ------------------------------------------------------------- an owner settles the snapshot it finds in the home
    // The writer of a snapshot found in a home is gone once another process holds the home's lock. Left there, stopped
    // stood under an owner started without --monitor, and a killed owner's counts read as current under the one that
    // came after it (a review of 14 December 2026). A reader removes nothing, ever.
    $settled = $root . '/settled';
    (new Runtime($settled))->close();
    $left = $settled . '/' . LocalStatus::FILE;
    file_put_contents($left, $running());
    $before = file_get_contents($left);
    $names = scandir($settled);
    checkStatus((LocalStatus::read($settled)['state'] ?? null) === 'current' && (statusCli($settled, ['status', '--json'])['generation'] ?? null) === $foreign
        && file_get_contents($left) === $before && scandir($settled) === $names, 'a reader finds the snapshot of an owner that is gone, and leaves it as it is');
    $owner = new Runtime($settled);
    clearstatcache();
    checkStatus(!file_exists($left) && LocalStatus::read($settled) === $missing, 'an owner without monitoring removes the snapshot of the one before it: no_snapshot');
    // Never before the lock is held: a runtime that does not get the home touches nothing in it.
    file_put_contents($left, $before);
    $refused = false;
    try {
        new Runtime($settled);
    } catch (Throwable) {
        $refused = true;
    }
    checkStatus($refused && file_get_contents($left) === $before, 'a runtime that is refused the home removes nothing');
    $owner->close();
    checkStatus(file_get_contents($left) === $before, 'and an owner without monitoring writes none of its own when it ends');
    $owner = new Runtime($settled);
    $owner->startMonitoring();
    $mine = LocalStatus::read($settled);
    checkStatus($mine['state'] === 'current' && $mine['generation'] !== $foreign && $mine['sequence'] === 1, 'an owner with monitoring replaces it with its own, under its own generation');
    $owner->close();
    $goodbye = LocalStatus::read($settled);
    checkStatus($goodbye === ['observed_at' => $goodbye['observed_at'], 'generation' => $mine['generation'], 'sequence' => 2, 'state' => 'stopped'], 'and says goodbye under it');

    // ------------------------------------------------------------------------- a status write never holds the owner
    // A sample has two tries about 50 ms apart and the goodbye a quarter of a second, and a write that fails is
    // dropped: the last good snapshot stays, no temporary file does, and the next sample tries again. With the forty
    // tries of the home's other files, a status file another program held, or one marked read-only, stopped the owner
    // for two seconds at every sample and at its end (a review of 14 December 2026).
    $held = $root . '/held';
    $busy = new Runtime($held);
    $busy->startMonitoring();
    $shown = file_get_contents($held . '/' . LocalStatus::FILE);
    $tries = new ArrayObject();
    $pauses = new ArrayObject();
    Storage::useReplace(static function (string $from, string $to) use ($tries): bool {
        if (basename($to) !== LocalStatus::FILE) {
            return @rename($from, $to);
        }
        $tries->append(basename($from));
        // As PHP says it of a file another program holds.
        @trigger_error('rename(' . $from . ',' . $to . '): Access is denied (code: 5)', E_USER_WARNING);

        return false;
    }, static function (int $microseconds) use ($pauses): void {
        $pauses->append($microseconds);
    }, true);
    try {
        $busy->outbox['m-held'] = $working;
        $busy->monitor->sample();
        checkStatus(count($tries) === 2 && $pauses->getArrayCopy() === [Storage::REPLACE_PAUSE_US], 'a sample that cannot replace the file tries twice, 50 ms apart, and no more');
        checkStatus(file_get_contents($held . '/' . LocalStatus::FILE) === $shown && glob($held . '/' . LocalStatus::FILE . '.*.tmp') === [], 'the last good snapshot stays and no temporary file does');
        $tries->exchangeArray([]);
        $pauses->exchangeArray([]);
        $busy->close();
        checkStatus(count($tries) === 6 && array_sum($pauses->getArrayCopy()) === 5 * Storage::REPLACE_PAUSE_US, 'the goodbye is given a quarter of a second, and no more');
    } finally {
        Storage::useReplace();
    }
    checkStatus(file_get_contents($held . '/' . LocalStatus::FILE) === $shown && glob($held . '/' . LocalStatus::FILE . '.*.tmp') === [], 'a goodbye that could not be written leaves the last snapshot to expire');
    $busy = new Runtime($held);
    $busy->startMonitoring();
    checkStatus((LocalStatus::read($held)['sequence'] ?? null) === 1, 'and the home was let go of all the same: the next owner has it');
    // The same by the clock, with a name that cannot be replaced for real: a directory in the file's place.
    unlink($held . '/' . LocalStatus::FILE);
    mkdir($held . '/' . LocalStatus::FILE, 0700);
    $busy->outbox['m-held'] = $working;
    $began = hrtime(true);
    $busy->monitor->sample();
    $sampled = (hrtime(true) - $began) / 1e9;
    $began = hrtime(true);
    $busy->close();
    $closed = (hrtime(true) - $began) / 1e9;
    checkStatus($sampled < 0.75 && $closed < 1.25 && is_dir($held . '/' . LocalStatus::FILE), 'by the clock too, a sample and a goodbye that cannot replace the name return at once: ' . round($sampled, 2) . ' s and ' . round($closed, 2) . ' s');
    rmdir($held . '/' . LocalStatus::FILE);

    // ------------------------------------------------------------------------------ fresh while the owner waits
    // Every loop the owner waits in gives the monitor its turn, and so does every call to the service. Only the
    // watch of the board did, so an ordinary read that waited 25 seconds left a healthy owner reading as stale (a
    // review of 14 December 2026). A service of this test's own holds one plain call for three seconds here.
    file_put_contents($root . '/slow.php', '<?php $server = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($server, false), "\n";'
        . ' $conn = @stream_socket_accept($server, 30); if ($conn === false) { exit(1); } $asked = "";'
        . ' while (!str_contains($asked, "\r\n\r\n") && ($part = fread($conn, 4096)) !== false && $part !== "") { $asked .= $part; }'
        . ' sleep(3); fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}"); fclose($conn);');
    $slow = proc_open([PHP_BINARY, $root . '/slow.php'], [['file', $nowhere, 'r'], ['pipe', 'w'], ['file', $nowhere, 'w']], $slowPipes);
    $service = trim((string) fgets($slowPipes[1]));
    $override = Http::$override;
    Http::$override = null;
    try {
        checkStatus(preg_match('/\A127\.0\.0\.1:[0-9]+\z/', $service) === 1, 'the slow service of this test listens on the loopback: ' . $service);
        $waiting = new Runtime($root . '/waiting', 'http://' . $service);
        $waiting->startMonitoring();
        $seen = readStatusJson(file_get_contents($root . '/waiting/' . LocalStatus::FILE));
        // Something to see changes just after the first sample: one message waits in the outbox.
        $waiting->outbox['m-held'] = $working;
        $began = hrtime(true);
        $answer = $waiting->client->health();
        $took = (hrtime(true) - $began) / 1e9;
        // Read before anything else here gives the monitor a turn: what the file says was written during the call.
        $during = readStatusJson(file_get_contents($root . '/waiting/' . LocalStatus::FILE));
        checkStatus($answer['status'] === 200 && $took >= 2.5, 'the call was held by the service: ' . $answer['status'] . ' after ' . round($took, 1) . ' s');
        checkStatus($seen['outbox'] === ['pending' => 0, 'unknown' => 0] && $during['outbox'] === ['pending' => 1, 'unknown' => 0] && $during['sequence'] > $seen['sequence'],
            'a sample was taken and written while a plain call to the service was held');
        unset($waiting->outbox['m-held']);
        $waiting->close();
    } finally {
        Http::$override = $override;
        fclose($slowPipes[1]);
        if (proc_get_status($slow)['running']) {
            proc_terminate($slow);
        }
        proc_close($slow);
    }

    // The other waits of an owner give the monitor its turn as well: a wait on a transport, proof of work, and a call
    // of an add-on's process (the same review). Each lasts a little over the two seconds between two samples here.
    $kept = static function (string $what, callable $wait) use ($root, $working): void {
        $home = $root . '/patient-' . bin2hex(random_bytes(4));
        $patient = new Runtime($home);
        try {
            $patient->startMonitoring();
            $patient->outbox['m-held'] = $working;
            $wait($patient);
            $during = readStatusJson(file_get_contents($home . '/' . LocalStatus::FILE));
            checkStatus($during['outbox'] === ['pending' => 1, 'unknown' => 0], 'a sample was taken and written during ' . $what);
        } finally {
            unset($patient->outbox['m-held']);
            $patient->close();
        }
    };
    $kept('a wait on a transport', static function (Runtime $owner): void {
        $owner->transportService()->wait(static fn (): bool => false, hrtime(true) / 1e9 + 2.4);
    });
    $kept('proof of work', static function (Runtime $owner): void {
        $until = microtime(true) + 2.4;
        for ($n = 0; microtime(true) < $until; $n++) {
            Gate::solve('w', 'key', 'body ' . $n, Gate::REQUIRE_MAX_BITS, $until);
        }
    });
    mkdir($root . '/waits', 0700);
    file_put_contents($root . '/waits/process.php', '<?php stream_get_contents(STDIN); usleep(2400000); echo json_encode(["result" => ["waited" => true], "exit_code" => 0]);');
    $manifest = new AddonManifest(null, $root . '/waits', $root . '/waits/aamio-addon.json', ['aamio_addon' => 2, 'name' => 'waits', 'version' => '0.0.1',
        'process' => ['php' => 'process.php'], 'commands' => ['wait' => ['help' => 'waits a moment']], 'tools' => []], 'remove it');
    $kept('a call of an add-on', static function (Runtime $owner) use ($manifest): void {
        checkStatus((AddonProcess::run($manifest, 'command', 'wait', [])['result']['waited'] ?? null) === true, 'the add-on of this test answered');
    });

    // ---------------------------------------------------------------------------------------------- the transports
    // Transports that could not be started are an observation that failed, never a count: zero up and zero down said
    // nothing was wrong where every partner bound to a transport was cut off (a review of 14 December 2026).
    $broken = new Runtime($root . '/broken');
    mkdir($root . '/broken/transports', 0700);
    file_put_contents($root . '/broken/transports/bindings.json', '{');
    $broken->startMonitoring();
    $row = LocalStatus::read($root . '/broken');
    checkStatus($row['state'] === 'current' && $row['transports'] === null && $row['carry'] === null, 'before the transports are asked for there is no observation of them');
    checkStatus($broken->startTransports() === false, 'transports whose bindings cannot be read are not started');
    $broken->monitor->sample();
    $row = LocalStatus::read($root . '/broken');
    checkStatus($row['state'] === 'current' && $row['transports'] === 'error' && $row['carry'] === 'error', 'transports that could not be started read as error, and so does what they carry');
    $broken->close();
    // And a transport counts as up only once it has said ready and while it does not say down: it was counted as up
    // from the moment its process had described itself (the same review).
    $links = new Runtime($root . '/links');
    $linked = $links->transportService();
    $process = static function (bool $ready, bool $down) use ($root): TransportProcess {
        $one = new TransportProcess('stand-in', '1', [PHP_BINARY, '-v'], $root, []);
        $one->readied = $ready;
        (new ReflectionProperty(TransportProcess::class, 'downSince'))->setValue($one, $down ? 1.0 : null);

        return $one;
    };
    $entry = static fn (?TransportProcess $of): array => ['manifest' => null, 'process' => $of, 'carrier' => $of === null ? null : new stdClass(),
        'crashes' => [], 'next' => 0.0, 'down' => $of === null ? 'waiting to start again' : null];
    $linked->running = ['ready' => $entry($process(true, false)), 'described' => $entry($process(false, false)), 'says-down' => $entry($process(true, true)), 'waiting' => $entry(null)];
    $links->startMonitoring();
    $row = LocalStatus::read($root . '/links');
    $linked->running = [];
    $links->close();
    checkStatus((array) $row['transports'] === ['up' => 1, 'down' => 3], 'a transport is up once it has said ready and while it does not say down: ' . json_encode($row['transports']));

    // --------------------------------------------------------------------------------------------- the last write
    // stopped is the owner's last write: after its transports have stopped, and before the home's lock is let go of.
    // It was the first step of the end, so a reader saw stopped while the owner still ran its transports and held the
    // home (a review of 14 December 2026).
    $last = new Runtime($root . '/last');
    $carried = $last->transportService();
    $carried->started = true;
    $last->startMonitoring();
    $goodbyes = [];
    Storage::useReplace(static function (string $from, string $to) use ($last, $carried, &$goodbyes): bool {
        if (basename($to) === LocalStatus::FILE && str_contains((string) file_get_contents($from), '"owner":"stopped"')) {
            // Asked the way another process would ask: through an open file of its own.
            $lock = fopen($last->home . '/' . Runtime::OWNER_LOCK, 'c+');
            $free = flock($lock, LOCK_EX | LOCK_NB);
            if ($free) {
                flock($lock, LOCK_UN);
            }
            fclose($lock);
            $goodbyes[] = ['transports run' => $carried->started, 'home free' => $free];
        }

        return @rename($from, $to);
    });
    try {
        $last->close();
    } finally {
        Storage::useReplace();
    }
    checkStatus($goodbyes === [['transports run' => false, 'home free' => false]], 'stopped is written once, after the transports have stopped and while the home is still held: ' . json_encode($goodbyes));
    $lock = fopen($root . '/last/' . Runtime::OWNER_LOCK, 'c+');
    checkStatus(flock($lock, LOCK_EX | LOCK_NB) && LocalStatus::read($root . '/last')['state'] === 'stopped', 'and the home is free after it');
    flock($lock, LOCK_UN);
    fclose($lock);

    // ------------------------------------------------------------------------------------------- counts and times
    // A time that is no number adds nothing, and one past any real time adds its cap: cast as they were, PHP 8.5
    // warned and a number nobody measured stood in the file. And a count stays at the top of its range: one past it
    // is a float, which made every later write invalid, so the owner wrote nothing more and said nothing of it (a
    // review of 14 December 2026).
    $counters = ['confirmed', 'queued', 'handed_over', 'unknown', 'bytes', 'confirmed_ms'];
    $odd = new Runtime($root . '/odd');
    $odd->startMonitoring();
    foreach ([NAN, INF, -INF, -5.0, 1.0e30] as $time) {
        $odd->monitor->sent('lan', 'confirmed', 1, $time);
    }
    $odd->monitor->sent('lan', 'confirmed', 1, 2.5);
    $odd->monitor->sample();
    $row = readStatusJson(file_get_contents($root . '/odd/' . LocalStatus::FILE));
    checkStatus($diagnostics === [], 'a time that is no number makes PHP say nothing: ' . implode(' | ', $diagnostics));
    checkStatus($row['sends']['lan'] === array_combine($counters, [6, 0, 0, 0, 6, 9000000000000002]),
        'a time that is no number adds nothing, and one past any real time its cap: ' . json_encode($row['sends']['lan']));
    (new ReflectionProperty(LocalStatus::class, 'sends'))->setValue($odd->monitor, ['lan' => array_fill_keys($counters, PHP_INT_MAX)]);
    $odd->monitor->sent('lan', 'confirmed', 10, 3.0);
    $odd->monitor->sample();
    $top = readStatusJson(file_get_contents($root . '/odd/' . LocalStatus::FILE));
    checkStatus($top['sequence'] > $row['sequence'] && $top['sends']['lan'] === array_fill_keys($counters, PHP_INT_MAX)
        && (LocalStatus::read($root . '/odd')['state'] ?? null) === 'current', 'a count at the top of its range stays there, and the owner goes on writing');
    $odd->close();

    // ------------------------------------------------------------------------------------- the server and its input
    // While the user is asked something, the monitor gets its turn and the transports do not: they never did there,
    // and with --monitor they were pumped inside the call that asked (a review of 14 December 2026). Between two
    // lines they are pumped as before. A stand-in for a carrier counts its rounds, and a stand-in for a client
    // answers 700 ms after it is told to.
    $setOn = static function (McpServer $server, string $name, mixed $value): void {
        (new ReflectionProperty(McpServer::class, $name))->setValue($server, $value);
    };
    file_put_contents($root . '/answers.php', '<?php $conn = stream_socket_client("tcp://" . $argv[1], $number, $text, 10); if ($conn === false) { exit(1); }'
        . ' fgets($conn); usleep(700000); fwrite($conn, json_encode(["jsonrpc" => "2.0", "id" => "aamio-1", "result" => ["action" => "accept"]]) . "\n");'
        . ' fgets($conn); usleep(700000); fwrite($conn, json_encode(["jsonrpc" => "2.0", "id" => 7, "method" => "ping"]) . "\n"); fgets($conn); fclose($conn);');
    $listening = stream_socket_server('tcp://127.0.0.1:0');
    $client = proc_open([PHP_BINARY, $root . '/answers.php', stream_socket_get_name($listening, false)], [['file', $nowhere, 'r'], ['file', $nowhere, 'w'], ['file', $nowhere, 'w']], $unused);
    $asking = new Runtime($root . '/asking');
    $carrier = new class () {
        public int $rounds = 0;

        public function pump(float $timeout): void
        {
            $this->rounds++;
        }

        public function busy(): bool
        {
            return false;
        }
    };
    $pumped = $asking->transportService();
    $pumped->started = true;
    $pumped->running = ['stand-in' => ['manifest' => null, 'process' => null, 'carrier' => $carrier, 'crashes' => [], 'next' => 0.0, 'down' => null]];
    // Nobody is bound to it, so what is bound is not read again while this runs.
    (new ReflectionProperty($pumped, 'knownAt'))->setValue($pumped, hrtime(true) / 1e9 + 3600);
    $asking->startMonitoring();
    $server = new McpServer($asking);
    $input = stream_socket_accept($listening, 10);
    try {
        checkStatus($input !== false, 'the stand-in for a client connected');
        $setOn($server, 'in', $input);
        $setOn($server, 'out', fopen('php://memory', 'w+'));
        $setOn($server, 'transporting', true);
        fwrite($input, "answer\n");
        $answered = (new ReflectionMethod(McpServer::class, 'ask'))->invoke($server, 'elicitation/create', [], 1);
        checkStatus(($answered['id'] ?? null) === 'aamio-1' && $carrier->rounds === 0, 'no round of the transports while the user is asked: ' . $carrier->rounds);
        fwrite($input, "next\n");
        $line = (new ReflectionMethod(McpServer::class, 'nextLine'))->invoke($server);
        checkStatus(str_contains((string) $line, '"ping"') && $carrier->rounds > 0, 'and between two lines they are pumped as before: ' . $carrier->rounds);
        fwrite($input, "end\n");
    } finally {
        if (is_resource($input)) {
            fclose($input);
        }
        fclose($listening);
        proc_close($client);
        $pumped->running = [];
        $asking->close();
    }
    // Standard input that cannot be waited on: said once, and only of transports that run. With the monitor alone it
    // was said at every line, of transports nobody had bound. And a stream that is no descriptor is not refused with
    // false by PHP 8, which throws: the server ended there (a review of 14 December 2026).
    $lines = [];
    $quiet = new Runtime($root . '/quiet', null, null, null, static function (string $line) use (&$lines): void {
        $lines[] = $line;
    });
    $quiet->startMonitoring();
    $server = new McpServer($quiet);
    $told = static function () use (&$lines): int {
        return count(array_filter($lines, static fn (string $line): bool => str_contains($line, 'cannot be waited on')));
    };
    $read = static function (bool $transporting) use ($server, $setOn): array {
        $memory = fopen('php://memory', 'w+');
        fwrite($memory, "one\ntwo\nthree\n");
        rewind($memory);
        $setOn($server, 'in', $memory);
        $setOn($server, 'inputCannotBeWaitedOn', false);
        $setOn($server, 'transporting', $transporting);
        $next = new ReflectionMethod(McpServer::class, 'nextLine');
        $got = [$next->invoke($server), $next->invoke($server), $next->invoke($server), $next->invoke($server)];
        fclose($memory);

        return $got;
    };
    checkStatus($read(false) === ["one\n", "two\n", "three\n", false] && $told() === 0, 'with the monitor alone, input that cannot be waited on is read all the same, and nothing is said of transports');
    checkStatus($read(true) === ["one\n", "two\n", "three\n", false] && $told() === 1
        && (new ReflectionProperty(McpServer::class, 'transporting'))->getValue($server) === false, 'with transports it is said once, and they run while a call is served');
    $quiet->close();
    // serve --monitor needs no process of its own. On Windows it started the one that passes standard input on, which
    // transports need there, for the monitor alone: where proc_open is not there the server then did not start at
    // all, and everywhere its first answer came half a second later (a review of 14 December 2026). With proc_open
    // taken away no such process can be started, so a server that answers shows there is none.
    $stub = $root . '/stub.php';
    file_put_contents($stub, '<?php require ' . var_export(__DIR__ . '/bootstrap.php', true) . ';'
        . ' Aamio\Http::$override = static fn () => [503, [], []];');
    $alone = $root . '/alone';
    $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $stub, '-d', 'disable_functions=proc_open', __DIR__ . '/../bin/aamio',
        '--home', $alone, 'serve', '--monitor'], [['pipe', 'r'], ['file', $root . '/alone.out', 'w'], ['file', $root . '/alone.err', 'w']], $pipes);
    try {
        fwrite($pipes[0], '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n");
        fflush($pipes[0]);
        checkStatus(statusWait(static fn (): bool => str_contains((string) file_get_contents($root . '/alone.out'), '"id":1'), 15), 'serve --monitor answers where no process can be started: ' . file_get_contents($root . '/alone.err'));
        checkStatus((LocalStatus::read($alone)['state'] ?? null) === 'current', 'and its snapshot is there');
        fclose($pipes[0]);
        checkStatus(statusExit($process, 10) === 0, 'the end of its input ends it, with 0');
        checkStatus((LocalStatus::read($alone)['state'] ?? null) === 'stopped' && readStatusJson(file_get_contents($root . '/alone.out'))['id'] === 1, 'with stopped, and nothing but the protocol on standard output');
    } finally {
        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
        proc_close($process);
    }

    // Real CLI watch against an in-process, deliberately unavailable board. No outside network.
    file_put_contents($stub, '<?php require ' . var_export(__DIR__ . '/bootstrap.php', true) . ';'
        . ' Aamio\Http::$override = static function ($method, $url) {'
        . ' if (!str_ends_with($url, "/watch")) { exit(77); } return [404, [], []]; };');
    statusCli($root . '/watch', ['poke', 'watch', '--monitor'], 0, $stub);
    $watch = readStatusJson(file_get_contents($root . '/watch/' . LocalStatus::FILE));
    checkStatus($watch['owner'] === 'stopped' && $watch['listeners']['board'] === 'retrying' && $watch['presence'] === 'off',
        'watch cannot claim listening before a valid response, no presence');

    if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_set_ctrl_handler') && function_exists('sapi_windows_generate_ctrl_event')) {
        // Ctrl+C on Windows ended a watch where it stood, and its snapshot went on saying running: after the only way
        // there is to end one (a review of 14 December 2026). Ctrl+Break, which can be raised for a process group
        // from here, takes the same way through the same handler.
        file_put_contents($stub, '<?php require ' . var_export(__DIR__ . '/bootstrap.php', true) . ';'
            . ' Aamio\Http::$override = static function ($method, $url, $body) {'
            . ' if (!str_ends_with($url, "/watch")) { exit(77); }'
            . ' return [200, ["places" => array_fill(0, count(json_decode($body, true)["places"]), ["posts" => []]), "next" => 1], []]; };');
        $interrupted = $root . '/interrupted';
        $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $stub, __DIR__ . '/../bin/aamio', '--home', $interrupted, 'poke', 'watch', '--monitor'],
            [['pipe', 'r'], ['file', $root . '/interrupted.out', 'w'], ['file', $root . '/interrupted.err', 'w']], $pipes, null, null, ['create_process_group' => true]);
        try {
            checkStatus(statusWait(static fn (): bool => (LocalStatus::read($interrupted)['listeners']->board ?? null) === 'listening', 15), 'a watch listens: ' . file_get_contents($root . '/interrupted.err'));
            checkStatus(sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_BREAK, proc_get_status($process)['pid']), 'Ctrl+Break was raised for it');
            $code = statusExit($process, 10);
            checkStatus($code === -1073741510 && (LocalStatus::read($interrupted)['state'] ?? null) === 'stopped',
                'Ctrl+Break on Windows ends a watch with stopped, and with the exit code it always ended with: ' . json_encode($code));
        } finally {
            fclose($pipes[0]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
        // And while the board holds the watch: PHP runs the handler inside the call's report of its progress, and an
        // exit from there waited for the board's answer, the whole wait of a watch. The call is given up instead.
        // A board of this test's own takes the watch here and says nothing for a minute.
        file_put_contents($root . '/silent.php', '<?php $server = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($server, false), "\n";'
            . ' $held = []; $until = time() + 60; while (time() < $until) { $conn = @stream_socket_accept($server, 1); if ($conn !== false) { $held[] = $conn; } }');
        $silent = proc_open([PHP_BINARY, $root . '/silent.php'], [['file', $nowhere, 'r'], ['pipe', 'w'], ['file', $nowhere, 'w']], $silentPipes);
        $board = 'http://' . trim((string) fgets($silentPipes[1]));
        $waited = $root . '/waited';
        $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/aamio', '--home', $waited, 'poke', 'watch', '--monitor'],
            [['pipe', 'r'], ['file', $root . '/waited.out', 'w'], ['file', $root . '/waited.err', 'w']], $pipes, null,
            ['AAMIO_BOARD' => $board, 'AAMIO_HOST' => $board, 'NO_PROXY' => '127.0.0.1'] + getenv(), ['create_process_group' => true]);
        try {
            checkStatus(preg_match('~\Ahttp://127\.0\.0\.1:[0-9]+\z~', $board) === 1 && statusWait(static fn (): bool => (LocalStatus::read($waited)['state'] ?? null) === 'current', 15),
                'a watch waits at a board that says nothing: ' . file_get_contents($root . '/waited.err'));
            // Well inside the call: the board has the watch by now.
            usleep(1500000);
            $began = hrtime(true);
            checkStatus(sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_BREAK, proc_get_status($process)['pid']), 'Ctrl+Break was raised for it');
            $code = statusExit($process, 10);
            checkStatus($code === -1073741510 && (LocalStatus::read($waited)['state'] ?? null) === 'stopped' && (hrtime(true) - $began) / 1e9 < 6,
                'a watch the board holds is given up for Ctrl+Break, and ends with stopped: ' . json_encode($code) . ' after ' . round((hrtime(true) - $began) / 1e9, 1) . ' s');
        } finally {
            fclose($pipes[0]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            fclose($silentPipes[1]);
            proc_terminate($silent);
            proc_close($silent);
        }
    }

    $probe = new Runtime($root . '/readiness');
    $probe->startMonitoring();
    $states = [];
    Http::$override = static function ($method, $url, $body) use ($probe, &$states): array {
        $s = LocalStatus::read($probe->home);
        $states[] = [$s['listeners']->board, $s['presence']];
        $places = array_fill(0, count(readStatusJson($body)['places']), ['posts' => []]);

        return match (count($states)) {
            1 => [200, ['places' => $places, 'next' => -1], []],
            2, 4 => [200, ['places' => $places, 'next' => 1], []],
            3 => [200, ['places' => [['scope' => 'wrong-place', 'posts' => []]], 'next' => 2], []],
            5 => [503, [], ['retry-after' => '1']],
            default => [404, [], []],
        };
    };
    try {
        $probe->pokes()->run(static function () use (&$states): bool { return count($states) >= 6; }, null, static function (): void {});
        checkStatus(array_column($states, 0) === ['retrying', 'retrying', 'listening', 'retrying', 'listening', 'retrying']
            && array_unique(array_column($states, 1)) === ['off'], 'watch validates cursor and matching scopes before reporting listening');
    } finally {
        $probe->close();
    }

    if (in_array('--heartbeat', $argv, true)) {
        // Real idle time tests the OS clock and stdin handling. No live credentials, board or service. And no process
        // of the server's own, here either: it waits on standard input as it is, also on Windows.
        $serve = $root . '/serve';
        file_put_contents($stub, '<?php require ' . var_export(__DIR__ . '/bootstrap.php', true) . ';'
            . ' Aamio\Http::$override = static fn () => [503, [], []];');
        $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $stub, '-d', 'disable_functions=proc_open', __DIR__ . '/../bin/aamio',
            '--home', $serve, 'serve', '--monitor'], [['pipe', 'r'], ['file', $root . '/out', 'w'], ['file', $root . '/err', 'w']], $pipes);
        try {
            $first = null;
            $heartbeat = false;
            $until = hrtime(true) / 1e9 + 20;
            while (hrtime(true) / 1e9 < $until) {
                usleep(100000);
                $live = LocalStatus::read($serve);
                if ($live['state'] === 'current') {
                    $first ??= $live;
                    if ($live['steady_s'] >= $first['steady_s'] + 10 && $live['sequence'] > $first['sequence']) {
                        $heartbeat = true;
                        break;
                    }
                }
            }
            fwrite($pipes[0], '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n");
            fclose($pipes[0]);
            $until = hrtime(true) / 1e9 + 8;
            while (($info = proc_get_status($process))['running'] && hrtime(true) / 1e9 < $until) {
                usleep(100000);
            }
            checkStatus(!$info['running'] && $info['exitcode'] === 0, 'serve exits cleanly on EOF');
            checkStatus($heartbeat && LocalStatus::read($serve)['state'] === 'stopped', 'idle serve heartbeat and graceful shutdown');
            checkStatus(readStatusJson(file_get_contents($root . '/out'))['id'] === 1, 'only protocol on stdout');
        } finally {
            if (is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }
    checkStatus($diagnostics === [], 'nothing in all of this made PHP say anything: ' . implode(' | ', $diagnostics));
    echo "$checks checks passed\n";
} finally {
    Storage::useReplace();
    foreach (['runtime', 'next', 'owner', 'busy', 'waiting', 'broken', 'links', 'last', 'odd', 'asking', 'quiet', 'probe'] as $name) {
        if (isset($$name) && $$name instanceof Runtime) {
            $$name->close();
        }
    }
    clearStatusFixture($root);
}
