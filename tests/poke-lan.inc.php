<?php

declare(strict_types=1);

/*
 * A first contact on the local network, with no service between (step 4 of first contact), in aamio-php: a card with a
 * place on the local network, a poke sent there as one signed datagram, heard and checked by the home that made the
 * card, answered once over aamio-lan, and read by whoever knocked, whose contact opens with it. aamio-lan and
 * aamio-discovery from this repository, named in AAMIO_ADDONS, on 127.0.0.1 with no broadcast and no peer named: a
 * frame reaches the other home only at the address of a contact. PHP does one thing at a time, so the one who knocks and
 * the one who reads the answer are processes of their own, as two machines run them. The same as aamio-python's
 * tests/test_poke_lan.py.
 *
 * Included by tests/runtime.php, with $root, $check and $childPhp in scope.
 */

use Aamio\AddonProcess;
use Aamio\Addons;
use Aamio\Codec;
use Aamio\CodedRuntime;
use Aamio\Http;
use Aamio\Keys;
use Aamio\Knock;
use Aamio\Runtime;
use Aamio\Transports;

echo "a poke on the local network\n";

(static function () use ($root, $check, $childPhp): void {
    $addonsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'addons';
    $nowhere = 'http://127.0.0.1:9';
    $pRoot = $root . DIRECTORY_SEPARATOR . 'poke-lan';
    mkdir($pRoot, 0700, true);
    $stateDir = $pRoot . DIRECTORY_SEPARATOR . 'state';
    $saved = [];
    foreach (['AAMIO_ADDONS', 'LOCALAPPDATA', 'XDG_STATE_HOME', 'AAMIO_DISCOVERY_PORT'] as $name) {
        $saved[$name] = getenv($name);
    }
    $savedOverride = Http::$override;
    Http::$override = null;
    $holders = [];
    $ports = [];
    for ($i = 0; $i < 3; $i++) {
        $holder = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
        $holders[] = $holder;
        $ports[] = (int) substr((string) strrchr((string) stream_socket_get_name($holder, false), ':'), 1);
    }
    foreach ($holders as $holder) {
        fclose($holder);
    }
    [$portA, $portB, $portPoke] = $ports;
    $addons = $addonsDir . DIRECTORY_SEPARATOR . 'lan,' . $addonsDir . DIRECTORY_SEPARATOR . 'discovery';
    putenv('AAMIO_ADDONS=' . $addons);
    putenv('LOCALAPPDATA=' . $stateDir);
    putenv('XDG_STATE_HOME=' . $stateDir);
    putenv('AAMIO_DISCOVERY_PORT=' . $portPoke);
    Addons::reset();
    AddonProcess::resetLimits();
    $lan = static fn (int $port): array => ['AAMIO_LAN_PORT' => (string) $port, 'AAMIO_LAN_BIND' => '127.0.0.1', 'AAMIO_LAN_BROADCAST' => 'none', 'AAMIO_LAN_PEERS' => ''];
    $quietly = static function (string $line): void {
    };
    $open = static function (string $name, int $port) use ($pRoot, $nowhere, $quietly, $lan): Runtime {
        $runtime = new Runtime($pRoot . DIRECTORY_SEPARATOR . $name, $nowhere, null, true, $quietly);
        $runtime->transportService()->environ = array_merge(getenv(), $lan($port));

        return $runtime;
    };
    // A command of this repository's command line as a process of its own, started and not waited for.
    $start = static function (array $words, string $home, int $port) use ($childPhp, $nowhere, $addons, $stateDir, $portPoke, $lan): array {
        $env = [];
        foreach (['PATH', 'SYSTEMROOT', 'TEMP', 'TMP', 'HOME', 'USERPROFILE', 'PHPRC', 'PHP_INI_SCAN_DIR'] as $name) {
            if (getenv($name) !== false) {
                $env[$name] = (string) getenv($name);
            }
        }
        $env += ['AAMIO_ADDONS' => $addons, 'LOCALAPPDATA' => $stateDir, 'XDG_STATE_HOME' => $stateDir, 'AAMIO_DISCOVERY_PORT' => (string) $portPoke, 'AAMIO_HOST' => $nowhere,
            'AAMIO_BOARD' => $nowhere] + $lan($port);
        $errFile = (string) tempnam(sys_get_temp_dir(), 'aamio-poke-lan-');
        $process = proc_open(array_merge($childPhp, [dirname(__DIR__) . '/bin/aamio', '--home', $home, '--host', $nowhere], $words), [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);

        return [$process, $pipes, $errFile];
    };
    $finish = static function (array $started): array {
        [$process, $pipes, $errFile] = $started;
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        $err = (string) @file_get_contents($errFile);
        @unlink($errFile);

        return [$code, json_decode($out, true), $out . $err];
    };
    $opened = [];
    try {
        // ------------------------------------------------------------------ two homes meet, as two machines run them
        $a = $opened[] = $open('a', $portA);
        $b = $opened[] = $open('b', $portB);
        $b->scopeNew('hall');
        $b->pokeDoor('hall', true);
        $card = $b->scopeCard('hall', null, null, ['lan']);
        $aHome = $a->home;
        $aKey = $a->keys->public;
        $a->close();
        $knocking = $start(['poke', 'send', '--card', $card['card'], '--proof', $card['proof'], '--over', 'lan', '--text', 'Hei, er du der?'], $aHome, $portA);
        $heard = $b->pokeHear('127.0.0.1', null, '8');
        [$code, $sent, $said] = $finish($knocking);
        $postId = $sent['post']['id'] ?? null;
        $check($code === 0 && str_contains($card['card'], 'v=lan:127.0.0.1:' . $portB) && ($sent['post']['over'] ?? null) === 'lan' && ($sent['poke']['reach'] ?? null) === 'lan:127.0.0.1:' . $portA
            && ($sent['contact']['state'] ?? null) === 'waiting' && array_key_exists('lan', $sent['contact'] ?? []) && $sent['contact']['lan'] === null
            && array_map(static fn (\stdClass $one): ?string => $one->id ?? null, $heard['pokes']) === [$postId] && (array) $heard['refused'] === [] && $heard['heard'] === 1,
            'a poke sent on the local network is heard once, by the home that made the card', $said . ' ' . json_encode($heard));
        $shown = $b->pokeShow((string) $postId);
        $reply = (array) $shown->contact->reply;
        $check($reply === ['available' => true, 'over' => 'lan', 'reach' => 'lan:127.0.0.1:' . $portA, 'seal_to' => $aKey] && ((array) $shown->contact->recipient) === ['mode' => 'door'],
            'a poke heard on the local network is answered there, sealed to its key', json_encode($shown));

        $reading = $start(['read', '--wait', '25'], $aHome, $portA);
        $answer = $b->pokeAnswer((string) $postId, 'Ja, her er jeg.');
        [$code, $read, $said] = $finish($reading);
        $texts = array_map(static fn (array $one): mixed => $one['body']['text'] ?? null, $read['messages'] ?? []);
        $check(($answer['over'] ?? null) === 'lan' && ($answer['outcome'] ?? null) === 'delivered' && ($answer['reused'] ?? null) === false && $texts === ['Ja, her er jeg.']
            && ($read['messages'][0]['encrypted'] ?? null) === true, 'the one first answer goes over aamio-lan and is read by a home started again since it knocked', json_encode($answer) . ' ' . $said);
        $theirs = $b->contactList()[0] ?? [];
        $a = $opened[] = $open('a', $portA);
        $ours = $a->contactList()[0] ?? [];
        $check(($theirs['role'] ?? null) === 'answerer' && ($theirs['state'] ?? null) === 'open' && ($theirs['lan'] ?? null) === 'lan:127.0.0.1:' . $portA && array_key_exists('w', $theirs) && $theirs['w'] === null
            && ($ours['state'] ?? null) === 'open' && ($ours['lan'] ?? null) === 'lan:127.0.0.1:' . $portB && ($ours['key'] ?? null) === $b->keys->public
            && $a->partnerList() === [] && $b->partnerList() === [] && $a->transportService()->config->bindings() === [] && $a->transportService()->config->addresses() === [],
            'both are in contact on the local network, and nobody became a partner or was written down for the transports', json_encode([$theirs, $ours]));
        $again = $b->pokeAnswer((string) $postId, 'Ja, her er jeg.');
        try {
            $b->pokeAnswer((string) $postId, 'Noe helt annet.');
            $conflict = null;
        } catch (\Throwable $error) {
            $conflict = $error instanceof \Aamio\Coded ? $error->errorCode() : get_class($error);
        }
        $check(($again['reused'] ?? null) === true && $conflict === 'contact_conflict', 'one first answer: the same words again are the same answer, and other words are refused');
        $a->close();

        // ------------------------------------------------------------------ the pairing over aamio-lan (step 4c)
        // The steps of poke pair go over aamio-lan to a contact with no reply address at the service. PHP does one thing at a
        // time, so each step is sent by a command of its own while the other home reads in another, as two machines do: the
        // read gives its receipt back before it ends.
        $lanTaken = static function (array $messages): array {
            $found = [];
            foreach ($messages as $one) {
                $one = json_decode((string) json_encode($one), true);
                if (is_array($one['body']['data']['aamio_pair'] ?? null)) {
                    $found[] = $one['body']['data']['aamio_pair']['taken'] ?? null;
                }
            }

            return $found;
        };
        $keptPair = static function (string $home, string $postId): ?array {
            $file = json_decode((string) file_get_contents($home . DIRECTORY_SEPARATOR . 'contacts.json'), true);
            foreach ($file['contacts'] ?? [] as $one) {
                if (($one['id'] ?? null) === $postId) {
                    return $one['pair'] ?? null;
                }
            }

            return null;
        };
        $setPairOut = static function (string $home, string $postId, callable $change): void {
            $path = $home . DIRECTORY_SEPARATOR . 'contacts.json';
            $file = json_decode((string) file_get_contents($path), true);
            foreach ($file['contacts'] as $index => $one) {
                if (($one['id'] ?? null) === $postId) {
                    $file['contacts'][$index]['pair']['out'] = $change($one['pair']['out']);
                }
            }
            file_put_contents($path, json_encode($file));
        };
        $exchange = static function (array $words, string $fromHome, int $fromPort, string $toHome, int $toPort, string $wait = '25') use ($start, $finish, $lanTaken): array {
            $reading = $start(['read', '--wait', $wait], $toHome, $toPort);
            [$code, $said, $err] = $finish($start($words, $fromHome, $fromPort));
            [, $read, $readErr] = $finish($reading);

            return [$code, $said ?? [], $lanTaken($read['messages'] ?? []), $err . ' ' . $readErr];
        };
        $bHome = $b->home;
        $bKey = $b->keys->public;
        $b->close();
        $id = (string) $postId;
        [$code, $asked, $took, $said] = $exchange(['poke', 'pair', $id], $aHome, $portA, $bHome, $portB);
        $out = $keptPair($aHome, $id)['out'] ?? [];
        $check($code === 0 && ($asked['did'] ?? null) === 'asked' && !array_key_exists('lan', $asked) && $took === ['asked']
            && [$out['step'] ?? null, $out['over'] ?? null, $out['delivered'] ?? null, $out['status'] ?? null, count($out['tries'] ?? [])] === ['commit', 'lan', true, 'confirmed', 1],
            'a step of poke pair goes over aamio-lan to a contact from the local network, and its mark is kept with its receipt', json_encode([$asked, $took, $out]) . ' ' . $said);

        // A step the other machine did not take: with nothing running at a, nothing went, and the next poke pair sends it.
        $b = $opened[] = $open('b', $portB);
        $b->client->workBudget = 3.0;
        try {
            $b->pokePair($id);
            $refused = null;
        } catch (\Throwable $error) {
            $refused = $error instanceof \Aamio\Coded ? [$error->errorCode(), str_contains($error->getMessage(), 'aamio poke pair ' . $id . ' sends it again')] : get_class($error);
        }
        $b->close();
        $unsent = $keptPair($bHome, $id)['out'] ?? null;
        [$code, $joined, $took, $said] = $exchange(['poke', 'pair', $id], $bHome, $portB, $aHome, $portA);
        $check($refused === ['carry_not_sent', true] && $unsent === ['step' => 'number', 'id' => null] && $code === 0 && ($joined['did'] ?? null) === 'sent_again' && $took === ['answered'],
            'a step over aamio-lan the other machine did not take goes again at the next poke pair', json_encode([$refused, $unsent, $joined['did'] ?? null, $took]) . ' ' . $said);

        [$code, $shown, $took, $said] = $exchange(['poke', 'pair', $id], $aHome, $portA, $bHome, $portB);
        $digits = $shown['contact']['pair']['code'] ?? null;
        $check($code === 0 && ($shown['did'] ?? null) === 'showed' && is_string($digits) && $took === ['code'], 'the number goes over aamio-lan, and the digits are shown', json_encode([$shown, $took]) . ' ' . $said);

        // As a stop leaves it, the carrier's outbox holding the step: with no mark written in the pairing, it goes once more as
        // a new message, which the other side takes as the same; with its mark written and its receipt come, nothing more goes.
        $setPairOut($aHome, $id, static fn (array $out): array => ['step' => $out['step'], 'id' => null]);
        [$code, $again, $took, $said] = $exchange(['poke', 'pair', $id], $aHome, $portA, $bHome, $portB);
        $tries = $keptPair($aHome, $id)['out']['tries'] ?? [];
        $setPairOut($aHome, $id, static fn (array $out): array => array_diff_key(array_merge($out, ['status' => 'queued']), ['delivered' => true]));
        [$quietCode, $quiet, $none, $quietSaid] = $exchange(['poke', 'pair', $id], $aHome, $portA, $bHome, $portB, '3');
        $check($code === 0 && ($again['did'] ?? null) === 'sent_again' && $took === ['same'] && count($tries) === 1 && $quietCode === 0 && ($quiet['did'] ?? null) === 'nothing'
            && $none === [] && ($keptPair($aHome, $id)['out']['delivered'] ?? null) === true,
            'a stop around a step on the local network sends it once more at most, and the other side takes it as the same', json_encode([$again['did'] ?? null, $took, $tries, $quiet['did'] ?? null, $none]) . ' ' . $said . ' ' . $quietSaid);

        [$code, $yesA, $took, $said] = $exchange(['poke', 'pair', $id, '--code', (string) $digits, '--name', 'kari'], $aHome, $portA, $bHome, $portB);
        [$codeB, $yesB, $tookB, $saidB] = $exchange(['poke', 'pair', $id, '--code', (string) $digits, '--name', 'ola'], $bHome, $portB, $aHome, $portA);
        $a = $opened[] = $open('a', $portA);
        $b = $opened[] = $open('b', $portB);
        $routesA = $a->transportService()->config->routes($bKey);
        $routesB = $b->transportService()->config->routes($aKey);
        $whereA = $a->transportService()->config->addresses()[$bKey]['lan']['address'] ?? null;
        $whereB = $b->transportService()->config->addresses()[$aKey]['lan']['address'] ?? null;
        $check($code === 0 && ($yesA['did'] ?? null) === 'said_yes' && $took === ['heard_yes'] && $codeB === 0 && ($yesB['did'] ?? null) === 'said_yes' && $tookB === ['agreed']
            && array_column($a->partnerList(), 'name') === ['kari'] && array_column($b->partnerList(), 'name') === ['ola']
            && array_column($routesA, 'transport') === ['lan'] && array_column($routesB, 'transport') === ['lan']
            && $whereA === 'lan:127.0.0.1:' . $portB && $whereB === 'lan:127.0.0.1:' . $portA,
            'two homes that met on the local network become partners over it, bound to aamio-lan where each other is reached',
            json_encode([$yesA['did'] ?? null, $took, $yesB['did'] ?? null, $tookB, $a->partnerList(), $b->partnerList(), $whereA, $whereB]) . ' ' . $said . ' ' . $saidB);
        $a->close();
        $b->close();

        // ----------------------------------------------------------------- what hear takes in, the add-on in a test's hands
        $c = $opened[] = $open('c', $portA);
        $d = $opened[] = $open('d', $portB);
        $d->scopeNew('hall');
        $d->pokeDoor('hall', true);
        $dCard = $d->scopeCard('hall', null, null, ['lan']);
        $d->scopeNew('kitchen');
        $other = $d->scopeCard('kitchen', null, null, ['lan'])['card'];
        $c->scopeNew('porch');
        $notOurs = $c->scopeCard('porch')['card'];
        $stranger = Keys::fromSeedHex(str_repeat('40', 32));
        $now = time();
        $made = static fn (Keys $keys, string $on, int $madeAt): string => Knock::make($keys, $on, 'lan:127.0.0.1:' . $portA, 'Hei', 'Hallo', $madeAt, 1800);
        $texts = [$made($c->keys, $dCard['card'], $now), $made($c->keys, $dCard['card'], $now), $made($c->keys, $other, $now), $made($c->keys, $dCard['card'], $now - 4000),
            $made($c->keys, $dCard['card'], $now + 3600), str_replace('Hallo', "Hall\u{e5}", $made($c->keys, $dCard['card'], $now)), $made($d->keys, $dCard['card'], $now),
            "AK1\nnot json\n" . str_repeat('s', 86), $made($stranger, $notOurs, $now), $made($stranger, $dCard['card'], $now)];
        $d->discoveryRun = static fn (mixed $manifest, string $name, array $arguments): array => ['result' => ['status' => 'heard', 'cards' => [],
            'knocks' => array_map(static fn (string $text): array => ['knock' => $text, 'heard_from' => ['127.0.0.1:1']], $texts), 'bound' => ['127.0.0.1:1'], 'seconds' => 1],
            'exit_code' => 0, 'is_error' => false];
        $said = $d->pokeHear('127.0.0.1');
        $prefixes = array_map(static fn (\stdClass $one): ?string => $one->sender->hash_prefix ?? null, array_map(static fn (\stdClass $one): \stdClass => $one->contact ?? $one, $said['pokes']));
        sort($prefixes);
        $wanted = [$c->keys->hashPrefix, $stranger->hashPrefix];
        sort($wanted);
        $refused = (array) $said['refused'];
        ksort($refused);
        $again = $d->pokeHear('127.0.0.1');
        $check($said['heard'] === count($texts) && count($said['pokes']) === 2 && $refused === ['bad_signature' => 1, 'invalid_knock' => 1, 'knock_ahead' => 1, 'knock_expired' => 1,
            'not_a_door' => 1, 'not_our_card' => 1, 'own_knock' => 1] && $again['pokes'] === [], 'hear takes in only what it checked here, and a poke heard twice once', json_encode($said));

        // ------------------------------------------------------------------------- an answer that goes nowhere, and one kept
        $poke = $said['pokes'][0]->id;
        $d->client->workBudget = 3;
        try {
            $d->pokeAnswer($poke, 'Hallo?');
            $nowhereCode = null;
        } catch (\Throwable $error) {
            $nowhereCode = $error instanceof \Aamio\Coded ? $error->errorCode() : get_class($error);
        }
        $effects = json_decode((string) file_get_contents($d->home . DIRECTORY_SEPARATOR . 'effects.json'), true);
        $mark = array_values(array_filter($effects, static fn (mixed $one): bool => is_array($one) && ($one['post_id'] ?? null) === $poke))[0] ?? [];
        $check($nowhereCode === 'carry_not_sent' && $d->contactList() === [] && ($mark['outcome'] ?? null) === 'never_sent' && ($mark['over'] ?? null) === 'lan' && array_key_exists('message_id', $mark)
            && $mark['message_id'] === null, 'an answer the other machine does not take goes nowhere and holds no contact', json_encode($mark));
        // The same under another name of the board (a review of 14 December 2026). The mark is kept under a key that holds
        // the board's address as the process was given it: a process given the same board with its port written out did
        // not find it, and made a second answer.
        $d->close();
        putenv('AAMIO_BOARD=https://board.aamio.at:443');
        try {
            $d = $opened[] = $open('d', $portB);
        } finally {
            putenv('AAMIO_BOARD');
        }
        unset($d->transportService()->environ['AAMIO_BOARD']);
        $d->client->workBudget = 3;
        $said = [];
        foreach (['Andre ord.', 'Hallo?'] as $words) {
            try {
                $d->pokeAnswer($poke, $words);
                $said[] = null;
            } catch (\Throwable $error) {
                $said[] = $error instanceof \Aamio\Coded ? $error->errorCode() : get_class($error);
            }
        }
        $marks = array_keys(array_filter((array) json_decode((string) file_get_contents($d->home . DIRECTORY_SEPARATOR . 'effects.json'), true), static fn (mixed $one): bool => is_array($one) && ($one['post_id'] ?? null) === $poke));
        $check($d->board->host === 'https://board.aamio.at:443' && $said === ['contact_conflict', 'carry_not_sent'] && $marks === [(string) ($mark['action_key'] ?? '')],
            'an answer on the local network is the same one when the board has another name: other words are refused, and the same words go under the one mark', json_encode([$said, $marks]));
        // As a home that stopped while its answer was being sent leaves it: the mark says attempted, and nothing more is made.
        foreach ($effects as $action => $one) {
            if (is_array($one) && ($one['post_id'] ?? null) === $poke) {
                $effects[$action]['outcome'] = 'attempted';
            }
        }
        $dHome = $d->home;
        $d->close();
        file_put_contents($dHome . DIRECTORY_SEPARATOR . 'effects.json', json_encode($effects));
        $d = $opened[] = $open('d', $portB);
        $d->client->workBudget = 3;
        $began = hrtime(true) / 1e9;
        $kept = $d->pokeAnswer($poke, 'Hallo?');
        $took = hrtime(true) / 1e9 - $began;
        $check(($kept['outcome'] ?? null) === 'attempted' && ($kept['reused'] ?? null) === true && ($kept['over'] ?? null) === 'lan' && str_contains((string) ($kept['note'] ?? ''), 'whether it went is unknown')
            && $took < 2.5, 'an answer whose home stopped while it was sent is never made again', json_encode($kept));

        // -------------------------------------------------------------------------- only a poke sent there opens a way in
        $routeOf = new \ReflectionMethod(Runtime::class, 'lanRouteOf');
        $place = 'lan:127.0.0.1:' . $portB;
        $check($routeOf->invoke(null, ['role' => 'knocker', 'w' => null, 'lan' => null, 'pending_lan' => null, 'via' => [$place]]) === null
            && $routeOf->invoke(null, ['role' => 'knocker', 'w' => 'w7sender2inbox3addr4', 'lan' => null, 'pending_lan' => $place]) === null
            && $routeOf->invoke(null, ['role' => 'knocker', 'w' => null, 'lan' => null, 'pending_lan' => $place]) === $place
            && $routeOf->invoke(null, ['role' => 'answerer', 'w' => null, 'lan' => $place, 'pending_lan' => null]) === $place, 'only a poke sent on the local network opens a way in there');

        // ----------------------------------------------------------------------- a knock that may have gone keeps the way back
        // What the add-on's process answers decides whether the knock surely went nowhere: only an answer that says so itself.
        $answers = [
            [['result' => ['status' => 'unreachable', 'reason' => 'addon_failed', 'fix' => 'the add-on stopped before it answered', 'addon' => 'discovery'], 'exit_code' => 5, 'is_error' => true], 'addon_failed', true],
            [['result' => ['status' => 'unreachable', 'reason' => 'partial_send', 'fix' => '2 of the datagrams went', 'datagrams' => 2], 'exit_code' => 5, 'is_error' => true], 'partial_send', true],
            [['result' => ['status' => 'unreachable', 'reason' => 'not_sent', 'fix' => 'no datagram left this machine'], 'exit_code' => 5, 'is_error' => true], 'not_sent', true],
            [['raw' => 'no json', 'exit_code' => 1, 'is_error' => true], 'discovery_failed', true],
            [['result' => ['status' => 'unreachable', 'reason' => 'not_sent', 'fix' => 'no datagram left this machine', 'datagrams' => 0], 'exit_code' => 5, 'is_error' => true], 'not_sent', false],
            [['result' => ['status' => 'invalid', 'reason' => 'invalid_to', 'fix' => 'to is ...'], 'exit_code' => 2, 'is_error' => true], 'invalid_to', false],
        ];
        $wrongs = [];
        foreach ($answers as $index => [$answer, $code, $keeps]) {
            $c->discoveryRun = static fn (mixed $manifest, string $name, array $arguments): array => $answer;
            $before = count($c->contactList());
            try {
                $c->pokeSend(null, null, null, null, 'Forsøk ' . $index, 3600, null, $dCard['card'], $dCard['proof'], 'lan');
                $got = null;
            } catch (CodedRuntime $error) {
                $got = $error->errorCode();
            }
            if ($got !== $code || count($c->contactList()) !== $before + ($keeps ? 1 : 0)) {
                $wrongs[] = $code . ' ' . var_export($got, true) . ' ' . count($c->contactList());
            }
        }
        $check($wrongs === [] && count($c->contactList()) === 4 && $c->lanRoutesNow() === [$d->keys->public => 'lan:127.0.0.1:' . $portB],
            'a poke that may have gone keeps the way back, and one the add-on says went nowhere does not', implode('; ', $wrongs) . ' ' . json_encode($c->contactList()));

        // ----------------------------------------------------------------------------------------- always sealed to a contact
        $service = $d->transportService();
        $service->config->addProfile(Transports::profileRecord('sealed', 'readable'));
        (new \ReflectionMethod(Runtime::class, 'contactHold'))->invoke($d, str_repeat('s', 32), 'answerer', '', ['key' => $c->keys->public, 'lan' => 'lan:127.0.0.1:' . $portA]);
        $pk = Codec::unb64url($c->keys->public);
        $check(($service->routeOf($pk)['contact'] ?? null) === true && $service->profileFor($pk)['mode'] === 'sealed', 'a contact is sealed whatever a profile here of that name says');

        // ------------------------------------------------------------------ a machine whose clock is not trusted (step 4d)
        // With aamio poke clock untrusted, the time a poke carries is the sender's clock and judged by none here, so the poke
        // lives its time from when it came. The card it knocks on was made here, by this clock, and must not have ended by it.
        $codeOf = static function (callable $act): ?string {
            try {
                $act();

                return null;
            } catch (\Aamio\Coded $error) {
                return $error->errorCode();
            }
        };
        $now = time();
        $clockMade = static fn (int $at, string $on): string => Knock::make($c->keys, $on, 'lan:127.0.0.1:' . $portA, 'Hei', 'Klokke', $at, 600);
        $clockTexts = [$clockMade($now - 4000, $dCard['card']), $clockMade($now + 3600, $dCard['card'])];
        $toldClock = [];
        $d->discoveryRun = static function (mixed $manifest, string $name, array $arguments, bool $untrusted = false) use (&$clockTexts, &$toldClock): array {
            $toldClock[] = [$name, $untrusted];

            return ['result' => ['status' => 'heard', 'cards' => [], 'knocks' => array_map(static fn (string $text): array => ['knock' => $text, 'heard_from' => ['127.0.0.1:1']], $clockTexts),
                'bound' => ['127.0.0.1:1'], 'seconds' => 1], 'exit_code' => 0, 'is_error' => false];
        };
        $judged = (array) $d->pokeHear('127.0.0.1')['refused'];
        ksort($judged);
        $shownBefore = $d->pokeClock()['clock'];
        $set = $d->pokeClock('untrusted');
        $wrongClock = $codeOf(static fn () => $d->pokeClock('sometimes'));
        $counted = $d->pokeHear('127.0.0.1');
        $after = time();
        $file = json_decode((string) file_get_contents($d->home . DIRECTORY_SEPARATOR . 'pokes.json'), true);
        $lives = array_map(static fn (\stdClass $one): ?int => $file['pokes'][$one->id]['expire_at'] ?? null, $counted['pokes']);
        // The listening's length is rounded up, so a poke never lives longer than it asked: a second less at most.
        $livesRight = count($lives) === 2 && min($lives) >= $now + 599 && max($lives) <= $after + 600;
        // Every write of pokes.json keeps what the owner said.
        $d->pokeListen(false);
        $kept = json_decode((string) file_get_contents($d->home . DIRECTORY_SEPARATOR . 'pokes.json'), true)['clock'] ?? null;
        $d->pokeListen(true);
        $readBack = $d->pokeClock()['clock'];
        // The same scope's card, made by this clock with an end that has passed: no poke comes through it, whatever it says.
        $hall = \Aamio\Cards::read($dCard['card']);
        $ended = \Aamio\Cards::text($hall['address'], $d->keys->public, time() - 5, $hall['name'], $hall['via'] ?? null);
        $clockTexts = [$clockMade(time() - 30, $ended)];
        $endedRefused = (array) $d->pokeHear('127.0.0.1')['refused'];
        $d->pokeClock('trusted');
        $clockTexts = [$clockMade($now - 4000, $dCard['card']), $clockMade($now + 3600, $dCard['card'])];
        $again = (array) $d->pokeHear('127.0.0.1')['refused'];
        ksort($again);
        $check($judged === ['knock_ahead' => 1, 'knock_expired' => 1] && $shownBefore === 'trusted' && $set['clock'] === 'untrusted' && str_contains($set['note'], 'from when it came')
            && $wrongClock === 'invalid_clock' && (array) $counted['refused'] === [] && count($counted['pokes']) === 2 && str_contains($counted['note'], "since this machine's clock is not trusted")
            && $livesRight && $kept === 'untrusted' && $readBack === 'untrusted' && $endedRefused === ['card_expired' => 1] && $again === ['knock_ahead' => 1, 'knock_expired' => 1]
            && $toldClock === [['listen', false], ['listen', true], ['listen', true], ['listen', false]],
            'a machine whose clock is not trusted counts a poke from when it came, keeps saying so in pokes.json, takes none through a card ended by its clock, and tells the add-on',
            json_encode([$judged, $shownBefore, $set, $wrongClock, $counted['refused'], count($counted['pokes']), $lives, $now, $after, $kept, $readBack, $endedRefused, $again, $toldClock]));

        // The machine that made the card judges its end by its own clock, so one whose owner does not trust its clock leaves
        // it to that machine on the local network. Through the board the card is judged here as before.
        $sentCalls = [];
        $c->discoveryRun = static function (mixed $manifest, string $name, array $arguments) use (&$sentCalls, $portB): array {
            $sentCalls[] = $name;

            return ['result' => ['status' => 'sent', 'to' => '127.0.0.1:' . $portB, 'datagrams' => 3], 'exit_code' => 0, 'is_error' => false];
        };
        $endedProof = \Aamio\Cards::proof($d->keys, $ended);
        $lanTrusted = $codeOf(static fn () => $c->pokeSend(null, null, null, null, 'Hei', 3600, null, $ended, $endedProof, 'lan'));
        $callsTrusted = $sentCalls;
        $c->pokeClock('untrusted');
        $boardUntrusted = $codeOf(static fn () => $c->pokeSend(null, null, null, null, 'Hei', 3600, null, $ended, $endedProof));
        $callsBoard = $sentCalls;
        $sentLan = $c->pokeSend(null, null, null, null, 'Hei', 3600, null, $ended, $endedProof, 'lan');
        $c->pokeClock('trusted');
        $check($lanTrusted === 'card_expired' && $callsTrusted === [] && $boardUntrusted === 'card_expired' && $callsBoard === [] && $sentCalls === ['knock']
            && ($sentLan['post']['over'] ?? null) === 'lan' && str_contains($sentLan['poke']['note'] ?? '', 'clock is not trusted'),
            'a card ended by this clock is knocked on over the local network only when the clock is not trusted, and through the board it is judged here',
            json_encode([$lanTrusted, $callsTrusted, $boardUntrusted, $callsBoard, $sentCalls, $sentLan['post'] ?? null]));

        // A machine with no clock starts at 1970, and its card ends at a time of a few digits: written as nine, which every
        // reader takes (a review of 13 December 2026).
        require_once dirname(__DIR__) . '/addons/discovery/autoload.php';
        $early = \Aamio\Cards::text('k7rq2m4xw5tbz3yd6ena', $d->keys->public, 3605, null, ['lan:127.0.0.1:' . $portB]);
        $earlyProof = \Aamio\Cards::proof($d->keys, $early);
        $check(str_contains($early, '?t=000003605&') && (\Aamio\Cards::read($early)['expires_at'] ?? null) === 3605
            && \Aamio\Cards::check($early, $earlyProof, null) === 'verified' && \Aamio\Cards::check($early, $earlyProof, 3605) === 'expired'
            && \Aamio\Discovery\Card::read($early)['expires_at'] === 3605,
            'a card that ends at a time of a few digits is written as nine, read by the core and the add-on alike, and judged by its end', $early);

        // A poke heard at the start of a long listening is not given the time the listening ended: it counts from when the
        // add-on heard it, from before the listening began, and one the add-on gives no time for counts from then. A time
        // the add-on gives beyond the listening counts no further than its end (a review of 13 December 2026).
        $d->pokeClock('untrusted');
        $timedMade = static fn (string $words): string => Knock::make($c->keys, $dCard['card'], 'lan:127.0.0.1:' . $portA, 'Hei', $words, time(), 600);
        $timedKnocks = [[$timedMade('tidlig'), 1000], [$timedMade('uten tid'), null], [$timedMade('for sent'), 900000]];
        $d->discoveryRun = static function () use ($timedKnocks): array {
            sleep(3);

            return ['result' => ['status' => 'heard', 'cards' => [], 'bound' => ['127.0.0.1:1'], 'seconds' => 3, 'knocks' => array_map(static fn (array $one): array => ['knock' => $one[0], 'heard_from' => ['127.0.0.1:1']]
                + ($one[1] !== null ? ['heard_after_ms' => $one[1]] : []), $timedKnocks)], 'exit_code' => 0, 'is_error' => false];
        };
        $timedSaid = $d->pokeHear('127.0.0.1');
        $timedFile = json_decode((string) file_get_contents($d->home . DIRECTORY_SEPARATOR . 'pokes.json'), true);
        $ends = [];
        $cames = [];
        foreach ($timedSaid['pokes'] as $one) {
            $ends[$timedFile['pokes'][$one->id]['text'] ?? '?'] = $timedFile['pokes'][$one->id]['expire_at'] ?? null;
            $cames[$timedFile['pokes'][$one->id]['text'] ?? '?'] = $timedFile['pokes'][$one->id]['came'] ?? null;
        }
        $d->pokeClock('trusted');
        $check(count($ends) === 3 && ($ends['tidlig'] ?? 0) - ($ends['uten tid'] ?? 0) === 1 && in_array(($ends['for sent'] ?? 0) - ($ends['uten tid'] ?? 0), [3, 4, 5], true)
            && array_map(static fn (string $words): ?int => isset($ends[$words]) ? $ends[$words] - 600 : null, ['tidlig', 'uten tid', 'for sent']) === [$cames['tidlig'] ?? -1, $cames['uten tid'] ?? -1, $cames['for sent'] ?? -1],
            'on a machine whose clock is not trusted a poke counts from when the add-on heard it, from before the listening began, and is kept with when it came', json_encode([$ends, $cames]));

        // Step 4d, A: a poke heard while the clock is not trusted lives its time on the steady clock of this start of the
        // machine, and a new start of the machine ends it (13 December 2026). The calendar clock here is the machine's.
        $d->pokeClock('untrusted');
        $aSteady = 5000.0;
        $aBoot = 'boot-one';
        $d->contactClock = static function () use (&$aSteady, &$aBoot): array {
            return [time(), $aSteady, $aBoot];
        };
        $waiting = Knock::make($c->keys, $dCard['card'], 'lan:127.0.0.1:' . $portA, 'Hei', 'Venter', time(), 600);
        $d->discoveryRun = static fn (): array => ['result' => ['status' => 'heard', 'cards' => [], 'bound' => ['127.0.0.1:1'], 'seconds' => 1,
            'knocks' => [['knock' => $waiting, 'heard_from' => ['127.0.0.1:1'], 'heard_after_ms' => 0]]], 'exit_code' => 0, 'is_error' => false];
        $waitingId = $d->pokeHear('127.0.0.1')['pokes'][0]->id ?? '';
        $keptA = $d->pokes()->record($waitingId);
        $steadyKept = [$keptA->steady ?? null, $keptA->boot ?? null];
        $aSteady = 5100.0;
        $aliveA = array_map(static fn (\stdClass $one): ?string => $one->id ?? null, $d->pokes()->live());
        $endsIn = null;
        $contactEnds = 'missing';
        foreach ($d->pokes()->live() as $one) {
            if (($one->id ?? null) === $waitingId) {
                $endsIn = $one->expire_at - time();
                // The contact in the view ends where the poke does: in aamio-python it kept the end by the clock as it
                // stood when the poke came, and a field test with the clock set 26 hours forward showed it a day in the
                // past (13 December 2026).
                $contact = $one->contact ?? null;
                $contactEnds = (is_object($contact) ? ($contact->expires_at ?? null) : (is_array($contact) ? ($contact['expires_at'] ?? null) : null)) === $one->expire_at;
            }
        }
        $ageA = \Aamio\Pokes::pokeAge($d->pokes()->record($waitingId), time(), 5100.0);
        $aSteady = 5600.0;
        $overA = $d->pokes()->record($waitingId);
        $aSteady = 5100.0;
        $aBoot = 'boot-two';
        $newStartA = $d->pokes()->record($waitingId);
        $d->contactClock = null;
        $d->pokeClock('trusted');
        // PHP writes a whole number with no fraction, so the steady clock kept as 5000.0 is read back as 5000.
        $check($steadyKept == [5000, 'boot-one'] && in_array($waitingId, $aliveA, true) && in_array($endsIn, [499, 500], true) && $contactEnds === true && $ageA == 100 && $overA === null && $newStartA === null,
            'a poke heard while the clock is not trusted lives its time on the steady clock, and a new start of the machine ends it',
            json_encode([$steadyKept, $aliveA, $endsIn, $contactEnds, $ageA, $overA, $newStartA]));

        // A step of a pairing from a key that is a partner now is looked at as a step, and is no ordinary message (a review
        // of 13 December 2026).
        $d->partnerAdd('kari', $c->keys->public);
        $late = ['id' => 'late-step', 'from_key' => $c->keys->public, 'channel' => 'lan', 'mark' => 'late-mark', 'encrypted' => true,
            'body' => ['from' => $c->keys->public, 'text' => 'aamio pairing', 'data' => ['aamio_pair' => ['v' => 1, 'id' => 'not-a-contact', 'step' => 'yes']]]];
        $plain = ['id' => 'plain', 'from_key' => $c->keys->public, 'channel' => 'lan', 'mark' => 'plain-mark', 'encrypted' => true, 'body' => ['text' => 'Hei']];
        $readied = (new \ReflectionMethod(Runtime::class, 'carriedReady'))->invoke($d, [$late, $plain]);
        $check(count($readied) === 2 && is_string($readied[0]['body']['data']['aamio_pair']['taken'] ?? null) && is_string($readied[0]['body']['data']['aamio_pair']['note'] ?? null)
            && $readied[1] === $plain,
            'a step of a pairing from a partner is said as a step, and an ordinary message from one is handed over as it came', json_encode($readied));

        // An answer from a key that is a partner already opens the contact of its poke. It came over the transport bound to
        // the partner, was handed over as any message from that partner, and the contact of the poke waited on, so poke pair
        // said it had not been answered (the field test of 13 December 2026).
        (new \ReflectionMethod(Runtime::class, 'contactHold'))->invoke($d, 'partner-poke', 'knocker', 'test',
            ['key' => $c->keys->public, 'expect' => ['key' => $c->keys->public], 'pending_lan' => 'lan:127.0.0.1:' . $portA, 'card' => true]);
        $partnerAnswer = ['id' => 'partner-answer', 'from_key' => $c->keys->public, 'channel' => 'lan', 'mark' => 'answer-mark', 'encrypted' => true,
            'body' => ['post' => 'partner-poke', 'from' => $c->keys->hashPrefix, 'text' => 'Ja igjen']];
        $answeredReady = (new \ReflectionMethod(Runtime::class, 'carriedReady'))->invoke($d, [$partnerAnswer]);
        $heldNow = array_values(array_filter($d->contactList(), static fn (array $one): bool => ($one['id'] ?? null) === 'partner-poke'));
        $openedSaid = array_values(array_filter($d->attentionTaken(), static fn ($one): bool => str_starts_with((string) (is_array($one) ? ($one['what'] ?? '') : ($one->what ?? '')), 'Poke partner-poke was answered')));
        $check(count($answeredReady) === 1 && ($answeredReady[0]['body']['text'] ?? null) === 'Ja igjen' && count($heldNow) === 1 && ($heldNow[0]['role'] ?? null) === 'knocker'
            && ($heldNow[0]['state'] ?? null) === 'open' && count($openedSaid) === 1,
            'an answer from a key that is a partner already opens the contact of its poke, and is handed over', json_encode([$answeredReady, $heldNow, $openedSaid]));
        $c->close();
        $d->close();

        // ---------------------------------------------------------------------------------------------- the command line
        [$code, $said] = $finish($start(['poke', 'hear'], $pRoot . DIRECTORY_SEPARATOR . 'e', $portA));
        [$sendCode, $sendSaid] = $finish($start(['poke', 'send', '--to', 'a1b2c3d4', '--over', 'lan'], $pRoot . DIRECTORY_SEPARATOR . 'e', $portA));
        $check($code === 2 && $sendCode === 1 && ($sendSaid['error_code'] ?? null) === 'invalid_poke', 'on the command line: poke hear takes --bind, and --over lan goes with a card', json_encode($sendSaid));
        [$clockCode, $clockSaid] = $finish($start(['poke', 'clock'], $pRoot . DIRECTORY_SEPARATOR . 'e', $portA));
        [$setCode, $setSaid] = $finish($start(['poke', 'clock', 'untrusted'], $pRoot . DIRECTORY_SEPARATOR . 'e', $portA));
        [$readCode, $readSaid] = $finish($start(['poke', 'clock'], $pRoot . DIRECTORY_SEPARATOR . 'e', $portA));
        [$wrongCode] = $finish($start(['poke', 'clock', 'sometimes'], $pRoot . DIRECTORY_SEPARATOR . 'e', $portA));
        $check($clockCode === 0 && ($clockSaid['clock'] ?? null) === 'trusted' && $setCode === 0 && ($setSaid['clock'] ?? null) === 'untrusted' && str_contains($setSaid['note'] ?? '', 'from when it came')
            && $readCode === 0 && ($readSaid['clock'] ?? null) === 'untrusted' && $wrongCode === 2,
            "on the command line: poke clock says whether this machine's clock is trusted, and its owner says so", json_encode([$clockCode, $clockSaid, $setCode, $setSaid, $readCode, $readSaid, $wrongCode]));
    } finally {
        foreach ($opened as $runtime) {
            $runtime->close();
        }
        foreach ($saved as $name => $value) {
            $value === false ? putenv($name) : putenv($name . '=' . $value);
        }
        Http::$override = $savedOverride;
        Addons::reset();
        AddonProcess::resetLimits();
    }
})();
