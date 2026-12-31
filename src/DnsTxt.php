<?php

declare(strict_types=1);

namespace Aamio;

/**
 * The TXT records of some names, from the resolver this machine is set up with.
 *
 * On Linux and macOS the questions go from here to the servers in /etc/resolv.conf, all of them at once, over UDP and
 * again over TCP when an answer did not fit. A server has 3 seconds before the next is asked, and a name 9 in all.
 *
 * PHP has no way to see which servers Windows uses, so there its own dns_get_record asks Windows, for one name at a time.
 * That tells a name without a record from no answer, shows several records and the strings of each, and names the owner,
 * which is how an alias shows. It does not say why there was no answer, and how long it waits is up to Windows. So once
 * 20 seconds have gone no more names are asked for, and those that are left count as names without an answer.
 *
 * Only the names asked for leave the machine, and what comes back is a stranger's word until the caller has compared it
 * with something. No signature of DNSSEC is checked here.
 */
final class DnsTxt
{
    /** For one server, before the next is asked. */
    private const TRY_SECONDS = 3;
    /** For one name. */
    private const NAME_SECONDS = 9;
    /** After this dns_get_record is asked for no more names. */
    private const SYSTEM_SECONDS = 20;
    private const CNAME = 5;
    private const TXT = 16;

    /**
     * What each TXT record at these names holds, its strings joined.
     *
     * A name with no record, or that is an alias, has []. One that no server gave a readable answer for has null, which
     * is not the same. The names come in lists, one for each domain: where they are asked for one at a time, a list is
     * left at the first name without an answer, so that a silent domain is waited for once.
     *
     * @param list<list<string>> $lists
     * @return array<string, list<string>|null>
     */
    public static function look(array $lists): array
    {
        $servers = PHP_OS_FAMILY === 'Windows' ? [] : self::servers('/etc/resolv.conf');

        return $servers === [] ? self::system($lists) : self::ask(array_merge(...$lists), $servers);
    }

    /**
     * All of these names at once, each from the first of the servers that answers, and each server tried twice.
     *
     * @param list<string> $names
     * @param list<string> $servers each as address:port
     * @param float $try the seconds one server has before the next is asked
     * @param float $most the seconds for one name
     * @return array<string, list<string>|null>
     */
    public static function ask(array $names, array $servers, float $try = self::TRY_SECONDS, float $most = self::NAME_SECONDS): array
    {
        $found = $asked = [];
        foreach ($names as $name) {
            $asked[$name] = self::tried($name, $servers, $try, $most);
        }
        while (true) {
            $read = $write = [];
            $except = null;
            $until = INF;
            foreach ($asked as $name => $one) {
                if (!$one->valid()) {
                    $found[$name] = $one->getReturn();
                    unset($asked[$name]);
                    continue;
                }
                [$socket, $writing, $end] = $one->current();
                if ($writing) {
                    $write[$name] = $socket;
                } else {
                    $read[$name] = $socket;
                }
                $until = min($until, $end);
            }
            if ($asked === []) {
                return $found;
            }
            $left = (int) (max(0, $until - self::now()) * 1e6) + 1;
            if (@stream_select($read, $write, $except, intdiv($left, 1000000), $left % 1000000) === false) {
                // A signal came in between. Nothing is ready then, and each goes on until its time is up.
                $read = $write = [];
            }
            foreach ($asked as $name => $one) {
                $late = self::now() >= $one->current()[2];
                if ($late || isset($read[$name]) || isset($write[$name])) {
                    $one->send(!$late);
                }
            }
        }
    }

    /** The servers of this machine, or none when there is no such file to read, and then PHP's own lookup is asked. */
    private static function servers(string $path): array
    {
        $lines = @file($path);
        if ($lines === false) {
            return [];
        }
        $found = [];
        foreach ($lines as $line) {
            $words = preg_split('/\s+/', trim($line));
            if ($words[0] === 'nameserver' && isset($words[1])) {
                $found[] = (str_contains($words[1], ':') ? '[' . $words[1] . ']' : $words[1]) . ':53';
            }
        }

        // As the C library does: three at most, and this machine itself when none is named.
        return array_slice($found, 0, 3) ?: ['127.0.0.1:53'];
    }

    /** The same by dns_get_record, one name after another. */
    private static function system(array $lists, float $most = self::SYSTEM_SECONDS): array
    {
        $found = array_fill_keys(array_merge(...$lists), null);
        $until = self::now() + $most;
        foreach ($lists as $names) {
            foreach ($names as $name) {
                if (self::now() >= $until || !function_exists('dns_get_record')) {
                    return $found;
                }
                // The dot at the end is the name as it stands, with no suffix of this machine's put after it.
                $records = @dns_get_record($name . '.', DNS_TXT);
                if ($records === false) {
                    break;
                }
                $found[$name] = self::listed($name, $records);
            }
        }

        return $found;
    }

    /** What dns_get_record found, or nothing when the records are those of another name, which this one is an alias for. */
    private static function listed(string $name, array $records): array
    {
        $found = [];
        foreach ($records as $record) {
            if (Codec::lower(rtrim($record['host'], '.')) !== $name) {
                return [];
            }
            $found[] = implode('', $record['entries']);
        }

        return $found;
    }

    // Each of the functions below gives up the word while it waits: it yields the socket, whether it is to be written to,
    // and until when, and gets back whether the socket is ready. That is how ask() has them all under way at once.

    private static function tried(string $name, array $servers, float $try, float $most): \Generator
    {
        $until = self::now() + $most;
        foreach ([...$servers, ...$servers] as $server) {
            $left = $until - self::now();
            if ($left <= 0) {
                break;
            }
            try {
                return yield from self::askOne($name, $server, self::now() + min($try, $left));
            } catch (\UnexpectedValueException) {
                // The next server may know, and so may this one the second time.
            }
        }

        return null;
    }

    private static function askOne(string $name, string $server, float $until): \Generator
    {
        // A number nobody can guess, and a socket that takes answers from that server alone.
        $number = random_bytes(2);
        $query = $number . pack('n5', 0x0100, 1, 0, 0, 0);
        foreach (explode('.', $name) as $label) {
            $query .= chr(strlen($label)) . $label;
        }
        $query .= "\0" . pack('nn', self::TXT, 1);
        $socket = self::open('udp', $server, STREAM_CLIENT_CONNECT);
        @fwrite($socket, $query);
        do {
            yield from self::wait($socket, false, $until);
            $answer = @stream_socket_recvfrom($socket, 65535);
            if ($answer === false) {
                throw new \UnexpectedValueException('nobody takes questions there');
            }
            // Another answer to this port, late or made up, is passed over and the real one waited for.
        } while (strlen($answer) < 12 || substr($answer, 0, 2) !== $number);
        if ((ord($answer[2]) & 0x02) !== 0) {
            $answer = yield from self::overTcp($query, $server, $until);
        }

        return self::records($answer, $query);
    }

    private static function overTcp(string $query, string $server, float $until): \Generator
    {
        $socket = self::open('tcp', $server, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        yield from self::wait($socket, true, $until);
        @fwrite($socket, pack('n', strlen($query)) . $query);
        $size = unpack('n', yield from self::exactly($socket, 2, $until))[1];

        return yield from self::exactly($socket, $size, $until);
    }

    private static function exactly($socket, int $size, float $until): \Generator
    {
        $data = '';
        while (strlen($data) < $size) {
            yield from self::wait($socket, false, $until);
            $more = (string) @fread($socket, $size - strlen($data));
            if ($more === '' && feof($socket)) {
                throw new \UnexpectedValueException('the answer was cut short');
            }
            $data .= $more;
        }

        return $data;
    }

    private static function wait($socket, bool $writing, float $until): \Generator
    {
        if (!(yield [$socket, $writing, $until])) {
            throw new \UnexpectedValueException('no answer in time');
        }
    }

    /** @return resource */
    private static function open(string $kind, string $server, int $how)
    {
        $socket = @stream_socket_client($kind . '://' . $server, $code, $said, self::TRY_SECONDS, $how);
        if ($socket === false) {
            throw new \UnexpectedValueException('the name server could not be reached');
        }
        stream_set_blocking($socket, false);
        stream_set_read_buffer($socket, 0);

        return $socket;
    }

    /** The TXT records in one answer to this query, for the name asked about and no other. */
    private static function records(string $answer, string $query): array
    {
        ['flags' => $flags, 'questions' => $questions, 'answers' => $answers] = unpack('nflags/nquestions/nanswers', self::part($answer, 2, 6));
        if (substr($answer, 0, 2) !== substr($query, 0, 2) || ($flags & 0x8000) === 0 || ($flags & 0x7a00) !== 0) {
            throw new \UnexpectedValueException('the answer was not to this question');
        }
        $code = $flags & 15;
        if ($code === 3) {
            return [];
        }
        $at = strlen($query);
        if ($code !== 0 || $questions !== 1 || Codec::lower(substr($answer, 12, $at - 12)) !== Codec::lower(substr($query, 12))) {
            throw new \UnexpectedValueException('the name server gave no answer to this question');
        }
        [$asked] = self::name($query, 12);
        $found = [];
        $alias = false;
        for ($i = 0; $i < $answers; $i++) {
            [$owner, $at] = self::name($answer, $at);
            ['kind' => $kind, 'class' => $class, 'size' => $size] = unpack('nkind/nclass/Nttl/nsize', self::part($answer, $at, 10));
            $data = self::part($answer, $at + 10, $size);
            $at += 10 + $size;
            if ($class === 1 && $owner === $asked) {
                $alias = $alias || $kind === self::CNAME;
                if ($kind === self::TXT) {
                    $found[] = self::strings($data);
                }
            }
        }

        return $alias ? [] : $found;
    }

    /** The name that starts at a place in an answer, in lower case, and where what follows it starts. */
    private static function name(string $data, int $at): array
    {
        $labels = [];
        $after = null;
        $jumps = 0;
        while (($size = ord(self::part($data, $at, 1))) !== 0) {
            if ($size >= 0xc0) {
                $after ??= $at + 2;
                $at = (($size & 0x3f) << 8) | ord(self::part($data, $at + 1, 1));
                $jumps++;
            } else {
                $labels[] = Codec::lower(self::part($data, $at + 1, $size));
                $at += 1 + $size;
            }
            if ($jumps > 20 || ($size > 63 && $size < 0xc0) || count($labels) > 127) {
                throw new \UnexpectedValueException('the answer could not be read');
            }
        }

        return [implode('.', $labels), $after ?? $at + 1];
    }

    /** One record's strings, joined: a record can hold several, and they are one value. */
    private static function strings(string $data): string
    {
        $joined = '';
        for ($at = 0; $at < strlen($data); $at += 1 + $size) {
            $size = ord($data[$at]);
            $joined .= self::part($data, $at + 1, $size);
        }

        return $joined;
    }

    private static function part(string $data, int $at, int $size): string
    {
        $part = substr($data, $at, $size);
        if (strlen($part) !== $size) {
            throw new \UnexpectedValueException('the answer was cut short');
        }

        return $part;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
