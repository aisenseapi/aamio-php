<?php

declare(strict_types=1);

/*
 * Discovery on contract 2: a signed card over the local network, sent in one datagram and heard for a while. The
 * process is called as the core calls it, with the network and the clock in the test's hands, then with real sockets
 * on this machine's loopback, and the real package through the core. Nothing here leaves the machine. The same checks
 * as aamio-python's tests/test_discovery.py and the Node runtime's addons/discovery/test.
 *
 * Included by the core's tests/runtime.php, with $root, $check, $childPhp and $cliRun in scope.
 */

require_once dirname(__DIR__) . '/autoload.php';

use Aamio\AddonProcess;
use Aamio\Addons;
use Aamio\Discovery\Card;
use Aamio\Discovery\Datagrams;
use Aamio\Discovery\Process;
use Aamio\McpServer;

echo "discovery: the process\n";

(static function () use ($root, $check, $childPhp, $cliRun): void {
    $proofs = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/tests/card_vectors.json'), true, 512, JSON_THROW_ON_ERROR)['proof'];
    $signed = null;
    $wrong = null;
    foreach ($proofs['cases'] as $case) {
        if ($case['id'] === 'valid') {
            $signed = $case;
        } elseif ($case['id'] === 'wrong_signer') {
            $wrong = $case['proof'];
        }
    }
    $now = $signed['now'];
    $knocks = ['version' => '0.4.8', 'runtime' => 'php', 'contact' => 1];
    $request = static fn (string $kind, string $call, array $arguments = [], ?array $core = null): array => ['aamio_addon' => 2, 'kind' => $kind, 'name' => $call, 'arguments' => $arguments,
        'subject' => null, 'own_key' => null, 'state_dir' => null, 'deadline_seconds' => 90, 'aamio' => $core ?? ['version' => '0.4.8', 'runtime' => 'php']];
    // The network as the process sees it: what was sent, and what a listening hears.
    $network = static function (array $heard = [], ?\Throwable $error = null, ?array $afterMs = null): \stdClass {
        $net = (object) ['sent' => [], 'listened' => [], 'heard' => $heard, 'error' => $error, 'afterMs' => $afterMs];
        $net->send = static function (string $data, string $host, int $port, ?string $source = null, bool $broadcast = false, int $repeat = 1, int $interval = 1) use ($net): int {
            if ($net->error !== null) {
                throw $net->error;
            }
            $net->sent[] = ['data' => $data, 'host' => $host, 'port' => $port, 'source' => $source, 'broadcast' => $broadcast, 'repeat' => $repeat, 'interval' => $interval];

            return $repeat;
        };
        $net->listen = static function (string $bind, int $port, int $seconds, ?array $within = null) use ($net): array {
            if ($net->error !== null) {
                throw $net->error;
            }
            $net->listened[] = [$bind, $port, $seconds, $within === null ? null : $within['address'] . '/' . $within['prefix']];

            return ['bound' => [$bind . ':' . $port], 'heard' => $net->heard, 'received' => count($net->heard), 'ignored' => 0, 'reasons' => []]
                + ($net->afterMs !== null ? ['after_ms' => $net->afterMs] : []);
        };

        return $net;
    };
    $run = static fn (array $asked, \stdClass $net, int $at = 0): array => Process::handle($asked, ['send' => $net->send, 'receive' => $net->listen, 'clock' => static fn (): int => $at !== 0 ? $at : $now]);
    $datagram = static fn (?string $text = null, ?string $proof = null): string => Datagrams::cardDatagram($text ?? $signed['card'], $proof ?? $signed['proof']);

    $probe = $run(['aamio_addon' => 2, 'kind' => 'probe'], $network());
    $other = $run(['aamio_addon' => 1, 'kind' => 'command', 'name' => 'listen'], $network());
    $unknown = $run($request('command', 'scan'), $network());
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/aamio-addon.json'), true);
    $check($probe === ['result' => ['ok' => true, 'name' => 'discovery', 'version' => Process::VERSION, 'aamio_addon' => 2], 'exit_code' => 0, 'is_error' => false]
        && $other['result']['reason'] === 'not_contract_2' && $unknown['result']['reason'] === 'unknown_call' && ($manifest['version'] ?? null) === Process::VERSION,
        'a probe names the add-on, and a request on another contract or for another call is refused');

    foreach ([['command', 'announce'], ['tool', 'aamio_addon_discovery_announce']] as [$kind, $call]) {
        $net = $network();
        $said = $run($request($kind, $call, ['card' => $signed['card'], 'proof' => $signed['proof'], 'to' => '192.168.1.31', 'source' => '192.168.1.20', 'port' => '47500', 'repeat' => 3, 'interval' => '2']), $net);
        $check($said['exit_code'] === 0 && $said['result']['status'] === 'sent' && $said['result']['to'] === '192.168.1.31:47500' && $said['result']['datagrams'] === 3
            && $said['result']['bytes'] === strlen($datagram()) && $said['result']['card'] === Card::read($signed['card'])
            && $net->sent === [['data' => "AC1\n" . $signed['card'] . "\n" . $signed['proof'], 'host' => '192.168.1.31', 'port' => 47500, 'source' => '192.168.1.20', 'broadcast' => false, 'repeat' => 3, 'interval' => 2]],
            'a signed card goes in one datagram to one machine: ' . $kind, json_encode($said));
    }

    $wrongs = [];
    foreach ([['192.168.1.20/24', '192.168.1.255'], ['192.168.1.20/25', '192.168.1.127'], ['192.168.0.200/23', '192.168.1.255'], ['10.1.2.3/8', '10.255.255.255'], ['172.16.5.9/30', '172.16.5.11']] as [$cidr, $broadcast]) {
        $net = $network();
        $said = $run($request('command', 'announce', ['card' => $signed['card'], 'proof' => $signed['proof'], 'broadcast' => $cidr]), $net);
        if ($said['exit_code'] !== 0 || $said['result']['to'] !== $broadcast . ':47475' || [$net->sent[0]['host'], $net->sent[0]['source'], $net->sent[0]['broadcast']] !== [$broadcast, explode('/', $cidr)[0], true]) {
            $wrongs[] = $cidr;
        }
    }
    $check($wrongs === [], 'a broadcast goes to the broadcast address the prefix gives, and never one guessed', implode(', ', $wrongs));

    $wrongs = [];
    foreach ([
        [[], 'invalid_target'], [['to' => '192.168.1.31', 'broadcast' => '192.168.1.20/24'], 'invalid_target'], [['broadcast' => '192.168.1.20/24', 'source' => '192.168.1.20'], 'invalid_source'],
        [['to' => '8.8.8.8'], 'invalid_to'], [['to' => '0.0.0.0'], 'invalid_to'], [['to' => '224.0.0.1'], 'invalid_to'], [['to' => 'printer.local'], 'invalid_to'],
        [['to' => '100.64.0.1'], 'invalid_to'], [['to' => '192.168.01.31'], 'invalid_to'], [['to' => '192.168.1.31', 'source' => '8.8.4.4'], 'invalid_source'],
        [['broadcast' => '192.168.1.20'], 'invalid_broadcast'], [['broadcast' => '192.168.1.20/255.255.255.0'], 'invalid_broadcast'], [['broadcast' => '192.168.01.20/24'], 'invalid_broadcast'],
        [['broadcast' => '192.168.1.20/31'], 'invalid_broadcast'], [['broadcast' => '192.168.1.255/24'], 'invalid_broadcast'], [['broadcast' => '192.168.1.0/24'], 'invalid_broadcast'],
        [['broadcast' => '127.0.0.1/8'], 'invalid_broadcast'], [['broadcast' => '8.8.8.8/24'], 'invalid_broadcast'], [['to' => '192.168.1.31', 'port' => '0'], 'invalid_port'],
        [['to' => '192.168.1.31', 'port' => 65536], 'invalid_port'], [['to' => '192.168.1.31', 'repeat' => 11], 'invalid_repeat'], [['to' => '192.168.1.31', 'interval' => '31'], 'invalid_interval'],
    ] as [$arguments, $reason]) {
        $net = $network();
        $said = $run($request('command', 'announce', ['card' => $signed['card'], 'proof' => $signed['proof']] + $arguments), $net);
        if ($said['exit_code'] !== 2 || ($said['result']['reason'] ?? null) !== $reason || !str_ends_with($said['result']['fix'] ?? '', 'Nothing was sent.') || $net->sent !== []) {
            $wrongs[] = json_encode($arguments) . ' ' . json_encode($said['result']);
        }
    }
    $check($wrongs === [], 'an address, a port or a count that cannot be used sends nothing', implode('; ', $wrongs));

    $wrongs = [];
    foreach ([
        [['card' => 'aamio:scope/k7rq2m4xw5tbz3yd6ena', 'proof' => $signed['proof']], $now, 'card_invalid_proof'], [['card' => $signed['card']], $now, 'card_unverified'],
        [['card' => $signed['card'], 'proof' => $wrong], $now, 'card_invalid_proof'], [['card' => $signed['card'], 'proof' => $signed['proof']], 2000000000, 'card_expired'],
        [['card' => 'not a card', 'proof' => $signed['proof']], $now, 'invalid_card'], [['card' => 7, 'proof' => $signed['proof']], $now, 'invalid_card'],
    ] as [$arguments, $at, $reason]) {
        $net = $network();
        $said = $run($request('command', 'announce', ['to' => '192.168.1.31'] + $arguments), $net, $at);
        if ($said['exit_code'] !== 2 || ($said['result']['reason'] ?? null) !== $reason || $net->sent !== []) {
            $wrongs[] = $reason . ' ' . json_encode($said['result']);
        }
    }
    $check($wrongs === [], 'only a signed card that is good is announced', implode('; ', $wrongs));

    $said = $run($request('command', 'announce', ['card' => $signed['card'], 'proof' => $signed['proof'], 'to' => '192.168.1.31']), $network([], new \RuntimeException('Network is unreachable')));
    $check($said['exit_code'] === 5 && $said['result']['reason'] === 'not_sent' && str_contains($said['result']['fix'], 'Network is unreachable'), 'a datagram the system would not send is said as unreachable');

    $otherCard = 'aamio:scope/m2n3p4q5r6s7t2u3v4w5?t=1900000000';
    $heard = [['192.168.1.31:51000', $datagram()], ['192.168.1.31:51000', $datagram()], ['192.168.1.40:52000', $datagram()], ['192.168.1.41:53000', $datagram(null, $wrong)],
        ['192.168.1.42:54000', "AC1\n" . $otherCard . "\n" . $signed['proof']], ['192.168.1.43:55000', 'hello'], ['192.168.1.44:56000', "AC1\nnot a card\n" . $signed['proof']],
        ['192.168.1.45:57000', "AC1\n" . $signed['card']], ['192.168.1.46:58000', "AC1\n\xff\xfe\n"]];
    $net = $network($heard);
    $said = $run($request('command', 'listen', ['bind' => '192.168.1.20', 'broadcast' => '192.168.1.20/24', 'seconds' => '20'], $knocks), $net);
    $result = $said['result'];
    [$verified, $wrongCard, $unsigned] = $result['cards'] + [null, null, null];
    $check($net->listened === [['192.168.1.20', 47475, 20, '192.168.1.0/24']] && $said['exit_code'] === 0 && $result['status'] === 'heard' && $result['bound'] === ['192.168.1.20:47475'] && $result['seconds'] === 20
        && $verified['signature'] === 'verified' && $verified['heard_from'] === ['192.168.1.31:51000', '192.168.1.40:52000'] && $verified['signed_by'] === Card::read($signed['card'])['key']
        && $verified['signed'] === ['card' => $signed['card'], 'proof' => $signed['proof']] && $verified['card'] === Card::read($signed['card'])
        && str_contains($verified['note'], 'untrusted input') && str_contains($verified['note'], 'says nothing of whose key it is')
        && $verified['knock'] === 'aamio poke send --card "' . $signed['card'] . '" --proof ' . $signed['proof'] . ' knocks on whoever made the card: they see your poke and may answer once, sealed to your key.'
        && $wrongCard['signature'] === 'invalid_proof' && $wrongCard['heard_from'] === ['192.168.1.41:53000'] && !isset($wrongCard['signed']) && !isset($wrongCard['knock'])
        && $unsigned['signature'] === 'invalid_proof' && $unsigned['card']['address'] === 'm2n3p4q5r6s7t2u3v4w5' && !isset($unsigned['knock'])
        && $result['received_datagrams'] === 9 && $result['ignored_datagrams'] === 4 && $result['ignored_reasons'] === ['not_a_card' => 3, 'not_understood' => 1],
        'cards heard come back once each with what their proof says', json_encode($result));

    $net = $network([['192.168.1.31:51000', $datagram()]]);
    $plain = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $net);
    $tool = $run($request('tool', 'aamio_addon_discovery_listen', ['bind' => '192.168.1.20'], $knocks), $net);
    $check(!isset($plain['result']['cards'][0]['knock']) && str_starts_with($tool['result']['cards'][0]['knock'] ?? '', 'aamio_poke_send with the card and the proof in signed'),
        'a card is told how to knock only to a core that knocks, and in its own words over MCP');

    $expires = Card::read($signed['card'])['expires_at'];
    $still = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $net, $expires + 120);
    $ended = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $net, $expires + 121);
    $check($still['result']['status'] === 'heard' && $ended['exit_code'] === 3 && $ended['result']['status'] === 'nothing_heard' && $ended['result']['ignored_reasons'] === ['card_expired' => 1]
        && str_contains($ended['result']['note'], 'No card was heard in 10 seconds'), 'a card that ended is passed over two minutes after its time');

    $wrongs = [];
    foreach ([[[], 'invalid_bind'], [['bind' => '0.0.0.0'], 'invalid_bind'], [['bind' => '8.8.8.8'], 'invalid_bind'], [['bind' => '192.168.1.20', 'broadcast' => '192.168.1.21/24'], 'invalid_broadcast'],
        [['bind' => '192.168.1.20', 'seconds' => 61], 'invalid_seconds'], [['bind' => '192.168.1.20', 'seconds' => '0'], 'invalid_seconds'], [['bind' => '192.168.1.20', 'port' => 'x'], 'invalid_port']] as [$arguments, $reason]) {
        $net = $network();
        $said = $run($request('command', 'listen', $arguments), $net);
        if ($said['exit_code'] !== 2 || ($said['result']['reason'] ?? null) !== $reason || $net->listened !== []) {
            $wrongs[] = $reason . ' ' . json_encode($said['result']);
        }
    }
    $check($wrongs === [], 'a listening on an address that cannot be used hears nothing', implode('; ', $wrongs));
    $said = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $network([], new \RuntimeException('Address already in use')));
    $check($said['exit_code'] === 5 && $said['result']['reason'] === 'cannot_listen' && str_contains($said['result']['fix'], 'another program holds the port'), 'a port that cannot be listened on is said as unreachable');

    // A poke on the local network (step 4b): made and signed by the core, carried here as it is.
    $knock = "AK1\n{\"v\":1}\n" . str_repeat('s', 86);
    $net = $network();
    $said = $run($request('command', 'knock', ['knock' => $knock, 'to' => '192.168.1.31', 'repeat' => '3']), $net);
    $wrongs = [];
    foreach ([[['knock' => "AC1\nnot a knock", 'to' => '192.168.1.31'], 'invalid_knock'], [['knock' => $knock . str_repeat('x', 2048), 'to' => '192.168.1.31'], 'invalid_knock'],
        [['knock' => $knock], 'invalid_to'], [['knock' => $knock, 'to' => '8.8.8.8'], 'invalid_to'], [['knock' => $knock, 'to' => '192.168.1.31', 'port' => '0'], 'invalid_port']] as [$arguments, $reason]) {
        $refusedNet = $network();
        $refused = $run($request('command', 'knock', $arguments), $refusedNet);
        if ($refused['exit_code'] !== 2 || ($refused['result']['reason'] ?? null) !== $reason || $refusedNet->sent !== []) {
            $wrongs[] = $reason . ' ' . json_encode($refused['result']);
        }
    }
    $tool = $run($request('tool', 'aamio_addon_discovery_knock', ['knock' => $knock, 'to' => '192.168.1.31']), $network());
    $check($said['exit_code'] === 0 && $said['result']['status'] === 'sent' && $said['result']['to'] === '192.168.1.31:47475' && $said['result']['datagrams'] === 3
        && str_contains($said['result']['note'], 'aamio poke hear')
        && $net->sent === [['data' => $knock, 'host' => '192.168.1.31', 'port' => 47475, 'source' => null, 'broadcast' => false, 'repeat' => 3, 'interval' => 1]]
        && $wrongs === [] && ($tool['result']['reason'] ?? null) === 'unknown_call', 'a knock the core made goes as it is to one machine, and only on the command line', implode('; ', $wrongs));

    $heard = [['192.168.1.31:51000', $knock], ['192.168.1.31:51000', $knock], ['192.168.1.40:52000', $knock], ['192.168.1.41:53000', "AK1\n" . str_repeat("\xff", 10)],
        ['192.168.1.42:54000', "AK1\n" . str_repeat('x', 2048)]];
    $result = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $network($heard))['result'];
    $plain = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $network([['192.168.1.31:51000', $datagram()]]))['result'];
    $check($result['status'] === 'heard' && $result['cards'] === [] && ($result['knocks'] ?? null) === [['knock' => $knock, 'heard_from' => ['192.168.1.31:51000', '192.168.1.40:52000']]]
        && str_contains($result['knocks_note'] ?? '', 'aamio poke hear') && $result['ignored_reasons'] === ['not_a_card' => 2] && !isset($plain['knocks']) && !isset($plain['knocks_note']),
        'knocks heard come back as text for the core, and count as heard', json_encode($result));

    // A core whose clock is not trusted counts a poke's time from when it came, so the add-on says it: the milliseconds from
    // the start of the listening to the first time each poke was heard. A receiver that gives no times gives none, and neither
    // does one whose times do not fit what it heard (a review of 13 December 2026).
    $timedHeard = [['192.168.1.31:51000', $knock], ['192.168.1.40:52000', $knock], ['192.168.1.31:51000', $datagram()]];
    $timed = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $network($timedHeard, null, [1250, 4000, 4100]))['result'];
    $wrongs = [];
    foreach ([null, [1250, 4000], [-1, 4000, 4100], ['1250', 4000, 4100], [true, 4000, 4100], [1.5, 4000, 4100]] as $times) {
        $untimed = $run($request('command', 'listen', ['bind' => '192.168.1.20']), $network($timedHeard, null, $times))['result'];
        if (($untimed['knocks'] ?? null) !== [['knock' => $knock, 'heard_from' => ['192.168.1.31:51000', '192.168.1.40:52000']]]) {
            $wrongs[] = json_encode($times);
        }
    }
    $check(($timed['knocks'] ?? null) === [['knock' => $knock, 'heard_from' => ['192.168.1.31:51000', '192.168.1.40:52000'], 'heard_after_ms' => 1250]] && $wrongs === [],
        'the add-on says when each poke was first heard, counted from the start of the listening, and nothing where it cannot tell', json_encode([$timed['knocks'] ?? null, $wrongs]));

    $cardNet = $network([['192.168.1.31:51000', $datagram()]]);
    $before = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $knocks), $cardNet, $expires - 1)['result']['cards'][0];
    $wrongs = [];
    foreach ([$expires, $expires + 1, $expires + 120] as $at) {
        $item = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $knocks), $cardNet, $at)['result']['cards'][0];
        if ($item['signature'] !== 'verified' || isset($item['knock']) || !str_contains($item['note'], 'It has ended') || str_contains($item['note'], 'good until')) {
            $wrongs[] = (string) $at;
        }
    }
    $check(isset($before['knock']) && str_contains($before['note'], 'It is good until') && !str_contains($before['note'], 'ended') && $wrongs === [],
        'a card heard after its end is shown without a way to knock on it', implode(', ', $wrongs));

    // A core whose owner does not trust its clock says so. The end of a card with a place on the local network is left to the
    // machine that made it, which checks a poke sent with it there (step 4d of first contact). One with no place there goes
    // through the board, where the core judges its end by this clock, so once it has ended by it, it is shown with no way to
    // knock and what to do instead (a review of 13 December 2026).
    $untrusted = $knocks + ['clock' => 'untrusted'];
    $whateverKeys = \Aamio\Keys::fromSeedHex(str_repeat('40', 32));
    $whatever = \Aamio\Cards::text('k7rq2m4xw5tbz3yd6ena', $whateverKeys->public, $now + 600, 'field', ['lan:192.168.1.31:47476']);
    $whateverNet = $network([['192.168.1.31:51000', $datagram($whatever, \Aamio\Cards::proof($whateverKeys, $whatever))]]);
    $wrongs = [];
    foreach ([$now + 599, $now + 600, $now + 721, $now + 10 ** 6] as $at) {
        $cards = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $untrusted), $whateverNet, $at)['result']['cards'];
        $item = $cards[0] ?? ['note' => '', 'knock' => ''];
        if (count($cards) !== 1 || !str_contains($item['knock'] ?? '', '--over lan') || !str_contains($item['note'], 'not trusted') || str_contains($item['note'], 'good until') || str_contains($item['note'], 'It has ended')) {
            $wrongs[] = 'placed ' . $at;
        }
    }
    $before = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $untrusted), $cardNet, $expires - 1)['result']['cards'][0] ?? [];
    if (!str_starts_with($before['knock'] ?? '', 'aamio poke send') || str_contains($before['knock'] ?? '', '--over lan') || !str_contains($before['note'] ?? '', 'good until')) {
        $wrongs[] = 'plain before its end';
    }
    foreach ([$expires, $expires + 121, $expires + 10 ** 6] as $at) {
        foreach ([['command', 'listen'], ['tool', 'aamio_addon_discovery_listen']] as [$kind, $call]) {
            $item = $run($request($kind, $call, ['bind' => '192.168.1.20'], $untrusted), $cardNet, $at)['result']['cards'][0] ?? ['note' => ''];
            if (isset($item['knock']) || !str_contains($item['note'], "ended by this machine's clock, which is not trusted") || !str_contains($item['note'], 'set the clock')) {
                $wrongs[] = 'plain ' . $at . ' ' . $kind;
            }
        }
    }
    $passed = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $knocks), $cardNet, $expires + 121)['result'];
    $check($wrongs === [] && $passed['cards'] === [] && $passed['ignored_reasons'] === ['card_expired' => 1],
        'a card heard by a machine whose clock is not trusted is shown and offered whatever its end where it names a place on the local network, judged by this clock where it names none, and passed over long after it by one whose clock is trusted',
        implode(', ', $wrongs) . ' ' . json_encode($passed));

    // Through the board the end of a card is judged by this clock, so the advice for a card shown whatever its end goes over
    // the local network, where the machine that made the card judges it. Over MCP a poke goes through the board.
    $placeKeys = \Aamio\Keys::fromSeedHex(str_repeat('40', 32));
    $placed = \Aamio\Cards::text('k7rq2m4xw5tbz3yd6ena', $placeKeys->public, $now + 600, 'field', ['lan:192.168.1.31:47476']);
    $placedProof = \Aamio\Cards::proof($placeKeys, $placed);
    $placedNet = $network([['192.168.1.31:51000', $datagram($placed, $placedProof)]]);
    $heardThere = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $untrusted), $placedNet, $now + 10 ** 6)['result']['cards'][0] ?? [];
    $heardTrusted = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $knocks), $placedNet, $now)['result']['cards'][0] ?? [];
    $heardTool = $run($request('tool', 'aamio_addon_discovery_listen', ['bind' => '192.168.1.20'], $untrusted), $placedNet, $now + 10 ** 6)['result']['cards'][0] ?? [];
    $heardPlain = $run($request('command', 'listen', ['bind' => '192.168.1.20'], $untrusted), $cardNet, $now)['result']['cards'][0] ?? [];
    $check(str_starts_with($heardThere['knock'] ?? '', 'aamio poke send --card "' . $placed . '" --proof ' . $placedProof . ' --over lan knocks on whoever made the card, on the local network')
        && str_starts_with($heardTrusted['knock'] ?? '', 'aamio poke send --card "' . $placed . '" --proof ' . $placedProof . ' knocks')
        && ($heardTool['knock'] ?? null) === 'A poke on the local network goes from the command line only: ' . ($heardThere['knock'] ?? '')
        && isset($heardPlain['knock']) && !str_contains($heardPlain['knock'], '--over lan'),
        'on a machine whose clock is not trusted the advice knocks over the local network where the card names a place, on the command line also over MCP, and nowhere else', json_encode([$heardThere['knock'] ?? null, $heardTrusted['knock'] ?? null, $heardTool['knock'] ?? null, $heardPlain['knock'] ?? null]));

    $wrongs = [];
    foreach ([['announce', ['card' => $signed['card'], 'proof' => $signed['proof'], 'to' => '192.168.1.31']], ['knock', ['knock' => $knock, 'to' => '192.168.1.31']]] as [$call, $arguments]) {
        foreach ([[0, 'not_sent'], [2, 'partial_send']] as [$went, $reason]) {
            $stopped = $run($request('command', $call, ['repeat' => '3'] + $arguments), $network([], new \Aamio\Discovery\NotAllSent('Network is unreachable', $went)));
            if ($stopped['exit_code'] !== 5 || ($stopped['result']['reason'] ?? null) !== $reason || ($stopped['result']['datagrams'] ?? null) !== $went
                || str_contains($stopped['result']['fix'], 'may have been heard') !== ($went > 0)) {
                $wrongs[] = $call . ' ' . $reason . ' ' . json_encode($stopped['result']);
            }
        }
        $fitNet = $network();
        $fits = $run($request('command', $call, ['repeat' => '10', 'interval' => '9'] + $arguments), $fitNet);
        $longNet = $network();
        $long = $run($request('command', $call, ['repeat' => '10', 'interval' => '10'] + $arguments), $longNet);
        $asked = $request('command', $call, ['repeat' => '4', 'interval' => '10'] + $arguments);
        $asked['deadline_seconds'] = 30;
        $ownNet = $network();
        $own = $run($asked, $ownNet);
        if ($fits['exit_code'] !== 0 || count($fitNet->sent) !== 1 || ($long['result']['reason'] ?? null) !== 'too_long' || $longNet->sent !== []
            || ($own['result']['reason'] ?? null) !== 'too_long' || $ownNet->sent !== []) {
            $wrongs[] = $call . ' time ' . json_encode([$fits['result'], $long['result'], $own['result']]);
        }
    }
    $check($wrongs === [], 'a send that stopped says whether anything went, and datagrams that would outlast the call are not begun', implode('; ', $wrongs));
    try {
        Datagrams::send(str_repeat('x', 70000), '127.0.0.1', 9, null, false, 2, 0);
        $turnedDown = null;
    } catch (\Aamio\Discovery\NotAllSent $stop) {
        $turnedDown = $stop->sent;
    }
    $check($turnedDown === 0, 'the system turning a datagram down is said with how many went', var_export($turnedDown, true));

    // Real sockets on the loopback: a port nothing holds now, as a probe bound to port 0 is given.
    $probe = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
    $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
    fclose($probe);
    // A second listener cannot share the port in aamio-python and the Node runtime. PHP binds a UDP socket so that a second
    // one can share its port whatever it is asked: so_reuseaddr false changed nothing on Windows with PHP 8.5, nor in WSL
    // with PHP 8.1 (12 December 2026). The README says to give each listener on one machine a port of its own.
    echo "  skip  one listener alone on a port: PHP lets a second one share it\n";
    // A child sends a datagram that is too large and the card half a second after it starts, while this process listens.
    $sender = $root . DIRECTORY_SEPARATOR . 'discovery-sender.php';
    file_put_contents($sender, '<?php require ' . var_export(dirname(__DIR__) . '/autoload.php', true) . '; usleep(500000); '
        . '\Aamio\Discovery\Datagrams::send(str_repeat("x", \Aamio\Discovery\Datagrams::MAX_DATAGRAM + 1), "127.0.0.1", ' . $port . '); '
        . 'echo json_encode(\Aamio\Discovery\Process::handle(["aamio_addon" => 2, "kind" => "command", "name" => "announce", "arguments" => ["card" => ' . var_export($signed['card'], true)
        . ', "proof" => ' . var_export($signed['proof'], true) . ', "to" => "127.0.0.1", "port" => "' . $port . '", "repeat" => 2]], ["clock" => static fn (): int => ' . $now . ']));');
    $child = proc_open(array_merge($childPhp, [$sender]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $got = Datagrams::listen('127.0.0.1', $port, 3);
    $sent = json_decode((string) stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($child);
    $cards = array_values(array_filter($got['heard'], static fn (array $one): bool => $one[1] === $datagram()));
    $after = $got['after_ms'] ?? null;
    $check(is_array($after) && count($after) === count($got['heard']) && array_filter($after, static fn (mixed $one): bool => !is_int($one) || $one < 0 || $one > 3500) === []
        && $after === array_values(array_map('intval', $after)) && ($after === [] || $after == (static function (array $all): array { sort($all); return $all; })($after)),
        'a listening says when each datagram it keeps came, in milliseconds from its start and in the order they came', json_encode($after));
    $check(($sent['exit_code'] ?? null) === 0 && ($sent['result']['datagrams'] ?? null) === 2 && $got['received'] === 3 && $got['reasons'] === ['too_large' => 1] && count($cards) === 2
        && str_starts_with($cards[0][0], '127.0.0.1:'), 'a card announced on the loopback is heard, and a datagram larger than the most is counted and passed over', json_encode([$sent, $got['reasons'], $got['received']]));

    // The real package, through the core.
    putenv('AAMIO_ADDONS=' . dirname(__DIR__));
    Addons::reset();
    AddonProcess::resetLimits();
    $cli = static fn (array $words, string $home): array => $cliRun(array_merge($childPhp, [dirname(__DIR__, 3) . '/bin/aamio', '--home', $home, '--host', 'https://fake.test', '--no-archive'], $words));
    $home = $root . DIRECTORY_SEPARATOR . 'discovery-home';
    [$code, $out] = $cli(['addon', 'list'], $home);
    $row = json_decode($out, true)['addons'][0] ?? [];
    $tools = [];
    foreach (Addons::tools(McpServer::coreTools()) as $tool) {
        $tools[$tool['name']] = $tool;
    }
    $commands = (array) ($row['commands'] ?? []);
    sort($commands);
    $check($code === 0 && ($row['name'] ?? null) === 'discovery' && ($row['version'] ?? null) === Process::VERSION && $commands === ['announce', 'knock', 'listen']
        && ($row['mcp_tools'] ?? null) === ['aamio_addon_discovery_announce', 'aamio_addon_discovery_listen'] && ($tools['aamio_addon_discovery_listen']['annotations']['readOnlyHint'] ?? null) === true
        && ($tools['aamio_addon_discovery_announce']['annotations']['readOnlyHint'] ?? null) === false, 'the core lists discovery from its manifest and offers its two tools', $out);
    $probe = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
    $free = (string) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
    fclose($probe);
    [$code, $out] = $cli(['addon', 'discovery', 'listen', '--bind', '127.0.0.1', '--port', $free, '--seconds', '1'], $home);
    $quiet = json_decode($out, true) ?? [];
    [$code2, $out2] = $cli(['addon', 'discovery', 'announce', $signed['card'], $signed['proof'], '--to', '8.8.8.8'], $home);
    $check($code === 3 && ($quiet['status'] ?? null) === 'nothing_heard' && $code2 === 2 && (json_decode($out2, true)['reason'] ?? null) === 'invalid_to'
        && !is_dir($home . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'discovery'), 'on the command line a listening that hears nothing says so with exit code 3, and a public address is refused', $out . $out2);
    putenv('AAMIO_ADDONS');
    Addons::reset();
    AddonProcess::resetLimits();
})();
