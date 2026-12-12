<?php

declare(strict_types=1);

/*
 * A poke on the local network against knock_vectors.json, the file aamio-python's tests/test_knock_vectors.py and the
 * Node runtime are tested against as well.
 *
 * What make writes from its arguments, byte for byte, and what read makes of a datagram, or why it is no knock: the
 * same in all three runtimes, since a knock made by one is heard by another. The file is made from the reference in
 * aamio-python and copied here as it is; a change to any of this is a change to the file, and this edition follows it.
 *
 * Included by tests/run.php, with $check in scope.
 */

use Aamio\Keys;
use Aamio\Knock;
use Aamio\NotAKnock;

echo "a poke on the local network: the shared vectors\n";

(static function () use ($check): void {
    // As it is in the repository: a checkout on Windows may give each line a carriage return, which is not the file's.
    $asWritten = static fn (string $text): string => str_replace("\r\n", "\n", $text);
    $raw = $asWritten((string) file_get_contents(__DIR__ . '/knock_vectors.json'));
    $vectors = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $python = dirname(__DIR__, 2) . '/aamio-python/tests/knock_vectors.json';
    $check(!is_file($python) || $asWritten((string) file_get_contents($python)) === $raw, 'the knock vectors are the file in aamio-python, byte for byte');
    $knocker = Keys::fromSeedHex($vectors['seed_hex']);
    $check([Knock::MAGIC, bin2hex(Knock::SIGNING_PREFIX), Knock::MAX_BYTES, Knock::FIELDS] === [$vectors['magic'], $vectors['signing_prefix_hex'], $vectors['max_bytes'], $vectors['fields']]
        && [Knock::TTL_MIN, Knock::TTL_MAX, Knock::TTL_DEFAULT, Knock::TITLE_MOST, Knock::TEXT_MOST, Knock::MADE_MOST, Knock::SKEW]
            === [$vectors['ttl_min'], $vectors['ttl_max'], $vectors['ttl_default'], $vectors['title_most'], $vectors['text_most'], $vectors['made_most'], $vectors['skew']]
        && $knocker->public === $vectors['public_key'], 'the numbers and the key are the ones the file names');

    // One line for a section: every case of it, and the ones that differ by what they are about.
    $section = static function (string $label, array $cases, int $least, callable $wrong) use ($check): void {
        $differ = [];
        foreach ($cases as $case) {
            try {
                $why = $wrong($case);
            } catch (\Throwable $error) {
                $why = get_class($error) . ': ' . $error->getMessage();
            }
            if ($why !== null) {
                $differ[] = ($case['about'] ?? json_encode($case['text'] ?? null)) . ' (' . $why . ')';
            }
        }
        $check($differ === [] && count($cases) >= $least, $label . ', ' . count($cases) . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));
    };
    $reason = static function (callable $action): ?string {
        try {
            $action();
        } catch (NotAKnock $refused) {
            return $refused->reason;
        }
        return null;
    };
    $fields = ['id', 'key', 'card', 'reach', 'title', 'text', 'made_at', 'ttl', 'expire_at'];

    $section('make writes the same bytes from the same arguments, or says why not', $vectors['make'], 20, static function (array $case) use ($knocker, $reason, $fields): ?string {
        $args = $case['args'];
        $make = static fn () => Knock::make($knocker, $args['card'], $args['reach'], $args['title'], $args['text'], $args['made_at'], $args['ttl']);
        if (isset($case['refused'])) {
            $got = $reason($make);
            return $got === $case['refused'] ? null : 'said ' . var_export($got, true);
        }
        $data = $make();
        if (bin2hex($data) !== $case['datagram_hex']) {
            return 'other bytes: ' . substr(bin2hex($data), 0, 80);
        }
        $read = Knock::read($data);
        return $read === $case['read'] && array_keys($read) === $fields ? null : 'read otherwise';
    });

    $section('read makes the same of a datagram, or says why it is no knock', $vectors['read'], 50, static function (array $case) use ($reason, $fields): ?string {
        $data = (string) hex2bin($case['datagram_hex']);
        if (isset($case['refused'])) {
            $got = $reason(static fn () => Knock::read($data));
            return $got === $case['refused'] ? null : 'said ' . var_export($got, true);
        }
        $read = Knock::read($data);
        return $read === $case['read'] && array_keys($read) === $fields ? null : 'read ' . json_encode($read);
    });

    $section('a place on the local network is read as the reference reads it', $vectors['reach'], 20, static fn (array $case): ?string
        => Knock::reachOf($case['text']) === $case['reach'] ? null : 'read ' . var_export(Knock::reachOf($case['text']), true));
})();
