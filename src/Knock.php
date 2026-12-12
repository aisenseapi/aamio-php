<?php

declare(strict_types=1);

namespace Aamio;

/**
 * A poke on the local network, format 1: a signed knock on a card, carried in one datagram.
 *
 *     AK1
 *     {"v":1,"card":"aamio:scope/...","key":KEY,"reach":"lan:192.168.1.31:47474","title":...,"text":...,"made_at":...,"ttl":1800}
 *     SIGNATURE
 *
 * The body is a JSON object with exactly the fields above: v, 1; card, the card knocked on, as text; key, the public key
 * of whoever knocks; reach, where that one is reached on the local network, as its aamio-lan says it; title and text,
 * the words; made_at, Unix seconds; ttl, the seconds the knock is good, 60 to 3600. The signature is Ed25519 by key over
 * aamio-knock-v1, a zero byte and the body's bytes as they were sent, 86 characters of base64url. It covers the bytes and
 * not a reading of them, so no runtime has to write JSON the way the others do. The id is the first 32 characters of the
 * SHA-256 of the key, a newline and the body, as a board post's id is. A datagram is at most 2048 bytes.
 *
 * The body is read the same way in all three runtimes, each with the JSON reader it has: a number is whole when it has
 * no fraction, however it is written (1797000000, 1797000000.0 and 1.797e9 alike), made_at is 0 to 9999999999, of two
 * members with one name the last is read, a string with half of a UTF-16 surrogate pair in it is no knock, and a title
 * or a text is blank when it has nothing but spaces, tabs, carriage returns and line feeds. A title and a text are
 * counted in characters, never in bytes.
 *
 * The same as aamio-python's aamio.knock, and tested against the same file, tests/knock_vectors.json.
 */
final class Knock
{
    public const MAGIC = "AK1\n";
    public const SIGNING_PREFIX = "aamio-knock-v1\x00";
    public const MAX_BYTES = 2048;
    public const FIELDS = ['v', 'card', 'key', 'reach', 'title', 'text', 'made_at', 'ttl'];
    public const TTL_MIN = 60;
    public const TTL_MAX = 3600;
    // The clocks of two machines on a network may differ: a knock made this far ahead of the reader's clock is still taken.
    public const SKEW = 120;
    public const TTL_DEFAULT = 1800;
    // The latest made_at a knock has: ten digits of seconds, which every runtime holds exactly.
    public const MADE_MOST = 9999999999;
    public const TITLE_MOST = 120;
    public const TEXT_MOST = 1000;
    // A private, loopback or link-local IPv4 address with its port, as aamio-lan says where it is reached.
    private const REACH = '/^lan:((?:0|[1-9][0-9]{0,2})(?:\.(?:0|[1-9][0-9]{0,2})){3}):(0|[1-9][0-9]{0,4})$/D';
    private const SIGNATURE = '/^[A-Za-z0-9_-]{86}$/D';
    // What a blank title or text has nothing but: space, tab, carriage return and line feed, the same in every runtime.
    private const BLANK = " \t\r\n";
    private const LOCAL = [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['127.0.0.0', 8], ['169.254.0.0', 16]];
    // A float above this is whole to the other two runtimes and held exactly by none: no knock time is near it.
    private const FLOAT_EXACT = 9007199254740992.0;

    private static function number(string $address): ?int
    {
        $value = 0;
        foreach (explode('.', $address) as $part) {
            $part = (int) $part;
            if ($part > 255) {
                return null;
            }
            $value = $value * 256 + $part;
        }
        return $value;
    }

    private static function isLocal(string $address): bool
    {
        $value = self::number($address);
        if ($value === null) {
            return false;
        }
        foreach (self::LOCAL as [$base, $size]) {
            if (intdiv($value, 2 ** (32 - $size)) === intdiv((int) self::number($base), 2 ** (32 - $size))) {
                return true;
            }
        }
        return false;
    }

    /** $text as a place on the local network, lan:IP:PORT with a private, loopback or link-local IPv4 address, or null. */
    public static function reachOf(mixed $text): ?string
    {
        if (!is_string($text) || preg_match(self::REACH, $text, $found) !== 1 || !self::isLocal($found[1])) {
            return null;
        }
        $port = (int) $found[2];
        return $port >= 1 && $port <= 65535 ? $text : null;
    }

    /** $value as a whole number, or null: a JSON number with no fraction however it is written, and never true or false. */
    private static function whole(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= self::FLOAT_EXACT) {
            return (int) $value;
        }
        return null;
    }

    /** @return array{int, int} */
    private static function times(mixed $madeAt, mixed $ttl): array
    {
        $made = self::whole($madeAt);
        $life = self::whole($ttl);
        if ($made === null || $life === null || $made < 0 || $made > self::MADE_MOST || $life < self::TTL_MIN || $life > self::TTL_MAX) {
            throw new NotAKnock('invalid_time');
        }
        return [$made, $life];
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && preg_match('//u', $value) === 1;
    }

    /** The characters of UTF-8 text, as code points: this client needs no mbstring. */
    private static function characters(string $text): int
    {
        return (int) preg_match_all('/./su', $text);
    }

    private static function words(mixed $title, mixed $text): void
    {
        if (!self::isText($title) || trim($title, self::BLANK) === '' || self::characters($title) > self::TITLE_MOST) {
            throw new NotAKnock('invalid_title');
        }
        if (!self::isText($text) || trim($text, self::BLANK) === '' || self::characters($text) > self::TEXT_MOST) {
            throw new NotAKnock('invalid_text');
        }
    }

    /** The datagram of a knock by $keys on $card, as bytes. */
    public static function make(Keys $keys, mixed $card, mixed $reach, mixed $title, mixed $text, mixed $madeAt, mixed $ttl = self::TTL_DEFAULT): string
    {
        self::words($title, $text);
        if (self::reachOf($reach) === null) {
            throw new NotAKnock('invalid_reach');
        }
        if (!self::isText($card)) {
            throw new NotAKnock('invalid_knock');
        }
        // A writer gives whole numbers as whole numbers.
        if (!is_int($madeAt) || !is_int($ttl)) {
            throw new NotAKnock('invalid_time');
        }
        [$made, $life] = self::times($madeAt, $ttl);
        $body = json_encode(['v' => 1, 'card' => $card, 'key' => $keys->public, 'reach' => $reach, 'title' => $title, 'text' => $text, 'made_at' => $made, 'ttl' => $life],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        $data = self::MAGIC . $body . "\n" . $keys->sign(self::SIGNING_PREFIX . $body);
        if (strlen($data) > self::MAX_BYTES) {
            throw new NotAKnock('too_large');
        }
        return $data;
    }

    /**
     * The knock in a datagram, checked: id, key, card, reach, title, text, made_at, ttl and expire_at, or NotAKnock with
     * the reason. Its signature is checked here, and nothing else about the card or the time.
     *
     * @return array{id: string, key: string, card: string, reach: string, title: string, text: string, made_at: int, ttl: int, expire_at: int}
     */
    public static function read(string $data): array
    {
        if (!str_starts_with($data, self::MAGIC)) {
            throw new NotAKnock('not_a_knock');
        }
        if (strlen($data) > self::MAX_BYTES) {
            throw new NotAKnock('too_large');
        }
        $rest = substr($data, strlen(self::MAGIC));
        if (preg_match('//u', $rest) !== 1) {
            throw new NotAKnock('invalid_knock');
        }
        $at = strrpos($rest, "\n");
        if ($at === false) {
            throw new NotAKnock('invalid_knock');
        }
        $body = substr($rest, 0, $at);
        $signature = substr($rest, $at + 1);
        if (str_contains($body, "\n") || preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new NotAKnock('invalid_knock');
        }
        try {
            // A string with half of a pair in it is an error of this reader, and of two members with one name the last is kept.
            $fields = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new NotAKnock('invalid_knock');
        }
        if (!$fields instanceof \stdClass) {
            throw new NotAKnock('invalid_knock');
        }
        $fields = get_object_vars($fields);
        $names = array_map('strval', array_keys($fields));
        sort($names, SORT_STRING);
        $wanted = self::FIELDS;
        sort($wanted, SORT_STRING);
        if ($names !== $wanted || self::whole($fields['v']) !== 1) {
            throw new NotAKnock('invalid_knock');
        }
        ['key' => $key, 'card' => $card, 'reach' => $reach, 'title' => $title, 'text' => $text] = $fields;
        if (!is_string($key) || !Codec::isKey($key) || !is_string($card) || self::reachOf($reach) === null) {
            throw new NotAKnock('invalid_knock');
        }
        self::words($title, $text);
        [$made, $life] = self::times($fields['made_at'], $fields['ttl']);
        if (!Keys::verify($key, $signature, self::SIGNING_PREFIX . $body)) {
            throw new NotAKnock('bad_signature');
        }
        return ['id' => substr(hash('sha256', $key . "\n" . $body), 0, 32), 'key' => $key, 'card' => $card, 'reach' => $reach, 'title' => $title, 'text' => $text,
            'made_at' => $made, 'ttl' => $life, 'expire_at' => $made + $life];
    }
}
