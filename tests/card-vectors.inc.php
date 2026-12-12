<?php

declare(strict_types=1);

/*
 * The card of earshot and qrcast against card_vectors.json, the file aamio-python and aamio-js are tested against as
 * well: tests/card_vectors.json in aamio-python, made from the reference there.
 *
 * A card heard and a card seen are one thing: the same text from the same input, and the same reading of the same text,
 * in both add-ons and all three runtimes. A change to the card is a change to that file, and this copy follows it.
 *
 * A signed card, format 1, is held to the proof section the same way: check gives each card and proof the status the
 * section says, in both add-ons, and the seed there signs each card marked reissue into exactly its proof.
 *
 * Included by tests/run.php, with $check in scope.
 */

require_once dirname(__DIR__) . '/addons/discovery/autoload.php';
require_once dirname(__DIR__) . '/addons/earshot/autoload.php';
require_once dirname(__DIR__) . '/addons/qrcast/autoload.php';

echo "the card: the shared vectors\n";

(static function () use ($check): void {
    $vectors = json_decode((string) file_get_contents(__DIR__ . '/card_vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    // A card heard on the local network is the same card as well (aamio-discovery, from 0.4.0).
    $cards = [
        'discovery' => [\Aamio\Discovery\Card::class, \Aamio\Discovery\Refused::class, \Aamio\Discovery\NotUnderstood::class],
        'earshot' => [\Aamio\Earshot\Card::class, \Aamio\Earshot\Refused::class, \Aamio\Earshot\NotUnderstood::class],
        'qrcast' => [\Aamio\Qrcast\Card::class, \Aamio\Qrcast\Refused::class, \Aamio\Qrcast\NotUnderstood::class],
    ];
    $python = dirname(__DIR__, 2) . '/aamio-python/tests/card_vectors.json';
    $check(!is_file($python) || file_get_contents($python) === file_get_contents(__DIR__ . '/card_vectors.json'), 'the vectors are the file in aamio-python, byte for byte');
    foreach ($cards as $module => [$card, $refusal, $why]) {
        $wrong = [];
        foreach ($vectors['make'] as $case) {
            try {
                $text = $card::make($case['address'], $case['name'], $case['expires'], $case['via'], $case['key']);
                $ok = isset($case['card']) && $text === $case['card'] && strlen($text) === $case['bytes'] && $case['bytes'] <= $vectors['max_bytes'];
            } catch (\Throwable $error) {
                $ok = isset($case['refused']) && $error instanceof $refusal && $error->reason === $case['refused'];
            }
            if (!$ok) {
                $wrong[] = $case['about'];
            }
        }
        $check($wrong === [], $module . ': make gives each card, or refuses it for the reason, as the vectors say (' . count($vectors['make']) . ' cases)', implode('; ', $wrong));
        $wrong = [];
        foreach ($vectors['read'] as $case) {
            try {
                $got = $card::read($case['text']);
                $ok = isset($case['card']) && $got === $case['card'];
            } catch (\Throwable $error) {
                $ok = isset($case['not_understood']) && $error instanceof $why && $error->reason === $case['not_understood'];
            }
            if (!$ok) {
                $wrong[] = $case['about'];
            }
        }
        $check($wrong === [], $module . ': read gives each card, or does not understand it for the reason, as the vectors say (' . count($vectors['read']) . ' cases)', implode('; ', $wrong));
    }
    $made = array_column(array_filter($vectors['make'], static fn (array $case): bool => isset($case['card'])), 'card');
    $refused = array_unique(array_column(array_filter($vectors['make'], static fn (array $case): bool => isset($case['refused'])), 'refused'));
    $check(array_filter($made, static fn (string $text): bool => str_contains($text, 'v=bt:00:00:5E:00:53:01')) !== []
        && array_filter($made, static fn (string $text): bool => str_contains($text, 'v=lan:192.168.2.22:47474,internet')) !== []
        && array_diff(['invalid_via', 'key_needed', 'card_too_long', 'invalid_key', 'a_key_not_a_public_key'], $refused) === []
        && max(array_column(array_filter($vectors['make'], static fn (array $case): bool => isset($case['card'])), 'bytes')) === $vectors['max_bytes'] && $vectors['max_bytes'] === 128,
        'the vectors cover where a medium is reached, both ways, every refusal, and the longest card');
})();

echo "the card: signed cards, format 1\n";

(static function () use ($check): void {
    $proof = json_decode((string) file_get_contents(__DIR__ . '/card_vectors.json'), true, 512, JSON_THROW_ON_ERROR)['proof'];
    $cases = $proof['cases'];
    foreach (['earshot' => \Aamio\Earshot\Card::class, 'qrcast' => \Aamio\Qrcast\Card::class] as $module => $card) {
        $wrong = [];
        foreach ($cases as $case) {
            $status = $card::check($case['card'], $case['proof'], $case['now']);
            if ($status !== $case['status']) {
                $wrong[] = $case['id'] . ' gave ' . $status;
            }
        }
        $check($wrong === [], $module . ': check gives each card and proof the status the vectors say (' . count($cases) . ' cases)', implode('; ', $wrong));
        $check($card::SIGNING_INPUT === hex2bin($proof['signing_prefix_hex']) && $card::PROOF_PREFIX === $proof['proof_prefix']
            && $card::PROOF_BYTES === $proof['proof_bytes'] && $proof['proof_bytes'] === strlen($card::PROOF_PREFIX) + 86,
            $module . ': the format is the one the vectors name: what is signed, the start of a proof and its length');
        $proofs = array_filter(array_column($cases, 'proof'), static fn (mixed $given): bool => is_string($given) && $given !== '');
        $asCards = array_column(array_values(array_filter($cases, static fn (array $case): bool => $card::isProof($case['card']))), 'id');
        // A proof given where the card goes is told apart as one, and is no card.
        $check($proofs !== [] && array_filter($proofs, static fn (string $given): bool => !$card::isProof($given)) === [] && $asCards === ['proof_is_not_a_card'],
            $module . ': every proof is told apart as one, and among the cards only the proof given as a card', json_encode($asCards));
        $groups = [];
        foreach ($cases as $case) {
            if ($case['legacy_group'] !== null) {
                $groups[$case['legacy_group']][$case['card']] = true;
            }
        }
        $same = $groups !== [] && array_filter($groups, static fn (array $texts): bool => count($texts) !== 1) === [];
        foreach ($groups as $texts) {
            $same = $same && ($card::read((string) array_key_first($texts))['key'] ?? null) === $proof['public_key'];
        }
        $check($same, $module . ': a card reads the same whatever proof came beside it: a group is one card with several proofs');
    }
    $pair = sodium_crypto_sign_seed_keypair((string) hex2bin($proof['seed_hex']));
    $public = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($pair)), '+/', '-_'), '=');
    $again = array_values(array_filter($cases, static fn (array $case): bool => $case['reissue'] === true));
    $wrong = [];
    foreach ($again as $case) {
        $signed = sodium_crypto_sign_detached(hex2bin($proof['signing_prefix_hex']) . $case['card'], sodium_crypto_sign_secretkey($pair));
        if ($proof['proof_prefix'] . rtrim(strtr(base64_encode($signed), '+/', '-_'), '=') !== $case['proof']) {
            $wrong[] = $case['id'];
        }
    }
    $check($public === $proof['public_key'] && count($again) >= 5 && $wrong === [], 'the seed signs each card marked reissue into exactly its proof (' . count($again) . ' cases)', implode('; ', $wrong));
    $statuses = array_unique(array_column($cases, 'status'));
    sort($statuses);
    $ids = array_column($cases, 'id');
    $check($statuses === ['expired', 'invalid_card', 'invalid_proof', 'unverified', 'verified']
        && array_diff(['s_plus_l', 's_plus_8l', 'small_order_key_universal', 'small_order_key_sign_bit', 'noncanonical_key_p_plus_1', 'key_off_curve', 'small_order_r', 'present_empty', 'at_expiry', 'exact_128_bytes', '129_bytes'], $ids) === [],
        'the proof vectors hold every status and the encodings libraries differ on');
})();
