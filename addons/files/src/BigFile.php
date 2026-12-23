<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * Format 3. Only the verified, sealed Files channel carries names, keys and object references.
 * The storage service sees 24 random nonce bytes followed by a NaCl secretbox (MAC and ciphertext).
 */
final class BigFile
{
    public const LIMIT = 16777216;
    private const OVERHEAD = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;

    private static function hex64(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    public static function inspect(array $offer): array
    {
        if (!Files::sameKeys($offer, ['v', 'kind', 'id', 'name', 'size', 'sha256', 'provider'])
            || $offer['v'] !== 3 || $offer['kind'] !== 'offer'
            || !is_string($offer['id']) || !preg_match('/\A[0-9a-f]{32}\z/', $offer['id'])
            || !self::hex64($offer['sha256']) || !in_array($offer['provider'], Storage::PROVIDERS, true)
            || !is_int($offer['size']) || $offer['size'] <= Files::LIMIT || $offer['size'] > self::LIMIT) {
            throw new Invalid('invalid_offer', 'Request a new storage offer of 16385 to 16777216 bytes.');
        }
        Files::nameOnDisk($offer['name']);

        return $offer;
    }

    public static function offer(string $path, Storage $storage): array
    {
        $name = Files::nameOnDisk(Files::basename($path));
        $bytes = Files::readBytes($path, self::LIMIT);

        return self::inspect(['v' => 3, 'kind' => 'offer', 'id' => bin2hex(random_bytes(16)), 'name' => $name,
            'size' => strlen($bytes), 'sha256' => Files::digest($bytes), 'provider' => $storage->provider]);
    }

    /**
     * The offered file when the folder has it from before, checked as after a transfer, with its receipt. Null when it
     * has not, or has another file of that name.
     */
    public static function already(array $offer, string $folder): ?array
    {
        $path = $folder . DIRECTORY_SEPARATOR . Files::nameOnDisk($offer['name']);
        try {
            if (is_link($path) || !is_file($path)) {
                return null;
            }
            Files::verify(Files::readBytes($path, $offer['size']), $offer);
        } catch (Invalid|FileIo) {
            return null;
        }

        return ['path' => $path, 'receipt' => Files::control('saved', $offer)];
    }

    /** Called only after the chosen partner has accepted the offer. Re-check before uploading any bytes. */
    public static function pack(string $path, array $offer, Storage $storage): array
    {
        self::inspect($offer);
        if ($offer['provider'] !== $storage->provider) {
            throw new TransferError('The storage is not the one in the accepted offer.');
        }
        $bytes = Files::readBytes($path, self::LIMIT);
        Files::verify($bytes, $offer);
        $key = sodium_crypto_secretbox_keygen();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $blob = $nonce . sodium_crypto_secretbox($bytes, $nonce, $key);
        unset($bytes);
        $digest = Files::digest($blob);
        $id = $storage->upload($blob, $digest);

        return Files::control('data', $offer) + ['object' => $id, 'key' => bin2hex($key), 'blob_sha256' => $digest];
    }

    public static function store(array $offer, array $packet, string $directory, Storage $storage): array
    {
        self::inspect($offer);
        if ($offer['provider'] !== $storage->provider
            || !Files::sameKeys($packet, ['v', 'kind', 'id', 'sha256', 'object', 'key', 'blob_sha256'])
            || $packet['v'] !== 3 || $packet['kind'] !== 'data' || $packet['id'] !== $offer['id']
            || $packet['sha256'] !== $offer['sha256'] || !self::hex64($packet['key']) || !self::hex64($packet['blob_sha256'])) {
            throw new TransferError('Request the matching file reference.');
        }
        $blob = $storage->download($packet['object'], $packet['blob_sha256'], $offer['size'] + self::OVERHEAD);
        $bytes = sodium_crypto_secretbox_open(substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), hex2bin($packet['key']));
        unset($blob);
        if ($bytes === false) {
            throw new TransferError('The encrypted file cannot be authenticated.');
        }

        return Files::saveBytes($offer, $bytes, $directory);
    }
}
