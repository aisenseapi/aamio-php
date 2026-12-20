<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * Version one of data.files: describe a file of up to 16 KiB, check an offer and its name, pack the accepted file, and
 * save it without replacing anything. All paths are local choices, except the checked basename. The same as
 * aamio-python's aamio_files.files in aamio-files 0.4.5, check for check and in the same order, so the editions refuse
 * the same offers and packets with the same reasons.
 *
 * Values are what PyJson gives: an object is an array that is no list, an integer an int, and a number with a fraction
 * or an exponent a float, which no check that asks for an integer takes. Characters are counted with PCRE, since the
 * portable PHP this runs on has no mbstring.
 */
final class Files
{
    public const LIMIT = 16384;
    /** Names Windows keeps for devices, before a name's first dot and with its spaces at the end taken off. */
    public const RESERVED = ['CON', 'PRN', 'AUX', 'NUL', 'CONIN$', 'CONOUT$',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', 'COM¹', 'COM²', 'COM³',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9', 'LPT¹', 'LPT²', 'LPT³'];

    /** An object of JSON as PyJson reads it: an array that is no list. An empty object reads as a list, and every check that wants keys refuses it either way. */
    public static function isObject(mixed $value): bool
    {
        return is_array($value) && $value !== [] && !array_is_list($value);
    }

    /** Whether $object has exactly these keys, as Python's set(frame) == {...}. */
    public static function sameKeys(array $object, array $keys): bool
    {
        $have = array_map('strval', array_keys($object));
        sort($have);
        sort($keys);

        return $have === $keys;
    }

    /** The characters of a string, or null when it is not UTF-8 (a lone surrogate's bytes are no character here). */
    public static function characters(string $text): ?array
    {
        if (preg_match_all('/./su', $text, $m) === false || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        return $m[0];
    }

    /** A letter or a number in any script: Python's str.isalnum. */
    public static function alnum(string $c): bool
    {
        return preg_match('/\A[\p{L}\p{N}]\z/u', $c) === 1;
    }

    /**
     * Python's str.upper() of the part of a name the device check looks at. That part is letters, digits, spaces and
     * dashes or underscores by then; of the letters, the dotless i and the long s are the only ones outside ASCII whose
     * capital is a letter of the names kept, as Python's upper() gives them.
     */
    private static function upper(string $text): string
    {
        return strtr($text, ['ı' => 'I', 'ſ' => 'S', 'a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D', 'e' => 'E', 'f' => 'F', 'g' => 'G', 'h' => 'H', 'i' => 'I',
            'j' => 'J', 'k' => 'K', 'l' => 'L', 'm' => 'M', 'n' => 'N', 'o' => 'O', 'p' => 'P', 'q' => 'Q', 'r' => 'R', 's' => 'S', 't' => 'T', 'u' => 'U',
            'v' => 'V', 'w' => 'W', 'x' => 'X', 'y' => 'Y', 'z' => 'Z']);
    }

    public static function nameOnDisk(mixed $name): string
    {
        $chars = is_string($name) ? self::characters($name) : null;
        $ok = $chars !== null && count($chars) >= 1 && count($chars) <= 96
            && self::alnum($chars[0]) && !str_ends_with($name, '.') && !str_ends_with($name, ' ');
        if ($ok) {
            foreach ($chars as $c) {
                if (!self::alnum($c) && !in_array($c, [' ', '.', '_', '-'], true)) {
                    $ok = false;
                    break;
                }
            }
        }
        $ok = $ok && !in_array(self::upper(rtrim(explode('.', $name, 2)[0], ' ')), self::RESERVED, true) && strlen($name) <= 180;
        if (!$ok) {
            throw new Invalid('invalid_name', 'Use a short filename with letters, digits, spaces, dots, dashes or underscores.');
        }

        return $name;
    }

    /**
     * The bytes of a regular file of at most LIMIT bytes. A folder is refused as the system refuses Python's open of one:
     * on Windows with permission denied, file_io; elsewhere it opens and is no regular file, file_limit. Nothing that is
     * not a regular file is opened, so a pipe with no writer is never waited on.
     */
    public static function readBytes(string $path, int $limit = self::LIMIT): string
    {
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            throw FileIo::missing($path);
        }
        if (is_dir($path) && PHP_OS_FAMILY === 'Windows') {
            throw FileIo::denied($path);
        }
        if (!is_file($path) || (int) @filesize($path) > $limit) {
            throw new Invalid('file_limit', 'Select a regular file of at most ' . $limit . ' bytes.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw FileIo::said('could not open', $path);
        }
        try {
            $data = '';
            while (strlen($data) <= $limit && !feof($handle)) {
                $chunk = fread($handle, $limit + 1 - strlen($data));
                if ($chunk === false) {
                    throw FileIo::said('could not read', $path);
                }
                if ($chunk === '') {
                    break;
                }
                $data .= $chunk;
            }
        } finally {
            fclose($handle);
        }
        if (strlen($data) > $limit) {
            throw new Invalid('file_limit', 'Select a file of at most ' . $limit . ' bytes.');
        }

        return $data;
    }

    public static function digest(string $data): string
    {
        return hash('sha256', $data);
    }

    /** A path's last part, as Python's Path(path).name gives it on this system. */
    public static function basename(string $path): string
    {
        $trimmed = rtrim($path, PHP_OS_FAMILY === 'Windows' ? '/\\' : '/');
        if ($trimmed === '' || $trimmed === '.') {
            return '';
        }
        $parts = preg_split(PHP_OS_FAMILY === 'Windows' ? '![/\\\\]!' : '!/!', $trimmed) ?: [''];
        $last = (string) end($parts);
        if (PHP_OS_FAMILY === 'Windows' && preg_match('/\A[A-Za-z]:\z/', $last) === 1) {
            return '';
        }

        return $last === '.' ? '' : $last;
    }

    public static function offer(string $path): array
    {
        $name = self::nameOnDisk(self::basename($path));
        $data = self::readBytes($path);

        return ['v' => 1, 'kind' => 'offer', 'id' => bin2hex(random_bytes(16)), 'name' => $name, 'size' => strlen($data), 'sha256' => self::digest($data)];
    }

    /** The offer, when it is one of version 1 that this edition takes. */
    public static function inspect(mixed $frame): array
    {
        if (!self::isObject($frame) || !self::sameKeys($frame, ['v', 'kind', 'id', 'name', 'size', 'sha256'])
            || !is_int($frame['v']) || $frame['v'] !== 1 || $frame['kind'] !== 'offer'
            || !is_string($frame['id']) || preg_match('/\A[0-9a-f]{32}\z/', $frame['id']) !== 1
            || !is_string($frame['sha256']) || preg_match('/\A[0-9a-f]{64}\z/', $frame['sha256']) !== 1
            || !is_int($frame['size']) || $frame['size'] < 0 || $frame['size'] > self::LIMIT) {
            throw new Invalid('invalid_offer', 'Request a new version-1 offer of at most 16384 bytes.');
        }
        self::nameOnDisk($frame['name']);

        return $frame;
    }

    public static function control(string $kind, array $agreement): array
    {
        return ['v' => $agreement['v'] ?? 1, 'kind' => $kind, 'id' => $agreement['id'], 'sha256' => $agreement['sha256']];
    }

    public static function verify(string $data, array $agreement): void
    {
        if (strlen($data) !== $agreement['size'] || self::digest($data) !== $agreement['sha256']) {
            throw new Invalid('content_changed', 'The contents do not match the accepted offer. Make a new offer.');
        }
    }

    public static function pack(string $path, array $agreement): array
    {
        self::inspect($agreement);
        $data = self::readBytes($path);
        self::verify($data, $agreement);

        return self::control('data', $agreement) + ['base64' => base64_encode($data)];
    }

    /** Standard base64 with its padding, as Python's b64decode(validate=True) takes it; null when it is not. */
    private static function strictBase64(string $encoded): ?string
    {
        if (strlen($encoded) % 4 !== 0 || preg_match('/\A[A-Za-z0-9+\/]*={0,2}\z/', $encoded) !== 1) {
            return null;
        }
        $data = base64_decode($encoded, true);

        return $data === false ? null : $data;
    }

    /**
     * The accepted file saved in $directory under its offered name, checked, and never over another file. A complete,
     * flushed file goes into place by a hard link, which replaces nothing; where the filesystem has no links, as FAT
     * and exFAT, a file is made only where no name is. PHP's rename would replace a file on Windows, so it is not used.
     */
    public static function store(array $agreement, mixed $packet, mixed $directory): array
    {
        self::inspect($agreement);
        $expected = self::control('data', $agreement);
        $fits = self::isObject($packet) && self::sameKeys($packet, ['v', 'kind', 'id', 'sha256', 'base64']) && is_int($packet['v']);
        if ($fits) {
            foreach ($expected as $key => $value) {
                if ($packet[$key] !== $value) {
                    $fits = false;
                    break;
                }
            }
        }
        if (!$fits) {
            throw new Invalid('wrong_transfer', 'Use the data packet for the accepted offer.');
        }
        $encoded = $packet['base64'];
        $chars = is_string($encoded) ? self::characters($encoded) : null;
        $length = $chars === null ? (is_string($encoded) ? self::looseLength($encoded) : -1) : count($chars);
        if (!is_string($encoded) || $length !== 4 * intdiv($agreement['size'] + 2, 3)) {
            throw new Invalid('bad_length', 'Request the complete data packet again.');
        }
        $data = self::strictBase64($encoded);
        if ($data === null) {
            throw new Invalid('bad_encoding', 'Request a valid base64 data packet.');
        }

        return self::saveBytes($agreement, $data, $directory);
    }

    /**
     * Whether something other than the offered file has its name in the folder, so that saveBytes would refuse it. Known
     * before anything is asked for. False for the file itself, and for one that cannot be read now, as while a sync
     * program holds it: saveBytes decides that one, as it decides what comes after this.
     */
    public static function occupied(array $agreement, string $folder): bool
    {
        $path = $folder . DIRECTORY_SEPARATOR . self::nameOnDisk($agreement['name']);
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            return true;
        }
        if (!file_exists($path)) {
            return false;
        }
        try {
            self::verify(self::readBytes($path, $agreement['size']), $agreement);
        } catch (Invalid) {
            return true;
        } catch (FileIo) {
            return false;
        }

        return false;
    }

    /** Both direct and external transfers finish with the same no-replace write and read-back. */
    public static function saveBytes(array $agreement, string $data, mixed $directory): array
    {
        $external = ($agreement['v'] ?? null) === 3;
        $external ? BigFile::inspect($agreement) : self::inspect($agreement);
        self::verify($data, $agreement);
        // A folder is a path: Python's Path refuses anything else with a TypeError, here as there.
        if (!is_string($directory)) {
            throw new \TypeError('a directory is a path');
        }
        $folder = realpath($directory);
        if ($folder === false) {
            throw FileIo::missing($directory);
        }
        $destination = $folder . DIRECTORY_SEPARATOR . $agreement['name'];
        if (!is_dir($folder)) {
            throw FileIo::notADirectory($folder);
        }
        $stage = $folder . DIRECTORY_SEPARATOR . '.aamio-' . bin2hex(random_bytes(6));
        $handle = @fopen($stage, 'xb');
        if ($handle === false) {
            throw FileIo::said('could not make a file in', $folder);
        }
        try {
            try {
                self::writeAll($handle, $data, $stage);
            } finally {
                fclose($handle);
            }
            self::publish($stage, $destination, $data);
            clearstatcache(true, $destination);
            // As Python reads it: a file there larger than the limit is refused with file_limit as it is read, as Python's
            // read_bytes refuses it, before the name is said to be in use.
            if (is_link($destination) || !is_file($destination) || self::readBytes($destination, $external ? BigFile::LIMIT : self::LIMIT) !== $data) {
                throw new Invalid('name_in_use', 'Check the destination file or choose another folder. No file was overwritten.');
            }
            // The directory entry flushed where the system allows it, before a receipt is given.
            if (PHP_OS_FAMILY !== 'Windows') {
                $dir = @fopen($folder, 'r');
                if ($dir !== false) {
                    @fsync($dir);
                    fclose($dir);
                }
            }
        } finally {
            if (is_file($stage)) {
                @unlink($stage);
            }
        }

        return ['path' => $destination, 'receipt' => self::control('saved', $agreement)];
    }

    /** The characters of a string that is not UTF-8, counted as Python counts a str with surrogates in it. */
    private static function looseLength(string $text): int
    {
        return preg_match_all('/[\x00-\x7f]|[\xc0-\xdf][\x80-\xbf]|[\xe0-\xef][\x80-\xbf]{2}|[\xf0-\xf7][\x80-\xbf]{3}|[\x80-\xff]/s', $text);
    }

    /** @param resource $handle */
    private static function writeAll($handle, string $data, string $path): void
    {
        if (!self::writeComplete($handle, $data)) {
            throw FileIo::said('could not write', $path);
        }
    }

    /** @param resource $handle */
    public static function writeComplete($handle, string $data): bool
    {
        $done = 0;
        $length = strlen($data);
        while ($done < $length) {
            $wrote = fwrite($handle, substr($data, $done));
            if ($wrote === false || $wrote === 0) {
                return false;
            }
            $done += $wrote;
        }

        return fflush($handle) && (!function_exists('fsync') || fsync($handle));
    }

    /** The file at $stage put at $destination, never over another: a hard link, or where the filesystem has none, a new file only. */
    private static function publish(string $stage, string $destination, string $data): void
    {
        if (file_exists($destination) || is_link($destination)) {
            return;
        }
        if (@link($stage, $destination)) {
            return;
        }
        clearstatcache(true, $destination);
        if (file_exists($destination) || is_link($destination)) {
            return;
        }
        // FAT and exFAT have no hard links. A file made only where no name is, written and flushed, replaces nothing either.
        $handle = @fopen($destination, 'xb');
        if ($handle === false) {
            clearstatcache(true, $destination);
            if (file_exists($destination)) {
                return;
            }
            throw FileIo::said('could not make', $destination);
        }
        try {
            self::writeAll($handle, $data, $destination);
        } finally {
            fclose($handle);
        }
    }
}
