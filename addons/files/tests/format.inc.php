<?php

declare(strict_types=1);

/*
 * aamio-files for PHP on its own, with no core run and no Python: every format-1 vector the Python edition wrote, and
 * the rules an owner writes, the log, saving without replacing anything, the manifest and the command line. What the
 * Python edition answers alike for whole requests is in parity-python.php, and whole transfers in roundtrip.php.
 *
 * tests/format1.json is a copy of aamio-python's addons/files/vectors/format1.json, which the Node and PHP editions and
 * the browser core meet; the Python edition writes it.
 *
 * Included by the core's tests/run.php, with $check in scope.
 */

require_once dirname(__DIR__) . '/autoload.php';

use Aamio\Codec;
use Aamio\Files\AcceptRules;
use Aamio\Files\Addon;
use Aamio\Files\Files;
use Aamio\Files\Invalid;
use Aamio\Files\JsonError;
use Aamio\Files\Process;
use Aamio\Files\PyJson;
use Aamio\Files\Refused;
use Aamio\Files\Transfer;
use Aamio\Files\TransferError;
use Aamio\Files\TransferLog;
use Aamio\Files\Usage;

echo "files: the format-1 vectors\n";

(static function () use ($check): void {
    $vectors = json_decode((string) file_get_contents(__DIR__ . '/format1.json'), true, 512, JSON_THROW_ON_ERROR);
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-vectors-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($folder, 0700, true);
    $content = static function (array $spec): string {
        return isset($spec['base64']) ? (string) base64_decode($spec['base64'], true) : str_repeat(chr($spec['repeat']), $spec['count']);
    };
    $outcome = static function (callable $call): array {
        try {
            return ['ok' => true, 'value' => $call()];
        } catch (Invalid $error) {
            return ['ok' => false, 'reason' => $error->reason, 'fix' => $error->getMessage()];
        }
    };
    $differ = static function (string $part, array $wrong) use ($check): void {
        $check($wrong === [], $part . ($wrong === [] ? '' : ': ' . implode('; ', array_slice($wrong, 0, 6))));
    };

    $check($vectors['format'] === 1 && $vectors['limit'] === Files::LIMIT && preg_match('/\Aaamio-files \d+\.\d+\.\d+ \(Python\)\z/', (string) $vectors['edition']) === 1,
        "the vectors are format 1, with the limit of 16384 bytes, from the Python edition");

    $wrong = [];
    foreach ($vectors['names'] as $case) {
        $got = $outcome(static fn () => Files::nameOnDisk($case['name']));
        if ($got['ok'] !== $case['ok'] || (!$got['ok'] && [$got['reason'], $got['fix']] !== [$case['reason'], $case['fix']])) {
            $wrong[] = json_encode($case['name'], JSON_UNESCAPED_UNICODE);
        }
    }
    $differ('every name is taken or refused as the Python edition takes or refuses it (' . count($vectors['names']) . ')', $wrong);

    $wrong = [];
    foreach ($vectors['offers'] as $case) {
        $got = $outcome(static fn () => Files::inspect(PyJson::parse($case['frame_json'])));
        if ($got['ok'] !== $case['ok'] || (!$got['ok'] && [$got['reason'], $got['fix']] !== [$case['reason'], $case['fix']])) {
            $wrong[] = $case['label'];
        }
    }
    $differ('every offer is inspected as the Python edition inspects it, read the way Python reads JSON (' . count($vectors['offers']) . ')', $wrong);

    $wrong = [];
    foreach ($vectors['offers_from_bytes'] as $index => $case) {
        $got = $outcome(static function () use ($case, $folder, $index, $content): array {
            Files::nameOnDisk($case['name']);
            $dir = $folder . DIRECTORY_SEPARATOR . 'offer-' . $index;
            mkdir($dir);
            $path = $dir . DIRECTORY_SEPARATOR . $case['name'];
            file_put_contents($path, $content($case['content']));

            return Files::offer($path);
        });
        $made = $got['ok'] ? $got['value'] : null;
        if ($made !== null) {
            // The one random part, replaced where it stands.
            $made['id'] = $case['id'];
        }
        if (isset($case['frame']) ? $made !== $case['frame'] : ($got['ok'] || $got['reason'] !== $case['reason'])) {
            $wrong[] = $case['name'];
        }
    }
    $differ('a file of each content and name gives the offer the Python edition makes, its id aside, or its reason (' . count($vectors['offers_from_bytes']) . ')', $wrong);

    $wrong = [];
    foreach ($vectors['controls'] as $case) {
        $made = Transfer::response($case['kind'], ['id' => $case['frame']['id'], 'sha256' => $case['frame']['sha256']]);
        if ($made !== $case['frame'] || 'aamio-files ' . $case['kind'] !== $case['text']) {
            $wrong[] = $case['kind'];
        }
    }
    $differ('accept, decline, cancel, failed and saved are the frames and message texts of the Python edition', $wrong);

    $wrong = [];
    foreach ($vectors['frames'] as $case) {
        // As the core reads a message: the entry's fields as arrays, and its data as written, objects kept as objects.
        $entry = json_decode($case['entry_json'], true, 512, JSON_THROW_ON_ERROR);
        $written = json_decode($case['entry_json'], false, 512, JSON_THROW_ON_ERROR);
        if (is_array($entry['body'] ?? null) && array_key_exists('data', $entry['body'])) {
            $entry['body']['data'] = Codec::jsonValue($written->body->data);
        }
        $found = Transfer::frameOf($entry, $case['key'], $case['kinds'], $case['agreement']);
        if ($found !== $case['frame']) {
            $wrong[] = $case['label'];
        }
    }
    $differ('the frame a message carries is found, or passed over, as the Python edition finds it (' . count($vectors['frames']) . ')', $wrong);

    $wrong = [];
    foreach ($vectors['packets'] as $index => $case) {
        $dir = $folder . DIRECTORY_SEPARATOR . 'packet-' . $index;
        mkdir($dir);
        $got = $outcome(static fn () => Files::store($case['agreement'], PyJson::parse($case['packet_json']), $dir));
        if ($got['ok'] !== $case['ok']) {
            $wrong[] = $case['label'];
        } elseif ($got['ok']) {
            $saved = (string) @file_get_contents($dir . DIRECTORY_SEPARATOR . $case['agreement']['name']);
            if ($saved !== $content($case['content']) || $got['value']['receipt'] !== $case['receipt']) {
                $wrong[] = $case['label'];
            }
        } elseif ([$got['reason'], $got['fix']] !== [$case['reason'], $case['fix']]) {
            $wrong[] = $case['label'];
        }
    }
    $differ('every data packet is stored or refused as the Python edition stores or refuses it (' . count($vectors['packets']) . ')', $wrong);

    $wrong = [];
    foreach ($vectors['rules']['texts'] as $case) {
        try {
            $rule = AcceptRules::parseRule($case['text']);
        } catch (\InvalidArgumentException $error) {
            if (($case['error'] ?? null) !== $error->getMessage()) {
                $wrong[] = $case['text'];
            }
            continue;
        }
        $decisions = array_map(static fn (array $offer): array => AcceptRules::decide([$rule], $offer), $vectors['rules']['offers']);
        if (($case['rule'] ?? null) !== $rule || ($case['decisions'] ?? null) !== $decisions) {
            $wrong[] = $case['text'];
        }
    }
    $differ('every accept rule is read, and decides the nine offers, as the Python edition reads and decides it (' . count($vectors['rules']['texts']) . ')', $wrong);

    foreach (array_reverse((array) glob($folder . '/*/{,.}*', GLOB_BRACE)) as $file) {
        if (is_file((string) $file)) {
            @unlink((string) $file);
        }
    }
    foreach ((array) glob($folder . '/*', GLOB_ONLYDIR) as $dir) {
        @rmdir((string) $dir);
    }
    @rmdir($folder);
})();

echo "files: the rules, the log, saving and the command line\n";

(static function () use ($check): void {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/aamio-addon.json'), true);
    $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);
    $check(($manifest['version'] ?? null) === '0.6.0' && Process::version() === '0.6.0'
        && ($manifest['process'] ?? null) === ['python' => 'aamio_files.process', 'php' => 'process.php']
        && array_keys($manifest['commands'] ?? []) === ['offer', 'inspect', 'pack', 'save']
        && array_column($manifest['tools'] ?? [], 'name') === ['aamio_addon_files_inspect'],
        "the manifest is aamio-files 0.6.0's, with the PHP process beside Python's");
    $check(($composer['name'] ?? null) === 'aisenseapi/aamio-files' && ($composer['type'] ?? null) === 'aamio-addon'
        && ($composer['extra']['aamio-addon'] ?? null) === ['name' => 'files', 'contract' => 2] && ($composer['require']['aisenseapi/aamio'] ?? null) === '>=0.4.13 <0.5'
        && ($composer['bin'] ?? null) === ['bin/aamio-files'] && ($composer['license'] ?? null) === 'MIT-0',
        'composer.json says the add-on, the core it needs, the program and the licence');
    $check(Process::handle(['aamio_addon' => 2, 'kind' => 'probe'])['result'] === ['ok' => true, 'aamio_addon' => 2, 'name' => 'files', 'version' => '0.6.0'],
        'the probe answers with the name and the version');

    $refused = static function (string $text, string $said): bool {
        try {
            AcceptRules::parseRule($text);
        } catch (\InvalidArgumentException $error) {
            return str_contains($error->getMessage(), $said);
        }

        return false;
    };
    $check(AcceptRules::parseRule('name=rapport-*.txt,max-bytes=4096') === ['name' => 'rapport-*.txt', 'max-bytes' => 4096]
        && AcceptRules::parseRule('sha256=' . str_repeat('AB', 32)) === ['sha256' => str_repeat('ab', 32)]
        && $refused('max-bytes=10', 'needs name or sha256') && $refused('name=*', 'at least one ordinary character') && $refused('name=a/b', 'no slashes')
        && $refused('name=[a].txt', 'no slashes') && $refused('name=a,name=b', 'is not a rule. Write name=...') && $refused('navn=a', 'is not a rule. Write name=...')
        && $refused('name=', 'is not a rule. Write name=...') && $refused('name=a,max-bytes=16385', 'from 0 to 16384') && $refused('name=a,max-bytes=1e3', 'from 0 to 16384')
        && $refused('sha256=abc', '64 hexadecimal characters'),
        "a rule names the file or its SHA-256, may bound its size, and is refused with what to write when it is not one");
    $offer = ['name' => 'Rapport-3.txt', 'size' => 100, 'sha256' => str_repeat('cd', 32)];
    $check(AcceptRules::decide([AcceptRules::parseRule('name=Rapport-?.txt')], $offer) === [true, 'rule 1 fits']
        && AcceptRules::decide([AcceptRules::parseRule('name=rapport-?.txt')], $offer) === [false, 'no rule fits (rule 1: the name Rapport-3.txt does not fit rapport-?.txt)']
        && AcceptRules::decide([AcceptRules::parseRule('name=*.txt,max-bytes=10'), AcceptRules::parseRule('sha256=' . str_repeat('cd', 32))], $offer) === [true, 'rule 2 fits']
        && AcceptRules::decide([AcceptRules::parseRule('name=*.txt,max-bytes=10')], $offer)[1] === 'no rule fits (rule 1: 100 bytes is more than 10)'
        && AcceptRules::matches('a.b.txt', '*.txt') && !AcceptRules::matches('atxt', 'a.txt') && AcceptRules::matches('a-b', 'a?b'),
        'an offer fits a rule when every condition holds, case and all, and any rule may take it');

    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-unit-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0700, true);
    $data = 'innhold';
    $agreement = ['v' => 1, 'kind' => 'offer', 'id' => str_repeat('ab', 16), 'name' => 'fil.txt', 'size' => strlen($data), 'sha256' => Files::digest($data)];
    file_put_contents($dir . DIRECTORY_SEPARATOR . 'x', $data);
    $packet = Files::pack($dir . DIRECTORY_SEPARATOR . 'x', $agreement);
    $stored = Files::store($agreement, $packet, $dir);
    $again = Files::store($agreement, $packet, $dir);
    $reasonOf = static function (callable $call): ?string {
        try {
            $call();
        } catch (Invalid $error) {
            return $error->reason;
        }

        return null;
    };
    file_put_contents($dir . DIRECTORY_SEPARATOR . 'annen.txt', 'noe annet');
    $other = ['name' => 'annen.txt'] + $agreement;
    $check($stored['receipt'] === ['v' => 1, 'kind' => 'saved', 'id' => $agreement['id'], 'sha256' => $agreement['sha256']]
        && file_get_contents($dir . DIRECTORY_SEPARATOR . 'fil.txt') === $data && $again['receipt'] === $stored['receipt']
        && $reasonOf(static fn () => Files::store($agreement, ['id' => str_repeat('cd', 16)] + $packet, $dir)) === 'wrong_transfer'
        && $reasonOf(static fn () => Files::store($other, Files::control('data', $other) + ['base64' => base64_encode($data)], $dir)) === 'name_in_use'
        && file_get_contents($dir . DIRECTORY_SEPARATOR . 'annen.txt') === 'noe annet'
        && preg_grep('/^\.aamio-/', (array) scandir($dir)) === [],
        'a file is saved under its offered name, never over another file, an identical one already there is taken as saved, and no staging file is left');
    foreach ((array) scandir($dir) as $name) {
        if (is_file($dir . DIRECTORY_SEPARATOR . $name)) {
            unlink($dir . DIRECTORY_SEPARATOR . $name);
        }
    }

    $threw = static function (string $text): bool {
        try {
            PyJson::parse($text);
        } catch (JsonError) {
            return true;
        }

        return false;
    };
    $check(is_float(PyJson::parse('1.0')) && is_nan(PyJson::parse('NaN')) && PyJson::parse('2') === 2 && PyJson::parse('{"v": 2, "v": 1}') === ['v' => 1]
        && $threw('[1,]') && $threw("\"a\x01\"") && $threw(str_repeat('[', 2000) . str_repeat(']', 2000)) && PyJson::parse('"\ud800"') === "\xed\xa0\x80"
        && PyJson::ascii(['a' => 'ø', 'b' => [1, null, true], 'c' => '/😀']) === '{"a": "\u00f8", "b": [1, null, true], "c": "/\ud83d\ude00"}'
        && PyJson::compact(['v' => 1, 'kind' => 'offer']) === '{"v":1,"kind":"offer"}'
        && PyJson::decode("\xff\xfe" . "{\x00}\x00") === '{}' && PyJson::decode("\xef\xbb\xbf[]") === '[]',
        'JSON is read as Python reads it and written as it writes it, bytes decoded by their byte order mark');

    $path = $dir . DIRECTORY_SEPARATOR . 'logg.jsonl';
    $log = new TransferLog($path, 'send', 'pc', 'KEY-abcdefghijklmnop');
    $log->event('start', null, ['channel' => 'inbox']);
    $log->event('offer_sent', ['v' => 1, 'kind' => 'offer', 'id' => str_repeat('f', 32), 'name' => 'a.txt', 'size' => 3, 'sha256' => str_repeat('e', 64), 'base64' => 'QUJD']);
    $log->event('end', null, ['ok' => true, 'nothing' => null]);
    $rows = array_map(static fn (string $line): array => json_decode($line, true), explode("\n", trim((string) file_get_contents($path))));
    $threwLog = false;
    try {
        (new TransferLog($dir . DIRECTORY_SEPARATOR . 'borte' . DIRECTORY_SEPARATOR . 'logg.jsonl'))->event('start');
    } catch (\RuntimeException) {
        $threwLog = true;
    }
    $check(array_column($rows, 'event') === ['start', 'offer_sent', 'end'] && array_keys($rows[1]) === ['ts', 'event', 'mode', 'partner', 'key8', 'id', 'name', 'size', 'sha256']
        && $rows[0]['key8'] === 'KEY-abcd' && $rows[2]['name'] === 'a.txt' && !array_key_exists('base64', $rows[1]) && !array_key_exists('nothing', $rows[2])
        && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $rows[0]['ts']) === 1 && $threwLog && (new TransferLog(null))->event('start') === null,
        'a log line says the event and the transfer, never what the file holds, and the first line has to be written');
    @unlink($path);
    @rmdir($dir);

    $accepts = (new \ReflectionMethod(Transfer::class, 'accepts'))->getClosure();
    // Windows PowerShell 5.1 puts a byte order mark before what it pipes, and one more with $OutputEncoding set to UTF-8.
    foreach (['y', 'Y', 'yes', 'YeS', " \tYES\r\n", 'ja', 'JA', " jA\t", "\u{FEFF}y\r\n", "\u{FEFF}\u{FEFF}JA\r\n"] as $answer) {
        $check($accepts($answer), 'terminal accepts the complete answer ' . json_encode($answer));
    }
    foreach (['', " \t\r\n", 'n', 'No', 'nei', 'j', 'ye', 'yesterday', 'yes please', 'ja!', 'yeſ', "y\0", "\0ja", "y\nes", "\u{FEFF}\r\n",
        "\u{FEFF}n\r\n", "y\u{FEFF}", " \u{FEFF}y", "\xEF\xBBy", null, true, 1] as $answer) {
        $check(!$accepts($answer), 'terminal declines ' . json_encode($answer));
    }
    foreach ([Transfer::HELP, Transfer::HELP_SEND, Transfer::HELP_RECEIVE] as $help) {
        $check(str_contains($help, '[y/N]') && str_contains($help, 'y, yes or ja'), 'terminal help lists the explicit answers');
    }

    // Stands in for the core: the answer it is handed comes back, with the exit code a refusal has.
    $bin = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-stand-in-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($bin, "<?php echo end(\$argv); exit(2);\n");
    $refusal = static function (string $command, array $answer) use ($bin): \Throwable {
        try {
            (new Addon(sys_get_temp_dir(), $bin))->call($command, (string) json_encode((object) $answer));
        } catch (TransferError $error) {
            return $error;
        }

        return new \LogicException('not refused');
    };
    $check($refusal('offer', ['reason' => 'file_limit', 'fix' => 'A fix.', 'error' => 'An error.'])->getMessage() === 'A fix.'
        && $refusal('offer', ['reason' => 'something_new', 'fix' => 'A fix the program does not know.'])->getMessage() === 'A fix the program does not know.'
        && $refusal('offer', ['error' => 'An error.'])->getMessage() === 'An error.'
        && $refusal('offer', [])->getMessage() === 'The add-on refused the call.',
        'a refusal of the add-on is said in its own words');
    $before = static fn (string $command, string $reason): bool => $refusal($command, ['reason' => $reason, 'fix' => 'A fix.']) instanceof Refused;
    $check($before('offer', 'file_limit') && $before('offer', 'invalid_name') && !$before('pack', 'file_limit') && !$before('offer', 'content_changed'),
        'and stops the send before any offer only for the file chosen');
    @unlink($bin);

    $args = Transfer::parse(['--home', 'h', '--timeout', '30', 'receive', 'card', 'ut', '--accept-if', 'name=a.txt', '--open-channel', '--ttl', '60']);
    $usage = static function (array $argv, string $said): bool {
        try {
            Transfer::parse($argv);
        } catch (Usage $error) {
            return str_contains($error->getMessage(), $said);
        }

        return false;
    };
    $check([$args['home'], $args['timeout'], $args['mode'], $args['partner'], $args['directory'], $args['acceptIf'], $args['openChannel'], $args['ttl']]
        === ['h', 30, 'receive', 'card', 'ut', ['name=a.txt'], true, 60]
        && Transfer::parse(['send', 'pc', 'f.txt', '--reply-to', 'abcdefghijklmnopqrst'])['replyTo'] === 'abcdefghijklmnopqrst'
        && Transfer::parse(['send', 'pc', 'f.txt'])['maxSeconds'] === 600
        && $usage([], 'the following arguments are required: mode') && $usage(['fetch'], "invalid choice: 'fetch'")
        && $usage(['send', 'pc'], 'the following arguments are required: file') && $usage(['--timeout', 'x', 'send', 'pc', 'f'], "invalid int value: 'x'")
        && $usage(['send', 'pc', 'f', '--open-channel'], 'unrecognized arguments: --open-channel'),
        "the command line is read as aamio-python's argparse reads it, and refused in its words");

    $key = str_repeat('K', 43);
    $entry = static fn (array $frame, array $more = []): array => array_merge(['verified' => true, 'encrypted' => true, 'signed' => true, 'from_key' => $key, 'body' => ['data' => ['files' => $frame]]], $more);
    $accept = ['v' => 1, 'kind' => 'accept', 'id' => str_repeat('a', 32), 'sha256' => str_repeat('b', 64)];
    $check(!Transfer::parse(['send', 'pc', 'f'])['ready']
        && Transfer::parse(['send', '--ready', 'pc', 'f'])['ready']
        && Transfer::parse(['receive', 'pc', '.', '--ready'])['ready']
        && Transfer::parse(['--ready', 'receive', 'pc', '.'])['ready']
        && $usage(['send', '--ready=yes', 'pc', 'f'], 'unrecognized arguments'),
        'ready is optional and does not take a value');
    foreach ([1, 3] as $v) {
        $request = ['v' => $v, 'kind' => 'ready_request'] + $accept;
        $ready = ['kind' => 'ready'] + $request;
        $check(Transfer::frameOf($entry($request), $key, ['ready_request']) === $request
            && Transfer::frameOf($entry($ready), $key, ['ready'], $request) === $ready
            && Transfer::frameOf($entry($ready), $key, ['ready']) === null
            && Transfer::frameOf($entry($request), $key, ['ready_request'], $request) === null
            && Transfer::frameOf($entry($ready), $key, ['ready'], ['v' => 4 - $v] + $request) === null
            && Transfer::frameOf($entry($ready), $key, ['ready'], ['id' => str_repeat('b', 32)] + $request) === null
            && Transfer::frameOf($entry($ready), $key, ['ready'], ['sha256' => str_repeat('a', 64)] + $request) === null,
            "ready v$v must match the pending request");
        $bad = 0;
        foreach ([['verified' => false], ['signed' => false], ['encrypted' => false], ['replay' => true], ['replay_unknown' => true], ['from_key' => 'other']] as $change) {
            $bad += (int) (Transfer::frameOf($entry($request, $change), $key, ['ready_request']) !== null);
            $bad += (int) (Transfer::frameOf($entry($ready, $change), $key, ['ready'], $request) !== null);
        }
        foreach ([['v' => 2], ['v' => '1'], ['id' => []], ['id' => 20], ['id' => str_repeat('A', 32)], ['sha256' => null],
            ['sha256' => str_repeat('0', 64) . "\n"], ['sha256' => str_repeat('a', 63)], ['name' => 'f']] as $change) {
            $bad += (int) (Transfer::frameOf($entry($change + $request), $key, ['ready_request']) !== null);
        }
        $check($bad === 0, "ready v$v rejects bad identity, missing protection, replay and malformed fields");
    }
    $empty = ['from' => str_repeat('0', 8), 'text' => 'aamio-files data', 'data' => ['files' => ['v' => 1, 'kind' => 'data', 'id' => str_repeat('0', 32), 'sha256' => str_repeat('0', 64), 'base64' => '']], 'seen' => str_repeat('0', 64)];
    $check(Transfer::spoken(0.4) === 'less than one second' && Transfer::spoken(41.9) === 'at least 41 s'
        && Transfer::carriedSize(0) === strlen((string) json_encode($empty)) && Transfer::carriedSize(16384) - Transfer::carriedSize(0) === 4 * intdiv(16384 + 2, 3)
        && Transfer::frameOf($entry($accept), $key, ['accept'], ['id' => $accept['id'], 'sha256' => $accept['sha256']]) === $accept
        && Transfer::frameOf($entry($accept, ['encrypted' => false]), $key, ['accept']) === null
        && Transfer::frameOf($entry($accept, ['replay' => true]), $key, ['accept']) === null
        && Transfer::frameOf($entry($accept), 'other', ['accept']) === null
        && Transfer::frameOf($entry(['more' => 1] + $accept), $key, ['accept']) === null
        && Transfer::frameOf($entry($accept), $key, ['accept'], ['id' => str_repeat('c', 32), 'sha256' => $accept['sha256']]) === null,
        'what the terminal says of time on a medium, a carried size, and which frames a transfer takes');
})();

require __DIR__ . '/storage.inc.php';
