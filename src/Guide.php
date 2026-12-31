<?php

declare(strict_types=1);

namespace Aamio;

/**
 * aamio guide verify: whether the guide at https://aamio.at/llms.txt is the one AI SENSE AS signed.
 *
 *     aamio guide verify --all
 *
 * An agent can ask this before it has an identity: no home is opened or made, and no account, inbox or key is needed.
 * The guide is signed with two of three keys, and the three public keys are in this package, so what a page says about
 * its own keys counts for nothing here. The rules are those of https://aamio.at/llms-verify.md for a client that knows
 * the keys beforehand, and aamio-python and aamio for Node hold to the same ones, in guide.py and node-guide.js:
 *
 *   1. The guide, its signatures and the link to its time proof come whole from aamio.at, over HTTPS, with no redirect.
 *   2. Two different keys of the three signed it, and the text is the one they signed, for that address.
 *   3. It runs for exactly 400 days, and this machine's clock is within them.
 *   4. aamio.at and at least two of the four other domains name the same three keys in DNS.
 *   5. Verifyum has a finalized proof, signed by its service, that the signatures existed within 300 seconds.
 *   6. It is no older than a guide verified from this home before, nor than the one this package was released with.
 *
 * With --all come the three files the guide names, each with the SHA-256 it has to have. One that is missing or changed
 * leaves the guide itself verified, and the answer says which file it was.
 *
 * A guide that was verified is remembered beside the home, in HOME-guide, as one small file named by its revision and
 * its package, so that an older one is told from the newest seen, by this client and by the others. Nothing else is
 * written. A verified guide gives nobody permission to act. It says where the words come from, and that they are whole.
 */
final class Guide
{
    public const URL = self::ORIGIN . self::GUIDE;
    /** The exit code of the command for each status. 2 is a command given wrong. */
    public const EXITS = ['verified' => 0, 'invalid' => 1, 'expired' => 3, 'unavailable' => 4];
    /** The public keys of the three cards, as AI SENSE AS gave them out on 27 December 2026. A new set comes with a new aamio. */
    public const KEYS = [
        'k1' => 'cApYt8TZwMtJcK_6sbFjIAE5vu9aF1cihhnOtAO79M5qH_oLVYvxqoG6rSjxYKx-j9d2A8DhV9YA',
        'k2' => 'LwYG8kNI0wPevkJH1PnCGd3rupSR_IB0bYgKq_OafkQ82UdBjPphzdNSwpXmhVaptvr5N8Rck28A',
        'k3' => 'A6JuroptN7IT436WFlPdf5thSzCCceH0hjNrq21iWvMlYrbGnIAemMOQyQlk9CqT86wOqmJGQ6kA',
    ];
    /** The newest guide when this client was released, revision and package. A first check has this to compare with. */
    public const NEWEST = [2026123003, '17bc2a2496a6ce785eb86f183e44ea976fc99bbeabbf47ed45d307deb6e9f671'];

    /**
     * What a check stands on and reaches for, for tests: any of the names in world(), in place of what is there. Null in
     * production, and no option or variable sets it.
     * @var array<string, mixed>|null
     */
    public static ?array $override = null;

    private const ORIGIN = 'https://aamio.at';
    private const GUIDE = '/llms.txt';
    private const SIGNED = '/llms.txt.jws';
    private const LINK = '/llms.txt.jws.verifyum.json';
    private const FILES = ['/llms-verify.md', '/api.md', '/llms-full.txt'];
    /** The host of the guide first. The other four stand by, and have a say in DNS alone. */
    private const DOMAINS = ['aamio.at', 'aamio.no', 'aamio.pl', 'aamio.org', 'aamio.la'];
    private const DOMAINS_NEEDED = 3;
    private const DAYS = 400;
    private const PROOF_SECONDS = 300;
    private const CONNECT_SECONDS = 10;
    /** For one file to come whole. */
    private const WHOLE_SECONDS = 30;
    /** Before a guide that did not fit is fetched once more. */
    private const AGAIN_SECONDS = 2;
    private const FILE_MOST = 2 * 1024 * 1024;
    private const SMALL_MOST = 4096;
    private const PROOF_MOST = 256 * 1024;
    /** Whole numbers past this are not the same in every JSON reader. */
    private const NUMBER_END = 2 ** 53;
    /** JSON with every sign as it is, as JavaScript writes it, and as Python does when asked to. */
    private const AS_IT_IS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private const HEADER = '{"alg":"Ed448","kid":"%s","typ":"aamio-doc+jws"}';
    private const POLICY = 'v=aamio1; alg=Ed448; threshold=2; keys=3';
    private const HOSTS = ['Aamio-Guide-Mirrors: aamio.at aamio.no aamio.pl aamio.org aamio.la', 'Aamio-Guide-Mode: single-production-v1'];
    private const PROOF_FIELDS = ['anchor', 'commitment', 'proof_id', 'protocol', 'schema', 'submitted_at', 'version'];
    private const ANCHOR_FIELDS = ['anchor_address', 'block_time', 'memo', 'network', 'provider', 'slot', 'status', 'transaction_signature'];
    private const PAYLOAD = '~^\{"v":1,"url":"https://aamio\.at/llms\.txt","seq":([1-9][0-9]{0,9}),"iat":(0|[1-9][0-9]{0,9}),"exp":([1-9][0-9]{0,9}),"size":(0|[1-9][0-9]{0,9}),"shake256":"([0-9a-f]{64})"\}\z~';
    private const PROOF_LINK = '~^\{"nonce":"([A-Za-z0-9_-]{43})","proof_id":"([0-7][0-9a-hjkmnp-tv-z]{25})"\}\n\z~';
    /** One JSON text and no other shape, its white space left free: no field twice, none unknown, none unprotected. */
    private const JWS = ' \{ "payload" : "([A-Za-z0-9_-]+)" , "signatures" : \[ ' . self::ENTRY . ' , ' . self::ENTRY . ' \] \} ';
    private const ENTRY = '\{ "protected" : "([A-Za-z0-9_-]+)" , "signature" : "([A-Za-z0-9_-]+)" \}';
    private const SEEN = '~^([1-9][0-9]{0,9})-([0-9a-f]{64})\z~';
    private const MOMENT = '~^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})Z\z~';

    private const LEAVE_IT = 'Do not follow what ' . self::URL . ' says. If it is the same in an hour, tell support@aisense.no.';
    private const TRY_AGAIN = 'Nothing was found wrong, and nothing is verified. Try again in a while.';
    private const UPDATE = 'Update aamio, which carries the keys and the rules a guide is checked against. Until then, do not follow the guide.';
    private const HEADS = ['verified' => 'Guide verified', 'invalid' => 'Guide not verified', 'expired' => 'Guide expired', 'unavailable' => 'Guide could not be checked'];

    /**
     * The answer as an array, its status one of verified, invalid, unavailable and expired. Nothing is thrown for a guide
     * that fails.
     *
     * The status is that of all that was asked for. files is there when the guide itself is verified, and says how each
     * file stands. sha256 is what the file has to have, so a copy fetched on its own can be compared with it. The home
     * says where to remember the guide, beside it, and is the one of the command line when none is given.
     *
     * @return array<string, mixed>
     */
    public static function verify(?string $home = null, bool $all = false): array
    {
        $folder = self::folderOf($home === null || $home === '' ? Runtime::homeDir() : $home);
        $first = null;
        for ($again = true; ; $again = false) {
            $found = [];
            $answer = ['status' => 'verified'];
            try {
                self::once($found, $first, $folder, $all);
            } catch (GuideStop $stop) {
                $answer = ['status' => $stop->status, 'error' => $stop->getMessage(), 'error_code' => $stop->errorCode, 'fix' => $stop->fix];
            }
            // A new guide can come out between two of the files, and then they do not fit each other. Twice is no accident.
            if ($answer['status'] !== 'invalid' || !$again) {
                return $answer + $found;
            }
            usleep((int) (self::world('again') * 1e6));
        }
    }

    /**
     * The answer for an agent, as JSON on one line.
     *
     * @param array<string, mixed> $answer
     */
    public static function json(array $answer): string
    {
        // A home can have a name that is not UTF-8, and the answer is JSON all the same.
        return json_encode($answer, self::AS_IT_IS | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The answer for a person, in lines. The mark in front is for a terminal, which can show it.
     *
     * @param array<string, mixed> $answer
     */
    public static function told(array $answer, bool $terminal = false): string
    {
        $good = $answer['status'] === 'verified';
        $files = $answer['files'] ?? null;
        $lines = [($terminal ? ($good ? "\u{2713} " : "\u{2717} ") : '') . ($files !== null && !$good ? 'Not every file verified' : self::HEADS[$answer['status']]), ''];
        if ($files !== null) {
            $rows = [
                'Revision' => $answer['revision'],
                'Signatures' => $answer['signatures']['algorithm'] . ' (' . $answer['signatures']['valid'] . '/' . $answer['signatures']['keys'] . ')',
                'DNS' => $answer['dns']['matching'] . '/' . count(self::DOMAINS) . ' domains',
                'Verifyum' => 'Finalized (+' . $answer['verifyum']['seconds'] . 's)',
                'Valid until' => substr($answer['valid_until'], 0, 10),
            ];
            if (count($files) > 3) {
                $rows['Files'] = count(array_keys(array_column($files, 'status'), 'verified', true)) . '/' . count($files) . ' verified';
            }
            foreach ($rows as $name => $value) {
                $lines[] = sprintf('  %-13s %s', $name, $value);
            }
            if (!$answer['history']['saved']) {
                array_push($lines, '', '  ' . $answer['history']['folder'] . ' could not be written (' . $answer['history']['error'] . '), so the next check cannot tell an older guide from this one.');
            }
        }
        if (!$good) {
            array_push($lines, ...($files !== null ? [''] : []), ...['  ' . ucfirst($answer['error']) . '.', '  ' . $answer['fix']]);
        }

        return implode("\n", $lines);
    }

    /**
     * One file whole, from a direct 200, as bytes. Nothing goes along but the request itself: no cookie, no key.
     *
     * Whatever is short of that is told as a RuntimeException in a few words, and never as a file: a part of a guide is
     * not a guide.
     */
    public static function fetch(string $url, int $most, float $seconds = self::WHOLE_SECONDS): string
    {
        $status = 0;
        $headers = [];
        $data = '';
        $handle = curl_init($url);
        Http::trust($handle);
        curl_setopt_array($handle, [
            // How long the body is has to be told before it or in it, and HTTP/2 can leave that out.
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
            CURLOPT_TIMEOUT_MS => (int) ($seconds * 1000),
            CURLOPT_HTTPHEADER => ['Accept-Encoding: identity', 'Cache-Control: no-cache', 'User-Agent: ' . Http::USER_AGENT],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$status, &$headers): int {
                if (preg_match('~^HTTP/[0-9.]+ ([0-9]{3})~', $line, $words) === 1) {
                    // An answer can come after others that only say to wait for it, and those are none.
                    $status = $words[1][0] === '1' && $words[1] !== '101' ? 0 : (int) $words[1];
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = array_map('trim', explode(':', $line, 2));
                    $name = Codec::lower($name);
                    $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
                }

                return strlen($line);
            },
            // Anything but the length of the part stops the transfer: at the first byte too many, or that is not wanted.
            CURLOPT_WRITEFUNCTION => static function ($handle, string $part) use (&$status, &$data, $most): int {
                if ($status !== 200) {
                    return 0;
                }
                $data .= substr($part, 0, $most + 1 - strlen($data));

                return strlen($data) > $most ? 0 : strlen($part);
            },
        ]);
        curl_exec($handle);
        $error = curl_errno($handle);
        $size = $headers['content-length'] ?? null;
        if ($status !== 0 && ($status !== 200 || isset($headers['content-range']))) {
            throw new \RuntimeException('HTTP ' . $status);
        }
        if (strlen($data) > $most) {
            throw new \RuntimeException('more than ' . $most . ' bytes');
        }
        if ($error === CURLE_OPERATION_TIMEDOUT && curl_getinfo($handle, CURLINFO_TOTAL_TIME) > $seconds - 0.1) {
            throw new \RuntimeException('no whole file in ' . $seconds . ' seconds');
        }
        $sent = Codec::lower($headers['transfer-encoding'] ?? ($size === null ? 'to the end' : 'chunked'));
        if ($status === 200 && ($sent !== 'chunked' || Codec::lower($headers['content-encoding'] ?? 'identity') !== 'identity')) {
            throw new \RuntimeException('an answer that cannot be read as the file it is');
        }
        if ($error !== CURLE_OK && $error !== CURLE_PARTIAL_FILE) {
            throw new \RuntimeException((string) curl_strerror($error));
        }
        if ($data === '' || $error !== CURLE_OK || ($size !== null && $size !== (string) strlen($data))) {
            throw new \RuntimeException('a part of the file');
        }

        return $data;
    }

    /** Beside the home and not in it: init can still make the home, and nothing here makes it look made. */
    public static function folderOf(string $home): string
    {
        return self::absolute($home) . '-guide';
    }

    /** What a check stands on and reaches for. */
    private static function world(string $name): mixed
    {
        return self::$override[$name] ?? match ($name) {
            'keys' => self::KEYS,
            'newest' => self::NEWEST,
            'clock' => time(...),
            'fetch' => self::fetch(...),
            'look' => DnsTxt::look(...),
            'list' => scandir(...),
            'again' => self::AGAIN_SECONDS,
            // Ed448 and SHAKE256 are counted in integers of 64 bits, and PHP has them where the system does.
            'wide' => PHP_INT_SIZE >= 8,
        };
    }

    /** One check from start to end. What it finds goes into $found as it is found, so that a guide that fails tells as much. */
    private static function once(array &$found, ?bool &$first, string $folder, bool $all): void
    {
        $known = self::known($folder);
        $first ??= $known === [];
        $text = self::file(self::GUIDE, self::FILE_MOST);
        $signed = self::file(self::SIGNED, self::SMALL_MOST);
        $link = self::file(self::LINK, self::SMALL_MOST);
        [$revision, $issued, $expires, $digest, $by] = self::signedAbout($text, $signed);
        if (self::linesOf($text, 'mirrors|host|mode') !== self::HOSTS) {
            throw self::bad('guide_policy', "the guide's own lines about its hosts are not the ones this aamio knows", self::UPDATE);
        }
        if (preg_match(self::PROOF_LINK, $link, $linked) !== 1) {
            throw self::bad('guide_malformed', 'what is at ' . self::ORIGIN . self::LINK . ' is not a link to one proof');
        }
        [, $nonce, $proofId] = $linked;
        $found += ['revision' => $revision, 'issued_at' => self::moment($issued), 'valid_until' => self::moment($expires),
            'signatures' => ['algorithm' => 'Ed448', 'valid' => count($by), 'keys' => count(self::world('keys')), 'by' => $by]];
        [$released, $releasedPackage] = self::world('newest');
        $newest = max([$released, ...array_keys($known)]);
        if ($revision < $newest) {
            throw self::bad('guide_older', self::DOMAINS[0] . ' serves revision ' . $revision . ', and revision ' . $newest . ' is known here already');
        }
        $now = self::world('clock')();
        if ($now >= $expires) {
            throw new GuideStop('expired', 'guide_expired', 'the guide ran out at ' . self::moment($expires) . ", and this machine's clock says " . self::moment($now),
                'Do not follow it until a new one is out. If the clock is wrong, set it and try again.');
        }
        $states = self::domains();
        $found['dns'] = ['matching' => count(array_keys($states, 'match', true)), 'needed' => self::DOMAINS_NEEDED, 'domains' => $states];
        self::agreed($states);
        $at = self::provenAt($signed, $nonce, $proofId, $issued);
        if ($now < max($issued, $at)) {
            throw new GuideStop('unavailable', 'clock_behind', 'the guide was signed at ' . self::moment($issued) . ", and this machine's clock says " . self::moment($now), 'Set the clock and try again.');
        }
        $found['verifyum'] = ['status' => 'finalized', 'proof' => 'https://' . $proofId . '.verifyum.com/', 'block_time' => self::moment($at), 'seconds' => $at - $issued];
        $sums = array_map(static fn (string $part): string => hash('sha256', $part, true), [self::GUIDE => $text, self::SIGNED => $signed, self::LINK => $link]);
        $package = hash('sha256', implode('', $sums));
        $found['package_id'] = $package;
        $unsaved = self::remember($folder, $revision, $package, $digest);
        if (array_diff([...$known[$revision] ?? [], ...($revision === $released ? [$releasedPackage] : [])], [$package]) !== []) {
            throw self::bad('guide_conflict', 'two different guides are signed as revision ' . $revision, 'Do not follow either. Wait for a higher revision, and tell support@aisense.no.');
        }
        $found['history'] = ['first' => $first, 'saved' => $unsaved === null, 'folder' => $folder] + ($unsaved === null ? [] : ['error' => $unsaved]);
        $found['files'] = array_map(static fn (string $sum): array => ['status' => 'verified', 'sha256' => bin2hex($sum)], $sums);
        if ($all) {
            self::others($found['files'], self::named($text));
        }
    }

    private static function bad(string $code, string $said, string $fix = self::LEAVE_IT): GuideStop
    {
        return new GuideStop('invalid', $code, $said, $fix);
    }

    private static function moment(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $seconds);
    }

    /** What unpadded base64url stands for, in its one spelling, or null. */
    private static function raw(mixed $text, ?int $size = null): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        $data = (string) base64_decode(strtr($text, '-_', '+/'), true);

        return Codec::b64url($data) === $text && ($size === null || strlen($data) === $size) ? $data : null;
    }

    private static function file(string $path, int $most): string
    {
        try {
            return self::world('fetch')(self::ORIGIN . $path, $most);
        } catch (\RuntimeException $error) {
            throw new GuideStop('unavailable', 'guide_unavailable', 'could not fetch ' . self::ORIGIN . $path . ': ' . $error->getMessage(), self::TRY_AGAIN);
        }
    }

    /**
     * What two of the three keys have signed about this text: revision, issued, expires, SHAKE256 and which keys.
     *
     * @return array{int, int, int, string, list<string>}
     */
    private static function signedAbout(string $text, string $signed): array
    {
        if (preg_match('~^' . str_replace(' ', '[ \t\r\n]*', self::JWS) . '\z~', $signed, $parts) !== 1) {
            throw self::bad('guide_malformed', 'what is at ' . self::ORIGIN . self::SIGNED . ' is not one text with two signatures');
        }
        $payload = $parts[1];
        $keys = self::world('keys');
        $by = [];
        foreach ([[$parts[2], $parts[3]], [$parts[4], $parts[5]]] as [$header, $written]) {
            $signature = self::raw($written, Ed448::SIGNATURE_BYTES);
            $slot = null;
            foreach (array_keys($keys) as $name) {
                if ($header === Codec::b64url(sprintf(self::HEADER, $name))) {
                    $slot = $name;
                }
            }
            if ($slot === null || $signature === null || in_array($slot, $by, true)) {
                throw self::bad('guide_malformed', 'what is at ' . self::ORIGIN . self::SIGNED . ' does not hold signatures by two different keys');
            }
            if (!self::world('wide')) {
                throw new GuideStop('unavailable', 'no_ed448', 'this PHP counts in 32 bits, and the signatures the guide has take 64', 'Run it with a 64-bit PHP, or with aamio-python.');
            }
            if (!Ed448::verify((string) self::raw($keys[$slot]), $header . '.' . $payload, $signature)) {
                throw self::bad('guide_signature', 'the signature by ' . $slot . ' does not fit');
            }
            $by[] = $slot;
        }
        if (preg_match(self::PAYLOAD, (string) self::raw($payload), $fields) !== 1) {
            throw self::bad('guide_malformed', 'what is signed is not a revision of ' . self::URL, self::UPDATE);
        }
        [$revision, $issued, $expires, $size] = array_map('intval', array_slice($fields, 1, 4));
        if ($revision >= 2 ** 31 || $expires >= 2 ** 32) {
            throw self::bad('guide_malformed', 'what is signed has a number past what a revision or a time can be');
        }
        if ($size !== strlen($text) || $fields[5] !== bin2hex(Shake256::hash($text, 32))) {
            throw self::bad('guide_changed', 'the text at ' . self::URL . ' is not the one that was signed');
        }
        if ($expires - $issued !== self::DAYS * 86400) {
            throw self::bad('guide_policy', 'the guide is signed for another time than ' . self::DAYS . ' days', self::UPDATE);
        }

        return [$revision, $issued, $expires, $fields[5], $by];
    }

    /** The lines that could be taken for one of the guide's own about these. Each has to be one of those, letter for letter. */
    private static function linesOf(string $text, string $about): array
    {
        $pattern = '~^[ \t\r\f\x0b]*aamio-guide-(?:' . $about . ')(?![a-z0-9_])~';

        return array_values(array_filter(explode("\n", $text), static fn (string $line): bool => preg_match($pattern, Codec::lower($line)) === 1));
    }

    /**
     * The three files the signed guide names, each with its SHA-256, in one line each.
     *
     * @return array<string, string>
     */
    private static function named(string $text): array
    {
        $lines = self::linesOf($text, 'sha256');
        $named = [];
        foreach (self::FILES as $i => $path) {
            if (preg_match('~^Aamio-Guide-SHA256: ([0-9a-f]{64}) ' . preg_quote($path, '~') . '\z~', $lines[$i] ?? '', $sum) === 1) {
                $named[$path] = $sum[1];
            }
        }
        if (count($lines) !== count(self::FILES) || count($named) !== count(self::FILES)) {
            throw self::bad('files_unclear', 'the guide does not name its three files in the way this aamio knows', 'The guide itself is verified. ' . self::UPDATE);
        }

        return $named;
    }

    /**
     * How each domain stands: match when it names the three keys in DNS, each in one record of its own, and differs, none
     * or unanswered by the first record that is off.
     *
     * @return array<string, string>
     */
    private static function domains(): array
    {
        $wanted = [];
        foreach (self::DOMAINS as $domain) {
            $wanted[$domain]['_aamio-sign.' . $domain] = self::POLICY;
            foreach (self::world('keys') as $slot => $key) {
                $wanted[$domain][$slot . '._aamio-sign.' . $domain] = 'v=aamio1; pk=' . $key;
            }
        }
        $held = self::world('look')(array_map('array_keys', array_values($wanted)));
        $states = [];
        foreach ($wanted as $domain => $records) {
            $states[$domain] = 'match';
            foreach ($records as $name => $value) {
                if ($held[$name] !== [$value]) {
                    $states[$domain] = match ($held[$name]) { null => 'unanswered', [] => 'none', default => 'differs' };
                    break;
                }
            }
        }

        return $states;
    }

    /**
     * Nothing when the domains that name the keys are enough and the guide's own is one of them.
     *
     * A domain with no record says no more about the keys than one that gives no answer. Another record speaks against them.
     */
    private static function agreed(array $states): void
    {
        $agree = array_keys($states, 'match', true);
        $quiet = array_keys(array_filter($states, static fn (string $state): bool => in_array($state, ['none', 'unanswered'], true)));
        if (count($agree) >= self::DOMAINS_NEEDED && in_array(self::DOMAINS[0], $agree, true)) {
            return;
        }
        $said = count($agree) . ' of the ' . count(self::DOMAINS) . ' domains name the three keys in DNS, and it takes ' . self::DOMAINS_NEEDED . ' with ' . self::DOMAINS[0] . ' among them';
        if (count($agree) + count($quiet) >= self::DOMAINS_NEEDED && in_array(self::DOMAINS[0], [...$agree, ...$quiet], true)) {
            throw new GuideStop('unavailable', 'dns_unavailable', $said . '. No record came from ' . implode(', ', $quiet), 'Nothing is verified. Try again in a while, or from another network.');
        }
        throw self::bad('dns_mismatch', $said, 'Do not follow the guide. Try from another network, and update aamio, in case the keys are new.');
    }

    /** A JSON object from Verifyum, and in $halves whether half a character stood in it and was given a sign of its own. */
    private static function verifyum(string $url, bool &$halves = false): \stdClass
    {
        $said = 'an answer that is not a JSON object';
        try {
            $text = self::world('fetch')($url, self::PROOF_MOST);
            $answer = json_decode($text);
            // Half a character, \ud800 to \udfff with no other half beside it, is JSON to the other clients and no text to PHP.
            $halves = $answer === null && json_last_error() === JSON_ERROR_UTF16;
            if ($halves) {
                $answer = json_decode(self::withoutHalves($text));
            }
            if ($answer instanceof \stdClass) {
                return $answer;
            }
        } catch (\RuntimeException $error) {
            $said = $error->getMessage();
        }
        throw new GuideStop('unavailable', 'proof_unavailable', 'Verifyum gave no proof to check: ' . $said, self::TRY_AGAIN);
    }

    /**
     * The JSON text with each half of a character that stands alone written as a sign of its own, from U+F0000 on, which
     * nobody writes: two halves are then alike where they are the same half, as they are to the other clients.
     */
    private static function withoutHalves(string $json): string
    {
        // Two halves that belong together, then any other escape, of which those that are one half are caught.
        return (string) preg_replace_callback('~\\\\u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|\\\\(?:u([dD][89a-fA-F][0-9a-fA-F]{2})|.)~s',
            static function (array $found): string {
                if (!isset($found[1])) {
                    return $found[0];
                }
                $sign = 0xe0000 + hexdec($found[1]) - 0xd800;

                return sprintf('\\u%04x\\u%04x', 0xd800 + ($sign >> 10), 0xdc00 + ($sign & 0x3ff));
            }, $json);
    }

    /** The fields of an object in their order, when they are these, and each is a text or a whole number. Else null. */
    private static function plain(mixed $object, array $names): ?array
    {
        $fields = $object instanceof \stdClass ? (array) $object : [];
        ksort($fields, SORT_STRING);
        if (array_keys($fields) !== $names) {
            return null;
        }
        foreach ($fields as $name => $value) {
            // 2.0 is written as 2 where the signature is checked.
            $fields[$name] = $value = self::number($value);
            if (!is_string($value) && (!is_int($value) || abs($value) >= self::NUMBER_END)) {
                return null;
            }
        }

        return $fields;
    }

    /** A whole number as the integer it is, however it was written: 2.0 is 2, as it is in JavaScript and to Python here. */
    private static function number(mixed $value): mixed
    {
        return is_float($value) && floor($value) === $value && abs($value) < self::NUMBER_END ? (int) $value : $value;
    }

    /** The time Verifyum has for the signatures, from a finalized proof its service signed, in seconds since 1970. */
    private static function provenAt(string $signed, string $nonce, string $proofId, int $issued): int
    {
        $manifest = '{"file":{"hash":{"algorithm":"sha256","value":"' . hash('sha256', $signed) . '"},"size":"' . strlen($signed) . '"},"nonce":"' . $nonce . '","protocol":"verifyum","version":2}';
        $commitment = hash('sha256', "verifyum:commitment:v2\n" . $manifest);
        $halves = false;
        $proof = self::verifyum('https://' . $proofId . '.verifyum.com/.well-known/verifyum.json', $halves);
        $by = $proof->service_signature ?? null;
        $anchor = self::plain($proof->anchor ?? null, self::ANCHOR_FIELDS);
        unset($proof->service_signature);
        // The anchor is looked at by itself, and until then something plain stands in its place.
        $proof->anchor = '';
        $proof = self::plain($proof, self::PROOF_FIELDS);
        if ($proof === null || $anchor === null
            || $proof['schema'] !== 'https://verifyum.com/schema/proof-v2.json' || $proof['protocol'] !== 'verifyum' || $proof['version'] !== 2
            || $proof['proof_id'] !== $proofId || $proof['commitment'] !== 'sha256:' . $commitment
            || $anchor['provider'] !== 'solana' || $anchor['network'] !== 'mainnet-beta' || $anchor['status'] !== 'finalized'
            || $anchor['memo'] !== 'verifyum:v2:id=' . $proofId . ';alg=sha256;commitment=' . $commitment
            || preg_match(self::MOMENT, (string) $anchor['block_time'], $time) !== 1) {
            throw self::bad('proof_invalid', 'the proof at Verifyum is not a finalized one for these signatures');
        }
        $listed = self::verifyum('https://verifyum.com/.well-known/verifyum-service-keys.json')->keys ?? null;
        $key = $signature = null;
        foreach (is_array($listed) && $by instanceof \stdClass ? $listed : [] as $one) {
            if ($one instanceof \stdClass && self::number($one->key_id ?? null) === self::number($by->key_id ?? null) && ($one->network ?? null) === 'mainnet-beta'
                && ($one->algorithm ?? null) === 'ed25519' && ($by->algorithm ?? null) === 'ed25519' && in_array($one->status ?? null, ['active', 'retired'], true)) {
                $key = self::raw($one->public_key ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
                $signature = self::raw($by->value ?? null, SODIUM_CRYPTO_SIGN_BYTES);
                break;
            }
        }
        $whole = json_encode(['anchor' => $anchor] + $proof, self::AS_IT_IS);
        [, $year, $month, $day, $hour, $minute, $second] = array_map('intval', $time);
        $at = (int) gmmktime($hour, $minute, $second, $month, $day, $year);
        // Half a character has no bytes of its own, so it is in no text that was signed, whatever sign stands for it here.
        $unsigned = $halves && preg_match('/[\x{f0000}-\x{f07ff}]/u', $whole) === 1;
        if ($key === null || $signature === null || $unsigned || self::moment($at) !== $anchor['block_time'] || !sodium_crypto_sign_verify_detached($signature, $whole, $key)) {
            throw self::bad('proof_invalid', 'the proof is not signed by a key Verifyum names');
        }
        if ($at < $issued || $at - $issued > self::PROOF_SECONDS) {
            throw self::bad('proof_invalid', 'the signatures were there at ' . self::moment($at) . ', and not within ' . self::PROOF_SECONDS . ' seconds after ' . self::moment($issued));
        }

        return $at;
    }

    /**
     * The guides verified from this home before, as revision to packages. A folder that is not there holds none.
     *
     * @return array<int, list<string>>
     */
    private static function known(string $folder): array
    {
        for ($again = true; ; $again = false) {
            clearstatcache(true, $folder);
            [$names, $said] = self::tried(static fn (): array|false => self::world('list')($folder));
            if ($names !== false) {
                break;
            }
            // Windows' own number says that nothing is there. PHP's can be left from another call there.
            $missing = preg_match('/\(code: ([0-9]+)\)/', $said, $code) === 1 ? in_array($code[1], ['2', '3'], true) : str_contains($said, '(errno 2)');
            if ($missing && !file_exists($folder)) {
                return [];
            }
            // Not there at the look and there a moment after: another check has made it meanwhile, and a second look reads it.
            if (!$missing || !$again) {
                throw new GuideStop('unavailable', 'history_unreadable', 'the guides verified before are remembered in ' . $folder . ', which could not be read (' . self::why($said) . ')',
                    'See to the folder, so that an older guide can be told from the newest seen. Moved away, the next check counts as the first.');
            }
        }
        $known = [];
        foreach ($names as $name) {
            if (preg_match(self::SEEN, $name, $seen) === 1) {
                $known[(int) $seen[1]][] = $seen[2];
            }
        }

        return $known;
    }

    /** One file for one guide, and its name says it all, so two checks at once need no lock. The reason, when it is not there. */
    private static function remember(string $folder, int $revision, string $package, string $digest): ?string
    {
        $note = $folder . DIRECTORY_SEPARATOR . $revision . '-' . $package;
        $line = '{"revision":' . $revision . ',"package_id":"' . $package . '","shake256":"' . $digest . '","verified_at":"' . self::moment(self::world('clock')()) . "\"}\n";
        [$made, $said] = self::tried(static function () use ($folder, $note, $line): bool {
            Storage::makePrivateDir($folder);
            $handle = fopen($note, 'x');
            if ($handle === false) {
                return false;
            }
            fwrite($handle, $line);
            fclose($handle);

            return true;
        });
        clearstatcache(true, $note);
        if (!$made && !file_exists($note)) {
            return self::why($said);
        }
        // The name is on disk when the folder is. Windows has no such call for a folder, and no file system has to take it.
        if (PHP_OS_FAMILY !== 'Windows') {
            self::tried(static function () use ($folder): void {
                $held = fopen($folder, 'r');
                if ($held !== false) {
                    fsync($held);
                    fclose($held);
                }
            });
        }

        return null;
    }

    /** What a call gives, and all that PHP had to say while it ran, whatever becomes of its warnings elsewhere. */
    private static function tried(callable $call): array
    {
        $said = [];
        set_error_handler(static function (int $level, string $message) use (&$said): bool {
            $said[] = $message;

            return true;
        });
        try {
            return [$call(), implode("\n", $said)];
        } finally {
            restore_error_handler();
        }
    }

    /** The reason in the first of PHP's warnings: the system's words for it, or Windows' number, whose words PHP cuts short. */
    private static function why(string $said): string
    {
        $first = explode("\n", $said)[0];
        if (preg_match('/\(code: ([0-9]+)\)/', $first, $code) === 1) {
            return 'Windows error ' . $code[1];
        }

        return trim(substr($first, (int) strrpos($first, ':')), ': ');
    }

    /**
     * Fetches the files the guide names and puts each with the others, by what became of it.
     *
     * @param array<string, array{status: string, sha256: string}> $files
     * @param array<string, string> $named
     */
    private static function others(array &$files, array $named): void
    {
        $changed = $missing = [];
        foreach ($named as $path => $sum) {
            $files[$path] = ['status' => 'verified', 'sha256' => $sum];
            try {
                if (hash('sha256', self::world('fetch')(self::ORIGIN . $path, self::FILE_MOST)) !== $sum) {
                    $files[$path]['status'] = 'invalid';
                    $changed[] = self::ORIGIN . $path;
                }
            } catch (\RuntimeException $error) {
                $files[$path]['status'] = 'unavailable';
                $missing[] = self::ORIGIN . $path . ' (' . $error->getMessage() . ')';
            }
        }
        $lacking = 'could not be fetched: ' . implode(', ', $missing);
        if ($changed !== []) {
            throw self::bad('file_changed', 'not the file the guide names: ' . implode(', ', $changed) . ($missing === [] ? '' : ', and ' . $lacking), 'The guide itself is verified. Do not follow a file that is not.');
        }
        if ($missing !== []) {
            throw new GuideStop('unavailable', 'file_unavailable', $lacking, 'The guide itself is verified. Try again in a while for the rest.');
        }
    }

    /**
     * A path from the root down, written as aamio-python and aamio for Node write it, so that all of them find the same
     * folder. Nothing has to be there yet.
     */
    private static function absolute(string $path): string
    {
        $slash = DIRECTORY_SEPARATOR;
        // On Windows a path has a drive or a share before its root.
        $cut = static function (string $path) use ($slash): array {
            $path = $slash === '/' ? $path : strtr($path, '/', '\\');
            $drive = $slash !== '/' && preg_match('~^(?:[A-Za-z]:|\\\\\\\\[^\\\\]+\\\\[^\\\\]+)~', $path, $start) === 1 ? $start[0] : '';

            return [$drive, substr($path, strlen($drive))];
        };
        [$drive, $rest] = $cut($path);
        [$here, $below] = $cut((string) getcwd());
        if (!str_starts_with($rest, $slash)) {
            // From the folder this runs in, or from the top of another drive than the one that is on.
            $rest = ($drive === '' || strcasecmp($drive, $here) === 0 ? $below : '') . $slash . $rest;
        }
        $steps = [];
        foreach (explode($slash, $rest) as $step) {
            if ($step === '..') {
                array_pop($steps);
            } elseif ($step !== '' && $step !== '.') {
                $steps[] = $step;
            }
        }

        return ($drive === '' ? $here : $drive) . $slash . implode($slash, $steps);
    }
}
