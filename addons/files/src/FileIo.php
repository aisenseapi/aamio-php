<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * A path the system would not open, read or write as asked: OSError in the Python edition, answered file_io with the
 * system's words. The words are said the way Python says them, with the error number and the path.
 */
final class FileIo extends \RuntimeException
{
    public static function missing(string $path): self
    {
        return new self(sprintf("[Errno 2] No such file or directory: '%s'", $path));
    }

    public static function denied(string $path): self
    {
        return new self(sprintf("[Errno 13] Permission denied: '%s'", $path));
    }

    public static function notADirectory(string $path): self
    {
        return new self(sprintf("[Errno 20] Not a directory: '%s'", $path));
    }

    /** What the system said last, for a call that failed with nothing of its own to say. */
    public static function said(string $what, string $path): self
    {
        $last = error_get_last();
        $why = is_array($last) ? preg_replace('/^[a-z_]+\([^)]*\): /i', '', (string) $last['message']) : 'failed';

        return new self(sprintf("%s: '%s' (%s)", $what, $path, $why));
    }
}
