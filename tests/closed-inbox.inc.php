<?php

declare(strict_types=1);

/*
 * A message to an inbox that has closed is not sent, and the sender is told so.
 *
 * A write to an address nobody has open makes a new inbox there, with its own
 * lifetime and no list, and the service answers it 201. So a message to an
 * inbox its owner had closed, or that had expired more than about a minute
 * before, was told as delivered, while it lay in a thread nobody reads. aisense
 * found it in the browser extension on 28 December 2026, and it was the same in
 * this client, in aamio-python, in the Node runtime and in aamio-cli.
 *
 * Now the gate is asked before each message whether the inbox is there. When
 * the service says it is gone, the send ends as it does when the service
 * refuses the write with 410: nothing is posted, nothing is left open, and what
 * is said next is what can be done. Only two answers count as gone: 410, and
 * 404 that names the address. Anything else says nothing about the inbox, and
 * the message goes as before. The checks follow aamio-python's
 * tests/test_closed_inbox.py.
 *
 * Included by tests/runtime.php, with $fake, $root and $check in scope.
 */

use Aamio\Client;
use Aamio\GateStop;
use Aamio\Http;
use Aamio\Keys;
use Aamio\McpServer;
use Aamio\Runtime;
use Aamio\SendFailed;

echo "a message to an inbox that has closed\n";

(static function () use ($fake, $root, $check): void {
    $gone = 'The inbox has closed or expired.';
    $fix = 'The inbox at that address has closed or expired, or was never opened, so the message was not delivered and will not be. Send it as a new message: to the partner by name once they are online, or to a new address from the owner. There is nothing to retry.';
    $quiet = static function (string $line): void {
    };
    $count = 0;
    /** Two homes that are each other's partners, each with its inbox open and online: a writes, and b's inbox, at w, is the one that closes. */
    $pair = static function () use ($root, $quiet, &$count): array {
        $count++;
        $two = [];
        foreach (['a', 'b'] as $name) {
            $home = $root . DIRECTORY_SEPARATOR . 'closed-' . $count . $name;
            mkdir($home, 0700, true);
            $two[] = new Runtime($home, 'https://fake.test', null, true, $quiet);
        }
        [$a, $b] = $two;
        $a->partnerAdd('b', $b->keys->public);
        $b->partnerAdd('a', $a->keys->public);
        $a->ensureInbox();
        $b->ensureInbox();
        // The way an address comes to somebody: in the reply_to of a message they read.
        $b->send('a', 'write back to me here');
        $a->read();

        return [$a, $b, $b->channels['inbox']->w];
    };
    /** The inbox at w as it is once its owner has closed it: the service has nothing there. */
    $closed = static function (string $w) use ($fake): void {
        unset($fake->threads[$w]);
    };
    /** What was asked of the service about w from here on, in the order it came: "gate" or "post". */
    $watched = static function (string $w) use ($fake): \Closure {
        $from = count($fake->calls);

        return static function () use ($fake, $from, $w): array {
            $seen = [];
            foreach (array_slice($fake->calls, $from) as [$method, $url]) {
                if ($method . ' ' . $url === 'GET https://fake.test/' . $w . '/gate') {
                    $seen[] = 'gate';
                } elseif ($method . ' ' . $url === 'POST https://fake.test/' . $w) {
                    $seen[] = 'post';
                }
            }

            return $seen;
        };
    };
    $refusal = static function (callable $act): ?\Throwable {
        try {
            $act();
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    };
    /** Whether the message ended as one the service refused with 410. */
    $is410 = static fn (?\Throwable $error): bool => $error instanceof SendFailed && [$error->outcome, $error->status] === ['refused', 410] && Runtime::sendAdvice('refused', 410) === [false, $fix];
    $told = static fn (?\Throwable $error): string => $error === null ? 'nothing was thrown' : get_class($error) . ': ' . $error->getMessage();
    $bodies = static fn (string $w): array => $fake->threads[$w]['messages'] ?? [];

    // ------------------------------------------------------------------ an address
    foreach (['closed by its owner' => $closed, 'expired' => static function (string $w) use ($fake): void {
        $fake->threads[$w]['expire_at'] = $fake->now - 1;
    }] as $how => $end) {
        [$a, , $w] = $pair();
        $end($w);
        $before = $bodies($w);
        $seen = $watched($w);
        $error = $refusal(static fn () => $a->send($w, 'an answer to a closed inbox'));
        $entry = array_values($a->outbox)[0] ?? [];
        $check($is410($error) && str_contains($told($error), $gone) && !str_contains($told($error), 'opens one') && $seen() === ['gate'] && $bodies($w) === $before,
            'a message to an inbox that is gone is not sent and says so: ' . $how, $told($error));
        $check([$entry['status'] ?? null, $entry['last_status'] ?? null, Runtime::outboxOutcome($entry)] === ['refused', 410, 'refused'] && $a->outboxPending() === [] && $a->outboxRetry($entry['id']) === [],
            'it is settled, and there is nothing to send again: ' . $how, json_encode($entry['status'] ?? null));
    }

    // The case from the field: the first message went, the owner closed the inbox, and the second was told as delivered on the
    // word of a gate read before that.
    [$a, , $w] = $pair();
    $seen = $watched($w);
    $first = $a->send($w, 'the first');
    $once = $seen();
    $closed($w);
    $error = $refusal(static fn () => $a->send($w, 'the second'));
    $check($first['seq'] === 1 && $once === ['gate', 'post'] && $is410($error) && $seen() === ['gate', 'post', 'gate'] && !isset($fake->threads[$w]),
        'the gate is asked once before every message, and not once for an address', json_encode([$once, $seen()]));

    foreach ([
        'no answer at all' => [0, ['error' => 'no answer: fake network down'], []], 'a rate window' => [429, ['error' => 'Too many reads'], []], 'an error' => [500, ['error' => 'boom'], []], 'an error with no body' => [503, null, []],
        '404 with no address' => [404, ['error' => 'Not found'], []], '404 about another address' => [404, ['error' => 'No thread', 'w' => str_repeat('b', 20)], []],
        '404 with no body' => [404, null, []], '404 that is a page' => [404, '<html>', []], '404 that is a list' => [404, [], []], '200 that is no gate' => [200, 'text', []], '200 that is a list' => [200, ['text'], []],
    ] as $what => $answer) {
        [$a, , $w] = $pair();
        $fake->gateFailures[] = $answer;
        $sent = $a->send($w, 'goes as before');
        $check($sent['seq'] === 1 && count($bodies($w)) === 1 && $fake->gateFailures === [], 'an answer that does not say the inbox is gone stops nothing: ' . $what);
    }

    // A gate never changes while its inbox lives, so what an earlier read found is still the best there is to go on.
    [$a, , $w] = $pair();
    $fake->threads[$w]['gate'] = ['advise' => ['pow' => ['bits' => 4, 'covers' => 1]]];
    $a->client->gateNow($w);
    array_push($fake->gateFailures, [429, ['error' => 'Too many reads'], []], [429, ['error' => 'Too many reads'], []]);
    $a->send($w, 'with the work it asked for');
    $last = end($fake->seen);
    $check($last['method'] === 'POST' && is_string($last['headers']['X-Work'] ?? null) && $fake->gateFailures === [], 'a gate that could not be read this time leaves what was read before');

    [$a, , $w] = $pair();
    $fake->threads[$w]['gate'] = ['require' => ['pow' => ['bits' => 60, 'covers' => 1]]];
    $stop = $refusal(static fn () => $a->send($w, 'too much work'));
    (new \ReflectionProperty(Client::class, 'gateLeft'))->setValue($a->client, [$w => [0, microtime(true)]]);
    $fake->threads[$w]['gate'] = [];
    $fake->gateFailures[] = [429, ['error' => 'Too many reads'], []];
    $check($stop instanceof GateStop && $a->send($w, 'the old terms are not asked')['seq'] === 1, 'a gate whose time has run out is not held against whatever is there now', $told($stop));

    // The service itself says 410 to a message that comes just after the inbox closed, and then its terms are gone too.
    [$a, , $w] = $pair();
    $fake->threads[$w]['gate'] = ['advise' => ['pow' => ['bits' => 4, 'covers' => 1]]];
    $calls = 0;
    $override = Http::$override;
    Http::$override = static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake, $w, &$calls): array {
        if ($method === 'POST' && $url === 'https://fake.test/' . $w && ++$calls === 1) {
            return [410, ['error' => 'Thread has expired', 'w' => $w], []];
        }

        return $fake($method, $url, $body, $headers, ...$rest);
    };
    $error = $refusal(static fn () => $a->send($w, 'as it closed'));
    $fake->gateFailures[] = [429, ['error' => 'Too many reads'], []];
    $a->send($w, 'and to whatever is there now');
    Http::$override = $override;
    $last = end($fake->seen);
    $check($is410($error) && $last['method'] === 'POST' && ($last['headers']['X-Work'] ?? null) === null, 'an inbox that answered 410 takes its gate with it', $told($error));

    // ------------------------------------------------------------------ a partner
    [$a, $b, $old] = $pair();
    // The partner opens a new inbox between the answer of presence, which still names the old one, and the message.
    $renew = 1;
    Http::$override = static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake, $old, $b, &$renew, $closed): array {
        if ($renew > 0 && $url === 'https://fake.test/' . $old . '/gate') {
            $renew--;
            $closed($old);
            unset($b->channels['inbox']);
            $b->ensureInbox();
            $b->publishPresence();
        }

        return $fake($method, $url, $body, $headers, ...$rest);
    };
    $seen = $watched($old);
    try {
        $sent = $a->send('b', 'hello');
    } finally {
        Http::$override = $override;
    }
    $entries = array_values($a->outbox);
    $check($sent['w'] !== $old && $sent['w'] === $b->channels['inbox']->w && $seen() === ['gate'] && !isset($fake->threads[$old]) && count($bodies($sent['w'])) === 1
        && [$entries[0]['status'], $entries[0]['last_status'], $entries[1]['status'], $entries[1]['replaces']] === ['refused', 410, 'delivered', $entries[0]['id']],
        'a partner who has a new inbox gets the message there', json_encode([$seen(), array_column($entries, 'status')]));

    [$a, , $w] = $pair();
    $closed($w);
    $seen = $watched($w);
    $error = $refusal(static fn () => $a->send('b', 'hello'));
    $check($is410($error) && $seen() === ['gate', 'gate'] && !isset($fake->threads[$w]) && $a->outboxPending() === [], 'a partner whose presence still names the closed inbox gets nothing, and the sender hears it', $told($error));

    // ------------------------------------------------------------------ what is said of it
    $check(Runtime::sendAdvice('refused', 410) === [false, $fix] && Runtime::sendAdvice('attempted', 410) !== [false, $fix] && Runtime::sendAdvice('refused', 403)[1] !== $fix,
        'the advice says the inbox is gone and what to do, and of an earlier attempt that may have arrived it says what it did');
    [$a, , $w] = $pair();
    $closed($w);
    $answer = (new McpServer($a))->dispatch('aamio_send', ['to' => $w, 'text' => 'hello']);
    $said = $answer['structuredContent'] ?? [];
    $check(($answer['isError'] ?? null) === true && [$said['outcome'] ?? null, $said['status'] ?? null, $said['retryable'] ?? null, $said['fix'] ?? null] === ['refused', 410, false, $fix] && str_contains((string) ($said['error'] ?? ''), $gone),
        'over MCP it is said the same way', json_encode($said));
    $error = $refusal(static fn () => $a->send($w, 'hello'));
    $said = $error instanceof SendFailed ? Runtime::commandLineStop($error) : [];
    $check([$said['error_code'] ?? null, $said['outcome'] ?? null, $said['status'] ?? null, $said['retryable'] ?? null, $said['fix'] ?? null] === ['send_refused', 'refused', 410, false, $fix] && !isset($fake->threads[$w]),
        'the command line says it the same way', json_encode($said));
    $dropped = $a->outboxForget((string) ($said['message_id'] ?? ''));
    $check([$dropped['outcome'], $dropped['note']] === ['refused', 'the inbox at that address has closed or expired, so it was not stored, and nothing will be sent now'],
        'a message dropped after its inbox was gone is not said to have left', json_encode($dropped));

    // ------------------------------------------------------------------ the outbox
    [$a, , $w] = $pair();
    $fake->silent = true;
    $error = $refusal(static fn () => $a->send($w, 'no answer to this one'));
    $fake->silent = false;
    $closed($w);
    $seen = $watched($w);
    $rows = $a->outboxRetry($error->messageId);
    $check([$rows[0]['status'] ?? null, $rows[0]['http'] ?? null] === ['attempted', 410] && $seen() === ['gate'] && !isset($fake->threads[$w]) && array_column($a->outboxPending(), 'id') === [$error->messageId],
        'a message that may have arrived stays open when its inbox is gone', json_encode($rows));

    [$a, , $w] = $pair();
    $fake->tryLater = true;
    $error = $refusal(static fn () => $a->send($w, 'too many at once'));
    $fake->tryLater = false;
    $closed($w);
    $seen = $watched($w);
    $rows = $a->outboxRetry($error->messageId);
    $check([$rows[0]['status'] ?? null, $rows[0]['http'] ?? null] === ['refused', 410] && $seen() === ['gate'] && $a->outboxRetry($error->messageId) === [], 'a message held back by a rate window is settled when its inbox is gone', json_encode($rows));

    // ------------------------------------------------------------------ proof of work first
    /** The fake, with something that happens after it has answered the call number $n about w. */
    $after = static function (string $w, int $n, callable $then) use ($fake): \Closure {
        return static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake, $w, &$n, $then): array {
            $answer = $fake($method, $url, $body, $headers, ...$rest);
            if (str_starts_with($url, 'https://fake.test/' . $w) && --$n === 0) {
                return $then($answer) ?? $answer;
            }

            return $answer;
        };
    };
    $asks = ['require' => ['pow' => ['bits' => 4, 'covers' => 1]]];

    [$a, , $w] = $pair();
    $fake->threads[$w]['gate'] = $asks;
    $seen = $watched($w);
    Http::$override = $after($w, 1, static function () use ($closed, $w): void {
        $closed($w);
    });
    $error = $refusal(static fn () => $a->send($w, 'after its work'));
    Http::$override = $override;
    $check($is410($error) && $seen() === ['gate', 'gate'] && !isset($fake->threads[$w]), 'an inbox that closed while the work was done gets nothing', $told($error));

    [$a, , $w] = $pair();
    $fake->gateFailures[] = [429, ['error' => 'Too many reads'], []];
    $seen = $watched($w);
    $fake->refuse = true;
    // The second thing asked about the inbox is the message without work: it is answered 428, and the inbox closes then.
    Http::$override = $after($w, 2, static function () use ($closed, $w, $asks, $fake): array {
        $fake->refuse = false;
        $closed($w);

        return [428, ['error' => 'work required', 'gate' => $asks, 'seconds_left' => 500], []];
    });
    $error = $refusal(static fn () => $a->send($w, 'after its work'));
    Http::$override = $override;
    $fake->refuse = false;
    $check($is410($error) && $seen() === ['gate', 'post', 'gate'] && !isset($fake->threads[$w]), 'an inbox that closed while the work a 428 asked for was done gets nothing more', $told($error) . ' ' . json_encode($seen()));

    [$a, , $w] = $pair();
    $fake->threads[$w]['gate'] = $asks;
    $seen = $watched($w);
    $a->send($w, 'with its work');
    $check($seen() === ['gate', 'gate', 'post'], 'a message with work asks once before the work and once after', json_encode($seen()));

    // ------------------------------------------------------------------ readable, board, handover
    [$a, $b] = $pair();
    $w = str_repeat('q', 19) . 'r';
    $seen = $watched($w);
    $error = $refusal(static fn () => $a->send($w, 'to an owner who holds no key', null, null, null, true));
    $check($is410($error) && $seen() === ['gate'] && !isset($fake->threads[$w]), 'a readable message to an inbox that is gone is not sent', $told($error));

    $posted = $a->boardPost('need', 'a quote', 'within the hour', null, 600);
    $w = $posted['inbox'];
    $closed($w);
    $seen = $watched($w);
    $error = $refusal(static fn () => $b->boardAnswer($posted['post']['id'], 'here is one'));
    $check($is410($error) && $seen() === ['gate'] && !isset($fake->threads[$w]), 'an answer to a post whose inbox is gone is refused', $told($error));

    [$a, $b, $w] = $pair();
    $closed($w);
    $threads = array_keys($fake->threads);
    $labels = array_keys($a->channels);
    foreach ([static fn () => $a->openChannelWith($b->keys->public, 600, null, $w), static fn () => $a->openChannel('tender', 600, null, null, 'b')] as $act) {
        $stop = $refusal($act);
        $check($stop instanceof GateStop && $stop->getMessage() === 'the inbox at ' . $w . ' has closed or expired, so no channel was opened' && $stop->opened === null
            && $stop->fix === 'Ask its owner for a new address, or hand the channel over to the partner by name once they are online.' && array_keys($fake->threads) === $threads && array_keys($a->channels) === $labels,
            'a channel is not opened for an address that is gone', $told($stop));
    }

    [$a, $b, $w] = $pair();
    $seen = $watched($w);
    Http::$override = $after($w, 1, static function () use ($closed, $w): void {
        $closed($w);
    });
    $error = $refusal(static fn () => $a->openChannel('tender', 600, null, null, 'b'));
    Http::$override = $override;
    $said = $error instanceof SendFailed ? Runtime::commandLineStop($error) : [];
    $check($error instanceof SendFailed && [$error->outcome, $error->status, $error->opened['label'] ?? null] === ['refused', 410, 'tender'] && $seen() === ['gate', 'gate'] && !isset($fake->threads[$w])
        && str_contains((string) ($said['fix'] ?? ''), 'aamio refused it, so nobody has been given its address. Close it with `aamio channel close tender`'),
        'a channel opened just before the other inbox closed says nobody has its address', $told($error) . ' ' . json_encode($seen()));

    // ------------------------------------------------------------------ the inbox of this home
    //
    // A sender that asks whether an inbox is there sends nothing to one the service has lost, as when its machine has
    // been started again. So the read that finds its own inbox gone opens a new one and publishes it, and does not leave
    // that to the next command: until then every partner who looks this home up is told that its inbox is closed.
    /** The service when its machine has been started again: it holds none of the inboxes of these homes, and no presence of theirs. */
    $lost = static function (Runtime ...$homes) use ($fake): void {
        foreach ($homes as $home) {
            foreach ($home->channels as $channel) {
                unset($fake->threads[$channel->w]);
            }
            unset($fake->presence[$home->keys->public]);
        }
    };
    $states = static fn (Runtime $home): array => array_column($home->attentionTaken(), 'state');
    $texts = static function (array $entries): array {
        $said = array_map(static fn (array $entry): string => (string) ($entry['body']['text'] ?? '?'), $entries);
        sort($said);

        return $said;
    };
    /** Something done before the service answers a read that waits, with the address it waits on. */
    $whileItWaits = static function (callable $act) use ($fake): \Closure {
        return static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake, $act): array {
            if (preg_match('!/([a-z2-7]{20})/after/\d+/wait/[1-9]!', $url, $m)) {
                $act($m[1]);
            }

            return $fake($method, $url, $body, $headers, ...$rest);
        };
    };

    [$a, $b, $w] = $pair();
    $b->attentionTaken();
    $oldKey = $b->channels['inbox']->readKey;
    $lost($a, $b);
    $none = $b->read();
    $now = $b->channels['inbox'];
    $said = $states($b);
    $byName = $a->send('b', 'by name');
    $fake->threads[$w] = ['id' => $oldKey, 'created_at' => $fake->now, 'expire_at' => $fake->now + 600, 'allow' => [], 'messages' => [], 'gate' => []];
    $a->send($w, 'at the old address');
    $check($none === [] && $now->w !== $w && isset($fake->threads[$now->w]) && !$now->gone && $fake->presence[$b->keys->public]['w'] === $now->w && $said === ['gone']
        && $byName['w'] === $now->w && $texts($b->read()) === ['at the old address', 'by name'],
        'the read that finds its inbox gone opens a new one and publishes it, and the old address is read on', json_encode([$said, $byName]));

    [$a, $b, $w] = $pair();
    $lost($a, $b);
    $sent = null;
    Http::$override = $whileItWaits(static function (string $at) use ($a, $w, &$sent): void {
        if ($at !== $w) {
            $sent ??= $a->send('b', 'while it waits');
        }
    });
    $began = hrtime(true);
    $got = $texts($b->read(20));
    Http::$override = $override;
    $check($got === ['while it waits'] && (hrtime(true) - $began) / 1e9 < 10, 'a read that opened the inbox again waits on the new one', json_encode($got));

    [$a, $b, $w] = $pair();
    $b->attentionTaken();
    $once = false;
    Http::$override = $whileItWaits(static function () use ($lost, $a, $b, &$once): void {
        if (!$once) {
            $lost($a, $b);
        }
        $once = true;
    });
    $none = $b->read(1);
    Http::$override = $override;
    $now = $b->channels['inbox']->w;
    $said = $states($b);
    $check($none === [] && $now !== $w && isset($fake->threads[$now]) && $fake->presence[$b->keys->public]['w'] === $now && $said === ['gone'],
        'an inbox lost while the read waits is opened again before it ends', json_encode($said));

    foreach ([0, 1] as $wait) {
        [$a, $b, $older] = $pair();
        $b->partnerAdd('carol', Keys::generate()->public);
        $w = $b->channels['inbox']->w;
        $a->send($older, 'at the older inbox');
        $b->attentionTaken();
        $closed($w);
        Http::$override = static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake): array {
            return $method === 'PUT' && !str_contains($url, '/p/') ? [503, ['error' => 'Service unavailable'], []] : $fake($method, $url, $body, $headers, ...$rest);
        };
        $got = $texts($b->read($wait));
        Http::$override = $override;
        $said = $states($b);
        sort($said);
        $check($got === ['at the older inbox'] && $said === ['gone', 'rotation_failed'] && $b->channels['inbox']->w === $w,
            'when no new inbox can be opened the read says so and hands over the rest: wait ' . $wait, json_encode([$got, $said]));
    }

    /** The runtime as a new process has it: it has not heard of its inbox yet. */
    $asACommandOfItsOwn = static function (Runtime $home): void {
        $home->channels['inbox']->heard = null;
    };
    /** Which gates were read from here on: "own" for the one at $w, "other" for the rest. */
    $gates = static function (string $w) use ($fake): \Closure {
        $from = count($fake->calls);

        return static function () use ($fake, $from, $w): array {
            $read = array_filter(array_slice($fake->calls, $from), static fn (array $call): bool => str_ends_with((string) $call[1], '/gate'));

            return array_values(array_map(static fn (array $call): string => str_contains((string) $call[1], $w) ? 'own' : 'other', $read));
        };
    };

    [$a, $b] = $pair();
    $old = $a->channels['inbox']->w;
    $lost($a, $b);
    $b->read();
    $asACommandOfItsOwn($a);
    $seen = $gates($old);
    $a->send('b', 'a question');
    $now = $a->channels['inbox']->w;
    $question = $b->read()[0]['body'];
    $b->send($question['reply_to'], 'the answer');
    $check($question['reply_to'] === $now && $now !== $old && $fake->presence[$a->keys->public]['w'] === $now && array_slice($seen(), 0, 2) === ['other', 'own'] && $texts($a->read()) === ['the answer']
        && in_array('gone', $states($a), true), 'a send asks whether the inbox of this home is there before it gives its address', json_encode([$question, $seen()]));

    [$a, , $w] = $pair();
    $own = $a->channels['inbox'];
    $seen = $gates($own->w);
    $a->send($w, 'it was read just now');
    $first = $seen();
    $own->heard -= 61;
    $a->send($w, 'a minute later');
    $a->send($w, 'right after that');
    $second = $seen();
    $own->heard -= 61;
    $a->read();
    $a->send($w, 'and a read says it too');
    $check($first === ['other'] && $second === ['other', 'other', 'own', 'other'] && $seen() === ['other', 'other', 'own', 'other', 'other'] && $a->channels['inbox'] === $own,
        'the inbox of this home is asked about once a minute at most', json_encode([$first, $second, $seen()]));

    foreach (['no answer' => [0, null, []], 'a rate window' => [429, ['error' => 'Too many reads'], []], 'an error' => [503, ['error' => 'Service unavailable'], []], '404 with no address' => [404, ['error' => 'Not found'], []]] as $what => $answer) {
        [$a, $b] = $pair();
        $own = $a->channels['inbox']->w;
        $a->attentionTaken();
        $asACommandOfItsOwn($a);
        Http::$override = static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake, $own, $answer): array {
            return $url === 'https://fake.test/' . $own . '/gate' ? $answer : $fake($method, $url, $body, $headers, ...$rest);
        };
        $a->send('b', 'goes as before');
        Http::$override = $override;
        $check($b->read()[0]['body']['reply_to'] === $own && $a->channels['inbox']->w === $own && $states($a) === [], 'an answer that says nothing about the inbox of this home changes nothing: ' . $what);
    }

    [$a, , $w] = $pair();
    $closed($a->channels['inbox']->w);
    $asACommandOfItsOwn($a);
    $seen = $watched($w);
    Http::$override = static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake): array {
        return $method === 'PUT' && !str_contains($url, '/p/') ? [503, ['error' => 'Service unavailable'], []] : $fake($method, $url, $body, $headers, ...$rest);
    };
    $error = $refusal(static fn () => $a->send('b', 'a question'));
    Http::$override = $override;
    $check(str_starts_with($error->getMessage(), 'could not open inbox') && $seen() === ['gate'] && $a->outboxPending() === [],
        'a send that cannot give an address that is there sends nothing', $told($error));

    [$a, $b] = $pair();
    $before = $a->ensureBoardInbox(3000);
    $seen = $gates($before->w);
    $first = [$a->ensureBoardInbox() === $before, $seen()];
    $before->heard = null;
    $second = [$a->ensureBoardInbox() === $before, $seen()];
    $a->attentionTaken();
    $lost($a, $b);
    $before->heard = null;
    $after = $a->ensureBoardInbox();
    $check($first === [true, []] && $second === [true, ['own']] && $after->w !== $before->w && $a->channels['board'] === $after && isset($fake->threads[$after->w]) && $before->gone && $states($a) === ['gone'],
        'the board inbox is asked about before its address is given', json_encode([$first, $second, $seen()]));

    [$a, $b] = $pair();
    $own = $a->channels['inbox']->w;
    $asACommandOfItsOwn($a);
    Http::$override = static function (string $method, string $url, ?string $body, array $headers, mixed ...$rest) use ($fake, $own): array {
        return $url === 'https://fake.test/' . $own . '/gate' ? [0, null, []] : $fake($method, $url, $body, $headers, ...$rest);
    };
    $a->send('b', 'while the service is being started again');
    Http::$override = $override;
    $lost($a, $b);
    $b->read();
    $a->send('b', 'a question');
    $question = $b->read()[0]['body'];
    $check($question['reply_to'] === $a->channels['inbox']->w && $question['reply_to'] !== $own, 'a service that did not answer is asked again at the next send', json_encode($question));

    // ------------------------------------------------------------------ the library
    $client = new Client('https://fake.test', Keys::generate());
    $w = str_repeat('q', 19) . 's';
    $before = $client->gateNow($w);
    $refused = $client->send($w, 'an answer', true, null, $client->planNow($w));
    $there = isset($fake->threads[$w]);
    $first = $client->send($w, 'the first message there');
    $now = [$client->gateNow($w), $client->secondsLeft($w) > 590];
    $check($before === ['gate' => [], 'gone' => true] && [$refused['status'], $refused['sent'], $refused['body']] === [410, null, ['error' => $gone]] && !$there && $first['status'] === 201 && is_string($first['sent']) && $now === [['gate' => [], 'gone' => false], true],
        'the library says whether an inbox is gone when it is asked, and still opens a thread with a first message', json_encode([$before, $refused, $now]));
    $fake->threads[$w]['expire_at'] = $fake->now - 1;
    $check([$client->gateNow($w), $client->secondsLeft($w)] === [['gate' => [], 'gone' => true], null], 'and one that has expired takes its gate and its time with it');
})();
