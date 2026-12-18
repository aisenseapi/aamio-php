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

use Aamio\Http;
use Aamio\Runtime;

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
$rwHeld = static function (string $method, string $url, ?string $body, array $headers, $timeout = null) use ($fake, &$rwWrites, &$rwAsked, &$rwEarly, &$rwFail, &$rwBusy): array {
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
    if ($method === 'GET' && preg_match('!/([a-z2-7]{20})/after/(\d+)(?:/wait/(\d+))?$!', $url, $m)) {
        $seconds = (int) ($m[3] ?? 0);
        $rwAsked[] = [$m[1], $seconds, $headers['X-Limit'] ?? null];
        if ($seconds > 0 && in_array($m[1], $rwFail, true)) {
            return [0, ['error' => 'no answer: the network went away', 'fix' => 'ask again'], []];
        }
        if ($seconds > 0 && in_array($m[1], $rwEarly, true)) {
            return [200, ['exists' => true, 'messages' => [], 'next' => (int) $m[2], 'waited' => 0, 'note' => 'The service is holding as many waits as it can; ask again shortly.'], []];
        }
        $answer = $fake($method, $url, $body, $headers, $timeout);
        if ($seconds > 0 && $answer[0] === 200 && is_array($answer[1]) && ($answer[1]['messages'] ?? []) === []) {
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

$rwC->close();
$rwD->close();
$rwE->close();
Http::$override = $fake;
