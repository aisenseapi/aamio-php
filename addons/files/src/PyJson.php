<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * JSON as the add-on takes it and gives it, the same as aamio-python's json module does for aamio-files.
 *
 * Python's json reads 1.0, 1e0, NaN and Infinity as floats, which a version-1 offer or packet refuses where it asks
 * for an integer. PHP keeps an integer and a float apart once a text is read, but json_decode refuses NaN and
 * Infinity, a lone surrogate escape and a nesting Python takes, so texts are read here as Python reads them: a number
 * with a fraction or an exponent a float, NaN and Infinity floats, a key seen twice in its first place with its last
 * value, and a lone surrogate kept as the three bytes it is in UTF-8 with surrogates passed, as Python's str keeps it.
 * Bytes are decoded as json.loads decodes them, by their byte order mark or their zeros, and an answer is written as
 * json.dumps(..., ensure_ascii=True) writes it. The same as the Node edition's json.js.
 */
final class PyJson
{
    /** Python's recursion stops a deeper text before this, and the add-on answers invalid_input for it. */
    public const DEPTH = 990;

    private const ESCAPES = ['"' => '"', '\\' => '\\', '/' => '/', 'b' => "\x08", 'f' => "\x0c", 'n' => "\n", 'r' => "\r", 't' => "\t"];

    /**
     * $text as Python's json.loads reads a str: standard JSON, and NaN, Infinity and -Infinity besides. An object is an
     * array of its keys in the order first seen, a list a list. A JsonError when it is not JSON, or nested deeper than
     * Python reads.
     */
    public static function parse(string $text): mixed
    {
        $at = 0;
        $value = self::value($text, $at, 0);
        self::space($text, $at);
        if ($at < strlen($text)) {
            throw new JsonError('extra data at character ' . $at);
        }

        return $value;
    }

    private static function space(string $text, int &$at): void
    {
        $length = strlen($text);
        while ($at < $length && ($text[$at] === ' ' || $text[$at] === "\t" || $text[$at] === "\n" || $text[$at] === "\r")) {
            $at++;
        }
    }

    private static function value(string $text, int &$at, int $depth): mixed
    {
        if ($depth > self::DEPTH) {
            throw new JsonError('nested too deep');
        }
        self::space($text, $at);
        $c = $text[$at] ?? '';
        if ($c === '{') {
            $at++;
            $object = [];
            self::space($text, $at);
            if (($text[$at] ?? '') === '}') {
                $at++;

                return $object;
            }
            while (true) {
                self::space($text, $at);
                if (($text[$at] ?? '') !== '"') {
                    throw new JsonError('expecting a property name at character ' . $at);
                }
                $key = self::string($text, $at);
                self::space($text, $at);
                if (($text[$at] ?? '') !== ':') {
                    throw new JsonError("expecting ':' at character " . $at);
                }
                $at++;
                $object[$key] = self::value($text, $at, $depth + 1);
                self::space($text, $at);
                $next = $text[$at] ?? '';
                if ($next === ',') {
                    $at++;
                    continue;
                }
                if ($next === '}') {
                    $at++;

                    return $object;
                }
                throw new JsonError("expecting ',' or '}' at character " . $at);
            }
        }
        if ($c === '[') {
            $at++;
            $list = [];
            self::space($text, $at);
            if (($text[$at] ?? '') === ']') {
                $at++;

                return $list;
            }
            while (true) {
                $list[] = self::value($text, $at, $depth + 1);
                self::space($text, $at);
                $next = $text[$at] ?? '';
                if ($next === ',') {
                    $at++;
                    continue;
                }
                if ($next === ']') {
                    $at++;

                    return $list;
                }
                throw new JsonError("expecting ',' or ']' at character " . $at);
            }
        }
        if ($c === '"') {
            return self::string($text, $at);
        }
        foreach ([['true', true], ['false', false], ['null', null], ['NaN', NAN], ['Infinity', INF], ['-Infinity', -INF]] as [$word, $made]) {
            if (substr_compare($text, $word, $at, strlen($word)) === 0) {
                $at += strlen($word);

                return $made;
            }
        }
        if (preg_match('/-?(?:0|[1-9][0-9]*)(\.[0-9]+)?([eE][-+]?[0-9]+)?/A', $text, $m, 0, $at) !== 1) {
            throw new JsonError('expecting a value at character ' . $at);
        }
        $at += strlen($m[0]);
        if (($m[1] ?? '') !== '' || ($m[2] ?? '') !== '') {
            return (float) $m[0];
        }
        // An integer PHP cannot hold is a float here, where Python's has no end: either way no check that wants an
        // integer of the add-on's size takes it, and every answer is the same.
        $int = filter_var($m[0], FILTER_VALIDATE_INT);

        return $int === false ? (float) $m[0] : $int;
    }

    private static function string(string $text, int &$at): string
    {
        $at++;
        $out = '';
        $length = strlen($text);
        while (true) {
            if ($at >= $length) {
                throw new JsonError('unterminated string');
            }
            $c = $text[$at];
            if ($c === '"') {
                $at++;

                return $out;
            }
            if (ord($c) < 0x20) {
                throw new JsonError('invalid control character at character ' . $at);
            }
            if ($c !== '\\') {
                // A run of plain bytes at once.
                $run = strcspn($text, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f", $at);
                $out .= substr($text, $at, $run);
                $at += $run;
                continue;
            }
            $e = $text[$at + 1] ?? '';
            if ($e === 'u') {
                $unit = self::hex4($text, $at + 2);
                $at += 6;
                // A pair of surrogates is one character, as Python joins them; one alone stays itself.
                if ($unit >= 0xd800 && $unit <= 0xdbff && substr($text, $at, 2) === '\\u') {
                    $low = self::hex4($text, $at + 2);
                    if ($low >= 0xdc00 && $low <= 0xdfff) {
                        $at += 6;
                        $out .= self::utf8(0x10000 + (($unit - 0xd800) << 10) + ($low - 0xdc00));
                        continue;
                    }
                }
                $out .= self::utf8($unit);
                continue;
            }
            if ($e !== '' && isset(self::ESCAPES[$e])) {
                $out .= self::ESCAPES[$e];
                $at += 2;
                continue;
            }
            throw new JsonError('invalid escape at character ' . $at);
        }
    }

    private static function hex4(string $text, int $at): int
    {
        $hex = substr($text, $at, 4);
        if (strlen($hex) !== 4 || !ctype_xdigit($hex)) {
            throw new JsonError('invalid \\u escape at character ' . $at);
        }

        return (int) hexdec($hex);
    }

    /** A code point in UTF-8, a surrogate too, as Python's surrogatepass writes it. */
    public static function utf8(int $point): string
    {
        if ($point < 0x80) {
            return chr($point);
        }
        if ($point < 0x800) {
            return chr(0xc0 | ($point >> 6)) . chr(0x80 | ($point & 0x3f));
        }
        if ($point < 0x10000) {
            return chr(0xe0 | ($point >> 12)) . chr(0x80 | (($point >> 6) & 0x3f)) . chr(0x80 | ($point & 0x3f));
        }

        return chr(0xf0 | ($point >> 18)) . chr(0x80 | (($point >> 12) & 0x3f)) . chr(0x80 | (($point >> 6) & 0x3f)) . chr(0x80 | ($point & 0x3f));
    }

    /** The encoding json.loads gives bytes, as json.detect_encoding does it. */
    public static function detectEncoding(string $b): string
    {
        $starts = static fn (string $with): bool => strncmp($b, $with, strlen($with)) === 0;
        if ($starts("\x00\x00\xfe\xff") || $starts("\xff\xfe\x00\x00")) {
            return 'utf-32';
        }
        if ($starts("\xfe\xff") || $starts("\xff\xfe")) {
            return 'utf-16';
        }
        if ($starts("\xef\xbb\xbf")) {
            return 'utf-8-sig';
        }
        $length = strlen($b);
        if ($length >= 4) {
            if ($b[0] === "\x00") {
                return $b[1] !== "\x00" ? 'utf-16-be' : 'utf-32-be';
            }
            if ($b[1] === "\x00") {
                return $b[2] !== "\x00" || $b[3] !== "\x00" ? 'utf-16-le' : 'utf-32-le';
            }
        } elseif ($length === 2) {
            if ($b[0] === "\x00") {
                return 'utf-16-be';
            }
            if ($b[1] === "\x00") {
                return 'utf-16-le';
            }
        }

        return 'utf-8';
    }

    /**
     * Bytes as the text json.loads reads from them, decoded with surrogates passed as Python does it: UTF-8 with a lone
     * surrogate's three bytes taken, and UTF-16 or UTF-32 written out in UTF-8. A JsonError when they are not that
     * encoding, as Python's UnicodeDecodeError, which the add-on answers invalid_input for too.
     */
    public static function decode(string $b): string
    {
        switch (self::detectEncoding($b)) {
            case 'utf-32':
                return self::utf32(substr($b, 4), $b[0] === "\xff");
            case 'utf-32-be':
                return self::utf32($b, false);
            case 'utf-32-le':
                return self::utf32($b, true);
            case 'utf-16':
                return self::utf16(substr($b, 2), $b[0] === "\xff");
            case 'utf-16-be':
                return self::utf16($b, false);
            case 'utf-16-le':
                return self::utf16($b, true);
            case 'utf-8-sig':
                return self::checkedUtf8(substr($b, 3), true);
            default:
                return self::checkedUtf8($b, true);
        }
    }

    /** UTF-8, with the three bytes of a surrogate taken when $surrogates, as Python's surrogatepass takes them. */
    public static function checkedUtf8(string $b, bool $surrogates): string
    {
        // PCRE's own check of UTF-8, which never backtracks: a pattern that walked the bytes itself ran out of stack on an
        // answer of 22 kB and called it no UTF-8. A surrogate's three bytes stand in as a plain character when passed.
        $checked = $surrogates ? (string) preg_replace('/\xed[\xa0-\xbf][\x80-\xbf]/', 'x', $b) : $b;
        if (preg_match('//u', $checked) !== 1) {
            throw new JsonError('not UTF-8');
        }

        return $b;
    }

    private static function utf16(string $b, bool $little): string
    {
        if (strlen($b) % 2 !== 0) {
            throw new JsonError('truncated UTF-16');
        }
        $units = array_values(unpack($little ? 'v*' : 'n*', $b) ?: []);
        $out = '';
        $count = count($units);
        for ($i = 0; $i < $count; $i++) {
            $unit = $units[$i];
            if ($unit >= 0xd800 && $unit <= 0xdbff && $i + 1 < $count && $units[$i + 1] >= 0xdc00 && $units[$i + 1] <= 0xdfff) {
                $out .= self::utf8(0x10000 + (($unit - 0xd800) << 10) + ($units[$i + 1] - 0xdc00));
                $i++;
                continue;
            }
            $out .= self::utf8($unit);
        }

        return $out;
    }

    private static function utf32(string $b, bool $little): string
    {
        if (strlen($b) % 4 !== 0) {
            throw new JsonError('truncated UTF-32');
        }
        $out = '';
        foreach (unpack($little ? 'V*' : 'N*', $b) ?: [] as $point) {
            if ($point > 0x10ffff) {
                throw new JsonError('not UTF-32');
            }
            $out .= self::utf8($point);
        }

        return $out;
    }

    /** $value as json.dumps(value, ensure_ascii=True, separators=($item, $key)) writes it, keys in their order. */
    public static function dumps(mixed $value, string $item = ', ', string $key = ': '): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (is_nan($value)) {
                return 'NaN';
            }
            if (is_infinite($value)) {
                return $value > 0 ? 'Infinity' : '-Infinity';
            }
            $text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);

            return is_string($text) ? $text : (string) $value;
        }
        if (is_string($value)) {
            return self::string_($value);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '[' . implode($item, array_map(static fn (mixed $one): string => self::dumps($one, $item, $key), $value)) . ']';
            }
            $parts = [];
            foreach ($value as $name => $one) {
                $parts[] = self::string_((string) $name) . $key . self::dumps($one, $item, $key);
            }

            return '{' . implode($item, $parts) . '}';
        }
        if ($value instanceof \stdClass) {
            $parts = [];
            foreach (get_object_vars($value) as $name => $one) {
                $parts[] = self::string_((string) $name) . $key . self::dumps($one, $item, $key);
            }

            return '{' . implode($item, $parts) . '}';
        }
        throw new \TypeError('Object of type ' . get_debug_type($value) . ' is not JSON serializable');
    }

    /** $value as json.dumps(value, ensure_ascii=True): how an answer goes to standard output. */
    public static function ascii(mixed $value): string
    {
        return self::dumps($value);
    }

    /** $value as json.dumps(value, ensure_ascii=True, separators=(",", ":")): compact, every character past ASCII escaped. */
    public static function compact(mixed $value): string
    {
        return self::dumps($value, ',', ':');
    }

    /** A string as json.dumps writes it with ensure_ascii: every character outside space to tilde escaped, in lowercase hex. */
    private static function string_(string $text): string
    {
        $out = '"';
        $length = strlen($text);
        $i = 0;
        while ($i < $length) {
            $byte = ord($text[$i]);
            if ($byte >= 0x20 && $byte <= 0x7e) {
                $c = $text[$i];
                $out .= $c === '"' ? '\\"' : ($c === '\\' ? '\\\\' : $c);
                $i++;
                continue;
            }
            if ($byte < 0x80) {
                $out .= match ($byte) {
                    0x08 => '\\b', 0x0c => '\\f', 0x0a => '\\n', 0x0d => '\\r', 0x09 => '\\t',
                    default => sprintf('\\u%04x', $byte),
                };
                $i++;
                continue;
            }
            // A code point of two to four bytes, a lone surrogate's three too.
            $size = $byte >= 0xf0 ? 4 : ($byte >= 0xe0 ? 3 : 2);
            $chunk = substr($text, $i, $size);
            $point = match ($size) {
                2 => (($byte & 0x1f) << 6) | (ord($chunk[1] ?? "\x80") & 0x3f),
                3 => (($byte & 0x0f) << 12) | ((ord($chunk[1] ?? "\x80") & 0x3f) << 6) | (ord($chunk[2] ?? "\x80") & 0x3f),
                default => (($byte & 0x07) << 18) | ((ord($chunk[1] ?? "\x80") & 0x3f) << 12) | ((ord($chunk[2] ?? "\x80") & 0x3f) << 6) | (ord($chunk[3] ?? "\x80") & 0x3f),
            };
            if ($point >= 0x10000) {
                $point -= 0x10000;
                $out .= sprintf('\\u%04x\\u%04x', 0xd800 + ($point >> 10), 0xdc00 + ($point & 0x3ff));
            } else {
                $out .= sprintf('\\u%04x', $point);
            }
            $i += $size;
        }

        return $out . '"';
    }
}
