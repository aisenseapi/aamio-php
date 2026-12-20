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
    public string $checkpoint;
    /** @var list<Reader> */
    public array $readers;
    /** Over HTTPS the service has a message when send returns: there is no receipt of the partner's core to wait for. */
    public bool $confirms = false;

    public function __construct(public readonly Runtime $runtime, string $partner, Channel $channel, public readonly int $timeout, ?string $address = null)
    {
        $peer = $runtime->partnerByKey($partner) ?? $runtime->partnerByName($partner);
        if ($peer === null) {
            throw new TransferError('Ukjent partner. Registrer den bekreftede offentlige nøkkelen med aamio partner add.');
        }
        $this->partner = $peer['name'];
        $this->key = $peer['key'];
        if (Transfer::boundPartner($runtime, $this->key)) {
            throw new TransferError('Partneren bruker en lokal transport. Denne versjonen støtter AAMIO-innbokser over HTTP(S).');
        }
        if ($address !== null && $address !== '' && ($runtime->peers[$address] ?? null) !== $this->key) {
            throw new TransferError('Svaradressen er ikke bekreftet for denne partneren. Les først det signerte svaret fra poken.');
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
        Transfer::warn('Innboksen er fornyet, med ny adresse ' . $current->w . '. Den gamle leses til den går ut.');
    }

    /** What to tell the owner when the service says the channel has ended, or null while it holds. */
    public static function ended(Reader $reader, int $status, mixed $page): ?string
    {
        $channel = $reader->channel;
        if ($status === 410) {
            $why = 'er utløpt';
        } elseif ($status === 200 && is_array($page) && (($page['exists'] ?? null) === false || !empty($page['reset'])
            || ($reader->instance && ($page['instance'] ?? null) !== $reader->instance)
            || ($channel->createdAt && ($page['created_at'] ?? null) !== $channel->createdAt))) {
            $why = 'finnes ikke lenger hos tjenesten, eller er erstattet av en annen tråd';
        } else {
            return null;
        }
        if ($channel->label === 'inbox') {
            return 'Innboksen (' . $channel->w . ') ' . $why . '. Start på nytt, så får du en ny innboks.';
        }

        return 'Kanalen ' . $channel->label . ' (' . $channel->w . ') ' . $why . '. Åpne en ny med receive --open-channel, og gi partneren den nye adressen.';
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

    /** One read of each channel, the newest waited on: 'messages', 'empty' or 'limit'. */
    private function readBatch(float $end): string
    {
        $outcome = 'empty';
        foreach ($this->readers as $reader) {
            $newest = $reader === $this->readers[count($this->readers) - 1];
            // Only the newest channel is waited on; an older one is looked at in passing.
            $wait = $newest ? min(3, max(0, (int) ($end - Transfer::now()))) : 0;
            $read = $this->runtime->client->read($reader->channel->w, $reader->channel->readKey, $reader->after, $wait, null, 32);
            $status = (int) $read['status'];
            $page = $read['body'] ?? null;
            if ($status === 429) {
                return 'limit';
            }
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
                throw new TransferError('Kunne ikke lese filkanalen (HTTP ' . $status . ').');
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
                    Transfer::sleep(min($outcome === 'limit' ? $backoff : 0.25, max(0.0, $end - Transfer::now())));
                }
                $backoff = $outcome === 'limit' ? min(8.0, $backoff * 2) : 0.5;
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
                    Transfer::warn('Hoppet over en melding fra ' . $this->partner . ': den oppgir svaradressen ' . $reply . ', som dette hjemmet har bundet til en annen nøkkel. '
                        . 'Ingenting er sendt dit. Partneren kan sende fra en annen kanal.');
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
                    Transfer::warn('Svaradressen fra ' . $this->partner . ' er ikke skrevet ned i dette hjemmet (' . $error->getMessage() . '). Overføringen fortsetter. '
                        . 'Før en send --reply-to til den adressen binder aamio read den.');
                }
            }
            if ($frame['kind'] === 'offer') {
                $this->runtime->saveJson($this->checkpoint, ['w' => $reader->channel->w, 'instance' => $reader->instance, 'seq' => $entry['seq']]);
            }

            return $frame;
        }
        throw new TimedOut('Tidsavbrudd i påvente av ' . implode('/', $kinds) . '. Kontroller begge terminalene.');
    }

    /**
     * What the channels hold now came before this receive started: an offer among it is passed over, as one a sender gave
     * up on may be. The service's count of the thread marks it, so no clock is asked.
     */
    public function startFresh(): void
    {
        foreach ($this->readers as $reader) {
            $read = $this->runtime->client->read($reader->channel->w, $reader->channel->readKey, $reader->after, 0, null, 1);
            $status = (int) $read['status'];
            $page = $read['body'] ?? null;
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
