<?php

declare(strict_types=1);

/*
 * aamio contact show and aamio contact inspect, and aamio_contact_show and aamio_contact_inspect over MCP, against
 * testdata/contact_vectors.json. tools/contact-vectors.py in the service's repository makes that file and says the
 * rules, and every client has the same file, so the same bytes get the same answer in Python, Node, PHP and the
 * compiled program. Every case goes through the command line as a process of its own: inspect with the bytes on
 * standard input, show with a home made for the case, whose files and times are the same afterwards. The inspect cases
 * a JSON string can carry go through the MCP server as well. Nothing here reaches the network, and no home is made that
 * was not there.
 *
 * Included by tests/run.php, with $check in scope.
 */

use Aamio\Coded;
use Aamio\ContactLink;
use Aamio\Http;
use Aamio\Keys;
use Aamio\McpServer;
use Aamio\Runtime;

echo "the contact link: the shared vectors\n";

(static function () use ($check): void {
    $repo = dirname(__DIR__);
    // As the file is in the repository: a checkout on Windows may give each line a carriage return, which is not the file's.
    $asWritten = static fn (string $text): string => str_replace("\r\n", "\n", $text);
    $raw = $asWritten((string) file_get_contents($repo . '/testdata/contact_vectors.json'));
    $vectors = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $check($vectors['version'] === 1 && $vectors['limit_bytes'] === ContactLink::LIMIT && $vectors['show_note'] === ContactLink::SHOW_NOTE && $vectors['inspect_note'] === ContactLink::INSPECT_NOTE
        && count($vectors['inspect']) >= 40 && count($vectors['show']) >= 12, 'the limit and the two notes are the ones the file names');
    $apart = [];
    foreach (['aamio-python', 'aamio-js', 'aamio-cli'] as $client) {
        $copy = dirname($repo) . '/' . $client . '/testdata/contact_vectors.json';
        if (is_file($copy) && $asWritten((string) file_get_contents($copy)) !== $raw) {
            $apart[] = $client;
        }
    }
    $check($apart === [], 'the vectors are the file the other clients beside this checkout have, byte for byte' . ($apart === [] ? '' : ': not in ' . implode(', ', $apart)));

    // An answer is the whole object, and a refusal its error_code, beside words that are this client's own.
    $fits = static function (mixed $got, array $expect): bool {
        if (!array_key_exists('error_code', $expect)) {
            return $got === $expect;
        }

        return is_array($got) && array_keys($got) === ['error', 'error_code'] && is_string($got['error']) && $got['error'] !== '' && $got['error_code'] === $expect['error_code'];
    };
    // Whether words hold nothing of what was read: no eight letters, digits, - or _ in a row that it holds, in any case.
    $repeatsNothing = static function (string $words, string $read): bool {
        preg_match_all('/[A-Za-z0-9_-]{8,}/', $read, $runs);
        $pieces = [];
        foreach ($runs[0] as $run) {
            for ($at = 0; $at + 8 <= strlen($run); $at++) {
                $pieces[strtolower(substr($run, $at, 8))] = true;
            }
        }
        foreach (array_keys($pieces) as $piece) {
            if (str_contains(strtolower($words), (string) $piece)) {
                return false;
            }
        }

        return true;
    };
    $bytesOf = static fn (array $case): string => (string) hex2bin($case['input_hex']);
    $refused = static fn (array $case): bool => array_key_exists('error_code', $case['expect']);
    $alice = null;
    foreach ($vectors['show'] as $case) {
        if ($alice === null && array_key_exists('key_file', $case) && !isset($case['env']) && isset($case['expect']['link'])) {
            $alice = $case;
        }
    }

    // ------------------------------------------------------------------------------------------- the rules alone
    $differ = [];
    foreach ($vectors['inspect'] as $case) {
        try {
            $got = ContactLink::inspect($bytesOf($case));
        } catch (\Throwable $error) {
            $got = ['error' => $error->getMessage(), 'error_code' => $error instanceof Coded ? $error->errorCode() : get_class($error)];
        }
        if (!$fits($got, $case['expect']) || ($refused($case) && !$repeatsNothing($got['error'], $bytesOf($case)))) {
            $differ[] = $case['name'] . ' (' . json_encode($got, JSON_UNESCAPED_SLASHES) . ')';
        }
    }
    $check($differ === [], 'the rules give every inspect case of the file, ' . count($vectors['inspect']) . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));
    $check($alice !== null && ContactLink::card(Keys::fromSeedHex(trim($alice['key_file']))->public) === $alice['expect'], 'and a key made from the seed of the file gives the card it names');
    // The table stands for fourteen ways to write the points of small order: each of the seven, with the sign bit and without.
    $small = 0;
    foreach (['0000000000000000000000000000000000000000000000000000000000000000', '0100000000000000000000000000000000000000000000000000000000000000',
        '26e8958fc2b227b045c3f489f2ef98f0d5dfac05d3c63339b13802886d53fc05', 'c7176a703d4dd84fba3c0b760d10670f2a2053fa2c39ccc64ec7fd7792ac037a',
        'ecffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7f', 'edffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7f',
        'eeffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7f'] as $hex) {
        foreach ([0x00, 0x80] as $sign) {
            $point = (string) hex2bin($hex);
            $point[31] = chr(ord($point[31]) | $sign);
            foreach ([\Aamio\Codec::b64url($point), \Aamio\Ask::linkOf(\Aamio\Codec::b64url($point))] as $given) {
                try {
                    ContactLink::inspect($given);
                } catch (Coded $error) {
                    $small += $error->errorCode() === 'contact_key_nobody_holds' ? 1 : 0;
                }
            }
        }
    }
    $check($small === 28, 'all fourteen encodings of a point of small order are a key nobody holds, alone and in a link (' . $small . ' of 28)');

    // --------------------------------------------------------------------------------------- the command line
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-php-contact-link-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $cwd = $root . DIRECTORY_SEPARATOR . 'cwd';
    mkdir($cwd, 0700, true);
    // Where a child would make a home if it took the default one. Neither is ever made.
    $defaultHome = $root . DIRECTORY_SEPARATOR . 'not-made-default-home';
    $userHome = $root . DIRECTORY_SEPARATOR . 'not-made-user-home';
    // The parent's environment with no AAMIO_ variable in it, and the default home pointed at a place that is not there.
    $environment = [];
    foreach (getenv() as $name => $value) {
        if (stripos((string) $name, 'AAMIO_') !== 0 && strcasecmp((string) $name, 'HOME') !== 0) {
            $environment[(string) $name] = (string) $value;
        }
    }
    $environment['AAMIO_HOME'] = $defaultHome;
    $environment['HOME'] = $userHome;

    $started = 0;
    /** A child, its output into files, its standard input a pipe: written and closed by $feed, or left open while it runs when $input is null. */
    $start = static function (array $command, ?string $input, array $env) use ($root, $cwd, &$started): array {
        $started++;
        $out = $root . DIRECTORY_SEPARATOR . 'child-' . $started . '.out';
        $err = $root . DIRECTORY_SEPARATOR . 'child-' . $started . '.err';
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, $cwd, $env);

        return [$process, $pipes, $out, $err, $input];
    };
    $feed = static function (array $child): void {
        [$process, $pipes, , , $input] = $child;
        if (is_resource($process) && $input !== null) {
            @fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
    };
    /** [exit, stdout, stderr, whether it was still running at the end of $limit seconds and was stopped]. */
    $finish = static function (array $child, float $limit = 60.0): array {
        [$process, $pipes, $out, $err, $input] = $child;
        if (!is_resource($process)) {
            return [-1, '', 'could not be started', false];
        }
        $deadline = microtime(true) + $limit;
        $code = null;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $code = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                break;
            }
            usleep(10000);
        }
        if ($input === null) {
            fclose($pipes[0]);
        }
        proc_close($process);
        $said = [(string) @file_get_contents($out), (string) @file_get_contents($err)];
        @unlink($out);
        @unlink($err);

        return [$code ?? -1, $said[0], $said[1], $code === null];
    };
    $once = static function (array $command, ?string $input, array $env, float $limit = 60.0) use ($start, $feed, $finish): array {
        $child = $start($command, $input, $env);
        $feed($child);

        return $finish($child, $limit);
    };
    // The PHP a child gets: this one, with sodium on its command line when the child's own configuration lacks it.
    [, $loaded] = $once([PHP_BINARY, '-r', 'echo extension_loaded("sodium") ? "yes" : "no";'], '', $environment);
    $php = trim($loaded) === 'yes' ? [PHP_BINARY] : [PHP_BINARY, '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=sodium'];
    $aamio = array_merge($php, [$repo . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio']);
    $snapshot = static function (string $path) use (&$snapshot): ?array {
        clearstatcache(true);
        if (!file_exists($path)) {
            return null;
        }
        if (!is_dir($path)) {
            // A file the owner holds locked, as owner.lock beside a runtime that runs, cannot be read on Windows: its size
            // and time are what is compared then.
            return ['mtime' => filemtime($path), 'bytes' => filesize($path), 'sha256' => @hash_file('sha256', $path)];
        }
        $seen = ['mtime' => filemtime($path), 'in' => []];
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $seen['in'][$entry] = $snapshot($path . DIRECTORY_SEPARATOR . $entry);
            }
        }

        return $seen;
    };
    // Back two hours, so that a file made and taken away within the second the case runs in still moves the folder's time.
    $past = static function (string $path) use (&$past): void {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $past($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
        }
        if (file_exists($path)) {
            touch($path, time() - 7200);
        }
    };

    // Every inspect case at once, each its own process, with a home given that is not there and stays not there.
    $nowhere = $root . DIRECTORY_SEPARATOR . 'no-home-for-inspect';
    $children = [];
    foreach ($vectors['inspect'] as $at => $case) {
        $children[$at] = $start(array_merge($aamio, ['--home', $nowhere, 'contact', 'inspect']), $bytesOf($case), $environment);
    }
    array_map($feed, $children);
    $differ = [];
    foreach ($vectors['inspect'] as $at => $case) {
        [$code, $out, $err, $late] = $finish($children[$at]);
        $got = json_decode($out, true);
        $why = match (true) {
            $late => 'it did not end',
            $code !== ($refused($case) ? 1 : 0) => 'exit ' . $code . ' ' . trim($err),
            !$fits($got, $case['expect']) => 'answered ' . trim($out),
            $refused($case) && !$repeatsNothing($got['error'], $bytesOf($case)) => 'its words repeat what was read',
            $err !== '' => 'said on stderr: ' . trim($err),
            default => null,
        };
        if ($why !== null) {
            $differ[] = $case['name'] . ' (' . $why . ')';
        }
    }
    $check($differ === [], 'aamio contact inspect answers every case of the file, with the bytes on standard input: ' . count($vectors['inspect']) . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));
    $check(!file_exists($nowhere), 'and the home it was given was not made: inspect opens no home');

    // Every show case at once, each with a home of its own and only the environment the case gives.
    $cases = [];
    foreach ($vectors['show'] as $at => $case) {
        $home = $root . DIRECTORY_SEPARATOR . 'show-' . $at;
        if (($case['home'] ?? null) !== 'missing') {
            mkdir($home, 0700, true);
            if (array_key_exists('key_file', $case)) {
                file_put_contents($home . DIRECTORY_SEPARATOR . 'key', $case['key_file']);
            }
            $past($home);
        }
        $cases[$at] = [$home, $snapshot($home), $start(array_merge($aamio, ['--home', $home, 'contact', 'show']), '', array_merge($environment, $case['env'] ?? []))];
    }
    array_map($feed, array_column($cases, 2));
    $differ = [];
    foreach ($vectors['show'] as $at => $case) {
        [$home, $before, $child] = $cases[$at];
        [$code, $out, $err, $late] = $finish($child);
        $got = json_decode($out, true);
        $why = match (true) {
            $late => 'it did not end',
            $code !== ($refused($case) ? 1 : 0) => 'exit ' . $code . ' ' . trim($err),
            !$fits($got, $case['expect']) => 'answered ' . trim($out),
            $refused($case) && !$repeatsNothing($got['error'], (string) ($case['key_file'] ?? '')) => 'its words repeat the key file',
            $err !== '' => 'said on stderr: ' . trim($err),
            $snapshot($home) !== $before => 'the home changed: ' . json_encode($snapshot($home)),
            ($case['home'] ?? null) === 'missing' && file_exists($home) => 'a home was made',
            default => null,
        };
        if ($why !== null) {
            $differ[] = $case['name'] . ' (' . $why . ')';
        }
    }
    $check($differ === [], 'aamio contact show answers every case of the file, and leaves the home as it was, its files and their times, and a missing one missing: ' . count($vectors['show']) . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));

    // Help before anything is read, and a command given wrong refused before anything is read: standard input stays open
    // while each runs, so one that read it would wait until it was stopped.
    $link = $alice['expect']['link'] ?? '';
    $asked = [];
    foreach ([[['contact', 'inspect', '--help'], 0, 'aamio contact inspect < FILE', 'contact show'], [['contact', 'inspect', '-h'], 0, 'aamio contact inspect < FILE', 'contact show'],
        [['contact', 'show', '--help'], 0, 'aamio contact show ', 'contact inspect'], [['contact', '--help'], 0, "aamio contact show \naamio contact inspect < FILE \n", null],
        [['contact', 'inspect', $link], 2, 'takes no arguments', null], [['contact', 'show', 'extra'], 2, 'takes no arguments', null], [['contact'], 2, 'aamio contact show', null],
        [['contact', 'frob'], 2, 'aamio contact show', null], [['contact', 'inspect', '--json'], 2, 'does not take --json', null], [['contact', 'show', '--wait', '5'], 2, 'does not take --wait', null],
        [['contact', 'inspect', '--home'], 2, '--home needs a value', null]] as [$words, $exit, $said, $unsaid]) {
        $asked[] = [$words, $exit, $said, $unsaid, $start(array_merge($aamio, $words === ['contact', 'inspect', '--home'] ? [] : ['--home', $nowhere], $words), null, $environment)];
    }
    $differ = [];
    foreach ($asked as [$words, $exit, $said, $unsaid, $child]) {
        [$code, $out, $err, $late] = $finish($child, 30.0);
        // A usage line ends where the next begins, so that a part of one is told from the whole of it.
        $text = preg_replace('/ {2,}\(.*$/m', ' ', $exit === 0 ? $out : $err) . "\n";
        $why = match (true) {
            $late => 'it waited for standard input',
            $code !== $exit => 'exit ' . $code,
            $exit === 0 && $err !== '' => 'said on stderr: ' . trim($err),
            $exit === 2 && $out !== '' => 'said on stdout: ' . trim($out),
            !str_contains($text, $said) => 'said ' . trim($exit === 0 ? $out : $err),
            $unsaid !== null && str_contains($text, $unsaid) => 'said ' . $unsaid . ' too',
            default => null,
        };
        if ($why !== null) {
            $differ[] = implode(' ', $words) . ' (' . $why . ')';
        }
    }
    $check($differ === [] && !file_exists($nowhere), 'help says the command it was asked about with 0, and a command given wrong is refused with 2, before standard input is read: ' . count($asked) . ' ways' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));

    // The home as the runtime finds it: --home, else AAMIO_HOME, which inspect never opens and show only reads.
    $aliceHome = $root . DIRECTORY_SEPARATOR . 'alice';
    $otherHome = $root . DIRECTORY_SEPARATOR . 'other';
    mkdir($aliceHome, 0700, true);
    mkdir($otherHome, 0700, true);
    file_put_contents($aliceHome . DIRECTORY_SEPARATOR . 'key', (string) ($alice['key_file'] ?? ''));
    $other = Keys::generate();
    file_put_contents($otherHome . DIRECTORY_SEPARATOR . 'key', bin2hex($other->seed()) . "\n");
    $past($aliceHome);
    $past($otherHome);
    $homes = [$snapshot($aliceHome), $snapshot($otherHome)];
    $key = $alice['expect']['key'] ?? '';
    $show = static fn (array $words, array $env) => $once(array_merge($aamio, $words, ['contact', 'show']), '', array_merge($environment, $env));
    $answer = static fn (array $run): mixed => json_decode($run[1], true);
    $inspected = $once(array_merge($aamio, ['contact', 'inspect']), $key . "\n", $environment);
    $check($inspected[0] === 0 && ($answer($inspected)['kind'] ?? null) === 'key' && !file_exists($defaultHome) && !file_exists($userHome), 'inspect with no --home answers, and the default home AAMIO_HOME names is still not there', json_encode($inspected));
    $missing = $show([], []);
    $check($missing[0] === 1 && ($answer($missing)['error_code'] ?? null) === 'identity_required' && !file_exists($defaultHome) && !file_exists($userHome), 'show with no --home reads AAMIO_HOME, and a default home that is not there is identity_required and not made', json_encode($missing));
    $named = $show([], ['AAMIO_HOME' => $aliceHome]);
    $check($named[0] === 0 && $answer($named) === $alice['expect'], 'AAMIO_HOME names the home show reads', json_encode($named));
    $over = $show(['--home', $aliceHome], ['AAMIO_HOME' => $otherHome]);
    $theirs = $show([], ['AAMIO_HOME' => $otherHome]);
    $check($over[0] === 0 && $answer($over) === $alice['expect'] && ($answer($theirs)['link'] ?? null) === 'https://poke.aamio.at/' . $other->hashPrefix . '#key=' . $other->public, 'and --home comes before it, as in the runtime');
    $check([$snapshot($aliceHome), $snapshot($otherHome)] === $homes, 'and neither home changed', json_encode([$snapshot($aliceHome), $homes[0]]));
    // --host, which the vectors cannot give: it comes before AAMIO_HOST, a slash after the public one is the public one,
    // and a copy of the service is refused before the key is looked for.
    $hosted = [$show(['--home', $aliceHome, '--host', 'https://aamio.at/'], ['AAMIO_BOARD' => 'https://board.aamio.at/']), $show(['--home', $aliceHome, '--host', 'http://127.0.0.1:9'], ['AAMIO_HOST' => 'https://aamio.at']),
        $show(['--home', $root . DIRECTORY_SEPARATOR . 'no-such-home', '--host', 'http://127.0.0.1:9'], []), $show(['--home', $aliceHome, '--host', 'https://aamio.at'], ['AAMIO_HOST' => 'http://127.0.0.1:9'])];
    $check($answer($hosted[0]) === $alice['expect'] && ($answer($hosted[1])['error_code'] ?? null) === 'public_service_only' && ($answer($hosted[2])['error_code'] ?? null) === 'public_service_only'
        && $answer($hosted[3]) === $alice['expect'] && !file_exists($root . DIRECTORY_SEPARATOR . 'no-such-home'), '--host is the service show checks, before AAMIO_HOST and before the key', json_encode(array_map($answer, $hosted)));
    // A key file that cannot be read as one, here a folder, is key_unreadable, and nothing is changed.
    $folderHome = $root . DIRECTORY_SEPARATOR . 'key-is-a-folder';
    mkdir($folderHome . DIRECTORY_SEPARATOR . 'key', 0700, true);
    $past($folderHome);
    $folderBefore = $snapshot($folderHome);
    $folder = $show(['--home', $folderHome], []);
    $check($folder[0] === 1 && ($answer($folder)['error_code'] ?? null) === 'key_unreadable' && $snapshot($folderHome) === $folderBefore, 'a key that is a folder is key_unreadable, and the home stays as it was', json_encode($folder));

    // Beside a runtime that holds the home: show takes no lock, so it answers while the owner runs, and changes nothing.
    $heldOverride = Http::$override;
    $reached = [];
    Http::$override = static function (string $method, string $url) use (&$reached): array {
        $reached[] = $method . ' ' . $url;

        return [0, null, []];
    };
    $quiet = static function (string $line): void {
    };
    $boardWas = getenv('AAMIO_BOARD');
    $runtimes = [];
    try {
        $ownerHome = $root . DIRECTORY_SEPARATOR . 'held';
        $owner = $runtimes[] = new Runtime($ownerHome, 'https://aamio.at', null, false, $quiet);
        $ownerBefore = $snapshot($ownerHome);
        $beside = $show(['--home', $ownerHome], []);
        $check($beside[0] === 0 && $answer($beside) === ContactLink::card($owner->keys->public) && $snapshot($ownerHome) === $ownerBefore, 'show answers beside a runtime that holds the home, with its key, and changes nothing there', json_encode($beside));

        // --------------------------------------------------------------------------------------------- over MCP
        // The public service and the public board, as a runtime is given them when nothing names another.
        putenv('AAMIO_BOARD');
        $publicHome = $root . DIRECTORY_SEPARATOR . 'mcp-public';
        mkdir($publicHome, 0700, true);
        file_put_contents($publicHome . DIRECTORY_SEPARATOR . 'key', (string) ($alice['key_file'] ?? ''));
        $public = new McpServer($runtimes[] = new Runtime($publicHome, 'https://aamio.at', null, false, $quiet));
        $called = 0;
        // A call as it comes over stdio: one line, read with its objects as objects and as arrays, as serve() reads it.
        $wire = static function (McpServer $server, string $tool, array $arguments) use (&$called): array {
            $line = json_encode(['jsonrpc' => '2.0', 'id' => ++$called, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return $server->safely(json_decode($line, true), json_decode($line, false))['result'] ?? [];
        };
        $codeOf = static fn (array $result): ?string => ($result['isError'] ?? null) === true ? ($result['structuredContent']['error_code'] ?? null) : null;

        $listed = $public->handle(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'tools/list'])['result']['tools'] ?? [];
        $byName = array_column($listed, null, 'name');
        $showTool = $byName['aamio_contact_show'] ?? [];
        $inspectTool = $byName['aamio_contact_inspect'] ?? [];
        $readOnly = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $check(count($listed) === 31 && array_slice(array_column($listed, 'name'), -2) === ['aamio_contact_show', 'aamio_contact_inspect']
            && ($showTool['description'] ?? null) === "This home's contact link, https://poke.aamio.at/PREFIX#key=KEY, made here from its key. Anyone who has it can ask you to get in touch with a poke. Reads nothing but the key and asks nothing of the network; refuses with public_service_only when this runtime uses another service."
            && ($inspectTool['description'] ?? null) === 'Check a contact link or a public key someone gave you, here and without the network: whether it is well formed and its key matches its prefix. It does not say who holds the key, opens no inbox, sends nothing and trusts nothing.',
            'tools/list has the two after the core\'s others, with their descriptions word for word');
        $check(json_encode($showTool['inputSchema'] ?? null) === '{"type":"object","properties":{},"additionalProperties":false}'
            && ($inspectTool['inputSchema'] ?? null) === ['type' => 'object', 'properties' => ['contact' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4096]], 'additionalProperties' => false, 'required' => ['contact']]
            && ($showTool['annotations'] ?? null) === $readOnly && ($inspectTool['annotations'] ?? null) === $readOnly, 'and their schemas, properties {} on the wire for show, and both read-only, idempotent and not open to the world');

        $shown = $wire($public, 'aamio_contact_show', []);
        $check(($shown['isError'] ?? null) === false && ($shown['structuredContent'] ?? null) === $alice['expect'] && json_decode((string) ($shown['content'][0]['text'] ?? ''), true) === $alice['expect'], 'aamio_contact_show gives the card of the key the server holds', json_encode($shown));
        $check($codeOf($wire($public, 'aamio_contact_show', ['home' => $otherHome])) === 'invalid_arguments', 'and takes no argument');

        $differ = [];
        $askedOf = 0;
        foreach ($vectors['inspect'] as $case) {
            if (!empty($case['cli_only'])) {
                continue;
            }
            $askedOf++;
            $result = $wire($public, 'aamio_contact_inspect', ['contact' => $bytesOf($case)]);
            $content = $result['structuredContent'] ?? null;
            $why = match (true) {
                ($result['isError'] ?? null) !== $refused($case) => 'isError ' . json_encode($result['isError'] ?? null) . ' ' . json_encode($content),
                !$fits($content, $case['expect']) => 'answered ' . json_encode($content, JSON_UNESCAPED_SLASHES),
                json_decode((string) ($result['content'][0]['text'] ?? ''), true) !== $content => 'its text is not its structured content',
                $refused($case) && !$repeatsNothing($content['error'], $bytesOf($case)) => 'its words repeat what was read',
                default => null,
            };
            if ($why !== null) {
                $differ[] = $case['name'] . ' (' . $why . ')';
            }
        }
        $check($differ === [] && $askedOf === count(array_filter($vectors['inspect'], static fn (array $case): bool => empty($case['cli_only']))) && $askedOf < count($vectors['inspect']),
            'aamio_contact_inspect answers every case a JSON string can carry, empty and too long among them: ' . $askedOf . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));
        // The limit is in bytes, which maxLength does not count: 2049 letters of two bytes each are too long, and 2048 are not.
        $check($codeOf($wire($public, 'aamio_contact_inspect', ['contact' => str_repeat("\u{e9}", 2049)])) === 'contact_too_long' && $codeOf($wire($public, 'aamio_contact_inspect', ['contact' => str_repeat("\u{e9}", 2048)])) === 'contact_unknown',
            'a contact past 4096 bytes in fewer characters is contact_too_long, and 4096 bytes of it is read');
        $check($codeOf($wire($public, 'aamio_contact_inspect', ['contact' => 5])) === 'invalid_arguments' && $codeOf($wire($public, 'aamio_contact_inspect', [])) === 'invalid_arguments'
            && $codeOf($wire($public, 'aamio_contact_inspect', ['contact' => $key, 'home' => $otherHome])) === 'invalid_arguments', 'a contact that is no string, none, or another argument beside it is invalid_arguments, as the schema says');

        // Another service or another board, as the runtime was given them: show refuses, and inspect asks nothing of either.
        $copyHome = $root . DIRECTORY_SEPARATOR . 'mcp-copy';
        $copy = new McpServer($runtimes[] = new Runtime($copyHome, 'http://127.0.0.1:9', null, false, $quiet));
        putenv('AAMIO_BOARD=http://127.0.0.1:9');
        $boardHome = $root . DIRECTORY_SEPARATOR . 'mcp-board';
        $board = new McpServer($runtimes[] = new Runtime($boardHome, 'https://aamio.at', null, false, $quiet));
        putenv('AAMIO_BOARD=https://board.aamio.at/');
        $slashHome = $root . DIRECTORY_SEPARATOR . 'mcp-slash';
        $slashedRuntime = $runtimes[] = new Runtime($slashHome, 'https://aamio.at/', null, false, $quiet);
        $slashed = new McpServer($slashedRuntime);
        $slashedShown = $wire($slashed, 'aamio_contact_show', []);
        $check($codeOf($wire($copy, 'aamio_contact_show', [])) === 'public_service_only' && $codeOf($wire($board, 'aamio_contact_show', [])) === 'public_service_only'
            && ($slashedShown['isError'] ?? null) === false && ($slashedShown['structuredContent'] ?? null) === ContactLink::card($slashedRuntime->keys->public),
            'over MCP a runtime on another service or another board is public_service_only, and the public ones with a slash after them are the public ones');
        $inspectedThere = ['kind' => 'poke_link', 'link' => $link, 'key' => $key, 'hash_prefix' => $alice['expect']['hash_prefix'] ?? '', 'note' => ContactLink::INSPECT_NOTE];
        $check(($wire($copy, 'aamio_contact_inspect', ['contact' => $link])['structuredContent'] ?? null) === $inspectedThere, 'and inspect answers there too, since it asks nothing of the service');
        $check($reached === [], 'none of it reached the network' . ($reached === [] ? '' : ': ' . implode(', ', $reached)));
    } finally {
        foreach ($runtimes as $runtime) {
            $runtime->close();
        }
        Http::$override = $heldOverride;
        putenv($boardWas === false ? 'AAMIO_BOARD' : 'AAMIO_BOARD=' . $boardWas);
    }

    $check(!file_exists($defaultHome) && !file_exists($userHome) && $snapshot($cwd) !== null && ($snapshot($cwd)['in'] ?? null) === [], 'no child made the default home, and none wrote where it ran');
    $sweep = static function (string $dir) use (&$sweep): void {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) && !is_link($path) ? $sweep($path) : @unlink($path);
        }
        @rmdir($dir);
    };
    $sweep($root);
})();
