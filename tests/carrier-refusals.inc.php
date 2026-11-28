<?php

declare(strict_types=1);

/*
 * What a carrier refuses is said where the user sees it, and answered over the
 * medium only as contract 3, A7.1 says. Until 22 November 2026 every refusal
 * went into a list that only tests read, also a message refused because the
 * session it came in had expired with a restart, so that it was not stored
 * (A6.8). A refusal from a verified sender is said once for each partner,
 * session and code, one in an expired session goes to attention, and what was
 * turned away before a sender was known is counted and said at most once a
 * minute. From 28 November 2026 a message in a session that expired for good
 * gets a receipt of kind 3, and one in a session not known here a receipt of
 * kind 4; the sender closes its own session at the first of them. And an ask
 * from a partner whose last session is young is taken as a restart there.
 * Included from carry.inc.php, after the scenarios.
 */

use Aamio\Carrier;
use Aamio\Carry;
use Aamio\CarryState;
use Aamio\Codec;
use Aamio\Runtime;
use Aamio\TransportProcess;

echo "carry: refusals said\n";
$refusalProfile = CarryState::profile('sealed');
$refusalNow = 1794700000;
$refusalClock = new class () {
    public float $now = 1000.0;

    public function __invoke(): float
    {
        return $this->now;
    }
};
$receiverOf = static function (CarryState $state) use ($carryPk, $refusalProfile, $refusalNow, $refusalClock): array {
    $process = new TransportProcess('stub', '0.1.0', ['stub'], null, []);
    $process->properties = ['max_frame_up' => 4096, 'max_frame_down' => 4096];
    $lines = new \ArrayObject();
    $notes = new \ArrayObject();
    $carrier = new Carrier($state, $process, $refusalProfile, [$carryPk('A')], clock: $refusalClock, wall: static fn (): int => $refusalNow,
        nameOf: static fn (string $pk): string => $pk === $carryPk('A') ? 'alice' : substr(bin2hex($pk), 0, 8),
        log: static function (string $line) use ($lines): void {
            $lines[] = $line;
        },
        attention: static function (string $state, string $text) use ($notes): void {
            $notes[] = [$state, $text];
        });

    return [$carrier, $lines, $notes];
};
// Frames as if the transport had heard them, given to the carrier's own receiving side.
$hear = static function (Carrier $carrier, string ...$frames): void {
    foreach ($frames as $frame) {
        (fn () => $this->received(null, $frame))->call($carrier);
    }
};
$whole = static fn (string $envelope): array => Carry::split($envelope, 4096);
$queued = static fn (Carrier $carrier): array => (fn () => $this->queue)->call($carrier);
$askedAndChallenged = static function () use ($carryKeys, $carryPk, $refusalProfile, $refusalNow): array {
    $atA = new CarryState($carryKeys('A'));
    $atB = new CarryState($carryKeys('B'));
    [$session, $ask] = $atA->ask($carryPk('B'), $refusalProfile, 0.0);
    [, $challenge] = $atB->deliver($ask, [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
    [, $opening] = $atA->deliver($challenge, [$carryPk('B')], $refusalProfile, 0.0, $refusalNow);

    return [$atA, $atB, $session, $opening];
};

$answersOf = static fn (Carrier $carrier): array => array_map(static fn (array $item): string => Carry::reassemble($item[0]), $queued($carrier));

// A message in a session that expired with a restart: said in attention once, and answered with a receipt of kind 3.
[$atA, $atB, $session, $opening] = $askedAndChallenged();
$openedFirst = $atB->deliver($opening, [$carryPk('A')], $refusalProfile, 0.0, $refusalNow)[0] === 'accepted';
$atB->restart();
[$carrier, $lines, $notes] = $receiverOf($atB);
$envelope = $atA->send($carryPk('B'), $session, 'hei', $refusalProfile);
$hear($carrier, ...$whole($envelope));
$first = (array) $notes;
$said = $first[0][1] ?? '';
$answers = $answersOf($carrier);
$check($openedFirst && $carrier->refused === ['carry_session_expired'] && array_column($first, 0) === ['session_expired']
    && str_contains($said, 'alice') && str_contains($said, 'not stored') && str_contains($said, 'sent again') && str_contains($said, 'A6.8')
    && str_contains($said, 'queued to go back') && $carrier->inbox() === [] && count($answers) === 1
    && Carry::read($answers[0], $carryKeys('A'), [$carryPk('B')])['content'] === Carry::receiptBody(Carry::NOT_STORED, $session, 1, $envelope),
    'a message in a session that expired with a restart goes to attention, and a receipt of kind 3 goes back, and nothing else');
$hear($carrier, ...$whole($envelope));
$secondMessage = $atA->send($carryPk('B'), $session, 'igjen', $refusalProfile);
$hear($carrier, ...$whole($secondMessage));
$answers = $answersOf($carrier);
$check($carrier->refused === array_fill(0, 3, 'carry_session_expired') && count($notes) === 1 && count($answers) === 3 && $answers[1] === $answers[0]
    && Carry::read($answers[2], $carryKeys('A'), [$carryPk('B')])['content'] === Carry::receiptBody(Carry::NOT_STORED, $session, 2, $secondMessage),
    'a copy, and another message in the same session, are not said again, and each gets its receipt of kind 3, a copy the same bytes');
$markOne = CarryState::mark($carryPk('B'), $session, 1);
$takenOnce = $atA->deliver($answers[0], [$carryPk('B')], $refusalProfile, 1.0, $refusalNow)[0] === 'accepted';
$check($takenOnce && $atA->outcome($markOne) === 'unknown' && $atA->outcome(CarryState::mark($carryPk('B'), $session, 2)) === 'waiting'
    && !$atA->sendable($carryPk('B'), $session) && $atA->deliver($answers[0], [$carryPk('B')], $refusalProfile, 2.0, $refusalNow)[0] === 'accepted',
    'at the sender kind 3 ends its own message and closes the session, and the same receipt again changes nothing');

// Only the two final reasons get kind 3 (A6.6 point 4): a profile set back takes the same bytes again.
[$atA, $atB, $session, $opening] = $askedAndChallenged();
$atB->deliver($opening, [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
$shorter = CarryState::profile('sealed', true, false, 100);
$envelope = $atA->send($carryPk('B'), $session, 'hei', $refusalProfile);
$shorterAnswers = null;
try {
    $atB->deliver($envelope, [$carryPk('A')], $shorter, 200.0, $refusalNow);
} catch (\Aamio\CarryRefused $refused) {
    $shorterAnswers = $refused->carryCode === 'carry_session_expired' ? $refused->answers : null;
}
$setBack = $atB->deliver($envelope, [$carryPk('A')], $refusalProfile, 201.0, $refusalNow)[0] === 'accepted';
$ownAnswers = null;
try {
    $atB->deliver($atA->send($carryPk('B'), $session, 'sent', $refusalProfile), [$carryPk('A')], $refusalProfile, 601.0, $refusalNow);
} catch (\Aamio\CarryRefused $refused) {
    $ownAnswers = $refused->carryCode === 'carry_session_expired' ? $refused->answers : null;
}
$check($shorterAnswers === [] && $setBack && is_array($ownAnswers) && count($ownAnswers) === 1 && $ownAnswers[0][0] === $carryPk('A'),
    'a profile shorter now refuses and answers nothing, since set back it takes the same bytes; past the session\'s own lifetime, kind 3');

// Another refusal from a known partner: logged once, with its kind and code.
[, $atB, , $opening] = $askedAndChallenged();
$atB->restart();
[$carrier, $lines, $notes] = $receiverOf($atB);
$hear($carrier, ...$whole($opening));
$hear($carrier, ...$whole($opening));
$said = array_values(array_filter((array) $lines, static fn (string $line): bool => str_contains($line, 'carry_nonce_unknown')));
$check($carrier->refused === ['carry_nonce_unknown', 'carry_nonce_unknown'] && count($said) === 1
    && str_contains($said[0], 'an open from alice') && str_contains($said[0], 'nothing went back over the medium') && str_contains($said[0], 'transport stub')
    && count($notes) === 0 && $queued($carrier) === [],
    'another refusal from a known partner is logged once, with its kind and code');

// Turned away before a sender was known: counted, and said at most once a minute.
$stranger = new CarryState($carryKeys('C'));
[$carrier, $lines, $notes] = $receiverOf(new CarryState($carryKeys('B')));
$unverifiedSaid = static fn (): array => array_values(array_filter((array) $lines, static fn (string $line): bool => str_contains($line, 'before a sender was known')));
$hear($carrier, ...$whole($stranger->ask($carryPk('B'), $refusalProfile, 0.0)[1]));
$once = $unverifiedSaid() === ['transport stub: turned away before a sender was known, said at most once a minute: carry_unknown_sender 1'];
for ($n = 0; $n < 3; $n++) {
    $hear($carrier, ...$whole($stranger->ask($carryPk('B'), $refusalProfile, 0.0)[1]));
}
$hear($carrier, 'x');
$heldBack = count($unverifiedSaid()) === 1;
$refusalClock->now += 61;
(fn () => $this->sayUnverified())->call($carrier);
$later = $unverifiedSaid();
(fn () => $this->sayUnverified())->call($carrier);
$check($once && $heldBack && count($later) === 2
    && $later[1] === 'transport stub: turned away before a sender was known, said at most once a minute: carry_unknown_sender 3, frame_bad_length 1'
    && count($unverifiedSaid()) === 2 && count($notes) === 0 && !str_contains(implode(' ', (array) $lines), 'alice'),
    'what was turned away before a sender was known is counted and said at most once a minute');

// The list of codes keeps only the newest.
[$carrier, $lines] = $receiverOf(new CarryState($carryKeys('B')));
$hear($carrier, ...array_fill(0, Carrier::REFUSALS_KEPT + 5, 'x'));
$check($carrier->refused === array_fill(0, Carrier::REFUSALS_KEPT, 'frame_bad_length')
    && count(array_filter((array) $lines, static fn (string $line): bool => str_contains($line, 'before a sender was known'))) === 1,
    'the list of refusal codes keeps only the newest, as a long aamio serve kept every code for as long as it ran');

// alice, then carol, then alice in her other session: alice's text waited there already, and it replaced what waited, so
// carol's was gone before anyone read it (the review of 23 November 2026). Through the coupling the transport service
// gives its carriers, into the runtime's attention, where a read takes it once.
$abaHome = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-refusals-' . bin2hex(random_bytes(6));
$abaLines = new \ArrayObject();
$abaRuntime = new Runtime($abaHome, 'http://127.0.0.1:9', null, true, static function (string $line) use ($abaLines): void {
    $abaLines[] = $line;
});
try {
    $abaRuntime->partnerAdd('alice', $carryKeys('A')->public);
    $abaRuntime->partnerAdd('carol', $carryKeys('C')->public);
    $abaKnown = [$carryPk('A'), $carryPk('C')];
    $abaB = new CarryState($carryKeys('B'));
    $abaOpened = static function (CarryState $sender) use ($abaB, $abaKnown, $carryPk, $refusalProfile, $refusalNow): string {
        [$session, $ask] = $sender->ask($carryPk('B'), $refusalProfile, 0.0);
        [, $challenge] = $abaB->deliver($ask, $abaKnown, $refusalProfile, 0.0, $refusalNow);
        [, $opening] = $sender->deliver($challenge, [$carryPk('B')], $refusalProfile, 0.0, $refusalNow);
        if ($abaB->deliver($opening, $abaKnown, $refusalProfile, 0.0, $refusalNow)[0] !== 'accepted') {
            throw new \RuntimeException('the open was not taken');
        }

        return $session;
    };
    $abaA = new CarryState($carryKeys('A'));
    $abaC = new CarryState($carryKeys('C'));
    [$abaFirst, $abaSecond, $abaCarols] = [$abaOpened($abaA), $abaOpened($abaA), $abaOpened($abaC)];
    $abaB->restart();
    $abaWire = new TransportProcess('stub', '0.1.0', ['stub'], null, []);
    $abaWire->properties = ['max_frame_up' => 4096, 'max_frame_down' => 4096];
    $abaCarrier = new Carrier($abaB, $abaWire, $refusalProfile, $abaKnown, clock: $refusalClock, wall: static fn (): int => $refusalNow,
        nameOf: static fn (string $pk): string => $abaRuntime->partnerByKey(Codec::b64url($pk))['name'] ?? '?',
        log: static function (string $line) use ($abaLines): void {
            $abaLines[] = $line;
        },
        attention: $abaRuntime->transportService()->attentionFor('stub'));
    $hear($abaCarrier, ...$whole($abaA->send($carryPk('B'), $abaFirst, '1', $refusalProfile)));
    $hear($abaCarrier, ...$whole($abaC->send($carryPk('B'), $abaCarols, '2', $refusalProfile)));
    $hear($abaCarrier, ...$whole($abaA->send($carryPk('B'), $abaSecond, '3', $refusalProfile)));
    $abaTaken = $abaRuntime->attentionTaken();
    $abaSaid = $abaTaken[0]['what'] ?? '';
    $abaLast = (string) ($abaLines[count($abaLines) - 1] ?? '');
    $abaThenEmpty = $abaRuntime->attentionTaken() === [];
    $abaThird = $abaOpened($abaA);
    $abaB->restart();
    $hear($abaCarrier, ...$whole($abaA->send($carryPk('B'), $abaThird, '4', $refusalProfile)));
    $abaAgain = $abaRuntime->attentionTaken();
    $check($abaCarrier->refused === array_fill(0, 4, 'carry_session_expired') && count($abaTaken) === 1
        && $abaTaken[0]['channel'] === 'stub' && $abaTaken[0]['state'] === 'session_expired'
        && substr_count($abaSaid, 'a message from alice') === 1 && substr_count($abaSaid, 'a message from carol') === 1
        && str_starts_with($abaLast, 'transport stub: a message from alice') && !str_contains($abaLast, 'carol') && $abaThenEmpty
        && count($abaAgain) === 1 && str_contains($abaAgain[0]['what'], 'a message from alice') && !str_contains($abaAgain[0]['what'], 'carol'),
        'a refusal said again keeps what another partner said unread, through the coupling a running carrier is given');
} finally {
    $abaRuntime->close();
    $removeTree($abaHome);
}

echo "carry: receipts of kind 3 and 4, and a new session when the last is young\n";
// One home's state with a carrier on a stub transport, and what the carrier said: the same as aamio-python's
// test_carrier_session_unknown.py.
$sideOf = static function (string $name, array $knownNames, object $clock, ?array $profile = null) use ($carryKeys, $carryPk, $refusalProfile, $refusalNow): array {
    $process = new TransportProcess('stub', '0.1.0', ['stub'], null, []);
    $process->properties = ['max_frame_up' => 4096, 'max_frame_down' => 4096];
    $state = new CarryState($carryKeys($name));
    $said = ['lines' => new \ArrayObject(), 'notes' => new \ArrayObject(), 'attention' => new \ArrayObject()];
    $names = [$carryPk('A') => 'alice', $carryPk('B') => 'bob', $carryPk('C') => 'carol'];
    $carrier = new Carrier($state, $process, $profile ?? $refusalProfile, array_map($carryPk, $knownNames), clock: $clock, wall: static fn (): int => $refusalNow,
        nameOf: static fn (string $pk): string => $names[$pk] ?? 'someone',
        log: static function (string $line) use ($said): void {
            $said['lines'][] = $line;
        },
        note: static function (string $text) use ($said): void {
            $said['notes'][] = $text;
        },
        attention: static function (string $state, string $text) use ($said): void {
            $said['attention'][] = [$state, $text];
        });

    return [$carrier, $state, $said];
};
$heardFrom = static function (Carrier $carrier, string $envelope): void {
    foreach (Carry::split($envelope, 4096) as $frame) {
        (fn () => $this->received('there', $frame))->call($carrier);
    }
};
$young = CarryState::LIFETIME_DEFAULT - CarryState::CHALLENGE_WINDOW_DEFAULT;
$kindOf = static fn (string $envelope): int => Carry::read($envelope, $carryKeys('B'), [$carryPk('A')])['kind'];
// alice's carrier asked bob for a session and took bob's challenge: bob's state and the session.
$openedAt = static function (Carrier $alice, ?array $profile = null) use ($carryKeys, $carryPk, $refusalProfile, $refusalNow, $answersOf, $heardFrom): array {
    $bob = new CarryState($carryKeys('B'));
    $session = $alice->open($carryPk('B'));
    $asks = $answersOf($alice);
    [, $challenge] = $bob->deliver(end($asks), [$carryPk('A')], $profile ?? $refusalProfile, 0.0, $refusalNow);
    $heardFrom($alice, $challenge);

    return [$bob, $session];
};

// A device that forgot the session answers with kind 4, and the sender stops at once.
$clock = new class () {
    public float $now = 1000.0;

    public function __invoke(): float
    {
        return $this->now;
    }
};
[$alice, $aliceState, $aliceSaid] = $sideOf('A', ['B'], $clock);
[$bob, $session] = $openedAt($alice);
$usableFirst = $alice->usableSession($carryPk('B'), $young) === $session;
$firstMark = $alice->send($carryPk('B'), $session, 'en');
$secondMark = $alice->send($carryPk('B'), $session, 'to');
$sent = array_slice($answersOf($alice), -2);
[$forgot, , $forgotSaid] = $sideOf('B', ['A'], clone $clock);
$heardFrom($forgot, $sent[1]);
$fromForgot = $answersOf($forgot);
$answerTo = (fn () => $this->queue)->call($forgot)[0][1] ?? null;
$heardFrom($forgot, $sent[1]);
$copyHeldBack = count($answersOf($forgot)) === 1;
$check($usableFirst && $forgot->refused === ['carry_session_unknown', 'carry_session_unknown'] && count($fromForgot) === 1 && $answerTo === 'there' && $copyHeldBack
    && Carry::read($fromForgot[0], $carryKeys('A'), [$carryPk('B')])['content'] === Carry::receiptBody(Carry::SESSION_UNKNOWN, $session, 2, $sent[1])
    && in_array(true, array_map(static fn (string $line): bool => str_ends_with($line, 'carry_session_unknown, answered with a receipt of kind 4 1'), (array) $forgotSaid['lines']), true),
    'a device that forgot the session answers a message with kind 4, where the frame came from, and a copy within 10 seconds gets none');
$heardFrom($alice, $fromForgot[0]);
$heardFrom($alice, $fromForgot[0]);
$noteSaid = (array) $aliceSaid['notes'];
$stopped = $aliceState->outcome($firstMark) === 'unknown' && $aliceState->outcome($secondMark) === 'unknown' && $alice->messages === []
    && $alice->usableSession($carryPk('B'), $young) === null && !$aliceState->sendable($carryPk('B'), $session);
$heardFrom($alice, $bob->deliver($sent[0], [$carryPk('A')], $refusalProfile, 1.0, $refusalNow)[1]);
$check($stopped && count($noteSaid) === 1 && str_contains($noteSaid[0], 'bob did not know the session') && str_contains($noteSaid[0], '1 other message that waited in the session')
    && $aliceState->outcome($firstMark) === 'confirmed' && $alice->usableSession($carryPk('B'), $young) === null,
    'the sender stops at once: nothing that waited goes again, the user hears it once, and a late receipt of kind 1 confirms and opens nothing');

// A stranger with alice's hint gets bob to answer, and alice takes nothing from it.
$readableProfile = CarryState::profile('readable');
[$alice, $aliceState, $aliceSaid] = $sideOf('A', ['B'], $clock, $readableProfile);
[, $session] = $openedAt($alice, $readableProfile);
$alice->send($carryPk('B'), $session, 'en');
$forged = Carry::write($carryKeys('C'), $carryPk('B'), Carry::READABLE, Carry::MESSAGE, Carry::BOUND, str_repeat("\0", 8), 1, 0, 'hei', str_repeat("\0", 16));
$forged = substr($forged, 0, 11) . Carry::hint($carryPk('A')) . substr($forged, 15);
$strangerAnswer = null;
try {
    (new CarryState($carryKeys('B')))->deliver($forged, [$carryPk('A')], $readableProfile, 0.0, $refusalNow);
} catch (\Aamio\CarryRefused $refused) {
    if ($refused->carryCode === 'carry_session_unknown' && $refused->reading === null && count($refused->answers) === 1 && $refused->answers[0][0] === $carryPk('A')) {
        $strangerAnswer = $refused->answers[0][1];
    }
}
if ($strangerAnswer !== null) {
    $heardFrom($alice, $strangerAnswer);
}
$check($strangerAnswer !== null && $alice->refused === ['carry_receipt_unknown'] && $alice->usableSession($carryPk('B'), $young) === $session
    && count($aliceSaid['notes']) === 0,
    'a stranger with alice\'s hint gets bob to answer, and alice takes nothing from it, since the hash matches nothing in her outbox');

// Kind 3 closes the session, and the others that wait each get their own answer.
[$alice, $aliceState, $aliceSaid] = $sideOf('A', ['B'], $clock);
[$bob, $session] = $openedAt($alice);
$opens = array_values(array_filter($answersOf($alice), static fn (string $envelope): bool => $kindOf($envelope) === Carry::OPEN));
$bobOpened = $bob->deliver($opens[0], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow)[0] === 'accepted';
$firstMark = $alice->send($carryPk('B'), $session, 'en');
$secondMark = $alice->send($carryPk('B'), $session, 'to');
$sent = array_slice($answersOf($alice), -2);
$bobTookFirst = $bob->deliver($sent[0], [$carryPk('A')], $refusalProfile, 1.0, $refusalNow)[0] === 'accepted';
$bob->restart();
$notStored = null;
try {
    $bob->deliver($sent[1], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
} catch (\Aamio\CarryRefused $refused) {
    $notStored = $refused->carryCode === 'carry_session_expired' ? ($refused->answers[0][1] ?? null) : null;
}
if ($notStored !== null) {
    $heardFrom($alice, $notStored);
}
$noteSaid = (array) $aliceSaid['notes'];
$ownAnswer = $aliceState->outcome($secondMark) === 'unknown' && $aliceState->outcome($firstMark) === 'waiting'
    && isset($alice->messages[$firstMark]) && !isset($alice->messages[$secondMark]) && $alice->usableSession($carryPk('B'), $young) === null
    && count($noteSaid) === 1 && str_contains($noteSaid[0], 'bob did not store ' . $secondMark) && str_contains($noteSaid[0], 'new message');
[$copyResult, $copyReceipt] = $bob->deliver($sent[0], [$carryPk('A')], $refusalProfile, 1.0, $refusalNow);
$heardFrom($alice, $copyReceipt);
$check($bobOpened && $bobTookFirst && $notStored !== null && $ownAnswer && $copyResult === 'duplicate' && $aliceState->outcome($firstMark) === 'confirmed',
    'kind 3 closes the session and ends its own message, and the first, stored before the restart, gets its receipt of kind 1 from its copy');

// An ask from a partner whose last session is young moves the next message to a new session.
[$alice, $aliceState, $aliceSaid] = $sideOf('A', ['B'], $clock);
[$bob, $session] = $openedAt($alice);
[, $firstAsk] = $bob->ask($carryPk('A'), $refusalProfile, 0.0);
$heardFrom($alice, $firstAsk);
$heardFrom($alice, $bob->ask($carryPk('A'), $refusalProfile, 0.0)[1]);
$doubleAskCounts = $alice->usableSession($carryPk('B'), $young) !== $session;
$challenges = array_values(array_filter($answersOf($alice), static fn (string $envelope): bool => $kindOf($envelope) === Carry::CHALLENGE));
[, $bobOpen] = $bob->deliver($challenges[0], [$carryPk('A')], $refusalProfile, 1.0, $refusalNow);
$heardFrom($alice, $bobOpen);
$heardFrom($alice, $firstAsk);
$refusedAskCounts = end($alice->refused) !== 'carry_session_in_use' || $alice->usableSession($carryPk('B'), $young) !== $session;
$clock->now += 40;
$heardFrom($alice, (new CarryState($carryKeys('B')))->ask($carryPk('A'), $refusalProfile, 0.0)[1]);
$restartSaid = array_values(array_filter((array) $aliceSaid['lines'], static fn (string $line): bool => str_contains($line, 'taken as a restart')));
$check(!$doubleAskCounts && !$refusedAskCounts && $alice->usableSession($carryPk('B'), $young) === null && count($restartSaid) === 1
    && str_contains($restartSaid[0], 'bob asked for a new session 40 s after opening one') && count($aliceSaid['notes']) === 0 && count($aliceSaid['attention']) === 0
    && $aliceState->sendable($carryPk('B'), $session),
    'an ask from a partner whose last session is young moves the next message to a new session; a double ask and a refused one count for nothing');

// An ask when the last session is old is the ordinary one. This guards behaviour that is not to change, so it passes on
// 0.4.3 too: an ask after L - W is no restart.
$clock->now = 1000.0;
[$alice, , $aliceSaid] = $sideOf('A', ['B'], $clock);
[$bob] = $openedAt($alice);
$heardFrom($alice, $bob->ask($carryPk('A'), $refusalProfile, 0.0)[1]);
$challenges = array_values(array_filter($answersOf($alice), static fn (string $envelope): bool => $kindOf($envelope) === Carry::CHALLENGE));
$heardFrom($alice, $bob->deliver($challenges[0], [$carryPk('A')], $refusalProfile, 1.0, $refusalNow)[1]);
$clock->now += $young;
$heardFrom($alice, $bob->ask($carryPk('A'), $refusalProfile, (float) $young)[1]);
$check(array_filter((array) $aliceSaid['lines'], static fn (string $line): bool => str_contains($line, 'taken as a restart')) === [],
    'an ask when the last session is old is the ordinary one');

// Release check of 28 November, point 2: the one new write is the sender's, when kind 3 or 4 closes its session. When it
// fails, nothing more is answered until a restart reads the file, which still has the session open and both messages
// waiting; the next receipt of kind 4 for them closes it then. The receiver writes only the time floor it kept before,
// and when that fails, nothing goes back.
$storeRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-kind-4-store-' . bin2hex(random_bytes(4));
try {
    $pathA = $storeRoot . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'carry.json';
    $stateA = new CarryState($carryKeys('A'), $pathA);
    [$storeSession, $storeAsk] = $stateA->ask($carryPk('B'), $refusalProfile, 0.0);
    [, $storeChallenge] = (new CarryState($carryKeys('B')))->deliver($storeAsk, [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
    $stateA->deliver($storeChallenge, [$carryPk('B')], $refusalProfile, 0.0, $refusalNow);
    $storeSent = [$stateA->send($carryPk('B'), $storeSession, 'en', $refusalProfile), $stateA->send($carryPk('B'), $storeSession, 'to', $refusalProfile)];
    $storeAnswer = null;
    try {
        (new CarryState($carryKeys('B')))->deliver($storeSent[1], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
    } catch (\Aamio\CarryRefused $refused) {
        $storeAnswer = $refused->answers[0][1] ?? null;
    }
    mkdir($pathA . '.tmp');
    $storeCode = null;
    try {
        $stateA->deliver($storeAnswer, [$carryPk('B')], $refusalProfile, 1.0, $refusalNow + 1);
    } catch (\Aamio\CarryRefused $refused) {
        $storeCode = $refused->carryCode;
    }
    rmdir($pathA . '.tmp');
    $againA = new CarryState($carryKeys('A'), $pathA);
    $storeMarks = [CarryState::mark($carryPk('B'), $storeSession, 1), CarryState::mark($carryPk('B'), $storeSession, 2)];
    $keptOpen = array_map(static fn (string $key): string => $againA->outcome($key), $storeMarks) === ['waiting', 'waiting'] && $againA->sendable($carryPk('B'), $storeSession);
    $takenAgain = $againA->deliver($storeAnswer, [$carryPk('B')], $refusalProfile, 0.0, $refusalNow + 2)[0] === 'accepted';
    $check($storeCode === 'carry_storage_failed' && $keptOpen && $takenAgain
        && array_map(static fn (string $key): string => $againA->outcome($key), $storeMarks) === ['unknown', 'unknown'] && !$againA->sendable($carryPk('B'), $storeSession),
        'a receipt of kind 4 whose write fails changes nothing that is kept, and counts again after a restart');

    $pathB = $storeRoot . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'carry.json';
    @mkdir(dirname($pathB), 0700, true);
    mkdir($pathB . '.tmp');
    $floorCode = null;
    $floorAnswers = null;
    try {
        (new CarryState($carryKeys('B'), $pathB))->deliver($storeSent[1], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
    } catch (\Aamio\CarryRefused $refused) {
        [$floorCode, $floorAnswers] = [$refused->carryCode, $refused->answers];
    }
    rmdir($pathB . '.tmp');
    $laterAnswers = null;
    try {
        (new CarryState($carryKeys('B'), $pathB))->deliver($storeSent[1], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
    } catch (\Aamio\CarryRefused $refused) {
        $laterAnswers = $refused->carryCode === 'carry_session_unknown' ? $refused->answers : null;
    }
    $check($floorCode === 'carry_storage_failed' && $floorAnswers === [] && is_array($laterAnswers) && count($laterAnswers) === 1 && $laterAnswers[0][0] === $carryPk('A'),
        'a receiver whose time floor cannot be kept sends no receipt of kind 4, and the same message gets one after a restart');
} finally {
    $removeTree($storeRoot);
}

// The review of 28 November 2026: the session a receipt of kind 3 or 4 closed was taken out of those answered, and the
// next message went in the one answered before it, as young. Now the newest decides; a late negative receipt for the
// older one leaves the newer in use.
$twoYoung = static function (Carrier $alice, object $clock) use ($carryKeys, $carryPk, $refusalProfile, $refusalNow, $answersOf, $heardFrom): array {
    $bob = new CarryState($carryKeys('B'));
    $openOne = static function () use ($alice, $clock, $bob, $carryPk, $refusalProfile, $refusalNow, $answersOf, $heardFrom): string {
        $session = $alice->open($carryPk('B'));
        $asks = $answersOf($alice);
        [, $challenge] = $bob->deliver(end($asks), [$carryPk('A')], $refusalProfile, $clock->now, $refusalNow);
        $heardFrom($alice, $challenge);
        $opens = $answersOf($alice);
        if ($bob->deliver(end($opens), [$carryPk('A')], $refusalProfile, $clock->now, $refusalNow)[0] !== 'accepted') {
            throw new \RuntimeException('the open was not taken');
        }

        return $session;
    };
    $older = $openOne();
    $clock->now += 1;

    return [$bob, $older, $openOne()];
};
$twoYoungOk = [];
foreach ([Carry::NOT_STORED, Carry::SESSION_UNKNOWN] as $twoKind) {
    foreach ([true, false] as $twoNewest) {
        $clock = new class () {
            public float $now = 1000.0;

            public function __invoke(): float
            {
                return $this->now;
            }
        };
        [$alice, $aliceState] = $sideOf('A', ['B'], $clock);
        [$bob, $older, $newer] = $twoYoung($alice, $clock);
        $twoKey = $alice->send($carryPk('B'), $twoNewest ? $newer : $older, 'test');
        $twoWire = $answersOf($alice);
        $twoWire = end($twoWire);
        if ($twoKind === Carry::NOT_STORED) {
            $bob->restart();
        } else {
            $bob = new CarryState($carryKeys('B'));
        }
        $twoAnswer = null;
        try {
            $bob->deliver($twoWire, [$carryPk('A')], $refusalProfile, $clock->now, $refusalNow);
        } catch (\Aamio\CarryRefused $refused) {
            $twoAnswer = $refused->answers[0][1] ?? null;
        }
        if ($twoAnswer !== null) {
            $heardFrom($alice, $twoAnswer);
        }
        $twoYoungOk[] = $twoAnswer !== null && ord(Carry::read($twoAnswer, $carryKeys('A'), [$carryPk('B')])['content'][0]) === $twoKind
            && $aliceState->outcome($twoKey) === 'unknown' && $alice->usableSession($carryPk('B'), $young) === ($twoNewest ? null : $newer)
            && $alice->endedBy($twoKey) === ($twoKind === Carry::NOT_STORED ? 'not_stored' : 'session_unknown');
    }
}
$check($twoYoungOk === [true, true, true, true], 'a receipt of kind 3 or 4 for the newest of two young sessions leaves neither for the next message, and one for the older leaves the newer',
    json_encode($twoYoungOk));

// A late receipt of kind 4 for a message confirmed before keeps it confirmed in what the user hears.
$clock = new class () {
    public float $now = 1000.0;

    public function __invoke(): float
    {
        return $this->now;
    }
};
[$alice, $aliceState, $aliceSaid] = $sideOf('A', ['B'], $clock);
[$bob, $session] = $openedAt($alice);
$opens = array_values(array_filter($answersOf($alice), static fn (string $envelope): bool => $kindOf($envelope) === Carry::OPEN));
$bob->deliver($opens[0], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
$lateFirst = $alice->send($carryPk('B'), $session, 'en');
$lateSecond = $alice->send($carryPk('B'), $session, 'to');
$lateSent = array_slice($answersOf($alice), -2);
$heardFrom($alice, $bob->deliver($lateSent[0], [$carryPk('A')], $refusalProfile, 1.0, $refusalNow)[1]);
$lateConfirmed = $aliceState->outcome($lateFirst) === 'confirmed';
try {
    (new CarryState($carryKeys('B')))->deliver($lateSent[0], [$carryPk('A')], $refusalProfile, 0.0, $refusalNow);
} catch (\Aamio\CarryRefused $refused) {
    $heardFrom($alice, $refused->answers[0][1]);
}
$lateNotes = (array) $aliceSaid['notes'];
$check($lateConfirmed && $aliceState->outcome($lateFirst) === 'confirmed' && $aliceState->outcome($lateSecond) === 'unknown' && count($lateNotes) === 1
    && str_contains($lateNotes[0], $lateFirst . ' was confirmed before and stays confirmed') && str_contains($lateNotes[0], '1 other message that waited in the session')
    && $alice->endedBy($lateFirst) === null && $alice->endedBy($lateSecond) === 'session_unknown_other',
    'a late receipt of kind 4 for a message confirmed before keeps it confirmed in what the user hears', json_encode($lateNotes));

// Two known keys share a hint and have profiles of different modes, which the vectors cannot hold: a readable bound
// message is answered to the one whose profile is readable, and to no other (A7.1).
$modeProfiles = [$carryPk('D') => $refusalProfile, $carryPk('E') => CarryState::profile('readable')];
$modeMessage = Carry::write($carryKeys('E'), $carryPk('B'), Carry::READABLE, Carry::MESSAGE, Carry::BOUND, str_repeat("\0", 8), 1, 0, 'hei', str_repeat("\0", 16));
$modeAnswers = null;
try {
    (new CarryState($carryKeys('B')))->deliver($modeMessage, [$carryPk('D'), $carryPk('E')], static fn (string $pk): array => $modeProfiles[$pk], 0.0, $refusalNow);
} catch (\Aamio\CarryRefused $refused) {
    $modeAnswers = $refused->carryCode === 'carry_session_unknown' ? array_column($refused->answers, 0) : null;
}
$check($modeAnswers === [$carryPk('E')], 'kind 4 goes only to the candidates whose profile has the mode of the message');
