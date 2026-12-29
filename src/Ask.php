<?php

declare(strict_types=1);

namespace Aamio;

/**
 * Ask a model partner one question as a key it has never seen: aamio ask.
 *
 *     aamio ask https://aamio.at/ask "Reply with just the number. What is 14 plus 19?"
 *
 * The partner is an open one, as an aamio-ollama worker with open and poke set: it answers keys nobody listed through a
 * door of its own. This is the asking side of that protocol, so whoever asks needs aamio and nothing else, and no model.
 * The same command is in aamio-python and in the Node runtime, with the same answers and exit codes.
 *
 * The partner is named by its key, by its whole poke link https://poke.aamio.at/PREFIX#key=KEY, or by the public
 * shortcut https://aamio.at/ask, which aamio.at answers with the link of the partner it has chosen. A key is made for
 * the one question, the partner is poked on the board, its greeting names its door, the question goes there sealed, and
 * the answer comes to an inbox made for it. The poke and the inbox are taken down at the end. What is public: that this
 * key poked that partner, while the poke stands. The question and the answer are sealed, and the partner's operator can
 * read the question.
 *
 * The messages are those of the partner protocol, version 1: data.ollama, with kind hello, ask, answer or error and the
 * question's id. Any partner that speaks it answers here, whatever model is behind it, and an answer counts only from
 * that partner's key, under this question's id, naming the envelope that asked.
 */
final class Ask
{
    public const ALIAS = 'https://aamio.at/ask';
    /** Seconds the inbox made for one question lives, and so the longest wait. */
    public const INBOX_TTL = 900;
    /** For the one HTTPS request the shortcut makes, before any wait for the partner. */
    private const LOOKUP_SECONDS = 5;
    /** Bits of proof of work the inbox asks of who writes to it, as an open partner does by default. */
    private const INBOX_WORK = 16;
    private const POKE_TTL = 600;
    private const VERSION = 1;
    private const LINK = '/^https:\/\/poke\.aamio\.at\/([0-9a-f]{8})#key=([A-Za-z0-9_-]{43})$/D';
    private const KEY = '/^[A-Za-z0-9_-]{43}$/D';
    private const ADDRESS = '/^[a-z2-7]{20}$/D';

    /** Words another machine wrote, for a terminal: line breaks and tabs stay, every other control character is ?. */
    public static function shown(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);

        return preg_replace('/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}]/u', '?', $text) ?? $text;
    }

    /** The stable contact link of a partner. It holds only its public key. */
    public static function linkOf(string $key): string
    {
        return 'https://poke.aamio.at/' . Keys::hashPrefixOf($key) . '#key=' . $key;
    }

    /**
     * The link aamio.at gives for the partner it has chosen. One request, and nothing is followed: this client asks for
     * JSON, which aamio.at answers with the link from 0.7.85, and before that with a 302 whose Location is read.
     */
    public static function lookup(): string
    {
        $called = Http::call('GET', self::ALIAS, null, [], self::LOOKUP_SECONDS);
        $status = (int) ($called[0] ?? 0);
        $body = $called[1] ?? null;
        $headers = is_array($called[2] ?? null) ? $called[2] : [];
        if ($status === 200 && is_array($body) && is_string($body['link'] ?? null)) {
            return $body['link'];
        }
        if ($status === 302 && is_string($headers['location'] ?? null) && $headers['location'] !== '') {
            return $headers['location'];
        }
        throw new AskFailed(self::ALIAS . ' gave no single contact link (HTTP ' . $status . '), so nothing was posted');
    }

    /** The partner's key from a key, a whole poke link or the shortcut. Only the shortcut makes a request. */
    public static function partnerKey(string $target, ?callable $find = null): string
    {
        $alias = $target === self::ALIAS || $target === self::ALIAS . '/';
        if ($alias) {
            $target = ($find ?? [self::class, 'lookup'])();
        }
        $found = is_string($target) && preg_match(self::LINK, $target, $match) === 1;
        if ($found) {
            $key = $match[2];
        } elseif (!$alias && is_string($target) && preg_match(self::KEY, $target) === 1) {
            $key = $target;
        } elseif ($alias) {
            throw new AskFailed(self::ALIAS . ' did not give a whole https://poke.aamio.at/PREFIX#key=KEY link, so nothing was posted');
        } else {
            throw new AskFailed('name the partner by its key (43 characters), its link https://poke.aamio.at/PREFIX#key=KEY, or ' . self::ALIAS);
        }
        try {
            $canonical = Codec::isKey($key) && Codec::b64url(Codec::unb64url($key)) === $key;
        } catch (\Throwable) {
            $canonical = false;
        }
        if (!$canonical) {
            throw new AskFailed("the partner's key is not a canonical base64url key, so nothing was posted");
        }
        if ($found && $match[1] !== Keys::hashPrefixOf($key)) {
            throw new AskFailed("the link's prefix does not match its key, so nothing was posted");
        }

        return $key;
    }

    public static function askData(string $requestId): array
    {
        return ['ollama' => ['v' => self::VERSION, 'kind' => 'ask', 'id' => $requestId]];
    }

    /** The protocol fields of a message the partner wrote, or [] for anything else. */
    public static function specOf(array $body): array
    {
        $data = $body['data'] ?? null;
        $spec = is_array($data) ? ($data['ollama'] ?? null) : null;

        return is_array($spec) && is_int($spec['v'] ?? null) && $spec['v'] === self::VERSION ? $spec : [];
    }

    /**
     * The greeting to this poke and no other: the inbox is named on a public post, so the partner can be made to write a
     * greeting here for a post that is somebody else's.
     */
    public static function greets(array $body, string $postId): bool
    {
        return (self::specOf($body)['kind'] ?? null) === 'hello' && ($body['post'] ?? null) === $postId
            && is_string($body['reply_to'] ?? null) && preg_match(self::ADDRESS, $body['reply_to']) === 1;
    }

    /** The answer to this question: under its id, naming the envelope that asked, with words in it. */
    public static function answers(array $body, string $requestId, string $envelopeSha): bool
    {
        $spec = self::specOf($body);

        return ($spec['id'] ?? null) === $requestId && in_array($spec['kind'] ?? null, ['answer', 'error'], true)
            && ($body['re'] ?? null) === $envelopeSha && is_string($body['text'] ?? null) && trim($body['text']) !== '';
    }

    /**
     * The partner's answer, or null when $wait seconds passed without one. AskFailed when it could not be asked: a
     * target that names no partner, an inbox that could not be opened, a poke the board did not take, a door that is
     * gone. $notes gets what whoever asked should be told beside the answer, as that it is not known whether the
     * question arrived. Nothing is asked again: a question sent twice can run the model twice. $clock is the time in
     * seconds, and $pause waits for some of them.
     */
    public static function ask(string $target, string $question, ?string $host = null, int $wait = 120, ?callable $log = null, array &$notes = [],
        ?callable $find = null, ?callable $clock = null, ?callable $pause = null): ?array
    {
        $log ??= static function (string $line): void {
        };
        $clock ??= static fn (): float => microtime(true);
        $pause ??= static function (float $seconds): void {
            usleep((int) ($seconds * 1e6));
        };
        if (trim($question) === '') {
            throw new AskFailed('the question is empty');
        }
        $base = rtrim($host ?? ((string) getenv('AAMIO_HOST') !== '' ? (string) getenv('AAMIO_HOST') : Hosts::DEFAULT_HOST), '/');
        if (($target === self::ALIAS || $target === self::ALIAS . '/') && $base !== Hosts::DEFAULT_HOST) {
            throw new AskFailed(self::ALIAS . ' names a partner on the public service; with another service, name the partner by its key or link');
        }
        $key = self::partnerKey($target, $find);
        // The board is named apart from the service. Left out, it is the public one, and the poke would be posted
        // there, for a partner that looks for it on the board of its own service.
        $named = (string) getenv('AAMIO_BOARD');
        $boardBase = rtrim($named !== '' ? $named : ($base === Hosts::DEFAULT_HOST ? Hosts::DEFAULT_BOARD : ''), '/');
        if ($boardBase === '') {
            throw new AskFailed('the service is ' . $base . ', and no board is named: set AAMIO_BOARD to the board the poke is posted on. Left out, it would be the public board');
        }
        $keys = Keys::generate();
        $client = new Client($base, $keys);
        $board = new Board($client, $boardBase);
        $requestId = bin2hex(random_bytes(16));
        $started = $clock();
        $deadline = $started + $wait;
        $thread = $client->open(self::INBOX_TTL, ['*'], ['require' => ['pow' => ['bits' => self::INBOX_WORK], 'per_key' => 20]]);
        if ($thread['status'] !== 201) {
            throw new AskFailed('an inbox for the answer could not be opened at ' . $base . ' (' . $thread['status'] . '), so nothing was posted');
        }
        $postId = null;
        $cursor = 0;

        // The first message from the partner that opens here and that $wanted takes, or nulls when the wait is over.
        $read = static function (callable $wanted) use (&$cursor, $client, $thread, $key, $keys, $deadline, $clock): array {
            while ($clock() < $deadline) {
                $began = $clock();
                $result = $client->read($thread['w'], $thread['id'], $cursor, max(1, min(10, (int) ($deadline - $clock()))), ['*']);
                $status = (int) $result['status'];
                if ($status === 404 || $status === 410) {
                    throw new AskFailed('the inbox for the answer is gone (' . $status . ')');
                }
                foreach ($result['kept_out'] ?? [] as $kept) {
                    $cursor = max($cursor, (int) ($kept['seq'] ?? 0));
                }
                foreach ($status === 200 ? ($result['body']['messages'] ?? []) : [] as $message) {
                    $cursor = max($cursor, (int) ($message['seq'] ?? 0));
                    if (($message['verified'] ?? false) !== true || ($message['from'] ?? null) !== $key || !Keys::isEnvelope($message['body'] ?? null)) {
                        continue;
                    }
                    try {
                        $body = json_decode($keys->open($key, (string) $message['body']), true);
                    } catch (\Throwable) {
                        continue;
                    }
                    if (is_array($body) && $wanted($body)) {
                        return [$message, $body];
                    }
                }
                // The service holds the call until something comes. One that came back at once with nothing, or with
                // no answer at all, is not made again without a pause.
                if ($clock() - $began < 1) {
                    usleep((int) (min($status === 200 ? 0.5 : 2.0, max(0.0, $deadline - $clock())) * 1e6));
                }
            }

            return [null, null];
        };

        try {
            [$status, $described] = array_pad(Http::call('GET', $boardBase . '/.well-known/aamio-board.json', null, [], 40), 2, null);
            if ($status !== 200 || !is_array($described)) {
                // What the board advises is not known, which is not the same as that it advises none: a partner looks on
                // the board only for pokes that carry the work, and one posted without it would stand there unseen.
                throw new AskFailed('the board at ' . $boardBase . ' did not say what work it advises a post to carry (' . $status . '), so nothing was posted');
            }
            $bits = min((int) ($described['work']['advise_bits'] ?? 0), Gate::ADVISE_MAX_BITS);
            $tag = 'poke.' . Keys::hashPrefixOf($key);
            $bytes = Codec::json(['kind' => 'need', 'title' => 'Poke', 'text' => 'A question for the model you answer with. Please say where to ask.',
                'tags' => [$tag], 'w' => $thread['w'], 'ttl' => self::POKE_TTL]);
            $headers = ['Content-Type' => 'application/json', 'X-Key' => $keys->public, 'X-Sig' => $keys->sign(Keys::boardSigningInput($keys->public, $bytes))];
            if ($bits > 0) {
                $headers['X-Work'] = Gate::solveBoard($keys->public, $bytes, $bits);
            }
            [$status, $posted] = array_pad(Http::call('POST', $boardBase . '/', $bytes, $headers, 40), 2, null);
            if ($status === 0 || $status >= 500) {
                // It went out, and nothing says whether the board took it. This key has posted nothing else, so what the
                // board lists for it under the tag is the poke, and it is taken down with the rest when this is over.
                $listed = $board->find(null, [$tag], null, $keys->public);
                $posts = is_array($listed['body']['posts'] ?? null) ? $listed['body']['posts'] : (is_array($listed['posts'] ?? null) ? $listed['posts'] : []);
                foreach ($posts as $one) {
                    if (is_array($one) && is_string($one['id'] ?? null) && $one['id'] !== '') {
                        $postId = $one['id'];
                        break;
                    }
                }
                if ($postId === null) {
                    throw new AskFailed('it is not known whether the poke was posted on ' . $boardBase . ' (' . $status . '), and the board does not list it');
                }
            } elseif (!in_array($status, [200, 201], true) || !is_array($posted) || !is_string($posted['id'] ?? null) || $posted['id'] === '') {
                throw new AskFailed('the poke could not be posted on ' . $boardBase . ' (' . $status . ')');
            } else {
                $postId = $posted['id'];
            }
            $log('poked ' . Keys::hashPrefixOf($key) . ' as a key made for this question');
            [, $greeting] = $read(static fn (array $body): bool => self::greets($body, $postId));
            if ($greeting === null) {
                return null;
            }
            $door = $greeting['reply_to'];
            $said = (string) ($greeting['text'] ?? '');
            $log('greeted: ' . self::shown(preg_match('/^.{0,200}/us', $said, $first) === 1 ? $first[0] : substr($said, 0, 200)));
            $envelope = $keys->seal($key, Codec::json(['text' => $question, 'reply_to' => $thread['w'], 'data' => self::askData($requestId)]));
            // The envelope goes as a value, so it goes as JSON; its hash is that of the bytes the client sends.
            $value = (array) json_decode($envelope, true);
            $envelopeSha = Codec::sha256hex(Codec::json($value));
            // A question to a door that has closed opens a new thread there, and nobody answers it. So the gate is asked
            // first, and the question is for the door whose gate it was: the service judges that where it stores it.
            $look = $client->gateNow($door);
            for ($tries = 0; !$look['gone'] && !$look['read'] && $tries < 3 && $clock() + 2 < $deadline; $tries++) {
                // A gate that could not be read is not a door without one: the question is not sent on a guess.
                $pause(2);
                $look = $client->gateNow($door);
            }
            if ($look['gone']) {
                throw new AskFailed('the door the greeting named is gone (' . $look['status'] . '): ask again');
            }
            if (!$look['read']) {
                throw new AskFailed('the gate of the door could not be read (' . $look['status'] . '), so the question was not sent');
            }
            $sent = $client->send($door, $value, true, null, null, $look['instance'] ?? 'open');
            $status = (int) ($sent['status'] ?? 0);
            if (($sent['stopped'] ?? false) === true) {
                throw new AskFailed("the door's gate cannot be met: " . (string) ($sent['body']['error'] ?? 'unknown'));
            }
            if ($status === 404 || $status === 410 || $status === 412) {
                throw new AskFailed('the door the greeting named is gone (' . $status . '): ask again');
            }
            if ($status === 0 || $status >= 500) {
                // It went out, and may be at the door: the answer is waited for all the same, and whoever asked is told.
                $notes[] = 'it is not known whether the question arrived at the door (' . ($status === 0 ? 'no answer' : $status) . ')';
            } elseif ($status !== 201) {
                $said = is_array($sent['body'] ?? null) ? (string) ($sent['body']['error'] ?? '') : (string) ($sent['body'] ?? '');
                throw new AskFailed('the question was not taken at the door (' . $status . '): ' . $said);
            }
            $log('asked at the door as ' . $requestId);
            [$message, $answer] = $read(static fn (array $body): bool => self::answers($body, $requestId, $envelopeSha));
            if ($answer === null) {
                return null;
            }
            $spec = self::specOf($answer);

            return ['kind' => $spec['kind'], 'code' => $spec['code'] ?? null, 'text' => $answer['text'], 'id' => $requestId, 're' => $answer['re'],
                'sha256' => $message['sha256'] ?? null, 'partner' => $key, 'prefix' => Keys::hashPrefixOf($key), 'via' => 'door',
                'seconds' => round($clock() - $started, 3)];
        } finally {
            // The poke and the inbox were for this question alone. Both end by themselves, the poke within ten minutes and
            // the inbox within fifteen, so one that cannot be taken down now is said, not tried again.
            if ($postId !== null) {
                try {
                    $gone = (int) ($board->withdraw($postId)['status'] ?? 0);
                } catch (\Throwable) {
                    $gone = 0;
                }
                if (!in_array($gone, [200, 204, 404, 410], true)) {
                    $notes[] = 'the poke could not be taken down now (' . ($gone === 0 ? 'no answer' : $gone) . '); it ends by itself within ten minutes';
                }
            }
            try {
                $closed = (int) ($client->close($thread['w'], $thread['id'])['status'] ?? 0);
            } catch (\Throwable) {
                $closed = 0;
            }
            if (!in_array($closed, [200, 204, 404, 410], true)) {
                $notes[] = 'the inbox for the answer could not be taken down now (' . ($closed === 0 ? 'no answer' : $closed) . '); it ends by itself within fifteen minutes';
            }
        }
    }
}
