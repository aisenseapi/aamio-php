<?php

declare(strict_types=1);

/*
 * What a program built on this runtime needs to send files, as aamio-files for PHP does with it: a send to an address
 * with a reply address of the program's own, the entry of a message read with a cursor of its own, and what a partner's
 * transport takes and turned away. From 0.4.13. Against the fake service in memory, and a carrier over a stub medium
 * put where a running transport's is. The same checks as npm aamio's test/node-files-support.test.mjs.
 *
 * Included by tests/runtime.php, with $a, $b, $root and $check in scope.
 */

use Aamio\Carrier;
use Aamio\Carry;
use Aamio\CarryRefused;
use Aamio\CarryState;
use Aamio\Coded;
use Aamio\Runtime;
use Aamio\TransportProcess;
use Aamio\Transports;

echo "what a program needs to send files\n";

(static function () use ($a, $b, $root, $check): void {
    $quiet = static function (string $line): void {
    };
    $codeOf = static function (callable $call): ?string {
        try {
            $call();
        } catch (Coded $error) {
            return $error->errorCode();
        }

        return null;
    };
    $inbox = $b->ensureInbox();
    $b->read();
    $reply = 'abcdefghijklmnopqrst';
    $check($codeOf(static fn () => $a->sendTo($inbox->w, $b->keys->public, null, 'x', null, 'not-an-address')) === 'invalid_arguments',
        'a reply address that is no write address is refused before anything is sent');
    $check($codeOf(static fn () => $a->sendTo('not-an-address', $b->keys->public, null, 'x')) === 'invalid_arguments',
        'and so is an address to send to that is none');
    $a->sendTo($inbox->w, $b->keys->public, null, 'files', ['files' => ['v' => 1]], $reply);
    $a->sendTo($inbox->w, $b->keys->public, null, 'chat');
    $read = $b->read();
    $bodies = array_column($read, 'body');
    $check(count($bodies) === 2 && ($bodies[0]['reply_to'] ?? null) === $reply && ($bodies[0]['data'] ?? null) === ['files' => ['v' => 1]],
        'a send names the reply address it is given, with the data as sent', (string) json_encode($bodies));
    $check(($bodies[1]['reply_to'] ?? null) === $a->ensureInbox()->w, 'and the inbox, as before, when none is given');
    $check(count($read) === 2 && $read[0]['encrypted'] === true && $read[0]['signed'] === true && $read[0]['from_key'] === $a->keys->public,
        'sealed to the key given and signed by this one');

    // readEntry, from a read with a cursor of the program's own: the same entry read gives.
    $a->sendTo($inbox->w, $b->keys->public, null, 'own cursor', ['files' => ['v' => 1, 'kind' => 'accept']]);
    $raw = $b->client->read($inbox->w, $inbox->readKey, $inbox->after, 0, null, 32);
    $entries = [];
    foreach ($raw['body']['messages'] ?? [] as $message) {
        $entries[] = $b->readEntry($inbox, $message);
    }
    $last = end($entries) ?: [];
    $check((new \ReflectionMethod(Runtime::class, 'readEntry'))->isPublic() && ($last['body']['text'] ?? null) === 'own cursor'
        && ($last['body']['data']['files']['kind'] ?? null) === 'accept' && $last['verified'] === true && $last['encrypted'] === true,
        'readEntry is public, and gives the entry of a message read with a cursor of the program own', (string) json_encode(['text' => $last['body']['text'] ?? null]));
    $b->read();

    // The carrier's bare time: the frames' time on the medium, headers counted, as aamio-python's carrier gives it.
    $processOf = static function (int $frame, int|float $rate): TransportProcess {
        $process = new TransportProcess('stub', '0.1.0', ['stub'], null, []);
        $process->properties = ['max_frame_up' => $frame, 'max_frame_down' => $frame, 'rate_up' => $rate, 'rate_down' => $rate];

        return $process;
    };
    $carrierOver = static fn (int $frame, int|float $rate, Runtime $runtime, string $pk): Carrier => new Carrier(new CarryState($runtime->keys),
        $processOf($frame, $rate), CarryState::profile('sealed'), [$pk], clock: static fn (): float => 1000.0, wall: static fn (): int => 1794700000);
    $frames = static fn (int $size, int $frame): int => intdiv($size + ($frame - Carry::FRAME_HEADER) - 1, $frame - Carry::FRAME_HEADER);
    $bareOk = true;
    $probe = $carrierOver(255, 50, $a, str_repeat("\x01", 32));
    foreach ([0, 100, 246, 247, 20000] as $size) {
        $bareOk = $bareOk && abs($probe->bare($size) - (255 / 50) * ($size + Carry::FRAME_HEADER * $frames($size, 255)) / 255) < 1e-9;
    }
    $check($bareOk && $carrierOver(255, 0, $a, str_repeat("\x01", 32))->bare(1000) === 0.0,
        "a carrier's bare time is its frames' time on the medium with their headers, and nothing on a medium that gives no rate");
    $check(Carry::MOST_FRAMES === 255 && (static function (): bool {
            try {
                Carry::split(str_repeat('x', 256 * (64 - Carry::FRAME_HEADER)), 64);
            } catch (CarryRefused $refused) {
                return $refused->carryCode === 'carry_too_large' && str_contains($refused->getMessage(), 'the most is 255');
            }

            return false;
        })(), 'an envelope is split into 255 frames at the most, MOST_FRAMES');

    // A home whose partner is bound to the stub transport under a profile, with a carrier of that frame standing where a
    // running transport's would: nothing is started.
    $made = 0;
    $bound = static function (int $frame = 255, int|float $rate = 4000, string $profile = 'sealed', ?array $add = null) use ($root, $quiet, $b, $carrierOver, &$made): array {
        $dir = $root . DIRECTORY_SEPARATOR . 'files-support-' . (++$made);
        $runtime = new Runtime($dir, 'https://fake.test', null, true, $quiet);
        $runtime->partnerAdd('bob', $b->keys->public);
        if ($add !== null) {
            Transports::profileAdd($runtime, $profile, $add['readable'] ?? false, null, null, $add['max_content'] ?? null);
        }
        $service = $runtime->transportService();
        $service->config->bind($b->keys->public, 'stub', $profile);
        $pk = sodium_base642bin($b->keys->public, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $carrier = $carrierOver($frame, $rate, $runtime, $pk);
        $service->running['stub'] = ['manifest' => null, 'process' => null, 'carrier' => $carrier, 'crashes' => [], 'next' => 0.0, 'down' => null];

        return [$runtime, $service, $carrier, $pk];
    };
    $sealedOverhead = Carry::SEALED_OUTER + Carry::INNER_HEAD + Carry::SIGNATURE + Carry::MAC;
    $readableOverhead = Carry::READABLE_HEAD + Carry::SIGNATURE;
    $check($sealedOverhead === 147 && $readableOverhead === 97, 'a sealed envelope adds 147 bytes to its content and a readable one 97');
    foreach ([255, 64] as $frame) {
        [$runtime, $service, $carrier, $pk] = $bound($frame);
        $said = $service->limits($pk);
        $check([$said['via'], $said['profile'], $said['sealed'], $said['frame']] === ['stub', Transports::DEFAULT_PROFILE, true, $frame]
            && $said['max_content'] === Carry::MOST_FRAMES * ($frame - Carry::FRAME_HEADER) - $sealedOverhead
            && $said['seconds'] === $carrier->patience(0) && $said['least'] === $carrier->bare($sealedOverhead),
            "limits says the route's transport, its frame of $frame bytes and the most a sealed message carries", (string) json_encode($said));
        $runtime->close();
    }
    [$runtime, $service, , $pk] = $bound(255, 4000, 'small', ['max_content' => 5000]);
    $check($service->limits($pk)['max_content'] === 5000, "a profile's own most wins when it is smaller");
    $runtime->close();
    [$runtime, $service, , $pk] = $bound(64, 4000, 'open', ['readable' => true]);
    $said = $service->limits($pk);
    $check($said['sealed'] === false && $said['profile'] === 'open' && $said['max_content'] === Carry::MOST_FRAMES * (64 - Carry::FRAME_HEADER) - $readableOverhead,
        'and a readable one says so, with the most a readable message carries', (string) json_encode($said));
    $runtime->close();
    [$runtime, $service, , $pk] = $bound(255, 4000);
    [$small, $big] = [$service->limits($pk, 100)['seconds'], $service->limits($pk, 20000)['seconds']];
    $expected = Carrier::SLACK * (255 / 4000) * (4 * $frames(Carrier::ANSWER_BYTES, 255) + $frames(20000 + Carrier::MESSAGE_BYTES, 255));
    $check($small > 0 && $small < $big && abs($big - $expected) < 1e-9, "the time a send waits is the carrier's patience, and grows with the size");
    $runtime->close();

    $dir = $root . DIRECTORY_SEPARATOR . 'files-support-unbound';
    $runtime = new Runtime($dir, 'https://fake.test', null, true, $quiet);
    $runtime->partnerAdd('bob', $b->keys->public);
    $pk = sodium_base642bin($b->keys->public, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $check($codeOf(static fn () => $runtime->transportService()->limits($pk)) === 'transport_unbound', 'a partner without a transport is refused');
    $runtime->close();
    [$runtime, $service, , $pk] = $bound();
    $service->running['stub']['carrier'] = null;
    $down = null;
    try {
        $service->limits($pk, 0, 0.2);
    } catch (Coded $error) {
        $down = [$error->errorCode(), $error->getMessage()];
    }
    $check(($down[0] ?? null) === 'transport_down' && str_contains((string) ($down[1] ?? ''), 'did not come up within 0 seconds'),
        'and a transport that does not come up says so', (string) json_encode($down));
    $runtime->close();

    [$runtime, $service, $carrier, $pk] = $bound();
    $alice = bin2hex($pk);
    $carol = str_repeat('cc', 32);
    foreach ([[$alice, 'bb', 'carry_session_expired', true], [$alice, 'aa', 'carry_nonce_unknown', false], [$carol, 'cc', 'carry_too_large', false]] as [$who, $session, $code, $answered]) {
        $said = $who . ':' . $session . ':' . $code;
        $carrier->refusalsSaid[$said] = true;
        if ($answered) {
            $carrier->refusalsAnswered[$said] = true;
        }
    }
    $check($service->refused($pk) === [
        ['session' => 'aa', 'code' => 'carry_nonce_unknown', 'answered' => false],
        ['session' => 'bb', 'code' => 'carry_session_expired', 'answered' => true],
    ] && $service->refused(str_repeat("\x07", 32)) === [], 'refused lists what was turned away from a partner, each once, with whether a receipt went back');
    $runtime->close();
})();
