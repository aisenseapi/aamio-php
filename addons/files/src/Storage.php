<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * Local policy and HTTP operations for one external transfer. The peer can name a provider
 * and an opaque object, never a URL, a path, request headers or credentials.
 */
final class Storage
{
    public const PROVIDERS = ['aisense', 'custom', 'webdav', 'folder'];
    private const AISENSE = 'https://aisenseapi.com/services/v1/storage';
    /**
     * One upload, one download or one wait for a synced file takes at most SECONDS, and ends when nothing has moved for
     * IDLE. The inboxes set the first: the core renews one with 180 seconds left, so the partner's answer still finds it.
     */
    public const SECONDS = 150;
    private const IDLE = 30;
    /** Deleting is the last a transfer does, after the outcome is told, so a slow store is not waited for longer than this. */
    private const DELETING = 15;

    private readonly string $base;
    private readonly string $authorization;
    /** By object, the token that deletes it. For this process alone: never sent to the partner, shown or logged. */
    private array $tokens = [];

    /** The time one of them has with --timeout: five sixths, so the partner, who waits all of it, hears how it went. */
    public static function secondsFor(int $timeout): int
    {
        return max(1, min(self::SECONDS, intdiv($timeout * 5, 6)));
    }

    public static function selected(?string $option): string
    {
        $env = getenv('AAMIO_BIG_FILES_STORAGE');
        $provider = $option ?? ($env === false ? 'aisense' : $env);
        if ($provider !== 'off' && !in_array($provider, self::PROVIDERS, true)) {
            throw new Usage('Choose aisense, custom, webdav, folder or off with --big-files-storage.');
        }

        return $provider;
    }

    /** A one-time grant is for the selected partner. A persistent one must also match the configured provider. */
    public static function allowed(string $provider, string $partnerKey, bool $once): bool
    {
        $configured = getenv('AAMIO_BIG_FILES_STORAGE');

        return in_array($provider, self::PROVIDERS, true) && ($once || ($partnerKey !== '' && getenv('AAMIO_STORAGE_PARTNER_KEY') === $partnerKey
            && ($configured === false ? 'aisense' : $configured) === $provider));
    }

    public function __construct(public readonly string $provider, ?string $destination = null, private readonly int $seconds = self::SECONDS)
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new Refused('External storage is off.');
        }
        if ($provider === 'folder') {
            $this->base = SharedFolder::resolve((string) getenv('AAMIO_STORAGE_DIR'));
            if ($destination !== null) {
                $base = rtrim($this->base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                $prefix = substr($destination . DIRECTORY_SEPARATOR, 0, strlen($base));
                if ($prefix === $base || (PHP_OS_FAMILY === 'Windows' && strcasecmp($prefix, $base) === 0)) {
                    throw new Refused('Choose a private receiving folder outside the shared folder.');
                }
            }
            $this->authorization = '';

            return;
        }
        $base = $provider === 'aisense' ? self::AISENSE : (string) getenv('AAMIO_STORAGE_URL');
        // No userinfo, escaped characters, path traversal, query, fragment or redirect target.
        if (!preg_match('!\A(https?)://([a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?((?:/[a-zA-Z0-9._~-]+)*)/?\z!', $base, $parts)
            || !filter_var($parts[2], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ($parts[1] === 'http' && $parts[2] !== '127.0.0.1')
            || ($parts[3] !== '' && ((int) $parts[3] < 1 || (int) $parts[3] > 65535))
            || array_intersect(['.', '..'], explode('/', $parts[4])) !== []) {
            throw new Refused('Set AAMIO_STORAGE_URL to an HTTPS address without credentials, a query or a fragment.');
        }
        $this->base = rtrim($base, '/');
        $this->authorization = in_array($provider, ['custom', 'webdav'], true) ? (string) getenv('AAMIO_STORAGE_AUTHORIZATION') : '';
        if (preg_match('/[^\x20-\x7e]/', $this->authorization)) {
            throw new Refused('AAMIO_STORAGE_AUTHORIZATION is not valid.');
        }
    }

    public function notice(): string
    {
        if ($this->provider === 'folder') {
            return 'Shared folder: ' . $this->base . '. The sync service can see your IP address, the time and the size of the encrypted file.';
        }

        $port = parse_url($this->base, PHP_URL_PORT);
        return 'External storage: ' . $this->provider . ' (' . parse_url($this->base, PHP_URL_HOST) . ($port ? ':' . $port : '')
            . '). The service can see your IP address, the time and the size of the encrypted file.';
    }

    private function usesUuid(): bool
    {
        return $this->provider === 'aisense' || $this->provider === 'custom';
    }

    private function validObject(mixed $id): bool
    {
        $pattern = $this->usesUuid() ? '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/' : '/\A[0-9a-f]{32}\z/';

        return is_string($id) && preg_match($pattern, $id) === 1;
    }

    /** Only a ciphertext and its digest leave the local Files implementation. */
    public function upload(string $blob, string $digest): string
    {
        if (!$this->usesUuid()) {
            $id = bin2hex(random_bytes(16));
            if ($this->provider === 'folder') {
                SharedFolder::write($this->base, $id, $blob);
            } else {
                $this->request('PUT', '/' . $id, $blob, 65536);
            }

            return $id;
        }
        $answer = $this->request('POST', '/max_downloads/3', $blob, 65536);
        $metadata = json_decode($answer, true, 12);
        if (!$this->validObject($metadata['storage_id'] ?? null) || ($metadata['sha256_hash'] ?? null) !== $digest
            || ($metadata['bytes'] ?? null) !== strlen($blob)) {
            throw new TransferError('The storage service did not confirm the upload.');
        }
        $token = $metadata['delete_token'] ?? null;
        if (is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1) {
            $this->tokens[$metadata['storage_id']] = $token;
        }

        return $metadata['storage_id'];
    }

    /** Deletes what this object uploaded, before it expires. False for webdav and folder, where the owner cleans up. */
    public function delete(string $id): bool
    {
        if (!$this->usesUuid()) {
            return false;
        }
        $token = $this->tokens[$id] ?? null;
        unset($this->tokens[$id]);
        if ($token === null) {
            throw new TransferError('The storage service gave no token to delete it with.');
        }
        $answer = json_decode($this->request('POST', '/' . $id . '/delete', '', 65536, $token), true, 12);
        // ok is not asked for, but one that is there must not say the opposite.
        if (!is_array($answer) || ($answer['id'] ?? null) !== $id || ($answer['deleted'] ?? null) !== true || ($answer + ['ok' => true])['ok'] !== true) {
            throw new TransferError('The storage service did not confirm the deletion.');
        }

        return true;
    }

    public function download(mixed $id, string $digest, int $length): string
    {
        if (!$this->validObject($id) || !preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
            throw new TransferError('The file reference is not valid.');
        }
        $path = '/' . $id . ($this->usesUuid() ? '/sha256/' . $digest : '');
        $blob = $this->provider === 'folder' ? SharedFolder::read($this->base, $id, $length, $digest, $this->seconds) : $this->request('GET', $path, null, $length);
        if (strlen($blob) !== $length || Files::digest($blob) !== $digest) {
            throw new TransferError('The encrypted file is incomplete or changed.');
        }

        return $blob;
    }

    /** No redirects or proxies. Never echo a storage URL, credentials, curl errors or a response body. */
    private function request(string $method, string $path, ?string $body, int $limit, ?string $token = null): string
    {
        $seconds = $token === null ? $this->seconds : min($this->seconds, self::DELETING);
        $curl = curl_init($this->base . $path);
        $response = '';
        $headers = ['Accept-Encoding: identity', 'Expect:'];
        if ($method === 'PUT') {
            $headers[] = 'Content-Type: application/octet-stream';
            $headers[] = 'If-None-Match: *';
        }
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
            // Nothing is sent but the headers, and curl would call that a form.
            $headers[] = 'Content-Type:';
        } elseif ($this->authorization !== '') {
            $headers[] = 'Authorization: ' . $this->authorization;
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $seconds,
            // Not for an upload: curl counts what the system has taken, and on a slow line much of that is still on its way.
            CURLOPT_LOW_SPEED_LIMIT => $body === null ? 1 : 0,
            CURLOPT_LOW_SPEED_TIME => $body === null ? self::IDLE : 0,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response, $limit): int {
                if (strlen($chunk) > $limit - strlen($response)) {
                    return 0;
                }
                $response .= $chunk;

                return strlen($chunk);
            },
        ];
        if (ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        if ($body !== null) {
            // AiSense accepts binary data as a multipart file. Never expose the original name.
            $options[CURLOPT_POSTFIELDS] = $method === 'POST' && $body !== ''
                ? ['file' => new \CURLStringFile($body, 'blob.bin', 'application/octet-stream')]
                : $body;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        $done = $curl && curl_setopt_array($curl, $options) && curl_exec($curl) === true;
        $status = $curl ? (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;
        // A store that refuses may answer and hang up before it has taken it all. Its answer says why.
        if ($status !== 0 && !in_array($status, $method === 'GET' ? [200] : [200, 201, 204], true)) {
            throw new TransferError('The storage service answered with HTTP ' . $status . '.');
        }
        if (!$done) {
            if (!$curl || curl_errno($curl) !== CURLE_OPERATION_TIMEDOUT) {
                throw new TransferError('Could not complete the request to the storage service.');
            }
            if ($token !== null) {
                throw new TransferError('The storage service did not answer in ' . $seconds . ' s.');
            }
            if (curl_getinfo($curl, CURLINFO_CONNECT_TIME) == 0) {
                throw new TransferError('Could not reach the storage service.');
            }
            if (curl_getinfo($curl, CURLINFO_TOTAL_TIME) < $this->seconds - 0.5) {
                throw new TransferError('Nothing has come from the storage service for ' . self::IDLE . ' s.');
            }
            throw new TransferError('The transfer to or from the storage service did not finish in ' . $this->seconds . ' s.'
                . ($this->seconds < self::SECONDS ? ' Raise --timeout at both ends.' : ''));
        }

        return $response;
    }
}
