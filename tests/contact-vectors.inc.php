<?php

declare(strict_types=1);

/*
 * The contact against contact_vectors.json, the file aamio-python's tests/test_contact_vectors.py and the Node runtime
 * are tested against as well, and the core's reading of a card against card_vectors.json, which the add-ons are held
 * to.
 *
 * The record a home writes when a poke is sent or first answered, the seconds it has left, which answer fits it, how
 * it is shown, and what a poke sent with a card goes by: the same from the same input in all three runtimes, since a
 * home is read by whichever of them runs in it. The file is made from the reference in aamio-python and copied here as
 * it is; a change to any of this is a change to the file, and this edition follows it.
 *
 * Included by tests/run.php, with $check in scope.
 */

use Aamio\CardNotUnderstood;
use Aamio\Cards;
use Aamio\Coded;
use Aamio\Contact;

echo "the contact: the shared vectors\n";

(static function () use ($check): void {
    // As it is in the repository: a checkout on Windows may give each line a carriage return, which is not the file's.
    $asWritten = static fn (string $text): string => str_replace("\r\n", "\n", $text);
    $raw = $asWritten((string) file_get_contents(__DIR__ . '/contact_vectors.json'));
    $vectors = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $python = dirname(__DIR__, 2) . '/aamio-python/tests/contact_vectors.json';
    $check(!is_file($python) || $asWritten((string) file_get_contents($python)) === $raw, 'the vectors are the file in aamio-python, byte for byte');
    $check([Contact::CONTACT_TTL, Contact::CONTACTS_MOST, Contact::CONTACT_SLACK] === [$vectors['ttl'], $vectors['most'], $vectors['slack']] && [$vectors['ttl'], $vectors['most'], $vectors['slack']] === [3600, 8, 60]
        && Contact::CONTACT_ROLES === $vectors['roles'] && Contact::CONTACT_FIELDS === $vectors['fields'], 'the numbers, the roles and the fields are the ones the file names');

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
    // The same value: a number is the same whether PHP holds it whole or with a fraction, and nothing else is loose.
    $same = static function (mixed $a, mixed $b) use (&$same): bool {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return abs($a - $b) < 1e-9;
        }
        if (is_array($a) && is_array($b)) {
            if (array_keys($a) !== array_keys($b)) {
                return false;
            }
            foreach ($a as $name => $one) {
                if (!$same($one, $b[$name])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    };

    $section('the record of a contact, its fields in the order every runtime writes them', $vectors['record'], 8, static function (array $case) use ($same, $vectors): ?string {
        $args = $case['args'];
        $who = array_diff_key($args, array_flip(['post_id', 'role', 'wall', 'steady', 'boot']));
        $made = Contact::contactRecord($args['post_id'], $args['role'], $args['wall'], $args['steady'], $args['boot'], $who);
        if (!$same($made, $case['record'])) {
            return json_encode($made);
        }
        if (array_keys($made) !== $vectors['fields'] || !is_int($made['made_at']) || !is_int($made['ttl']) || $made['ttl'] < 1 || $made['ttl'] > $vectors['ttl']) {
            return 'its fields or their kinds';
        }

        return $same(json_decode((string) json_encode($made), true), $case['record']) ? null : 'written otherwise';
    });

    $section('the seconds a contact has left, and none when it is over or cannot be told', $vectors['left'], 36, static function (array $case) use ($same): ?string {
        $record = $case['record'];
        $left = Contact::contactLeft($record, $case['wall'], $case['steady'], $case['boot']);
        if (!$same($left, $case['left'])) {
            return json_encode($left);
        }

        return $record === $case['record'] ? null : 'asking changed the record';
    });

    $over = [];
    foreach ($vectors['left'] as $case) {
        foreach ([-86400, -1, 0, 59, 3599, 86400] as $moved) {
            $left = Contact::contactLeft($case['record'], $case['wall'], $case['steady'] + $moved, $case['boot']);
            if (!($left >= 0 && $left <= $vectors['ttl'])) {
                $over[] = $case['about'];
            }
        }
    }
    $first = $vectors['left'][0];
    foreach ([NAN, INF, -INF, '5000', null, true] as $odd) {
        if (Contact::contactLeft($first['record'], $first['wall'], $odd, $first['boot']) !== 0 || Contact::contactLeft($first['record'], $odd, $first['steady'], $first['boot']) !== 0) {
            $over[] = 'a clock that is ' . var_export($odd, true);
        }
    }
    $check($over === [], 'a contact never has more than its time left, whatever the clocks say', implode('; ', array_slice($over, 0, 3)));

    $section('which answer fits the contact of the one who knocked', $vectors['fits'], 15, static function (array $case): ?string {
        $why = Contact::contactFits($case['record'], $case['key']);

        return $why === $case['why_not'] ? null : json_encode($why);
    });

    $section('a contact as its owner is shown it', $vectors['summary'], 9, static function (array $case) use ($same): ?string {
        $shown = Contact::contactSummary($case['record'], $case['left']);
        if ($shown !== $case['summary']) {
            return json_encode($shown);
        }

        return array_keys($shown) === ['id', 'role', 'state', 'hash_prefix', 'key', 'w', 'lan', 'via', 'card', 'ends_in'] && is_int($shown['ends_in']) && $shown['ends_in'] >= 1 ? null : 'its fields or their kinds';
    });

    $section('what a poke sent with a card goes by, or why the card is not knocked on', $vectors['knock'], 41, static function (array $case): ?string {
        try {
            $got = ['knock' => Contact::cardKnock($case['card'], $case['proof'], $case['now'], $case['own_key'])];
        } catch (\Throwable $error) {
            if (!$error instanceof Coded) {
                throw $error;
            }
            $got = ['refused' => $error->errorCode(), 'message' => $error->getMessage()];
        }
        $expected = array_key_exists('knock', $case) ? ['knock' => $case['knock']] : ['refused' => $case['refused'], 'message' => $case['message']];

        return $got === $expected ? null : json_encode($got);
    });
    $cards = json_decode((string) file_get_contents(__DIR__ . '/card_vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    $verified = array_column(array_filter($cards['proof']['cases'], static fn (array $one): bool => $one['status'] === 'verified'), 'id');
    $knocked = array_column(array_filter($vectors['knock'], static fn (array $one): bool => array_key_exists('knock', $one)), 'about');
    $refused = array_values(array_unique(array_column(array_filter($vectors['knock'], static fn (array $one): bool => array_key_exists('refused', $one)), 'refused')));
    sort($verified);
    sort($knocked);
    sort($refused);
    $check($knocked === $verified && $refused === ['card_expired', 'card_invalid_proof', 'card_unverified', 'invalid_card', 'invalid_poke'], 'only a card that is verified is knocked on, and each of the five refusals is in the file');

    // The core reads a card too, for poke send --card: by the same rules, held to the same file as the add-ons.
    $differ = [];
    foreach ($cards['read'] as $case) {
        try {
            $got = ['done' => Cards::read($case['text'])];
        } catch (CardNotUnderstood $error) {
            $got = ['not_understood' => $error->reason];
        }
        if ($got !== (array_key_exists('card', $case) ? ['done' => $case['card']] : ['not_understood' => $case['not_understood']])) {
            $differ[] = $case['about'];
        }
    }
    $check($differ === [] && count($cards['read']) >= 19, 'the core reads a card as the add-ons do, ' . count($cards['read']) . ' cases', implode('; ', array_slice($differ, 0, 3)));
    $differ = [];
    foreach ($cards['proof']['cases'] as $case) {
        if (Cards::check($case['card'], $case['proof'], $case['now']) !== $case['status']) {
            $differ[] = $case['id'];
        }
    }
    $check($differ === [] && count($cards['proof']['cases']) >= 40, 'the core checks a card and its proof as the add-ons do, ' . count($cards['proof']['cases']) . ' cases', implode('; ', array_slice($differ, 0, 3)));
    $proofs = array_column(array_filter($cards['proof']['cases'], static fn (array $one): bool => Cards::isProof($one['card'])), 'id');
    $check(bin2hex(Cards::SIGNING_INPUT) === $cards['proof']['signing_prefix_hex'] && Cards::PROOF_PREFIX === $cards['proof']['proof_prefix'] && Cards::PROOF_BYTES === $cards['proof']['proof_bytes']
        && Cards::MAX_BYTES === $cards['max_bytes'] && $proofs === ['proof_is_not_a_card'] && [Cards::isProof(null), Cards::isProof(''), Cards::isProof('aamio:scope/k7rq2m4xw5tbz3yd6ena')] === [false, false, false],
        'the core names the format the vectors name, and tells a proof from a card');
})();
