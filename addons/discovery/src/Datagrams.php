<?php

declare(strict_types=1);

namespace Aamio\Discovery;

/**
 * The datagrams of the discovery add-on: sent once or a few times, heard for a while, bounded in every way. The same as
 * aamio-python's aamio_discovery.datagrams and the Node runtime's datagrams.js.
 *
 * A card's datagram is AC1, a newline, the card, a newline and its proof, all of it ASCII: at most 4 + 128 + 1 + 105
 * bytes, far under MAX_DATAGRAM. What comes that is not one is counted and passed over: nothing from the network ends a
 * listener, and nothing it carries is more than text to be checked.
 *
 * Only private, loopback and link-local IPv4 addresses are used, given as numbers: never a name to resolve, the
 * wildcard, a multicast or a public address. A listening socket is bound to one address and its port, never to all of
 * them. PHP is asked not to share it with another program, and shares it all the same: so_reuseaddr false changed
 * nothing on Windows with PHP 8.5, nor in WSL with PHP 8.1, so each listener on one machine needs a port of its own,
 * as the README says. Where the system hands a broadcast only to a socket
 * bound to the broadcast address, as Linux and macOS do, a second socket is bound there; Windows hands it to the one
 * bound to the machine's own address, and refuses a bind to a broadcast address. PHP's own stream sockets do it all,
 * with no extension beyond the ones aamio needs.
 */
final class Datagrams
{
    public const CARD_MAGIC = "AC1\n";
    public const MAX_DATAGRAM = 4096;
    public const PORT = 47475;
    /** The most datagrams one listening keeps: a network that sends more is counted, not kept. */
    public const HEARD_MOST = 64;
    private const LOCAL_NETWORKS = [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['127.0.0.0', 8], ['169.254.0.0', 16]];
    private const PRIVATE_NETWORKS = [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16]];
    /** Four numbers from 0 to 255, none written with a leading zero: 192.168.01.1 is no address here, as in aamio-python. */
    private const IPV4 = '/^(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})$/D';

    /** The address as a whole number, or null when the text is not one. */
    private static function numberOf(mixed $text): ?int
    {
        if (!is_string($text) || preg_match(self::IPV4, $text, $parts) !== 1) {
            return null;
        }
        $number = 0;
        foreach (array_slice($parts, 1) as $octet) {
            if ((int) $octet > 255) {
                return null;
            }
            $number = ($number << 8) | (int) $octet;
        }

        return $number;
    }

    private static function textOf(int $number): string
    {
        return implode('.', [($number >> 24) & 255, ($number >> 16) & 255, ($number >> 8) & 255, $number & 255]);
    }

    private static function maskOf(int $prefix): int
    {
        return $prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
    }

    /** @param array{0: string, 1: int} $network */
    private static function within(int $number, array $network): bool
    {
        return ($number & self::maskOf($network[1])) === self::numberOf($network[0]);
    }

    /** $value as a numeric private, loopback or link-local IPv4 address, or Refused. */
    public static function localIpv4(mixed $value, string $what): string
    {
        $number = self::numberOf($value);
        $local = false;
        foreach (self::LOCAL_NETWORKS as $network) {
            $local = $local || ($number !== null && self::within($number, $network));
        }
        if ($number === null || !$local) {
            throw new Refused('invalid_' . $what, $what . ' is a numeric private, loopback or link-local IPv4 address, as 192.168.1.20: never a name, 0.0.0.0, a multicast or a public address');
        }

        return self::textOf($number);
    }

    /** $value as a port from 1 to 65535, PORT when it is left out, or Refused. */
    public static function portOf(mixed $value): int
    {
        if ($value === null || $value === '') {
            return self::PORT;
        }
        $number = null;
        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^[0-9]{1,5}$/D', $value) === 1) {
            $number = (int) $value;
        }
        if ($number === null || $number < 1 || $number > 65535) {
            throw new Refused('invalid_port', 'port is a whole number from 1 to 65535, ' . self::PORT . ' if left out');
        }

        return $number;
    }

    /**
     * The network the owner names as this machine's address on it with the network's prefix, as 192.168.1.20/24:
     * [the machine's address, the network], or Refused. The broadcast address is that network's, never one guessed from
     * the last number of an address: 192.168.1.127 is the broadcast of a /25 and an ordinary host on a /24.
     *
     * @return array{0: string, 1: array{address: string, prefix: int, broadcast: string}}
     */
    public static function networkOf(mixed $cidr, string $what): array
    {
        $fix = $what . ' is this machine\'s address on the network with the network\'s prefix, as 192.168.1.20/24';
        if (!is_string($cidr) || preg_match('/^([0-9.]{7,15})\/([0-9]{1,2})$/D', $cidr, $parts) !== 1) {
            throw new Refused('invalid_' . $what, $fix);
        }
        $number = self::numberOf($parts[1]);
        $prefix = (int) $parts[2];
        if ($number === null || $prefix > 32) {
            throw new Refused('invalid_' . $what, $fix);
        }
        $mask = self::maskOf($prefix);
        $network = $number & $mask;
        $broadcast = $network | (~$mask & 0xFFFFFFFF);
        $private = false;
        foreach (self::PRIVATE_NETWORKS as $range) {
            $private = $private || ($prefix >= $range[1] && self::within($network, $range));
        }
        if ($prefix < 8 || $prefix > 30 || !$private) {
            throw new Refused('invalid_' . $what, 'a broadcast goes only on a private IPv4 network with a prefix from /8 to /30: ' . $fix);
        }
        if ($number === $network || $number === $broadcast) {
            throw new Refused('invalid_' . $what, self::textOf($number) . ' is no host address on ' . self::textOf($network) . '/' . $prefix . ': ' . $fix);
        }

        return [self::textOf($number), ['address' => self::textOf($network), 'prefix' => $prefix, 'broadcast' => self::textOf($broadcast)]];
    }

    /** The datagram that carries a card and its proof. */
    public static function cardDatagram(string $card, string $proof): string
    {
        return self::CARD_MAGIC . $card . "\n" . $proof;
    }

    public const KNOCK_MAGIC = "AK1\n";
    // A knock is a poke on the local network, made and signed by the core (aamio poke send --over lan): this add-on
    // carries it as it is and checks nothing in it but its start, its size and that it is text.
    public const KNOCK_MOST = 2048;

    /** A datagram that carries a knock, as text, or null for one that does not. */
    public static function knockOf(string $data): ?string
    {
        if (!str_starts_with($data, self::KNOCK_MAGIC) || strlen($data) > self::KNOCK_MOST || preg_match('//u', $data) !== 1) {
            return null;
        }

        return $data;
    }

    /**
     * [card, proof] from a datagram that carries a card, or null for one that does not.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function cardOf(string $data): ?array
    {
        if (!str_starts_with($data, self::CARD_MAGIC)) {
            return null;
        }
        $rest = substr($data, strlen(self::CARD_MAGIC));
        if (preg_match('/[\x80-\xff]/', $rest) === 1) {
            return null;
        }
        $parts = explode("\n", $rest);

        return count($parts) === 2 ? [$parts[0], $parts[1]] : null;
    }

    /**
     * $data to $host:$port, $repeat times with $interval seconds between: how many went. From $source when it is given,
     * an address of this machine. Sent without a receipt: NotAllSent when the system would not send one whole, with how
     * many went before it, since one that went may be heard.
     */
    public static function send(string $data, string $host, int $port, ?string $source = null, bool $broadcast = false, int $repeat = 1, int $interval = 1, ?callable $sleep = null): int
    {
        $sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
        $options = ['so_broadcast' => $broadcast];
        if ($source !== null) {
            $options['bindto'] = $source . ':0';
        }
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client('udp://' . $host . ':' . $port, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, stream_context_create(['socket' => $options]));
        if ($socket === false) {
            throw new NotAllSent($errstr !== '' ? $errstr : 'error ' . $errno, 0);
        }
        $sent = 0;
        try {
            for ($index = 0; $index < $repeat; $index++) {
                if ($index > 0) {
                    $sleep($interval);
                }
                $written = @fwrite($socket, $data);
                if ($written !== strlen($data)) {
                    throw new NotAllSent('the whole datagram was not sent', $sent);
                }
                $sent++;
            }
        } finally {
            fclose($socket);
        }

        return $sent;
    }

    /** Whether this system hands a broadcast only to a socket bound to the broadcast address: Linux, the BSDs and macOS do. */
    public static function ownBroadcastSocket(): bool
    {
        return PHP_OS_FAMILY !== 'Windows';
    }

    /**
     * What came to $bind:$port for $seconds, and to the broadcast address of $network as well when it is given:
     * {bound, heard: [[source, data]], received, ignored, reasons}. A RuntimeException when a socket cannot be bound.
     * $ready, when given, is called once every socket is bound, and never when one could not be.
     *
     * @param array{address: string, prefix: int, broadcast: string}|null $network
     * @return array{bound: list<string>, heard: list<array{0: string, 1: string}>, received: int, ignored: int, reasons: array<string, int>}
     */
    public static function listen(string $bind, int $port, int $seconds, ?array $network = null, ?callable $ready = null): array
    {
        $addresses = [[$bind, $port]];
        if ($network !== null && self::ownBroadcastSocket()) {
            $addresses[] = [$network['broadcast'], $port];
        }
        $sockets = [];
        $heard = [];
        $after = [];
        $reasons = [];
        $received = 0;
        try {
            foreach ($addresses as [$address, $number]) {
                $errno = 0;
                $errstr = '';
                $context = stream_context_create(['socket' => ['so_reuseaddr' => false]]);
                $socket = @stream_socket_server('udp://' . $address . ':' . $number, $errno, $errstr, STREAM_SERVER_BIND, $context);
                if ($socket === false) {
                    throw new \RuntimeException($errstr !== '' ? $errstr : 'error ' . $errno);
                }
                stream_set_blocking($socket, false);
                $sockets[] = $socket;
            }
            if ($ready !== null) {
                $ready();
            }
            $start = hrtime(true);
            $until = $start / 1e9 + $seconds;
            while (($left = $until - hrtime(true) / 1e9) > 0) {
                $read = $sockets;
                $write = null;
                $except = null;
                $wait = min(0.25, $left);
                $some = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1e6));
                if (!is_int($some) || $some < 1) {
                    continue;
                }
                foreach ($read as $socket) {
                    $from = '';
                    // A datagram to a port nobody listens on comes back on Windows as an error on the next receive. On the
                    // network a datagram that finds nobody is just gone, and listening goes on.
                    $data = @stream_socket_recvfrom($socket, 65535, 0, $from);
                    if ($data === false || $data === '') {
                        continue;
                    }
                    $received++;
                    if (strlen($data) > self::MAX_DATAGRAM) {
                        $reasons['too_large'] = ($reasons['too_large'] ?? 0) + 1;
                        continue;
                    }
                    $host = substr($from, 0, (int) strrpos($from, ':'));
                    try {
                        self::localIpv4($host, 'source');
                    } catch (Refused) {
                        $reasons['not_local'] = ($reasons['not_local'] ?? 0) + 1;
                        continue;
                    }
                    if (count($heard) >= self::HEARD_MOST) {
                        $reasons['too_many'] = ($reasons['too_many'] ?? 0) + 1;
                        continue;
                    }
                    $heard[] = [$from, $data];
                    // The milliseconds from the start of the listening to when it came.
                    $after[] = max(0, intdiv(hrtime(true) - $start, 1000000));
                }
            }
        } finally {
            foreach ($sockets as $socket) {
                fclose($socket);
            }
        }

        return ['bound' => array_map(static fn (array $one): string => $one[0] . ':' . $one[1], $addresses), 'heard' => $heard, 'after_ms' => $after, 'received' => $received,
            'ignored' => array_sum($reasons), 'reasons' => $reasons];
    }
}
