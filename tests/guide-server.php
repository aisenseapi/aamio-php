<?php

declare(strict_types=1);

/**
 * A web server and two name servers for tests/guide.php, on free ports of 127.0.0.1.
 *
 *     php tests/guide-server.php FOLDER
 *
 * The web server gives the bytes that GuideServer::files() has for the last word of the address, and the first name server
 * what GuideServer::names() has for the first label of the name, over UDP and TCP. The second has one record for every
 * name. With FOLDER/tls.pem, a key and its certificate, the web server answers over TLS as well. What each was asked is
 * written to FOLDER/asked, one line of JSON at a time, and the ports to FOLDER/ports. It stops when FOLDER/stop is there,
 * or after ten minutes.
 */
final class GuideServer
{
    private const LAST = '.guide.test';
    private const OTHER = "\x05other\x05guide\x04test\0";

    /**
     * What comes for each file, in parts, and how it is told: null when it is whole.
     *
     * @return array<string, array{list<string>, string|null}>
     */
    public static function files(): array
    {
        $ok = "HTTP/1.1 200 OK\r\n";
        $odd = 'an answer that cannot be read as the file it is';

        return [
            'whole' => [[$ok . "Content-Length: 5\r\nSet-Cookie: a=b\r\n\r\nhe\r\nj"], null],
            'chunks' => [[$ok . "Transfer-Encoding: chunked\r\n\r\n2\r\nhe\r\n", "3\r\nj\r\n\r\n", "0\r\n\r\n"], null],
            'after-another' => [["HTTP/1.1 103 Early Hints\r\nContent-Encoding: gzip\r\nLink: </a>\r\n\r\n", $ok . "content-length: 3\r\n\r\nhej"], null],
            'moved' => [["HTTP/1.1 302 Found\r\nLocation: /whole\r\nContent-Length: 0\r\n\r\n"], 'HTTP 302'],
            'not-there' => [["HTTP/1.1 404 Not Found\r\nContent-Length: 2\r\n\r\nno"], 'HTTP 404'],
            'range' => [["HTTP/1.1 206 Partial Content\r\nContent-Range: bytes 0-1/5\r\nContent-Length: 2\r\n\r\nhe"], 'HTTP 206'],
            'range-called-whole' => [[$ok . "Content-Range: bytes 0-1/5\r\nContent-Length: 2\r\n\r\nhe"], 'HTTP 200'],
            'another-success' => [["HTTP/1.1 203 Non-Authoritative\r\nContent-Length: 2\r\n\r\nhe"], 'HTTP 203'],
            'cut-short' => [[$ok . "Content-Length: 5\r\n\r\nhe"], 'a part of the file'],
            'cut-short-in-chunks' => [[$ok . "Transfer-Encoding: chunked\r\n\r\n5\r\nhe"], 'a part of the file'],
            'no-length' => [[$ok . "\r\nhej"], $odd],
            'packed' => [[$ok . "Content-Encoding: gzip\r\nContent-Length: 3\r\n\r\nhej"], $odd],
            'packed-in-chunks' => [[$ok . "Transfer-Encoding: gzip, chunked\r\n\r\n3\r\nhej\r\n0\r\n\r\n"], $odd],
            'empty' => [[$ok . "Content-Length: 0\r\n\r\n"], 'a part of the file'],
            'empty-in-chunks' => [[$ok . "Transfer-Encoding: chunked\r\n\r\n0\r\n\r\n"], 'a part of the file'],
            'too-long' => [[$ok . "Content-Length: 11\r\n\r\n" . str_repeat('x', 11)], 'more than 10 bytes'],
            'no-http' => [["SSH-2.0-x\r\n"], curl_strerror(CURLE_UNSUPPORTED_PROTOCOL)],
            'nothing' => [[], curl_strerror(CURLE_GOT_NOTHING)],
            'too-long-in-chunks' => [[$ok . "Transfer-Encoding: chunked\r\n\r\n", ...array_fill(0, 9, "7\r\nxxxxxxx\r\n")], 'more than 10 bytes'],
        ];
    }

    /**
     * Answers that go on for twenty seconds, a little at a time, with how long each is given and how it is told.
     *
     * @return array<string, array{string, string, float, string}>
     */
    public static function endless(): array
    {
        $late = 'no whole file in 0.7 seconds';

        return [
            'slow-file' => ["HTTP/1.1 200 OK\r\nContent-Length: 900\r\n\r\n", 'x', 0.7, $late],
            'slow-head' => ["HTTP/1.1 200 OK\r\nX-Slow: ", 'x', 0.7, $late],
            'slow-chunk' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n2;x=", 'x', 0.7, $late],
            'slow-end' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nhi\r\n0\r\nX: ", 'x', 0.7, $late],
            'slow-answers' => ['', "HTTP/1.1 102 Processing\r\n\r\n", 0.7, $late],
            'silent' => ['', '', 0.7, $late],
            // Not the file, so nobody waits for the rest of it.
            'slow-copy' => ["HTTP/1.1 203 Non-Authoritative\r\nContent-Length: 900\r\n\r\n", 'x', 19.0, 'HTTP 203'],
            'slow-too-long' => ["HTTP/1.1 200 OK\r\nContent-Length: 90000\r\n\r\n" . str_repeat('x', 10001), 'x', 19.0, 'more than 10000 bytes'],
        ];
    }

    /**
     * What the first name server has for each name, and what that is to the one who asks: records, none, or null for no
     * answer. A reply takes the question and gives the packets to send, and a second one what goes over TCP, in parts.
     *
     * @return array<string, array{list<string>|null, callable, 2?: callable}>
     */
    public static function names(): array
    {
        $say = static fn (string ...$records): callable => static fn (string $query): array => [self::answer($query, $records)];
        $code = static fn (int $flags): callable => static fn (string $query): array => [self::answer($query, [], $flags)];
        $alias = self::record(self::OTHER, 5);
        $one = self::text(['one']);

        return [
            'joined' => [['v=aamio1; pk=abc'], $say(self::text(['v=aamio1; ', 'pk=abc']))],
            'two' => [['one', 'two'], $say($one, self::text(['two']))],
            'none' => [[], $say()],
            'no-such-name' => [[], $code(0x8183)],
            'empty' => [[''], $say(self::text(['']))],
            'written-out' => [['one'], static fn (string $query): array => [self::answer($query, [self::text(['one'], substr($query, 12, -4))])]],
            'in-capitals' => [['one'], static fn (string $query): array => [self::answer($query, [self::text(['one'], strtoupper(substr($query, 12, -4)))])]],
            'asked-in-capitals' => [['one'], static fn (string $query): array => [self::answer(substr($query, 0, 12) . strtoupper(substr($query, 12, -4)) . substr($query, -4), [$one])]],
            'beside-another-kind' => [['one'], $say($one, self::record("\x7f\0\0\1", 1))],
            'beside-anothers' => [['one'], $say($one, self::text(['two'], self::OTHER))],
            'only-anothers' => [[], $say(self::text(['two'], self::OTHER))],
            'another-class' => [[], $say(self::record("\x03one", 16, "\xc0\x0c", 3))],
            'alias' => [[], $say($alias, self::text(['one'], self::OTHER))],
            'alias-beside' => [[], $say($alias, $one)],
            'forged-first' => [['real'], static fn (string $query): array => ['', 'x', self::answer(chr(ord($query[0]) ^ 1) . substr($query, 1), [self::text(['forged'])]), self::answer($query, [self::text(['real'])])]],
            'over-tcp' => [[str_repeat('x', 800)], $code(0x8380), static function (string $query): array {
                $whole = self::answer($query, [self::text(array_fill(0, 4, str_repeat('x', 200)))]);

                return [pack('n', strlen($whole)), substr($whole, 0, 7), substr($whole, 7)];
            }],
            'cut-over-tcp' => [null, $code(0x8380), static fn (string $query): array => [pack('n', 200) . substr(self::answer($query, [$one]), 0, 30)]],
            'gone-over-tcp' => [null, $code(0x8380), static fn (string $query): array => []],
            'cut-again-over-tcp' => [null, $code(0x8380), static function (string $query): array {
                $whole = self::answer($query, [], 0x8380);

                return [pack('n', strlen($whole)) . $whole];
            }],
            'not-well' => [null, $code(0x8182)],
            'will-not' => [null, $code(0x8185)],
            'question-back' => [null, static fn (string $query): array => [$query]],
            'about-another-name' => [null, static fn (string $query): array => [substr($query, 0, 2) . pack('n5', 0x8180, 1, 0, 0, 0) . self::OTHER . substr($query, -4)]],
            'fewer-than-said' => [null, static fn (string $query): array => [self::answer($query, [$one], 0x8180, 2)]],
            'record-cut' => [null, $say(substr($one, 0, -2))],
            'string-too-long' => [null, $say("\xc0\x0c" . pack('nnNn', 16, 1, 300, 3) . "\x09ab")],
            'ring' => [null, static fn (string $query): array => [self::answer($query, [self::text(['one'], pack('n', 0xc000 | strlen($query)))])]],
            'unknown-label' => [null, $say(self::text(['one'], "\x80\0"))],
            'label-of-64' => [null, $say(self::text(['one'], chr(64) . str_repeat('a', 64) . "\0"))],
            'too-many-labels' => [null, $say(self::text(['one'], str_repeat("\1a", 128) . "\0"))],
            'only-a-head' => [null, static fn (string $query): array => [substr($query, 0, 2) . pack('n5', 0x8180, 1, 1, 0, 0)]],
            'silent' => [null, static fn (string $query): array => []],
        ];
    }

    /** The name in full, which is what a test asks for. */
    public static function full(string $label): string
    {
        return $label . self::LAST;
    }

    /**
     * A key, and a certificate for this machine that nobody vouches for. The number of bits is for PHP 8.1, which
     * asks for one whatever the kind of key and makes none without it: the key is the curve's 256 bits all the same.
     * That PHP also leaves OpenSSL's random file in the home of whoever runs the test, unless the file is given a place.
     */
    private static function certificate(string $folder): void
    {
        file_put_contents($folder . '/openssl.cnf', "[req]\ndistinguished_name = name\n[name]\n");
        $how = ['config' => $folder . '/openssl.cnf', 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $before = getenv('RANDFILE');
        putenv('RANDFILE=' . $folder . '/rnd');
        $key = openssl_pkey_new($how);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key, $how), null, $key, 2, $how), $certificate);
        openssl_pkey_export($key, $private, null, $how);
        putenv($before === false ? 'RANDFILE' : 'RANDFILE=' . $before);
        file_put_contents($folder . '/tls.pem', $certificate . $private);
    }

    /**
     * A child process with the servers in it, and its addresses: the web server's, the two name servers' and the web
     * server's over TLS, which is null where PHP has no openssl.
     */
    public static function start(string $folder): array
    {
        mkdir($folder);
        if (extension_loaded('openssl')) {
            self::certificate($folder);
        }
        $process = proc_open([PHP_BINARY, __FILE__, $folder], [['pipe', 'r'], ['file', $folder . '/said', 'w'], ['file', $folder . '/said', 'a']], $pipes);
        $until = hrtime(true) / 1e9 + 60;
        while (!is_file($folder . '/ports')) {
            if (hrtime(true) / 1e9 > $until || !proc_get_status($process)['running']) {
                throw new RuntimeException('the servers did not start: ' . @file_get_contents($folder . '/said'));
            }
            usleep(20000);
            clearstatcache();
        }

        return [$process, ...array_map(static fn (string $port): ?string => $port === '' ? null : '127.0.0.1:' . $port, explode(' ', file_get_contents($folder . '/ports')))];
    }

    private static function record(string $data, int $kind, string $name = "\xc0\x0c", int $class = 1): string
    {
        return $name . pack('nnNn', $kind, $class, 300, strlen($data)) . $data;
    }

    private static function text(array $strings, string $name = "\xc0\x0c"): string
    {
        return self::record(implode('', array_map(static fn (string $part): string => chr(strlen($part)) . $part, $strings)), 16, $name);
    }

    private static function answer(string $query, array $records, int $flags = 0x8180, ?int $count = null): string
    {
        return substr($query, 0, 2) . pack('n5', $flags, 1, $count ?? count($records), 0, 0) . substr($query, 12) . implode('', $records);
    }

    public static function run(string $folder): void
    {
        $web = stream_socket_server('tcp://127.0.0.1:0');
        $good = stream_socket_server('udp://127.0.0.1:0', $number, $said, STREAM_SERVER_BIND);
        do {
            $tcp = stream_socket_server('tcp://127.0.0.1:0');
            $udp = @stream_socket_server('udp://' . stream_socket_get_name($tcp, false), $number, $said, STREAM_SERVER_BIND);
        } while ($udp === false);
        $tls = is_file($folder . '/tls.pem')
            ? stream_socket_server('tcp://127.0.0.1:0', $number, $said, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $folder . '/tls.pem']]))
            : null;
        $port = static fn ($socket): string => $socket === null ? '' : substr((string) strrchr(stream_socket_get_name($socket, false), ':'), 1);
        file_put_contents($folder . '/ports.tmp', implode(' ', array_map($port, [$web, $udp, $good, $tls])));
        rename($folder . '/ports.tmp', $folder . '/ports');
        $note = static function (array $row) use ($folder): void {
            file_put_contents($folder . '/asked', json_encode($row) . "\n", FILE_APPEND);
        };
        $now = static fn (): float => hrtime(true) / 1e9;
        $files = array_map(static fn (array $file): array => [$file[0], 0.0], self::files())
            + array_map(static fn (array $parts): array => [[$parts[0], ...array_fill(0, 400, $parts[1])], 0.05], self::endless());
        $names = self::names();
        $waiting = [];
        $until = $now() + 600;
        while (!is_file($folder . '/stop') && $now() < $until) {
            $read = [$web, $tcp, $udp, $good, ...($tls === null ? [] : [$tls]), ...array_column(array_filter($waiting, static fn (array $one): bool => $one['parts'] === null), 'socket')];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 10000) === false) {
                continue;
            }
            foreach ($read as $socket) {
                if ($socket === $web || $socket === $tcp || $socket === $tls) {
                    $client = stream_socket_accept($socket, 0);
                    if ($client !== false && $socket === $tls) {
                        stream_set_timeout($client, 5);
                        if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                            $client = false;
                        }
                    }
                    if ($client !== false) {
                        stream_set_blocking($client, false);
                        $waiting[(int) $client] = ['socket' => $client, 'how' => $socket === $web ? 'web' : ($socket === $tls ? 'tls' : 'tcp'), 'text' => '', 'parts' => null, 'pause' => 0.0, 'next' => 0.0];
                    }
                } elseif ($socket === $udp || $socket === $good) {
                    $query = @stream_socket_recvfrom($socket, 4096, 0, $peer);
                    if ($query !== false && strlen($query) > 16) {
                        $label = substr($query, 13, ord($query[12]));
                        $note(['how' => $socket === $udp ? 'udp' : 'good', 'name' => $label, 'query' => bin2hex($query)]);
                        foreach ($socket === $good ? [self::answer($query, [self::text(['one'])])] : $names[$label][1]($query) as $packet) {
                            @stream_socket_sendto($socket, $packet, 0, $peer);
                        }
                    }
                } else {
                    $one = &$waiting[(int) $socket];
                    $one['text'] .= $part = (string) fread($socket, 8192);
                    if ($part === '' && feof($socket)) {
                        unset($waiting[(int) $socket]);
                    } elseif ($one['how'] !== 'tcp' && str_contains($one['text'], "\r\n\r\n")) {
                        $note(['how' => $one['how'], 'head' => $one['text']]);
                        [$one['parts'], $one['pause']] = $files[trim(explode(' ', $one['text'])[1], '/')] ?? [[], 0.0];
                    } elseif ($one['how'] === 'tcp' && strlen($one['text']) > 18) {
                        $query = substr($one['text'], 2);
                        $label = substr($query, 13, ord($query[12]));
                        $note(['how' => 'tcp', 'name' => $label, 'query' => bin2hex($query)]);
                        $one['parts'] = $names[$label][2]($query);
                    }
                    unset($one);
                }
            }
            foreach ($waiting as $id => $one) {
                while ($one['parts'] !== null && $now() >= $one['next']) {
                    if ($one['parts'] === [] || @fwrite($one['socket'], array_shift($one['parts'])) === false) {
                        fclose($one['socket']);
                        unset($waiting[$id]);
                        break;
                    }
                    $waiting[$id]['parts'] = $one['parts'];
                    $waiting[$id]['next'] = $one['next'] = $one['pause'] > 0 ? $now() + $one['pause'] : 0.0;
                }
            }
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    GuideServer::run($argv[1]);
}
