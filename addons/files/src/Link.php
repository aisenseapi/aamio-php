<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Channel;
use Aamio\Http;
use Aamio\Runtime;
use Aamio\SendFailed;

/**
 * A partner reached through inboxes over HTTPS: the frames go to the partner's address, and come to a channel read here,
 * with a cursor of the transfer's own. The same as aamio-python's aamio_files.transfer.Link in aamio-files 0.4.5.
 */
final class Link
{
    public string $partner;
    public string $key;
    /** The address this side's frames go to: in a receive the one the partner's verified offer named. */
    public ?string $address;
    /** @var list<array<string, mixed>> entries read and not yet looked at */
    public array $pending = [];
    /** @var array<string, true> reply addresses another key holds, each said once */
    private array $heldByOthers = [];
    public bool $followsInbox;
    private bool $silent = false;
    public string $checkpoint;
    /** @var list<Reader> */
    public array $readers;
    /** Over HTTPS the service has a message when send returns: there is no receipt of the partner's core to wait for. */
    public bool $confirms = false;
    /** Offers declined in this receive because they came without a ready request. */
    private int $unasked = 0;
    /** In the ready handshake: each request to the service is given up after READY_ASK seconds and made again. */
    public bool $asking = false;
    // The ready handshake of an inbox transfer. The sender asks within READY_WINDOW seconds, and again after each of
    // READY_GAPS: after 1, 3 and 5 seconds, so a partner that starts a moment later is heard at once, and then every
    // fifth second, the last time 25 s after the first. The receiver answers one request at most READY_ANSWERS times,
    // which is as often as one sender asks, and at most READY_TOTAL times in one receive, declines at most
    // READY_DECLINES offers nobody asked it to be ready for, and having answered waits at least READY_GRACE seconds more
    // for the offer: a sender that heard the answer does not offer to a receiver that left.
    public const READY_WINDOW = 30;
    public const READY_GAPS = [1, 2, 2, 5, 5, 5, 5];
    public const READY_ANSWERS = 8;
    public const READY_TOTAL = 24;
    public const READY_DECLINES = 3;
    public const READY_GRACE = 10;
    // The service has at most READY_ASK seconds for one request of the handshake: the lookup of the partner, the
    // question, the answer, what a read takes beyond its own wait, and the renewal of the own inbox and presence. The
    // core gives a request 40 seconds and a read 65, which is longer than the whole handshake, so one request that never
    // came through held the sender until its window was over, with the other questions unasked. A question that got no
    // answer is asked again: it is the one frame of a transfer that may be.
    public const READY_ASK = 5;

    public function __construct(public readonly Runtime $runtime, string $partner, Channel $channel, public readonly int $timeout, ?string $address = null)
    {
        $peer = $runtime->partnerByKey($partner) ?? $runtime->partnerByName($partner);
        if ($peer === null) {
            throw new TransferError('Unknown partner. Register the confirmed public key with aamio partner add.');
        }
        $this->partner = $peer['name'];
        $this->key = $peer['key'];
        if (Transfer::boundPartner($runtime, $this->key)) {
            throw new TransferError('The partner uses a local transport. This version supports AAMIO inboxes over HTTP(S).');
        }
        if ($address !== null && $address !== '' && ($runtime->peers[$address] ?? null) !== $this->key) {
            throw new TransferError('The reply address is not confirmed for this partner. Read the signed answer to the poke first.');
        }
        $this->address = $address;
        // The inbox is the runtime's, and the runtime renews it before it expires: a new address, while the old one is
        // read on until it ends, since a partner may have written there already.
        $this->followsInbox = $channel->label === 'inbox';
        $after = $channel->after;
        $instance = $channel->instance;
        // A file reader has its own cursor. Chat and other add-ons keep theirs.
        $this->checkpoint = 'files-received-' . hash('sha256', $this->key . "\n" . $channel->label) . '.json';
        $path = $runtime->homeFile($this->checkpoint);
        if (is_file($path)) {
            $saved = json_decode((string) preg_replace('/\A\xEF\xBB\xBF/', '', (string) file_get_contents($path)), true);
            if (is_array($saved) && ($saved['w'] ?? null) === $channel->w && ($instance === null || ($saved['instance'] ?? null) === $instance)) {
                $instance = $saved['instance'] ?? null;
                $after = max($after, (int) ($saved['seq'] ?? 0));
            }
        }
        $this->readers = [new Reader($channel, $after, $instance)];
    }

    /** The newest channel read: the one answers are asked to come to. */
    public function channel(): Channel
    {
        return $this->readers[count($this->readers) - 1]->channel;
    }

    /** Follows the runtime's inbox when it renews it, and reads the old one beside it until it ends. */
    public function keepInbox(): void
    {
        if (!$this->followsInbox) {
            return;
        }
        $current = $this->runtime->ensureInbox();
        if ($current->w === $this->channel()->w) {
            return;
        }
        $reader = new Reader($current, $current->after, $current->instance);
        // Opened by this runtime while this transfer was already waiting, so what is in it came after the start. Without
        // a floor no ready frame counts there, and a receive whose inbox was renewed answers nobody for the rest of its
        // wait, as the Python and Node editions did until the review of 1 January 2027.
        $reader->floor = $current->after;
        $this->readers[] = $reader;
        $this->runtime->publishPresence(true);
        Transfer::warn('The inbox is renewed, with the new address ' . $current->w . '. The old one is read until it expires.');
    }

    /** What to tell the owner when the service says the channel has ended, or null while it holds. */
    public static function ended(Reader $reader, int $status, mixed $page): ?string
    {
        $channel = $reader->channel;
        if ($status === 410) {
            $why = 'has expired';
        } elseif ($status === 200 && is_array($page) && (($page['exists'] ?? null) === false || !empty($page['reset'])
            || ($reader->instance && ($page['instance'] ?? null) !== $reader->instance)
            || ($channel->createdAt && ($page['created_at'] ?? null) !== $channel->createdAt))) {
            $why = 'is no longer at the service, or has been replaced by another thread';
        } else {
            return null;
        }
        if ($channel->label === 'inbox') {
            return 'The inbox (' . $channel->w . ') ' . $why . '. Start again to get a new inbox.';
        }

        return 'The channel ' . $channel->label . ' (' . $channel->w . ') ' . $why . '. Open a new one with receive --open-channel, and give the partner the new address.';
    }

    public function send(array $frame, ?float $deadline = null): void
    {
        try {
            if ($this->address === null) {
                // The selected full key, even if an alias looks like another address.
                [$this->address] = $this->runtime->addressFor($this->runtime->partnerByKey($this->key) ?? ['name' => $this->partner, 'key' => $this->key]);
            }
            if ($deadline !== null && Transfer::now() >= $deadline) {
                throw new Refused('The ready window has closed. This frame was not sent.');
            }
            // The format-3 data frame contains the decryption key. Keep the sealed outbox
            // envelope but never copy this frame to the runtime's cleartext sent archive.
            $archive = $this->runtime->archiveEnabled;
            if ($frame['v'] === 3 && $frame['kind'] === 'data') {
                $this->runtime->archiveEnabled = false;
            }
            try {
                $this->runtime->sendTo($this->address, $this->key, null, 'aamio-files ' . $frame['kind'], ['files' => $frame], $this->channel()->w);
            } finally {
                $this->runtime->archiveEnabled = $archive;
            }
        } catch (\Exception $error) {
            throw RouteMissing::from($error) ?? $error;
        }
    }

    /**
     * One read of a channel, or null when it says nothing about the channel and is to be asked again: a rate limit, a
     * connection that broke, a service or a proxy on its way up. Until 0.5.1 one such answer ended a transfer that had
     * minutes left to wait. Said once for each stretch without an answer.
     *
     * @return array{int, mixed}|null
     */
    private function ask(Reader $reader, int $wait, int $limit): ?array
    {
        $once = fn (): array => $this->runtime->client->read($reader->channel->w, $reader->channel->readKey, $reader->after, $wait, null, $limit);
        $read = $this->asking ? $this->briefly($wait + self::READY_ASK, $once) : $once();
        $status = (int) $read['status'];
        if ($status === 429) {
            return null;
        }
        if ($status === 0 || $status >= 500) {
            if (!$this->silent) {
                Transfer::warn('No answer from aamio (' . ($status === 0 ? 'no connection' : 'HTTP ' . $status) . '). Trying again.');
            }
            $this->silent = true;

            return null;
        }
        $this->silent = false;

        return [$status, $read['body'] ?? null];
    }

    /** One read of each channel, the newest waited on: 'messages', 'empty' or 'again'. */
    private function readBatch(float $end): string
    {
        $outcome = 'empty';
        foreach ($this->readers as $reader) {
            $newest = $reader === $this->readers[count($this->readers) - 1];
            // Only the newest channel is waited on; an older one is looked at in passing.
            $wait = $newest ? min(3, max(0, (int) ($end - Transfer::now()))) : 0;
            $answer = $this->ask($reader, $wait, 32);
            if ($answer === null) {
                return 'again';
            }
            [$status, $page] = $answer;
            $why = self::ended($reader, $status, $page);
            if ($why !== null) {
                if (!$newest) {
                    // A renewed inbox's old address has run out: nothing more can come there.
                    $this->readers = array_values(array_filter($this->readers, static fn (Reader $one): bool => $one !== $reader));
                    continue;
                }
                throw new ChannelGone($why);
            }
            if ($status !== 200 || !is_array($page) || !is_array($page['messages'] ?? null)) {
                throw new TransferError('Could not read the file channel (HTTP ' . $status . ').');
            }
            $reader->instance = isset($page['instance']) && is_string($page['instance']) ? $page['instance'] : null;
            foreach ($page['messages'] as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $seq = $raw['seq'] ?? null;
                if (!is_int($seq) || $seq <= $reader->after) {
                    continue;
                }
                $reader->after = $seq;
                if (($raw['from'] ?? null) === $this->key && ($raw['verified'] ?? null) === true) {
                    $this->pending[] = $this->runtime->readEntry($reader->channel, $raw) + ['_reader' => $reader];
                }
            }
            if ($page['messages'] !== []) {
                $outcome = 'messages';
            }
        }

        return $outcome;
    }

    /**
     * Gives the service at most $seconds for each request made inside. The core's Http takes a stand-in that passes a
     * call on to the network with the time it is to have, and for as long as the work lasts that is one which gives it
     * no more than this. A stand-in that is there already, as a test has, is left as it is.
     */
    public function briefly(int $seconds, callable $work): mixed
    {
        if (Http::$override !== null) {
            return $work();
        }
        $most = max(1, $seconds);
        $pass = null;
        $pass = static function (string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 40) use (&$pass, $most): array {
            Http::$override = null;
            try {
                return Http::call($method, $url, $body, $headers, min($timeout, $most));
            } finally {
                Http::$override = $pass;
            }
        };
        Http::$override = $pass;
        try {
            return $work();
        } finally {
            Http::$override = null;
        }
    }

    /**
     * Whether a frame of the handshake got no answer from the service, which is the core's SendFailed with the outcome
     * unknown: it may have arrived or not. The copy the core keeps to send again is dropped then, since the handshake
     * asks or answers anew and nothing of it is to go out after the transfer is over.
     */
    private function drop(\Throwable $error): bool
    {
        if (!$error instanceof SendFailed || $error->outcome !== 'unknown' || $error->messageId === null) {
            return false;
        }
        try {
            $this->runtime->outboxForget($error->messageId);
        } catch (\Throwable) {
            // The entry stays in the outbox, where aamio outbox shows it.
        }

        return true;
    }

    /** Request listening status using the forthcoming offer's random ID. Never retry an offer or approve storage here. */
    public function awaitReady(array $offer, int $timeout): float
    {
        $this->asking = true;
        try {
            return $this->askReady($offer, $timeout);
        } finally {
            $this->asking = false;
        }
    }

    private function askReady(array $offer, int $timeout): float
    {
        $window = min($timeout, self::READY_WINDOW);
        $deadline = Transfer::now() + $window;
        try {
            $this->startFresh($deadline);
        } catch (TimedOut $error) {
            // The service gave no answer, so nobody was asked: no ready signal, and nothing sent.
            throw new NotReady($error->getMessage() . ' No file offer was sent and nothing was uploaded.', 0, $error);
        }
        $pinned = $this->address;
        $request = Transfer::response('ready_request', $offer);
        foreach ([...self::READY_GAPS, self::READY_WINDOW] as $gap) {
            if (Transfer::now() >= $deadline) {
                break;
            }
            $next = min($deadline, Transfer::now() + $gap);
            $this->address = $pinned;
            try {
                $this->briefly(self::READY_ASK, fn () => $this->send($request, $deadline));
            } catch (RouteMissing $error) {
                $previous = $error->getPrevious();
                if ($this->address !== null || !$previous instanceof \Aamio\Coded || $previous->errorCode() !== 'partner_offline') {
                    throw $error;
                }
                Transfer::sleep($next - Transfer::now());
                continue;
            } catch (SendFailed $failed) {
                // No answer to the question. It may have arrived all the same, so its answer is waited for as after any
                // other question.
                if (!$this->drop($failed)) {
                    throw $failed;
                }
            }
            try {
                // The inbox is looked at after every question, also one that took longer than to the next.
                $now = Transfer::now();
                $this->wait(['ready'], min(max(0.5, $next - $now), max(0.0, $deadline - $now)), $offer);
                if (Transfer::now() < $deadline) {
                    return $deadline;
                }
            } catch (TimedOut) {
                // The peer may have started listening after the request arrived.
            }
        }
        throw new NotReady('No ready signal from ' . $this->partner . ' within ' . (int) $window . ' s. No file offer was sent and nothing was '
            . 'uploaded. ' . $this->partner . ' must be receiving with --ready, with aamio-files 0.6 or later.');
    }

    /**
     * A fresh, valid offer this receive was never asked to be ready for: the partner sends without --ready, or with an
     * aamio-files from before 0.6. It is answered, so that sender stops at once instead of waiting out its time, and the
     * owner here is told why nothing came (the review of 1 January 2027).
     */
    private function declineUnasked(array $frame, string $reply): void
    {
        if ($this->unasked >= self::READY_DECLINES) {
            return;
        }
        ++$this->unasked;
        Transfer::say('Declined an offer from ' . $this->partner . ' that came without a ready request: transfer ' . $frame['id'] . '. '
            . 'This receive uses --ready, so ' . $this->partner . ' must send with --ready too, with aamio-files 0.6 or later.');
        $address = $this->address;
        $this->address = $reply;
        try {
            $this->briefly(self::READY_ASK, fn () => $this->send(Transfer::response('decline', $frame)));
        } catch (\Exception $error) {
            $this->drop($error);
            Transfer::warn($this->partner . ' was not told of it. ' . $error->getMessage());
        } finally {
            $this->address = $address;
        }
    }

    /** One transfer among those a receive has been asked about. */
    private static function nameOf(array $frame): string
    {
        return $frame['v'] . ':' . $frame['id'] . ':' . $frame['sha256'];
    }

    /**
     * The offer of the request answered last. A sender that starts again asks with a new id, and is answered in place of
     * the one that went away: until the review of 1 January 2027 the first request held the receive for the rest of its
     * wait. No request is answered after the wait that was asked for.
     */
    public function readyOffer(int $timeout): array
    {
        // From its first read to the offer a receive that waits to be asked reads and answers as the handshake does.
        $this->asking = true;
        try {
            return $this->offerAsked($timeout);
        } finally {
            $this->asking = false;
        }
    }

    private function offerAsked(int $timeout): array
    {
        $closes = Transfer::now() + $timeout;
        $this->startFresh($closes);
        Transfer::say('Waiting for a file offer from ' . $this->partner . ' ...');
        $asked = null;
        $answers = [];
        $this->unasked = 0;
        $fresh = static function (array $frame) use (&$asked, &$answers, $closes): bool|string {
            if ($frame['kind'] === 'ready_request') {
                return Transfer::now() < $closes && ($answers[self::nameOf($frame)] ?? 0) < self::READY_ANSWERS
                    && array_sum($answers) < self::READY_TOTAL;
            }
            try {
                $frame['v'] === 3 ? BigFile::inspect($frame) : Files::inspect($frame);
            } catch (Invalid) {
                return false;
            }

            return $asked !== null && self::nameOf($frame) === self::nameOf($asked) ? true : 'decline';
        };
        $limit = $closes;
        while (Transfer::now() < $limit) {
            $frame = $this->wait(['ready_request', 'offer'], $limit - Transfer::now(), null, $fresh);
            if ($frame['kind'] === 'offer') {
                return $frame;
            }
            $asked = $frame;
            $answers[self::nameOf($frame)] = ($answers[self::nameOf($frame)] ?? 0) + 1;
            try {
                $this->briefly(self::READY_ASK, fn () => $this->send(Transfer::response('ready', $frame)));
            } catch (SendFailed $failed) {
                // No answer to the answer. If it did not come through the partner asks again, and is answered again.
                if (!$this->drop($failed)) {
                    throw $failed;
                }
            }
            // The partner offers as soon as it hears this. An answer in the last second of the wait was followed by an
            // offer nobody took, and both sides ended without knowing (the review of 1 January 2027).
            $limit = max($limit, Transfer::now() + self::READY_GRACE);
        }
        throw new TimedOut('Timed out waiting for a matching file offer.');
    }

    /**
     * With $fresh, which a ready receive gives, only frames from after the start are looked at, and it says of each
     * whether it is taken (true), passed over (false) or an offer to decline ('decline').
     */
    public function wait(array $kinds, float $seconds, ?array $agreement = null, ?callable $fresh = null): array
    {
        $end = Transfer::now() + $seconds;
        $backoff = 0.5;
        while (Transfer::now() < $end) {
            if ($this->pending === []) {
                $upkeep = function () use ($kinds): void {
                    $this->keepInbox();
                    if ((in_array('offer', $kinds, true) || in_array('ready_request', $kinds, true)) && $this->followsInbox) {
                        // The runtime handles the refresh interval and backs off on refusal.
                        $this->runtime->publishPresence();
                    }
                };
                // An inbox that could not be renewed is read on while it holds, and presence is tried again soon.
                $this->asking ? $this->briefly(self::READY_ASK, $upkeep) : $upkeep();
                $outcome = $this->readBatch($end);
                if ($outcome !== 'messages') {
                    Transfer::sleep(min($outcome === 'again' ? $backoff : 0.25, max(0.0, $end - Transfer::now())));
                }
                $backoff = $outcome === 'again' ? min(8.0, $backoff * 2) : 0.5;
                continue;
            }
            $entry = array_shift($this->pending);
            $reader = $entry['_reader'] ?? $this->readers[count($this->readers) - 1];
            $frame = Transfer::frameOf($entry, $this->key, $kinds, $agreement);
            if ($frame === null) {
                continue;
            }
            if ($frame['kind'] === 'offer' && $reader->floor !== null && ($entry['seq'] ?? 0) <= $reader->floor) {
                Transfer::passedOver($frame);
                continue;
            }
            $reply = is_array($entry['body'] ?? null) ? ($entry['body']['reply_to'] ?? null) : null;
            if (!is_string($reply) || preg_match('/\A[a-z2-7]{20}\z/', $reply) !== 1) {
                continue;
            }
            // Stale or unrelated frames go before their reply address is recorded or the offer checkpoint advanced.
            $verdict = true;
            if ($fresh !== null || in_array($frame['kind'], ['ready_request', 'ready'], true)) {
                if ($reader->floor === null || !is_int($entry['seq'] ?? null) || $entry['seq'] <= $reader->floor
                    || ($frame['kind'] === 'ready' && $reply !== $this->address)) {
                    continue;
                }
                if ($fresh !== null) {
                    $verdict = $fresh($frame);
                    if ($verdict === false) {
                        continue;
                    }
                }
            }
            if (($this->runtime->peers[$reply] ?? $this->key) !== $this->key) {
                // The signature proves who names the address, not who holds it: an address another key is bound to is not
                // answered and not rebound, as in a read. Said once for the address.
                if (!isset($this->heldByOthers[$reply])) {
                    $this->heldByOthers[$reply] = true;
                    Transfer::warn('Skipped a message from ' . $this->partner . ': it names the reply address ' . $reply . ', which this home has bound to another key. '
                        . 'Nothing was sent there. The partner can send from another channel.');
                }
                continue;
            }
            if ($verdict === 'decline') {
                $this->declineUnasked($frame, $reply);
                continue;
            }
            $this->address = $reply;
            if (($this->runtime->peers[$reply] ?? null) === null) {
                // The address a verified frame of the partner's names is the partner's from now on, written down as a read
                // binds it, so a send --reply-to to it after this receive is taken.
                $this->runtime->peers[$reply] = $this->key;
                try {
                    $this->runtime->saveState();
                } catch (\RuntimeException $error) {
                    Transfer::warn('The reply address from ' . $this->partner . ' is not saved in this home (' . $error->getMessage() . '). The transfer continues. '
                        . 'Run aamio read to bind the address before a send --reply-to to it.');
                }
            }
            if ($frame['kind'] === 'offer') {
                $this->runtime->saveJson($this->checkpoint, ['w' => $reader->channel->w, 'instance' => $reader->instance, 'seq' => $entry['seq']]);
            }

            return $frame;
        }
        throw new TimedOut('Timed out waiting for ' . implode('/', $kinds) . '. Check both terminals.');
    }

    /**
     * What the channels hold now came before this receive started: an offer among it is passed over, as one a sender gave
     * up on may be. The service's count of the thread marks it, so no clock is asked. Without that count an old offer
     * would be taken for a new one, so it is asked for until it comes.
     */
    public function startFresh(?float $deadline = null): void
    {
        $end = $deadline ?? Transfer::now() + $this->timeout;
        $backoff = 0.5;
        foreach ($this->readers as $reader) {
            while (($answer = $this->ask($reader, 0, 1)) === null) {
                if (Transfer::now() >= $end) {
                    throw new TimedOut('Timed out waiting for aamio to answer.');
                }
                Transfer::sleep(min($backoff, max(0.0, $end - Transfer::now())));
                $backoff = min(8.0, $backoff * 2);
            }
            [$status, $page] = $answer;
            $why = self::ended($reader, $status, $page);
            if ($why !== null) {
                throw new ChannelGone($why);
            }
            if ($status === 200 && is_array($page) && is_int($page['count'] ?? null)) {
                $reader->floor = $page['count'];
            }
            if ($deadline !== null && ($status !== 200 || !is_int($page['count'] ?? null) || $page['count'] < 0)) {
                throw new TransferError('Cannot establish a fresh listening window for --ready.');
            }
        }
    }

    // Over HTTPS the service carries a file at once: nothing to check before the offer, and no wait longer than asked.
    public function beforeOffer(array $offer): void
    {
    }

    public function phaseSeconds(int $timeout, int $size): float
    {
        return $timeout;
    }

    public function describe(array $offer): ?string
    {
        return null;
    }

    public function replyAddress(): ?string
    {
        return $this->address;
    }

    // And the service has a message when send returns: no receipt to wait for before the program leaves.
    public function answerSeconds(int $timeout): float
    {
        return $timeout;
    }

    public function settle(array $kinds, float $seconds): array
    {
        return [];
    }
}
