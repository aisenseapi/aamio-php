<?php

declare(strict_types=1);

namespace Aamio\Files;

/** Opaque objects in a locally configured folder shared by the two users' sync clients. */
final class SharedFolder
{
    public static function resolve(string $path): string
    {
        $absolute = PHP_OS_FAMILY === 'Windows' ? preg_match('~\A[A-Za-z]:[\\\\/]~', $path) === 1 : str_starts_with($path, '/');
        if (!$absolute || preg_match('/[\x00-\x1f\x7f]/', $path) || is_link(rtrim($path, '/\\'))
            || !is_dir($path) || ($base = realpath($path)) === false) {
            throw new Refused('Set AAMIO_STORAGE_DIR to the absolute path of an existing folder that is not a symbolic link.');
        }

        return $base;
    }

    private static function path(string $base, string $id): string
    {
        clearstatcache();
        if (!preg_match('/\A[0-9a-f]{32}\z/', $id) || is_link($base) || realpath($base) !== $base) {
            throw new TransferError('The shared folder or the file reference is not valid.');
        }

        return $base . DIRECTORY_SEPARATOR . $id;
    }

    public static function write(string $base, string $id, string $blob): void
    {
        $path = self::path($base, $id);
        $handle = @fopen($path, 'xb');
        if (!$handle) {
            throw new TransferError('Could not write the encrypted file to the shared folder.');
        }
        try {
            if (!Files::writeComplete($handle, $blob)) {
                // A disk that filled up: the part that was written is nobody's, and would be synced to everyone.
                fclose($handle);
                $handle = null;
                @unlink($path);
                throw new TransferError('Could not write the encrypted file to the shared folder.');
            }
        } finally {
            if ($handle !== null) {
                fclose($handle);
            }
        }
    }

    /**
     * The object once it is whole. A sync program may bring it late, hold it while it writes, put another file in its
     * place, or give it its full size before its bytes, so until the time is out all of that is not yet. Never follows a
     * link or reads a device.
     */
    public static function read(string $base, string $id, int $length, string $digest, int $seconds): string
    {
        $until = Transfer::now() + $seconds;
        while (true) {
            $why = 'The file in the shared folder was not fully synced after ' . $seconds . ' s.';
            $path = self::path($base, $id);
            $info = @lstat($path);
            if ($info !== false) {
                if (is_link($path) || ($info['mode'] & 0170000) !== 0100000 || $info['size'] > $length) {
                    throw new TransferError('The file in the shared folder is not the one that was uploaded.');
                }
                if ($info['size'] === $length) {
                    $handle = @fopen($path, 'rb');
                    $opened = $handle === false ? false : fstat($handle);
                    $same = $opened && $opened['dev'] === $info['dev'] && $opened['ino'] === $info['ino']
                        && ($opened['mode'] & 0170000) === 0100000 && !is_link($path);
                    $blob = $same ? @stream_get_contents($handle, $length + 1) : false;
                    if ($handle !== false) {
                        fclose($handle);
                    }
                    if (is_string($blob) && Files::digest($blob) === $digest) {
                        return $blob;
                    }
                    $why = is_string($blob) ? 'The encrypted file in the shared folder has the wrong checksum.' : 'Could not read the encrypted file from the shared folder.';
                }
            }
            if (Transfer::now() >= $until) {
                throw new TransferError($why);
            }
            usleep(250000);
        }
    }
}
