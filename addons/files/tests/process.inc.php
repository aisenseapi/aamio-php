<?php

declare(strict_types=1);

/*
 * aamio-files for PHP through the core: the core reads the manifest and lists the add-on without running it, its
 * commands run as a process of their own for each call, the tool is served over MCP, and the program aamio-files says
 * how it is used and refuses a home it cannot use. Offline; nothing leaves the machine. Whole transfers are in
 * roundtrip.php.
 *
 * Included by the core's tests/runtime.php, with $root, $check, $childPhp and $cliRun in scope.
 */

require_once dirname(__DIR__) . '/autoload.php';

use Aamio\AddonProcess;
use Aamio\Addons;
use Aamio\Http;
use Aamio\Keys;
use Aamio\McpServer;
use Aamio\Runtime;
use Aamio\Files\ChannelGone;
use Aamio\Files\Files;
use Aamio\Files\Link;
use Aamio\Files\TransferError;

echo "files: through the core\n";

(static function () use ($root, $check, $childPhp, $cliRun): void {
    $quiet = static function (string $line): void {
    };
    putenv('AAMIO_ADDONS=' . dirname(__DIR__));
    Addons::reset();
    AddonProcess::resetLimits();
    $core = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio';
    $cli = static fn (array $words, string $home): array => $cliRun(array_merge($childPhp, [$core, '--home', $home, '--host', 'https://fake.test', '--no-archive'], $words));
    $program = static fn (array $words): array => $cliRun(array_merge($childPhp, [dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio-files'], $words));
    $home = $root . DIRECTORY_SEPARATOR . 'files-home';
    $folder = $root . DIRECTORY_SEPARATOR . 'files-folder';
    mkdir($folder, 0700, true);
    $made = new Runtime($home, 'https://fake.test', null, false, $quiet);
    $made->close();

    [$code, $out] = $cli(['addon', 'list'], $home);
    $row = [];
    foreach (json_decode($out, true)['addons'] ?? [] as $one) {
        if (($one['name'] ?? null) === 'files') {
            $row = $one;
        }
    }
    $commands = $row['commands'] ?? [];
    sort($commands);
    $check($code === 0 && ($row['contract'] ?? null) === 2 && ($row['version'] ?? null) === '0.5.1' && ($row['named_in'] ?? null) === 'AAMIO_ADDONS'
        && $commands === ['inspect', 'offer', 'pack', 'save'] && ($row['mcp_tools'] ?? null) === ['aamio_addon_files_inspect'],
        'the core reads the manifest and lists files without running it', substr($out, 0, 200));

    $data = str_repeat("hei\n", 100);
    $file = $folder . DIRECTORY_SEPARATOR . 'rapport.txt';
    file_put_contents($file, $data);
    [$code, $out] = $cli(['addon', 'files', 'offer', $file], $home);
    $offer = json_decode($out, true) ?? [];
    $check($code === 0 && ($offer['name'] ?? null) === 'rapport.txt' && ($offer['size'] ?? null) === 400 && ($offer['sha256'] ?? null) === hash('sha256', $data)
        && preg_match('/\A[0-9a-f]{32}\z/', (string) ($offer['id'] ?? '')) === 1, 'offer runs as a process of its own and describes the file');
    [$code, $out] = $cli(['addon', 'files', 'inspect', json_encode($offer)], $home);
    $check($code === 0 && (json_decode($out, true) ?? []) === $offer, 'inspect gives the offer back as it is');
    file_put_contents($folder . DIRECTORY_SEPARATOR . 'over.bin', str_repeat("\x07", Files::LIMIT + 1));
    [$code, $out] = $cli(['addon', 'files', 'offer', $folder . DIRECTORY_SEPARATOR . 'over.bin'], $home);
    $check($code === 2 && (json_decode($out, true)['reason'] ?? null) === 'file_limit', 'a file one byte over the limit is refused with file_limit and code 2');
    [$code, $out] = $cli(['addon', 'files', 'pack', $file, json_encode($offer)], $home);
    $packet = json_decode($out, true) ?? [];
    $check($code === 0 && ($packet['kind'] ?? null) === 'data' && base64_decode((string) ($packet['base64'] ?? ''), true) === $data, 'pack gives the data packet of the accepted file');
    $packetFile = $folder . DIRECTORY_SEPARATOR . 'packet.json';
    file_put_contents($packetFile, json_encode($packet));
    $into = $folder . DIRECTORY_SEPARATOR . 'into';
    mkdir($into);
    [$code, $out] = $cli(['addon', 'files', 'save', json_encode($offer), $packetFile, $into], $home);
    $saved = json_decode($out, true) ?? [];
    $check($code === 0 && ($saved['receipt']['kind'] ?? null) === 'saved' && file_get_contents($into . DIRECTORY_SEPARATOR . 'rapport.txt') === $data,
        'save checks the packet and saves the file, with the receipt', substr($out, 0, 200));
    file_put_contents($into . DIRECTORY_SEPARATOR . 'annen.txt', 'noe annet');
    [$code, $out] = $cli(['addon', 'files', 'save', json_encode(['name' => 'annen.txt'] + $offer), $packetFile, $into], $home);
    $check($code === 2 && (json_decode($out, true)['reason'] ?? null) === 'name_in_use' && file_get_contents($into . DIRECTORY_SEPARATOR . 'annen.txt') === 'noe annet',
        'and never over another file');

    $runtime = new Runtime($home, 'https://fake.test', null, false, $quiet);
    $server = new McpServer($runtime);
    $reply = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'aamio_addon_files_inspect', 'arguments' => ['offer' => json_encode($offer)]]]);
    $check(($reply['result']['isError'] ?? null) === false && ($reply['result']['structuredContent'] ?? null) === $offer, 'the tool aamio_addon_files_inspect is served over MCP');
    $reply = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'aamio_addon_files_inspect', 'arguments' => ['offer' => json_encode(['v' => 2] + $offer)]]]);
    $check(($reply['result']['isError'] ?? null) === true && ($reply['result']['structuredContent']['reason'] ?? null) === 'invalid_offer', 'and refuses an offer of another version');
    $runtime->close();

    [$code, $out] = $program(['--help']);
    $check($code === 0 && str_starts_with($out, 'usage: aamio-files [-h] [--home HOME]') && str_contains($out, 'Send one file to a confirmed AAMIO partner'), 'the program says how it is used');
    [$code, , $err] = $program(['send', 'pc']);
    $check($code === 2 && str_contains($err, 'aamio-files send: error: the following arguments are required: file'), 'and refuses a command line it cannot use, with code 2');
    [$code, , $err] = $program(['--home', $root . DIRECTORY_SEPARATOR . 'nowhere', 'send', 'pc', $file]);
    $check($code === 2 && str_contains($err, 'Choose an existing AAMIO home'), 'and a home that does not exist');
    putenv('AAMIO_ADDONS');
    Addons::reset();
    [$code, , $err] = $program(['--home', $home, 'send', 'pc', $file]);
    $check($code === 2 && str_contains($err, 'Enable the add-on in this home first, with aamio addon enable files.'), 'and a home where files is not enabled', trim($err));
    AddonProcess::resetLimits();

    // A wait goes on through what says nothing about the channel. The answers are given by a stand-in for the network, in
    // turn and the last of them from then on, and only for the reads of this link's channel.
    $service = Http::$override;
    $runtime = new Runtime($home, 'https://fake.test', null, false, $quiet);
    $partner = Keys::generate()->public;
    $runtime->partnerAdd('kari', $partner);
    $channel = $runtime->ensureInbox();
    $page = ['exists' => true, 'messages' => [], 'instance' => $channel->instance, 'created_at' => $channel->createdAt];
    $reads = 0;
    $answer = static function (array $answers) use (&$reads, $service, $channel): void {
        $reads = 0;
        Http::$override = static function (string $method, string $url, ...$more) use (&$answers, &$reads, $service, $channel): array {
            if ($method !== 'GET' || !str_contains($url, '/' . $channel->w)) {
                return $service($method, $url, ...$more);
            }
            $reads++;

            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        };
    };
    $nothing = [0, ['error' => 'no answer: Empty reply from server'], []];
    $ends = static function (callable $wait): array {
        try {
            $wait();
        } catch (TransferError $error) {
            return [$error::class, $error->getMessage()];
        }

        return ['', 'it ended without an error'];
    };
    try {
        $link = new Link($runtime, 'kari', $channel, 10);
        $answer([$nothing, [502, '<html>', []], [200, $page, []], [503, null, []], [410, ['error' => 'Thread has expired'], []]]);
        [$class, $why] = $ends(static fn () => $link->wait(['offer'], 20.0));
        $check($class === ChannelGone::class && $reads === 5 && str_contains($why, 'has expired'), 'a wait goes on through a dropped connection, a 502 and a 503, until the channel ends', $reads . ' ' . $class . ' ' . $why);
        $answer([$nothing]);
        [, $why] = $ends(static fn () => $link->wait(['offer'], 2.0));
        $check(str_starts_with($why, 'Timed out waiting for offer') && $reads >= 2 && $reads <= 4, 'a break that lasts ends when the wait does, asked in growing pauses', $reads . ' ' . $why);
        foreach ([302, 400, 401, 403, 404] as $status) {
            $answer([[$status, ['error' => 'no'], []]]);
            [, $why] = $ends(static fn () => $link->wait(['offer'], 10.0));
            $check($why === 'Could not read the file channel (HTTP ' . $status . ').' && $reads === 1, 'and HTTP ' . $status . ' about the read itself still ends it at once', $reads . ' ' . $why);
        }
        $answer([$nothing, [502, '<html>', []], [429, ['error' => 'Too many'], []], [200, ['count' => 7] + $page, []]]);
        $link->startFresh();
        $check($link->readers[0]->floor === 7 && $reads === 4, 'a receive asks until it knows what was there before it started', $reads . ' ' . json_encode($link->readers[0]->floor));
        $answer([$nothing]);
        [, $why] = $ends(static fn () => (new Link($runtime, 'kari', $channel, 1))->startFresh());
        $check($why === 'Timed out waiting for aamio to answer.', 'and says so when no answer comes', $why);
    } finally {
        Http::$override = $service;
        $runtime->close();
    }
})();
