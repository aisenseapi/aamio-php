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

    private readonly string $base;
    private readonly string $authorization;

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
            throw new Usage('Velg aisense, custom, webdav, folder eller off med --big-files-storage.');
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
            throw new Refused('Ekstern fillagring er slått av.');
        }
        if ($provider === 'folder') {
            $this->base = SharedFolder::resolve((string) getenv('AAMIO_STORAGE_DIR'));
            if ($destination !== null) {
                $base = rtrim($this->base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                $prefix = substr($destination . DIRECTORY_SEPARATOR, 0, strlen($base));
                if ($prefix === $base || (PHP_OS_FAMILY === 'Windows' && strcasecmp($prefix, $base) === 0)) {
                    throw new Refused('Velg en privat mottaksmappe utenfor den delte mappen.');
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
            throw new Refused('Velg en gyldig HTTPS-adresse i AAMIO_STORAGE_URL.');
        }
        $this->base = rtrim($base, '/');
        $this->authorization = in_array($provider, ['custom', 'webdav'], true) ? (string) getenv('AAMIO_STORAGE_AUTHORIZATION') : '';
        if (preg_match('/[^\x20-\x7e]/', $this->authorization)) {
            throw new Refused('Ugyldig AAMIO_STORAGE_AUTHORIZATION.');
        }
    }

    public function notice(): string
    {
        if ($this->provider === 'folder') {
            return 'Delt mappe: ' . $this->base . '. Synkroniseringstjenesten kan se IP-adresse, tidspunkt og størrelsen på den krypterte fila.';
        }

        $port = parse_url($this->base, PHP_URL_PORT);
        return 'Ekstern lagring: ' . $this->provider . ' (' . parse_url($this->base, PHP_URL_HOST) . ($port ? ':' . $port : '')
            . '). Tjenesten ser IP-adresse, tidspunkt og størrelsen på den krypterte fila.';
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
            throw new TransferError('Lagringstjenesten bekreftet ikke objektet, størrelsen og SHA-256.');
        }

        return $metadata['storage_id'];
    }

    public function download(mixed $id, string $digest, int $length): string
    {
        if (!$this->validObject($id) || !preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
            throw new TransferError('Ugyldig objektreferanse.');
        }
        $path = '/' . $id . ($this->usesUuid() ? '/sha256/' . $digest : '');
        $blob = $this->provider === 'folder' ? SharedFolder::read($this->base, $id, $length, $digest, $this->seconds) : $this->request('GET', $path, null, $length);
        if (strlen($blob) !== $length || Files::digest($blob) !== $digest) {
            throw new TransferError('Det krypterte objektet har feil størrelse eller SHA-256.');
        }

        return $blob;
    }

    /** No redirects or proxies. Never echo a storage URL, credentials, curl errors or a response body. */
    private function request(string $method, string $path, ?string $body, int $limit): string
    {
        $curl = curl_init($this->base . $path);
        $response = '';
        $headers = ['Accept-Encoding: identity', 'Expect:'];
        if ($method === 'PUT') {
            $headers[] = 'Content-Type: application/octet-stream';
            $headers[] = 'If-None-Match: *';
        }
        if ($this->authorization !== '') {
            $headers[] = 'Authorization: ' . $this->authorization;
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->seconds,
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
            $options[CURLOPT_POSTFIELDS] = $method === 'POST'
                ? ['file' => new \CURLStringFile($body, 'blob.bin', 'application/octet-stream')]
                : $body;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        $done = $curl && curl_setopt_array($curl, $options) && curl_exec($curl) === true;
        $status = $curl ? (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;
        // A store that refuses may answer and hang up before it has taken it all. Its answer says why.
        if ($status !== 0 && !in_array($status, $method === 'GET' ? [200] : [200, 201, 204], true)) {
            throw new TransferError('Lagringstjenesten svarte med HTTP ' . $status . '.');
        }
        if (!$done) {
            if (!$curl || curl_errno($curl) !== CURLE_OPERATION_TIMEDOUT) {
                throw new TransferError('Kunne ikke fullføre forespørselen til lagringstjenesten.');
            }
            if (curl_getinfo($curl, CURLINFO_CONNECT_TIME) == 0) {
                throw new TransferError('Fikk ikke kontakt med lagringstjenesten.');
            }
            if (curl_getinfo($curl, CURLINFO_TOTAL_TIME) < $this->seconds - 0.5) {
                throw new TransferError('Det har ikke kommet noe fra lagringstjenesten på ' . self::IDLE . ' s.');
            }
            throw new TransferError('Overføringen til eller fra lagringstjenesten ble ikke ferdig på ' . $this->seconds . ' s.'
                . ($this->seconds < self::SECONDS ? ' Hev --timeout i begge ender.' : ''));
        }

        return $response;
    }
}
