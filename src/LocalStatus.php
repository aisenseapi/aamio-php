<?php

declare(strict_types=1);

namespace Aamio;

/** Private local observations. Never a receipt, an instruction, or an authority to retry. */
final class LocalStatus
{
    public const FILE = 'local-status.json';
    private const LIMIT = 4096;
    private const VALID_FOR = 30;
    private const MAX_EXACT = 9007199254740991;
    private const GROUPS = [
        'pokes' => ['live', 'unanswered'], 'outbox' => ['pending', 'unknown'],
        'transports' => ['up', 'down'], 'carry' => ['awaiting_receipt', 'unknown'], 'wake' => ['active', 'uncertain'],
    ];
    private const MEDIA = ['lan', 'tcp', 'serial', 'bt', 'ble', 'sim-radio', 'earshot', 'qrcast', 'other'];
    private const OUTCOMES = ['confirmed', 'queued', 'handed_over', 'unknown'];
    private const UNREADABLE = ['state' => 'unknown', 'reason' => 'unreadable'];

    private static function fields(mixed $object, array $names): bool
    {
        return $object instanceof \stdClass && count((array) $object) === count($names)
            && !array_diff($names, array_keys((array) $object));
    }

    private static function counters(mixed $object, array $names, int $max): bool
    {
        if (!self::fields($object, $names)) {
            return false;
        }
        foreach ($object as $number) {
            if (!is_int($number) || $number < 0 || $number > $max) {
                return false;
            }
        }

        return true;
    }

    private static function valid(mixed $v): bool
    {
        $version = $v->version ?? null;
        $fields = ['version', 'generation', 'sequence', 'observed_at', 'steady_s', 'valid_for_s', 'owner',
            'listeners', 'presence', ...array_keys(self::GROUPS)];
        if ($version === 2) {
            $fields[] = 'sends';
        }
        if (!in_array($version, [1, 2], true) || !self::fields($v, $fields)
            || !is_string($v->generation) || !preg_match('/\A[a-f0-9]{16}\z/', $v->generation)
            || $v->valid_for_s !== self::VALID_FOR || !in_array($v->owner, ['running', 'stopped'], true)
            || !self::fields($v->listeners, ['board', 'lan'])
            || !in_array($v->listeners->board, ['off', 'listening', 'retrying'], true)
            || !in_array($v->listeners->lan, ['off', 'requested'], true)
            || !in_array($v->presence, ['off', 'published', 'failed', 'unknown'], true)) {
            return false;
        }
        foreach ([$v->sequence, $v->observed_at, $v->steady_s] as $number) {
            if (!is_int($number) || $number < 0 || $number > self::MAX_EXACT) {
                return false;
            }
        }
        foreach (self::GROUPS as $name => $names) {
            $group = $v->{$name};
            if ($group !== null && $group !== 'error' && !self::counters($group, $names, self::MAX_EXACT)) {
                return false;
            }
        }
        if ($version === 2) {
            if (!$v->sends instanceof \stdClass || !(array) $v->sends) {
                return false;
            }
            foreach ($v->sends as $via => $row) {
                if (!in_array($via, self::MEDIA, true)
                    || !self::counters($row, [...self::OUTCOMES, 'bytes', 'confirmed_ms'], PHP_INT_MAX)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A validated snapshot has only objects and scalar leaves. JSON decoding collapses duplicate names, including
     * escaped equivalents, and reads -0 as the integer 0. So the text outside its strings is looked at once more.
     * A minus sign there begins a number, and no count is written with one: -0 is as unreadable as -1 (a review
     * of 14 December 2026). And the key separators are counted before and after decoding.
     */
    private static function unique(string $raw, \stdClass $value): bool
    {
        $plain = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/', '""', $raw);
        // No allowed decoded key or string value contains a colon.
        return $plain !== null && !str_contains($plain, '-')
            && substr_count($plain, ':') === substr_count(json_encode($value, JSON_THROW_ON_ERROR), ':');
    }

    /**
     * No runtime, lock, add-on discovery, home creation, or reads of private owner state.
     *
     * no_snapshot when nothing is at the name, or no directory on the way to it: a home that is not there, and a
     * home that is itself a file. unreadable when something is at the name that is no regular file (a directory, a
     * link, a device, a pipe), and when it cannot be opened or read. A link at the name is never followed, a pipe
     * is never waited on, and a home that can be told to be on the network is never asked for (a review of 14
     * December 2026). $wall and $steady stand in for the clocks, in seconds, and are floored as the clocks are.
     */
    public static function read(string $home, int|float|null $wall = null, int|float|null $steady = null): array
    {
        $path = $home . DIRECTORY_SEPARATOR . self::FILE;
        try {
            // A URL wrapper could make a supposedly local read initiate a request. So could a network path: on
            // Windows a home that starts with two separators of either kind, and /\host\share is one as much as
            // \\host\share. Elsewhere two slashes are the root, and nothing but a local path.
            if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*://~', $home) || (PHP_OS_FAMILY === 'Windows' && preg_match('~^[\\\\/]{2}~', $home))) {
                return self::UNREADABLE;
            }
            clearstatcache(true, $path);
            if (is_link($path)) {
                return self::UNREADABLE;
            }
            if (!file_exists($path)) {
                // Only a home that is there and cannot be looked into says nothing of the name in it.
                clearstatcache(true, $home);
                if (is_dir($home) && !(PHP_OS_FAMILY === 'Windows' ? is_readable($home) : is_executable($home))) {
                    return self::UNREADABLE;
                }

                return ['state' => 'unknown', 'reason' => 'no_snapshot'];
            }
            if (!is_file($path)) {
                return self::UNREADABLE;
            }
            for ($attempt = 0; ; ++$attempt) {
                // n: opened without waiting, should a pipe have taken the name since it was looked at.
                $stream = @fopen($path, 'rbn');
                if ($stream !== false) {
                    break;
                }
                if (PHP_OS_FAMILY !== 'Windows' || $attempt >= 3) {
                    return self::UNREADABLE;
                }
                usleep(10000);
            }
            try {
                // What was opened is asked what it is: only a regular file is read.
                $kind = @fstat($stream);
                $raw = is_array($kind) && ($kind['mode'] & 0170000) === 0100000 ? @stream_get_contents($stream, self::LIMIT + 1) : false;
            } finally {
                fclose($stream);
            }
            if ($raw === false || strlen($raw) > self::LIMIT) {
                return self::UNREADABLE;
            }
            // On 64-bit PHP json_decode preserves integer tokens exactly. Larger numbers and decimal
            // or exponent tokens decode as floats and cannot pass any is_int check.
            $value = json_decode($raw, false, 12, JSON_THROW_ON_ERROR);
            if (!self::valid($value) || !self::unique($raw, $value)) {
                return self::UNREADABLE;
            }
            $header = ['observed_at' => $value->observed_at, 'generation' => $value->generation, 'sequence' => $value->sequence];
            if ($value->owner === 'stopped') {
                return $header + ['state' => 'stopped'];
            }
            // Whole seconds, floored: a clock given as a number that is none says nothing of a running owner.
            $whole = static fn (int|float $seconds): ?int => is_int($seconds) ? $seconds
                : (is_finite($seconds) && abs($seconds) < 9.0e15 ? (int) floor($seconds) : null);
            $wallNow = $whole($wall ?? time());
            $steadyNow = $whole($steady ?? hrtime()[0]);
            if ($wallNow === null || $steadyNow === null) {
                return $header + ['state' => 'unknown', 'reason' => 'clock_changed'];
            }
            $wallAge = $wallNow - $value->observed_at;
            $steadyAge = $steadyNow - $value->steady_s;
            if ($wallAge < 0 || $steadyAge < 0 || abs($wallAge - $steadyAge) > 2) {
                return $header + ['state' => 'unknown', 'reason' => 'clock_changed'];
            }
            if (max($wallAge, $steadyAge) >= self::VALID_FOR) {
                return $header + ['state' => 'unknown', 'reason' => 'stale'];
            }

            return (array) $value + ['state' => 'current'];
        } catch (\Throwable) {
            return self::UNREADABLE;
        }
    }

    /** @var array<int, self> the monitors running in this process: an owner's wait loops give them their turn with beat() */
    private static array $running = [];

    public static function attach(self $monitor): void
    {
        self::$running[spl_object_id($monitor)] = $monitor;
    }

    /** From any loop the owner waits in. Costs a clock read when nothing is due, and nothing at all without --monitor. */
    public static function beat(): void
    {
        foreach (self::$running as $monitor) {
            $monitor->tick();
        }
    }

    public static function beating(): bool
    {
        return self::$running !== [];
    }

    private readonly string $generation;
    private int $sequence = 0;
    private ?array $last = null;
    private int $written = 0;
    private float $next = 0.0;
    private array $sends = [];
    private bool $closed = false;

    public function __construct(private readonly Runtime $runtime, private readonly bool $lan = false, ?string $generation = null)
    {
        $this->generation = $generation ?? bin2hex(random_bytes(8));
    }

    public function sent(string $via, string $outcome, int $bytes, float $elapsedMs): void
    {
        if ($this->closed || $bytes < 0 || !in_array($outcome, self::OUTCOMES, true)) {
            return;
        }
        $via = in_array($via, self::MEDIA, true) ? $via : 'other';
        $row = $this->sends[$via] ?? array_fill_keys([...self::OUTCOMES, 'bytes', 'confirmed_ms'], 0);
        // A count stays at the top of its range: one past PHP_INT_MAX is a float, and a float in the row made every
        // later write invalid, so the owner wrote nothing more and said nothing of it. And a time that is no number,
        // or past any real one, adds nothing or its cap: cast as it was, it warned on PHP 8.5 and left a number
        // nobody measured (a review of 14 December 2026).
        $add = static fn (int $a, int $b): int => $a > PHP_INT_MAX - $b ? PHP_INT_MAX : $a + $b;
        $row[$outcome] = $add($row[$outcome], 1);
        $row['bytes'] = $add($row['bytes'], $bytes);
        if ($outcome === 'confirmed' && is_finite($elapsedMs) && $elapsedMs > 0) {
            $row['confirmed_ms'] = $add($row['confirmed_ms'], (int) round(min($elapsedMs, 9.0e15), 0, PHP_ROUND_HALF_EVEN));
        }
        $this->sends[$via] = $row;
    }

    /** Cooperative sampling. Called from the owner's own wait loops. */
    public function tick(): void
    {
        $now = hrtime(true) / 1e9;
        if ($now >= $this->next) {
            $this->next = $now + 2;
            $this->sample();
        }
    }

    public function sample(?array $values = null, ?int $wall = null, ?int $steady = null): void
    {
        if ($this->closed || $this->runtime->homeReleased) {
            return;
        }
        try {
            $values ??= $this->runtime->localObservations($this->lan);
            if ($this->sends) {
                $values['sends'] = $this->sends;
            }
            $now = $steady ?? hrtime()[0];
            if ($values !== $this->last || $now - $this->written >= 10) {
                $this->write($values, 'running', $wall ?? time(), $now);
            }
        } catch (\Throwable) {
            // No exceptions or private diagnostics can escape into a transfer or protocol response.
        }
    }

    public function close(?int $wall = null, ?int $steady = null): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        unset(self::$running[spl_object_id($this)]);
        if ($this->last !== null && !$this->runtime->homeReleased) {
            try {
                // The goodbye may wait a little longer for a reader to let go: a quarter of a second at most.
                $this->write($this->last, 'stopped', $wall ?? time(), $steady ?? hrtime()[0], 6);
            } catch (\Throwable) {
                // An old running observation expires on its own clocks.
            }
        }
    }

    private function write(array $values, string $owner, int $wall, int $steady, int $tries = 2): void
    {
        $row = ['version' => isset($values['sends']) ? 2 : 1, 'generation' => $this->generation,
            'sequence' => ++$this->sequence, 'owner' => $owner, 'observed_at' => $wall, 'steady_s' => $steady,
            'valid_for_s' => self::VALID_FOR] + $values;
        $raw = json_encode($row, JSON_THROW_ON_ERROR) . "\n";
        if (strlen($raw) > self::LIMIT || !self::valid(json_decode($raw, false, 12, JSON_THROW_ON_ERROR))) {
            return;
        }
        $path = $this->runtime->home . DIRECTORY_SEPARATOR . self::FILE;
        $tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $mask = umask(0077);
        try {
            $stream = @fopen($tmp, 'xb');
        } finally {
            umask($mask);
        }
        if ($stream === false) {
            return;
        }
        $replaced = false;
        try {
            try {
                if ((PHP_OS_FAMILY !== 'Windows' && !@chmod($tmp, 0600))
                    || @fwrite($stream, $raw) !== strlen($raw) || !@fflush($stream) || !@fsync($stream)) {
                    return;
                }
            } finally {
                fclose($stream);
            }
            if ($this->runtime->homeReleased || is_link($path) || !Storage::replace($tmp, $path, $tries)) {
                return;
            }
            $replaced = true;
            $this->last = $values;
            $this->written = $steady;
            if (PHP_OS_FAMILY !== 'Windows' && ($dir = @fopen($this->runtime->home, 'rb')) !== false) {
                try {
                    @fsync($dir);
                } finally {
                    fclose($dir);
                }
            }
        } finally {
            if (!$replaced) {
                @unlink($tmp);
            }
        }
    }
}
