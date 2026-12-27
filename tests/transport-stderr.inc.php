<?php

declare(strict_types=1);

/*
 * What a transport writes on standard error (contract 3, B3): the log takes at most 64 KiB of it a minute, what it has
 * no room for is dropped and counted, and the count is said. This host held no such limit, so a transport in trouble
 * could fill the log with one line over and over (27 December 2026). A transport of the test's own writes what a frame
 * asks for, as JSON in the frame: write, a list of [name, lines, bytes], each line that many bytes with its end, then
 * last, words without a line end, and how to end after it, with its streams closed or not.
 */

use Aamio\TransportFailed;
use Aamio\TransportProcess;

echo "carry: standard error of a transport\n";

$loudRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-loud-' . bin2hex(random_bytes(4));
mkdir($loudRoot, 0700, true);
$loudFile = $loudRoot . DIRECTORY_SEPARATOR . 'transport.php';
file_put_contents($loudFile, <<<'PHP'
<?php
$say = static fn (array $message) => fwrite(STDOUT, json_encode($message) . "\n");
$read = 0;
while (($line = fgets(STDIN)) !== false) {
    $message = json_decode($line, true);
    if ($message["t"] === "hello") {
        $say(["t" => "describe", "name" => "loud", "version" => "0.1.0", "aamio_addon" => 3, "medium" => "loud", "properties" => ["max_frame_up" => 1200, "max_frame_down" => 1200,
            "rate_up" => 1000000, "rate_down" => 1000000, "direction" => "duplex", "addressing" => "none", "link_ack" => false, "airtime" => null, "metadata_visible_to" => "range", "medium_encrypts" => false]]);
        $say(["t" => "ready", "credit" => 8, "sends_read" => 0]);
    } elseif ($message["t"] === "send") {
        $asked = json_decode(base64_decode(strtr($message["frame"], "-_", "+/")), true);
        foreach ($asked["write"] as [$name, $lines, $bytes]) {
            for ($i = 1; $i <= $lines; $i++) {
                fwrite(STDERR, str_pad($name . " " . $i . " ", $bytes - 1, "x") . "\n");
            }
        }
        fwrite(STDERR, $asked["last"] ?? "");
        if (($asked["end"] ?? null) === "closed") {
            fclose(STDERR);
            fclose(STDOUT);
        }
        if (isset($asked["end"])) {
            exit(3);
        }
        $say(["t" => "sent", "id" => $message["id"]]);
        $say(["t" => "ready", "credit" => 8, "sends_read" => ++$read]);
    } elseif ($message["t"] === "stop") {
        break;
    }
}
PHP);
$loudClock = new class () {
    public float $now = 1000.0;

    public function __invoke(): float
    {
        return $this->now;
    }
};
$logged = [];
$loudStart = static function () use ($loudFile, $loudRoot, $loudClock, &$logged): TransportProcess {
    $process = new TransportProcess('loud', '0.1.0', [PHP_BINARY, '-n', $loudFile], $loudRoot, TransportProcess::environment([]), $loudClock, static function (string $line) use (&$logged): void {
        $logged[] = $line;
    });
    $process->start('0.0.0-test', 'php', $loudRoot);
    $until = microtime(true) + 10;
    while ($process->room() < 1 && microtime(true) < $until) {
        $process->poll(0.1);
    }

    return $process;
};
$loudWords = new ReflectionProperty(TransportProcess::class, 'lastWords');
/** Has it write, and waits until its last line has come: the last lines are kept whatever room the log has. */
$loudWrite = static function (TransportProcess $process, array ...$lines) use ($loudWords): void {
    $id = $process->send((string) json_encode(['write' => $lines]));
    [$name, $number] = $lines[count($lines) - 1];
    $until = microtime(true) + 10;
    while (microtime(true) < $until) {
        $words = $loudWords->getValue($process);
        if ($words !== [] && str_starts_with($words[count($words) - 1], "$name $number ") && $process->status((string) $id) === 'sent') {
            return;
        }
        $process->poll(0.02);
    }
};
/** The log since last time, each line of the transport's as its first words, and what is said of what was dropped whole. */
$loudSaid = static function () use (&$logged): array {
    $said = array_map(static fn (string $line): string => ($at = strpos($line, ' x')) === false ? $line : substr($line, strlen('transport loud: '), $at - strlen('transport loud: ')), $logged);
    $logged = [];

    return $said;
};
$loudDropped = static fn (int $count): string => "transport loud: $count bytes of standard error dropped in the last minute";
$loudNumbered = static fn (string $name, int $count): array => array_map(static fn (int $i): string => "$name $i", range(1, $count));

$loud = $loudStart();
try {
    $loudWrite($loud, ['first', 100, 1000]);
    $check($loudSaid() === $loudNumbered('first', 65), 'standard error goes to the log at most 64 KiB a minute: 65 lines of 1000 bytes fit, and the next does not');
    $loudClock->now += 59;
    $loud->checkTime();
    $early = $loudSaid();
    $loudClock->now += 1;
    $loud->checkTime();
    $loud->checkTime();
    $check($early === [] && $loudSaid() === [$loudDropped(35000)], 'what was dropped is said once, when the minute is over, with nothing more written');
    $loudWrite($loud, ['second', 64, 1024]);
    $check($loudSaid() === $loudNumbered('second', 64), 'and the next minute has all its room, to the last byte');
    $loudClock->now += 60;
    $loudWrite($loud, ['long', 1, 200000], ['after', 1, 1000]);
    $long = $loudSaid();
    $loudClock->now += 60;
    $loudWrite($loud, ['later', 1, 1000]);
    $check($long === ['after 1'] && $loudSaid() === [$loudDropped(200000), 'later 1'], "a line longer than a minute's room is dropped and counted whole, and its end is no line of its own");
} finally {
    $loud->stop();
}

/** What the log holds when the transport ended while its owner did something else: $end says how it ended. */
$loudEnded = static function (string $end) use ($loudStart, $loudSaid): array {
    $loud = $loudStart();
    try {
        $loud->send((string) json_encode(['write' => [['end', 100, 1000]], 'last' => 'the radio is gone', 'end' => $end]));
        usleep(400000);
        try {
            $until = microtime(true) + 10;
            while (microtime(true) < $until) {
                $loud->poll(0.02);
            }
        } catch (TransportFailed) {
            // It ended, as it was asked to.
        }
    } finally {
        $loud->stop();
    }

    return $loudSaid();
};
$loudWhole = [...$loudNumbered('end', 65), 'transport loud: the radio is gone', 'transport loud: transport_down: the process ended', $loudDropped(35000)];
$check($loudEnded('closed') === $loudWhole, 'a transport that ends within the minute is read to its end: its last words, without a line end, and then what was dropped');
if (PHP_OS_FAMILY === 'Windows') {
    echo "  skip  Windows drops what a process left unread in a socket as it ends, so one that closed nothing is tried elsewhere\n";
} else {
    $check($loudEnded('left') === $loudWhole, 'and so is one that closed nothing itself');
}
foreach ((array) glob($loudRoot . DIRECTORY_SEPARATOR . '*') as $file) {
    @unlink((string) $file);
}
@rmdir($loudRoot);
