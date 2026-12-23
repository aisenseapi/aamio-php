<?php

declare(strict_types=1);

// Included by format.inc.php. No provider calls leave the machine.
use Aamio\Files\Addon;
use Aamio\Files\BigFile;
use Aamio\Files\Files;
use Aamio\Files\Link;
use Aamio\Files\Refused;
use Aamio\Files\SharedFolder;
use Aamio\Files\Storage;
use Aamio\Files\Transfer;
use Aamio\Files\TransferError;
use Aamio\Files\Usage;

echo "files: external storage\n";

(static function () use ($check): void {
    $throws = static function (callable $test): bool {
        try {
            $test();
        } catch (\RuntimeException|Usage $error) {
            return true;
        }

        return false;
    };
    $env = [];
    foreach (['AAMIO_STORAGE_URL', 'AAMIO_STORAGE_AUTHORIZATION', 'AAMIO_BIG_FILES_STORAGE', 'AAMIO_STORAGE_PARTNER_KEY', 'AAMIO_STORAGE_DIR'] as $key) {
        $env[$key] = getenv($key);
        putenv($key);
    }
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-storage-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $src = $dir . DIRECTORY_SEPARATOR . 'example.bin';
    try {
        $key = str_repeat('A', 43);
        $check(Storage::selected(null) === 'aisense' && str_contains((new Storage('aisense'))->notice(), 'aisenseapi.com')
            && !Storage::allowed('aisense', $key, false) && Storage::allowed('aisense', $key, true)
            && $throws(fn () => Storage::selected('unknown')) && $throws(fn () => new Storage('off'))
            && !Storage::allowed('off', $key, true), 'AiSense is preselected, never pre-approved, and off wins over an explicit grant');
        putenv('AAMIO_BIG_FILES_STORAGE=folder');
        putenv('AAMIO_STORAGE_PARTNER_KEY=' . $key);
        $check(Storage::selected(null) === 'folder' && Storage::selected('off') === 'off'
            && Storage::allowed('folder', $key, false) && !Storage::allowed('folder', str_repeat('B', 43), false)
            && !Storage::allowed('aisense', $key, false), 'an approval is for one partner and configured provider');
        putenv('AAMIO_STORAGE_PARTNER_KEY');
        $check(!Storage::allowed('folder', $key, false), 'clearing the approval removes access');
        $args = Transfer::parse(['receive', 'Ola', '.', '--big-files-storage', 'folder', '--allow-storage',
            '--accept-if', 'name=example.bin,max-bytes=16777216']);
        $check($args['bigFilesStorage'] === 'folder' && $args['allowStorage']
            && Transfer::check($args)[0]['max-bytes'] === BigFile::LIMIT
            && $throws(fn () => Transfer::check(['allowStorage' => false] + $args))
            && $throws(fn () => Transfer::check(['bigFilesStorage' => 'off'] + $args)), 'a larger rule needs explicit storage approval, and storage');
        $check(array_map(Storage::secondsFor(...), [1, 6, 60, 180, 3600]) === [1, 5, 50, 150, 150], 'one upload or download has five sixths of the timeout, and 150 seconds at most');
        // Refused before anything of the partner is looked at, so neither the link nor the add-on is asked.
        $link = (new \ReflectionClass(Link::class))->newInstanceWithoutConstructor();
        $addon = (new \ReflectionClass(Addon::class))->newInstanceWithoutConstructor();
        $stops = static function (string $name, int $size) use ($dir, $link, $addon): string {
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            $file = fopen($path, 'wb');
            ftruncate($file, $size);
            fclose($file);
            try {
                Transfer::sendFile($link, $addon, $path, 5, null, 'aisense', true);
            } catch (Refused $error) {
                return $error->getMessage();
            } finally {
                unlink($path);
            }

            return '';
        };
        $check($stops('a (1).bin', Files::LIMIT + 1) === 'Use a short filename with letters, digits, spaces, dots, dashes or underscores.'
            && $stops('a.bin', BigFile::LIMIT + 1) === 'Select a regular file of at most 16777216 bytes.',
            'a large file the add-on does not take stops the send, in the words an agent gets for a small one');

        $bad = ['http://example.org', 'https://user:password@example.org', 'https://example.org/dav?x', 'https://example.org/a/../b',
            'https://example.org/dav#fragment', 'https://example.org:70000/', 'file:///tmp', 'https://example.org/%2F'];
        foreach ($bad as $url) {
            putenv('AAMIO_STORAGE_URL=' . $url);
            $check($throws(fn () => new Storage('webdav')), 'unsafe storage base refused');
        }
        putenv('AAMIO_STORAGE_URL=https://example.org/bucket/');
        putenv("AAMIO_STORAGE_AUTHORIZATION=Bearer test\r\nX-Header: extra");
        $check($throws(fn () => new Storage('custom')) && str_contains((new Storage('aisense'))->notice(), 'aisenseapi.com'),
            'unsafe headers refused and AiSense ignores alternate endpoints and credentials');
        putenv('AAMIO_STORAGE_DIR=relative');
        $check($throws(fn () => new Storage('folder')), 'shared storage requires an absolute path');
        putenv('AAMIO_STORAGE_DIR=' . $dir);
        $check($throws(fn () => new Storage('folder', $dir)) && $throws(fn () => new Storage('folder', $dir . DIRECTORY_SEPARATOR . 'out')),
            'the receiver refuses a destination in the shared folder');
        $storage = new Storage('folder', null, 1);
        $bytes = random_bytes(16385);
        file_put_contents($src, $bytes);
        $offer = BigFile::offer($src, $storage);
        $check($offer['v'] === 3 && $offer['provider'] === 'folder' && $offer['size'] === 16385
            && $throws(fn () => BigFile::inspect(['url' => 'https://example.org'] + $offer))
            && $throws(fn () => BigFile::inspect(['name' => '../file'] + $offer))
            && $throws(fn () => BigFile::inspect(['size' => 16384] + $offer))
            && $throws(fn () => BigFile::inspect(['size' => BigFile::LIMIT + 1] + $offer))
            && BigFile::inspect(['size' => BigFile::LIMIT] + $offer)['size'] === BigFile::LIMIT,
            'format 3 checks exact fields, name and size before a transfer');
        $entry = ['signed' => true, 'verified' => true, 'encrypted' => true, 'from_key' => $key, 'body' => ['data' => ['files' => Files::control('saved', $offer)]]];
        $check(Transfer::frameOf($entry, $key, ['saved'], $offer) !== null
            && Transfer::frameOf(['encrypted' => false] + $entry, $key, ['saved'], $offer) === null
            && Transfer::frameOf($entry, $key, ['saved'], ['v' => 1] + $offer) === null,
            'a receipt must be sealed and from the agreed version');
        file_put_contents($src, 'changed');
        $check($throws(fn () => BigFile::pack($src, $offer, $storage)) && count(scandir($dir)) === 3, 'a changed source is never uploaded');
        file_put_contents($src, $bytes);
        $packet = BigFile::pack($src, $offer, $storage);
        $path = $dir . DIRECTORY_SEPARATOR . $packet['object'];
        $blob = file_get_contents($path);
        $check(strlen($blob) === strlen($bytes) + 40 && !str_contains($blob, $bytes)
            && $packet['blob_sha256'] === hash('sha256', $blob)
            && sodium_crypto_secretbox_open(substr($blob, 24), substr($blob, 0, 24), hex2bin($packet['key'])) === $bytes,
            'a shared object is exactly nonce, authenticator and encrypted bytes');
        $check($throws(fn () => SharedFolder::write($dir, $packet['object'], 'other')) && file_get_contents($path) === $blob,
            'a shared object cannot be overwritten');
        file_put_contents($src, 'keep');
        $save = static fn (array $changes) => BigFile::store($offer, $changes + $packet, $dir, $storage);
        $check($throws(fn () => $save([])) && file_get_contents($src) === 'keep', 'storage never overwrites a different destination');
        unlink($src);
        $check($throws(fn () => $save(['url' => 'https://example.org'])) && $throws(fn () => $save(['object' => '../example.bin']))
            && $throws(fn () => $save(['key' => str_repeat('a', 64)])) && $throws(fn () => $save(['blob_sha256' => str_repeat('0', 64)]))
            && !file_exists($src), 'reject unexpected fields, paths, bad keys and bad digests before a write');
        $changed = $blob;
        $changed[50] = chr(ord($changed[50]) ^ 1);
        file_put_contents($path, $changed);
        $check($throws(fn () => $save(['blob_sha256' => Files::digest($changed)])) && !file_exists($src),
            'authenticated decryption refuses modified bytes even with their matching digest');
        file_put_contents($path, $blob);
        $saved = $save([]);
        $check(file_get_contents($src) === $bytes && $saved['receipt'] === Files::control('saved', $offer),
            'storage saves, reads back, then acknowledges the original content');
        $here = BigFile::already($offer, realpath($dir));
        $taken = [Files::occupied($offer, realpath($dir))];
        $others = [];
        foreach (['x' . substr($bytes, 1), $bytes . 'x', substr($bytes, 1), ''] as $content) {
            file_put_contents($src, $content);
            $others[] = BigFile::already($offer, realpath($dir));
            $taken[] = Files::occupied($offer, realpath($dir));
        }
        unlink($src);
        $others[] = BigFile::already($offer, realpath($dir));
        $taken[] = Files::occupied($offer, realpath($dir));
        mkdir($src);
        $others[] = BigFile::already($offer, realpath($dir));
        $taken[] = Files::occupied($offer, realpath($dir));
        rmdir($src);
        $check($taken === [false, true, true, true, true, false, true],
            'a name is in use when another file or a folder has it, and not when the file itself has it or nothing does');
        $check(is_array($here) && $here['receipt'] === Files::control('saved', $offer) && $here['path'] === realpath($dir) . DIRECTORY_SEPARATOR . 'example.bin'
            && $others === array_fill(0, 6, null), 'a file that is there from before is confirmed as it is, and another of that name, or none, is not');

        // Another process plays the sync program, since this one stands in the wait.
        $later = static fn (string $code, string ...$words) => proc_open([PHP_BINARY, '-n', '-r', 'usleep(300000);' . $code, '--', ...$words], [], $pipes);
        $copy = $dir . DIRECTORY_SEPARATOR . 'copy';
        file_put_contents($copy, $blob);
        $read = static fn () => SharedFolder::read(realpath($dir), $packet['object'], strlen($blob), $packet['blob_sha256'], 2);
        $arrived = [];
        foreach ([null, substr($blob, 0, 10), str_repeat("\0", strlen($blob))] as $first) {
            unlink($path);
            if ($first !== null) {
                file_put_contents($path, $first);
            }
            $process = $later('copy($argv[1], $argv[2]);', $copy, $path);
            $arrived[] = $read() === $blob;
            proc_close($process);
        }
        $check($arrived === [true, true, true], 'a synced object may come late, in parts, or with its size before its bytes');
        $why = static function (callable $test): string {
            try {
                $test();
            } catch (TransferError $error) {
                return $error->getMessage();
            }

            return '';
        };
        file_put_contents($path, $changed);
        $wrong = $why($read);
        unlink($path);
        $check(str_contains($wrong, 'has the wrong checksum') && str_contains($why($read), 'was not fully synced after 2 s'),
            'and one that never gets right is refused when the time is out, with the reason');

        $server = proc_open([PHP_BINARY, '-n', __DIR__ . DIRECTORY_SEPARATOR . 'store-server.php', $dir], [], $pipes);
        for ($i = 0; $i < 100 && !is_file($dir . '/port'); $i++) {
            usleep(50000);
        }
        $port = (string) @file_get_contents($dir . '/port');
        $at = static function (string $how, int $seconds) use ($port): Storage {
            putenv('AAMIO_STORAGE_AUTHORIZATION');
            putenv('AAMIO_STORAGE_URL=http://127.0.0.1:' . $port . '/' . $how);

            return new Storage('webdav', null, $seconds);
        };
        $check(preg_match('/\A[0-9a-f]{32}\z/', $at('late', 5)->upload($blob, '')) === 1, 'a store may answer an upload late');
        $check(str_contains($why(fn () => $at('never', 1)->upload($blob, '')), 'did not finish in 1 s. Raise --timeout at both ends.')
            && str_contains($why(fn () => $at('drips', 1)->download(str_repeat('0', 32), str_repeat('0', 64), 4096)), 'did not finish in 1 s.'),
            'and one that never ends is given up when the time is out');
        $check($why(fn () => $at('full', 5)->upload($blob, '')) === 'The storage service answered with HTTP 429.', 'one that refuses is quoted');
        file_put_contents($dir . '/stop', '');
        proc_close($server);
    } finally {
        foreach ($env as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
            unlink($dir . DIRECTORY_SEPARATOR . $name);
        }
        rmdir($dir);
    }
})();
