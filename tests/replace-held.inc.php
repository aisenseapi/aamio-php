<?php

declare(strict_types=1);

/*
 * A file of the home replaced while another program holds it for a moment, as in aamio-python's
 * tests/test_replace_held.py and the Node runtime's test/node-replace.test.mjs (a review of 7 December 2026).
 *
 * Windows refuses a rename over a file another program holds, and a sync client such as Dropbox opens a file the
 * moment it changes: inside a Dropbox folder between a fifth and a half of the writes of state.json were refused, each
 * for under a second. PHP says it as rename() false with "Access is denied (code: 5)" as its last error, or code 32
 * for a sharing violation. The rename is tried again on Windows for up to two seconds.
 *
 * Included by tests/runtime.php, with $root and $check in scope.
 */

use Aamio\Carry;
use Aamio\CarryRefused;
use Aamio\CarryState;
use Aamio\Keys;
use Aamio\Runtime;
use Aamio\Storage;
use Aamio\TransportConfig;

echo "a file of the home held for a moment by another program\n";

(static function () use ($root, $check): void {
    $hRoot = $root . DIRECTORY_SEPARATOR . 'replace-held';
    mkdir($hRoot, 0700, true);
    $quietly = static function (string $line): void {
    };

    // First what needs nothing new: on Windows, a program that really holds the file, as Dropbox does, open for
    // reading and sharing reads only.
    if (Storage::isWindows()) {
        $home = $hRoot . DIRECTORY_SEPARATOR . 'really-held';
        $runtime = new Runtime($home, 'https://fake.test', null, false, $quietly);
        $runtime->saveJson('held.json', ['n' => 1]);
        $path = $home . DIRECTORY_SEPARATOR . 'held.json';
        $script = "\$f = [System.IO.File]::Open('" . $path . "', 'Open', 'Read', 'Read'); [Console]::Out.WriteLine('held'); [Console]::Out.Flush(); Start-Sleep -Milliseconds 300; \$f.Close()";
        $holder = proc_open(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script], [1 => ['pipe', 'w']], $pipes);
        $said = is_resource($holder) ? trim((string) fgets($pipes[1])) : '';
        $error = '';
        try {
            $runtime->saveJson('held.json', ['n' => 2]);
        } catch (\Throwable $thrown) {
            $error = $thrown->getMessage();
        }
        if (is_resource($holder)) {
            fclose($pipes[1]);
            proc_close($holder);
        }
        $kept = json_decode((string) @file_get_contents($path), true);
        $check($said === 'held' && $error === '' && is_array($kept) && ($kept['n'] ?? null) === 2, 'on Windows a file of the home that another program holds for a moment is written once it lets go', $error);
        $check(glob($home . DIRECTORY_SEPARATOR . '*.tmp') === [], 'and no part of it is left beside it');
        $runtime->close();
    }

    $dir = $hRoot . DIRECTORY_SEPARATOR . 'unit';
    mkdir($dir, 0700, true);
    $files = static function (string $name) use ($dir): array {
        $source = $dir . DIRECTORY_SEPARATOR . $name . '.tmp';
        $target = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($source, 'new');
        file_put_contents($target, 'old');

        return [$source, $target];
    };
    // A rename refusing its first $times calls with what PHP says for a file another program holds, then the real one.
    $held = static function (int $times, \ArrayObject $calls, string $message = 'Access is denied (code: 5)', ?string $only = null): \Closure {
        return static function (string $from, string $to) use ($times, $calls, $message, $only): bool {
            $calls->append(basename($to));
            $counted = array_filter($calls->getArrayCopy(), static fn (string $name): bool => $only === null || $name === $only);
            if (($only === null || basename($to) === $only) && count($counted) <= $times) {
                @trigger_error('rename(' . $from . ',' . $to . '): ' . $message, E_USER_WARNING);

                return false;
            }

            return @rename($from, $to);
        };
    };
    $recorded = static function (\ArrayObject $paused): \Closure {
        return static function (int $microseconds) use ($paused): void {
            $paused->append($microseconds);
        };
    };

    try {
        [$source, $target] = $files('a.json');
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(3, $calls), $recorded($paused), true);
        $ok = Storage::replace($source, $target);
        $pause = Storage::REPLACE_PAUSE_US;
        $check($ok && file_get_contents($target) === 'new' && !file_exists($source) && count($calls) === 4 && $paused->getArrayCopy() === [$pause, $pause, $pause], 'a replace held for a moment on Windows is tried again', count($calls) . ' calls');

        [$source, $target] = $files('b.json');
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(PHP_INT_MAX, $calls), $recorded($paused), true);
        $ok = Storage::replace($source, $target);
        $last = (string) (error_get_last()['message'] ?? '');
        $check(!$ok && count($calls) === Storage::REPLACE_TRIES && count($paused) === Storage::REPLACE_TRIES - 1 && Storage::REPLACE_TRIES * Storage::REPLACE_PAUSE_US === 2000000 && file_get_contents($target) === 'old' && str_contains($last, '(code: 5)'), 'a replace held past two seconds is refused as before, with what Windows said as the last error', count($calls) . ' calls');

        [$source, $target] = $files('c.json');
        $calls = new \ArrayObject();
        Storage::useReplace($held(2, $calls, 'The process cannot access the file because it is being used by another process (code: 32)'), $recorded(new \ArrayObject()), true);
        $check(Storage::replace($source, $target) && file_get_contents($target) === 'new' && count($calls) === 3, 'a sharing violation is a held file too');

        // On POSIX a refused rename is a fact about the folder, not a program holding the file for a moment.
        [$source, $target] = $files('d.json');
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(1, $calls), $recorded($paused), false);
        $check(!Storage::replace($source, $target) && count($calls) === 1 && count($paused) === 0, 'elsewhere a refused replace is said at once');

        [$source, $target] = $files('e.json');
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(1, $calls, 'There is not enough space on the disk. (code: 112)'), $recorded($paused), true);
        $check(!Storage::replace($source, $target) && count($calls) === 1 && count($paused) === 0, 'other errors are not tried again');

        $home = $hRoot . DIRECTORY_SEPARATOR . 'home';
        $runtime = new Runtime($home, 'https://fake.test', null, false, $quietly);
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(2, $calls, 'Access is denied (code: 5)', 'state.json'), $recorded($paused), true);
        $error = '';
        try {
            $runtime->saveState();
        } catch (\Throwable $thrown) {
            $error = $thrown->getMessage();
        }
        Storage::useReplace();
        $state = json_decode((string) @file_get_contents($home . DIRECTORY_SEPARATOR . 'state.json'), true);
        $tries = count(array_filter($calls->getArrayCopy(), static fn (string $name): bool => $name === 'state.json'));
        $check($error === '' && is_array($state) && $tries === 3 && count($paused) === 2 && glob($home . DIRECTORY_SEPARATOR . '*.tmp') === [], "the home's own files go through it: state.json held twice is written on the third try", $error);
        $runtime->close();

        // carry.json, the transport settings and the archive were renamed with one try until 14 December 2026. A
        // program that held carry.json for a moment ended the command that asked with carry_storage_failed, and its
        // process took and sent nothing more over any transport.
        $seed = static fn (int $from): string => bin2hex(implode('', array_map('chr', range($from, $from + 31))));
        $a = Keys::fromSeedHex($seed(0));
        $b = Keys::fromSeedHex($seed(32));
        $T = 1794700000;
        $oneWay = CarryState::profile('readable', false, true);
        $carried = static fn (): string => Carry::write($a, $b->publicRaw(), Carry::READABLE, Carry::MESSAGE, 0, str_repeat("\0", 8), 1, $T + 300, 'hei');
        $refusal = static function (callable $attempt): ?string {
            try {
                $attempt();
            } catch (CarryRefused $refused) {
                return $refused->carryCode;
            }

            return null;
        };
        $of = static fn (\ArrayObject $calls, string $name): int => count(array_filter($calls->getArrayCopy(), static fn (string $one): bool => $one === $name));

        $file = $hRoot . DIRECTORY_SEPARATOR . 'carry-held' . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . 'carry.json';
        $receiver = new CarryState($b, $file);
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(2, $calls, 'Access is denied (code: 5)', 'carry.json'), $recorded($paused), true);
        $error = '';
        $answer = [null, null];
        try {
            $answer = $receiver->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T);
        } catch (\Throwable $thrown) {
            $error = $thrown->getMessage();
        }
        $check($error === '' && $answer[0] === 'accepted' && is_string($answer[1]) && $of($calls, 'carry.json') >= 3 && count($paused) === 2 && glob(dirname($file) . DIRECTORY_SEPARATOR . '*.tmp') === [],
            'the carrier state held for a moment is written, and its receipt goes out', $error);
        $again = $receiver->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T);
        Storage::useReplace();
        $after = (new CarryState($b, $file))->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T);
        $check($again[0] === 'duplicate' && $again[1] === $answer[1] && $after[0] === 'duplicate' && $after[1] === $answer[1],
            'and the state goes on: a copy gets the same receipt, also after a restart');

        $file = $hRoot . DIRECTORY_SEPARATOR . 'carry-held-long' . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . 'carry.json';
        $receiver = new CarryState($b, $file);
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(PHP_INT_MAX, $calls, 'Access is denied (code: 5)', 'carry.json'), $recorded($paused), true);
        $first = $refusal(static fn () => $receiver->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T));
        $tries = $of($calls, 'carry.json');
        $second = $refusal(static fn () => $receiver->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T));
        Storage::useReplace();
        $restarted = (new CarryState($b, $file))->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T);
        $check($first === 'carry_storage_failed' && $tries === Storage::REPLACE_TRIES && count($paused) === Storage::REPLACE_TRIES - 1 && $second === 'carry_storage_failed' && $restarted[0] === 'accepted',
            'a carrier state held past two seconds is refused as before, with no receipt for what was not kept', json_encode([$first, $tries, count($paused), $second, $restarted[0]]));

        $file = $hRoot . DIRECTORY_SEPARATOR . 'carry-held-elsewhere' . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . 'carry.json';
        $receiver = new CarryState($b, $file);
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(1, $calls, 'Access is denied (code: 5)', 'carry.json'), $recorded($paused), false);
        $first = $refusal(static fn () => $receiver->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T));
        Storage::useReplace();
        $check($first === 'carry_storage_failed' && $of($calls, 'carry.json') === 1 && count($paused) === 0, 'and elsewhere a carrier state that is refused is said at once');

        $home = $hRoot . DIRECTORY_SEPARATOR . 'settings-held';
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(2, $calls, 'Access is denied (code: 5)', 'here.json'), $recorded($paused), true);
        $error = '';
        try {
            (new TransportConfig($home))->setHere('lan', 'lan', ['192.0.2.7', 4011], $T);
        } catch (\Throwable $thrown) {
            $error = $thrown->getMessage();
        }
        Storage::useReplace();
        $here = json_decode((string) @file_get_contents($home . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . 'here.json'), true);
        $check($error === '' && ($here['transports']['lan']['here'] ?? null) === ['192.0.2.7', 4011] && $of($calls, 'here.json') === 3 && count($paused) === 2
            && glob($home . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . '*.tmp') === [], 'the transport settings held for a moment are written', $error);

        $home = $hRoot . DIRECTORY_SEPARATOR . 'archive-held';
        mkdir($home . DIRECTORY_SEPARATOR . 'archive', 0700, true);
        $now = 1800000000;
        $inbox = $home . DIRECTORY_SEPARATOR . 'archive' . DIRECTORY_SEPARATOR . 'inbox.jsonl';
        file_put_contents($inbox, json_encode(['kind' => 'received', 'at' => $now - 40 * 86400, 'n' => 'old']) . "\n" . json_encode(['kind' => 'received', 'at' => $now - 86400, 'n' => 'new']) . "\n");
        $calls = new \ArrayObject();
        $paused = new \ArrayObject();
        Storage::useReplace($held(2, $calls, 'Access is denied (code: 5)', 'inbox.jsonl'), $recorded($paused), true);
        $error = '';
        $gone = ['removed' => null];
        try {
            $gone = Storage::prune($home, Storage::parsePolicy('days:30'), (float) $now);
        } catch (\Throwable $thrown) {
            $error = $thrown->getMessage();
        }
        Storage::useReplace();
        $left = array_map(static fn (string $line): mixed => json_decode($line, true)['n'] ?? null, array_values(array_filter(explode("\n", (string) file_get_contents($inbox)))));
        $check($error === '' && $gone['removed'] === 1 && $left === ['new'] && $of($calls, 'inbox.jsonl') === 3 && count($paused) === 2
            && glob($home . DIRECTORY_SEPARATOR . 'archive' . DIRECTORY_SEPARATOR . '*.tmp') === [], 'an archive file held for a moment is tidied', $error);

        if (Storage::isWindows()) {
            // And a program that really holds carry.json, as a scanner or a sync client does.
            $file = $hRoot . DIRECTORY_SEPARATOR . 'carry-really-held' . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . 'carry.json';
            $receiver = new CarryState($b, $file);
            $receiver->deliver($carried(), [$a->publicRaw()], $oneWay, 0, $T);
            $next = Carry::write($a, $b->publicRaw(), Carry::READABLE, Carry::MESSAGE, 0, "\1" . str_repeat("\0", 7), 1, $T + 300, 'hei');
            $script = "\$f = [System.IO.File]::Open('" . $file . "', 'Open', 'Read', 'Read'); [Console]::Out.WriteLine('held'); [Console]::Out.Flush(); Start-Sleep -Milliseconds 300; \$f.Close()";
            $holder = proc_open(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script], [1 => ['pipe', 'w']], $pipes);
            $said = is_resource($holder) ? trim((string) fgets($pipes[1])) : '';
            $taken = $refusal(static fn () => $receiver->deliver($next, [$a->publicRaw()], $oneWay, 1, $T + 1));
            if (is_resource($holder)) {
                fclose($pipes[1]);
                proc_close($holder);
            }
            $known = (new CarryState($b, $file))->deliver($next, [$a->publicRaw()], $oneWay, 2, $T + 2);
            $check($said === 'held' && $taken === null && $known[0] === 'duplicate' && glob(dirname($file) . DIRECTORY_SEPARATOR . '*.tmp') === [],
                'on Windows a carrier state that another program really holds is written once it lets go', (string) $taken);
        }
    } finally {
        Storage::useReplace();
    }
})();
