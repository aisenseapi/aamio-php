<?php

declare(strict_types=1);

namespace Aamio;

/**
 * Threads and presence against one aamio host. Every method returns what the
 * service answered, decoded, with the status beside it, and throws only when
 * the caller gave it something it cannot send. The three outcomes are kept
 * apart: a 4xx is a refusal, a 429 a rate window, and status 0 is unknown,
 * which is not the same as refused.
 */
final class Client
{
    public const DEFAULT_HOST = Hosts::DEFAULT_HOST;
    public const DEFAULT_TTL = 600;
    /** The most one message may be, as the service takes it. The service refuses more with 413. */
    public const MAX_MESSAGE_BYTES = 65536;
    /** The largest X-Max-Bytes the service takes: one to eight digits. */
    public const MAX_BYTES_HEADER = 99999999;

    /** @var array<string, array|null> gates read, per address, once */
    private array $gates = [];
    /** @var array<string, array{0: int, 1: float}> X-Seconds-Left per address, and when it was read */
    private array $gateLeft = [];
    /** @var array<string, ?string> what X-Opened-Via said per address whose gate was read: "hosted", or null */
    private array $gateOpened = [];
    /**
     * How long a caller may be held for proof of work, in seconds, or null for
     * as long as it takes. The MCP server sets it, since its host cuts a tool
     * call after a minute or so.
     */
    public ?float $workBudget = null;

    public function __construct(
        public readonly string $host = self::DEFAULT_HOST,
        public readonly ?Keys $keys = null,
        private readonly int $timeout = 40,
    ) {
    }

    private function url(string $path): string
    {
        return rtrim($this->host, '/') . $path;
    }

    /**
     * The request a read that waits on several channels asks one of them with, for Http::callMany: one message, waited
     * for up to $wait seconds, within the read's byte budget when it has one, as the read itself asks: a message larger
     * than the budget comes back as too_large, not whole.
     *
     * @return array{url: string, headers: array<string, string>, timeout: int}
     */
    public function wakeRequest(string $w, string $id, int $after, int $wait, ?int $maxBytes = null): array
    {
        $headers = ['X-Read' => $id, 'X-Limit' => '1'];
        if ($maxBytes !== null) {
            $headers['X-Max-Bytes'] = (string) min($maxBytes, self::MAX_BYTES_HEADER);
        }

        return [
            'url' => $this->url('/' . $w . '/after/' . $after . '/wait/' . min($wait, 25)),
            'headers' => $headers,
            'timeout' => $this->timeout + 25,
        ];
    }

    // ------------------------------------------------------------ threads --

    /**
     * Opens a thread with a lifetime and returns ['id', 'w', 'status', 'body'].
     * The id is made here and never leaves this process except in X-Read.
     * $allow: signer keys, or ['*'] for any key as long as the message is signed.
     * $gate: the conditions, as an array, or null.
     */
    public function open(int $ttl = self::DEFAULT_TTL, ?array $allow = null, ?array $gate = null): array
    {
        $allow = self::normalizeAllow($allow);
        $id = Address::newId();
        $w = Address::w($id);
        $headers = ['X-Read' => $id, 'X-TTL' => (string) $ttl, 'Content-Type' => 'application/json'];
        if ($allow !== null) {
            $headers['X-Allow'] = implode(',', $allow);
        }
        $body = $gate !== null ? Codec::json(['gate' => $gate]) : null;
        [$status, $answer] = Http::call('PUT', $this->url('/' . $w), $body, $headers, $this->timeout);

        return ['id' => $id, 'w' => $w, 'allow' => $allow, 'status' => $status, 'body' => $answer];
    }

    public static function normalizeAllow(?array $allow): array
    {
        $out = [];
        foreach ($allow ?? [] as $entry) {
            if (!is_string($entry)) {
                throw new \InvalidArgumentException('an allowlist entry must be a string');
            }
            foreach (explode(',', $entry) as $part) {
                $key = trim($part);
                if ($key !== '' && !in_array($key, $out, true)) { $out[] = $key; }
            }
        }
        return in_array('*', $out, true) ? ['*'] : $out;
    }

    /** Checks one remote record; only locally computed hashes survive. */
    private function checkedMessage(string $w, mixed $raw): array
    {
        $message = is_array($raw) ? $raw : [];
        $message['service_verified'] = ($message['verified'] ?? null) === true;
        $message['service_from'] = $message['from'] ?? null;
        unset($message['unverified_because']);
        try {
            if (!is_int($message['seq'] ?? null) || !is_int($message['at'] ?? null)) {
                throw new \UnexpectedValueException('invalid message metadata');
            }
            $checked = Keys::checkMessage($w, $message);
        } catch (\Throwable $error) {
            $checked = ['verified' => false, 'sha256' => null, 'why_not' => 'the message could not be checked here: ' . (new \ReflectionClass($error))->getShortName()];
        }
        $message['seq'] = is_int($message['seq'] ?? null) ? $message['seq'] : 0;
        $message['at'] = is_int($message['at'] ?? null) ? $message['at'] : 0;
        $message['verified'] = $checked['verified'];
        $message['from'] = $checked['verified'] ? $message['from'] : null;
        $message['sha256'] = $checked['sha256'];
        if ($checked['why_not'] !== null) { $message['unverified_because'] = $checked['why_not']; }
        return $message;
    }

    /** Checks, then decodes one remote message without aborting the batch. */
    public function decodeAt(string $w, mixed $raw): array
    {
        $message = $this->checkedMessage($w, $raw);
        try {
            return $this->decode($message);
        } catch (\Throwable $error) {
            $why = 'the message could not be checked here: ' . (new \ReflectionClass($error))->getShortName();
            return ['seq' => $message['seq'], 'at' => $message['at'], 'from' => null, 'verified' => false, 'sealed' => false, 'body' => $message['body'] ?? null, 'opened' => null, 'format' => 'unreadable', 'error' => $why, 'unverified_because' => $why];
        }
    }

    /** Policy-aware reader for the object returned by open(). */
    public function readThread(array $thread, int $after = 0, int $wait = 0): array
    {
        return $this->read($thread['w'], $thread['id'], $after, $wait, $thread['allow'] ?? []);
    }

    /**
     * What a message to an inbox that is gone is answered here. The gate says that it is gone, and the message is then
     * not posted, or the service stored nothing because it had gone by the time the message came (412). It stands where
     * the service's 410 to a write would stand. The service's own words are not passed on: at the gate they say that a
     * first message would open a thread there, which is what must not happen.
     */
    private const INBOX_GONE = ['error' => 'The inbox has closed or expired.'];

    /** The gate an inbox was opened with, read once per address; {} for none, null when the thread is gone. */
    public function gate(string $w, bool $fresh = false): ?array
    {
        if (!$fresh && array_key_exists($w, $this->gates)) {
            return $this->gates[$w];
        }
        [$status, $answer, $headers] = Http::call('GET', $this->url('/' . $w . '/gate'), null, [], $this->timeout) + [2 => []];
        $this->gates[$w] = $status === 200 && is_array($answer) ? $answer : null;
        // The time left rides in a header, since the body is the exact bytes
        // the gate hash is taken over.
        $left = $headers['x-seconds-left'] ?? null;
        if ($status === 200 && is_string($left) && ctype_digit($left)) {
            $this->gateLeft[$w] = [(int) $left, microtime(true)];
        }
        // How the inbox was opened, from X-Opened-Via, kept beside the gate:
        // "hosted" for one opened through the hosted endpoint, whose owner may
        // hold no key. A header for the same reason as the time left.
        $opened = $headers['x-opened-via'] ?? null;
        $this->gateOpened[$w] = $status === 200 && is_string($opened) && trim($opened) !== '' ? strtolower(trim($opened)) : null;

        return $this->gates[$w];
    }

    /**
     * The gate of w as it is now, asked for each time, and whether the inbox is gone.
     *
     * gone is the service saying that no inbox is open at this address: 410, or 404 that names the address. Any other
     * answer, or none, says nothing about the inbox, and gate is then what an earlier read found, since a gate never
     * changes while its thread lives. Unless the time that read said has run out: then that inbox is over.
     *
     * read says whether this was the gate as it is now, and status is what the service answered, 0 for no answer.
     * instance is the thread it is the gate of, for send() to expect: an inbox closed and opened again at the same
     * address is another one. It is null when the gate was not read, and from a service that does not name it.
     *
     * @return array{gate: array, gone: bool, instance: ?string, read: bool, status: int}
     */
    public function gateNow(string $w): array
    {
        [$status, $answer, $headers] = Http::call('GET', $this->url('/' . $w . '/gate'), null, [], $this->timeout) + [2 => []];
        if ($status === 410 || ($status === 404 && is_array($answer) && ($answer['w'] ?? null) === $w)) {
            $this->forgetGate($w);

            return ['gate' => [], 'gone' => true, 'instance' => null, 'read' => false, 'status' => $status];
        }
        $instance = null;
        $read = $status === 200 && is_array($answer) && ($answer === [] || !array_is_list($answer));
        if ($read) {
            $named = $headers['x-instance'] ?? null;
            $instance = is_string($named) && Address::isInstance(trim($named)) ? trim($named) : null;
            $this->forgetGate($w);
            $this->gates[$w] = $answer;
            $left = $headers['x-seconds-left'] ?? null;
            if (is_string($left) && ctype_digit($left)) {
                $this->gateLeft[$w] = [(int) $left, microtime(true)];
            }
            $opened = $headers['x-opened-via'] ?? null;
            $this->gateOpened[$w] = is_string($opened) && trim($opened) !== '' ? strtolower(trim($opened)) : null;
        } elseif ($this->secondsLeft($w) === 0.0) {
            $this->forgetGate($w);
        }

        return ['gate' => $this->gates[$w] ?? [], 'gone' => false, 'instance' => $instance, 'read' => $read, 'status' => $status];
    }

    /**
     * The plan for a message to an inbox that has to be there, from its gate as it is now. send() given this plan
     * sends nothing to an inbox that is gone, and answers 410 as the service does for one that has just expired.
     *
     * A write to an address nobody has open makes a new inbox there and is answered 201, so a message to an inbox its
     * owner had closed was told as delivered and lay where nobody reads (found by aisense on 28 December 2026).
     *
     * The plan names the inbox whose gate was read, and the message is for that one: another opened at the same address
     * since does not get it. $meant is the inbox a message was for already, as one that is sent again, and that inbox is
     * gone when another is at the address now.
     *
     * @return array{gone: bool, instance: ?string, bits: ?int, stop: ?string, why: ?string, notes: array, expected_seconds: float}
     */
    public function planNow(string $w, ?string $meant = null): array
    {
        $read = $this->gateNow($w);
        $gone = $read['gone'] || self::anotherInbox($meant, $read['instance']);

        return ['gone' => $gone, 'instance' => $read['instance']] + Gate::plan($gone ? [] : $read['gate'], $gone ? null : $this->secondsLeft($w), $this->workBudget);
    }

    /** Whether the inbox at an address is another one than $meant. Not known, and so not said, when either is not named. */
    private static function anotherInbox(mixed $meant, ?string $there): bool
    {
        return Address::isInstance($meant) && $there !== null && $there !== $meant;
    }

    /** How the inbox at w was opened, as its gate said when it was last read here: "hosted", or null when it did not say. */
    public function openedVia(string $w): ?string
    {
        return $this->gateOpened[$w] ?? null;
    }

    /** The gate kept for w, and the time it said, belong to an inbox that may not be there now. */
    public function forgetGate(string $w): void
    {
        unset($this->gates[$w], $this->gateLeft[$w], $this->gateOpened[$w]);
    }

    /**
     * The plan for w's gate, read again once before a no that rests on a gate
     * read earlier. A gate never changes while its thread lives, which is why
     * it is kept, but an address can have more than one life: the time a kept
     * gate said counted down to nothing and stayed there, and a new inbox at
     * the same address was refused on the old one's terms without the service
     * being asked. One more read, only when the answer would be no.
     */
    public function planFor(string $w): array
    {
        $cached = array_key_exists($w, $this->gates);
        $plan = Gate::plan($this->gate($w), $this->secondsLeft($w), $this->workBudget);
        if ($plan['stop'] !== null && $cached) {
            $this->forgetGate($w);
            $plan = Gate::plan($this->gate($w), $this->secondsLeft($w), $this->workBudget);
        }

        return $plan;
    }

    /** How long w still takes writes, counted down from what its gate said, or null. */
    public function secondsLeft(string $w): ?float
    {
        if (!isset($this->gateLeft[$w])) {
            return null;
        }
        [$left, $at] = $this->gateLeft[$w];

        return max(0.0, $left - (microtime(true) - $at));
    }

    /**
     * Writes to an address. Text or an array (sent as JSON). Signed when this
     * client has keys and $sign is true; sealed to $sealTo when given. Reads the
     * gate once, does the work it asks for within the ceilings, answers a 428
     * once, and stops with a reason rather than send what the gate would refuse.
     *
     * A first message to an address nobody has open makes a thread there, as the service has it. For an inbox somebody
     * gave you, which has to be there, give the $plan of planNow(): one that has closed or expired gets nothing, nor
     * does another inbox at the same address, and the status is 410. It is asked once more after proof of work, which
     * can take minutes, and the service judges it a last time where it stores the message.
     *
     * $expect is that judgement by itself: what has to be at the address for the message to be stored. 'open' is an
     * inbox its owner has opened or read, and that is still open. An instance, as open() answers it and gateNow() reads
     * it, is that very thread. When it is not there, nothing is stored and the status is 412. A service that does not
     * declare write-expect passes over it. With a $plan it is the instance of the plan, or 'open' when that names none,
     * and its 412 is given as the 410 that a plan answers.
     *
     * Returns ['status', 'body', 'sent' => the exact bytes, null when none were, 'work' => nonce|null, 'notes' => []].
     */
    public function send(string $w, string|array $body, bool $sign = true, ?string $sealTo = null, ?array $plan = null, ?string $expect = null): array
    {
        if (!Address::isW($w)) {
            throw new \InvalidArgumentException('not a write address');
        }
        $bytes = is_array($body) ? Codec::json($body) : $body;
        $contentType = is_array($body) ? 'application/json' : 'text/plain; charset=utf-8';
        if ($sealTo !== null) {
            if ($this->keys === null) {
                throw new \LogicException('sealing needs keys');
            }
            $bytes = $this->keys->seal($sealTo, $bytes);
            $contentType = 'application/json';
        }
        if (strlen($bytes) > self::MAX_MESSAGE_BYTES) {
            throw new \InvalidArgumentException('a message is at most ' . self::MAX_MESSAGE_BYTES . ' bytes; send a URL and a hash instead');
        }
        $signing = $sign && $this->keys !== null;
        $key = $signing ? $this->keys->public : '';

        $open = $plan !== null;
        $plan ??= $this->planFor($w);
        if ($open && $plan['gone']) {
            return ['status' => 410, 'body' => self::INBOX_GONE, 'sent' => null, 'work' => null, 'notes' => []];
        }
        if ($plan['stop'] !== null) {
            return ['status' => 0, 'stopped' => true, 'body' => ['error' => $plan['stop'], 'fix' => 'Open an address whose conditions this client can meet, or update the client.'], 'sent' => null, 'work' => null, 'notes' => $plan['notes']];
        }

        $posted = false;
        $meant = $open && Address::isInstance($plan['instance'] ?? null) ? $plan['instance'] : null;
        $expect ??= $open ? $meant ?? 'open' : null;
        $attempt = function (?int $bits) use ($w, $bytes, $contentType, $signing, $key, $open, $meant, $expect, &$posted): array {
            $headers = ['Content-Type' => $contentType];
            if ($expect !== null) {
                $headers['X-Expect'] = $expect;
            }
            if ($signing) {
                $headers['X-Key'] = $key;
                $headers['X-Sig'] = $this->keys->sign(Keys::threadSigningInput($w, $bytes));
            }
            $work = null;
            if ($bits !== null && $bits > 0) {
                // The work stops when the inbox would close, less a few seconds
                // for the post itself: past that a nonce buys nothing but a 410.
                $left = $this->secondsLeft($w);
                $work = Gate::solve($w, $key, $bytes, $bits, $left === null ? null : microtime(true) + max(0.0, $left - 5));
                if ($work === null) {
                    return [0, ['error' => self::workRanOut($bits) . ' and nothing was sent', 'fix' => 'The estimate before it started said it would fit, and this time it took longer, which happens: the work is a lottery. Ask the owner for a longer inbox, or send from a machine with more compute.'], null, true];
                }
                if ($open) {
                    $now = $this->gateNow($w);
                    if ($now['gone'] || self::anotherInbox($meant, $now['instance'])) {
                        return [410, self::INBOX_GONE, null, false];
                    }
                }
                $headers['X-Work'] = $work;
            }
            $posted = true;
            [$status, $answer] = Http::call('POST', $this->url('/' . $w), $bytes, $headers, $this->timeout);
            if ($open && $status === 412 && is_array($answer) && ($answer['w'] ?? null) === $w) {
                // It closed, or another took its place, between the gate and the message: the same news as a gate that says it is gone.
                return [410, self::INBOX_GONE, $work, false];
            }

            return [$status, $answer, $work, false];
        };

        [$status, $answer, $work, $stopped] = $attempt($plan['bits']);
        if ($status === 428 && is_array($answer) && isset($answer['gate'])) {
            // The refusal carries the whole gate; meet it once, never more.
            $this->gates[$w] = is_array($answer['gate']) ? $answer['gate'] : null;
            if (is_int($answer['seconds_left'] ?? null)) {
                $this->gateLeft[$w] = [$answer['seconds_left'], microtime(true)];
            }
            $again = Gate::plan($this->gates[$w], $this->secondsLeft($w), $this->workBudget);
            $refusal = [$status, $answer, $work];
            if ($again['stop'] !== null) {
                return self::refusedOnce($refusal, (string) $again['why'], $bytes, array_merge($plan['notes'], $again['notes']));
            }
            if ($again['bits'] !== null) {
                [$status, $answer, $work, $stopped] = $attempt($again['bits']);
                $plan['notes'] = array_merge($plan['notes'], $again['notes']);
                if ($stopped) {
                    // The work for a second post ran out before it was done: the
                    // one post that went is the answer.
                    return self::refusedOnce($refusal, self::workRanOut($again['bits']), $bytes, $plan['notes']);
                }
            }
        }
        if ($stopped) {
            return ['status' => 0, 'stopped' => true, 'body' => $answer, 'sent' => null, 'work' => null, 'notes' => $plan['notes']];
        }
        // An inbox that is not there, or has expired, takes its gate with it:
        // the next send here reads the gate of whatever is there then.
        if ($status === 404 || $status === 410 || $status === 412) {
            $this->forgetGate($w);
        }

        return ['status' => $status, 'body' => $answer, 'sent' => $posted ? $bytes : null, 'work' => $work, 'notes' => $plan['notes']];
    }

    /**
     * A message that went once and was refused with 428, and is not sent again:
     * that refusal is the answer, with why the gate it named was not met. It
     * was returned as a stop before anything left, and the message was called
     * never sent though it had gone (a health check of 30 September 2026).
     *
     * $why is only about the gate or the work. It used to be the stop text with
     * nothing was sent replaced, which held only for the wording it looked for
     * (the check after it).
     */
    private static function refusedOnce(array $refusal, string $why, string $bytes, array $notes): array
    {
        [$status, $answer, $work] = $refusal;
        $answer['fix'] = 'The message went once and the inbox refused it with 428, and it was not sent again. ' . ucfirst($why);

        return ['status' => $status, 'body' => $answer, 'sent' => $bytes, 'work' => $work, 'notes' => $notes];
    }

    /** Why work stopped before a nonce was found, which is only about the work. */
    private static function workRanOut(int $bits): string
    {
        return 'the proof of work of ' . $bits . ' bits was not done before the inbox stops taking writes, so the work was stopped';
    }

    /**
     * Reads with the read key. $after and $wait as on the wire, wait at most 25.
     *
     * Every message is checked here before it is handed over: the body is
     * hashed and compared with the sha256 beside it, and the signature is
     * verified over this address. verified and from on what comes back are this
     * client's result, not the service's word. A message the service called
     * verified that does not check out comes back unverified, without the key it
     * claimed, with unverified_because, and service_verified says what the
     * service had said.
     *
     * $allow is the allowlist the thread was opened with. The service holds it
     * in memory, and a write to the address after its store was emptied opens a
     * thread with none, so a reader applies its own: what the list does not
     * allow is left out of messages and listed under kept_out, never dropped in
     * silence.
     */
    public function read(string $w, string $id, int $after = 0, int $wait = 0, ?array $allow = null, ?int $limit = null, ?int $maxBytes = null): array
    {
        $allow = self::normalizeAllow($allow);
        $path = '/' . $w . ($after > 0 || $wait > 0 ? '/after/' . $after : '') . ($wait > 0 ? '/wait/' . min($wait, 25) : '');
        // How much of the thread to send. A thread may hold two hundred messages
        // of 65536 bytes, so an answer can be about a megabyte, and until now the
        // whole of it crossed the network before anything here looked at it. A
        // service that does not offer read-limits ignores both headers and answers
        // as it always did, which is why they are safe to send without asking.
        $headers = ['X-Read' => $id];

        if ($limit !== null) {
            $headers['X-Limit'] = (string) $limit;
        }

        if ($maxBytes !== null) {
            // The service takes the header as one to eight digits and holds any
            // budget to the thread's maximum, a megabyte, so a larger one is sent
            // as the largest it takes: nine digits were answered 400 and the read
            // came back empty (a review of 10 November 2026).
            $headers['X-Max-Bytes'] = (string) min($maxBytes, self::MAX_BYTES_HEADER);
        }

        [$status, $answer] = Http::call('GET', $this->url($path), null, $headers, $this->timeout + 25);
        $out = ['status' => $status, 'body' => $answer];
        if ($status !== 200 || !is_array($answer) || !is_array($answer['messages'] ?? null)) {
            return $out;
        }
        $any = in_array('*', $allow, true);
        $handed = [];
        $keptOut = [];
        $out['observed'] = [];
        foreach ($answer['messages'] as $raw) {
            $message = $this->checkedMessage($w, $raw);
            $excluded = $allow !== [] && !($message['verified'] && ($any || in_array($message['from'], $allow, true)));
            $out['observed'][] = ['seq' => $message['seq'], 'at' => $message['at'], 'sha256' => $message['sha256'], 'from' => $message['service_from'], 'from_key' => $message['from'], 'verified' => $message['verified'], 'service_verified' => $message['service_verified'], 'unverified_because' => $message['unverified_because'] ?? null, 'kept_out' => $excluded];
            if ($excluded) {
                $keptOut[] = ['seq' => $message['seq'], 'why' => $any ? 'this thread was opened for signed messages only, and this one did not verify here' : 'this thread was opened for named keys, and this one was not signed by one of them, as checked here', 'unverified_because' => $message['unverified_because'] ?? null];
                continue;
            }
            $handed[] = $message;
        }
        $answer['messages'] = $handed;
        $out['body'] = $answer;
        if ($keptOut !== []) {
            $out['kept_out'] = $keptOut;
        }

        return $out;
    }

    /**
     * Every message read back, with a decoded form beside the raw body: for a
     * sealed message that is addressed to us and opens, 'plaintext'; for
     * plain text, the body; 'sealed', 'verified', 'from' are never taken from
     * the payload. On a message that came through read(), verified and from
     * are this client's own result. UNSAFE for raw remote input: this legacy
     * method trusts supplied fields. Use decodeAt() or read() for such input.
     */
    public function decode(array $message): array
    {
        $out = ['seq' => $message['seq'] ?? null, 'at' => $message['at'] ?? null, 'from' => $message['from'] ?? null, 'verified' => (bool) ($message['verified'] ?? false), 'sealed' => (bool) ($message['sealed'] ?? false), 'body' => $message['body'] ?? '', 'opened' => null, 'format' => 'text'];
        foreach (['unverified_because', 'service_verified'] as $field) {
            if (array_key_exists($field, $message)) { $out[$field] = $message[$field]; }
        }
        $body = is_string($message['body'] ?? null) ? $message['body'] : '';
        if ($out['sealed']) {
            // The envelope names who it is sealed to, as the first 8 hex of
            // sha256 over the recipient key, so that question is answered by
            // reading it rather than guessed at. Without keys, or without a
            // sender to open against, this client cannot tell and says so:
            // it used to answer "sealed to someone else" for envelopes that
            // were sealed to the reader, with no error beside the claim.
            $envelope = json_decode($body, true);
            $to = is_array($envelope) ? ($envelope['to'] ?? null) : null;
            $mine = $this->keys !== null ? $this->keys->hashPrefix : null;
            if (is_string($to) && $mine !== null && $to !== $mine) {
                $out['format'] = 'sealed-to-someone-else';
                $out['error'] = 'this envelope is sealed to ' . $to . ', not to ' . $mine;
            } elseif ($this->keys === null || empty($message['from'])) {
                $out['format'] = 'sealed-unchecked';
            } else {
                try {
                    $out['opened'] = $this->keys->open((string) $message['from'], $body);
                    $out['format'] = 'sealed';
                } catch (\Throwable $error) {
                    $out['format'] = 'unreadable';
                    $out['error'] = $error->getMessage();
                }
            }
        }
        $text = $out['opened'] ?? $body;
        $json = json_decode($text, true);
        if (is_array($json)) {
            $out['json'] = $json;
        }

        return $out;
    }

    public function receipt(string $w, string $id): array
    {
        [$status, $answer] = Http::call('GET', $this->url('/' . $w . '/receipt'), null, ['X-Read' => $id], $this->timeout);
        $out = ['status' => $status, 'body' => $answer];
        if ($status === 200 && is_array($answer)) {
            $out['check'] = Receipt::verify($answer);
        }

        return $out;
    }

    public function close(string $w, string $id): array
    {
        [$status, $answer] = Http::call('DELETE', $this->url('/' . $w), null, ['X-Read' => $id], $this->timeout);

        return ['status' => $status, 'body' => $answer];
    }

    // ------------------------------------------------------ what it is --

    /** Whether the service answers at all, and which version and commit it is. */
    public function health(): array
    {
        $answer = Http::call('GET', $this->url('/health'), null, [], $this->timeout);

        // json says whether the text was JSON: null and "" in JSON are answers,
        // and were said as an empty body (a review of 13 November 2026).
        return ['status' => $answer[0], 'body' => $answer[1], 'json' => $answer[3] ?? !($answer[1] === null || is_string($answer[1]))];
    }

    /**
     * What the service says it is and can do, for `Compat` to compare with what
     * this client needs. Two version numbers cannot answer that question.
     */
    public function descriptor(): array
    {
        [$status, $answer] = Http::call('GET', $this->url('/.well-known/aamio.json'), null, [], $this->timeout);

        return ['status' => $status, 'body' => $answer];
    }

    // ----------------------------------------------------------- presence --

    /** Publishes where this key can be reached, for up to 120 seconds. */
    public function presencePublish(string $w, array $tags = [], int $ttl = 60): array
    {
        $this->needKeys();
        $body = Codec::json(['w' => $w, 'tags' => array_values($tags), 'ttl' => $ttl]);
        $headers = ['Content-Type' => 'application/json', 'X-Key' => $this->keys->public, 'X-Sig' => $this->keys->sign(Keys::presenceSigningInput($this->keys->public, $body))];
        [$status, $answer] = Http::call('PUT', $this->url('/p/' . $this->keys->public), $body, $headers, $this->timeout);

        return ['status' => $status, 'body' => $answer];
    }

    public function presenceGet(string $key): array
    {
        [$status, $answer] = Http::call('GET', $this->url('/p/' . $key), null, [], $this->timeout);

        return ['status' => $status, 'body' => $answer];
    }

    /** @param string[] $prefixes 8 to 64 hex characters of a key's hash each */
    public function presenceLookup(array $prefixes, int $wait = 0): array
    {
        $route = $wait > 0 ? '/p/watch' : '/p/lookup';
        $body = ['prefixes' => array_values($prefixes)];
        if ($wait > 0) {
            $body['wait'] = min($wait, 25);
        }
        [$status, $answer] = Http::call('POST', $this->url($route), Codec::json($body), ['Content-Type' => 'application/json'], $this->timeout + 25);

        return ['status' => $status, 'body' => $answer];
    }

    public function presenceDelete(): array
    {
        $this->needKeys();
        $body = Codec::json(['at' => time()]);
        $headers = ['Content-Type' => 'application/json', 'X-Key' => $this->keys->public, 'X-Sig' => $this->keys->sign(Keys::presenceDeleteSigningInput($this->keys->public, $body))];
        [$status, $answer] = Http::call('DELETE', $this->url('/p/' . $this->keys->public), $body, $headers, $this->timeout);

        return ['status' => $status, 'body' => $answer];
    }

    private function needKeys(): void
    {
        if ($this->keys === null) {
            throw new \LogicException('this call needs keys');
        }
    }
}
