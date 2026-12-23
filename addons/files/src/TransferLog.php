<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * A log of file transfers, one JSON line per event, written only to the file --log names.
 *
 * A line says what happened and to which transfer: the time, the event, the partner's local name and the first eight
 * characters of its key, the transfer's id, name, size and SHA-256, and where a received file was stored. Never a key, a
 * token or what a file holds. Every line is flushed to disk before the transfer goes on, and on Linux and macOS a new log
 * is readable by its owner only.
 *
 * The first line has to be written: it shows the log can be kept at all, and a transfer whose owner asked for a log does
 * not begin without one. A later line that cannot be written is said on stderr and the transfer goes on, since by then a
 * file may be stored or delivered, and the partner and the terminal are told of that whatever the log can take. The
 * same as aamio-python's aamio_files.translog.
 */
final class TransferLog
{
    private const FIELDS = ['id', 'name', 'size', 'sha256'];

    private array $base;
    private array $known = [];
    /** Lines that reached the file. */
    public int $written = 0;

    public function __construct(public readonly ?string $path = null, ?string $mode = null, ?string $partner = null, ?string $key = null)
    {
        $key8 = substr((string) $key, 0, 8);
        $this->base = ['mode' => $mode, 'partner' => $partner, 'key8' => $key8 === '' ? null : $key8];
    }

    /**
     * One line for the event, or null without a log. A frame's id, name, size and SHA-256 are kept, so a later line of
     * the same transfer, an error too, says which transfer it was.
     */
    public function event(string $event, ?array $frame = null, array $extra = []): ?array
    {
        if ($frame !== null && Files::isObject($frame)) {
            foreach (self::FIELDS as $key) {
                if (array_key_exists($key, $frame)) {
                    $this->known[$key] = $frame[$key];
                }
            }
        }
        if ($this->path === null) {
            return null;
        }
        $row = ['ts' => gmdate('Y-m-d\TH:i:s\Z'), 'event' => $event] + $this->base;
        $row = array_merge($row, $this->known);
        foreach ($extra as $key => $value) {
            if ($value !== null) {
                $row[$key] = $value;
            }
        }
        $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        try {
            $new = !file_exists($this->path);
            $handle = @fopen($this->path, 'ab');
            if ($handle === false) {
                throw FileIo::said('could not open the log', $this->path);
            }
            try {
                if ($new && PHP_OS_FAMILY !== 'Windows') {
                    @chmod($this->path, 0600);
                }
                $done = 0;
                while ($done < strlen($line)) {
                    $wrote = fwrite($handle, substr($line, $done));
                    if ($wrote === false || $wrote === 0) {
                        throw FileIo::said('could not write the log', $this->path);
                    }
                    $done += $wrote;
                }
                fflush($handle);
                if (function_exists('fsync')) {
                    fsync($handle);
                }
            } finally {
                fclose($handle);
            }
        } catch (FileIo $error) {
            if ($this->written === 0) {
                throw $error;
            }
            fwrite(STDERR, 'The line ' . $event . ' did not reach the log ' . $this->path . ' (' . $error->getMessage() . "). The transfer continues.\n");

            return null;
        }
        $this->written++;

        return $row;
    }
}
