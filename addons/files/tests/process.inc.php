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
use Aamio\Files\Addon;
use Aamio\Files\BigFile;
use Aamio\Files\ChannelGone;
use Aamio\Files\Files;
use Aamio\Files\Link;
use Aamio\Files\NotReady;
use Aamio\Files\Refused;
use Aamio\Files\Storage;
use Aamio\Files\Transfer;
use Aamio\Files\TransferError;
use Aamio\Files\TransferLog;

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
    $check($code === 0 && ($row['contract'] ?? null) === 2 && ($row['version'] ?? null) === '0.6.0' && ($row['named_in'] ?? null) === 'AAMIO_ADDONS'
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
        $answer([[200, $page, []]]);
        [, $why] = $ends(static fn () => $link->startFresh(Transfer::now() + 1));
        $check(str_contains($why, 'fresh listening window'), 'ready fails closed when the thread count is missing');
        $from = str_repeat('c', 20);
        $other = str_repeat('d', 20);
        $frame = ['v' => 1, 'kind' => 'ready_request', 'id' => str_repeat('a', 32), 'sha256' => str_repeat('b', 64)];
        $entry = static fn (array $change, int $seq, string $reply): array => ['seq' => $seq,
            'verified' => true, 'encrypted' => true, 'signed' => true, 'from_key' => $partner,
            'body' => ['reply_to' => $reply, 'data' => ['files' => $change + $frame]]];
        $link->pending = [$entry([], 7, $other), $entry([], 8, $from)];
        $request = $link->wait(['ready_request'], 1);
        $check($request === $frame && $link->address === $from && !isset($runtime->peers[$other]), 'stale ready request ignored before address binding');
        $ready = ['kind' => 'ready'];
        $link->pending = [$entry($ready, 9, $other), $entry($ready, 10, $from)];
        $link->wait(['ready'], 1, $request);
        $check(!$link->pending && $link->address === $from && !isset($runtime->peers[$other]), 'ready must come back from the selected address');
        $offer = ['kind' => 'offer', 'size' => 0, 'name' => 'example.bin'];

        // The ready receive as the program runs it, in the cases the review of 1 January 2027 found. The stand-in counts
        // what is sent to each address, and hands messages to the link at the read the test names.
        $posted = [];
        $listen = static function (array $arrive) use (&$posted, $service, $channel, $page, &$link): void {
            $posted = [];
            $read = 0;
            Http::$override = static function (string $method, string $url, ...$more) use (&$posted, &$read, $arrive, $service, $channel, $page, &$link): array {
                if ($method === 'POST' && preg_match('#/([a-z2-7]{20})\z#', $url, $found) === 1) {
                    $posted[] = $found[1];
                }
                if ($method !== 'GET' || !str_contains($url, '/' . $channel->w)) {
                    return $service($method, $url, ...$more);
                }
                // The first read is the one that asks how much was there before the receive started: seven messages.
                foreach ($arrive[++$read] ?? [] as $one) {
                    $link->pending[] = $one;
                }

                return [200, ['count' => 7] + $page, []];
            };
        };
        $again = ['id' => str_repeat('c', 32)];
        $third = str_repeat('e', 20);
        $fourth = str_repeat('f', 20);
        // The addresses the partner names are inboxes open at the stand-in, as a runtime asks before it writes to one.
        foreach ([$from, $other, $third, $fourth] as $open) {
            $service('PUT', 'https://fake.test/' . $open, null, ['X-Read' => str_repeat('r', 40), 'X-TTL' => '600']);
        }
        $link = new Link($runtime, 'kari', $channel, 10);
        $listen([2 => [
            $entry([], 7, $from),                               // from before the receive started
            $entry([], 8, $from),                               // answered
            $entry(['name' => '../invalid'] + $offer, 9, $from), // no offer at all: passed over without a word
            $entry($again, 10, $from),                          // the sender started again, and takes over
            $entry($offer, 11, $from),                          // the offer of the one that went away: declined
            $entry([], 12, $other),                             // the first again, now from another address
            $entry($offer, 13, $third),                         // and its offer, from a third, is the one taken
        ]]);
        ob_start();
        $got = $link->readyOffer(5);
        $said = (string) ob_get_clean();
        $check($got === $offer + $frame && $posted === [$from, $from, $from, $other] && $link->address === $third
            && ($runtime->peers[$third] ?? null) === $partner,
            'a ready receive takes the offer of the request it answered last, whatever address the offer names', json_encode([$got, $posted, $link->address]));

        $link = new Link($runtime, 'kari', $channel, 10);
        $unasked = [];
        for ($n = 0; $n < 5; ++$n) {
            $unasked[] = $entry(['id' => str_pad(dechex($n), 32, '0', STR_PAD_LEFT)] + $offer, 8 + $n, $fourth);
        }
        $listen([2 => $unasked]);
        [$class, $why] = $ends(static fn () => $link->readyOffer(1));
        $check($class === \Aamio\Files\TimedOut::class && $posted === [$fourth, $fourth, $fourth] && $link->address === null
            && !isset($runtime->peers[$fourth]),
            'an offer nobody asked for is declined at the address it named, three times at most, and the wait goes on', json_encode([$class, $why, $posted, $link->address]));

        // Asked half a second into a wait of one second, and the offer comes a second and a half after the answer.
        $link = new Link($runtime, 'kari', $channel, 10);
        $listen([3 => [$entry([], 8, $from)], 9 => [$entry($offer, 9, $from)]]);
        $began = Transfer::now();
        [$class, $why] = $ends(static function () use ($link, &$got): void {
            $got = $link->readyOffer(1);
        });
        $took = Transfer::now() - $began;
        $check($class === '' && $got === $offer + $frame && $took > 1.2 && $took < 8 && $posted === [$from],
            'an answer holds the receive for the offer after the wait that was asked for', json_encode([$class, $why, round($took, 2), $posted]));

        // One request is answered as often as one sender asks, and no more.
        $link = new Link($runtime, 'kari', $channel, 10);
        $many = [];
        for ($n = 0; $n < 12; ++$n) {
            $many[] = $entry([], 8 + $n, $from);
        }
        $listen([2 => [...$many, $entry($offer, 30, $from)]]);
        $got = $link->readyOffer(5);
        $check($got === $offer + $frame && count($posted) === Link::READY_ANSWERS && Link::READY_ANSWERS === count(Link::READY_GAPS) + 1,
            'one request is answered as often as one sender asks', json_encode($posted));

        // The sender: nothing is offered when no ready signal comes, and the error says so with a kind of its own.
        $link = new Link($runtime, 'kari', $channel, 10, $from);
        $listen([]);
        $began = Transfer::now();
        try {
            $link->awaitReady($offer + $frame, 2);
            $stopped = null;
        } catch (TransferError $error) {
            $stopped = $error;
        }
        $took = Transfer::now() - $began;
        $check($stopped instanceof NotReady && $stopped instanceof Refused && $posted === [$from, $from] && $took >= 1.9 && $took < 4
            && str_contains($stopped->getMessage(), 'No ready signal from kari within 2 s. No file offer was sent'),
            'a sender that gets no ready signal asks again after one second, offers nothing and says so', json_encode([$stopped?->getMessage(), $posted, round($took, 2)]));
        // A service that gives no answer when the handshake begins is no ready signal either, and nothing is sent.
        $answer([$nothing]);
        [$class, $why] = $ends(static fn () => (new Link($runtime, 'kari', $channel, 1, $from))->awaitReady($offer + $frame, 1));
        $check($class === NotReady::class && $why === 'Timed out waiting for aamio to answer. No file offer was sent and nothing was uploaded.',
            'a service that does not answer ends the send before anything is sent, as no ready signal', $class . ' ' . $why);
        $answer([$nothing]);
        [, $why] = $ends(static fn () => (new Link($runtime, 'kari', $channel, 1))->startFresh());
        $check($why === 'Timed out waiting for aamio to answer.', 'and says so when no answer comes', $why);

        // One question that never came through held the sender for the core's 40 seconds, which is longer than the whole
        // window, and the other questions were never asked (found on Linux under WSL 1 on 1 January 2027, where a request
        // over 127.0.0.1 is lost now and then). The stand-in gives no answer to the first frame posted, and hands the
        // messages named to the link at the first read after the second.
        $unknown = static fn (): array => array_values(array_filter($runtime->outbox, static fn ($one): bool => is_array($one) && ($one['status'] ?? null) === 'unknown'));
        $asking = [];
        $lost = static function (array $arrive) use (&$posted, &$asking, $service, $channel, $page, &$link): void {
            $posted = [];
            $asking = [];
            Http::$override = static function (string $method, string $url, ...$more) use (&$posted, &$asking, &$arrive, $service, $channel, $page, &$link): array {
                if ($method === 'POST' && preg_match('#/([a-z2-7]{20})\z#', $url, $found) === 1) {
                    $posted[] = $found[1];
                    if (count($posted) === 1) {
                        return [0, ['error' => 'no answer: Empty reply from server'], []];
                    }
                }
                if ($method !== 'GET' || !str_contains($url, '/' . $channel->w)) {
                    return $service($method, $url, ...$more);
                }
                $asking[] = $link->asking;
                if (count($posted) >= 2) {
                    foreach ($arrive as $one) {
                        $link->pending[] = $one;
                    }
                    $arrive = [];
                }

                return [200, ['count' => 7] + $page, []];
            };
        };
        $before = count($unknown());
        $link = new Link($runtime, 'kari', $channel, 10, $from);
        $lost([$entry(['kind' => 'ready'], 8, $from)]);
        $began = Transfer::now();
        [$class, $why] = $ends(static fn () => $link->awaitReady($offer + $frame, 20));
        $took = Transfer::now() - $began;
        $check($class === '' && $posted === [$from, $from] && $took >= 0.9 && $took < 6 && count($unknown()) === $before
            && !in_array(false, $asking, true) && $link->asking === false,
            'a question without an answer is asked again after a second, and its copy is dropped',
            json_encode([$class, $why, $posted, round($took, 2), count($unknown()) - $before, $asking]));
        // And an answer the service did not confirm does not end the receive: the partner asks again, and is answered.
        $link = new Link($runtime, 'kari', $channel, 10);
        $link->pending = [$entry([], 8, $from), $entry([], 9, $from), $entry($offer, 10, $from)];
        $lost([]);
        ob_start();
        try {
            $got = $link->readyOffer(5);
            $why = '';
        } catch (\Throwable $error) {
            $got = null;
            $why = $error::class . ' ' . $error->getMessage();
        }
        ob_end_clean();
        $check($got === $offer + $frame && $posted === [$from, $from] && count($unknown()) === $before
            && $asking !== [] && !in_array(false, $asking, true) && $link->asking === false,
            'an answer the service did not confirm does not end the receive, and its copy is dropped',
            json_encode([$why, $posted, count($unknown()) - $before, $asking]));
        // A frame the service turned away ends the handshake as before, and nothing is dropped for it.
        $link = new Link($runtime, 'kari', $channel, 10, $from);
        $posted = [];
        Http::$override = static function (string $method, string $url, ...$more) use (&$posted, $service, $channel, $page): array {
            if ($method === 'POST' && preg_match('#/([a-z2-7]{20})\z#', $url, $found) === 1) {
                $posted[] = $found[1];

                return [403, ['error' => 'not allowed here'], []];
            }

            return $method === 'GET' && str_contains($url, '/' . $channel->w) ? [200, ['count' => 7] + $page, []] : $service($method, $url, ...$more);
        };
        try {
            $link->awaitReady($offer + $frame, 20);
            $turned = null;
        } catch (\Throwable $error) {
            $turned = $error;
        }
        $check($turned instanceof \Aamio\SendFailed && $turned->outcome === 'refused' && $posted === [$from] && $link->asking === false,
            'a question the service turned away ends the handshake as before', $turned === null ? 'no error' : $turned::class . ' ' . $turned->getMessage());
        // A request that gets no answer has the time it was given and no more. A listener that takes a connection and
        // says nothing stands in for the service. A stand-in that is there already is left as it is.
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
        Http::$override = null;
        $began = Transfer::now();
        $given = $link->briefly(1, static fn (): array => Http::call('GET', 'http://127.0.0.1:' . $port . '/', null, [], 40));
        $took = Transfer::now() - $began;
        $left = Http::$override;
        fclose($silent);
        $seen = [];
        $probe = static function (string $method, string $url, ...$more) use (&$seen): array {
            $seen[] = $more[2] ?? null;

            return [200, [], []];
        };
        Http::$override = $probe;
        $link->briefly(1, static fn (): array => Http::call('GET', 'https://fake.test/health', null, [], 40));
        $check(($given[0] ?? null) === 0 && $took >= 0.9 && $took < 6 && $left === null && $seen === [40] && Http::$override === $probe,
            'a request of the handshake that gets no answer is given up when its time is over, and the core has its own back',
            json_encode([$given[0] ?? null, round($took, 2), $left === null, $seen]));
    } finally {
        Http::$override = $service;
        $runtime->close();
    }

    // Whole sends of a large file, with the partner's side answering in this process as soon as a message has come to it.
    $told = new class () extends \php_user_filter {
        public static array $told = [];

        public function filter($in, $out, &$consumed, bool $closing): int
        {
            while ($bucket = stream_bucket_make_writeable($in)) {
                self::$told[$this->params] = (self::$told[$this->params] ?? '') . $bucket->data;
                $consumed += $bucket->datalen;
            }

            return PSFS_FEED_ME;
        }
    };
    stream_filter_register('aamio-files.told', $told::class);
    $store = $root . DIRECTORY_SEPARATOR . 'files-store';
    $shared = $root . DIRECTORY_SEPARATOR . 'files-shared';
    mkdir($store);
    mkdir($shared);
    $source = $folder . DIRECTORY_SEPARATOR . 'large.bin';
    $bytes = random_bytes(Files::LIMIT + 1);
    file_put_contents($source, $bytes);
    $server = proc_open([PHP_BINARY, '-n', __DIR__ . DIRECTORY_SEPARATOR . 'store-server.php', $store], [], $pipes);
    for ($i = 0; $i < 100 && !is_file($store . '/port'); $i++) {
        usleep(50000);
    }
    $names = ['AAMIO_STORAGE_URL', 'AAMIO_STORAGE_AUTHORIZATION', 'AAMIO_STORAGE_DIR'];
    $before = array_map(getenv(...), array_combine($names, $names));
    putenv('AAMIO_STORAGE_AUTHORIZATION');
    putenv('AAMIO_STORAGE_DIR=' . $shared);
    $homes = $runtimes = [];
    foreach (['ola', 'kari'] as $name) {
        $homes[$name] = $root . DIRECTORY_SEPARATOR . 'files-' . $name;
        $runtimes[$name] = new Runtime($homes[$name], 'https://fake.test', null, true, $quiet);
    }
    $runtimes['ola']->partnerAdd('kari', $runtimes['kari']->keys->public);
    $runtimes['kari']->partnerAdd('ola', $runtimes['ola']->keys->public);
    $inbox = $runtimes['kari']->ensureInbox();
    $runtimes['kari']->publishPresence(true);
    // Not .jsonl: the core's own checks take one outside an archive for a message that ended up in the wrong place.
    $logPath = $folder . DIRECTORY_SEPARATOR . 'sent.log';

    /** [what sendFile returned or threw, what it said, the events, the store's requests, the data packet] */
    $send = static function (string $decision, ?string $last, string $provider = 'custom', string $at = 'api', int $timeout = 60) use ($service, $runtimes, $inbox, $source, $bytes, $store, $logPath, $told, $quiet): array {
        putenv('AAMIO_STORAGE_URL=http://127.0.0.1:' . file_get_contents($store . '/port') . '/' . $at);
        $partner = new Link($runtimes['kari'], 'ola', $inbox, 5);
        $offer = $packet = null;
        Http::$override = static function (string $method, string $url, ...$more) use ($service, $partner, $inbox, $decision, $last, $provider, $at, $bytes, &$offer, &$packet): array {
            $answer = $service($method, $url, ...$more);
            if ($method !== 'POST' || !str_ends_with($url, '/' . $inbox->w)) {
                return $answer;
            }
            if ($offer === null) {
                $offer = $partner->wait(['offer'], 5.0);
                $partner->send(Transfer::response($decision, $offer));
            } else {
                $packet = $partner->wait(['data'], 5.0, $offer);
                if ($at !== 'dav' && (new Storage($provider))->download($packet['object'], $packet['blob_sha256'], strlen($bytes) + 40) === '') {
                    throw new \RuntimeException('nothing was fetched');
                }
                if ($last !== null) {
                    $partner->send(Transfer::response($last, $offer));
                }
            }

            return $answer;
        };
        @unlink($store . '/seen');
        @unlink($logPath);
        $told::$told = ['out' => '', 'err' => ''];
        $filters = [stream_filter_append(STDOUT, 'aamio-files.told', STREAM_FILTER_WRITE, 'out'), stream_filter_append(STDERR, 'aamio-files.told', STREAM_FILTER_WRITE, 'err')];
        try {
            $ended = Transfer::sendFile(new Link($runtimes['ola'], 'kari', $runtimes['ola']->ensureInbox(), $timeout), (new \ReflectionClass(Addon::class))->newInstanceWithoutConstructor(),
                $source, $timeout, new TransferLog($logPath, 'send', 'kari', $partner->key), $provider, true);
        } catch (TransferError $error) {
            $ended = $error->getMessage();
        } finally {
            array_map(stream_filter_remove(...), $filters);
            Http::$override = $service;
        }
        $rows = static fn (string $path): array => array_map(static fn (string $line): array => json_decode($line, true), @file($path) ?: []);

        return ['ended' => $ended, 'out' => $told::$told['out'], 'err' => $told::$told['err'], 'log' => $rows($logPath), 'seen' => $rows($store . '/seen'), 'packet' => $packet];
    };
    $events = static fn (array $sent): array => array_slice(array_column($sent['log'], 'event'), -2);
    $asked = static fn (array $sent): array => array_map(static fn (array $row): string => $row['method'] . ' ' . $row['action'], $sent['seen']);
    // The token is for the sender's process and the store. Nothing else gets it, not even the sender's own home.
    $leaks = static function (array $sent) use ($homes, $logPath): array {
        $token = array_values(array_filter(array_column($sent['seen'], 'token')))[0] ?? null;
        $places = ['out' => $sent['out'], 'err' => $sent['err'], 'packet' => json_encode($sent['packet']), 'log' => (string) @file_get_contents($logPath)];
        foreach ($homes as $home) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $places[$file->getPathname()] = (string) @file_get_contents($file->getPathname());
            }
        }

        return $token === null ? ['no token was given'] : array_keys(array_filter($places, static fn (string $text): bool => str_contains($text, $token)));
    };
    $deleted = "The encrypted file is deleted from the storage service.\n";
    $unconfirmed = static fn (string $why): string => 'Deletion of the encrypted file was not confirmed. ' . $why . " The copy may remain until it expires.\n";
    $holds = static fn (bool $ok, string $label, array $detail) => $check($ok, $label, $ok ? '' : (string) json_encode($detail));
    try {
        $sent = $send('accept', 'saved');
        $holds($sent['ended'] === true && preg_match('/\nReceived by kari: large\.bin  SHA-256 [0-9a-f]{64}\n' . $deleted . '\z/', $sent['out']) === 1 && $sent['err'] === ''
            && $events($sent) === ['saved_receipt', 'object_deleted'] && $asked($sent) === ['POST 3', 'GET sha256', 'POST delete'] && $sent['seen'][2]['left'] === 0,
            'the sender deletes the encrypted file when the partner has saved it', $sent);
        $holds($leaks($sent) === [], 'and the token it does it with is told to nobody', $leaks($sent));
        $sent = $send('accept', 'failed');
        $holds($sent['ended'] === 'The receiver could not save and check the file.' && str_ends_with($sent['out'], "\n" . $deleted) && $events($sent) === ['failed_by_peer', 'object_deleted']
            && $sent['seen'][2]['left'] === 0 && $leaks($sent) === [], 'and when the partner could not', $sent);
        $sent = $send('accept', null, 'custom', 'api', 3);
        $holds(str_starts_with((string) $sent['ended'], 'The file content was sent. Saving is not confirmed. Timed out waiting for saved/failed.') && !str_contains($sent['out'] . $sent['err'], 'The encrypted file')
            && $asked($sent) === ['POST 3', 'GET sha256'] && end($sent['log'])['event'] === 'data_sent', 'without an answer it is left, since the partner may still be fetching it', $sent);
        $sent = [$send('decline', null), $send('saved', null)];
        $holds(array_column($sent, 'ended') === [false, true] && array_column($sent, 'seen') === [[], []] && !str_contains($sent[0]['out'] . $sent[1]['out'], 'The encrypted file'),
            'a decline and a file that was there from before ask nothing of the store', $sent);
        $sent = [$send('accept', 'saved', 'folder'), $send('accept', 'saved', 'webdav', 'dav')];
        $holds(array_column($sent, 'ended') === [true, true] && !str_contains($sent[0]['out'] . $sent[1]['out'], 'The encrypted file') && $sent[0]['err'] . $sent[1]['err'] === ''
            && array_values(array_diff(scandir($shared), ['.', '..'])) === [$sent[0]['packet']['object']], 'and a shared folder and a WebDAV store are left to their owner', $sent);
        file_put_contents($store . '/answer', "HTTP/1.1 500 Status\r\nContent-Length: 0\r\n\r\n");
        $sent = $send('accept', 'saved');
        unlink($store . '/answer');
        $why = 'The storage service answered with HTTP 500.';
        $holds($sent['ended'] === true && $sent['err'] === $unconfirmed($why)
            && preg_match('/\nReceived by kari: [^\n]*\n\z/', $sent['out']) === 1 && $events($sent) === ['saved_receipt', 'deletion_unconfirmed'] && end($sent['log'])['detail'] === $why
            && $leaks($sent) === [], 'a deletion that is not confirmed is said, and changes nothing', $sent);
        file_put_contents($store . '/lost', '');
        $sent = $send('accept', 'saved');
        unlink($store . '/lost');
        $holds($sent['ended'] === true && $sent['seen'][2]['left'] === $sent['seen'][1]['left'] - 1 && $sent['err'] === $unconfirmed('Could not complete the request to the storage service.')
            && !str_contains($sent['out'], $deleted) && $events($sent) === ['saved_receipt', 'deletion_unconfirmed'], 'and a copy that is gone, with the word of it lost, is not said to be there', $sent);
    } finally {
        file_put_contents($store . '/stop', '');
        proc_close($server);
        foreach ($before as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        array_map(static fn (Runtime $one) => $one->close(), $runtimes);
    }
})();
