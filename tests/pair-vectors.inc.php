<?php

declare(strict_types=1);

/*
 * Pairing against pair_vectors.json, the file aamio-python's tests/test_pair_vectors.py and the Node runtime are
 * tested against as well.
 *
 * The commitment and the six digits, what each side makes of each step, what is offered, bound, shown and said, and
 * what a new partner's name is: the same from the same input in all three runtimes, since the two sides of a pairing
 * may run any two of them, and a home is read by whichever of them runs in it. The file is made from the reference in
 * aamio-python and copied here as it is; a change to any of this is a change to the file, and this edition follows it.
 *
 * Included by tests/run.php, with $check in scope.
 */

use Aamio\Pair;
use Aamio\Runtime;

echo "pairing: the shared vectors\n";

(static function () use ($check): void {
    // As it is in the repository: a checkout on Windows may give each line a carriage return, which is not the file's.
    $asWritten = static fn (string $text): string => str_replace("\r\n", "\n", $text);
    $raw = $asWritten((string) file_get_contents(__DIR__ . '/pair_vectors.json'));
    $vectors = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $python = dirname(__DIR__, 2) . '/aamio-python/tests/pair_vectors.json';
    $check(!is_file($python) || $asWritten((string) file_get_contents($python)) === $raw, 'the vectors are the file in aamio-python, byte for byte');
    $check([Pair::LABEL, Pair::VERSION, Pair::NUMBER_BYTES, Pair::VIA_MOST] === [$vectors['label'], $vectors['version'], $vectors['number_bytes'], $vectors['via_most']]
        && [$vectors['label'], $vectors['version'], $vectors['number_bytes'], $vectors['via_most']] === ['aamio-pair-v1', 1, 16, 8]
        && Pair::STEPS === $vectors['steps'] && Pair::STATES === $vectors['states'] && Pair::FIELDS === $vectors['fields'], 'the label, the numbers, the steps, the states and the fields are the ones the file names');
    $check(Pair::TEXT === $vectors['text'] && Pair::TOLD === $vectors['told'] && Pair::NOTED === $vectors['noted'] && Pair::OVER === $vectors['over']
        && Pair::OVER_OTHER === $vectors['over_other'] && Runtime::NEW_PARTNER_NAME === $vectors['new_name'], 'and the words are the file\'s, in the order they are written');
    $check(Pair::TOLD_WAITING === $vectors['told_waiting'] && Pair::YES === $vectors['yes'] && $vectors['yes'] === ['left', 'waiting', 'sending'], 'and what is said while this side\'s yes has not reached them');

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
                $differ[] = $case['about'] . ' (' . $why . ')';
            }
        }
        $check($differ === [] && count($cases) >= $least, $label . ', ' . count($cases) . ' cases' . ($differ === [] ? '' : ': ' . implode('; ', array_slice($differ, 0, 3))));
    };
    // The same value, written the same: its fields in the same order. An object with nothing in it and a list with nothing in it are one array here.
    $written = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $differs = static fn (mixed $made, mixed $expected): ?string => $made === $expected ? null : 'made ' . $written($made) . ', and the file has ' . $written($expected);

    $section('the commitment, as every runtime and a device by hand make it', $vectors['commitment'], 7, static function (array $case): ?string {
        $made = Pair::commitment($case['id'], $case['key_a'], $case['key_b'], $case['number_a']);
        $byHand = '["aamio-pair-v1","commit","' . $case['id'] . '","' . $case['key_a'] . '","' . $case['key_b'] . '","' . $case['number_a'] . '"]';

        return $made === $case['commitment'] && $made === hash('sha256', $byHand) ? null : 'made ' . $made;
    });
    $section('the six digits, always six, from the first six bytes of the digest', $vectors['code'], 9, static function (array $case): ?string {
        $made = Pair::code($case['id'], $case['key_a'], $case['key_b'], $case['number_a'], $case['number_b']);
        $byHand = '["aamio-pair-v1","code","' . $case['id'] . '","' . $case['key_a'] . '","' . $case['key_b'] . '","' . $case['number_a'] . '","' . $case['number_b'] . '"]';
        $first = 0;
        foreach (str_split(substr(hash('sha256', $byHand, true), 0, 6)) as $byte) {
            $first = $first * 256 + ord($byte);
        }

        return $made === $case['code'] && preg_match('/^[0-9]{6}$/D', $made) === 1 && $made === str_pad((string) ($first % 1000000), 6, '0', STR_PAD_LEFT) ? null : 'made ' . $made;
    });
    $check(count(array_unique(array_column($vectors['code'], 'code'))) === count($vectors['code']) && count(array_unique(array_column($vectors['commitment'], 'commitment'))) === count($vectors['commitment']),
        'no two of the file\'s cases show the same digits, or lock the same commitment');
    $section('which of two keys stays when both started at once', $vectors['stays'], 9, static fn (array $case): ?string => Pair::stays($case['own'], $case['their']) === $case['stays']
        && Pair::stays($case['their'], $case['own']) === !$case['stays'] ? null : 'the other one stays');
    $section('what a number is', $vectors['number'], 13, static fn (array $case): ?string => Pair::isNumber($case['value']) === $case['fits'] ? null : 'the other way');
    $section('what the id of a contact that can pair is', $vectors['id'], 14, static fn (array $case): ?string => Pair::isId($case['value']) === $case['fits'] ? null : 'the other way');
    $section('the media of a yes', $vectors['media'], 17, static fn (array $case): ?string => $differs(Pair::media($case['value']), $case['media']));
    $section('a step as it is read out of a message, or why it is none', $vectors['read'], 34, static function (array $case) use ($differs): ?string {
        [$message, $why] = Pair::read($case['data']);

        return $differs([$message, $why], [$case['message'], $case['why']]);
    });
    // 1 and 1.0 are one number, and JSON as it is read by the other runtimes does not tell them apart: the file cannot hold the case.
    $check(Pair::read(json_decode('{"v": 1.0, "id": "abc", "step": "no"}', true)) === [['v' => 1, 'id' => 'abc', 'step' => 'no'], null]
        && Pair::read(['v' => 1.5, 'id' => 'abc', 'step' => 'no']) === [null, 'not_this_version'], 'a version written with a fraction is the same number, and one and a half is another');
    // An object with nothing in it is read as an object, as the other runtimes read it: it names no version.
    $check(Pair::read([]) === [null, 'not_this_version'], 'an object with nothing in it names no version');

    $section('this side starts', $vectors['start'], 2, static fn (array $case): ?string => $differs(Pair::start($case['id'], $case['own'], $case['their'], $case['number']), [$case['pair'], $case['message']]));
    $section('this side joins', $vectors['join'], 1, static fn (array $case): ?string => $differs(Pair::join($case['before'], $case['id'], $case['number']), [$case['pair'], $case['message']]));
    $section('this side shows its number', $vectors['reveal'], 1, static fn (array $case): ?string => $differs(Pair::reveal($case['before'], $case['id'], $case['own'], $case['their']), [$case['pair'], $case['message']]));
    $section('this owner says yes', $vectors['confirm'], 3, static fn (array $case): ?string => $differs(Pair::confirm($case['before'], $case['id'], $case['name'], $case['via']), [$case['pair'], $case['message']]));
    $section('this owner says no', $vectors['refuse'], 7, static fn (array $case): ?string => $differs(Pair::refuse($case['before'], $case['id']), [$case['pair'], $case['message']]));

    $seen = [];
    $section('what a step from the other side makes of a pairing, wherever it stands', $vectors['take'], 135, static function (array $case) use ($differs, $vectors, &$seen): ?string {
        [$after, $was, $changed] = Pair::take($case['pair'], $case['id'], $case['own'], $case['their'], $case['message']);
        $seen[$was] = true;
        $why = $differs([$after, $was], [$case['after'], $case['was']]);
        if ($why !== null) {
            return $why;
        }
        // What changes nothing gives the same pairing back, and says so: that is how the runtime knows there is nothing to write.
        if ($changed !== !in_array($was, ['same', 'unexpected', 'kept', 'over'], true) || (!$changed && $after !== $case['pair'])) {
            return 'whether it changed is not what the word says';
        }
        if (!array_key_exists($was, $vectors['told'])) {
            return 'a word there are no words for';
        }
        // A step from the other side never says this side's word.
        if ($after !== null && $after['said'] !== ($case['pair'] === null ? null : $case['pair']['said'])) {
            return 'it said this side\'s word';
        }

        return $after !== null && $after['state'] === 'agreed' && [$after['said'], $after['heard']] !== ['yes', 'yes'] ? 'agreed without both' : null;
    });
    ksort($seen);
    $told = $vectors['told'];
    ksort($told);
    $check(array_keys($seen) === array_keys($told), 'every word there is for a step is in the file');

    $section('whether what is kept can be gone on with', $vectors['is_pair'], 41, static fn (array $case): ?string => Pair::isPair($case['pair']) === $case['fits'] ? null : 'the other way');
    $section('the pairing a contact holds', $vectors['of'], 9, static fn (array $case): ?string => $differs(Pair::of($case['record']), $case['pair'])
        ?? ($case['pair'] !== null && !Pair::isPair(Pair::of($case['record'])) ? 'what it gave cannot be gone on with' : null));
    $section('what is due', $vectors['next'], 16, static fn (array $case): ?string => Pair::next($case['pair']) === $case['next'] ? null : 'it says ' . Pair::next($case['pair']));
    $section('the step written down, made again', $vectors['message'], 86, static fn (array $case): ?string => $differs(Pair::message($case['pair'], $case['id']), $case['message']));
    $section('what each side offers to bind', $vectors['offer'], 16, static fn (array $case): ?string => $differs(Pair::offer($case['role'], $case['card_via'], $case['here']), $case['offer']));
    $section('what both bind', $vectors['chosen'], 9, static function (array $case): ?string {
        $other = $case['role'] === 'knocker' ? 'answerer' : 'knocker';
        $made = Pair::chosen($case['role'], $case['via'], $case['their_via']);

        return $made === $case['chosen'] && Pair::chosen($other, $case['their_via'], $case['via']) === $case['chosen'] ? null : 'made ' . var_export($made, true);
    });
    $section('a pairing as its owner is shown it', $vectors['view'], 20, static function (array $case) use ($differs): ?string {
        $shown = Pair::view($case['pair']);
        $why = $differs($shown, $case['view']);
        if ($why !== null || $shown === null) {
            return $why;
        }

        return ($shown['code'] !== null) === in_array($shown['state'], ['code', 'agreed'], true) ? null : 'the digits are shown when they are not to be compared';
    });
    $section('what is said of where a pairing stands', $vectors['said'], 20, static fn (array $case): ?string => Pair::said($case['id'], $case['view'], $case['yes'] ?? 'left') === $case['said'] ? null : 'it says: ' . Pair::said($case['id'], $case['view'], $case['yes'] ?? 'left'));
    $section('a step as one value, for finding its send again', $vectors['digest'], 7, static fn (array $case): ?string => Pair::stepDigest($case['message']) === $case['digest']
        && $case['digest'] === hash('sha256', json_encode($case['message'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ? null : 'made ' . Pair::stepDigest($case['message']));
    $wrong = [];
    foreach ($vectors['told'] as $taken => $words) {
        if (Pair::told($taken, 'abc') !== str_replace('%(id)s', 'abc', $words) || str_contains(Pair::told($taken, 'abc'), '%(')) {
            $wrong[] = $taken;
        }
    }
    $check($wrong === [], 'what a step was, in words, names the contact it was a step of', implode(', ', $wrong));
    $section('a new partner\'s name: 32 letters, digits, dots, dashes and underscores, a letter or a digit first', $vectors['name'], 28,
        static fn (array $case): ?string => Runtime::isNewPartnerName($case['name']) === $case['fits'] ? null : 'the other way');
    $check(!Runtime::isNewPartnerName(7) && !Runtime::isNewPartnerName(null) && !Runtime::isNewPartnerName(['ola']) && !Runtime::isNewPartnerName("ola\xff"), 'and what is no text, or no UTF-8, is no name');
})();
