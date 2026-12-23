<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Channel;
use Aamio\Runtime;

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
        $this->readers[] = new Reader($current, $current->after, $current->instance);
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

    public function send(array $frame): void
    {
        try {
            if ($this->address === null) {
                // The selected full key, even if an alias looks like another address.
                [$this->address] = $this->runtime->addressFor($this->runtime->partnerByKey($this->key) ?? ['name' => $this->partner, 'key' => $this->key]);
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
        $read = $this->runtime->client->read($reader->channel->w, $reader->channel->readKey, $reader->after, $wait, null, $limit);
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

    public function wait(array $kinds, float $seconds, ?array $agreement = null): array
    {
        $end = Transfer::now() + $seconds;
        $backoff = 0.5;
        while (Transfer::now() < $end) {
            if ($this->pending === []) {
                $this->keepInbox();
                if (in_array('offer', $kinds, true) && $this->followsInbox) {
                    // The runtime handles the refresh interval and backs off on refusal.
                    $this->runtime->publishPresence();
                }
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
    public function startFresh(): void
    {
        $end = Transfer::now() + $this->timeout;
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
