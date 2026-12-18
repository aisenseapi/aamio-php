<?php

/**
 * A read that waits on several channels: every one is waited on at once, and a reply on any of them ends the wait.
 *
 * From 17 December 2026, as in aamio-python and the Node runtime. Before, only the first channel that answered, usually
 * the inbox, waited, and a reply on a private thread came at the end of its wait. Against the fake in memory, through
 * the path Http::callMany takes with an override: a wait the fake answers with nothing is said to have been held to its
 * end, so the read asks again at once, as after a step the service held, and a partner writes during the wait. That
 * curl_multi lets the other waits go at once is in http-many.inc.php, against a service double that holds them.
 */

use Aamio\CarryState;
use Aamio\Http;
use Aamio\Runtime;
use Aamio\TransportConfig;

echo "a read that waits on several channels\n";

$rwRoot = $root . DIRECTORY_SEPARATOR . 'read-wait';
// A logger of its own: an earlier file of the suite gives $quiet a value of its own.
$rwQuiet = static function (string $line): void {
};
foreach (['c', 'd', 'e'] as $rwName) {
    mkdir($rwRoot . DIRECTORY_SEPARATOR . $rwName, 0700, true);
}
$rwC = new Runtime($rwRoot . '/c', 'https://fake.test', ['c'], true, $rwQuiet);
$rwD = new Runtime($rwRoot . '/d', 'https://fake.test', ['d'], true, $rwQuiet);
$rwC->partnerAdd('Dee', $rwD->keys->public);
$rwD->partnerAdd('Cee', $rwC->keys->public);
$rwC->ensureInbox();
$rwD->ensureInbox();
$rwPrivate = $rwC->openChannelWith($rwD->keys->public, 600, 'private')['w'];
$rwInbox = $rwC->channels['inbox']->w;

$rwWrites = [];
$rwAsked = [];
$rwEarly = [];
$rwFail = [];
$rwBusy = false;
// Addresses whose messages show only from the first wait on them, as if written during it; the byte budget each wait
// asked with; and how many reads of an address met something past the cursor.
$rwHidden = [];
$rwBudgets = [];
$rwFound = [];
$rwHeld = static function (string $method, string $url, ?string $body, array $headers, $timeout = null) use ($fake, &$rwWrites, &$rwAsked, &$rwEarly, &$rwFail, &$rwBusy, &$rwHidden, &$rwBudgets, &$rwFound): array {
    // What a partner writes during the wait, when its time has come. Its own calls go to the fake directly.
    if (!$rwBusy) {
        $rwBusy = true;
        try {
            foreach ($rwWrites as $index => [$due, $write]) {
                if (hrtime(true) / 1e9 >= $due) {
                    unset($rwWrites[$index]);
                    $write();
                }
            }
        } finally {
            $rwBusy = false;
        }
    }
    // A read of a thread: /{w} for one from the start, /{w}/after/{n} past a cursor, either with /wait/{s}.
    if ($method === 'GET' && preg_match('!/([a-z2-7]{20})(?:/after/(\d+))?(?:/wait/(\d+))?$!', $url, $m)) {
        $seconds = (int) ($m[3] ?? 0);
        $rwAsked[] = [$m[1], $seconds, $headers['X-Limit'] ?? null];
        if ($seconds > 0) {
            $rwBudgets[] = $headers['X-Max-Bytes'] ?? null;
            $rwHidden = array_values(array_diff($rwHidden, [$m[1]]));
        }
        if (in_array($m[1], $rwHidden, true)) {
            return [200, ['exists' => true, 'messages' => [], 'next' => (int) ($m[2] ?? 0)], []];
        }
        if ($seconds > 0 && in_array($m[1], $rwFail, true)) {
            return [0, ['error' => 'no answer: the network went away', 'fix' => 'ask again'], []];
        }
        if ($seconds > 0 && in_array($m[1], $rwEarly, true)) {
            return [200, ['exists' => true, 'messages' => [], 'next' => (int) ($m[2] ?? 0), 'waited' => 0, 'note' => 'The service is holding as many waits as it can; ask again shortly.'], []];
        }
        $answer = $fake($method, $url, $body, $headers, $timeout);
        $something = $answer[0] === 200 && is_array($answer[1]) && (($answer[1]['messages'] ?? []) !== [] || !empty($answer[1]['too_large']) || !empty($answer[1]['more']));
        if ($something) {
            $rwFound[$m[1]] = ($rwFound[$m[1]] ?? 0) + 1;
        }
        if ($seconds > 0 && $answer[0] === 200 && is_array($answer[1]) && !$something) {
            $answer[1]['waited'] = $seconds;
        }

        return $answer;
    }

    return $fake($method, $url, $body, $headers, $timeout);
};
$rwLater = static function (float $seconds, callable $write) use (&$rwWrites): void {
    $rwWrites[] = [hrtime(true) / 1e9 + $seconds, $write];
};
$rwTexts = static fn (array $entries): array => array_map(static fn (array $entry): ?string => $entry['body']['text'] ?? null, $entries);
$rwWaits = static fn (array $asked, ?string $w = null): array => array_values(array_filter($asked, static fn (array $x): bool => $x[1] > 0 && ($w === null || $x[0] === $w)));
$rwClock = static fn (): float => hrtime(true) / 1e9;

Http::$override = $rwHeld;

$rwAsked = [];
$rwLater(0.5, static fn () => $rwD->sendTo($rwPrivate, $rwC->keys->public, 'Cee', 'on the private thread'));
$rwStarted = $rwClock();
$rwGot = $rwC->read(20);
$rwTook = $rwClock() - $rwStarted;
$check($rwTexts($rwGot) === ['on the private thread'] && $rwTook < 5,
    'read --wait: a reply on a private thread ends the wait at once, not at the end of the inbox\'s wait', json_encode([$rwTexts($rwGot), $rwTook]));
$check($rwWaits($rwAsked, $rwInbox) !== [] && $rwWaits($rwAsked, $rwPrivate) !== []
    && array_filter($rwWaits($rwAsked), static fn (array $x): bool => $x[1] > Runtime::WAKE_STEP || $x[2] !== '1') === [],
    'read --wait: every channel was waited on at once, in waits of up to five seconds for one message', json_encode(array_slice($rwAsked, 0, 8)));

$rwLater(0.5, static function () use ($rwD, $rwC, $rwPrivate): void {
    $rwD->send('Cee', 'on the inbox');
    $rwD->sendTo($rwPrivate, $rwC->keys->public, 'Cee', 'on the private thread, close behind');
});
$rwFirst = $rwC->read(20);
$rwSecond = $rwC->read(0);
$rwBoth = array_merge($rwTexts($rwFirst), $rwTexts($rwSecond));
sort($rwBoth);
$check($rwFirst !== [] && $rwBoth === ['on the inbox', 'on the private thread, close behind'],
    'read --wait: two replies close together on two channels are both handed over, and neither twice', json_encode([$rwTexts($rwFirst), $rwTexts($rwSecond)]));

$rwAsked = [];
$rwStarted = $rwClock();
$rwGot = $rwC->read(2);
$rwTook = $rwClock() - $rwStarted;
$rwLast = array_map(static fn (array $x): string => $x[0], array_slice(array_values(array_filter($rwAsked, static fn (array $x): bool => $x[1] === 0)), -2));
$check($rwGot === [] && $rwTook >= 1.3 && $rwTook < 5 && in_array($rwPrivate, $rwLast, true),
    'read --wait: with nothing coming the read ends with its wait, and every channel is asked once more', json_encode([$rwTook, $rwLast]));

// No longer than one channel's read waits, which Client::read holds to 25 seconds: a wait of 120 over MCP or on the
// command line waited 120 seconds with two channels and 25 with one. Here the most is two seconds, so the check is
// short. Fails on the first candidate of 0.4.15, which waited the twenty seconds asked for.
$rwMost = Runtime::$readWaitMost;
Runtime::$readWaitMost = 2;
$rwAsked = [];
$rwStarted = $rwClock();
try {
    $rwGot = $rwC->read(20);
} finally {
    Runtime::$readWaitMost = $rwMost;
}
$rwTook = $rwClock() - $rwStarted;
$rwLast = array_map(static fn (array $x): string => $x[0], array_slice(array_values(array_filter($rwAsked, static fn (array $x): bool => $x[1] === 0)), -2));
$check($rwGot === [] && $rwTook >= 1.3 && $rwTook < 5 && in_array($rwPrivate, $rwLast, true),
    'read --wait: without a transport, a read on several channels waits no longer than one channel would', json_encode([$rwTook, $rwLast]));

$rwEarly = [$rwPrivate];
$rwAsked = [];
$rwGot = $rwC->read(3);
$rwEarlyWaits = count($rwWaits($rwAsked, $rwPrivate));
$check($rwGot === [] && $rwEarlyWaits >= 1 && $rwEarlyWaits <= 3,
    'read --wait: a channel the service answers early with a note is asked again after a pause, and never in a loop', (string) $rwEarlyWaits);
$rwEarly = [];

$rwFail = [$rwPrivate];
$rwLater(0.5, static fn () => $rwD->send('Cee', 'on the inbox again'));
$rwStarted = $rwClock();
$rwGot = $rwC->read(20);
$rwTook = $rwClock() - $rwStarted;
$check($rwTexts($rwGot) === ['on the inbox again'] && $rwTook < 5,
    'read --wait: a channel whose wait fails does not keep the other from waking the read', json_encode([$rwTexts($rwGot), $rwTook]));
$rwFail = [];

// The fake as it is, which answers a wait at once and says nothing of one: each channel stops waking the read, and the
// read goes on, as before, rather than asking again and again until its time is up.
Http::$override = $fake;
$rwCalls = count($fake->calls);
$rwStarted = $rwClock();
$rwGot = $rwC->read(20);
$rwTook = $rwClock() - $rwStarted;
$rwWaitCalls = count(array_filter(array_slice($fake->calls, $rwCalls), static fn (array $call): bool => str_contains($call[1], '/wait/')));
$check($rwGot === [] && $rwTook < 2 && $rwWaitCalls === count($rwC->channels),
    'read --wait: a service that does not hold reads does not make the read wait or spin', json_encode([$rwTook, $rwWaitCalls, count($rwC->channels)]));
Http::$override = $rwHeld;

// One channel: the read waits on it as before, through its own read, not woken. Passes on 0.4.14 as well: it guards
// that a read with one channel is not changed.
$rwE = new Runtime($rwRoot . '/e', 'https://fake.test', ['e'], true, $rwQuiet);
$rwE->ensureInbox();
$rwAsked = [];
$rwE->read(3);
$check(count($rwE->channels) === 1 && $rwWaits($rwAsked) === [[$rwE->channels['inbox']->w, 3, '50']],
    'read --wait: with one channel the read waits on it as before', json_encode($rwAsked));

// The byte budget, without and with a transport bound, here one that is bound and down (the independent check of 18
// December 2026): two messages that fit only one at a time come in two reads, and one too large for the budget is said
// once and not asked for again and again with the same cursor, and a larger budget then takes it once.
foreach ([false, true] as $rwTransport) {
    $rwHow = $rwTransport ? 'with a transport' : 'without a transport';
    $rwSuffix = $rwTransport ? '-t' : '';
    foreach (['f', 'g'] as $rwName) {
        mkdir($rwRoot . DIRECTORY_SEPARATOR . $rwName . $rwSuffix, 0700, true);
    }
    $rwF = new Runtime($rwRoot . '/f' . $rwSuffix, 'https://fake.test', ['f'], true, $rwQuiet);
    $rwG = new Runtime($rwRoot . '/g' . $rwSuffix, 'https://fake.test', ['g'], true, $rwQuiet);
    $rwF->partnerAdd('Gee', $rwG->keys->public);
    $rwG->partnerAdd('Eff', $rwF->keys->public);
    $rwF->ensureInbox();
    $rwG->ensureInbox();
    $rwFPrivate = $rwF->openChannelWith($rwG->keys->public, 600, 'private')['w'];
    if ($rwTransport) {
        (new TransportConfig($rwF->home))->bind($rwG->keys->public, 'idle-test', 'sealed');
    }

    $rwG->sendTo($rwFPrivate, $rwF->keys->public, 'Eff', str_repeat('A', 1800));
    $rwG->sendTo($rwFPrivate, $rwF->keys->public, 'Eff', str_repeat('B', 1800));
    $rwHidden = [$rwFPrivate];
    $rwBudgets = [];
    $rwFirst = $rwF->read(5, 50, 4096);
    $rwSecond = $rwF->read(0, 50, 4096);
    $check($rwTexts($rwFirst) === [str_repeat('A', 1800)] && $rwTexts($rwSecond) === [str_repeat('B', 1800)] && $rwBudgets !== [] && array_values(array_unique($rwBudgets)) === ['4096'],
        "read --wait: two messages that fit the budget only one at a time come in two reads, $rwHow", json_encode([count($rwFirst), count($rwSecond), $rwBudgets]));

    $rwG->sendTo($rwFPrivate, $rwF->keys->public, 'Eff', str_repeat('X', 2400));
    $rwHidden = [$rwFPrivate];
    $rwBudgets = [];
    $rwFound = [];
    $rwF->attentionTaken();
    $rwStarted = $rwClock();
    $rwGot = $rwF->read(3, 50, 1024);
    $rwTook = $rwClock() - $rwStarted;
    $rwSaid = array_filter($rwF->attentionTaken(), static fn (array $n): bool => ($n['state'] ?? null) === 'too_large' && ($n['w'] ?? null) === $rwFPrivate) !== [];
    $check($rwGot === [] && $rwTook < 2 && ($rwFound[$rwFPrivate] ?? 0) <= 3 && $rwSaid && array_values(array_unique($rwBudgets)) === ['1024'],
        "read --wait: a message too large for the budget is said once and not asked for again and again, $rwHow", json_encode([$rwTook, $rwFound, $rwBudgets, $rwSaid]));
    $check($rwTexts($rwF->read(0, 50, 8192)) === [str_repeat('X', 2400)] && $rwF->read(0, 50, 8192) === [],
        "read --wait: and a larger budget then takes it once, $rwHow");

    if ($rwTransport) {
        $rwAsked = [];
        $rwF->read(2);
        $rwWaited = array_keys(array_filter($rwAsked, static fn (array $x): bool => $x[1] > 0));
        $rwAfter = $rwWaited === [] ? [] : array_slice($rwAsked, max($rwWaited) + 1);
        $rwAddresses = array_map(static fn (array $x): string => $x[0], $rwAfter);
        $rwChannels = array_map(static fn ($channel): string => $channel->w, array_values($rwF->channels));
        sort($rwAddresses);
        sort($rwChannels);
        $check($rwWaited !== [] && array_filter($rwAfter, static fn (array $x): bool => $x[1] !== 0) === [] && $rwAddresses === $rwChannels,
            'read --wait: with a transport, a wait no channel woke asks every channel once at its end, the first as well', json_encode($rwAsked));
    }
    $rwF->close();
    $rwG->close();
}

// A message over a transport that this read cannot hand over makes it go round no more: here an answer to a poke from a
// partner whose contact cannot be written down, since contacts.json cannot be replaced, which waits in the home read
// after read. The service fails every wait at once as well: the read waits out its time and asks each channel a few
// times, not hundreds. Fails on 0.4.14 and on the first candidates of 0.4.15.
foreach ([false, true] as $rwSeveral) {
    $rwHow = $rwSeveral ? 'several channels' : 'one channel';
    $rwSuffix = $rwSeveral ? '-s' : '-o';
    foreach (['h', 'i'] as $rwName) {
        mkdir($rwRoot . DIRECTORY_SEPARATOR . $rwName . $rwSuffix, 0700, true);
    }
    $rwH = new Runtime($rwRoot . '/h' . $rwSuffix, 'https://fake.test', ['h'], true, $rwQuiet);
    $rwI = new Runtime($rwRoot . '/i' . $rwSuffix, 'https://fake.test', ['i'], true, $rwQuiet);
    $rwH->partnerAdd('Eye', $rwI->keys->public);
    $rwI->partnerAdd('Aitch', $rwH->keys->public);
    $rwH->ensureInbox();
    $rwFailing = [$rwH->channels['inbox']->w];
    if ($rwSeveral) {
        $rwFailing[] = $rwH->openChannelWith($rwI->keys->public, 600, 'private')['w'];
    }
    (new TransportConfig($rwH->home))->bind($rwI->keys->public, 'idle-test', 'sealed');
    // A poke whose answer opens the contact: sealed, from the key the contact expects, so contacts.json is written.
    (new \ReflectionMethod(Runtime::class, 'contactHold'))->invoke($rwH, 'stuck-poke', 'knocker', 'test',
        ['expect' => ['key' => $rwI->keys->public], 'card' => true]);
    $rwOneWay = CarryState::profile('sealed', false, true);
    $rwSender = new CarryState($rwI->keys);
    $rwSession = $rwSender->oneWay($rwH->keys->publicRaw(), time() + 300);
    $rwEnvelope = $rwSender->send($rwH->keys->publicRaw(), $rwSession, (string) json_encode(['post' => 'stuck-poke', 'text' => 'held']), $rwOneWay);
    $rwStuck = $rwH->transportService()->carry()->deliver($rwEnvelope, [$rwI->keys->publicRaw()], $rwOneWay, 0, time())[0];
    mkdir($rwH->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $rwFail = $rwFailing;
    $rwAsked = [];
    $rwStarted = $rwClock();
    $rwGot = $rwH->read(3);
    $rwTook = $rwClock() - $rwStarted;
    $rwFail = [];
    $rwPending = count($rwH->transportService()->carry()->pending());
    $rwWaitCount = count($rwWaits($rwAsked));
    $check($rwStuck === 'accepted' && $rwGot === [] && $rwPending === 1 && $rwTook >= 2.5 && $rwWaitCount <= 6,
        "read --wait: a message over a transport that cannot be handed over does not make the read go round, $rwHow",
        json_encode([$rwStuck, count($rwGot), $rwPending, $rwTook, $rwWaitCount]));
    rmdir($rwH->home . DIRECTORY_SEPARATOR . 'contacts.json.tmp');
    $rwH->close();
    $rwI->close();
}

// With one channel and a transport, a message too large for the budget is said once and the read returns, as with
// several: it was asked for again and again with the same cursor until the wait was up. Fails on 0.4.14 and on the
// first candidates of 0.4.15.
foreach (['j', 'k'] as $rwName) {
    mkdir($rwRoot . DIRECTORY_SEPARATOR . $rwName, 0700, true);
}
$rwJ = new Runtime($rwRoot . '/j', 'https://fake.test', ['j'], true, $rwQuiet);
$rwK = new Runtime($rwRoot . '/k', 'https://fake.test', ['k'], true, $rwQuiet);
$rwJ->partnerAdd('Kay', $rwK->keys->public);
$rwK->partnerAdd('Jay', $rwJ->keys->public);
$rwJ->ensureInbox();
$rwJInbox = $rwJ->channels['inbox']->w;
(new TransportConfig($rwJ->home))->bind($rwK->keys->public, 'idle-test', 'sealed');
$rwK->sendTo($rwJInbox, $rwJ->keys->public, 'Jay', str_repeat('X', 2400));
$rwHidden = [$rwJInbox];
$rwFound = [];
$rwJ->attentionTaken();
$rwStarted = $rwClock();
$rwGot = $rwJ->read(3, 50, 1024);
$rwTook = $rwClock() - $rwStarted;
$rwSaid = array_filter($rwJ->attentionTaken(), static fn (array $n): bool => ($n['state'] ?? null) === 'too_large' && ($n['w'] ?? null) === $rwJInbox) !== [];
$check(count($rwJ->channels) === 1 && $rwGot === [] && $rwTook < 2 && ($rwFound[$rwJInbox] ?? 0) <= 3 && $rwSaid
    && $rwTexts($rwJ->read(0, 50, 8192)) === [str_repeat('X', 2400)],
    'read --wait: with one channel and a transport, a message too large for the budget is said once and the read returns',
    json_encode([count($rwJ->channels), $rwTook, $rwFound, $rwSaid]));
$rwJ->close();
$rwK->close();

$rwC->close();
$rwD->close();
$rwE->close();
Http::$override = $fake;
