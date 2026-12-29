<?php

declare(strict_types=1);

// aamio ask: one question to an open model partner, asked as a key made for it, with nothing but aamio. Against the
// FakeService, with a partner written here that speaks the partner protocol as an aamio-ollama worker does: it greets
// the poke with its door, takes the sealed question there and answers under its id. PHP runs one thing at a time, so the
// partner takes its turn after each call the asker makes, as a worker would between the asker's reads. The same against
// the real worker, with aamio-python and the Node runtime asking too, is in code/php/tools/check-ask-across-clients.py.

use Aamio\Ask;
use Aamio\AskFailed;
use Aamio\Client;
use Aamio\Http;
use Aamio\Keys;

echo "\naamio ask\n";

/** A partner as an aamio-ollama worker in open mode: greets one poke and answers one question, with re as given. */
$askPartner = static function (FakeService $service, ?string $re = null, ?string $greetPost = null): object {
    return new class ($service, $re, $greetPost) {
        public Keys $keys;
        public Client $client;
        public array $door;
        public string $state = 'poke';
        public ?array $question = null;
        private bool $busy = false;

        public function __construct(public FakeService $service, private ?string $re, private ?string $greetPost)
        {
            $this->keys = Keys::generate();
            $this->client = new Client('https://aamio.at', $this->keys);
            // The door is opened on the service this partner is given, whatever stands in for Http now.
            $before = Http::$override;
            Http::$override = $service;
            $this->door = $this->client->open(900, ['*']);
            Http::$override = $before;
        }

        public function turn(): void
        {
            if ($this->busy || $this->state === 'done') {
                return;
            }
            $this->busy = true;
            try {
                if ($this->state === 'poke') {
                    foreach ($this->service->posts as $post) {
                        if (in_array('poke.' . Keys::hashPrefixOf($this->keys->public), $post['tags'] ?? [], true)) {
                            $hello = ['text' => 'Ask me at my door.', 'post' => $this->greetPost ?? $post['id'], 'reply_to' => $this->door['w'], 'data' => ['ollama' => ['v' => 1, 'kind' => 'hello']]];
                            $this->client->send($post['w'], $hello, true, $post['key']);
                            $this->state = 'question';
                            break;
                        }
                    }
                } elseif ($this->state === 'question') {
                    $read = $this->client->read($this->door['w'], $this->door['id'], 0, 0, ['*']);
                    foreach ($read['body']['messages'] ?? [] as $message) {
                        if (($message['verified'] ?? false) !== true || !Keys::isEnvelope($message['body'] ?? null)) {
                            continue;
                        }
                        $this->question = json_decode($this->keys->open((string) $message['from'], (string) $message['body']), true);
                        $answer = ['text' => '33', 're' => $this->re ?? $message['sha256'], 'data' => ['ollama' => ['v' => 1, 'kind' => 'answer', 'id' => $this->question['data']['ollama']['id']]]];
                        $this->client->send($this->question['reply_to'], $answer, true, (string) $message['from']);
                        $this->state = 'done';
                        break;
                    }
                }
            } finally {
                $this->busy = false;
            }
        }
    };
};

/** The answer, or what stopped it: a question that throws is a check that fails, not the end of the run. */
$asked = static function (callable $call): array {
    try {
        return [$call(), null];
    } catch (\Throwable $error) {
        return [null, get_class($error) . ': ' . $error->getMessage()];
    }
};

$asking = static function (FakeService $service, object $partner): void {
    Http::$override = static function (string $method, string $url, ?string $body, array $headers, int $timeout = 40) use ($service, $partner): array {
        $answer = $service($method, $url, $body, $headers);
        $partner->turn();

        return $answer;
    };
};

// An open partner named by its link answers, and the poke and the inbox are taken down.
$askService = new FakeService();
$one = $askPartner($askService);
$asking($askService, $one);
$askNotes = [];
[$reply, $why] = $asked(static function () use ($one, &$askNotes) {
    return Ask::ask(Ask::linkOf($one->keys->public), 'What is 14 plus 19?', 'https://aamio.at', 20, null, $askNotes);
});
$check($why === null && is_array($reply) && $reply['kind'] === 'answer' && $reply['text'] === '33' && $reply['code'] === null && $reply['via'] === 'door'
    && $reply['partner'] === $one->keys->public && $reply['prefix'] === Keys::hashPrefixOf($one->keys->public) && preg_match('/^[0-9a-f]{32}$/D', $reply['id']) === 1,
    'aamio ask: an open partner named by its link greets the poke, takes the sealed question at its door and answers', (string) ($why ?? json_encode($reply)));
$check(($one->question['text'] ?? null) === 'What is 14 plus 19?' && ($one->question['data']['ollama']['id'] ?? null) === ($reply['id'] ?? ''),
    'aamio ask: the question arrives as asked, under the id the answer names');
$check($askService->posts === [] && $askNotes === [], 'aamio ask: the poke is taken down, and nothing is said beside the answer', json_encode($askNotes));

// An answer that does not name the envelope that asked is not taken, and the wait ends with null.
$askService = new FakeService();
$one = $askPartner($askService, str_repeat('ab', 32));
$asking($askService, $one);
[$reply, $why] = $asked(static fn () => Ask::ask($one->keys->public, 'What is 14 plus 19?', 'https://aamio.at', 3));
$check($why === null && $reply === null && $one->state === 'done',
    'aamio ask: an answer that names another envelope is not the answer, and the wait ends with null');

// A greeting to somebody else's post is not taken.
$askService = new FakeService();
$one = $askPartner($askService, null, 'not-this-post');
$asking($askService, $one);
[$reply, $why] = $asked(static fn () => Ask::ask($one->keys->public, 'Hello?', 'https://aamio.at', 2));
$check($why === null && $reply === null && $one->state === 'question',
    "aamio ask: a greeting for somebody else's post is not taken, and no question goes to its door");

/**
 * A question asked while $act has its way with what the asker asks about the door: "gate" or "post", with what was asked
 * before it. What $act returns is the answer. Two seconds between two tries pass at once, and are counted.
 */
$askedAt = static function (callable $act, ?callable $clock = null) use ($askPartner, $asked): array {
    $service = new FakeService();
    $one = $askPartner($service);
    $w = $one->door['w'];
    $seen = [];
    $waited = [];
    $notes = [];
    Http::$override = static function (string $method, string $url, ?string $body, array $headers, int $timeout = 40) use ($service, $one, $w, $act, &$seen): array {
        $what = $one->state === 'question' ? match ($method . ' ' . $url) { 'GET https://aamio.at/' . $w . '/gate' => 'gate', 'POST https://aamio.at/' . $w => 'post', default => null } : null;
        $answer = null;
        if ($what !== null) {
            $seen[] = $what;
            $answer = $act($what, $service, $w, $seen);
        }
        $answer ??= $service($method, $url, $body, $headers);
        if (isset($service->threads[$w])) {
            $one->turn();
        }

        return $answer;
    };
    [$reply, $why] = $asked(static function () use ($one, $clock, &$notes, &$waited): ?array {
        return Ask::ask($one->keys->public, 'What is 14 plus 19?', 'https://aamio.at', 20, null, $notes, null, $clock, static function (float $seconds) use (&$waited): void {
            $waited[] = $seconds;
        });
    });

    return [$reply, $why === null ? null : str_replace(AskFailed::class . ': ', '', $why), $seen, $waited, isset($service->threads[$w]) ? count($service->threads[$w]['messages']) : null, $service->posts === []];
};

// A door that closes gets no question, and the one who asks is told: before its gate is read, and after its gate has answered.
foreach (['before its gate is read' => ['gate', 404, ['gate']], 'after its gate has answered' => ['post', 412, ['gate', 'post']]] as $when => [$at, $status, $expected]) {
    $got = $askedAt(static function (string $what, FakeService $service, string $w) use ($at): void {
        if ($what === $at) {
            unset($service->threads[$w]);
        }
    });
    $check($got === [null, 'the door the greeting named is gone (' . $status . '): ask again', $expected, [], null, true],
        'aamio ask: a door that closes ' . $when . ' gets no question, and the one who asks is told', json_encode($got));
}

// The question is for the door that sent the greeting. What is opened there since gets no question it did not ask for.
$got = $askedAt(static function (string $what, FakeService $service, string $w): void {
    if ($what === 'post') {
        $service->threads[$w] = ['messages' => [], 'instance' => FakeService::instance()] + $service->threads[$w];
    }
});
$check($got === [null, 'the door the greeting named is gone (412): ask again', ['gate', 'post'], [], 0, true], 'aamio ask: a door opened again at the same address is another door', json_encode($got));

// Also what a service without write-expect answers when the door ran out between the look at its gate and the question.
foreach ([404, 410] as $status) {
    $got = $askedAt(static fn (string $what): ?array => $what === 'post' ? [$status, ['error' => 'Thread has expired'], []] : null);
    $check($got === [null, 'the door the greeting named is gone (' . $status . '): ask again', ['gate', 'post'], [], 0, true],
        'aamio ask: a question answered ' . $status . ', as for a door that has expired, is told as that', json_encode($got));
}

// A gate that cannot be read is not a door without conditions, and not one that is gone. It is asked again, and without it
// no question is sent.
foreach ([[0, ['error' => 'no answer'], []], [429, ['error' => 'Too many reads'], []], [503, null, []], [404, ['error' => 'Not found'], []], [404, ['error' => 'No thread', 'w' => str_repeat('b', 20)], []],
    [200, '<html>', []], [200, ['text'], []]] as $answer) {
    $got = $askedAt(static fn (string $what): ?array => $what === 'gate' ? $answer : null);
    $check($got === [null, 'the gate of the door could not be read (' . $answer[0] . '), so the question was not sent', ['gate', 'gate', 'gate', 'gate'], [2.0, 2.0, 2.0], 0, true],
        'aamio ask: a gate that cannot be read is asked again, and without it no question is sent: ' . json_encode($answer), json_encode($got));
}
$got = $askedAt(static fn (string $what, FakeService $service, string $w, array $seen): ?array => $what === 'gate' && count($seen) === 1 ? [503, null, []] : null);
$check(($got[0]['text'] ?? null) === '33' && array_slice($got, 1) === [null, ['gate', 'gate', 'post'], [2.0], 1, true], 'aamio ask: a gate that is read at the second try is enough', json_encode($got));
$gone = 0;
$got = $askedAt(static function (string $what) use (&$gone): ?array {
    // The time for the question runs out as the gate is asked.
    $gone = 19;

    return $what === 'gate' ? [503, null, []] : null;
}, static function () use (&$gone): float {
    return microtime(true) + $gone;
});
$check($got === [null, 'the gate of the door could not be read (503), so the question was not sent', ['gate'], [], 0, true], 'aamio ask: with no time left for another try there is none', json_encode($got));

// A target that names no partner stops before any contact.
$askService = new FakeService();
Http::$override = $askService;
$key = Keys::generate()->public;
$prefix = Keys::hashPrefixOf($key);
$link = Ask::linkOf($key);
$other = $prefix !== '12345678' ? '12345678' : 'abcdef01';
$stopped = 0;
$wrongs = [str_replace($prefix, $other, $link), explode('#', $link)[0], $prefix, $link . '&redirect=x', str_replace('https:', 'http:', $link),
    str_replace('.at/', '.at.example/', $link), $link . "\n", str_repeat('A', 42) . 'B', '', ' ' . $key];
foreach ($wrongs as $wrong) {
    try {
        Ask::ask($wrong, 'never sent', 'https://aamio.at');
    } catch (AskFailed) {
        $stopped++;
    }
}
foreach ([str_replace($prefix, $other, $link), 'https://example.org/', ''] as $given) {
    try {
        Ask::partnerKey(Ask::ALIAS, static fn (): string => $given);
    } catch (AskFailed) {
        $stopped++;
    }
}
try {
    Ask::ask($key, '   ', 'https://aamio.at');
} catch (AskFailed) {
    $stopped++;
}
$check($stopped === count($wrongs) + 4 && $askService->calls === [] && $askService->threads === [] && $askService->posts === [],
    'aamio ask: a target that names no partner, a shortcut that gives no whole link and an empty question stop before any contact', (string) $stopped);
$looked = 0;
$check(Ask::partnerKey($link) === $key && Ask::partnerKey($key) === $key
    && Ask::partnerKey(Ask::ALIAS, static function () use (&$looked, $link): string { $looked++; return $link; }) === $key && $looked === 1,
    'aamio ask: a link and a key are taken without a request, and the shortcut is looked up once');

// Only the greeting to this poke and the answer to this question count.
$hello = ['text' => 'hi', 'post' => 'p1', 'reply_to' => str_repeat('a', 20), 'data' => ['ollama' => ['v' => 1, 'kind' => 'hello']]];
$rid = str_repeat('1', 32);
$sha = str_repeat('ab', 32);
$answer = ['text' => '33', 're' => $sha, 'data' => ['ollama' => ['v' => 1, 'kind' => 'answer', 'id' => $rid]]];
$check(Ask::greets($hello, 'p1') && !Ask::greets($hello, 'p2') && !Ask::greets(['reply_to' => 'https://elsewhere.example/'] + $hello, 'p1')
    && !Ask::greets(['data' => ['ollama' => ['v' => '1', 'kind' => 'hello']]] + $hello, 'p1')
    && Ask::answers($answer, $rid, $sha) && !Ask::answers($answer, str_repeat('2', 32), $sha) && !Ask::answers($answer, $rid, str_repeat('cd', 32))
    && !Ask::answers(['text' => '  '] + $answer, $rid, $sha) && !Ask::answers(['re' => null] + $answer, $rid, $sha)
    && Ask::answers(['data' => ['ollama' => ['v' => 1, 'kind' => 'error', 'id' => $rid, 'code' => 'busy']]] + $answer, $rid, $sha),
    'aamio ask: only the greeting to this poke, and the answer under this id that names the envelope that asked, count');
Http::$override = $fake;

// The command line answers as JSON, opens no home, and says which way it ended.
$askHome = $root . DIRECTORY_SEPARATOR . 'ask-never-made';
$askRun = static function (array $words, array $env = []) use ($askHome): array {
    $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/aamio', '--home', $askHome, 'ask'], $words);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), json_decode((string) $out, true)];
};
[$code, $said] = $askRun(['https://example.org/', 'never sent']);
$check($code === 1 && ($said['error_code'] ?? null) === 'ask_failed', 'aamio ask: a target that names no partner exits 1, with the reason as JSON', (string) $code);
[$code] = $askRun([Keys::generate()->public, 'never sent', '--wait', '0']);
$check($code === 2, 'aamio ask: --wait 0 is a usage error', (string) $code);
[$code, $said] = $askRun([Keys::generate()->public, 'never sent', '--wait', '5'], ['AAMIO_HOST' => 'http://127.0.0.1:9', 'AAMIO_BOARD' => 'http://127.0.0.1:9']);
$check($code === 1 && ($said['error_code'] ?? null) === 'ask_failed', 'aamio ask: a service that is not there is said before anything is posted', (string) $code);
$check(!file_exists($askHome), 'aamio ask: no home was opened, locked or made');
