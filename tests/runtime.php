<?php

declare(strict_types=1);

/**
 * The runtime against a fake service. Nothing here touches the network: the
 * fake answers the way aamio does, remembers what was written, and can be
 * told to fall silent or refuse. What is tested is the runtime's own
 * judgement: what it stores before it sends, what it marks as a replay, what
 * it calls unknown, and what it never does twice.
 *
 *   php tests/runtime.php
 */

require __DIR__ . '/bootstrap.php';

use Aamio\Address;
use Aamio\Board;
use Aamio\Channel;
use Aamio\Client;
use Aamio\Codec;
use Aamio\GateStop;
use Aamio\Hosts;
use Aamio\Http;
use Aamio\Keys;
use Aamio\McpServer;
use Aamio\Runtime;
use Aamio\SendFailed;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($detail !== '' ? '  [' . $detail . ']' : '') . "\n";
};

/**
 * A stand-in for aamio.at and board.aamio.at: threads with messages, presence,
 * a board with posts, gates, and two switches: silent (no answer at all) and
 * refuse (a deterministic 403 on every write).
 */
final class FakeService
{
    public array $threads = [];
    public array $presence = [];
    public array $posts = [];
    public array $calls = [];
    public array $seen = [];
    public bool $silent = false;
    public bool $refuse = false;
    /** The service failing on a write: it answered, and its answer says nothing
     * about whether it stored the message first. */
    public bool $breaks = false;
    /** A write is stored, and its answer never arrives: the write that leaves a sender not knowing. */
    public bool $lost = false;
    /** A write turned away for now, as a rate window turns it away: 429, and nothing stored. */
    public bool $tryLater = false;
    /** Every watch of the board that was asked for, as its body. */
    public array $watches = [];
    /** How many seconds each call was given, in the order of $calls: what Http hands a stand-in as its fifth argument. */
    public array $timeouts = [];
    /** What the next watches answer, one [status, body, headers] each, before the board is read. */
    public array $watchFailures = [];
    /** A board from before watch: 404 for it. */
    public bool $noWatch = false;
    public bool $oldBoard = false;
    public bool $forgetScope = false;
    public bool $explode = false;
    /** Every read answers 503, a service that is there and will not read. */
    public bool $down = false;
    /** A presence lookup answers 503. */
    public bool $lookupDown = false;
    public int $pageSize = 200;
    /** A service without read limits, that sends every row after the cursor whatever X-Max-Bytes says. */
    public bool $ignoreBudget = false;
    /** A service from before instances: no thread is named by one. */
    public bool $noInstance = false;
    /** Whether it judges X-Expect where it stores a message, as services do from 0.7.109. An older one passes over it. */
    public bool $judges = true;
    /** What the next reads of a gate answer, one [status, body, headers] each, before the thread is looked at. */
    public array $gateFailures = [];
    /** What the next closes answer, one status each: 0 is no answer at all. Empty, a close deletes the thread. */
    public array $closing = [];
    public int $now;
    /** The most seconds the fake gives a thread, as a service may give less than it is asked for: null for what is asked. */
    public ?int $mostTtl = null;
    /** Called before a board post is taken, as time that passes while a post is on its way. */
    public ?\Closure $beforeBoardPost = null;
    private int $seq = 0;

    public function __construct()
    {
        $this->now = time();
    }

    /** The name the service gives each thread it opens (aamio_thread_instance). */
    public static function instance(): string
    {
        $name = '';
        for ($i = 0; $i < 16; $i++) {
            $name .= 'abcdefghijklmnopqrstuvwxyz234567'[random_int(0, 31)];
        }

        return $name;
    }

    public function __invoke(string $method, string $url, ?string $body, array $headers): array
    {
        $this->calls[] = [$method, $url];
        $this->timeouts[] = func_num_args() > 4 ? func_get_arg(4) : null;
        // What went out, headers and all: a client that never sent a header
        // and a fake that never read one agree with each other and with nothing.
        $this->seen[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
        if ($this->explode) {
            throw new \Error('the fake fell over');
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $json = is_string($body) ? json_decode($body, true) : null;
        if (str_starts_with($host, 'board.')) {
            return $this->board($method, $path, $body, $json, $headers);
        }
        if ($path === '/p/lookup' || $path === '/p/watch') {
            if ($this->lookupDown) {
                return [503, ['error' => 'the store could not be read just now', 'fix' => 'ask again shortly'], []];
            }
            $matches = [];
            foreach ($this->presence as $key => $record) {
                foreach ((array) ($json['prefixes'] ?? []) as $prefix) {
                    if (str_starts_with(hash('sha256', Codec::unb64url($key)), $prefix)) {
                        $matches[] = $record + ['key' => $key, 'hash' => hash('sha256', Codec::unb64url($key))];
                    }
                }
            }

            return [200, ['matches' => $matches, 'count' => count($matches), 'waited' => 0], []];
        }
        if (preg_match('!^/p/([A-Za-z0-9_-]{43})$!', $path, $m)) {
            if ($method === 'PUT') {
                $this->presence[$m[1]] = ['w' => $json['w'], 'tags' => $json['tags'], 'at' => $this->now, 'expire_at' => $this->now + 120];

                return [200, $this->presence[$m[1]] + ['key' => $m[1]], []];
            }
            if ($method === 'DELETE') {
                unset($this->presence[$m[1]]);

                return [200, ['deleted' => true], []];
            }

            return isset($this->presence[$m[1]]) ? [200, $this->presence[$m[1]], []] : [404, ['error' => 'No live presence', 'fix' => 'Ask again later'], []];
        }
        if (preg_match('!^/([a-z2-7]{20})(?:/(gate|receipt)|/after/(\d+)(?:/wait/(\d+))?)?$!', $path, $m)) {
            $w = $m[1];
            $sub = $m[2] ?? '';
            if ($method === 'PUT') {
                // An inbox names at most a hundred senders.
                if (substr_count((string) ($headers['X-Allow'] ?? ''), ',') >= 100) {
                    return [400, ['error' => 'allow lists at most 100 keys', 'fix' => 'The message above names the header or argument at fault and the values it accepts.'], []];
                }
                $this->threads[$w] = ['id' => $headers['X-Read'], 'created_at' => $this->now, 'expire_at' => $this->now + min((int) ($headers['X-TTL'] ?? 600), $this->mostTtl ?? PHP_INT_MAX), 'allow' => isset($headers['X-Allow']) && $headers['X-Allow'] !== '' ? explode(',', $headers['X-Allow']) : [], 'messages' => [], 'gate' => $json['gate'] ?? []];
                // Each thread an instance of its own, as the service names it (aamio_thread_instance).
                if (!$this->noInstance) {
                    $this->threads[$w]['instance'] = self::instance();
                }

                return [201, ['w' => $w, 'created_at' => $this->now, 'expire_at' => $this->threads[$w]['expire_at'], 'ttl' => (int) ($headers['X-TTL'] ?? 600), 'count' => 0, 'bytes' => 0, 'allow' => $this->threads[$w]['allow']] + (isset($this->threads[$w]['instance']) ? ['instance' => $this->threads[$w]['instance']] : []), []];
            }
            $thread = $this->threads[$w] ?? null;
            if ($method === 'DELETE' && $this->closing !== []) {
                // A close that was not carried out: the thread is as it was.
                return [array_shift($this->closing), ['error' => 'an answer the test chose', 'fix' => 'none'], []];
            }
            // An expired thread is known for about a minute more, and takes no writes (aamio_thread_gate_view).
            $over = $thread !== null && ($thread['expire_at'] ?? $this->now) < $this->now;
            if ($sub === 'gate') {
                if ($this->gateFailures !== []) {
                    return array_shift($this->gateFailures);
                }
                if ($over) {
                    return [410, ['error' => 'Thread has expired', 'fix' => 'Open a new one', 'w' => $w, 'expire_at' => $thread['expire_at']], []];
                }
                if ($this->judges && ($thread['by_a_message'] ?? false)) {
                    return [404, ['error' => 'No inbox is open at this address', 'w' => $w, 'fix' => 'A message opened the thread that is here, and nobody has read it.'], []];
                }

                // An inbox opened through the hosted endpoint says so in a header, as the service does.
                return $thread === null ? [404, ['error' => 'No thread', 'w' => $w, 'fix' => 'The first message, or its owner, opens one'], []] : [200, $thread['gate'], ['x-seconds-left' => (string) max(0, $thread['expire_at'] - $this->now), 'x-expire-at' => (string) $thread['expire_at']]
                    // Which inbox this is the gate of, for X-Expect, as services say from 0.7.109.
                    + ($this->judges && isset($thread['instance']) ? ['x-instance' => $thread['instance']] : [])
                    + (($thread['opened_via'] ?? null) === 'hosted' ? ['x-opened-via' => 'hosted'] : [])];
            }
            if ($method === 'POST') {
                if ($over) {
                    return [410, ['error' => 'Thread has expired', 'fix' => 'Open a new one', 'w' => $w, 'expire_at' => $thread['expire_at']], []];
                }
                if ($this->silent) {
                    // The write never reaches the service: the network died on the way.
                    return [0, ['error' => 'no answer: fake network down', 'fix' => 'The request may have landed.'], []];
                }
                if ($this->refuse) {
                    return [403, ['error' => 'refused by the fake', 'fix' => 'change the request'], []];
                }
                if ($this->tryLater) {
                    return [429, ['error' => 'too many writes for now', 'fix' => 'wait, then send it again'], []];
                }
                if ($this->breaks) {
                    return [500, ['error' => 'the fake broke', 'fix' => 'ask again'], []];
                }
                // What the sender expects to be here, judged where the message is stored.
                $expect = $this->judges ? $headers['X-Expect'] ?? 'any' : 'any';
                if ($expect === 'open' && ($thread === null || ($thread['by_a_message'] ?? false))) {
                    return [412, ['error' => 'No inbox is open at this address', 'w' => $w, 'fix' => 'Nothing was stored.'], []];
                }
                if (!in_array($expect, ['any', 'open'], true) && ($thread['instance'] ?? null) !== $expect) {
                    return [412, ['error' => 'The thread you expect is not at this address', 'w' => $w, 'fix' => 'Nothing was stored.'], []];
                }
                if ($thread === null) {
                    // A first message to an address nobody has open makes a thread there, whose read key nobody holds.
                    // The fake answered 404, and a message to a closed inbox was then a refusal here and a delivery at
                    // the service (found by aisense on 28 December 2026).
                    $thread = $this->threads[$w] = ['id' => 'nobody-' . bin2hex(random_bytes(8)), 'created_at' => $this->now, 'expire_at' => $this->now + 600, 'allow' => [], 'messages' => [], 'gate' => [], 'by_a_message' => true]
                        + ($this->noInstance ? [] : ['instance' => self::instance()]);
                }
                if ($thread['allow'] !== [] && !isset($headers['X-Key'])) {
                    return [403, ['error' => 'signed only', 'fix' => 'sign it'], []];
                }
                // Membership, as the service checks it. The fake used to take any
                // signed write to a thread with a list, so a test could not see a
                // partner refused at an inbox that did not name the key.
                if ($thread['allow'] !== [] && $thread['allow'] !== ['*'] && !in_array($headers['X-Key'], $thread['allow'], true)) {
                    return [403, ['error' => 'not among the allowed keys', 'fix' => 'ask for the address the owner names you on'], []];
                }
                $seq = count($thread['messages']) + 1;
                $message = ['seq' => $seq, 'at' => $this->now, 'type' => is_array($json) ? 'json' : 'text', 'body' => (string) $body, 'sha256' => hash('sha256', (string) $body), 'from' => $headers['X-Key'] ?? null, 'sig' => $headers['X-Sig'] ?? null, 'verified' => isset($headers['X-Key']), 'sealed' => Keys::isEnvelope((string) $body)];
                $this->threads[$w]['messages'][] = $message;
                if ($this->lost) {
                    return [0, ['error' => 'no answer: the fake lost the answer', 'fix' => 'The request may have landed.'], []];
                }

                return [201, ['w' => $w, 'seq' => $seq, 'at' => $message['at'], 'sha256' => $message['sha256'], 'verified' => $message['verified'], 'sealed' => $message['sealed'], 'count' => $seq, 'expire_at' => $thread['expire_at']] + (isset($thread['instance']) ? ['instance' => $thread['instance']] : [])
                    + (($this->threads[$w]['opened_via'] ?? null) === 'hosted' ? ['opened_via' => 'hosted', 'opened_via_note' => 'This inbox was opened through the hosted endpoint, which holds no key for whoever opened it.'] : []), []];
            }
            if ($method === 'GET' && $sub === '' && $this->down) {
                return [503, ['error' => 'the fake will not read', 'fix' => 'ask again later'], []];
            }
            if ($method === 'GET' && $sub === '' && $thread === null && isset($headers['X-Read'])) {
                $after = (int) ($m[3] ?? 0);

                return [200, ['w' => $w, 'exists' => false, 'created_at' => null, 'expire_at' => null, 'count' => 0, 'messages' => [], 'next' => 0, 'waited' => 0, 'note' => 'There is no thread at this address.'] + ($after > 0 ? ['reset' => ['after' => $after, 'newest' => 0, 'what' => 'The cursor sent was for a thread that is not here now.']] : []), []];
            }
            if ($thread === null || ($headers['X-Read'] ?? '') !== $thread['id']) {
                return [$thread === null ? 404 : 403, ['error' => 'no', 'fix' => 'no'], []];
            }
            if ($sub === 'receipt') {
                $lines = '';
                foreach ($thread['messages'] as $msg) {
                    $lines .= sprintf("%d\t%d\t%s\t%s\n", $msg['seq'], $msg['at'], $msg['sha256'], $msg['from'] ?: '-');
                }
                $root = hash('sha256', $lines);

                return [200, ['schema' => 'aamio-receipt-v1', 'w' => $w] + (isset($thread['instance']) ? ['instance' => $thread['instance']] : []) + ['created_at' => $thread['created_at'] ?? $this->now, 'expire_at' => $thread['expire_at'], 'count' => count($thread['messages']), 'bytes' => 0, 'allow' => $thread['allow'], 'messages' => array_map(static fn (array $msg): array => ['seq' => $msg['seq'], 'at' => $msg['at'], 'sha256' => $msg['sha256'], 'from' => $msg['from']], $thread['messages']), 'keys' => array_values(array_unique(array_filter(array_column($thread['messages'], 'from'), 'is_string'))), 'root' => $root, 'commitment' => 'sha256:' . $root, 'issued_at' => $this->now, 'how' => 'lines'], []];
            }
            if ($method === 'DELETE') {
                unset($this->threads[$w]);

                return [200, ['w' => $w, 'deleted' => true], []];
            }
            $after = (int) ($m[3] ?? 0);
            $reset = null;
            if ($after > count($thread['messages'])) {
                $reset = ['after' => $after, 'newest' => count($thread['messages']), 'what' => 'after ' . $after . ' is past the last message this thread holds'];
                $after = 0;
            }
            $messages = array_values(array_filter($thread['messages'], static fn (array $msg): bool => $msg['seq'] > $after));
            // X-Limit and X-Max-Bytes, as the service answers them since 0.7.2:
            // whole messages only, because half a signed message does not verify.
            $extra = [];
            $asked = (int) ($headers['X-Limit'] ?? 0);
            $budget = $this->ignoreBudget ? 0 : (int) ($headers['X-Max-Bytes'] ?? 0);

            if ($asked > 0 || $budget > 0) {
                $kept = [];
                $used = 0;

                foreach ($messages as $msg) {
                    $weight = strlen((string) json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                    if ($asked > 0 && count($kept) >= $asked) {
                        break;
                    }

                    if ($budget > 0 && $used + $weight > $budget) {
                        if ($kept === []) {
                            $extra['too_large'] = ['seq' => $msg['seq'], 'bytes' => $weight, 'fix' => 'Raise X-Max-Bytes above ' . $weight . ' or read this one on its own.'];
                        }

                        break;
                    }

                    $kept[] = $msg;
                    $used += $weight;
                }

                if (count($kept) < count($messages)) {
                    $extra['more'] = true;
                }

                $messages = $kept;
            }

            // Its owner reads it, so from now on what is written there reaches somebody.
            unset($this->threads[$w]['by_a_message']);

            return [200, ['w' => $w, 'exists' => true, 'created_at' => $thread['created_at'] ?? $this->now, 'expire_at' => $thread['expire_at']] + (isset($thread['instance']) ? ['instance' => $thread['instance']] : []) + ['count' => count($thread['messages']), 'messages' => $messages, 'next' => $messages === [] ? $after : end($messages)['seq'], 'waited' => 0] + $extra + ($reset === null ? [] : ['reset' => $reset]), []];
        }

        return [404, ['error' => 'Not found', 'fix' => 'no such route in the fake'], []];
    }

    private function board(string $method, string $path, ?string $body, ?array $json, array $headers): array
    {
        if ($path === '/.well-known/aamio-board.json') {
            return [200, ['work' => ['advise_bits' => 4, 'max_bits' => 20]], []];
        }
        if ($path === '/find') {
            if ($this->oldBoard && isset($json['scope_key'])) {
                return [400, ['error' => 'Unknown field scope_key. The form is kind, tags, lang, key, after, wait, min_work_bits', 'fix' => 'Drop that field and try again.'], []];
            }
            $scope = isset($json['scope_key']) ? Address::scope((string) $json['scope_key']) : null;
            $after = (int) ($json['after'] ?? 0);
            $page = array_slice(array_values(array_filter($this->posts, static fn (array $p): bool => ($p['scope'] ?? null) === $scope && $p['seq'] > $after)), 0, $this->pageSize);
            $answer = ['posts' => $page, 'next' => $page === [] ? $after : end($page)['seq'], 'how_to_answer' => ['method' => 'POST']];
            if ($scope !== null && !$this->forgetScope) {
                $answer['scope'] = $scope;
            }

            return [200, $answer, []];
        }
        if ($path === '/watch' && $method === 'POST') {
            // Several places in one answer, as the service 0.7.58 has it: a list for each place, read against one
            // counter, with one cursor for them all.
            $this->watches[] = $json;
            if ($this->noWatch) {
                return [404, ['error' => 'not on the fake board', 'fix' => 'none'], []];
            }
            if ($this->watchFailures !== []) {
                $failure = array_shift($this->watchFailures);

                return [$failure[0], $failure[1] ?? ['error' => 'the test asked for ' . $failure[0]], $failure[2] ?? []];
            }
            $after = (int) ($json['after'] ?? 0);
            $places = [];
            $count = 0;
            foreach ((array) ($json['places'] ?? []) as $filter) {
                $scope = isset($filter['scope_key']) ? Address::scope((string) $filter['scope_key']) : null;
                $wanted = (array) ($filter['tags'] ?? []);
                $matching = array_values(array_filter($this->posts, function (array $p) use ($scope, $filter, $wanted): bool {
                    if (($p['scope'] ?? null) !== $scope || $p['expire_at'] <= $this->now || (isset($filter['kind']) && $p['kind'] !== $filter['kind'])) {
                        return false;
                    }
                    if ($wanted === []) {
                        return true;
                    }
                    foreach ((array) ($p['tags'] ?? []) as $tag) {
                        foreach ($wanted as $one) {
                            if ($tag === $one || str_starts_with($tag, $one . '.')) {
                                return true;
                            }
                        }
                    }

                    return false;
                }));
                $posts = array_values(array_filter($matching, static fn (array $p): bool => $p['seq'] > $after));
                $count += count($posts);
                $places[] = ['count' => count($posts), 'live' => count($matching), 'more' => false, 'posts' => $posts] + ($scope !== null && !$this->forgetScope ? ['scope' => $scope] : []);
            }

            return [200, ['count' => $count, 'next' => $this->seq, 'more' => false, 'places' => $places], []];
        }
        if ($path === '/tags') {
            return [200, ['tags' => []], []];
        }
        if ($path === '/' && $method === 'POST') {
            if ($this->beforeBoardPost !== null) {
                ($this->beforeBoardPost)();
            }
            if ($this->oldBoard && isset($json['scope'])) {
                return [400, ['error' => 'Unknown field scope', 'fix' => 'Drop that field'], []];
            }
            $id = 'post' . str_pad((string) (count($this->posts) + 1), 16, '0', STR_PAD_LEFT);
            $this->posts[$id] = $json + ['id' => $id, 'seq' => ++$this->seq, 'key' => $headers['X-Key'], 'expire_at' => $this->now + (int) ($json['ttl'] ?? 1800), 'work_bits' => isset($headers['X-Work']) ? 4 : 0];

            return [201, $this->posts[$id], []];
        }
        if (preg_match('!^/([a-z0-9]{20})$!', $path, $m)) {
            if ($method === 'DELETE') {
                if (!isset($this->posts[$m[1]])) {
                    return [404, ['error' => 'No live post with this id', 'id' => $m[1], 'fix' => 'none'], []];
                }
                unset($this->posts[$m[1]]);

                // What the board answers (func_aamio_board.php).
                return [200, ['id' => $m[1], 'deleted' => true], []];
            }

            return isset($this->posts[$m[1]]) && !isset($this->posts[$m[1]]['scope']) ? [200, $this->posts[$m[1]], []] : [404, ['error' => 'gone', 'fix' => 'none'], []];
        }

        return [404, ['error' => 'Not found', 'fix' => 'no such board route in the fake'], []];
    }
}

$fake = new FakeService();
Http::$override = $fake;
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-php-runtime-test-' . getmypid();
$homeA = $root . DIRECTORY_SEPARATOR . 'a';
$homeB = $root . DIRECTORY_SEPARATOR . 'b';
mkdir($homeA, 0700, true);
mkdir($homeB, 0700, true);
$quiet = static function (string $line): void {
};

echo "identity and home\n";
$a = new Runtime($homeA, 'https://fake.test', ['php.test'], true, $quiet);
$check(Codec::isKey($a->keys->public) && is_file($homeA . '/key') && preg_match('/^[0-9a-f]{64}\n$/', (string) file_get_contents($homeA . '/key')) === 1, 'a fresh home gets a key, kept as 64 hex characters like aamio-python writes it');
$check(is_file($homeA . '/lock') && json_decode((string) file_get_contents($homeA . '/lock'), true)['pid'] === getmypid(), 'the lock holds this pid');
$threw = false;
try {
    new Runtime($homeA, 'https://fake.test', null, true, $quiet);
} catch (\RuntimeException) {
    $threw = true;
}
$check($threw, 'a second runtime on the same home in this process is refused');
$a->close();
$again = new Runtime($homeA, 'https://fake.test', null, true, $quiet);
$check($again->keys->public === $a->keys->public && $again->tags === ['php.test'], 'reopened, the same key and the tags come back from state.json');
$unbound = json_decode((string) file_get_contents($again->home . '/state.json'));
$check($again->peers === [] && $unbound->peers instanceof \stdClass && is_array($unbound->channels), 'and with nobody bound to an address the file holds an empty object, as the other clients write it', json_encode($unbound->peers));
$a = $again;
$b = new Runtime($homeB, 'https://fake.test', ['b'], true, $quiet);

echo "inbox and presence\n";
$inbox = $a->ensureInbox();
$check($inbox->label === 'inbox' && isset($fake->threads[$inbox->w]) && $inbox->expireAt > time() + 3000, 'init opens an inbox for an hour');
$check(isset($fake->presence[$a->keys->public]) && $fake->presence[$a->keys->public]['w'] === $inbox->w, 'and publishes presence pointing at it, signed');
$check($a->ensureInbox() === $inbox, 'a live inbox is reused');
$who = $a->whoami();
$check($who['inbox'] === $inbox->w && $who['hash_prefix'] === $a->keys->hashPrefix, 'whoami names the inbox');

echo "partners and lookup\n";
$added = $a->partnerAdd('Bea', $b->keys->public);
$b->partnerAdd('Al', $a->keys->public);
$check($a->partnerList()[0]['name'] === 'Bea' && $a->nameForKey($b->keys->public) === 'Bea', 'a partner is known by name and key');
// The inbox follows the address book: the one open to anyone is replaced by
// one that names Bea, and stays read until it expires, which the answer of
// partner add says: partner add on the command line is a process of its own,
// and a note in attention was gone before the next read (the release check of
// 9 November 2026).
$check($added['rotated'] === true && $a->channels['inbox']->w !== $inbox->w && $fake->threads[$a->channels['inbox']->w]['allow'] === [$b->keys->public] && ($added['old_inbox']['open'] ?? null) === true && str_contains((string) ($added['old_inbox']['note'] ?? ''), 'was open to anyone, signed or not') && !in_array('open', array_column($a->attentionTaken(), 'state'), true), 'the first partner replaces the open inbox with one that names her, and the answer says the old one is open until it expires', json_encode($added));
$inbox = $a->channels['inbox'];
$b->ensureInbox();
$found = $a->lookup(['Bea']);
$check(count($found['online']) === 1 && $found['online'][0]['w'] === $b->channels['inbox']->w && $found['offline'] === [], 'lookup finds the partner online at her inbox');
$check($a->lookup(['Nobody'])['error'] === 'no partners to look up', 'an unknown name is not looked up');

echo "send, the outbox, and what the other side reads\n";
$sent = $a->send('Bea', 'hei Bea', ['n' => 1]);
$check($sent['seq'] === 1 && $sent['to'] === 'Bea' && str_starts_with($sent['message_id'], 'm-'), 'a send lands with seq 1 and a message id', $sent['message_id']);
$entry = $a->outbox[$sent['message_id']];
$check($entry['status'] === 'delivered' && $entry['attempts'] === 1 && Keys::isEnvelope($entry['envelope']), 'the outbox holds the sealed bytes, delivered after one attempt');
$check(json_decode((string) file_get_contents($homeA . '/outbox.json'), true)[$sent['message_id']]['status'] === 'delivered', 'and it is on disk');
$got = $b->read();
$check(count($got) === 1 && $got[0]['encrypted'] && $got[0]['signed'] && $got[0]['format'] === 'json' && $got[0]['known_contact'] && $got[0]['sender'] === 'Al', 'Bea reads it: encrypted, signed, from a known contact');
$check($got[0]['body']['text'] === 'hei Bea' && $got[0]['body']['data']['n'] === 1 && $got[0]['body']['reply_to'] === $inbox->w, 'with the text, the data and the reply address');
$check($b->peers[$inbox->w] === $a->keys->public, 'and she learned which key answers at that address');
$check($got[0]['replay'] === false, 'a first delivery is not a replay');

echo "replay across a restart\n";
$b->channels['inbox']->after = 0; // the fake will hand the same message again
$twice = $b->read();
$check(count($twice) === 1 && $twice[0]['replay'] === true, 'the same message read again is marked as a replay');
$b->close();
$b2 = new Runtime($homeB, 'https://fake.test', null, true, $quiet);
$b2->channels['inbox']->after = 0;
$thrice = $b2->read();
$check(count($thrice) === 1 && $thrice[0]['replay'] === true, 'and it still is after a restart, because the hashes travelled with the channel');
$b2->close();
$b = new Runtime($homeB, 'https://fake.test', null, true, $quiet);

echo "unknown is not refused\n";
$fake->silent = true;
$threw = null;
try {
    $a->send('Bea', 'into the void');
} catch (SendFailed $error) {
    $threw = $error;
}
$fake->silent = false;
$check($threw !== null && $threw->outcome === 'unknown' && $threw->status === 0, 'no answer at all is an unknown outcome, not a refusal', (string) $threw?->getMessage());
$pending = $a->outboxPending();
$check(count($pending) === 1 && $pending[0]['status'] === 'unknown', 'the message stays in the outbox as unknown');
[$retryable, $fix] = Runtime::sendAdvice('unknown', 0);
$check($retryable === null && str_contains($fix, 'may already have been delivered'), 'and the advice says it may already have been delivered');
$retried = $a->outboxRetry($pending[0]['id']);
$check($retried[0]['status'] === 'delivered' && $a->outboxPending() === [], 'a retry sends the same bytes and settles it');
$again = $b->read();
$check(count($again) === 1 && $again[0]['body']['text'] === 'into the void', 'the partner got it once');

echo "refused stays refused\n";
$fake->refuse = true;
$threw = null;
try {
    $a->send('Bea', 'refused');
} catch (SendFailed $error) {
    $threw = $error;
}
$fake->refuse = false;
$check($threw !== null && $threw->outcome === 'refused' && $threw->status === 403, 'a 403 is a refusal');
$check($a->outboxRetry() === [], 'and a deterministic refusal is not retried');
[$retryable, $fix] = Runtime::sendAdvice('refused', 403);
$check($retryable === false, 'the advice says the same bytes would fail the same way');

echo "gate\n";
$w = Aamio\Address::w(Aamio\Address::newId());
$fake->threads[$w] = ['id' => 'x', 'expire_at' => time() + 600, 'allow' => [], 'messages' => [], 'gate' => ['require' => ['pow' => ['bits' => 4, 'covers' => 1]]]];
$a->peers[$w] = $b->keys->public;
$sent = $a->send($w, 'with work');
$check($sent['seq'] === 1, 'a required gate of 4 bits is met before the first attempt');
$fake->threads[$w]['gate'] = ['require' => ['captcha' => true]];
$w2 = Aamio\Address::w(Aamio\Address::newId());
$fake->threads[$w2] = $fake->threads[$w];
$a->peers[$w2] = $b->keys->public;
$threw = false;
try {
    $a->send($w2, 'never sent');
} catch (GateStop $stop) {
    $threw = str_contains($stop->getMessage(), 'captcha');
}
$check($threw, 'an unknown requirement stops the send before anything is stored, naming it');
$check(!array_filter($a->outbox, static fn (array $e): bool => $e['w'] === $w2), 'and nothing went into the outbox');

echo "board\n";
$post = $b->boardPost('need', 'Temperature log', 'The full log as JSON.', ['coldchain.qa'], 900, 'en');
$check(isset($fake->posts[$post['post']['id'] ?? '']) && $post['post']['work_bits'] === 4 && ($post['inbox'] ?? null) === $b->channels['board']->w && ($post['answers_arrive_on'] ?? null) === 'board', 'a post lands with the advised work, and says the inbox its answers go to');
// The fields aamio-python and the Node runtime answer with, and no others. This
// runtime named them id, reply_inbox and replies_arrive_on, and gave kind,
// title, expire_at and work_bits of the post a second time beside it.
$check(
    array_keys($post) === ['post', 'inbox', 'inbox_expires_at', 'answers_arrive_on', 'read_them_with'] && $post['post']['w'] === $b->channels['board']->w && $post['post']['title'] === 'Temperature log' && $post['post']['kind'] === 'need'
        && $post['post']['key'] === $b->keys->public && $post['post']['expire_at'] > time()
        && $post['inbox_expires_at'] === $b->channels['board']->expireAt && $post['inbox_expires_at'] >= $post['post']['expire_at'] && array_key_exists('inbox_expires_at', $b->whoami()),
    'and the answer is the post as the board stored it, inbox, until when that inbox is open, answers_arrive_on and read_them_with: the fields the other two runtimes answer with, and no others',
    json_encode(array_keys($post))
);
// From here on the post is known by its id.
$post = ['id' => $post['post']['id'], 'read_them_with' => $post['read_them_with']];
$found = $a->boardFind('need', ['coldchain']);
$check(count($found['posts']) === 1 && $a->peers[$found['posts'][0]['w']] === $b->keys->public, 'find lists it and learns the poster key for the reply address');
$answer = $a->boardAnswer($post['id'], 'I have it, 41 h, no excursion');
$check($answer['post'] === $post['id'] && $answer['seq'] === 1 && $answer['reply_to'] === $a->channels['board']->w, 'an answer is sealed to the poster and carries our reply address');
$b->read();
$replies = $b->boardReplies($post['id']);
$check(count($replies) === 1 && $replies[0]['body']['text'] === 'I have it, 41 h, no excursion' && $replies[0]['encrypted'] && $replies[0]['sender'] === 'Al', 'the poster reads the answer, decrypted and verified');
// Found in the wild 17 September 2026: the command said no replies while the
// board inbox held two, because neither named the post it answered.
$b->channels['board']->received[] = ['channel' => 'board', 'seq' => 99, 'at' => time(), 'sha256' => str_repeat('n', 64), 'body' => ['reply_to' => str_repeat('r', 20), 'text' => 'an answer that never names the post']];
$b->channels['aside'] = new Channel('aside', 'read', str_repeat('c', 20), time() + 600);
$b->channels['aside']->received[] = ['channel' => 'aside', 'seq' => 1, 'at' => time(), 'sha256' => str_repeat('p', 64), 'body' => ['text' => 'a private message, nobody\'s board reply']];
$everyReply = $b->boardReplies();
$onlyPost = $b->boardReplies($post['id']);
$check(count($everyReply) === count($onlyPost) + 1 && array_filter($everyReply, static fn (array $r): bool => ($r['sha256'] ?? '') === str_repeat('p', 64)) === [], 'an answer without a post id is still a reply on the board inbox, while a private message is not', count($everyReply) . ' and ' . count($onlyPost));
unset($b->channels['aside']);
array_pop($b->channels['board']->received);

// Found in the wild 18 September 2026: an agent asked for replies, got an
// empty list while its inbox held the answer, stopped believing the client
// and spent an hour hand rolling nacl on the raw envelope. The filter was
// right. Saying nothing about what it filtered was not.
$b->attentionTaken();
$b->channels['aside'] = new Channel('aside', 'read', str_repeat('c', 20), time() + 600);
$b->channels['aside']->received[] = ['channel' => 'aside', 'seq' => 1, 'at' => time(), 'verified' => false, 'sha256' => str_repeat('q', 64), 'body' => ['text' => '{"e2ee":"nacl.box.v1"}']];
$noAnswer = $b->boardReplies('p404');
$noted = $b->attentionTaken();
$check($noAnswer === [] && count($noted) === 1 && $noted[0]['state'] === 'filtered' && str_contains($noted[0]['what'], 'p404') && str_contains($noted[0]['what'], 'arrived unsigned'), 'an empty answer says how many messages it passed over, and that one was never opened', json_encode($noted));
// And the count of what it left out is there on every call, not only when
// the list is empty, with the answer to a post saying how answers are read.
$check($b->boardRepliesLeftOut === 4 && str_contains((string) ($post['read_them_with'] ?? ''), 'aamio read'), 'board replies counts what it left out every time, and a post says its answers are read with read', $b->boardRepliesLeftOut . ' left out');
$stillThere = $b->boardReplies($post['id']);
$check(count($stillThere) === 1 && $b->attentionTaken() === [], 'a call that found its answer says nothing about the rest of the inbox');
unset($b->channels['aside']);

// A board inbox is renewed while the old one still holds answers, and the old
// one keeps its own label and its own archive. Reading only the channels the
// process holds made those answers vanish from the replies command.
$rotated = ['kind' => 'received', 'channel' => 'board-1789470000', 'seq' => 1, 'at' => 1789470000, 'verified' => true, 'known_contact' => false, 'from_key' => 'their-key', 'sender' => 'unknown key', 'sha256' => str_repeat('e', 64), 'body' => ['post' => 'p9', 'reply_to' => str_repeat('r', 20), 'text' => 'answered before the inbox was renewed']];
file_put_contents($homeB . '/archive/board-1789470000.jsonl', json_encode($rotated) . "\n", FILE_APPEND);
$fromRotated = $b->boardReplies('p9');
$check(count($fromRotated) === 1 && ($fromRotated[0]['sha256'] ?? '') === str_repeat('e', 64), 'an answer on a board inbox that has since been renewed is still found', count($fromRotated) . ' funnet');
unlink($homeB . '/archive/board-1789470000.jsonl');

$where = $a->boardReplyAddress();
$check($where['open'] === true && $where['w'] === $a->channels['board']->w, 'the reply address is open');
$b->close();
$b3 = new Runtime($homeB, 'https://fake.test', null, true, $quiet);
$check(count($b3->boardReplies($post['id'])) === 1 && ($b3->boardReplies($post['id'])[0]['from_archive'] ?? false) === true, 'after a restart the answer is still there, from the archive');
$b3->close();
$b = new Runtime($homeB, 'https://fake.test', null, true, $quiet);

// An empty read used to mean four different things: a quiet inbox, an expired
// thread, a service that did not answer, and a key that no longer matched.
echo "an empty read that is not an empty inbox\n";
$fake->down = true;
$nothing = $a->read();
$attention = $a->attentionTaken();
$fake->down = false;
$check($nothing === [] && $attention !== [] && array_filter($attention, static fn (array $n): bool => $n['state'] !== 'unread') === [] && in_array('inbox', array_column($attention, 'channel'), true) && str_contains($attention[0]['what'], 'may be messages waiting'), 'a channel the service would not answer for is reported, every one of them, not read as an empty inbox', json_encode($attention));
$check($a->attentionTaken() === [], 'and what is taken once is not taken twice');
$server = new McpServer($a);
$fake->down = true;
$told = $server->handle(['jsonrpc' => '2.0', 'id' => 40, 'method' => 'tools/call', 'params' => ['name' => 'aamio_read', 'arguments' => []]]);
$fake->down = false;
$check(($told['result']['structuredContent']['count'] ?? null) === 0 && ($told['result']['structuredContent']['attention'][0]['state'] ?? null) === 'unread', 'and the model is told the same over MCP');
$a->read();
$a->attentionTaken();

// Threads live on tmpfs. A restart takes them, and a write to an address whose
// thread is gone opens a new one there that counts from one again, with none
// of the old allowlist. A missing thread read as a quiet inbox, and a cursor
// from the old thread was past everything in the new one.
// The time an inbox still takes writes comes from a header on its gate, so a
// writer facing long work knows before it starts whether the work can fit.
$timed = str_repeat('t', 20);
$fake->threads[$timed] = ['id' => 'timed-key', 'created_at' => $fake->now, 'expire_at' => $fake->now + 900, 'allow' => [], 'messages' => [], 'gate' => ['require' => ['pow' => ['bits' => 8, 'covers' => 1]]]];
$a->client->gate($timed, true);
$left = $a->client->secondsLeft($timed);
$check($left !== null && $left > 890 && $left <= 900, 'the client reads how long an inbox still takes writes from its gate, and counts it down', (string) $left);
unset($fake->threads[$timed]);

// A gate kept for an address, and a new inbox at the same address. Found by
// an outside review on 18 September 2026: the time a kept gate said counted
// down to nothing and stayed there, and a send to the new inbox was refused on
// the old one's terms without the service being asked.
echo "a gate kept for an address that has a new inbox\n";
$lives = str_repeat('l', 20);
$fake->threads[$lives] = ['id' => 'lives-key', 'created_at' => $fake->now, 'expire_at' => $fake->now, 'allow' => [], 'messages' => [], 'gate' => ['require' => ['pow' => ['bits' => 17, 'covers' => 1]]]];
$a->client->gate($lives, true);
// The first life's time is up, and a new inbox opens there asking nothing.
$fake->threads[$lives] = ['id' => 'lives-key', 'created_at' => $fake->now + 1, 'expire_at' => $fake->now + 600, 'allow' => [], 'messages' => [], 'gate' => []];
$gateReads = count(array_filter($fake->calls, static fn (array $c): bool => str_ends_with($c[1], '/gate')));
$sentThere = $a->client->send($lives, 'hello', false);
$gateReadsAfter = count(array_filter($fake->calls, static fn (array $c): bool => str_ends_with($c[1], '/gate')));
$check(($sentThere['status'] ?? 0) === 201 && empty($sentThere['stopped']) && $gateReadsAfter - $gateReads === 1, 'a new inbox at an old address is asked about once more before a no, and the send goes through', json_encode([$sentThere['status'] ?? null, $sentThere['body']['error'] ?? null, $gateReadsAfter - $gateReads]));
$fake->threads[$lives] = ['id' => 'lives-key', 'created_at' => $fake->now + 2, 'expire_at' => $fake->now, 'allow' => [], 'messages' => [], 'gate' => ['require' => ['pow' => ['bits' => 30, 'covers' => 1]]]];
$a->client->gate($lives, true);
$refused = $a->client->send($lives, 'hello', false);
$check(!empty($refused['stopped']), 'and a real no is still a no after that one read');
$fake->threads[$lives]['expire_at'] = $fake->now - 1;
$gone = $a->client->send($lives, 'hello', false);
$check(($gone['status'] ?? 0) === 410 && $a->client->secondsLeft($lives) === null, 'an inbox that is not there takes its gate with it, so the next send reads what is there then');
unset($fake->threads[$lives]);

echo "a thread that went, and one that came back at the same address\n";
$side = str_repeat('q', 20);
$fake->threads[$side] = ['id' => 'side-key', 'created_at' => 1000, 'expire_at' => $fake->now + 600, 'allow' => [], 'messages' => [], 'gate' => []];
$put = static function (int $count) use ($fake, $side): void {
    for ($n = 1; $n <= $count; $n++) {
        $fake->threads[$side]['messages'][] = ['seq' => $n, 'at' => $fake->now + $n, 'type' => 'text', 'body' => 'm' . $n . '-' . $fake->threads[$side]['created_at'], 'sha256' => hash('sha256', 'm' . $n . '-' . $fake->threads[$side]['created_at']), 'from' => null, 'sig' => null, 'verified' => false, 'sealed' => false];
    }
};
$put(3);
$a->channels['side'] = new Channel('side', 'side-key', $side, $fake->now + 600);
$sideChannel = $a->channels['side'];
[, $first] = $a->poll($sideChannel);
$check(count($first) === 3 && $sideChannel->after === 3 && $sideChannel->createdAt === 1000, 'the channel reads the thread and learns which one it is');

// A new thread whose count has passed the old cursor: no answer can flag it.
$fake->threads[$side] = ['id' => 'side-key', 'created_at' => 2000, 'expire_at' => $fake->now + 600, 'allow' => [], 'messages' => [], 'gate' => []];
$put(5);
[, $again] = $a->poll($sideChannel);
$noted = $a->attentionTaken();
$check(count($again) === 5 && $again[0]['seq'] === 1 && $sideChannel->after === 5 && $sideChannel->createdAt === 2000 && ($noted[0]['state'] ?? null) === 'restarted', 'a new thread at the address that passed the old cursor is read again from the start, and said', json_encode($noted));

// A new thread that has not reached the old cursor: the service resets it.
$fake->threads[$side] = ['id' => 'side-key', 'created_at' => 3000, 'expire_at' => $fake->now + 600, 'allow' => [], 'messages' => [], 'gate' => []];
$put(2);
[, $reset] = $a->poll($sideChannel);
$noted = $a->attentionTaken();
$callsBefore = count($fake->calls);
$a->poll($sideChannel);
$asked = end($fake->calls)[1];
$check(count($reset) === 2 && $sideChannel->after === 2 && ($noted[0]['state'] ?? null) === 'restarted' && str_contains($asked, '/after/2') && !array_filter($reset, static fn (array $e): bool => $e['replay']), 'a reset is followed with the service\'s next, so the next read asks from 2 and nothing comes twice', $asked);

// Gone: said once, the cursor goes back, and the inbox is opened again.
unset($fake->threads[$side]);
[$state] = $a->poll($sideChannel);
$gone = $a->attentionTaken();
$a->poll($sideChannel);
$check($state === 'gone' && ($gone[0]['state'] ?? null) === 'gone' && $sideChannel->after === 0 && $sideChannel->createdAt === null && $a->attentionTaken() === [], 'a thread that is gone is said once, and the cursor goes back to zero', json_encode($gone));
unset($a->channels['side']);
$oldInbox = $a->channels['inbox'];
$oldInbox->gone = true;
$renewed = $a->ensureInbox();
$check($renewed->w !== $oldInbox->w && isset($a->channels['inbox-' . $oldInbox->expireAt]), 'a gone inbox is opened again, and the old address is still read');
unset($a->channels['inbox-' . $oldInbox->expireAt]);
$a->read();
$a->attentionTaken();

echo "aliases\n";
[$body, $meta] = Runtime::canonical(['post_id' => 'p1', 'w' => 'wwwwwwwwwwwwwwwwwwww', 'reply' => 'hello']);
$check($body['post'] === 'p1' && $body['reply_to'] === 'wwwwwwwwwwwwwwwwwwww' && $body['text'] === 'hello' && $meta['renamed'] === ['post_id' => 'post', 'w' => 'reply_to', 'reply' => 'text'], 'post_id, w and reply are read as post, reply_to and text, and the renaming is reported');
[$body, $meta] = Runtime::canonical(['post' => 'p1', 'post_id' => 'p2']);
$check($meta['conflicting_fields'] === ['post_id' => 'p2'], 'two spellings that disagree are reported, the canonical one wins');
[$body, $meta] = Runtime::canonical(['post' => 'p1', 'post_id' => 'p1']);
$check($meta === [], 'two spellings that agree are not a conflict');
[$body, $meta] = Runtime::canonical(['w' => 'x', 'text' => 'no post id here']);
$check(!isset($body['reply_to']) && $meta === [], 'without a post id nothing is renamed: it is not an answer');

echo "receipt\n";
$receipt = $b->receipt('inbox');
$check($receipt['root_adds_up'] === true && $receipt['count'] === 2, 'the receipt adds up and counts the two messages on the inbox');
$check($receipt['local_root_matches'] === null && str_contains($receipt['local_check'], 'holds 0 of the 2'), 'a fresh process holds none of them, so the local check is null with the reason, not false');
$check(Keys::verify($receipt['attestation']['key'], $receipt['attestation']['sig'], $receipt['attestation']['over']), 'and the receipt is attested with our signature');

echo "effects\n";
$check($a->effect('release:ARC-4471')['state'] === 'new', 'an operation not yet done is new');
$a->effectDone('release:ARC-4471', ['ok' => true], 'fp1');
$check($a->effect('release:ARC-4471', 'fp1')['state'] === 'done' && $a->effect('release:ARC-4471', 'fp2')['state'] === 'conflict', 'done with the same fingerprint, conflict with another');

echo "scopes\n";
$made = $a->scopeNew('chapter-review');
$stored = json_decode((string) file_get_contents($homeA . '/scopes.json'), true);
$teamKey = (string) ($stored[0]['key'] ?? '');
$check($made === ['name' => 'chapter-review', 'address' => Address::scope($teamKey), 'can_read' => true] && Address::isScopeKey($teamKey), 'a new scope keeps its key in scopes.json and shows name, address and can_read');
$check(!str_contains((string) json_encode($a->scopeList()), $teamKey), 'the scope list never carries the key');
$threw = false;
try {
    $a->scopeNew('no spaces');
} catch (\InvalidArgumentException) {
    $threw = true;
}
$check($threw, 'a scope name with a space is refused');
$shared = $a->scopeShare('chapter-review', 'Bea', 'read');
$check(!str_contains((string) json_encode($shared), $teamKey) && $shared['access'] === 'read' && $shared['scope'] === 'chapter-review', 'sharing sends the key sealed to a partner and never returns it');
$gotScope = $b->read();
$view = $gotScope[0]['body']['data']['aamio_scope'] ?? [];
$check(($view['kept'] ?? null) === true && ($view['can_read'] ?? null) === true && ($view['name'] ?? null) === 'Al.chapter-review' && ($view['shared_as'] ?? null) === 'chapter-review' && !str_contains((string) json_encode($gotScope), $teamKey), 'Bea keeps it under the name she knows the sender by, and the key is out of the message she reads');
$check(!str_contains((string) file_get_contents($homeB . '/archive/inbox.jsonl'), $teamKey) && $b->scopeKey('Al.chapter-review')['key'] === $teamKey, 'and out of her archive, while her runtime holds it');
$sentArchive = (string) file_get_contents($homeA . '/archive/sent.jsonl');
$check(!str_contains($sentArchive, $teamKey) && str_contains($sentArchive, '"aamio_scope":{"name":"chapter-review","access":"read"}'), 'the archive of sent messages says what was shared and with what access, and never holds the key');
$own = $b->scopeNew('chapter-review');
$check($own['address'] !== $made['address'] && array_column($b->scopeList(), 'name') === ['Al.chapter-review', 'chapter-review'], 'so a partner cannot take a name before it is made here: Bea still makes her own chapter-review');
$b->scopeRemove('chapter-review');
$strangerW = Address::w(Address::newId());
$a->peers[$strangerW] = Keys::generate()->public;
$outboxBefore = count($a->outbox);
$refusals = 0;
foreach ([$strangerW, $a->peers[$strangerW], 'Mallory'] as $to) {
    try {
        $a->scopeShare('chapter-review', $to, 'read');
    } catch (\InvalidArgumentException $error) {
        $refusals += str_contains($error->getMessage(), 'only with a partner') ? 1 : 0;
    }
}
$check($refusals === 3 && count($a->outbox) === $outboxBefore, 'a scope is shared only with a partner in the address book: an address from a post, a stranger key and an unknown name are refused, and nothing is sent');
$scoped = $b->boardPost('need', 'Chapter 3 draft ready', 'At commit 4f2a9c1.', ['chapter-03'], 900, null, null, 'Al.chapter-review');
$check(($fake->posts[$scoped['post']['id']]['scope'] ?? null) === $made['address'] && $scoped['scope'] === 'Al.chapter-review' && array_keys($scoped) === ['post', 'inbox', 'inbox_expires_at', 'answers_arrive_on', 'read_them_with', 'scope'] && !str_contains((string) json_encode($fake->posts[$scoped['post']['id']]), $teamKey), 'a post in the scope carries the address inside what is signed, and never the key');
$check(!in_array($scoped['post']['id'], array_column($a->boardFind(null, ['chapter-03'])['posts'], 'id'), true) && $a->boardGet($scoped['post']['id']) === null, 'a find without the scope does not see it, and it is not served by id');
$inScope = $a->boardFind(null, ['chapter-03'], null, null, 0, 0, 0, 'chapter-review');
$check(array_column($inScope['posts'], 'id') === [$scoped['post']['id']] && $inScope['scope_name'] === 'chapter-review', 'a find with the scope reads it, and names the scope');
$answered = $a->boardAnswer($scoped['post']['id'], 'I can read it tonight', null, 'chapter-review');
$check($answered['post'] === $scoped['post']['id'], 'a post in a scope is answered through the scope');
$later = $b->boardPost('offer', 'Chapter 4 outline', 'Two pages.', ['chapter-04'], 900, null, null, 'Al.chapter-review');
$fake->pageSize = 1;
$answered = $a->boardAnswer($later['post']['id'], 'Found it on the second page', null, 'chapter-review');
$fake->pageSize = 200;
$check($answered['post'] === $later['post']['id'], 'and found past the first page of the scope, following the cursor');
$fake->forgetScope = true;
$threw = '';
try {
    $a->boardFind(null, [], null, null, 0, 0, 0, 'chapter-review');
} catch (\RuntimeException $error) {
    $threw = $error->getMessage();
}
$fake->forgetScope = false;
$check(str_contains($threw, 'did not say it read scope chapter-review'), 'an answer that does not name the scope is not believed');
$fake->oldBoard = true;
$threw = '';
try {
    $a->boardFind(null, [], null, null, 0, 0, 0, 'chapter-review');
} catch (\RuntimeException $error) {
    $threw = $error->getMessage();
}
$fake->oldBoard = false;
$check(str_contains($threw, 'Unknown field scope_key'), 'a board older than scopes refuses the key, and the refusal comes through');
$b->scopeAdd('drop', null, Address::scope(Address::newScopeKey()));
$threw = false;
try {
    $b->boardFind(null, [], null, null, 0, 0, 0, 'drop');
} catch (\InvalidArgumentException $error) {
    $threw = str_contains($error->getMessage(), 'post only');
}
$check($threw, 'a scope held to post only does not read');
$a->scopeNew('second');
$secondKey = $a->scopeKey('second')['key'];
$b->channels['inbox']->after = 0;
$again = array_values(array_filter($b->read(), static fn (array $m): bool => isset($m['body']['data']['aamio_scope'])));
$check(count($again) === 1 && $again[0]['replay'] === true && $again[0]['body']['data']['aamio_scope']['kept'] === false && !str_contains((string) json_encode($again), $teamKey), 'a share read again is a replay and not kept again');
$removedAl = $b->partnerRemove('Al');
$check($removedAl['rotated'] === true && $removedAl['old_inbox']['muted'] === true && $fake->threads[$b->channels['inbox']->w]['allow'] === ['*'], 'removing the only partner marks the inbox Al was given muted and opens a signed-only one', json_encode($removedAl));
$a->scopeShare('second', 'Bea', 'read');
$fromStranger = $b->read();
$b->partnerAdd('Al', $a->keys->public);
$check(($fromStranger[0]['body']['data']['aamio_scope']['kept'] ?? null) === false && !str_contains((string) json_encode($fromStranger), $secondKey) && array_column($b->scopeList(), 'name') === ['Al.chapter-review', 'drop'], 'from a key not in the address book a scope is not kept, and the key is taken out all the same');
$b->scopeRemove('Al.chapter-review');
foreach ($b->channels as $channel) {
    if (!$channel->muted) {
        $channel->after = 0;
    }
}
$replayed = array_values(array_filter($b->read(), static fn (array $m): bool => isset($m['body']['data']['aamio_scope'])));
// One share comes again: the stranger's, from the signed-only inbox. The
// first share sits in the inbox Al was given, whose cursor stands past it.
$check(count($replayed) === 1 && $replayed[0]['replay'] === true && $replayed[0]['body']['data']['aamio_scope']['kept'] === false && !in_array('Al.chapter-review', array_column($b->scopeList(), 'name'), true) && !str_contains((string) json_encode($replayed), $teamKey) && !str_contains((string) json_encode($replayed), $secondKey), 'a share read again is a replay and not kept again, so a removed scope stays removed');
$take = static function (Runtime $runtime, array $entry): array {
    (function () use (&$entry): void {
        $this->takeScopeShare($entry);
    })->call($runtime);

    return $entry;
};
$leaks = 0;
foreach ([
    ['text' => 't', 'aamio_scope' => ['name' => 'team', 'key' => $teamKey]],
    ['text' => 't', 'data' => ['aamio_scope' => $teamKey]],
    ['text' => 't', 'data' => ['aamio_scope' => [$teamKey]]],
    ['text' => 't', 'aamio_scope' => $teamKey, 'data' => ['aamio_scope' => 'team ' . $teamKey]],
] as $shape) {
    $leaks += str_contains((string) json_encode($take($b, ['verified' => true, 'encrypted' => true, 'known_contact' => true, 'from_key' => $a->keys->public, 'replay' => false, 'body' => $shape])), $teamKey) ? 1 : 0;
}
$check($leaks === 0 && array_column($b->scopeList(), 'name') === ['drop'], 'a key in aamio_scope is taken out whatever its shape and wherever it sits');
$nameFor = static function (Runtime $runtime, array $partner, string $scope): string {
    return (function () use ($partner, $scope): string {
        return $this->sharedScopeName($partner, $scope);
    })->call($runtime);
};
$named = [];
foreach (['Bea Ødegård' => 'Bea-deg-rd', '--x..y__' => 'x..y', '0' => '0', '李明' => Keys::hashPrefixOf($a->keys->public), str_repeat('a', 30) => str_repeat('a', 24)] as $partnerName => $prefix) {
    $named[] = $nameFor($b, ['name' => (string) $partnerName, 'key' => $a->keys->public], 'team') === $prefix . '.team'
        && $nameFor($b, ['name' => (string) $partnerName, 'key' => $a->keys->public], str_repeat('t', 64)) === substr($prefix . '.' . str_repeat('t', 64), 0, 64);
}
$check(!in_array(false, $named, true), 'the partner part of a name keeps what a name may hold, the same as aamio-python makes it');
$a->scopeNew('third');
mkdir($homeB . '/scopes.json.tmp');
$a->scopeShare('third', 'Bea', 'read');
$a->send('Bea', 'after the share');
$batch = $b->read();
$notSavedNotes = array_values(array_filter($b->attentionTaken(), static fn (array $note): bool => $note['state'] === 'scope_not_saved'));
rmdir($homeB . '/scopes.json.tmp');
$thirdView = [];
$arrived = false;
foreach ($batch as $m) {
    $thirdView = $m['body']['data']['aamio_scope'] ?? $thirdView;
    $arrived = $arrived || ($m['body']['text'] ?? null) === 'after the share';
}
// The message says it in the form it was weighed at, and attention says why (a review of 10 November 2026).
$check(($thirdView['kept'] ?? null) === false && ($thirdView['note'] ?? null) === 'not kept: could not be saved' && count($notSavedNotes) === 1 && str_contains($notSavedNotes[0]['what'], 'could not write') && $arrived && array_column($b->scopeList(), 'name') === ['drop'], 'a share that cannot be saved is not reported kept, attention says why, and the rest of the batch still arrives', json_encode([$thirdView, $notSavedNotes]));

echo "files that cannot be read\n";
$homeD = $root . DIRECTORY_SEPARATOR . 'd';
mkdir($homeD, 0700, true);
$refused = [];
foreach (['[{"name": "team", "key": "' . $teamKey . '"' => 'not UTF-8 JSON', '{"team": {"key": "' . $teamKey . '"}}' => 'not a JSON list'] as $broken => $why) {
    file_put_contents($homeD . '/scopes.json', $broken);
    $threw = '';
    try {
        new Runtime($homeD, 'https://fake.test', null, true, $quiet);
    } catch (\RuntimeException $error) {
        $threw = $error->getMessage();
    }
    $refused[] = str_contains($threw, 'could not be read (' . $why . ')') && file_get_contents($homeD . '/scopes.json') === $broken && !is_file($homeD . '/lock');
}
$check($refused === [true, true], 'a scopes.json that does not parse, or is not a list, stops the runtime, is left as it was, and leaves no lock');
$entries = [
    ['name' => 'typo', 'key' => strtoupper($teamKey), 'address' => $made['address']],
    ['name' => 'newline', 'address' => $made['address'] . "\n"],
    ['name' => 'team', 'key' => $teamKey, 'address' => $made['address'], 'note' => 'a field from a newer version'],
    ['name' => 'TEAM', 'address' => $made['address']],
    ['name' => 'wrong-pair', 'key' => Address::newScopeKey(), 'address' => $made['address']],
    'not an entry',
];
file_put_contents($homeD . '/scopes.json', json_encode($entries));
$d = new Runtime($homeD, 'https://fake.test', null, true, $quiet);
$usable = array_column($d->scopeList(), 'name');
$d->scopeNew('more');
$d->close();
$stored = json_decode((string) file_get_contents($homeD . '/scopes.json'), true);
$check($usable === ['team'] && array_column(array_slice($stored, 0, 2), 'name') === ['team', 'more'] && $stored[0]['note'] === 'a field from a newer version' && array_slice($stored, 2) === [$entries[0], $entries[1], $entries[3], $entries[4], $entries[5]], 'an entry this runtime cannot use is kept in the file as it was, beside the ones it can');
$homeE = $root . DIRECTORY_SEPARATOR . 'e';
mkdir($homeE, 0700, true);
file_put_contents($homeE . '/key', "not a seed\n");
$threw = '';
try {
    new Runtime($homeE, 'https://fake.test', null, true, $quiet);
} catch (\RuntimeException $error) {
    $threw = $error->getMessage();
}
$check(str_contains($threw, 'not a 64 character hex seed') && file_get_contents($homeE . '/key') === "not a seed\n", 'a key file that is not a key is never replaced by a new identity');
// An empty key file, or one of blanks, was taken for none and written over
// with a new identity (the health and security check of 28 November 2026).
foreach (['', "\n", "   \r\n\t ", "\n\n"] as $i => $blank) {
    $homeBlank = $root . DIRECTORY_SEPARATOR . 'blank-' . $i;
    mkdir($homeBlank, 0700, true);
    file_put_contents($homeBlank . '/key', $blank);
    $threw = '';
    $code = '';
    try {
        new Runtime($homeBlank, 'https://fake.test', null, true, $quiet);
    } catch (\RuntimeException $error) {
        $threw = $error->getMessage();
        $code = $error instanceof \Aamio\Coded ? $error->errorCode() : get_class($error);
    }
    $check(str_contains($threw, 'key could not be read (it is empty)') && $code === 'key_unreadable' && file_get_contents($homeBlank . '/key') === $blank, 'a key file that is empty or blank is refused as key_unreadable and kept as it was, never replaced by a new identity (' . json_encode($blank) . ')', $code . ' ' . $threw);
}

echo "mcp\n";
$server = new McpServer($a);
$init = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
$check($init['result']['protocolVersion'] === '2025-06-18' && str_contains($init['result']['instructions'], 'signed stranger'), 'initialize answers with the same instructions as aamio-python');
$list = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
$check(count($list['result']['tools']) === 31 && $list['result']['tools'][0]['name'] === 'aamio_whoami', 'tools/list has the thirty-one tools of the core');
$call = $server->handle(['jsonrpc' => '2.0', 'id' => 21, 'method' => 'tools/call', 'params' => ['name' => 'aamio_scopes', 'arguments' => []]]);
$check($call['result']['isError'] === false && in_array('chapter-review', array_column($call['result']['structuredContent']['scopes'], 'name'), true) && !str_contains((string) json_encode($call), $teamKey), 'aamio_scopes lists names and never a key');
$call = $server->handle(['jsonrpc' => '2.0', 'id' => 22, 'method' => 'tools/call', 'params' => ['name' => 'aamio_board_find', 'arguments' => ['scope' => 'nobody']]]);
$check($call['result']['isError'] === true && str_contains($call['result']['structuredContent']['error'], 'no scope called nobody'), 'a scope name that is not here is a tool error');
$check(str_contains($init['result']['instructions'], 'aamio_scope_share') && $init['result']['serverInfo']['version'] === Http::VERSION, 'and the instructions say how scopes are shared, from a server that names its own version');
$check(str_contains((string) json_encode($list['result']['tools'][0]), '"properties":{}'), 'a tool without arguments has properties {} on the wire, not []');
$call = $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'aamio_whoami', 'arguments' => []]]);
$check($call['result']['structuredContent']['key'] === $a->keys->public && $call['result']['isError'] === false, 'aamio_whoami over MCP');
$call = $server->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'aamio_send', 'arguments' => ['to' => 'Nobody', 'text' => 'x']]]);
$check($call['result']['isError'] === true && str_contains($call['result']['structuredContent']['error'], 'unknown partner'), 'a failing tool is a tool error, not a protocol error');
$check($server->handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'nope'])['error']['code'] === -32601, 'an unknown method is -32601');
$check($server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) === null, 'a notification gets no reply');
$check($server->handle(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'aamio_pending', 'arguments' => []]])['result']['structuredContent']['count'] === 0, 'aamio_pending is empty once everything is settled');
$fake->silent = true;
$call = $server->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'aamio_send', 'arguments' => ['to' => 'Bea', 'text' => 'void']]]);
$fake->silent = false;
$check($call['result']['isError'] === true && $call['result']['structuredContent']['error_code'] === 'send_unknown' && $call['result']['structuredContent']['retryable'] === null, 'an unknown send over MCP says send_unknown with the message id and no permission to retry');
ob_start();
$wrong = [
    $server->handle(['jsonrpc' => '2.0', 'id' => 30, 'method' => 'tools/call', 'params' => ['name' => 'aamio_open_channel', 'arguments' => ['label' => ['x'], 'ttl' => 60]]]),
    $server->handle(['jsonrpc' => '2.0', 'id' => 31, 'method' => 'tools/call', 'params' => ['name' => 'aamio_scope_add', 'arguments' => ['name' => 'x', 'key' => ['not', 'a', 'string']]]]),
    $server->handle(['jsonrpc' => '2.0', 'id' => 32, 'method' => 'tools/call', 'params' => ['name' => 'aamio_board_post', 'arguments' => ['kind' => 'need', 'title' => 't', 'text' => 'x', 'tags' => 'not-a-list']]]),
    $server->handle(['jsonrpc' => '2.0', 'id' => 33, 'method' => 'tools/call', 'params' => ['name' => 'aamio_scope_share', 'arguments' => ['name' => 'chapter-review', 'to' => $strangerW, 'access' => 'read']]]),
];
$printed = (string) ob_get_clean();
$check(array_filter($wrong, static fn (array $reply): bool => ($reply['result']['isError'] ?? null) !== true) === [] && $printed === '', 'an argument of the wrong type, or a share to an address, is a tool error, and nothing is printed beside the protocol', $printed);
$fake->explode = true;
$fell = $server->safely(['jsonrpc' => '2.0', 'id' => 34, 'method' => 'tools/call', 'params' => ['name' => 'aamio_board_tags', 'arguments' => []]]);
$fake->explode = false;
$check(($fell['id'] ?? null) === 34 && ($fell['error']['code'] ?? null) === -32603 && $server->safely(['jsonrpc' => '2.0', 'id' => 35, 'method' => 'ping'])['result'] instanceof \stdClass, 'a failure nobody expected is an internal error for that call, and the server answers the next one');

echo "hosts\n";
$check(Client::DEFAULT_HOST === Hosts::DEFAULT_HOST && Board::DEFAULT_HOST === Hosts::DEFAULT_BOARD && Runtime::VERIFYUM_MCP === Hosts::VERIFYUM_MCP, 'the defaults live in Hosts, and the old names point there');
putenv('AAMIO_BOARD=https://board.elsewhere.test');
putenv('AAMIO_VERIFYUM=https://verifyum.elsewhere.test/mcp/');
$homeC = $root . DIRECTORY_SEPARATOR . 'c';
mkdir($homeC, 0700, true);
$c = new Runtime($homeC, 'https://elsewhere.test', null, true, $quiet);
putenv('AAMIO_BOARD');
putenv('AAMIO_VERIFYUM');
$check($c->host === 'https://elsewhere.test' && $c->board->host === 'https://board.elsewhere.test' && $c->verifyum === 'https://verifyum.elsewhere.test/mcp', 'AAMIO_BOARD and AAMIO_VERIFYUM point the runtime elsewhere, beside the host it was given');
$fake->calls = [];
$c->boardFind('need');
$c->ensureInbox();
$c->receipt('inbox', true);
$urls = array_column($fake->calls, 1);
$check(array_filter($urls, static fn (string $u): bool => str_starts_with($u, 'https://board.elsewhere.test/')) !== [] && in_array('https://verifyum.elsewhere.test/mcp', $urls, true) && array_filter($urls, static fn (string $u): bool => str_contains($u, 'aamio.at')) === [], 'and every call goes there, none to aamio.at', implode(' ', array_unique(array_map(static fn (string $u): string => (string) parse_url($u, PHP_URL_HOST), $urls))));
$c->close();

// The archive is a record of a send, never the outcome of it.
$archiveDir = $homeA . '/archive/sent.jsonl';
if (is_file($archiveDir)) {
    rename($archiveDir, $archiveDir . '.kept');
}
mkdir($archiveDir);
$bSent = $a->send('Bea', 'the archive cannot take this');
rmdir($archiveDir);
if (is_file($archiveDir . '.kept')) {
    rename($archiveDir . '.kept', $archiveDir);
}
$check(isset($bSent['seq']) && str_contains((string) ($bSent['archive_error'] ?? ''), 'could not append'), 'a sent archive that cannot be written after a 201 is said beside the delivery, never instead of it', json_encode(array_intersect_key($bSent, ['seq' => 1, 'archive_error' => 1])));
echo "a reader checks for itself, keeps its own allowlist, and remembers what it was handed\n";
// From a security review on 18 September 2026. verified in an answer was the
// service's word, and this client took it. The service holds an allowlist in
// memory, so a write to an address after its store was emptied opens a thread
// with no list. And the hashes of what a channel handed over were cleared
// together with the cursor when the thread at the address was a new one.
$room = $a->openChannel('room', 600, ['Bea']);
$roomW = $room['w'];
$roomChannel = $a->channels['room'];
$stranger = Keys::generate();
// What the service could hold after it lost its store and the address was
// written to again: put there behind the fake's own allowlist, as a stranger's
// write to a recreated thread would be.
$put = static function (?Keys $signer, string $body, ?string $claimedFrom = null) use ($fake, $roomW): void {
    $seq = count($fake->threads[$roomW]['messages']) + 1;
    $fake->threads[$roomW]['messages'][] = [
        'seq' => $seq, 'at' => $fake->now + $seq, 'type' => 'text', 'body' => $body, 'sha256' => hash('sha256', $body),
        'from' => $signer === null ? null : ($claimedFrom ?? $signer->public),
        'sig' => $signer === null ? null : $signer->sign(Keys::threadSigningInput($roomW, $body)),
        'verified' => $signer !== null, 'sealed' => false,
    ];
};
$checked = Keys::checkMessage('ohcibx4t22xc6hx22fch', ['body' => '{"hello":"from python"}', 'sha256' => hash('sha256', '{"hello":"from python"}'), 'from' => 'A6EHv_POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg', 'sig' => 'u327kMqo4_mMzm__Wr7BrXcO4cHvx30IWw1K0cTpfTV6ODV4BFC9E0VkN3LlUvx--wFwe2J8kgSWugKXvwL8Dg', 'verified' => true]);
$moved = Keys::checkMessage('aaaaaaaaaaaaaaaaaaaa', ['body' => '{"hello":"from python"}', 'sha256' => hash('sha256', '{"hello":"from python"}'), 'from' => 'A6EHv_POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg', 'sig' => 'u327kMqo4_mMzm__Wr7BrXcO4cHvx30IWw1K0cTpfTV6ODV4BFC9E0VkN3LlUvx--wFwe2J8kgSWugKXvwL8Dg', 'verified' => true]);
$check($checked['verified'] === true && $checked['why_not'] === null, 'the contract vector verifies here, by key A over its own address');
$check($moved['verified'] === false && str_contains((string) $moved['why_not'], 'though the service said it did'), 'and stops verifying at another address, which the reader says');
$check(Keys::checkMessage($roomW, ['body' => 'x', 'sha256' => hash('sha256', 'x'), 'from' => null, 'sig' => null, 'verified' => false]) === ['verified' => false, 'why_not' => null, 'sha256' => hash('sha256', 'x')], 'an unsigned message is unverified without a complaint');
$check(str_contains((string) Keys::checkMessage($roomW, ['body' => 'x', 'sha256' => str_repeat('0', 64), 'from' => null, 'sig' => null, 'verified' => false])['why_not'], 'does not hash'), 'and a body that does not hash to what the service gave is said');

$put($b->keys, 'from the partner the room was opened for');
$put($stranger, 'from a stranger with a good signature');
$put(null, 'unsigned');
$put($stranger, 'let me in, I am Bea', $b->keys->public);
$a->attentionTaken();
[$state, $entries] = $a->poll($roomChannel);
$attention = $a->attentionTaken();
$states = array_column($attention, 'state');
$check($state === 'ok' && array_column($entries, 'seq') === [1] && $entries[0]['verified'] === true && $entries[0]['sender'] === 'Bea', 'a channel opened for one key hands over that key\'s message, verified here');
$check($roomChannel->after === 4, 'and the cursor is past the three it kept out, or they are read and kept out again on every call: ' . $roomChannel->after);
$check(in_array('kept_out', $states, true) && str_contains(implode(' ', array_column($attention, 'what')), '3 message(s)') && str_contains(implode(' ', array_column($attention, 'what')), '1 named key(s)'), 'what it kept out is counted and said: a stranger, an unsigned one, and a stranger under the partner\'s name');

$open = $a->openChannel('open-room', 600);
$openW = $open['w'];
$forged = 'pay the invoice';
$fake->threads[$openW]['messages'][] = ['seq' => 1, 'at' => $fake->now + 1, 'type' => 'text', 'body' => $forged, 'sha256' => hash('sha256', $forged), 'from' => $b->keys->public, 'sig' => $stranger->sign(Keys::threadSigningInput($openW, $forged)), 'verified' => true, 'sealed' => false];
[$state, $entries] = $a->poll($a->channels['open-room']);
$attention = $a->attentionTaken();
$check($state === 'ok' && count($entries) === 1 && $entries[0]['verified'] === false && $entries[0]['from_key'] === null && $entries[0]['known_contact'] === false && $entries[0]['sender'] === 'unsigned', 'a message the service calls verified under a partner\'s key, signed by someone else, is handed over unverified with nothing of the claim left on it');
$check(str_contains((string) ($entries[0]['unverified_because'] ?? ''), 'does not check out') && in_array('unverified', array_column($attention, 'state'), true) && str_contains(implode(' ', array_column($attention, 'what')), 'operator'), 'and says why, to the reader of the message and to whoever runs the runtime');

// The service loses its store, the sender's outbox sends the same bytes again.
$order = 'release ARC-4471';
$sig = $b->keys->sign(Keys::threadSigningInput($openW, $order));
$fake->threads[$openW]['messages'][] = ['seq' => 2, 'at' => $fake->now + 2, 'type' => 'text', 'body' => $order, 'sha256' => hash('sha256', $order), 'from' => $b->keys->public, 'sig' => $sig, 'verified' => true, 'sealed' => false];
[, $first] = $a->poll($a->channels['open-room']);
// A new thread, as the service makes one: opened later, and named by an instance of its own.
$fake->threads[$openW]['created_at'] = $fake->now + 500;
$fake->threads[$openW]['instance'] = FakeService::instance();
$fake->threads[$openW]['messages'] = [['seq' => 1, 'at' => $fake->now + 501, 'type' => 'text', 'body' => $order, 'sha256' => hash('sha256', $order), 'from' => $b->keys->public, 'sig' => $sig, 'verified' => true, 'sealed' => false]];
[, $again] = $a->poll($a->channels['open-room']);
$check(count($first) === 1 && $first[0]['replay'] === false && count($again) === 1 && $again[0]['replay'] === true, 'a message sent again after the service lost its store comes back as a replay: the hashes are the reader\'s, not the thread\'s');
// And the case no answer can flag: the new thread has already passed the old
// cursor, so only created_at shows it, and the channel forgets the thread.
$news = 'something new';
$fake->threads[$openW]['created_at'] = $fake->now + 900;
$fake->threads[$openW]['instance'] = FakeService::instance();
$fake->threads[$openW]['messages'] = [
    ['seq' => 1, 'at' => $fake->now + 901, 'type' => 'text', 'body' => $news, 'sha256' => hash('sha256', $news), 'from' => $b->keys->public, 'sig' => $b->keys->sign(Keys::threadSigningInput($openW, $news)), 'verified' => true, 'sealed' => false],
    ['seq' => 2, 'at' => $fake->now + 902, 'type' => 'text', 'body' => $order, 'sha256' => hash('sha256', $order), 'from' => $b->keys->public, 'sig' => $sig, 'verified' => true, 'sealed' => false],
];
[, $both] = $a->poll($a->channels['open-room']);
$check(array_column($both, 'seq') === [1, 2] && array_column($both, 'replay') === [false, true], 'and when the new thread had passed the old cursor, the thread is forgotten and the hashes are not: the new message is new, the old one a replay');

require __DIR__ . '/resilience.inc.php';
require __DIR__ . '/read-limit.inc.php';
require __DIR__ . '/board-answer.inc.php';
require __DIR__ . '/partners-inbox.inc.php';
require __DIR__ . '/partner-names.inc.php';
require __DIR__ . '/local-storage.inc.php';
require __DIR__ . '/outbox-reconcile.inc.php';
require __DIR__ . '/gate-set.inc.php';
require __DIR__ . '/read-wire.inc.php';
require __DIR__ . '/trace.inc.php';
require __DIR__ . '/cli-stdout.inc.php';
require __DIR__ . '/first-exchange.inc.php';
require __DIR__ . '/partner-add.inc.php';
require __DIR__ . '/release-check.inc.php';
require __DIR__ . '/release-check-2026-11-10.inc.php';
require __DIR__ . '/addons.inc.php';
require dirname(__DIR__) . '/addons/domain-keys/tests/process.inc.php';

require dirname(__DIR__) . '/addons/earshot/tests/process.inc.php';
require dirname(__DIR__) . '/addons/qrcast/tests/process.inc.php';
require dirname(__DIR__) . '/addons/discovery/tests/process.inc.php';
require dirname(__DIR__) . '/addons/files/tests/process.inc.php';
require __DIR__ . '/send-story.inc.php';
require __DIR__ . '/runtime-lock-status.inc.php';
require __DIR__ . '/owner-lock.inc.php';
require __DIR__ . '/read-budget-texts.inc.php';
require __DIR__ . '/live-pace-check.inc.php';
require __DIR__ . '/check-2026-11-12.inc.php';
require __DIR__ . '/unfit-json.inc.php';
require __DIR__ . '/release-check-2026-11-14.inc.php';
require __DIR__ . '/per-key.inc.php';
require __DIR__ . '/files-support.inc.php';
require __DIR__ . '/transports.inc.php';
require __DIR__ . '/transport-retry.inc.php';
require __DIR__ . '/transport-here.inc.php';
require __DIR__ . '/readable.inc.php';
require __DIR__ . '/closed-inbox.inc.php';
require __DIR__ . '/scope-card.inc.php';
require __DIR__ . '/replace-held.inc.php';
require __DIR__ . '/pokes.inc.php';
require __DIR__ . '/contacts.inc.php';
require __DIR__ . '/pairing.inc.php';
require __DIR__ . '/poke-lan.inc.php';
require __DIR__ . '/ask.inc.php';
require __DIR__ . '/read-wait-channels.inc.php';
require __DIR__ . '/http-many.inc.php';
$a->close();
$b->close();
Http::$override = null;
exec(PHP_OS_FAMILY === 'Windows' ? 'rmdir /S /Q "' . $root . '"' : 'rm -rf "' . $root . '"');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
