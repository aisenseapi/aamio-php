<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Addons;
use Aamio\Channel;
use Aamio\Runtime;

/**
 * Terminal host for one file transfer. The normal aamio runtime carries the authenticated dialogue.
 *
 * The program aamio-files: offer one file to a confirmed partner, or wait for one offer and take it after the
 * owner's yes or a rule the owner wrote. The PHP, Python and Node editions share the frames and exit codes
 * for direct and external transfers. It needs the runtime of aisenseapi/aamio 0.4.13 or later, and calls this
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
        'carry_session_expired' => 'the session it came in had ended here: it was opened before this program started, or has lived longer than the profile allows',
        'carry_session_unknown' => 'aamio here does not know the session it came in',
        'carry_too_large' => 'it was larger than the partner\'s profile allows',
        'carry_rate_limited' => 'the partner has sent more in one minute than aamio takes',
    ];
    // The refusals of an offer that are about the file chosen: the send stops before anything is sent, with code 2.
    public const NOT_OFFERED = ['file_limit', 'invalid_name'];

    public const USAGE = 'usage: aamio-files [-h] [--home HOME] [--channel CHANNEL] [--timeout TIMEOUT] [--log FILE] [--ready] {send,receive} ...';
    private const STORAGE_USAGE = ' [--ready] [--big-files-storage PROVIDER] [--allow-storage]';
    private const CONSENT_HELP = "At [y/N], type y, yes or ja and press Enter to accept. Case does not matter. Enter alone, any other answer\n"
        . "and end of input decline. External storage cannot be approved with piped input.\n";
    private const STORAGE_HELP = "  --ready               use on both ends over HTTP(S). Wait for a signed readiness exchange before one offer.\n"
        . "                        The sender waits up to 30 seconds. File and storage consent are still required.\n"
        . "  --big-files-storage PROVIDER\n"
        . "                        storage for files over 16 KiB, up to 16 MiB: aisense (default), custom, webdav, folder or off\n"
        . "  --allow-storage       approve the chosen storage for this partner once. The service can see your IP address.\n";
    public const USAGE_SEND = 'usage: aamio-files send [-h] [--reply-to REPLY_TO] [--max-seconds MAX_SECONDS]' . self::STORAGE_USAGE . ' partner file';
    public const USAGE_RECEIVE = 'usage: aamio-files receive [-h] [--accept-if RULE] [--open-channel] [--ttl TTL] [--handover-to ADDRESS]' . self::STORAGE_USAGE . ' partner directory';
    public const HELP = self::USAGE . "\n\n"
        . "Send one file to a confirmed AAMIO partner, or receive one: up to 16 KiB directly, and up to 16 MiB over the\n"
        . "inbox through encrypted external storage both partners approve.\n\n"
        . self::CONSENT_HELP . "\n"
        . "positional arguments:\n"
        . "  {send,receive}\n"
        . "    send                offer a file to a partner\n"
        . "    receive             wait for an offer and confirm on the terminal\n\n"
        . "options:\n"
        . "  -h, --help            show this help message and exit\n"
        . "  --home HOME\n"
        . "  --channel CHANNEL     a receiving channel of its own, for example the one from a poke\n"
        . "  --timeout TIMEOUT     seconds for each wait (default 180)\n"
        . "  --ready               exchange signed readiness signals on both HTTP(S) endpoints before one offer\n"
        . "  --log FILE            write one JSON line for each event of the transfer to this file; without it no log is written\n";
    public const HELP_SEND = self::USAGE_SEND . "\n\n"
        . self::CONSENT_HELP . "\n"
        . "positional arguments:\n"
        . "  partner\n"
        . "  file\n\n"
        . "options:\n"
        . "  -h, --help            show this help message and exit\n"
        . "  --reply-to REPLY_TO   the partner's known write address: from a confirmed answer to a poke, or the one receive shows as Reply address when the partner has sent an offer\n"
        . "  --max-seconds MAX_SECONDS\n"
        . "                        over a local transport: stop before the offer when the frames alone would take longer on the medium (default 600)\n"
        . self::STORAGE_HELP;
    public const HELP_RECEIVE = self::USAGE_RECEIVE . "\n\n"
        . self::CONSENT_HELP
        . "Receiving from external storage without a question needs both --allow-storage and an --accept-if rule that fits.\n\n"
        . "positional arguments:\n"
        . "  partner\n"
        . "  directory\n\n"
        . "options:\n"
        . "  -h, --help            show this help message and exit\n"
        . "  --accept-if RULE      accept without a question when the offer fits, for example name=report-*.txt,max-bytes=4096 or sha256=...; may be given more than once, and an offer no rule fits is declined\n"
        . "  --open-channel        open a new channel only the partner may write to, and wait for the offer there\n"
        . "  --ttl TTL             the lifetime of the channel from --open-channel, 30 to 3600 seconds (default 1800)\n"
        . "  --handover-to ADDRESS\n"
        . "                        with --open-channel: send the channel's address sealed and signed to this write address\n"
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
        return $seconds < 1 ? 'less than one second' : 'at least ' . (int) $seconds . ' s';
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
        if (in_array($frame['kind'], ['ready_request', 'ready'], true)
            && (!is_string($frame['id']) || preg_match('/\A[0-9a-f]{32}\z/', $frame['id']) !== 1
                || !is_string($frame['sha256']) || preg_match('/\A[0-9a-f]{64}\z/', $frame['sha256']) !== 1
                || ($frame['kind'] === 'ready') !== ($agreement !== null))) {
            // A ready answers one request, and a request stands alone: as the Python and Node editions read them.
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

    public static function passedOver(array $frame): void
    {
        self::say('Skipped an offer that came before this receive started: transfer ' . ($frame['id'] ?? '') . '. The sender can send it again.');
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
        string $provider = 'aisense', bool $allowed = false, bool $ready = false): bool
    {
        $log ??= new TransferLog(null);
        $file = realpath($path);
        if ($file === false) {
            throw FileIo::missing($path);
        }
        $storage = null;
        if (is_file($file) && @filesize($file) > Files::LIMIT) {
            if ($link instanceof CarriedLink || $provider === 'off') {
                throw new Refused('The file is larger than 16 KiB, and external storage is off or the partner uses a local transport.');
            }
            $storage = new Storage($provider, null, Storage::secondsFor($timeout));
            try {
                $offer = BigFile::offer($file, $storage);
            } catch (Invalid $error) {
                throw new Refused($error->getMessage());
            }
            self::say($storage->notice());
            if (!$allowed && (!stream_isatty(STDIN) || !self::accepts(self::askLine(
                'Allow upload of ' . $offer['name'] . ' via ' . $provider . ' after '
                . $link->partner . ' (' . $link->key . ') accepts? [y/N] ')))) {
                throw new Refused('External storage is not approved for this partner. Nothing was sent.');
            }
        } else {
            $offer = $addon->call('offer', $file);
        }
        $link->beforeOffer($offer);
        try {
            if ($ready) {
                if (!$link instanceof Link) {
                    throw new Refused('--ready requires an HTTP(S) inbox.');
                }
                $deadline = $link->awaitReady($offer, $timeout);
                $link->send($offer, $deadline);
            } else {
                $link->send($offer);
            }
        } catch (RouteMissing $error) {
            throw new TransferError('No confirmed route to ' . $link->partner . ' was found. The offer was not sent. ' . $error->getMessage(), 0, $error);
        }
        $log->event('offer_sent', $offer);
        self::say('Offer sent to ' . $link->partner . ': ' . $offer['name'] . ' (' . $offer['size'] . ' bytes), transfer ' . $offer['id'] . '.');
        try {
            // saved at once: the partner has the file from an offer before this one, whose receipt was lost on the way.
            $decision = $link->wait($storage === null ? ['accept', 'decline'] : ['accept', 'decline', 'saved'], $timeout, $offer);
        } catch (TimedOut $error) {
            if ($storage === null) {
                throw $error;
            }
            // An aamio-files from before format 3 passes the offer over without a word on either side.
            throw new TransferError($error->getMessage() . ' If ' . $link->partner . ' has an older aamio-files, it does not take files over 16 KiB.', 0, $error);
        }
        if ($decision['kind'] === 'decline') {
            $log->event('declined_by_peer');
            self::say('The receiver declined. No file content was sent.');
            // The receipt the core owes for the answer goes out before the transport stops.
            self::unconfirmed($link, [], $timeout);

            return false;
        }
        if ($decision['kind'] === 'saved') {
            self::unconfirmed($link, [], $timeout);
            self::say($link->partner . ' already has the file, so it was not uploaded again.');

            return self::confirmed($link, $offer, $log);
        }
        $log->event('accepted');
        try {
            $packet = $storage === null ? $addon->call('pack', $file, PyJson::compact($offer)) : BigFile::pack($file, $offer, $storage);
        } catch (TransferError|FileIo|Invalid $error) {
            $link->send(self::response('cancel', $offer));
            if (self::unconfirmed($link, ['cancel'], $timeout) !== []) {
                self::warn($link->partner . ' has not acknowledged the cancellation, and may still be waiting for the file content.');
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
            throw new TransferError('The file content was sent. Saving is not confirmed. ' . $error->getMessage() . ($storage === null ? ''
                : ' Send the same file again while ' . $link->partner . ' is receiving. If ' . $link->partner . ' already has it, the confirmation comes without a new upload.'), 0, $error);
        }
        // The partner's last word has come. The receipt the core owes for it goes out before the transport stops.
        self::unconfirmed($link, [], $timeout);
        if ($result['kind'] === 'failed') {
            $log->event('failed_by_peer');
            self::discard($storage, $packet, $log);
            throw new TransferError('The receiver could not save and check the file.');
        }
        self::confirmed($link, $offer, $log);
        self::discard($storage, $packet, $log);

        return true;
    }

    /**
     * The partner has answered, and fetches the encrypted file no more: it is deleted where it was uploaded. Without an
     * answer it is left until it expires, since the partner may still be fetching it. How this goes changes nothing that
     * was decided before it. One that is not confirmed may have been done all the same, with only the word of it lost.
     */
    private static function discard(?Storage $storage, array $packet, TransferLog $log): void
    {
        if ($storage === null) {
            return;
        }
        try {
            if (!$storage->delete($packet['object'])) {
                return;
            }
        } catch (TransferError $error) {
            $log->event('deletion_unconfirmed', null, ['detail' => $error->getMessage()]);
            self::warn('Deletion of the encrypted file was not confirmed. ' . $error->getMessage() . ' The copy may remain until it expires.');

            return;
        }
        $log->event('object_deleted');
        self::say('The encrypted file is deleted from the storage service.');
    }

    private static function confirmed(Link|CarriedLink $link, array $offer, TransferLog $log): bool
    {
        $log->event('saved_receipt');
        self::say('Received by ' . $link->partner . ': ' . $offer['name'] . '  SHA-256 ' . $offer['sha256']);

        return true;
    }

    private static function accepts(mixed $line): bool
    {
        // Windows PowerShell 5.1 puts a byte order mark before what it pipes when its window is UTF-8, and one more when
        // $OutputEncoding is UTF-8. Nobody typed it.
        return is_string($line) && preg_match('/\A(?:\xEF\xBB\xBF)*[ \t\r\n]*(?:y|yes|ja)[ \t\r\n]*\z/i', $line) === 1;
    }

    /** An answer is complete only after Enter. fgets may return a fragment at EOF. */
    public static function askLine(string $prompt): ?string
    {
        fwrite(STDOUT, $prompt);
        $line = fgets(STDIN);

        return $line !== false && str_ends_with($line, "\n") ? $line : null;
    }

    /** @param list<array> $rules */
    public static function receiveFile(Link|CarriedLink $link, Addon $addon, string $directory, int $timeout, ?callable $confirm = null,
        array $rules = [], ?TransferLog $log = null, string $provider = 'aisense', bool $allowed = false, bool $ready = false): bool
    {
        $log ??= new TransferLog(null);
        $confirm ??= [self::class, 'askLine'];
        $folder = realpath($directory);
        if ($folder === false) {
            throw FileIo::missing($directory);
        }
        if (!is_dir($folder)) {
            throw new TransferError('Choose an existing receiving folder.');
        }
        if ($ready) {
            if (!$link instanceof Link) {
                throw new Refused('--ready requires an HTTP(S) inbox.');
            }
            $frame = $link->readyOffer($timeout);
        } else {
            $link->startFresh();
            self::say('Waiting for a file offer from ' . $link->partner . ' ...');
            $frame = $link->wait(['offer'], $timeout);
        }
        $offer = $frame['v'] === 3 ? BigFile::inspect($frame) : $addon->call('inspect', PyJson::compact($frame));
        $log->event('offer_received', $offer);
        $storage = $stored = null;
        if ($offer['v'] === 3) {
            try {
                if ($provider !== 'off' && $offer['provider'] !== $provider) {
                    throw new Refused($link->partner . ' offers the file through ' . $offer['provider'] . ', and ' . $provider
                        . ' is chosen here. Choose the same one at both ends with --big-files-storage.');
                }
                if ($link instanceof CarriedLink || $offer['provider'] !== $provider || ($rules !== [] ? !$allowed : !stream_isatty(STDIN))) {
                    throw new Refused('External storage with ' . $offer['provider'] . ' is not approved for this transfer.');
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
        self::say('Sender: ' . $link->partner . ' (' . $link->key . ")\n" . (is_string($reply) ? 'Reply address: ' . $reply . "\n" : '')
            . 'Transfer: ' . $offer['id'] . "\nFile: " . $offer['name'] . ' (' . $offer['size'] . " bytes)\n" . (is_string($via) ? $via . "\n" : '')
            . 'SHA-256: ' . $offer['sha256'] . "\nDestination: " . $folder . DIRECTORY_SEPARATOR . $offer['name']);
        if ($rules !== []) {
            // The owner's own rules answer in place of the question; an offer none of them fits is declined.
            [$approved, $why] = AcceptRules::decide($rules, $offer);
            if (!$approved || !$taken) {
                self::say(($approved ? 'Accepted: ' : 'Declined: ') . $why);
            }
        }
        if ($taken && ($rules === [] || $approved)) {
            [$approved, $why] = [false, 'the name is in use in the receiving folder'];
            self::say('Declined: the receiving folder has another file named ' . $offer['name'] . ', and it is not overwritten. '
                . 'Move it or choose another folder, and ask ' . $link->partner . ' to send again.');
        } elseif ($rules === []) {
            $why = 'the question on the terminal';
            $question = $stored !== null ? 'The same file is already here. Send a receipt to ' . $link->partner . '?'
                : ($storage === null ? 'Accept and save this file?' : 'Download via ' . $provider . ' and save this file?');
            $approved = self::accepts($confirm($question . ' [y/N] '));
        }
        $log->event($approved ? 'approved' : 'declined', null, ['rule' => $why]);
        if (!$approved) {
            $link->send(self::response('decline', $offer));
            self::say('Declined.');
            if (self::unconfirmed($link, ['decline'], $timeout) !== []) {
                self::warn($link->partner . ' has not acknowledged the decline. It is in the outbox and is sent again the next time aamio runs in this home, '
                    . 'and arrives only while the command at ' . $link->partner . ' is still waiting.');
            }

            return false;
        }
        if ($stored !== null) {
            $log->event('saved_local', null, ['path' => $stored['path'], 'already' => true]);
            self::say('The file was already here, and is checked: ' . $stored['path']);
        } else {
            $stored = self::fetch($link, $addon, $offer, $storage, $folder, $timeout, $log);
            $log->event('saved_local', null, ['path' => $stored['path'] ?? null]);
            self::say('Saved and checked: ' . ($stored['path'] ?? ''));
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
            throw new Unconfirmed('The file is saved and checked here, but it is not confirmed that ' . $link->partner . ' has been told. ' . $error->getMessage(), 0, $error);
        }
        if ($left !== []) {
            $log->event('receipt_unconfirmed');
            throw new Unconfirmed('The file is saved and checked here, but ' . $link->partner . ' has not acknowledged the message about it after ' . (int) $waited . ' s. '
                . 'The message is in the outbox and is sent again the next time aamio runs in this home, for example with '
                . 'aamio read --wait 25. It arrives only while the command at ' . $link->partner . ' is still waiting. If that has ended, '
                . 'aamio at ' . $link->partner . ' does not take the message, and ' . $link->partner . ' must be told in another way that the file is saved.');
        }
        if ($link->confirms === true) {
            self::say($link->partner . ' has acknowledged that the file is saved.');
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
            throw new TransferError('The sender cancelled before the file content was sent.');
        }
        try {
            return $storage === null ? self::saveDirect($addon, $offer, $packet, $folder) : BigFile::store($offer, $packet, $folder, $storage);
        } catch (TransferError|FileIo|Invalid $error) {
            $link->send(self::response('failed', $offer));
            if (self::unconfirmed($link, ['failed'], $timeout) !== []) {
                self::warn($link->partner . ' has not acknowledged the message that saving failed, and may still be waiting.');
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
            throw new TransferError('Unknown partner. Register the confirmed public key with aamio partner add.');
        }
        $opened = $runtime->openChannelWith($peer['key'], $ttl, 'files-' . time(), $handoverTo);
        $channel = $runtime->channels[$opened['label']];
        $until = gmdate('Y-m-d H:i:s', $channel->expireAt) . ' UTC';
        self::say('Channel opened for ' . $peer['name'] . ': ' . $channel->label . ', address ' . $channel->w . ', expires ' . $until . '.');
        if ($handoverTo !== null && $handoverTo !== '') {
            self::say('The address was sent sealed and signed to ' . $handoverTo . '.');
        } else {
            self::say('The address was not sent to anyone. aamio uses an address only when it comes in a signed message, '
                . 'so give it with --handover-to, or in another way the partner can use.');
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
            'bigFilesStorage' => null, 'allowStorage' => false, 'ready' => false];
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
                '--ready' => $inline === null ? $args['ready'] = true : throw new Usage('--ready takes no value'),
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
            } elseif ($name === '--ready' && $inline === null) {
                $args['ready'] = true;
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
            throw new Usage('--timeout must be from 1 to 3600 seconds');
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
                throw new Usage('--open-channel opens a channel itself, so it cannot be used with --channel');
            }
            if (!$args['openChannel'] && ($args['ttl'] !== null || $args['handoverTo'] !== null)) {
                throw new Usage('--ttl and --handover-to are used only with --open-channel');
            }
            if ($args['ttl'] !== null && ($args['ttl'] < 30 || $args['ttl'] > 3600)) {
                throw new Usage('--ttl must be from 30 to 3600 seconds');
            }
            if ($args['handoverTo'] !== null && preg_match(self::ADDRESS, $args['handoverTo']) !== 1) {
                throw new Usage('--handover-to is a write address: 20 characters from a-z and 2-7');
            }
        }
        if ($args['mode'] === 'send' && $args['maxSeconds'] < 1) {
            throw new Usage('--max-seconds is a whole number of seconds, at least 1');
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
            throw new Usage('Choose an existing AAMIO home. Run aamio init before the first use.');
        }
        // Where the core runs it: enabled in the home, or named in AAMIO_ADDONS as a checkout is.
        Addons::useHome($home);
        $enabled = false;
        foreach (Addons::loaded($home) as $loaded) {
            $enabled = $enabled || $loaded->name() === 'files';
        }
        if (!$enabled) {
            throw new Usage('Enable the add-on in this home first, with aamio addon enable files.');
        }
        $runtime = new Runtime($home);
        self::$running = $runtime;
        try {
            $addon = new Addon($home, Core::bin());
            $peer = $runtime->partnerByKey($args['partner']) ?? $runtime->partnerByName($args['partner']);
            if ($peer === null) {
                throw new TransferError('Unknown partner. Register the confirmed public key with aamio partner add.');
            }
            $allowed = Storage::allowed($provider, $peer['key'], $args['allowStorage']);
            if (self::boundPartner($runtime, $peer['key'])) {
                // A partner bound to a transport is reached over it, as aamio send reaches it, and never over HTTPS.
                if ($args['ready']) {
                    throw new Refused('--ready requires an HTTP(S) inbox. Nothing was sent.');
                }
                if ($args['channel'] !== 'inbox' || $args['openChannel'] || ($args['replyTo'] ?? '') !== '') {
                    throw new Refused($peer['name'] . ' is bound to a local transport, and --channel, --open-channel and --reply-to are only for inboxes over HTTPS. Nothing was sent.');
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
                        throw new TransferError('The chosen channel is unknown, expired or inactive.');
                    }
                }
                $link = new Link($runtime, $args['partner'], $channel, $args['timeout'], $args['replyTo']);
                $where = $channel->label;
            }
            $log = new TransferLog($args['log'], $args['mode'], $link->partner, $link->key);
            $log->event('start', null, ['channel' => $where]);
            try {
                $ok = $args['mode'] === 'send'
                    ? self::sendFile($link, $addon, (string) $args['file'], $args['timeout'], $log, $provider, $allowed, $args['ready'])
                    : self::receiveFile($link, $addon, (string) $args['directory'], $args['timeout'], null, $rules, $log, $provider, $allowed, $args['ready']);
            } catch (\Throwable $error) {
                preg_match('/\A.{0,300}/su', $error->getMessage(), $cut);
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
            fwrite(STDERR, $error->getMessage() . "\n");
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
            fwrite(STDERR, "Interrupted.\n");
            exit(130);
        }
    }
}
