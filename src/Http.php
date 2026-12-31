<?php

declare(strict_types=1);

namespace Aamio;

/**
 * One HTTP call, one answer: [status, body, headers]. The body is decoded when
 * the answer is JSON and left as text otherwise; a network failure is status 0
 * with the reason in the body, because "no answer" is an outcome a caller must
 * see and never confuse with a refusal.
 */
final class Http
{
    public const VERSION = '0.4.23';
    public const USER_AGENT = 'aamio-php/' . self::VERSION;

    /**
     * A stand-in for the network, for tests: a callable taking (method, url,
     * body, headers) and returning [status, body, headers]. Null in production.
     * The timeout is handed over as a fifth argument, for a stand-in that
     * passes the call on to the network and has to pass that on too.
     * @var callable|null
     */
    public static $override = null;

    /** The exit code this process is to end with, once it has been told to end; null until then. */
    private static ?int $ending = null;
    /** How many calls are under way. */
    private static int $under = 0;

    /**
     * The process ends with $code, as soon as it can: now, unless a call is under way. For Ctrl+C on Windows, whose
     * handler PHP runs between two steps of its own. During a call that is inside the call's report of its progress,
     * and an exit from there is held back until the answer has come: for the whole wait of a watch. So the report
     * gives the call up instead, and the process ends when the call has come back (a review of 14 December 2026).
     */
    public static function endWith(int $code): void
    {
        self::$ending ??= $code;
        if (self::$under === 0) {
            exit(self::$ending);
        }
    }

    /**
     * With $raw, an answer that came is given as the text it was, undecoded: for a caller that reads its JSON with the
     * objects as objects, where {} and [] are two values.
     *
     * @return array{0:int,1:mixed,2:array<string,string>}
     */
    public static function call(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 40, bool $keepStatus = false, bool $raw = false, ?LocalStatus $monitor = null): array
    {
        if (self::$override !== null) {
            return (self::$override)($method, $url, $body, $headers, $timeout);
        }
        $responseHeaders = [];
        $handle = self::handle($method, $url, $body, $headers, $timeout, $responseHeaders);
        if ($monitor !== null || LocalStatus::beating()) {
            curl_setopt($handle, CURLOPT_NOPROGRESS, false);
            curl_setopt($handle, CURLOPT_PROGRESSFUNCTION, static function () use ($monitor): int {
                $monitor !== null ? $monitor->tick() : LocalStatus::beat();

                // Anything but 0 gives the call up: the process has been told to end.
                return self::$ending === null ? 0 : 1;
            });
        }
        self::$under++;
        try {
            $text = curl_exec($handle);
        } finally {
            self::$under--;
        }
        if (self::$ending !== null && self::$under === 0) {
            exit(self::$ending);
        }
        // The handle goes when it goes out of scope. curl_close() has done
        // nothing since PHP 8.0 and is deprecated from 8.5, where its notice
        // was printed ahead of the JSON the command line answers with (C1 of
        // the follow-up review of 25 September 2026).
        if ($text === false) {
            $reason = curl_error($handle);
            // The status came before the body broke off. With keepStatus it is
            // the answer's: a 503 cut short was reported as 0 (a review of 10
            // November 2026). Without, the answer is unknown, as it always was,
            // since a write that was stored is not undone by a broken reply.
            $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($keepStatus && $code > 0) {
                return [$code, ['error' => 'the answer broke off: ' . $reason, 'fix' => 'The status came before the body broke off; ask again for what it was about.'], $responseHeaders];
            }

            return [0, ['error' => 'no answer: ' . $reason, 'fix' => 'The request may have landed. Keep the bytes, mark the send unknown, and retry only when somebody has decided it is safe to.'], []];
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($raw) {
            return [$status, (string) $text, $responseHeaders, false];
        }
        $decoded = json_decode((string) $text, true);
        $json = json_last_error() === JSON_ERROR_NONE;

        // The fourth says whether the text was JSON, so that null and "" in JSON
        // are told from nothing at all (a review of 13 November 2026).
        return [$status, $json ? $decoded : (string) $text, $responseHeaders, $json];
    }

    /**
     * A handle for one request, made as every request of this client is: its headers, the CA store and the timeouts.
     *
     * @param array<string, string|null> $headers
     * @param array<string, string> $responseHeaders
     * @return \CurlHandle
     */
    private static function handle(string $method, string $url, ?string $body, array $headers, int $timeout, array &$responseHeaders)
    {
        $handle = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = $name . ': ' . $value;
            }
        }
        $lines[] = 'Accept: application/json';
        $lines[] = 'User-Agent: ' . self::USER_AGENT;
        self::trust($handle);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        return $handle;
    }

    /**
     * The certificates a request believes. A PHP without a CA bundle configured, common on Windows, would fail every TLS
     * handshake with "unable to get local issuer certificate". The operating system's own store is the fallback;
     * verification is never turned off.
     */
    public static function trust(\CurlHandle $handle): void
    {
        if (ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($handle, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
    }

    /**
     * GETs at once, for a read that waits on several channels: each let go when it is answered and $answered says so,
     * and every one still asking as soon as one of them wakes the read, $between says so, or $until has come.
     *
     * $requests maps a key to ['url', 'headers', 'timeout'] and, for one asked later, 'at' (seconds on hrtime's clock).
     * $answered gets the key, the status, the decoded body and the request as it was asked, with 'began', and gives back
     * false to stop them all, null to stop that one, or a request to ask that key with next. $between is called at
     * least every quarter of a second and stops them all when it gives back true. A request still under way when they
     * stop is removed, which closes its connection at once: the service then holds that wait no longer than the step it
     * was asked for.
     *
     * With an override, as in the tests, the requests are asked one after another through it.
     *
     * @param array<int|string, array<string, mixed>> $requests
     */
    public static function callMany(array $requests, float $until, callable $answered, ?callable $between = null): void
    {
        $now = static fn (): float => hrtime(true) / 1e9;
        $waiting = $requests;
        if (self::$override !== null) {
            while ($waiting !== [] && $now() < $until) {
                foreach ($waiting as $key => $request) {
                    if ((float) ($request['at'] ?? 0.0) > $now()) {
                        continue;
                    }
                    unset($waiting[$key]);
                    $request['began'] = $now();
                    $answer = (self::$override)('GET', (string) $request['url'], null, $request['headers'], (int) $request['timeout']);
                    $next = $answered($key, (int) $answer[0], $answer[1], $request);
                    if ($next === false) {
                        return;
                    }
                    if (is_array($next)) {
                        $waiting[$key] = $next;
                    }
                }
                if ($between !== null && $between()) {
                    return;
                }
                usleep(20000);
            }

            return;
        }
        $multi = curl_multi_init();
        $running = [];
        self::$under++;
        try {
            while (self::$ending === null) {
                $time = $now();
                foreach ($waiting as $key => $request) {
                    if ((float) ($request['at'] ?? 0.0) > $time) {
                        continue;
                    }
                    unset($waiting[$key]);
                    $request['began'] = $time;
                    $ignored = [];
                    $handle = self::handle('GET', (string) $request['url'], null, $request['headers'], (int) $request['timeout'], $ignored);
                    curl_multi_add_handle($multi, $handle);
                    $running[$key] = [$handle, $request];
                }
                if (($running === [] && $waiting === []) || $time >= $until) {
                    return;
                }
                do {
                    $code = curl_multi_exec($multi, $active);
                } while ($code === CURLM_CALL_MULTI_PERFORM);
                while (($done = curl_multi_info_read($multi)) !== false) {
                    $key = null;
                    foreach ($running as $which => $entry) {
                        if ($entry[0] === $done['handle']) {
                            $key = $which;
                            break;
                        }
                    }
                    if ($key === null) {
                        continue;
                    }
                    [$handle, $request] = $running[$key];
                    unset($running[$key]);
                    curl_multi_remove_handle($multi, $handle);
                    $status = $done['result'] === CURLE_OK ? (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 0;
                    $text = $done['result'] === CURLE_OK ? (string) curl_multi_getcontent($handle) : '';
                    $decoded = json_decode($text, true);
                    $next = $answered($key, $status, json_last_error() === JSON_ERROR_NONE ? $decoded : $text, $request);
                    if ($next === false) {
                        return;
                    }
                    if (is_array($next)) {
                        $waiting[$key] = $next;
                    }
                }
                if (LocalStatus::beating()) {
                    LocalStatus::beat();
                }
                if ($between !== null && $between()) {
                    return;
                }
                $pause = min(0.25, max(0.0, $until - $now()));
                if ($running !== []) {
                    if (curl_multi_select($multi, $pause) === -1) {
                        usleep(10000);
                    }
                } else {
                    usleep((int) ($pause * 1e6));
                }
            }
        } finally {
            // Removed, a request's connection is closed: nothing goes on waiting here for an answer nobody reads.
            foreach ($running as $entry) {
                curl_multi_remove_handle($multi, $entry[0]);
            }
            self::$under--;
        }
        if (self::$ending !== null && self::$under === 0) {
            exit(self::$ending);
        }
    }
}
