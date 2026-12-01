<?php

declare(strict_types=1);

/*
 * The signed card of a scope made here: aamio scope card and aamio_scope_card (Cards, Runtime::scopeCard). The same
 * checks as aamio-python's tests/test_scope_card.py.
 *
 * Everything on the card comes from the home: the scope's write address, the home's public key, an end, and where this
 * machine's transport for each medium asked for is reached. A caller gives names and media alone, so nothing it says
 * can have the key sign somebody else's address or route. The proof is format 1 of card_vectors.json, and both card
 * add-ons check it. Where a medium is reached comes from transports of this test's own, which say where they are
 * reached as they start and touch no network.
 *
 * Included by tests/runtime.php, with $root, $check, $childPhp and $cliRun in scope.
 */

require_once dirname(__DIR__) . '/addons/earshot/autoload.php';
require_once dirname(__DIR__) . '/addons/qrcast/autoload.php';

use Aamio\Addons;
use Aamio\Cards;
use Aamio\Http;
use Aamio\Keys;
use Aamio\McpServer;
use Aamio\Runtime;

echo "scopes: the signed card\n";

(static function () use ($root, $check, $childPhp, $cliRun): void {
    $proof = json_decode((string) file_get_contents(__DIR__ . '/card_vectors.json'), true, 512, JSON_THROW_ON_ERROR)['proof'];
    $valid = array_column($proof['cases'], null, 'id')['valid'];
    $readers = [\Aamio\Qrcast\Card::class, \Aamio\Earshot\Card::class];
    $cRoot = $root . DIRECTORY_SEPARATOR . 'scope-card';
    mkdir($cRoot, 0700, true);
    $quietly = static function (string $line): void {
    };
    $homes = 0;
    $fresh = static function () use ($cRoot, $quietly, &$homes): Runtime {
        return new Runtime($cRoot . DIRECTORY_SEPARATOR . 'home-' . ++$homes, 'https://fake.test', null, false, $quietly);
    };
    $stored = static fn (Runtime $runtime): array => json_decode((string) file_get_contents($runtime->home . DIRECTORY_SEPARATOR . 'scopes.json'), true);
    $codeOf = static function (callable $call): ?string {
        try {
            $call();
        } catch (\Throwable $error) {
            return Runtime::errorCode($error);
        }

        return null;
    };
    $savedAddons = getenv('AAMIO_ADDONS');
    putenv('AAMIO_ADDONS');
    Addons::reset();

    // A scope made here says so in the file, and one added does not.
    $r = $fresh();
    $made = $r->scopeNew('stue');
    $r->scopeAdd('theirs', null, '2o3wek6doqhqatib63vj');
    $entries = array_column($stored($r), null, 'name');
    $check($made === ['name' => 'stue', 'address' => $made['address'], 'can_read' => true] && ($entries['stue']['made_here'] ?? null) === true && !array_key_exists('made_here', $entries['theirs']),
        'a scope made here says so in the file, and one added does not; what a caller sees is as before', json_encode($entries));

    // The card is the home's own, and its proof holds in both readers.
    $before = time();
    $signed = $r->scopeCard('stue', 'stue-tv', 600);
    $after = time();
    $expires = $signed['expires_at'];
    $check($expires >= $before + 600 && $expires <= $after + 600 && $signed['card'] === 'aamio:scope/' . $made['address'] . '?n=stue-tv&t=' . $expires . '&k=' . $r->keys->public
        && $signed['key'] === $r->keys->public && $signed['bytes'] === strlen($signed['card']) && $signed['scope'] === 'stue'
        && str_starts_with($signed['proof'], Cards::PROOF_PREFIX) && strlen($signed['proof']) === 105
        && array_keys($signed) === ['scope', 'card', 'proof', 'key', 'bytes', 'expires_at', 'note'] && str_contains($signed['note'], 'not whose key it is')
        && str_contains($signed['note'], 'aamio addon qrcast show-signed CARD PROOF') && str_contains($signed['note'], 'aamio addon earshot broadcast-signed CARD PROOF'),
        'the card is the home\'s own: the scope\'s address, the name asked for, an end and the home\'s key, with a proof of 105 bytes', json_encode($signed));
    $readBy = [];
    foreach ($readers as $reader) {
        $readBy[] = $reader::check($signed['card'], $signed['proof'], $expires - 600) === 'verified' && $reader::check($signed['card'], $signed['proof'], $expires) === 'expired'
            && ($reader::read($signed['card'])['key'] ?? null) === $r->keys->public;
    }
    $check($readBy === [true, true], 'and its proof holds in both readers until the card ends');
    $hour = $r->scopeCard('stue');
    $check($hour['card'] === 'aamio:scope/' . $made['address'] . '?t=' . $hour['expires_at'] . '&k=' . $r->keys->public && $hour['expires_at'] - time() > 3590 && $hour['expires_at'] - time() <= 3600,
        'an hour without valid_for', json_encode($hour));

    // The proof is format 1 byte for byte.
    $keys = Keys::fromSeedHex($proof['seed_hex']);
    $check($keys->public === $proof['public_key'] && Cards::proof($keys, $valid['card']) === $valid['proof'] && Cards::SIGNING_INPUT === hex2bin($proof['signing_prefix_hex']) && Cards::PROOF_PREFIX === $proof['proof_prefix'],
        'the proof is format 1 byte for byte: the vectors\' seed signs their valid card into exactly their proof');

    // Each medium gets where its transport is reached, as the add-ons map it, and internet alone adds nothing.
    $media = [['transport' => 'lan', 'medium' => 'lan'], ['transport' => 'earshot-link', 'medium' => 'sound']];
    $here = [['transport' => 'lan', 'medium' => 'lan', 'here' => ['lan:192.168.2.22:47474'], 'at' => 1], ['transport' => 'earshot-link', 'medium' => 'sound', 'here' => [], 'at' => 1]];
    $missing = null;
    try {
        Cards::routes(['bt'], $media, $here);
    } catch (\OutOfBoundsException $error) {
        $missing = $error->getMessage();
    }
    $check(Cards::routes(['lan', 'sound'], $media, $here) === ['lan:192.168.2.22:47474', 'sound'] && Cards::routes(['sound', 'internet'], $media, $here) === ['sound', 'internet'] && $missing === 'bt'
        && Cards::media('sound,internet') === ['sound', 'internet'] && Cards::media(['internet']) === null && Cards::media('') === null,
        'each medium gets the first address its transport says it is reached at, or goes alone, and one no transport carries is named');
    $wrong = [
        'unknown' => [static fn () => $r->scopeCard('nobody'), 'unknown_scope'],
        'added by address' => [static fn () => $r->scopeCard('theirs'), 'scope_not_made_here'],
        'no end' => [static fn () => $r->scopeCard('stue', null, 0), 'invalid_valid_for'],
        'too short' => [static fn () => $r->scopeCard('stue', null, 59), 'invalid_valid_for'],
        'too long' => [static fn () => $r->scopeCard('stue', null, 86401), 'invalid_valid_for'],
        'a boolean' => [static fn () => $r->scopeCard('stue', null, true), 'invalid_valid_for'],
        'not ascii' => [static fn () => $r->scopeCard('stue', 'æ'), 'invalid_name'],
        'name too long' => [static fn () => $r->scopeCard('stue', str_repeat('x', 33)), 'invalid_name'],
        'an address given' => [static fn () => $r->scopeCard('stue', null, null, ['lan:10.0.0.9:47474']), 'invalid_via'],
        'four media' => [static fn () => $r->scopeCard('stue', null, null, ['lan', 'bt', 'sound', 'internet']), 'invalid_via'],
        'twice' => [static fn () => $r->scopeCard('stue', null, null, ['lan', 'lan']), 'invalid_via'],
        'upper case' => [static fn () => $r->scopeCard('stue', null, null, ['LAN']), 'invalid_via'],
        'no transport for it' => [static fn () => $r->scopeCard('stue', null, null, ['bt']), 'medium_not_here'],
    ];
    // In a home of its own, as the address of this key is the one theirs was added by.
    $k = $fresh();
    $k->scopeAdd('shared', 'aamioscopevector0000000000');
    $wrong['added with its key'] = [static fn () => $k->scopeCard('shared'), 'scope_not_made_here'];
    $said = [];
    foreach ($wrong as $what => [$call, $code]) {
        $got = $codeOf($call);
        if ($got !== $code) {
            $said[] = $what . ': ' . json_encode($got);
        }
    }
    $k->close();
    $check($said === [], 'what is not the home\'s own is never signed: ' . implode(', ', array_keys($wrong)), implode('; ', $said));
    $home = $r->home;
    $r->close();

    // A scope made before made_here was kept is not signed.
    $old = $fresh();
    $made = $old->scopeNew('old');
    $entries = $stored($old);
    unset($entries[0]['made_here']);
    file_put_contents($old->home . DIRECTORY_SEPARATOR . 'scopes.json', json_encode($entries));
    $oldHome = $old->home;
    $old->close();
    $again = new Runtime($oldHome, 'https://fake.test', null, false, $quietly);
    $check($again->scopeList() === [['name' => 'old', 'address' => $made['address'], 'can_read' => true]] && $codeOf(static fn () => $again->scopeCard('old')) === 'scope_not_made_here',
        'a scope made before made_here was kept is listed as before and not signed');
    $again->close();

    // Through transports this machine has: each says where it is reached as it starts, and the home keeps it.
    $savedLocal = getenv('LOCALAPPDATA');
    $savedState = getenv('XDG_STATE_HOME');
    $savedOverride = Http::$override;
    putenv('LOCALAPPDATA=' . $cRoot . DIRECTORY_SEPARATOR . 'state');
    putenv('XDG_STATE_HOME=' . $cRoot . DIRECTORY_SEPARATOR . 'state');
    Http::$override = static fn (): array => [0, ['error' => 'no answer: nobody is there', 'fix' => 'Nothing to do: this is the test.'], []];
    $package = static function (string $name, string $medium, array $says) use ($cRoot): string {
        $folder = $cRoot . DIRECTORY_SEPARATOR . 'transports' . DIRECTORY_SEPARATOR . $name;
        @mkdir($folder, 0700, true);
        file_put_contents($folder . DIRECTORY_SEPARATOR . 'aamio-addon.json', json_encode(['aamio_addon' => 3, 'name' => $name, 'version' => '0.1.0',
            'transport' => ['medium' => $medium, 'start' => ['php' => 'transport.php'], 'platforms' => ['linux', 'darwin', 'win32'], 'permissions' => []]]));
        file_put_contents($folder . DIRECTORY_SEPARATOR . 'says.json', json_encode($says));
        file_put_contents($folder . DIRECTORY_SEPARATOR . 'transport.php', '<?php
$manifest = json_decode((string) file_get_contents(__DIR__ . "/aamio-addon.json"), true);
$says = json_decode((string) file_get_contents(__DIR__ . "/says.json"), true);
while (($line = fgets(STDIN)) !== false) {
    $message = json_decode($line, true);
    $kind = is_array($message) ? ($message["t"] ?? null) : null;
    if ($kind === "hello") {
        fwrite(STDOUT, json_encode(["t" => "describe", "name" => $manifest["name"], "version" => $manifest["version"], "aamio_addon" => 3, "medium" => $manifest["transport"]["medium"], "properties" => ["max_frame_up" => 100, "max_frame_down" => 100,
            "rate_up" => 1000, "rate_down" => 1000, "direction" => "duplex", "addressing" => "none", "link_ack" => false, "airtime" => null, "metadata_visible_to" => "range", "medium_encrypts" => false]]) . "\n");
        if (($message["probe"] ?? false) !== true) {
            fwrite(STDOUT, json_encode(["t" => "ready", "credit" => 4, "sends_read" => 0, "here" => $says]) . "\n");
        }
    } elseif ($kind === "stop") {
        break;
    }
}
');

        return $folder;
    };
    $opened = [];
    try {
        putenv('AAMIO_ADDONS=' . $package('lan', 'lan', ['lan:192.168.2.22:47474']) . ',' . $package('earshot-link', 'sound', []));
        Addons::reset();
        $t = $opened[] = $fresh();
        $t->scopeNew('stue');
        $card = $t->scopeCard('stue', null, null, ['lan', 'sound'])['card'] ?? '';
        $check(str_contains($card, '&v=lan:192.168.2.22:47474,sound&k='), 'lan where its transport is reached, sound alone, as its transport gives no address', $card);
        $check(substr_count($t->scopeCard('stue', null, null, 'sound,internet')['card'], '&v=sound,internet&') === 1 && !str_contains($t->scopeCard('stue', null, null, ['internet'])['card'], '&v='),
            'a text with commas as on the command line, and internet alone adds no v');
        $check($codeOf(static fn () => $t->scopeCard('stue', str_repeat('n', 32), null, ['lan', 'internet'])) === 'card_too_long' && $codeOf(static fn () => $t->scopeCard('stue', null, null, ['bt'])) === 'medium_not_here',
            'a card over 128 bytes is refused, and so is a medium no transport here carries');
    } finally {
        foreach ($opened as $runtime) {
            $runtime->close();
        }
        Http::$override = $savedOverride;
        $savedLocal === false ? putenv('LOCALAPPDATA') : putenv('LOCALAPPDATA=' . $savedLocal);
        $savedState === false ? putenv('XDG_STATE_HOME') : putenv('XDG_STATE_HOME=' . $savedState);
        putenv('AAMIO_ADDONS');
        Addons::reset();
    }

    // The command line prints the card and its proof.
    $cli = static fn (string ...$words): array => $cliRun(array_merge($childPhp, [dirname(__DIR__) . '/bin/aamio', '--home', $home, '--host', 'http://127.0.0.1:9', '--no-archive'], $words));
    $before = time();
    [$code, $out, $err] = $cli('scope', 'card', 'stue', '--name', 'stue-tv', '--valid-for', '120');
    $said = json_decode($out, true) ?? [];
    $check($code === 0 && ($said['scope'] ?? null) === 'stue' && \Aamio\Qrcast\Card::check($said['card'] ?? null, $said['proof'] ?? null, $before) === 'verified'
        && str_contains($said['card'] ?? '', 'n=stue-tv&t=' . ($said['expires_at'] ?? 0) . '&') && ($said['expires_at'] ?? 0) - $before >= 120 && ($said['expires_at'] ?? 0) - $before <= 125,
        'the command line prints the card and its proof', json_encode([$code, $out, $err]));
    [$code, $out] = $cli('scope', 'card', 'stue', '--valid-for', '0');
    $check($code === 1 && (json_decode($out, true)['error_code'] ?? null) === 'invalid_valid_for', 'and says a time it turns down as the core says every value it turns down', json_encode([$code, $out]));
    [$code, , $err] = $cli('scope', 'card', 'stue', '--valid-for', 'an hour');
    $check($code === 2 && str_contains($err, '--valid-for is a whole number'), 'and a time that is no number is a usage error, before the home is opened', $err);
    [$code, $out] = $cli('scope', 'card', 'stue', '--via', 'lan:10.0.0.9:47474');
    $check($code === 1 && (json_decode($out, true)['error_code'] ?? null) === 'invalid_via', 'and so is an address given for a medium', $out);
    [$code, $out] = $cli('scope', 'card', 'stue', '--help');
    $check($code === 0 && str_contains($out, 'aamio scope card NAME [--name CARD] [--valid-for SECONDS] [--via MEDIA]'), 'scope card --help says its usage', $out);

    // Over MCP the tool signs, and a refusal is an error.
    $tools = array_column(McpServer::coreTools(), null, 'name');
    $tool = $tools['aamio_scope_card'] ?? [];
    $properties = array_keys($tool['inputSchema']['properties'] ?? []);
    sort($properties);
    $check(($tool['inputSchema']['required'] ?? null) === ['scope'] && $properties === ['name', 'scope', 'valid_for', 'via']
        && ($tool['annotations']['readOnlyHint'] ?? null) === true && ($tool['annotations']['idempotentHint'] ?? null) === false
        && str_contains($tool['description'] ?? '', 'to aamio_addon_qrcast_show_signed to show them or to aamio_addon_earshot_broadcast_signed to play them'),
        'the tool takes the scope, and a name, a time and the media, and names the tools that show and play what it makes', json_encode($tool));
    $m = new Runtime($home, 'https://fake.test', null, false, $quietly);
    $server = new McpServer($m);
    $signedThere = $server->dispatch('aamio_scope_card', ['scope' => 'stue', 'via' => ['internet']]);
    $refused = $server->dispatch('aamio_scope_card', ['scope' => 'stue', 'valid_for' => 0]);
    $check(($signedThere['isError'] ?? null) === false && \Aamio\Earshot\Card::check($signedThere['structuredContent']['card'] ?? null, $signedThere['structuredContent']['proof'] ?? null, time()) === 'verified'
        && ($refused['isError'] ?? null) === true && str_contains((string) json_encode($refused), 'invalid_valid_for'), 'over MCP the tool signs, and a refusal is an error', json_encode([$signedThere, $refused]));
    $called = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'aamio_scope_card', 'arguments' => ['scope' => 'theirs']]]);
    $check(($called['result']['isError'] ?? null) === true && ($called['result']['structuredContent']['error_code'] ?? null) === 'scope_not_made_here', 'and a call says why a scope added here is not signed', json_encode($called));
    $m->close();
    $savedAddons === false ? putenv('AAMIO_ADDONS') : putenv('AAMIO_ADDONS=' . $savedAddons);
    Addons::reset();
})();

echo "scopes: a write that fails says what did not change and what to do\n";

// A review of 30 November 2026: aamio-python said to free the disk whatever failed, and this runtime said "could not
// write" and the path alone. The three say the same now: what did not change, and what to do, by what failed.
(static function () use ($root, $check): void {
    $wRoot = $root . DIRECTORY_SEPARATOR . 'scope-write';
    mkdir($wRoot, 0700, true);
    $r = new Runtime($wRoot . DIRECTORY_SEPARATOR . 'home', 'https://fake.test', null, false, static function (string $line): void {
    });
    $r->scopeNew('team');
    $file = $r->home . DIRECTORY_SEPARATOR . 'scopes.json';
    $before = (string) file_get_contents($file);
    $blocker = $file . '.tmp';
    mkdir($blocker);
    $said = [];
    foreach ([[static fn () => $r->scopeNew('second'), 'scope second was not made'],
              [static fn () => $r->scopeAdd('other', null, '2o3wek6doqhqatib63vj'), 'scope other was not kept'],
              [static fn () => $r->scopeRemove('team'), 'scope team is still held']] as [$act, $unchanged]) {
        try {
            $act();
            $said[] = null;
        } catch (\Throwable $error) {
            $said[] = [Runtime::errorCode($error), $error->getMessage(), $unchanged];
        }
    }
    rmdir($blocker);
    $fits = true;
    foreach ($said as $one) {
        $access = 'Give this user write access to ' . $r->home . ', then do it again.';
        $check_home = 'Check that ' . $r->home . ' can be written, then do it again.';
        $fits = $fits && is_array($one) && $one[0] === 'not_saved' && str_starts_with($one[1], 'scopes.json could not be written (')
            && str_contains($one[1], '), so ' . $one[2] . '. ')
            && (str_ends_with($one[1], $access) && preg_match('/\((EACCES|EPERM|EROFS)\)/', $one[1]) === 1
                || str_ends_with($one[1], $check_home) && str_contains($one[1], '(could not write)'));
    }
    $check($fits && (string) file_get_contents($file) === $before && array_column($r->scopeList(), 'name') === ['team'],
        'a scope that cannot be written down is not made, kept or removed, says so, and says what to do by what failed', json_encode($said));

    $advice = static fn (string $phpSaid): array => (fn (string $text): array => $this->writeFailure($text))->call($r, $phpSaid);
    $check($advice('file_put_contents(x): Failed to open stream: No space left on device') === ['ENOSPC', 'Free the disk, then do it again.']
        && $advice('file_put_contents(x): Failed to open stream: Permission denied') === ['EACCES', 'Give this user write access to ' . $r->home . ', then do it again.']
        && $advice('rename(x,y): Read-only file system') === ['EROFS', 'Give this user write access to ' . $r->home . ', then do it again.']
        && $advice('rename(x,y): Access is denied (code: 5)') === ['EACCES', 'Give this user write access to ' . $r->home . ', then do it again.']
        && $advice('file_put_contents(x): Failed to open stream: Is a directory') === ['could not write', 'Check that ' . $r->home . ' can be written, then do it again.'],
        'the advice follows what failed: a full disk, access refused, or the home itself');
    $r->close();
})();
