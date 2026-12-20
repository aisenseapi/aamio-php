<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Addons;
use Aamio\Channel;
use Aamio\Runtime;

/**
 * Terminal host for one file transfer. The normal aamio runtime carries the authenticated dialogue.
 *
 * The program aamio-files: send one small file to a confirmed partner, or wait for one offer and take it after the
 * owner's yes or a rule the owner wrote. The same as aamio-python's aamio_files.transfer in aamio-files 0.4.5: the same
 * frames in the same order, the same words on the terminal and the same exit codes, so a sender of one edition and a
 * receiver of another make one transfer. It needs the runtime of aisenseapi/aamio 0.4.13 or later, and calls this
 * add-on through the core, as aamio addon files does, so the add-on runs as it is enabled in the home.
 */
final class Transfer
{
    public const ADDRESS = '/\A[a-z2-7]{20}\z/';
    // Over a transport: the most content counted for each of the small messages (offer, accept, saved) where a wait is
    // worked out, the least where the time their frames take is, and the most seconds those frames may take there unless
    // the owner gives more with --max-seconds.
    public const SMALL_CONTENT = 512;
    public const SMALL_LEAST = 200;
    public const MAX_SECONDS = 600;
    // Why a frame is over before its receipt, as the core's ended says it when a receipt of the partner's aamio ended it
    // (contract 3, A7.1). Either way the core sends it no more, and a frame of a transfer may come twice: the other side
    // takes each kind once.
    public const ENDED = ['not_stored', 'session_unknown', 'session_unknown_other'];
    // What the core here turned away of the partner's, where it cost a message, as the terminal says it.
    public const TURNED_AWAY = [
        'carry_session_expired' => 'samtalen den kom i, var utløpt her: den ble åpnet før dette programmet startet, eller har levd lenger enn profilen gir',
        'carry_session_unknown' => 'aamio her kjenner ikke samtalen den kom i',
        'carry_too_large' => 'den var større enn profilen for partneren tar',
        'carry_rate_limited' => 'partneren har sendt mer på ett minutt enn aamio tar imot',
    ];
    // The add-on's refusals, by reason, as the terminal says them.
    public const REFUSED = [
        'file_limit' => 'Velg en vanlig fil på høyst 16384 byte.',
        'invalid_name' => 'Bruk et kort filnavn med bokstaver, sifre, mellomrom, punktum, bindestrek eller understrek.',
        'invalid_offer' => 'Tilbudet er ikke et gyldig tilbud i versjon 1 på høyst 16384 byte.',
        'content_changed' => 'Innholdet stemmer ikke med tilbudet som ble godtatt. Lag et nytt tilbud.',
        'wrong_transfer' => 'Datapakken hører ikke til tilbudet som ble godtatt.',
        'bad_length' => 'Datapakken er ikke hel. Be om den på nytt.',
        'bad_encoding' => 'Datapakken er ikke gyldig base64. Be om den på nytt.',
        'name_in_use' => 'Sjekk fila i mottaksmappa, eller velg en annen mappe. Ingen fil ble overskrevet.',
    ];
    // The refusals of an offer that are about the file chosen: the send stops before anything is sent, with code 2.
    public const NOT_OFFERED = ['file_limit', 'invalid_name'];
    // A file over 16 KiB is checked here and not by the add-on's process, so its refusals are said here too.
    private const REFUSED_LARGE = ['file_limit' => 'Velg en vanlig fil på høyst 16 MiB (16777216 byte).'] + self::REFUSED;

    public const USAGE = 'usage: aamio-files [-h] [--home HOME] [--channel CHANNEL] [--timeout TIMEOUT] [--log FIL] {send,receive} ...';
    private const STORAGE_USAGE = ' [--big-files-storage PROVIDER] [--allow-storage]';
    private const STORAGE_HELP = "  --big-files-storage PROVIDER\n"
        . "                        over 16 KiB: aisense (standard), custom, webdav, folder eller off\n"
        . "  --allow-storage       godkjenn ekstern lagring for denne overføringen med valgt partner\n";
    public const USAGE_SEND = 'usage: aamio-files send [-h] [--reply-to REPLY_TO] [--max-seconds MAX_SECONDS]' . self::STORAGE_USAGE . ' partner file';
    public const USAGE_RECEIVE = 'usage: aamio-files receive [-h] [--accept-if REGEL] [--open-channel] [--ttl TTL] [--handover-to ADRESSE]' . self::STORAGE_USAGE . ' partner directory';
    public const HELP = self::USAGE . "\n\n"
        . "Send én liten fil direkte eller opptil 16 MiB med godkjent ekstern lagring. Mottak krever en bekreftet AAMIO-partner.\n\n"
        . "positional arguments:\n"
        . "  {send,receive}\n"
        . "    send                tilby en fil til en partner\n"
        . "    receive             vent på tilbud og bekreft på terminalen\n\n"
        . "options:\n"
        . "  -h, --help            show this help message and exit\n"
        . "  --home HOME\n"
        . "  --channel CHANNEL     egen mottakskanal, for eksempel kanalen fra en poke\n"
        . "  --timeout TIMEOUT     sekunder per ventefase (standard 180)\n"
        . "  --log FIL             skriv én JSON-linje per hendelse i overføringen til denne fila; uten valget skrives ingen logg\n";
    public const HELP_SEND = self::USAGE_SEND . "\n\n"
        . "positional arguments:\n"
        . "  partner\n"
        . "  file\n\n"
        . "options:\n"
        . "  -h, --help            show this help message and exit\n"
        . "  --reply-to REPLY_TO   partnerens kjente skriveadresse: fra et bekreftet poke-svar, eller den receive viser som Svaradresse når partneren har sendt et tilbud\n"
        . "  --max-seconds MAX_SECONDS\n"
        . "                        over en lokal transport: stopp før tilbudet når rammene alene ville brukt lenger på mediet (standard 600)\n"
        . self::STORAGE_HELP;
    public const HELP_RECEIVE = self::USAGE_RECEIVE . "\n\n"
        . "positional arguments:\n"
        . "  partner\n"
        . "  directory\n\n"
        . "options:\n"
        . "  -h, --help            show this help message and exit\n"
        . "  --accept-if REGEL     godta uten spørsmål når tilbudet passer, for eksempel name=rapport-*.txt,max-bytes=4096 eller sha256=…; kan gis flere ganger, og et tilbud ingen regel passer, avslås\n"
        . "  --open-channel        åpne en ny kanal bare partneren kan skrive til, og vent på tilbudet der\n"
        . "  --ttl TTL             levetiden til kanalen fra --open-channel, 30 til 3600 sekunder (standard 1800)\n"
        . "  --handover-to ADRESSE\n"
        . "                        med --open-channel: send kanalens adresse forseglet og signert til denne skriveadressen\n"
        . self::STORAGE_HELP;

    /** The runtime of the transfer under way, closed if the owner stops the program. */
    private static ?Runtime $running = null;

    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    public static function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1e6));
        }
    }

    public static function say(string $text): void
    {
        fwrite(STDOUT, $text . "\n");
    }

    public static function warn(string $text): void
    {
        fwrite(STDERR, $text . "\n");
    }

    /**
     * The time frames take on a medium, as the terminal says it: whole seconds they have used for certain, so never more
     * than they take, and never at least 0 s.
     */
    public static function spoken(float $seconds): string
    {
        return $seconds < 1 ? 'under ett sekund' : 'minst ' . (int) $seconds . ' s';
    }

    /** The bytes of content the data message of a file of $size bytes takes over a transport: its body as the core sends it. */
    public static function carriedSize(int $size): int
    {
        $packet = ['v' => 1, 'kind' => 'data', 'id' => str_repeat('0', 32), 'sha256' => str_repeat('0', 64), 'base64' => str_repeat('A', 4 * intdiv($size + 2, 3))];
        $body = ['from' => str_repeat('0', 8), 'text' => 'aamio-files data', 'data' => ['files' => $packet], 'seen' => str_repeat('0', 64)];

        return strlen((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Whether a value of a message the core read is an object of JSON: an array that is no list, or an object kept as one. */
    private static function mapping(mixed $value): bool
    {
        return (is_array($value) && $value !== [] && !array_is_list($value)) || $value instanceof \stdClass;
    }

    /**
     * The files frame a message carries when it is one this transfer waits for: sealed, signed, verified, from the
     * partner's key, of one of $kinds and, with an agreement, of the same transfer. null otherwise.
     */
    public static function frameOf(array $entry, string $key, array $kinds, ?array $agreement = null): ?array
    {
        if (($entry['verified'] ?? null) !== true || ($entry['encrypted'] ?? null) !== true || ($entry['signed'] ?? null) !== true
            || !empty($entry['replay']) || !empty($entry['replay_unknown']) || ($entry['from_key'] ?? null) !== $key) {
            return null;
        }
        $body = $entry['body'] ?? null;
        $data = self::mapping($body) ? self::field($body, 'data') : null;
        $frame = self::mapping($data) ? self::field($data, 'files') : null;
        if (!is_array($frame) || !in_array($frame['v'] ?? null, [1, 3], true)
            || !in_array($frame['kind'] ?? null, $kinds, true)) {
            return null;
        }
        if ($agreement !== null && ($frame['v'] !== ($agreement['v'] ?? 1)
            || ($frame['id'] ?? null) !== $agreement['id'] || ($frame['sha256'] ?? null) !== $agreement['sha256'])) {
            return null;
        }
        if ($frame['kind'] !== 'offer' && $frame['kind'] !== 'data' && !Files::sameKeys($frame, ['v', 'kind', 'id', 'sha256'])) {
            return null;
        }

        return $frame;
    }

    private static function field(array|\stdClass $object, string $name): mixed
    {
        if ($object instanceof \stdClass) {
            return property_exists($object, $name) ? $object->{$name} : null;
        }

        return $object[$name] ?? null;
    }

    /** What stopped a transfer, as the terminal says it. */
    private static function said(\Throwable $error): string
    {
        return $error instanceof Invalid ? self::REFUSED_LARGE[$error->reason] ?? $error->getMessage() : $error->getMessage();
    }

    public static function passedOver(array $frame): void
    {
        self::say('Hoppet over et tilbud som kom før mottaket startet: overføring ' . ($frame['id'] ?? '') . '. Avsenderen kan sende det på nytt.');
    }

    public static function response(string $kind, array $agreement): array
    {
        return Files::control($kind, $agreement);
    }

    /** Whether the partner is reached over a transport bound to it, as aamio send reaches it, and never over HTTPS. */
    public static function boundPartner(Runtime $runtime, string $key): bool
    {
        $service = $runtime->transportService();

        return $service !== null && $service->config->routes($key) !== [];
    }

    /**
     * The last wait, after a transfer is decided: the kinds of this side's last word that have no receipt yet, as settle
     * gives them. What stops the wait is said and changes nothing that was decided before it.
     */
    private static function unconfirmed(Link|CarriedLink $link, array $kinds, int $timeout): array
    {
        try {
            return $link->settle($kinds, $link->answerSeconds($timeout));
        } catch (\Exception $error) {
            self::warn($error->getMessage());

            return [];
        }
    }

    public static function sendFile(Link|CarriedLink $link, Addon $addon, string $path, int $timeout, ?TransferLog $log = null,
        string $provider = 'aisense', bool $allowed = false): bool
    {
        $log ??= new TransferLog(null);
        $file = realpath($path);
        if ($file === false) {
            throw FileIo::missing($path);
        }
        $storage = null;
        if (is_file($file) && @filesize($file) > Files::LIMIT) {
            if ($link instanceof CarriedLink || $provider === 'off') {
                throw new Refused('Fila er større enn 16 KiB. Ekstern lagring er slått av eller partneren bruker lokal transport.');
            }
            $storage = new Storage($provider, null, Storage::secondsFor($timeout));
            try {
                $offer = BigFile::offer($file, $storage);
            } catch (Invalid $error) {
                throw new Refused(self::said($error));
            }
            self::say($storage->notice());
            if (!$allowed && (!stream_isatty(STDIN) || strtolower(trim((string) self::askLine(
                'Bruke ekstern lagring for ' . $offer['name'] . ' til ' . $link->partner . ' (' . $link->key . ')? Skriv ja for å godta: '))) !== 'ja')) {
                throw new Refused('Ekstern lagring er ikke godkjent. Ingenting er sendt.');
            }
        } else {
            $offer = $addon->call('offer', $file);
        }
        $link->beforeOffer($offer);
        try {
            $link->send($offer);
        } catch (RouteMissing $error) {
            throw new TransferError('Fant ingen bekreftet rute til ' . $link->partner . '. Tilbudet ble ikke sendt. ' . $error->getMessage(), 0, $error);
        }
        $log->event('offer_sent', $offer);
        self::say('Tilbud sendt til ' . $link->partner . ': ' . $offer['name'] . ' (' . $offer['size'] . ' byte), overføring ' . $offer['id'] . '.');
        try {
            // saved at once: the partner has the file from an offer before this one, whose receipt was lost on the way.
            $decision = $link->wait($storage === null ? ['accept', 'decline'] : ['accept', 'decline', 'saved'], $timeout, $offer);
        } catch (TimedOut $error) {
            if ($storage === null) {
                throw $error;
            }
            // An aamio-files from before format 3 passes the offer over without a word on either side.
            throw new TransferError($error->getMessage() . ' Har ' . $link->partner . ' en eldre aamio-files, tar den ikke imot filer over 16 KiB.', 0, $error);
        }
        if ($decision['kind'] === 'decline') {
            $log->event('declined_by_peer');
            self::say('Mottakeren avslo. Ingen filinnhold sendt.');
            // The receipt the core owes for the answer goes out before the transport stops.
            self::unconfirmed($link, [], $timeout);

            return false;
        }
        if ($decision['kind'] === 'saved') {
            self::unconfirmed($link, [], $timeout);
            self::say($link->partner . ' har fila fra før, så den ble ikke lastet opp på nytt.');

            return self::confirmed($link, $offer, $log);
        }
        $log->event('accepted');
        try {
            $packet = $storage === null ? $addon->call('pack', $file, PyJson::compact($offer)) : BigFile::pack($file, $offer, $storage);
        } catch (TransferError|FileIo|Invalid $error) {
            $link->send(self::response('cancel', $offer));
            if (self::unconfirmed($link, ['cancel'], $timeout) !== []) {
                self::warn('Avbruddet er ikke kvittert av ' . $link->partner . ', som kan stå og vente på filinnholdet.');
            }
            throw $error;
        }
        if ($storage !== null && $link instanceof Link) {
            // The upload took its time, and the partner answers at the address this message names.
            $link->keepInbox();
        }
        $link->send($packet);
        $log->event('data_sent');
        try {
            $result = $link->wait(['saved', 'failed'], $link->phaseSeconds($timeout, $offer['size']), $offer);
        } catch (\RuntimeException $error) {
            throw new TransferError('Filinnholdet ble sendt. Lagring er ubekreftet. ' . $error->getMessage() . ($storage === null ? ''
                : ' Send den samme fila en gang til mens ' . $link->partner . ' tar imot. Har ' . $link->partner . ' den alt, kommer bekreftelsen uten ny opplasting.'), 0, $error);
        }
        // The partner's last word has come. The receipt the core owes for it goes out before the transport stops.
        self::unconfirmed($link, [], $timeout);
        if ($result['kind'] === 'failed') {
            $log->event('failed_by_peer');
            throw new TransferError('Mottakeren klarte ikke å lagre og kontrollere filen.');
        }

        return self::confirmed($link, $offer, $log);
    }

    private static function confirmed(Link|CarriedLink $link, array $offer, TransferLog $log): bool
    {
        $log->event('saved_receipt');
        self::say('Mottatt av ' . $link->partner . ': ' . $offer['name'] . '  SHA-256 ' . $offer['sha256']);

        return true;
    }

    /** A line the owner types, or null at the end of input. */
    public static function askLine(string $prompt): ?string
    {
        fwrite(STDOUT, $prompt);
        $line = fgets(STDIN);

        return $line === false ? null : $line;
    }

    /** @param list<array> $rules */
    public static function receiveFile(Link|CarriedLink $link, Addon $addon, string $directory, int $timeout, ?callable $confirm = null,
        array $rules = [], ?TransferLog $log = null, string $provider = 'aisense', bool $allowed = false): bool
    {
        $log ??= new TransferLog(null);
        $confirm ??= [self::class, 'askLine'];
        $folder = realpath($directory);
        if ($folder === false) {
            throw FileIo::missing($directory);
        }
        if (!is_dir($folder)) {
            throw new TransferError('Velg en eksisterende mottaksmappe.');
        }
        $link->startFresh();
        self::say('Venter på filtilbud fra ' . $link->partner . ' ...');
        $frame = $link->wait(['offer'], $timeout);
        $offer = $frame['v'] === 3 ? BigFile::inspect($frame) : $addon->call('inspect', PyJson::compact($frame));
        $log->event('offer_received', $offer);
        $storage = $stored = null;
        if ($offer['v'] === 3) {
            try {
                if ($provider !== 'off' && $offer['provider'] !== $provider) {
                    throw new Refused($link->partner . ' tilbyr fila gjennom ' . $offer['provider'] . ', og her er ' . $provider
                        . ' valgt. Velg det samme i begge ender med --big-files-storage.');
                }
                if ($link instanceof CarriedLink || $offer['provider'] !== $provider || ($rules !== [] ? !$allowed : !stream_isatty(STDIN))) {
                    throw new Refused('Ekstern lagring med ' . $offer['provider'] . ' er ikke godkjent for denne overføringen.');
                }
                $storage = new Storage($provider, $folder, Storage::secondsFor($timeout));
                // The same file offered again, as after a receipt that was lost: it is here, and nothing is fetched.
                $stored = BigFile::already($offer, $folder);
            } catch (Refused $error) {
                $log->event('declined');
                $link->send(self::response('decline', $offer));
                self::unconfirmed($link, ['decline'], $timeout);
                throw $error;
            }
        }
        // Another file has the name, and it is never overwritten: no content is asked for, on any medium.
        $taken = $stored === null && Files::occupied($offer, $folder);
        $via = $stored !== null || ($taken && $storage !== null) ? null : ($storage?->notice() ?? $link->describe($offer));
        // The address the offer asked for answers at is the one a send --reply-to back to this partner takes.
        $reply = $link->replyAddress();
        self::say('Avsender: ' . $link->partner . ' (' . $link->key . ")\n" . (is_string($reply) ? 'Svaradresse: ' . $reply . "\n" : '')
            . 'Overføring: ' . $offer['id'] . "\nFil: " . $offer['name'] . ' (' . $offer['size'] . " byte)\n" . (is_string($via) ? $via . "\n" : '')
            . 'SHA-256: ' . $offer['sha256'] . "\nMål: " . $folder . DIRECTORY_SEPARATOR . $offer['name']);
        if ($rules !== []) {
            // The owner's own rules answer in place of the question; an offer none of them fits is declined.
            [$approved, $why] = AcceptRules::decide($rules, $offer);
            if (!$approved || !$taken) {
                self::say(($approved ? 'Godtatt: ' : 'Avslått: ') . $why);
            }
        }
        if ($taken && ($rules === [] || $approved)) {
            [$approved, $why] = [false, 'navnet er i bruk i mottaksmappa'];
            self::say('Avslått: mottaksmappa har en annen fil med navnet ' . $offer['name'] . ', og den blir ikke overskrevet. '
                . 'Flytt den eller velg en annen mappe, og be ' . $link->partner . ' sende på nytt.');
        } elseif ($rules === []) {
            $why = 'spørsmålet på terminalen';
            $question = $stored !== null ? 'Fila ligger der fra før. Bekrefte det til ' . $link->partner . '?'
                : ($storage === null ? 'Lagre filen?' : 'Hente fra ekstern lagring og lagre fila?');
            $line = $confirm($question . ' Skriv ja for å godta: ');
            $approved = is_string($line) && strtolower(trim($line)) === 'ja';
        }
        $log->event($approved ? 'approved' : 'declined', null, ['rule' => $why]);
        if (!$approved) {
            $link->send(self::response('decline', $offer));
            self::say('Avslått.');
            if (self::unconfirmed($link, ['decline'], $timeout) !== []) {
                self::warn('Avslaget er ikke kvittert av ' . $link->partner . '. Det ligger i utboksen og sendes igjen neste gang aamio kjører i dette hjemmet, '
                    . 'og når bare fram mens kommandoen hos ' . $link->partner . ' fortsatt venter.');
            }

            return false;
        }
        if ($stored !== null) {
            $log->event('saved_local', null, ['path' => $stored['path'], 'already' => true]);
            self::say('Fila lå der fra før, og er kontrollert: ' . $stored['path']);
        } else {
            $stored = self::fetch($link, $addon, $offer, $storage, $folder, $timeout, $log);
            $log->event('saved_local', null, ['path' => $stored['path'] ?? null]);
            self::say('Lagret og kontrollert: ' . ($stored['path'] ?? ''));
        }
        // The sender waits for this word, and the core sends it again only while this program runs: it stays until the
        // receipt for it has come. Over HTTPS the service has the message when send returns.
        try {
            $link->send($stored['receipt']);
            $log->event('receipt_sent');
            $waited = $link->answerSeconds($timeout);
            $left = $link->settle(['saved'], $waited);
        } catch (\Exception $error) {
            if ($link->confirms !== true) {
                throw $error;
            }
            $log->event('receipt_unconfirmed');
            throw new Unconfirmed('Fila er lagret og kontrollert her, men det er ikke bekreftet at ' . $link->partner . ' har fått beskjeden om det. ' . $error->getMessage(), 0, $error);
        }
        if ($left !== []) {
            $log->event('receipt_unconfirmed');
            throw new Unconfirmed('Fila er lagret og kontrollert her, men ' . $link->partner . ' har ikke kvittert for beskjeden om det etter ' . (int) $waited . ' s. '
                . 'Beskjeden ligger i utboksen og sendes igjen neste gang aamio kjører i dette hjemmet, for eksempel med '
                . 'aamio read --wait 25. Den når bare fram mens kommandoen hos ' . $link->partner . ' fortsatt venter. Har den '
                . 'sluttet, tar ikke aamio hos ' . $link->partner . ' imot beskjeden, og ' . $link->partner . ' må få vite på en annen måte at fila er lagret.');
        }
        if ($link->confirms === true) {
            self::say($link->partner . ' har kvittert for beskjeden om at fila er lagret.');
        }

        return true;
    }

    /** The accepted file asked for, taken and saved in $folder: its path and the receipt to send. */
    private static function fetch(Link|CarriedLink $link, Addon $addon, array $offer, ?Storage $storage, string $folder, int $timeout, TransferLog $log): array
    {
        if ($storage !== null && $link instanceof Link) {
            // The reference comes to the address this answer names, after an upload that may take its time.
            $link->keepInbox();
        }
        $link->send(self::response('accept', $offer));
        $packet = $link->wait(['data', 'cancel'], $link->phaseSeconds($timeout, $offer['size']), $offer);
        if ($packet['kind'] === 'cancel') {
            $log->event('cancelled_by_peer');
            self::unconfirmed($link, [], $timeout);
            throw new TransferError('Avsenderen avbrøt før filinnholdet ble sendt.');
        }
        try {
            return $storage === null ? self::saveDirect($addon, $offer, $packet, $folder) : BigFile::store($offer, $packet, $folder, $storage);
        } catch (TransferError|FileIo|Invalid $error) {
            $link->send(self::response('failed', $offer));
            if (self::unconfirmed($link, ['failed'], $timeout) !== []) {
                self::warn('Beskjeden om at lagringen feilet, er ikke kvittert av ' . $link->partner . ', som kan stå og vente.');
            }
            throw $error;
        }
    }

    /** Only a direct data packet goes through a temporary file. A storage key never goes there. */
    private static function saveDirect(Addon $addon, array $offer, array $packet, string $folder): array
    {
        $scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-' . bin2hex(random_bytes(6));
        if (!@mkdir($scratch, 0700)) {
            throw FileIo::said('could not make', $scratch);
        }
        $local = $scratch . DIRECTORY_SEPARATOR . 'packet.json';
        try {
            if (@file_put_contents($local, PyJson::compact($packet)) === false) {
                throw FileIo::said('could not write', $local);
            }

            return $addon->call('save', PyJson::compact($offer), $local, $folder);
        } finally {
            @unlink($local);
            @rmdir($scratch);
        }
    }

    /** A channel only the partner may write to, its address handed over sealed and signed when $handoverTo names where. */
    public static function openChannel(Runtime $runtime, string $partner, int $ttl, ?string $handoverTo = null): Channel
    {
        $peer = $runtime->partnerByKey($partner) ?? $runtime->partnerByName($partner);
        if ($peer === null) {
            throw new TransferError('Ukjent partner. Registrer den bekreftede offentlige nøkkelen med aamio partner add.');
        }
        $opened = $runtime->openChannelWith($peer['key'], $ttl, 'files-' . time(), $handoverTo);
        $channel = $runtime->channels[$opened['label']];
        $until = gmdate('Y-m-d H:i:s', $channel->expireAt) . ' UTC';
        self::say('Kanal åpnet for ' . $peer['name'] . ': ' . $channel->label . ', adresse ' . $channel->w . ', utløper ' . $until . '.');
        if ($handoverTo !== null && $handoverTo !== '') {
            self::say('Adressen er sendt forseglet og signert til ' . $handoverTo . '.');
        } else {
            self::say('Adressen er ikke sendt til noen. aamio bruker en adresse bare når den kommer i en signert melding, '
                . 'så gi den med --handover-to, eller på en annen måte partneren kan bruke.');
        }

        return $channel;
    }

    private static function integer(?string $value, string $name, string $usage, string $prog): int
    {
        if ($value === null) {
            throw new Usage('argument ' . $name . ': expected one argument', $usage, $prog);
        }
        if (preg_match('/\A[-+]?\d+\z/', trim($value)) !== 1) {
            throw new Usage('argument ' . $name . ": invalid int value: '" . $value . "'", $usage, $prog);
        }

        return (int) trim($value);
    }

    /** The command line as aamio-python's argparse reads it. */
    public static function parse(array $argv): array
    {
        $args = ['home' => null, 'channel' => 'inbox', 'timeout' => 180, 'log' => null, 'mode' => null, 'partner' => null, 'file' => null, 'directory' => null,
            'replyTo' => null, 'maxSeconds' => self::MAX_SECONDS, 'acceptIf' => [], 'openChannel' => false, 'ttl' => null, 'handoverTo' => null,
            'bigFilesStorage' => null, 'allowStorage' => false];
        $words = array_values(array_map('strval', $argv));
        $value = static function (string $name, string $usage, string $prog) use (&$words): string {
            $next = array_shift($words);
            if ($next === null || (str_starts_with($next, '-') && $next !== '-')) {
                throw new Usage('argument ' . $name . ': expected one argument', $usage, $prog);
            }

            return $next;
        };
        while ($words !== []) {
            $word = $words[0];
            if ($word === '-h' || $word === '--help') {
                throw new Help(self::HELP);
            }
            if (!str_starts_with($word, '-') || $word === '-') {
                break;
            }
            array_shift($words);
            $at = strpos($word, '=');
            [$name, $inline] = $at !== false ? [substr($word, 0, $at), substr($word, $at + 1)] : [$word, null];
            $take = static fn (): string => $inline ?? $value($name, self::USAGE, 'aamio-files');
            match ($name) {
                '--home' => $args['home'] = $take(),
                '--channel' => $args['channel'] = $take(),
                '--timeout' => $args['timeout'] = self::integer($take(), '--timeout', self::USAGE, 'aamio-files'),
                '--log' => $args['log'] = $take(),
                default => throw new Usage('unrecognized arguments: ' . $word),
            };
        }
        $mode = array_shift($words);
        if ($mode === null) {
            throw new Usage('the following arguments are required: mode');
        }
        if ($mode !== 'send' && $mode !== 'receive') {
            throw new Usage("argument mode: invalid choice: '" . $mode . "' (choose from send, receive)");
        }
        $args['mode'] = $mode;
        $usage = $mode === 'send' ? self::USAGE_SEND : self::USAGE_RECEIVE;
        $prog = 'aamio-files ' . $mode;
        $positional = [];
        while ($words !== []) {
            $word = array_shift($words);
            if ($word === '-h' || $word === '--help') {
                throw new Help($mode === 'send' ? self::HELP_SEND : self::HELP_RECEIVE);
            }
            if (!str_starts_with($word, '-') || $word === '-') {
                $positional[] = $word;
                continue;
            }
            $at = strpos($word, '=');
            [$name, $inline] = $at !== false ? [substr($word, 0, $at), substr($word, $at + 1)] : [$word, null];
            $take = static fn (): string => $inline ?? $value($name, $usage, $prog);
            if ($name === '--big-files-storage') {
                $args['bigFilesStorage'] = $take();
            } elseif ($name === '--allow-storage' && $inline === null) {
                $args['allowStorage'] = true;
            } elseif ($mode === 'send' && $name === '--reply-to') {
                $args['replyTo'] = $take();
            } elseif ($mode === 'send' && $name === '--max-seconds') {
                $args['maxSeconds'] = self::integer($take(), '--max-seconds', $usage, $prog);
            } elseif ($mode === 'receive' && $name === '--accept-if') {
                $args['acceptIf'][] = $take();
            } elseif ($mode === 'receive' && $name === '--open-channel' && $inline === null) {
                $args['openChannel'] = true;
            } elseif ($mode === 'receive' && $name === '--ttl') {
                $args['ttl'] = self::integer($take(), '--ttl', $usage, $prog);
            } elseif ($mode === 'receive' && $name === '--handover-to') {
                $args['handoverTo'] = $take();
            } else {
                throw new Usage('unrecognized arguments: ' . $word);
            }
        }
        $names = $mode === 'send' ? ['partner', 'file'] : ['partner', 'directory'];
        if (count($positional) < 2) {
            throw new Usage('the following arguments are required: ' . implode(', ', array_slice($names, count($positional))), $usage, $prog);
        }
        if (count($positional) > 2) {
            throw new Usage('unrecognized arguments: ' . implode(' ', array_slice($positional, 2)));
        }
        $args['partner'] = $positional[0];
        $args[$names[1]] = $positional[1];

        return $args;
    }

    /** The checks aamio-python makes after argparse, with its words. A Usage when one fails; the owner's rules otherwise. */
    public static function check(array $args): array
    {
        if ($args['timeout'] < 1 || $args['timeout'] > 3600) {
            throw new Usage('--timeout må være mellom 1 og 3600 sekunder');
        }
        $rules = [];
        if ($args['mode'] === 'receive') {
            try {
                $external = Storage::selected($args['bigFilesStorage'] ?? null) !== 'off'
                    && ($args['allowStorage'] || (string) getenv('AAMIO_STORAGE_PARTNER_KEY') !== '');
                $rules = AcceptRules::parseRules($args['acceptIf'], $external ? BigFile::LIMIT : Files::LIMIT);
            } catch (\InvalidArgumentException $error) {
                throw new Usage($error->getMessage());
            }
            if ($args['openChannel'] && $args['channel'] !== 'inbox') {
                throw new Usage('--open-channel åpner en kanal selv, så den kan ikke brukes sammen med --channel');
            }
            if (!$args['openChannel'] && ($args['ttl'] !== null || $args['handoverTo'] !== null)) {
                throw new Usage('--ttl og --handover-to brukes bare sammen med --open-channel');
            }
            if ($args['ttl'] !== null && ($args['ttl'] < 30 || $args['ttl'] > 3600)) {
                throw new Usage('--ttl må være mellom 30 og 3600 sekunder');
            }
            if ($args['handoverTo'] !== null && preg_match(self::ADDRESS, $args['handoverTo']) !== 1) {
                throw new Usage('--handover-to er en skriveadresse: 20 tegn fra a-z og 2-7');
            }
        }
        if ($args['mode'] === 'send' && $args['maxSeconds'] < 1) {
            throw new Usage('--max-seconds er et helt antall sekunder, minst 1');
        }

        return $rules;
    }

    /** The home as aamio-python takes it: --home, else AAMIO_HOME, else ~/.aamio, with ~ expanded, as an absolute path. */
    public static function homeOf(?string $given): string
    {
        $home = $given ?? Runtime::homeDir();
        $user = (string) (getenv('HOME') ?: getenv('USERPROFILE') ?: '');
        if ($home === '~' || str_starts_with($home, '~/') || str_starts_with($home, '~\\')) {
            $home = $user . substr($home, 1);
        }
        $absolute = preg_match('~\A(?:[A-Za-z]:[\\\\/]|[\\\\/])~', $home) === 1;
        $path = $absolute ? $home : getcwd() . DIRECTORY_SEPARATOR . $home;
        $real = realpath($path);

        return $real === false ? rtrim($path, '/\\') : $real;
    }

    public static function run(array $argv): int
    {
        $args = self::parse($argv);
        $provider = Storage::selected($args['bigFilesStorage']);
        $rules = self::check($args);
        $home = self::homeOf($args['home']);
        if (!is_file($home . DIRECTORY_SEPARATOR . 'key')) {
            throw new Usage('Velg et eksisterende AAMIO-hjem. Kjør aamio init før første bruk.');
        }
        // Where the core runs it: enabled in the home, or named in AAMIO_ADDONS as a checkout is.
        Addons::useHome($home);
        $enabled = false;
        foreach (Addons::loaded($home) as $loaded) {
            $enabled = $enabled || $loaded->name() === 'files';
        }
        if (!$enabled) {
            throw new Usage('Aktiver først tillegget i dette hjemmet med aamio addon enable files.');
        }
        $runtime = new Runtime($home);
        self::$running = $runtime;
        try {
            $addon = new Addon($home, Core::bin());
            $peer = $runtime->partnerByKey($args['partner']) ?? $runtime->partnerByName($args['partner']);
            if ($peer === null) {
                throw new TransferError('Ukjent partner. Registrer den bekreftede offentlige nøkkelen med aamio partner add.');
            }
            $allowed = Storage::allowed($provider, $peer['key'], $args['allowStorage']);
            if (self::boundPartner($runtime, $peer['key'])) {
                // A partner bound to a transport is reached over it, as aamio send reaches it, and never over HTTPS.
                if ($args['channel'] !== 'inbox' || $args['openChannel'] || ($args['replyTo'] ?? '') !== '') {
                    throw new Refused($peer['name'] . ' er bundet til en lokal transport, og --channel, --open-channel og --reply-to gjelder bare innbokser over HTTPS. Ingenting er sendt.');
                }
                $link = new CarriedLink($runtime, $peer, $args['timeout'], $args['maxSeconds']);
                $where = 'transport';
            } else {
                if ($args['mode'] === 'receive' && $args['openChannel']) {
                    $channel = self::openChannel($runtime, $args['partner'], $args['ttl'] ?? 1800, $args['handoverTo']);
                } elseif ($args['channel'] === 'inbox') {
                    $channel = $runtime->ensureInbox();
                    $runtime->publishPresence(true);
                } else {
                    $channel = $runtime->channels[$args['channel']] ?? null;
                    if ($channel === null || $channel->gone || $channel->muted || $channel->expireAt <= time()) {
                        throw new TransferError('Den valgte kanalen er ukjent, utløpt eller inaktiv.');
                    }
                }
                $link = new Link($runtime, $args['partner'], $channel, $args['timeout'], $args['replyTo']);
                $where = $channel->label;
            }
            $log = new TransferLog($args['log'], $args['mode'], $link->partner, $link->key);
            $log->event('start', null, ['channel' => $where]);
            try {
                $ok = $args['mode'] === 'send'
                    ? self::sendFile($link, $addon, (string) $args['file'], $args['timeout'], $log, $provider, $allowed)
                    : self::receiveFile($link, $addon, (string) $args['directory'], $args['timeout'], null, $rules, $log, $provider, $allowed);
            } catch (\Throwable $error) {
                preg_match('/\A.{0,300}/su', self::said($error), $cut);
                $log->event('error', null, ['error' => (new \ReflectionClass($error))->getShortName(), 'detail' => $cut[0] ?? '']);
                throw $error;
            }
            $log->event('end', null, ['ok' => (bool) $ok]);

            return $ok ? 0 : 2;
        } finally {
            self::$running = null;
            $runtime->close();
        }
    }

    /** What the owner sees: the transfer's words, and its exit code. */
    public static function main(array $argv): int
    {
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            @sapi_windows_set_ctrl_handler(static function (): void {
                self::interrupted();
            });
        } elseif (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function (): void {
                self::interrupted();
            });
        }
        try {
            return self::run($argv);
        } catch (Help $help) {
            fwrite(STDOUT, $help->text);

            return 0;
        } catch (Usage $usage) {
            fwrite(STDERR, $usage->usage . "\n" . $usage->prog . ': error: ' . $usage->getMessage() . "\n");

            return 2;
        } catch (\Throwable $error) {
            fwrite(STDERR, self::said($error) . "\n");
            if ($error instanceof ChannelGone) {
                return 3;
            }
            if ($error instanceof Refused) {
                return 2;
            }
            if ($error instanceof Unconfirmed) {
                return 4;
            }
            if (!$error instanceof \Exception) {
                fwrite(STDERR, get_class($error) . ' in ' . $error->getFile() . ':' . $error->getLine() . "\n");
            }

            return 1;
        }
    }

    private static function interrupted(): void
    {
        try {
            self::$running?->close();
        } finally {
            fwrite(STDERR, "Avbrutt.\n");
            exit(130);
        }
    }
}
