<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Codec;
use Aamio\Runtime;
use Aamio\TransportService;

/**
 * A partner bound to a transport: every frame goes as a message over it, and never over HTTPS instead. What comes over
 * the transport waits in the home. This takes only the partner's sealed frames of this transfer and leaves the rest, a
 * chat message too, to aamio read. There is no reply address on a transport: the binding is the route both ways.
 *
 * This runtime has no threads, so nothing pumps the carriers behind the caller's back: every wait here pumps them, as
 * the core's own waits do. The same as aamio-python's aamio_files.transfer.CarriedLink in aamio-files 0.4.5.
 */
final class CarriedLink
{
    public string $partner;
    public string $key;
    private string $pk;
    private TransportService $service;
    /** @var array<string, true> marks of what waited in the home before this receive started */
    private array $stale = [];
    /** @var array<string, true> offers passed over and said, by mark */
    private array $said = [];
    /** @var array<string, array> what this transfer sent that has no receipt yet, by the core's mark */
    private array $sent = [];
    /** @var array<string, true> the frames sent a second time, each once */
    private array $again = [];
    /** @var array<string, true> what the core turned away of the partner's, said once */
    private array $turned = [];
    /** A receipt is the partner's core saying it has the message: over a transport the host waits for it and says so. */
    public bool $confirms = true;

    public function __construct(public readonly Runtime $runtime, array $peer, public readonly int $timeout, public readonly int $maxSeconds = Transfer::MAX_SECONDS)
    {
        $this->partner = $peer['name'];
        $this->key = $peer['key'];
        $this->pk = Codec::unb64url($this->key);
        $service = $runtime->transportService();
        // Check the required transport methods before starting a transfer.
        foreach (['limits', 'outcome', 'refused', 'drain', 'entries', 'taken'] as $name) {
            if ($service === null || !method_exists($service, $name)) {
                throw new TransferError(Core::tooOld());
            }
        }
        $this->service = $service;
        // The transport runs while this process holds the home, so the partner's frames have somewhere to come.
        $this->service->start();
    }

    /** Seconds of waiting with the transports pumped meanwhile. */
    private function pause(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        $this->service->wait(static fn (): bool => false, Transfer::now() + $seconds);
    }

    /** What waits in the home now came before this receive started: an offer among it is passed over. */
    public function startFresh(): void
    {
        $this->stale = [];
        foreach ($this->service->entries() as $entry) {
            $this->stale[(string) $entry['mark']] = true;
        }
    }

    public function limits(int $size = 0): array
    {
        return $this->service->limits($this->pk, $size);
    }

    public function send(array $frame): void
    {
        try {
            $sent = $this->runtime->send($this->key, 'aamio-files ' . $frame['kind'], ['files' => $frame]);
        } catch (\Exception $error) {
            throw RouteMissing::from($error) ?? $error;
        }
        if (($sent['status'] ?? null) === 'unknown') {
            if (in_array($sent['ended'] ?? null, Transfer::ENDED, true)) {
                $this->sendAgain($frame, (string) $sent['ended']);

                return;
            }
            throw new TransferError(($sent['via'] ?? 'Transporten') . ' fikk ingen kvittering for ' . $frame['kind'] . ', og partneren kan ha fått det eller ikke. Se aamio transport list før nytt forsøk.');
        }
        if (($sent['status'] ?? null) !== 'confirmed' && !empty($sent['mark'])) {
            // The core goes on sending it while this program runs: what becomes of it is looked at in watch.
            $this->sent[(string) $sent['mark']] = $frame;
        }
    }

    /**
     * A frame the partner's aamio answered that it did not store, or whose session that aamio does not know: it goes once
     * more, and the core takes a new session for it. A second such answer for the same frame ends the transfer.
     */
    private function sendAgain(array $frame, string $ended): void
    {
        $what = $frame['kind'] . ':' . ($frame['id'] ?? '');
        if (isset($this->again[$what])) {
            throw new TransferError($this->partner . 's aamio tok ikke imot ' . $frame['kind'] . ' i en ny samtale heller. Start begge sider på nytt, og prøv igjen.');
        }
        $this->again[$what] = true;
        $why = $ended === 'not_stored'
            ? $this->partner . 's aamio tok ikke imot ' . $frame['kind'] . ', fordi samtalen den gikk i, var utløpt der.'
            : $this->partner . 's aamio kjenner ikke samtalen ' . $frame['kind'] . ' gikk i, og kan ha fått den eller ikke.';
        Transfer::warn($why . ' Sender på nytt i en ny samtale.');
        $this->send($frame);
    }

    /**
     * What has happened meanwhile to what this transfer sent, and to what the partner sent: a frame the partner's aamio
     * did not store goes again, one whose tries are used ends the transfer, and a message of the partner's that the core
     * here turned away is said, once.
     */
    private function watch(): void
    {
        foreach ($this->sent as $mark => $frame) {
            $now = $this->service->outcome((string) $mark);
            if ($now['status'] === 'confirmed') {
                unset($this->sent[$mark]);
            } elseif ($now['status'] === 'unknown') {
                unset($this->sent[$mark]);
                if (in_array($now['ended'] ?? null, Transfer::ENDED, true)) {
                    $this->sendAgain($frame, (string) $now['ended']);
                } else {
                    throw new TransferError('Det kom ingen kvittering for ' . $frame['kind'] . ' fra ' . $this->partner . ', og alle forsøkene er brukt. '
                        . 'Partneren kan ha fått det eller ikke. Se aamio transport list før nytt forsøk.');
                }
            }
        }
        foreach ($this->service->refused($this->pk) as $refusal) {
            $what = $refusal['session'] . ':' . $refusal['code'];
            if (isset($this->turned[$what]) || !isset(Transfer::TURNED_AWAY[$refusal['code']])) {
                continue;
            }
            $this->turned[$what] = true;
            $told = $refusal['answered'] ? $this->partner . 's aamio får beskjed om det.' : $this->partner . 's aamio får ikke beskjed om det over transporten.';
            Transfer::warn('En melding fra ' . $this->partner . ' ble avvist her: ' . Transfer::TURNED_AWAY[$refusal['code']] . '. ' . $told);
        }
    }

    public function wait(array $kinds, float $seconds, ?array $agreement = null): array
    {
        $end = Transfer::now() + $seconds;
        while (Transfer::now() < $end) {
            $this->watch();
            foreach ($this->service->entries() as $entry) {
                $frame = Transfer::frameOf($entry, $this->key, $kinds, $agreement);
                if ($frame === null) {
                    continue;
                }
                $mark = (string) $entry['mark'];
                if ($frame['kind'] === 'offer' && isset($this->stale[$mark])) {
                    if (!isset($this->said[$mark])) {
                        $this->said[$mark] = true;
                        Transfer::passedOver($frame);
                    }
                    continue;
                }
                $this->service->taken([$mark]);
                // The partner's next frame shows that what went before it arrived: no receipt is waited for any more.
                $this->sent = [];

                return $frame;
            }
            $this->pause(min(0.5, max(0.0, $end - Transfer::now())));
        }
        throw new TransferError('Tidsavbrudd i påvente av ' . implode('/', $kinds) . '. Kontroller begge terminalene.');
    }

    /**
     * Seconds the frames of the transfer of a file of $size bytes take on the medium at the rate the transport gave: the
     * data, and the three small messages at the least they are. The waits, the core's own answers and frames sent again
     * come on top.
     */
    public function least(int $size): float
    {
        return $this->limits(Transfer::carriedSize($size))['least'] + 3 * $this->limits(Transfer::SMALL_LEAST)['least'];
    }

    /**
     * Stops before the offer when the medium cannot carry the file in one message, goes readable, or its frames alone would
     * take longer than the owner allows; else says how long they take.
     */
    public function beforeOffer(array $offer): void
    {
        $need = Transfer::carriedSize($offer['size']);
        $said = $this->limits($need);
        $route = $said['via'] . ' (profilen ' . $said['profile'] . ')';
        if (!$said['sealed']) {
            throw new Refused('Ruten til ' . $this->partner . ' over ' . $route . ' er lesbar, og filer sendes bare forseglet. Bind partneren med en forseglet profil.');
        }
        if ($need > $said['max_content']) {
            $most = max(0, 3 * intdiv($said['max_content'] - Transfer::carriedSize(0), 4));
            throw new Refused('Fila er for stor for ' . $route . ': ' . $offer['size'] . ' byte, og høyst ' . $most . ' byte går i én melding der med rammer på ' . $said['frame'] . ' byte. Ingenting er sendt.');
        }
        // The time the frames take is the least a transfer takes, and what the owner's limit is held against.
        $seconds = $this->least($offer['size']);
        if ($seconds > $this->maxSeconds) {
            throw new Refused('Rammene bruker ' . Transfer::spoken($seconds) . ' over ' . $route . ', og grensen er ' . $this->maxSeconds . ' s. Hev den med --max-seconds, eller send en mindre fil. Ingenting er sendt.');
        }
        Transfer::say('Over ' . $said['via'] . ': rammene bruker ' . Transfer::spoken($seconds) . ' på mediet. Venting og rammer som sendes på nytt, kommer i tillegg.');
    }

    /** The wait for the file and its receipt: as long as asked, and at least three times what a send of it waits. */
    public function phaseSeconds(int $timeout, int $size): float
    {
        return max($timeout, (int) ceil(3 * $this->limits(Transfer::carriedSize($size))['seconds']));
    }

    /** The wait for the receipt of this side's last message: as long as asked, and at least three times a small message's. */
    public function answerSeconds(int $timeout): float
    {
        return max($timeout, (int) ceil(3 * $this->limits(Transfer::SMALL_CONTENT)['seconds']));
    }

    public function describe(array $offer): ?string
    {
        return 'Via: ' . $this->service->limits($this->pk)['via'] . ', ' . Transfer::spoken($this->least($offer['size'])) . ' på mediet';
    }

    /** null: there is no reply address on a transport, where the binding is the route both ways. */
    public function replyAddress(): ?string
    {
        return null;
    }

    /**
     * Before the program leaves. The frames of $kinds this transfer sent are waited for until each has its receipt, for
     * $seconds at the most: the core sends them again only while this process runs. Then what the core has queued is let
     * go out, as the receipt it owes for the partner's last message. Gives the kinds that have no receipt yet.
     */
    public function settle(array $kinds, float $seconds): array
    {
        $end = Transfer::now() + $seconds;
        while (true) {
            $this->watch();
            $left = [];
            foreach ($this->sent as $frame) {
                if (in_array($frame['kind'], $kinds, true)) {
                    $left[] = $frame['kind'];
                }
            }
            if ($left === [] || Transfer::now() >= $end) {
                break;
            }
            $this->pause(min(0.5, max(0.0, $end - Transfer::now())));
        }
        $this->service->drain(max(1.0, min($seconds, $this->limits(Transfer::SMALL_CONTENT)['seconds'])));

        return $left;
    }
}
