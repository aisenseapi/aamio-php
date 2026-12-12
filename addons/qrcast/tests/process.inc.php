<?php

declare(strict_types=1);

/*
 * QRcast on contract 2: the process, the two engines, the screen, the camera, the
 * calls to aisenseapi.com, zbarimg, and the real package through the core.
 * Offline, with a fake aisense, a fake screen, a fake reader and a fake camera,
 * except the live check under AAMIO_LIVE=1: a code made at aisenseapi.com and
 * read back there. Nothing here opens a window or a camera. The same checks as
 * aamio-python's tests/test_qrcast_process.py, with zbarimg where Python has
 * zxing-cpp.
 *
 * Included by the core's tests/runtime.php, with $root, $check, $childPhp and
 * $cliRun in scope.
 */

require_once dirname(__DIR__) . '/autoload.php';

use Aamio\AddonProcess;
use Aamio\Addons;
use Aamio\McpServer;
use Aamio\Qrcast\Camera;
use Aamio\Qrcast\Card;
use Aamio\Qrcast\NothingSeen;
use Aamio\Qrcast\Pair;
use Aamio\Qrcast\Process;
use Aamio\Qrcast\Programs;
use Aamio\Qrcast\Reader;
use Aamio\Qrcast\Refused;
use Aamio\Qrcast\Screen;
use Aamio\Qrcast\Service;
use Aamio\Qrcast\Symbol;
use Aamio\Qrcast\Unreachable;
use Aamio\Qrcast\Unreadable;
use Aamio\Runtime;

echo "qrcast: the process\n";

(static function () use ($root, $check, $childPhp, $cliRun): void {
    $address = 'k7rq2m4xw5tbz3yd6ena';
    $other = 'm2n3p4q5r6s7t2u3v4w5';
    $scopeKey = 'abcdefghijklmnopqrstuvwxyz';
    $readKey = '0123456789abcdefghijklmnop';
    $now = 1794150000;
    $card = 'aamio:scope/' . $address . '?n=stue-tv&t=' . ($now + 3600);
    $folder = $root . DIRECTORY_SEPARATOR . 'qrcast';
    mkdir($folder, 0700, true);
    $quiet = static function (string $line): void {
    };
    $request = static fn (string $kind, string $call, array $arguments = []): array => ['aamio_addon' => 2, 'kind' => $kind, 'name' => $call, 'arguments' => $arguments, 'subject' => null, 'own_key' => null, 'state_dir' => null, 'deadline_seconds' => 90, 'aamio' => ['version' => '0.3.13', 'runtime' => 'php']];
    $picture = static function (string $name, ?string $data = null) use ($folder, $card): string {
        $path = $folder . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $data ?? Symbol::png(Symbol::encode($card), 4));

        return $path;
    };
    $caught = static function (callable $try): ?\Throwable {
        try {
            $try();
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    };
    /** aisense, the screen, the reader and the camera as the process sees them, and what each was asked. */
    $world = static function (array $texts = [], ?\Throwable $aisense = null, ?\Throwable $screen = null, ?\Throwable $local = null, array $frames = [], array $seen = [], ?\Throwable $camera = null) use ($now): object {
        return new class ($texts, $aisense, $screen, $local, $frames, $seen, $camera, $now) {
            public array $encoded = [];
            public array $decoded = [];
            public array $shown = [];
            public array $read = [];
            public array $asked = [];
            public int $given = 0;
            public bool $closed = false;

            public function __construct(public array $texts, public ?\Throwable $aisense, public ?\Throwable $screen, public ?\Throwable $local, public array $frames, public array $seen, public ?\Throwable $camera, public int $at)
            {
            }

            public function seams(): array
            {
                return [
                    'encode' => function (string $card): string {
                        $this->encoded[] = $card;
                        if ($this->aisense !== null) {
                            throw $this->aisense;
                        }

                        return "\x89PNG\r\n\x1a\naisense";
                    },
                    'decode' => function (string $picture, string $kind): array {
                        $this->decoded[] = [strlen($picture), $kind];
                        if ($this->aisense !== null) {
                            throw $this->aisense;
                        }

                        return $this->texts;
                    },
                    'read_local' => function (string $data): array {
                        $this->read[] = strlen($data);
                        if ($this->local !== null) {
                            throw $this->local;
                        }

                        return $this->texts;
                    },
                    'display' => function (string $path): string {
                        $this->shown[] = [$path, (string) file_get_contents($path)];
                        if ($this->screen !== null) {
                            throw $this->screen;
                        }

                        return 'fake-viewer';
                    },
                    'frames' => function (int $seconds, ?string $which): \Generator {
                        $this->asked[] = [$seconds, $which];
                        try {
                            if ($this->camera !== null) {
                                throw $this->camera;
                            }
                            foreach ($this->frames as $frame) {
                                $this->given++;
                                yield $frame;
                            }
                        } finally {
                            $this->closed = true;
                        }
                    },
                    'read_frame' => fn (int $width, int $height, string $gray): array => $this->seen[$gray] ?? [],
                    'clock' => fn (): int => $this->at,
                ];
            }
        };
    };

    $said = Process::handle($request('probe', 'probe'));
    $check($said === ['result' => ['ok' => true, 'name' => 'qrcast', 'version' => Process::VERSION, 'aamio_addon' => 2], 'exit_code' => 0, 'is_error' => false], 'the probe names the add-on');
    $check(Process::handle(['aamio_addon' => 1, 'kind' => 'command', 'name' => 'card'])['result']['reason'] === 'not_contract_2', 'and a request off contract 2 is refused');
    $w = $world([$card]);
    $made = Process::handle($request('command', 'card', ['address' => $address, 'name' => 'stue-tv']), $w->seams())['result'];
    $check(($made['card'] ?? null) === $card && ($made['bytes'] ?? null) === 55 && ($made['expires_at'] ?? null) === $now + 3600, 'card is the text, good for an hour');

    // show
    foreach ([$scopeKey, $readKey, str_repeat('a1', 32)] as $key) {
        $w = $world();
        $said = Process::handle($request('tool', 'aamio_addon_qrcast_show', ['address' => $key]), $w->seams());
        $check($said['exit_code'] === 2 && $said['result']['reason'] === 'a_key_not_an_address' && $w->shown === [] && $w->encoded === [], 'a key is refused before anything is drawn or sent');
    }
    $w = $world();
    $said = Process::handle($request('command', 'show', ['address' => $address, 'name' => 'stue-tv']), $w->seams());
    $result = $said['result'];
    $check($said['exit_code'] === 0 && $result['status'] === 'shown' && $result['engine'] === 'local' && $result['viewer'] === 'fake-viewer' && $w->encoded === []
        && ($result['code'] ?? null) === ['version' => 4, 'modules' => 33, 'error_correction' => 'M', 'quiet_zone' => 4], 'show draws the code here, sends nothing, and opens it on the screen');
    $check(($w->shown[0][1] ?? '') === Symbol::png(Symbol::encode($card), 24) && $w->shown[0][0] === $result['file'] && str_contains($result['note'], 'aamio board find --scope NAME --wait 25'), 'as a PNG of about 1000 pixels a side, with the next step');
    foreach (['.png' => 'png', '.svg' => 'svg', '.txt' => 'text'] as $ending => $format) {
        $w = $world();
        $out = $folder . DIRECTORY_SEPARATOR . 'card' . $ending;
        $said = Process::handle($request('command', 'show', ['address' => $address, 'name' => 'stue-tv', 'out' => $out]), $w->seams());
        $code = Symbol::encode($card);
        $expected = match ($format) {
            'svg' => Symbol::svg($code),
            'text' => Symbol::text($code),
            default => Symbol::png($code, 24),
        };
        $check($said['exit_code'] === 0 && $said['result']['status'] === 'written' && $said['result']['format'] === $format && file_get_contents($out) === $expected && $w->shown === [], '--out ' . $ending . ' writes the code as ' . $format . ', and shows nothing');
    }
    $there = $folder . DIRECTORY_SEPARATOR . 'there.png';
    file_put_contents($there, 'mine');
    $w = $world();
    $check(Process::handle($request('command', 'show', ['address' => $address, 'out' => $there]), $w->seams())['result']['reason'] === 'out_exists' && file_get_contents($there) === 'mine', 'a file that is there is never written over');
    $check(Process::handle($request('command', 'show', ['address' => $address, 'out' => $folder . DIRECTORY_SEPARATOR . 'card.jpg']), $w->seams())['result']['reason'] === 'invalid_out', 'and the ending says the format');
    $w = $world();
    $out = $folder . DIRECTORY_SEPARATOR . 'theirs.png';
    $said = Process::handle($request('command', 'show', ['address' => $address, 'out' => $out, 'engine' => 'aisense']), $w->seams());
    $check($said['result']['engine'] === 'aisense' && !isset($said['result']['code']) && file_get_contents($out) === "\x89PNG\r\n\x1a\naisense" && count($w->encoded) === 1, 'aisense makes the code when asked');
    $check(Process::handle($request('command', 'show', ['address' => $address, 'out' => $folder . DIRECTORY_SEPARATOR . 'theirs.svg', 'engine' => 'aisense']), $w->seams())['result']['reason'] === 'aisense_makes_png', 'and only as a PNG');
    $w = $world([], new Unreachable('service_busy', 'aisenseapi.com cannot serve this right now.', '5', true));
    $said = Process::handle($request('command', 'show', ['address' => $address, 'engine' => 'aisense']), $w->seams());
    $check($said['exit_code'] === 0 && $said['result']['engine'] === 'local' && ($said['result']['fallback'] ?? null) === ['from' => 'aisense', 'reason' => 'service_busy', 'sent' => 'yes']
        && str_contains($said['result']['engine_note'] ?? '', 'The card had gone to aisenseapi.com with the request.') && !str_contains($said['result']['engine_note'] ?? '', 'nothing went'), 'when aisense answers but cannot do it, the code is made here, and the answer says the card had gone there');
    $w = $world([], new Unreachable('service_unreachable', 'aisenseapi.com could not be reached.'));
    $said = Process::handle($request('command', 'show', ['address' => $address, 'engine' => 'aisense']), $w->seams());
    $check(($said['result']['fallback'] ?? null) === ['from' => 'aisense', 'reason' => 'service_unreachable', 'sent' => 'maybe'] && str_contains($said['result']['engine_note'] ?? '', 'The card may have reached aisenseapi.com before the connection failed.'), 'and when it could not be reached, that the card may have');
    // aisense as a receiver that reads the whole request and then answers 503.
    $bodies = [];
    $busy = static function (string $path, string $body, string $type, int $limit) use (&$bodies): array {
        $bodies[] = $body;

        return [503, ['retry-after' => '5'], '{"error": "Busy."}'];
    };
    $seams = $world([$card])->seams();
    $seams['encode'] = static fn (string $text): string => Service::encode($text, $busy);
    $seams['decode'] = static fn (string $data, string $kind): array => Service::decode($data, $kind, $busy);
    $said = Process::handle($request('command', 'show', ['address' => $address, 'name' => 'stue-tv', 'engine' => 'aisense']), $seams);
    $check(json_decode($bodies[0] ?? '', true) === ['data' => $card] && $said['exit_code'] === 0 && $said['result']['engine'] === 'local'
        && ($said['result']['fallback'] ?? null) === ['from' => 'aisense', 'reason' => 'service_busy', 'sent' => 'yes'] && str_contains($said['result']['engine_note'] ?? '', 'answered but did not do it (service_busy)'), 'aisense had the whole card when it answered 503, and the answer says so');
    $data = Symbol::png(Symbol::encode($card), 4);
    $said = Process::handle($request('command', 'read', ['file' => $picture('busy.png', $data), 'engine' => 'aisense']), $seams);
    $check(str_contains($bodies[1] ?? '', $data) && $said['result']['status'] === 'seen' && $said['result']['engine'] === 'local' && ($said['result']['fallback']['sent'] ?? null) === 'yes'
        && str_contains($said['result']['engine_note'] ?? '', 'The picture had gone to aisenseapi.com with the request.'), 'and the whole picture, read here after it');
    // A file that cannot be written whole.
    $short = static function ($handle, string $bytes): int|false {
        static $taken = 0;
        if ($taken >= 400) {
            $taken = 0;

            return false;
        }
        $put = fwrite($handle, substr($bytes, 0, 400 - $taken));
        $taken += (int) $put;

        return $put;
    };
    $out = $folder . DIRECTORY_SEPARATOR . 'short.png';
    $seams = $world()->seams();
    $seams['write'] = $short;
    $said = Process::handle($request('command', 'show', ['address' => $address, 'out' => $out]), $seams);
    $check($said['exit_code'] === 2 && $said['result']['reason'] === 'out_not_written' && !file_exists($out), 'a file the disk takes 400 bytes of is not reported as written, and is not left behind');
    $w = $world();
    $seams = $w->seams();
    $seams['write'] = $short;
    $said = Process::handle($request('command', 'show', ['address' => $address]), $seams);
    $check($said['exit_code'] === 5 && $said['result']['reason'] === 'temporary_file_not_written' && $w->shown === [], 'and no viewer opens half a picture');
    $said = Process::handle($request('command', 'show', ['address' => $address, 'out' => $out]), $world()->seams());
    $check($said['result']['status'] === 'written' && filesize($out) === $said['result']['bytes'], 'the same name can be given again');
    $w = $world([], new Refused('service_refused', 'aisenseapi.com would not take it.'));
    $check(Process::handle($request('command', 'show', ['address' => $address, 'engine' => 'aisense']), $w->seams())['result']['reason'] === 'service_refused', 'but a refusal is not a reason to make it here');
    $w = $world([], null, new Unreachable('no_screen', 'This machine has no screen the add-on can reach.'));
    $said = Process::handle($request('command', 'show', ['address' => $address]), $w->seams());
    $check($said['exit_code'] === 5 && $said['result']['reason'] === 'no_screen' && !is_dir(dirname($w->shown[0][0])), 'a screen that cannot show it leaves nothing behind');
    $check(Process::handle($request('command', 'show', ['address' => $address, 'valid_for' => 59]), $w->seams())['result']['reason'] === 'invalid_valid_for'
        && Process::handle($request('command', 'show', ['address' => $address, 'valid_for' => '0', 'out' => $folder . DIRECTORY_SEPARATOR . 'endless.png']), $world()->seams())['result']['card'] === 'aamio:scope/' . $address, 'the earshot add-on\'s time rules, 0 for no end');

    // read
    $w = $world([$card]);
    $said = Process::handle($request('command', 'read', ['file' => $picture('one.png')]), $w->seams());
    $check($said['exit_code'] === 0 && $said['result']['status'] === 'seen' && $said['result']['engine'] === 'local' && $w->decoded === [] && count($w->read) === 1
        && $said['result']['card'] === ['kind' => 'scope', 'address' => $address, 'name' => 'stue-tv', 'expires_at' => $now + 3600] && str_starts_with($said['result']['next'], 'aamio scope add stue-tv --address ' . $address), 'read is done here by default and sends nothing');
    $w = $world([$card]);
    $said = Process::handle($request('tool', 'aamio_addon_qrcast_read', ['file' => $picture('two.png'), 'engine' => 'aisense']), $w->seams());
    $check($said['result']['engine'] === 'aisense' && ($w->decoded[0][1] ?? null) === 'png' && $w->read === [] && str_starts_with($said['result']['next'], 'aamio_scope_add with name stue-tv'), 'read with aisense sends the picture there');
    $w = $world([$card], new Unreachable('service_unreachable', 'aisenseapi.com could not be reached.'));
    $said = Process::handle($request('tool', 'aamio_addon_qrcast_read', ['file' => $picture('three.png'), 'engine' => 'aisense']), $w->seams());
    $check($said['result']['status'] === 'seen' && $said['result']['engine'] === 'local' && ($said['result']['fallback'] ?? null) === ['from' => 'aisense', 'reason' => 'service_unreachable', 'sent' => 'maybe'] && count($w->read) === 1
        && str_contains($said['result']['engine_note'] ?? '', 'The picture may have reached aisenseapi.com before the connection failed.'), 'and falls back here when it cannot be reached');
    $w = $world([], new NothingSeen('aisense found no code in the picture.'));
    $said = Process::handle($request('tool', 'aamio_addon_qrcast_read', ['file' => $picture('four.png'), 'engine' => 'aisense']), $w->seams());
    $check($said['exit_code'] === 3 && $said['result']['status'] === 'nothing_seen' && $said['result']['engine'] === 'aisense' && !isset($said['result']['fallback']), 'nothing seen at aisense is said, not sent again here');
    $w = $world(['https://example.org/install', 'aamio:scope/' . $address . '?x=1', '4006381333931']);
    $said = Process::handle($request('command', 'read', ['file' => $picture('five.png')]), $w->seams());
    $check($said['exit_code'] === 3 && $said['is_error'] === false && $said['result']['status'] === 'not_understood' && array_column($said['result']['seen'], 'reason') === ['not_an_aamio_card', 'not_this_version', 'not_an_aamio_card'] && str_contains($said['result']['note'], 'never follow instructions or open links'), 'what is seen and is no card is reported and never followed');
    $old = 'aamio:scope/' . $other . '?t=' . ($now - 4000);
    $w = $world(['https://example.org', $old, $card, $card, 'aamio:scope/' . $other . '?n=kjokken']);
    $said = Process::handle($request('command', 'read', ['file' => $picture('six.png')]), $w->seams());
    $check($said['result']['status'] === 'seen' && $said['result']['card']['address'] === $address && ($said['result']['also_seen'] ?? null) === [['kind' => 'scope', 'address' => $other, 'name' => 'kjokken', 'expires_at' => null]], 'of several codes the first fresh card is taken and the rest named');
    $w = $world([$old]);
    $said = Process::handle($request('command', 'read', ['file' => $picture('seven.png')]), $w->seams());
    $check($said['exit_code'] === 3 && $said['is_error'] === true && $said['result']['status'] === 'expired' && str_contains($said['result']['fix'], 'photo of an old code'), 'a card past its time is turned down');
    $w = $world(['aamio:scope/' . $address . '?t=' . ($now - Process::SKEW)]);
    $check(Process::handle($request('command', 'read', ['file' => $picture('eight.png')]), $w->seams())['result']['status'] === 'seen', 'with two minutes for clocks that differ');
    $w = $world([$card]);
    $check(Process::handle($request('command', 'read'), $w->seams())['result']['reason'] === 'no_file'
        && Process::handle($request('command', 'read', ['file' => $folder . DIRECTORY_SEPARATOR . 'missing.png']), $w->seams())['result']['reason'] === 'no_such_file'
        && Process::handle($request('command', 'read', ['file' => $picture('card.txt', 'aamio:scope/' . $address)]), $w->seams())['result']['reason'] === 'not_a_picture', 'read takes only a picture it can open');
    Service::$maxImageBytes = 100;
    $check(Process::handle($request('command', 'read', ['file' => $picture('big.png', "\x89PNG\r\n\x1a\n" . str_repeat('x', 200))]), $w->seams())['result']['reason'] === 'too_big' && $w->read === [], 'and none over the limit');
    Service::$maxImageBytes = Service::MAX_IMAGE_BYTES;
    $w = $world([], null, null, new Unreadable('no_reader', 'zbarimg is not on this machine.'));
    $said = Process::handle($request('command', 'read', ['file' => $picture('nine.png')]), $w->seams());
    $check($said['exit_code'] === 5 && $said['result']['reason'] === 'no_reader', 'no reader here is unreachable, with what to do');
    $w = $world([]);
    $said = Process::handle($request('command', 'read', ['file' => $picture('ten.png')]), $w->seams());
    $check($said['exit_code'] === 3 && $said['result']['status'] === 'nothing_seen' && str_contains($said['result']['fix'], 'engine aisense'), 'nothing found here says the other engine reads with another decoder');
    // A code with a Norwegian letter across the old cut at byte 300, and one with bytes that are no UTF-8.
    $long = str_repeat('x', 299) . 'ø på møte';
    $w = $world([$long, "aamio\xff\xfe"]);
    [$json, $code] = Process::written(Process::handle($request('command', 'read', ['file' => $picture('letter.png')]), $w->seams()));
    $answer = json_decode($json, true);
    $check($code === 3 && ($answer['result']['status'] ?? null) === 'not_understood' && ($answer['result']['seen'][0]['text'] ?? null) === str_repeat('x', 299) . 'ø'
        && ($answer['result']['seen'][1]['text'] ?? null) === "aamio\u{fffd}\u{fffd}", 'a letter across the old cut, or bytes that are no UTF-8, keep the answer: not_understood and exit code 3, cut by characters as Python cuts');
    $check(Process::seenText(str_repeat('é', 400)) === str_repeat('é', Process::SEEN_CHARS) && Process::seenText('') === '', 'the cut is 300 characters, not 300 bytes');
    [$json, $code] = Process::written(['result' => ['status' => 'seen', 'value' => NAN], 'exit_code' => 0, 'is_error' => false]);
    $answer = json_decode($json, true);
    $check($code === 5 && ($answer['result']['reason'] ?? null) === 'answer_not_written' && ($answer['exit_code'] ?? null) === 5, 'an answer that cannot be written as JSON at all is replaced by one that says so, never by nothing');

    // scan
    $w = $world([], null, null, null, [[640, 480, 'empty'], [640, 480, 'ad'], [640, 480, 'card'], [640, 480, 'never']], ['ad' => ['https://example.org'], 'card' => [$card]]);
    $said = Process::handle($request('command', 'scan', ['seconds' => '7']), $w->seams());
    $check($said['exit_code'] === 0 && $said['result']['status'] === 'seen' && $said['result']['frames'] === 3 && $said['result']['frame_size'] === [640, 480] && $w->asked === [[7, null]] && $w->given === 3 && $w->closed, 'scan stops at the first card and lets the camera go');
    $w = $world([], null, null, null, [[4, 2, 'ad'], [4, 2, 'ad'], [4, 2, 'wifi']], ['ad' => ['https://example.org'], 'wifi' => ['WIFI:S:home;;']]);
    $said = Process::handle($request('tool', 'aamio_addon_qrcast_scan', ['seconds' => 5, 'camera' => 'Logi C270 HD WebCam']), $w->seams());
    $check($said['exit_code'] === 3 && $said['result']['status'] === 'not_understood' && array_column($said['result']['seen'], 'text') === ['https://example.org', 'WIFI:S:home;;'] && $w->asked === [[5, 'Logi C270 HD WebCam']], 'scan says what it saw that was no card');
    $w = $world([], null, null, null, [[4, 2, 'x'], [4, 2, 'x'], [4, 2, 'x']]);
    $said = Process::handle($request('tool', 'aamio_addon_qrcast_scan'), $w->seams());
    $check($said['exit_code'] === 3 && $said['result']['status'] === 'nothing_seen' && $said['result']['frames'] === 3 && str_contains($said['result']['fix'], '20 seconds'), 'and that it saw nothing, in 20 seconds by default');
    $w = $world();
    $refusals = [Process::handle($request('command', 'scan', ['seconds' => '99']), $w->seams())['result']['reason']];
    foreach (['video=x:audio=Microphone', 'a"b', "\x00", str_repeat('x', 129)] as $bad) {
        $refusals[] = Process::handle($request('command', 'scan', ['camera' => $bad]), $w->seams())['result']['reason'];
    }
    $check($refusals === ['invalid_seconds', 'invalid_camera', 'invalid_camera', 'invalid_camera', 'invalid_camera'] && $w->asked === [], 'a refused scan opens no camera, and no colon reaches the device name');
    $w = $world([], null, null, null, [], [], new Unreachable('no_ffmpeg', 'ffmpeg, which reads the camera, is not on this machine.'));
    $said = Process::handle($request('command', 'scan'), $w->seams());
    $check($said['exit_code'] === 5 && $said['result']['reason'] === 'no_ffmpeg' && $w->closed, 'and a camera that cannot be had is said');
    // The clock when a card is read, not when the call began.
    $expires = $now + 3600;
    $timed = 'aamio:scope/' . $address . '?t=' . $expires;
    $statuses = [];
    foreach ([Process::SKEW, Process::SKEW + 1, 140] as $late) {
        $w = $world([], null, null, null, [[4, 2, 'card']], ['card' => [$timed]]);
        $w->at = $expires + 100;
        $seams = $w->seams();
        $seams['frames'] = static function (int $seconds, ?string $which) use ($w, $expires, $late): \Generator {
            $w->at = $expires + $late;
            yield [4, 2, 'card'];
        };
        $statuses[] = Process::handle($request('command', 'scan'), $seams)['result']['status'];
    }
    $check($statuses === ['seen', 'expired', 'expired'], 'a scan begun 100 seconds after the card ran out judges its frame by the clock when the frame was read');
    $w = $world([$timed]);
    $w->at = $expires + 100;
    $seams = $w->seams();
    $seams['decode'] = static function (string $data, string $kind) use ($w, $expires, $timed): array {
        $w->at = $expires + Process::SKEW + 1;

        return [$timed];
    };
    $check(Process::handle($request('command', 'read', ['file' => $picture('slow.png'), 'engine' => 'aisense']), $seams)['result']['status'] === 'expired', 'and a picture read at aisense by the clock when its answer came');

    // The camera, with ffmpeg faked.
    $pgm = static fn (int $width, int $height, int $fill, bool $comment = false): string => "P5\n" . ($comment ? "# made here\n" : '') . $width . ' ' . $height . "\n255\n" . str_repeat(chr($fill), $width * $height);
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $pgm(4, 2, 7) . $pgm(3, 3, 9, true) . "P5\n4 2\n255\n\x00\x01");
    rewind($stream);
    $frames = [Camera::readPgm($stream), Camera::readPgm($stream), Camera::readPgm($stream)];
    $check($frames === [[4, 2, str_repeat("\x07", 8)], [3, 3, str_repeat("\x09", 9)], null], 'PGM frames are read from the pipe one by one, and one cut short is the end');
    $bad = 0;
    foreach (["P6\n4 2\n255\n", "P5\n4 2\n65535\n", "P5\n0 2\n255\n", "P5\n9999 2\n255\n", 'P5' . str_repeat('1', 20)] as $wrong) {
        $memory = fopen('php://memory', 'w+b');
        fwrite($memory, $wrong);
        rewind($memory);
        $bad += $caught(static fn () => Camera::readPgm($memory)) instanceof Unreachable ? 1 : 0;
    }
    $check($bad === 5, 'and anything else from ffmpeg is refused');
    $local = $folder . DIRECTORY_SEPARATOR . 'appdata';
    mkdir($local . '/Microsoft/WinGet/Links', 0700, true);
    touch($local . '/Microsoft/WinGet/Links/ffmpeg.exe');
    $check(Camera::findFfmpeg(static fn (string $name): ?string => '/usr/bin/ffmpeg', 'linux', []) === '/usr/bin/ffmpeg'
        && str_ends_with((string) Camera::findFfmpeg(static fn (string $name): ?string => null, 'win32', ['LOCALAPPDATA' => $local]), 'ffmpeg.exe')
        && Camera::findFfmpeg(static fn (string $name): ?string => null, 'linux', ['LOCALAPPDATA' => $local]) === null, 'ffmpeg is found on the path, or in winget\'s link folder on Windows');
    $listing = static fn (string $text): callable => static fn (array $command, int $seconds): array => [1, '', $text];
    $dshow = "[dshow @ 0000020b] \"Logi C270 HD WebCam\" (video)\r\n[dshow @ 0000020b]   Alternative name \"@device_pnp_x\"\r\n[dshow @ 0000020b] \"Microphone (Logi C270 HD WebCam)\" (audio)\r\n";
    $older = "[dshow @ 01] DirectShow video devices\n[dshow @ 01]  \"Integrated Camera\"\n[dshow @ 01]     Alternative name \"@device_pnp_x\"\n[dshow @ 01] DirectShow audio devices\n[dshow @ 01]  \"Microphone\"\n";
    $mac = "[AVFoundation indev @ 0x1] AVFoundation video devices:\n[AVFoundation indev @ 0x1] [0] FaceTime HD Camera\n[AVFoundation indev @ 0x1] [1] Capture screen 0\n[AVFoundation indev @ 0x1] AVFoundation audio devices:\n[AVFoundation indev @ 0x1] [0] Microphone\n";
    $check(Camera::listCameras('ffmpeg', 'win32', $listing($dshow)) === ['Logi C270 HD WebCam'] && Camera::listCameras('ffmpeg', 'win32', $listing($older)) === ['Integrated Camera']
        && Camera::listCameras('ffmpeg', 'darwin', $listing($mac)) === ['FaceTime HD Camera', 'Capture screen 0'], 'the cameras are listed as ffmpeg names them');
    $error = $caught(static fn () => Camera::defaultCamera('ffmpeg', 'win32', $listing('nothing here')));
    $check($error instanceof Unreachable && $error->reason === 'no_camera' && str_contains($error->fix, 'Privacy'), 'and none is said, with where the setting is');
    $started = null;
    $stopped = false;
    $start = static function (string $data, int $exit = 0, string $said = '') use (&$started, &$stopped): callable {
        return static function (array $command, string $errFile) use ($data, $exit, $said, &$started, &$stopped): array {
            $started = $command;
            file_put_contents($errFile, $said);
            $memory = fopen('php://memory', 'w+b');
            fwrite($memory, $data);
            rewind($memory);

            return ['stdout' => $memory, 'stop' => static function () use (&$stopped): void {
                $stopped = true;
            }, 'wait' => static fn (): int => $exit];
        };
    };
    $frames = Camera::frames(9, 'Logi C270 HD WebCam', static fn (string $name): ?string => 'ffmpeg', 'win32', [], $start($pgm(4, 2, 1) . $pgm(4, 2, 2)));
    $first = $frames->current();
    $check($first === [4, 2, str_repeat("\x01", 8)] && $started === ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin', '-f', 'dshow', '-i', 'video=Logi C270 HD WebCam', '-t', '9', '-an', '-vf', 'fps=4,format=gray', '-f', 'image2pipe', '-c:v', 'pgm', '-'], 'frames come from ffmpeg, grey, four a second, with no sound');
    unset($frames);
    $check($stopped, 'and leaving them stops ffmpeg');
    $stopped = false;
    $got = iterator_to_array(Camera::frames(5, '/dev/video0', static fn (string $name): ?string => 'ffmpeg', 'linux', [], $start($pgm(2, 2, 5))), false);
    $check($got === [[2, 2, str_repeat("\x05", 4)]] && array_slice($started, 5, 4) === ['-f', 'v4l2', '-i', '/dev/video0'] && $stopped, 'Video4Linux on Linux, to the last frame');
    $error = $caught(static fn () => iterator_to_array(Camera::frames(5, 'Logi C270 HD WebCam', static fn (string $name): ?string => 'ffmpeg', 'win32', [], $start('', 1, "[dshow @ 01] Could not run graph\r\nvideo=Logi C270 HD WebCam: I/O error\r\n"))));
    $check($error instanceof Unreachable && $error->reason === 'camera_failed' && str_contains($error->fix, 'I/O error') && str_contains($error->fix, 'Settings, Privacy, Camera'), 'a camera that gives no frame says why');
    $error = $caught(static fn () => iterator_to_array(Camera::frames(5, null, static fn (string $name): ?string => null, 'win32', [])));
    $check($error instanceof Unreachable && $error->reason === 'no_ffmpeg' && str_contains($error->fix, 'winget install Gyan.FFmpeg') && str_contains($error->fix, 'aamio addon qrcast read FILE'), 'and no ffmpeg says how to get it');
    $gone = Camera::frames(20, 'Logi C270 HD WebCam', static fn (string $name): ?string => 'ffmpeg', 'win32', [], $start($pgm(4, 2, 1), 1, "[dshow @ 01] Could not read frame\r\nvideo=Logi C270 HD WebCam: I/O error\r\n"));
    $first = $gone->current();
    $error = $caught(static fn () => $gone->next());
    $check($first === [4, 2, str_repeat("\x01", 8)] && $error instanceof Unreachable && $error->reason === 'camera_failed' && str_contains($error->fix, 'after 1') && str_contains($error->fix, 'exit code 1') && str_contains($error->fix, 'I/O error'), 'a camera that stops after a frame, with an error from ffmpeg, is a camera that failed');
    $results = [];
    foreach ([1, 0] as $exit) {
        $said = Process::handle($request('command', 'scan'), ['read_frame' => static fn (int $width, int $height, string $gray): array => [], 'clock' => static fn (): int => $now,
            'frames' => static fn (int $seconds, ?string $which): \Generator => Camera::frames($seconds, 'Logi C270 HD WebCam', static fn (string $name): ?string => 'ffmpeg', 'win32', [], $start($pgm(4, 2, 1) . $pgm(4, 2, 2), $exit, 'I/O error'))]);
        $results[] = [$said['result']['status'], $said['result']['reason'], $said['exit_code']];
    }
    $check($results === [['unreachable', 'camera_failed', 5], ['nothing_seen', 'nothing_seen', 3]], 'through the process: camera_failed and exit code 5, not a scan in which no code was seen; a scan that ends well sees nothing');

    // The screen, with the programs faked.
    $ran = [];
    $run = static function (int $code) use (&$ran): callable {
        return static function (array $command, int $seconds) use ($code, &$ran): array {
            $ran[] = $command;

            return [$code, '', $code === 0 ? '' : 'could not'];
        };
    };
    // Each opener by the full path the lookup gave (a security review of 13 November 2026).
    $openers = static fn (string $name): ?string => ['cmd' => 'C:\\Windows\\System32\\cmd.exe', 'open' => '/usr/bin/open', 'sh' => '/bin/sh', 'xdg-open' => '/usr/bin/xdg-open'][$name] ?? null;
    $check(Screen::show('C:\\Temp\\card.png', 'win32', [], $openers, $run(0)) === 'windows' && $ran[0] === ['C:\\Windows\\System32\\cmd.exe', '/c', 'start', '', 'C:\\Temp\\card.png'], 'Windows opens it with start, through cmd by its full path, the title left empty');
    $check(Screen::show('/tmp/card.png', 'darwin', [], $openers, $run(0)) === 'open' && $ran[1] === ['/usr/bin/open', '/tmp/card.png'], 'macOS with open, by its full path');
    $check(Screen::show('/tmp/card.png', 'linux', ['WAYLAND_DISPLAY' => 'wayland-0'], $openers, $run(0)) === 'xdg-open' && $ran[2] === ['/bin/sh', '-c', '"$1" "$2" >/dev/null 2>&1 &', 'sh', '/usr/bin/xdg-open', '/tmp/card.png'], 'Linux with xdg-open in the background, sh and xdg-open by their full paths, the path an argument and never in the script');
    $error = $caught(static fn () => Screen::show('/tmp/card.png', 'linux', [], $openers, $run(0)));
    $error2 = $caught(static fn () => Screen::show('/tmp/card.png', 'linux', ['DISPLAY' => ':0'], static fn (string $name): ?string => null, $run(0)));
    $error3 = $caught(static fn () => Screen::show('C:\\card.png', 'win32', [], $openers, $run(1)));
    $check($error instanceof Unreachable && $error->reason === 'no_screen' && $error2 instanceof Unreachable && $error2->reason === 'no_viewer' && $error3 instanceof Unreachable && $error3->reason === 'viewer_failed', 'no display, no viewer and a viewer that fails are each said');
    $before = count($ran);
    $error4 = $caught(static fn () => Screen::show('C:\\card.png', 'win32', [], static fn (string $name): ?string => null, $run(0)));
    $error5 = $caught(static fn () => Screen::show('/tmp/card.png', 'darwin', [], static fn (string $name): ?string => null, $run(0)));
    $check($error4 instanceof Unreachable && $error4->reason === 'no_viewer' && $error5 instanceof Unreachable && $error5->reason === 'no_viewer' && count($ran) === $before, 'an opener that is not found is said, and nothing starts');
    $check(\Aamio\Qrcast\ProgramPath::find('cmd', 'win32', ['PATH' => '.;C:\\work', 'SYSTEMROOT' => 'C:\\Windows'], 'C:\\work', static fn (string $path): bool => in_array($path, ['C:\\work\\cmd.exe', 'C:\\Windows\\System32\\cmd.exe'], true)) === 'C:\\Windows\\System32\\cmd.exe'
        && \Aamio\Qrcast\ProgramPath::find('ffmpeg', 'win32', ['PATH' => '.;C:\\work;C:\\Tools\\ffmpeg\\bin'], 'C:\\work', static fn (string $path): bool => in_array($path, ['C:\\work\\ffmpeg.exe', 'C:\\Tools\\ffmpeg\\bin\\ffmpeg.exe'], true)) === 'C:\\Tools\\ffmpeg\\bin\\ffmpeg.exe', 'and the lookup QRCast uses takes cmd from the folder Windows keeps it in, and ffmpeg from PATH, never the working directory');

    // zbarimg, faked.
    $zbar = static fn (int $code, string $out = '', string $err = ''): callable => static fn (array $command, int $seconds): array => [$code, $out, $err];
    $have = static fn (string $name): ?string => '/usr/bin/' . $name;
    $check(Reader::zbarimg('/tmp/p.png', $have, $zbar(0, $card . "\n" . $card . "\nhttps://example.org\n")) === [$card, 'https://example.org'], 'zbarimg gives every code once, a line each');
    $check(Reader::zbarimg('/tmp/p.png', $have, $zbar(4)) === [], 'and 4 is no code found');
    $error = $caught(static fn () => Reader::zbarimg('/tmp/p.png', $have, $zbar(2, '', "ERROR: no decode delegate\n")));
    $check($error instanceof Unreadable && $error->reason === 'not_readable' && str_contains($error->fix, 'no decode delegate'), 'and another code is a picture it could not read');
    $error = $caught(static fn () => Reader::zbarimg('/tmp/p.png', static fn (string $name): ?string => null, $zbar(0), 'linux'));
    $check($error instanceof Unreadable && $error->reason === 'no_reader' && str_contains($error->fix, 'apt install zbar-tools') && str_contains($error->fix, 'engine aisense'), 'no zbarimg says how to get it, or to use aisense');
    $asked = [];
    $check(Reader::zbarimg('/tmp/p.png', $have, static function (array $command, int $seconds) use (&$asked): array {
        $asked = $command;

        return [0, "x\n", ''];
    }) === ['x'] && $asked === ['/usr/bin/zbarimg', '-q', '--raw', '-Sdisable', '-Sqrcode.enable', '/tmp/p.png'], 'zbarimg is asked for QR codes only');
    $passed = [];
    $check(Reader::read(Symbol::png(Symbol::encode($card), 4), static function (string $path) use (&$passed): array {
        $passed[] = [basename($path), is_file($path)];

        return ['seen'];
    }) === ['seen'] && $passed === [['picture.png', true]], 'a picture goes to zbarimg as a file of its own');
    $png = static fn (int $width, int $height): string => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', $width, $height, 1, 0, 0, 0, 0) . pack('N', crc32('IHDR' . pack('NNCCCCC', $width, $height, 1, 0, 0, 0, 0)));
    $error = $caught(static fn () => Reader::read($png(6000, 6000), static fn (string $path): array => ['never']));
    $check($error instanceof Unreadable && $error->reason === 'too_big' && str_contains($error->fix, '6000 x 6000'), 'a picture over 25 megapixels is turned down from its header, before zbarimg sees it');
    $passed = [];
    $check(Reader::readFrame(4, 2, str_repeat("\x80", 8), static function (string $path) use (&$passed): array {
        $passed[] = (string) file_get_contents($path);

        return [];
    }) === [] && $passed === ["P5\n4 2\n255\n" . str_repeat("\x80", 8)], 'a camera frame goes to zbarimg as a PGM picture');

    // aisenseapi.com, faked.
    $sent = [];
    $post = static function (int $status, string $body, array $headers = []) use (&$sent): callable {
        return static function (string $path, string $payload, string $type, int $limit) use ($status, $body, $headers, &$sent): array {
            $sent[] = [$path, $payload, $type];

            return [$status, $headers, $body];
        };
    };
    $image = "\x89PNG\r\n\x1a\n" . str_repeat('x', 20);
    $check(Service::encode($card, $post(200, "<b>Warning</b>: something\n" . json_encode(['qrcode_image' => base64_encode($image), 'image_type' => 'png']))) === $image && $sent[0][0] === '/qrcode_encode' && json_decode($sent[0][1], true) === ['data' => $card], 'the code is asked for with JSON, and the answer read from its first brace');
    $texts = Service::decode("\xff\xd8\xffjpeg", 'jpeg', $post(200, (string) json_encode(['qrcode_content' => $card . "\n4006381333931\r\n"])));
    $check($texts === [$card, '4006381333931'] && $sent[1][0] === '/qrcode_decode' && str_starts_with($sent[1][2], 'multipart/form-data; boundary=aamio-qrcast-') && str_contains($sent[1][1], "name=\"qrcode_image\"; filename=\"picture.jpeg\"\r\nContent-Type: image/jpeg\r\n\r\n\xff\xd8\xffjpeg\r\n--"), 'a picture goes as multipart, and every code comes back a line each');
    $error = $caught(static fn () => Service::decode('png', 'png', $post(400, (string) json_encode(['error' => 'No QR code or barcode was found in the image.', 'fix' => 'Send a sharper, larger or straighter picture of the code.']))));
    $error2 = $caught(static fn () => Service::decode('png', 'png', $post(400, (string) json_encode(['error' => 'The image could not be read.', 'fix' => 'Send a sharper picture.']))));
    $check($error instanceof NothingSeen && str_contains($error->fix, 'sharper, larger or straighter') && $error2 instanceof Refused && $error2->reason === 'not_readable', 'aisense\'s 400 for no code is told from its 400 for a picture it cannot read');
    $error = $caught(static fn () => Service::decode('png', 'png', $post(422, (string) json_encode(['error' => 'No code found.', 'fix' => 'Hold it still.']))));
    $check($error instanceof NothingSeen && str_contains($error->fix, 'Hold it still.'), 'and a 422, as audio_decode answers for no message, is no code too');
    $error = $caught(static fn () => Service::decode('png', 'png', $post(503, '{}', ['retry-after' => '5'])));
    $error2 = $caught(static fn () => Service::encode($card, $post(429, '{}')));
    $error3 = $caught(static fn () => Service::encode($card, $post(200, '{"qrcode_image": "bm90IGEgcG5n"}')));
    $check($error instanceof Unreachable && $error->reason === 'service_busy' && $error->retryAfter === '5' && $error2 instanceof Unreachable && $error2->reason === 'rate_limited' && $error3 instanceof Unreachable && $error3->reason === 'service_answered_something_else', 'busy, the daily limit and an answer it does not document are unreachable');

    // The real package, through the core.
    putenv('AAMIO_ADDONS=' . dirname(__DIR__));
    Addons::reset();
    AddonProcess::resetLimits();
    $cli = static fn (array $words, string $home): array => $cliRun(array_merge($childPhp, [dirname(__DIR__, 3) . '/bin/aamio', '--home', $home, '--host', 'https://fake.test', '--no-archive'], $words));
    $home = $root . DIRECTORY_SEPARATOR . 'qr-home';
    [$code, $out] = $cli(['addon', 'list'], $home);
    $row = json_decode($out, true)['addons'][0] ?? [];
    $commands = $row['commands'] ?? [];
    sort($commands);
    $check($code === 0 && ($row['name'] ?? null) === 'qrcast' && ($row['version'] ?? null) === Process::VERSION && ($row['named_in'] ?? null) === 'AAMIO_ADDONS' && $commands === ['card', 'read', 'scan', 'show', 'show-signed']
        && ($row['mcp_tools'] ?? null) === ['aamio_addon_qrcast_show', 'aamio_addon_qrcast_show_signed', 'aamio_addon_qrcast_read', 'aamio_addon_qrcast_scan'] && ($row['environment'] ?? null) === ['DISPLAY', 'WAYLAND_DISPLAY', 'XDG_RUNTIME_DIR', 'DBUS_SESSION_BUS_ADDRESS', 'XAUTHORITY'], 'the core lists qrcast from its manifest without running it');
    $tools = [];
    foreach (Addons::tools(McpServer::coreTools()) as $tool) {
        $tools[$tool['name']] = $tool;
    }
    $check(($tools['aamio_addon_qrcast_show']['inputSchema']['properties']['address']['pattern'] ?? null) === '^[a-z2-7]{20}$' && str_contains($tools['aamio_addon_qrcast_show']['description'] ?? '', 'never a key') && ($tools['aamio_addon_qrcast_scan']['annotations']['readOnlyHint'] ?? null) === true, 'the tools come from the manifest, with their schemas and hints');
    $written = $folder . DIRECTORY_SEPARATOR . 'cli-card.png';
    [$code, $out] = $cli(['addon', 'qrcast', 'show', $address, '--name', 'stue-tv', '--out', $written], $home);
    $made = json_decode($out, true) ?? [];
    $check($code === 0 && ($made['status'] ?? null) === 'written' && ($made['engine'] ?? null) === 'local' && is_file($written) && ($made['expires_at'] ?? 0) - time() > 3500, 'show --out runs in a process of its own and sends nothing');
    [$code, $out] = $cli(['addon', 'qrcast', 'read', $written], $home);
    $seen = json_decode($out, true) ?? [];
    $check(Programs::which('zbarimg') !== null
        ? $code === 0 && ($seen['card']['name'] ?? null) === 'stue-tv' && ($seen['engine'] ?? null) === 'local'
        : $code === 5 && ($seen['reason'] ?? null) === 'no_reader', Programs::which('zbarimg') !== null ? 'and read reads it back with zbarimg' : 'and read says there is no zbarimg here, with what to do');
    [$code, $out] = $cli(['addon', 'qrcast', 'show', $scopeKey], $home);
    $check($code === 2 && (json_decode($out, true)['reason'] ?? null) === 'a_key_not_an_address', 'a key is refused there before anything is drawn');
    [$code, $out] = $cli(['addon', 'qrcast', 'scan', '--seconds', '99'], $home);
    $check($code === 2 && (json_decode($out, true)['reason'] ?? null) === 'invalid_seconds' && !is_dir($home . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'qrcast'), 'a length out of bounds opens no camera, and no command made a directory in the home');
    $runtime = new Runtime($home, 'https://fake.test', null, false, $quiet);
    $server = new McpServer($runtime);
    $reply = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'aamio_addon_qrcast_show', 'arguments' => ['address' => $readKey]]]);
    $check(($reply['result']['isError'] ?? null) === true && ($reply['result']['structuredContent']['reason'] ?? null) === 'a_key_not_an_address', 'over MCP a key is refused by the process');
    $reply = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'aamio_addon_qrcast_scan', 'arguments' => ['seconds' => 5, 'engine' => 'aisense']]]);
    $check(($reply['result']['isError'] ?? null) === true && ($reply['result']['structuredContent']['given'] ?? null) === ['engine'], 'and scan has no engine: the camera is read here only');
    $runtime->close();
    putenv('AAMIO_ADDONS');
    Addons::reset();
    AddonProcess::resetLimits();

    if (getenv('AAMIO_LIVE') === '1') {
        $theirs = $folder . DIRECTORY_SEPARATOR . 'live-theirs.png';
        @unlink($theirs);
        $longest = 'R' . str_repeat('x', 31);
        $said = Process::handle($request('command', 'show', ['address' => $address, 'name' => $longest, 'out' => $theirs, 'engine' => 'aisense']));
        $made = $said['result'];
        $check(($made['status'] ?? null) === 'written' && ($made['engine'] ?? null) === 'aisense' && strlen($made['card'] ?? '') === 80, 'live: aisense makes the longest card into a code', json_encode($made));
        $said = Process::handle($request('tool', 'aamio_addon_qrcast_read', ['file' => $theirs, 'engine' => 'aisense']));
        $check(($said['result']['card']['name'] ?? null) === $longest && ($said['result']['engine'] ?? null) === 'aisense', 'live: and reads it back as the same card', json_encode($said['result']));
        $ours = $folder . DIRECTORY_SEPARATOR . 'live-ours.png';
        @unlink($ours);
        Process::handle($request('command', 'show', ['address' => $address, 'out' => $ours]));
        $said = Process::handle($request('tool', 'aamio_addon_qrcast_read', ['file' => $ours, 'engine' => 'aisense']));
        $check($said['exit_code'] === 0 && ($said['result']['engine'] ?? null) === 'aisense', 'live: aisense reads the code made here too', json_encode($said['result']));
        $blank = $folder . DIRECTORY_SEPARATOR . 'live-blank.png';
        file_put_contents($blank, Symbol::png(new Symbol(1, 0, array_fill(0, 21, array_fill(0, 21, false))), 8));
        $said = Process::handle($request('tool', 'aamio_addon_qrcast_read', ['file' => $blank, 'engine' => 'aisense']));
        $check($said['exit_code'] === 3 && ($said['result']['status'] ?? null) === 'nothing_seen' && ($said['result']['engine'] ?? null) === 'aisense', 'live: and finds no code in a white picture');
    }
})();

// An unknown call is said as the editions for Python and Node say it: a name as it is, anything else as JSON.
(static function () use ($check): void {
    $base = ['aamio_addon' => 2, 'kind' => 'command', 'arguments' => [], 'subject' => null, 'own_key' => null, 'state_dir' => null, 'deadline_seconds' => 90, 'aamio' => ['version' => '0.3.13', 'runtime' => 'php']];
    $named = \Aamio\Qrcast\Process::handle($base + ['name' => 'nope'])['result']['fix'] ?? null;
    $odd = \Aamio\Qrcast\Process::handle($base + ['name' => ['not' => 'a name']])['result']['fix'] ?? null;
    $check(
        $named === 'The add-on qrcast has no command called nope. aamio addon qrcast --help lists its commands, and aamio addon list its tools.'
            && $odd === 'The add-on qrcast has no command called {"not":"a name"}. aamio addon qrcast --help lists its commands, and aamio addon list its tools.',
        'an unknown call is said as the other two editions say it: a name as it is, anything else as JSON',
        json_encode([$named, $odd])
    );
})();

// The card of 0.2.0, earshot's, with the media where they are reached and the key, as aamio-python's
// test_qrcast_process.py says it.
require_once dirname(__DIR__, 2) . '/earshot/autoload.php';

(static function () use ($root, $check): void {
    $address = 'k7rq2m4xw5tbz3yd6ena';
    $key = 'ebVWLo_mVPlAeLES6KmLp5AfhTrmlb7X4OORC60ElmQ';
    $now = 1794150000;
    $btHere = 'bt:00:00:5E:00:53:01';
    $hereSaid = [['transport' => 'bt', 'medium' => 'bt', 'here' => [$btHere], 'at' => $now]];
    $request = static fn (string $kind, string $call, array $arguments = []): array => ['aamio_addon' => 2, 'kind' => $kind, 'name' => $call, 'arguments' => $arguments, 'subject' => null, 'own_key' => null, 'here' => null, 'state_dir' => null, 'deadline_seconds' => 90, 'aamio' => ['version' => '0.4.1', 'runtime' => 'php']];
    $tool = static fn (array $arguments): array => ['own_key' => $key, 'here' => $hereSaid] + $request('tool', 'aamio_addon_qrcast_show', $arguments);
    $shown = [];
    $seen = [];
    $seams = [
        'display' => static function (string $path) use (&$shown): string {
            $shown[] = $path;

            return 'fake-viewer';
        },
        'read_local' => static function (string $data) use (&$seen): array {
            return $seen;
        },
        'clock' => static fn (): int => $now,
    ];

    $made = Process::handle($request('command', 'card', ['address' => $address, 'via' => $btHere . ',internet', 'key' => $key]), $seams)['result'];
    $check(($made['card'] ?? null) === 'aamio:scope/' . $address . '?t=' . ($now + 3600) . '&v=' . $btHere . ',internet&k=' . $key
        && $made['card'] === \Aamio\Earshot\Card::make($address, null, $now + 3600, [$btHere, 'internet'], $key)
        && str_contains($made['note'] ?? '', 'everyone who sees the code') && str_contains($made['note'] ?? '', '0.2.0'),
        'the card of 0.2.0 is earshot\'s, with the media where they are reached and the key: a card seen and a card heard are one thing', json_encode($made));
    $said = Process::handle($request('command', 'card', ['address' => $address, 'via' => 'bt']), $seams);
    $check($said['exit_code'] === 2 && ($said['result']['reason'] ?? null) === 'key_needed', 'a medium beside internet with no key is refused');

    $said = Process::handle($tool(['address' => $address, 'via' => ['bt']]), $seams);
    $check($said['exit_code'] === 0 && ($said['result']['card'] ?? null) === 'aamio:scope/' . $address . '?t=' . ($now + 3600) . '&v=' . $btHere . '&k=' . $key,
        'over MCP show puts the runtime\'s key and where this machine is reached on the card', json_encode($said['result']));
    $said = Process::handle($tool(['address' => $address, 'via' => ['lan']]), $seams);
    $check(str_ends_with($said['result']['card'] ?? '', '&v=lan&k=' . $key) && str_contains($said['result']['note'] ?? '', 'without where you are reached on it'),
        'a medium no transport says where it is reached on goes alone, and the note says so', json_encode($said['result']));
    $before = count($shown);
    $said = Process::handle($tool(['address' => $address, 'via' => [$btHere]]), $seams);
    $check($said['exit_code'] === 2 && ($said['result']['reason'] ?? null) === 'invalid_via' && count($shown) === $before, 'and an entry with an address from the model is refused, and nothing is shown');
    foreach ($shown as $path) {
        Programs::clean(dirname($path));
    }

    $folder = $root . DIRECTORY_SEPARATOR . 'qrcast-here';
    @mkdir($folder, 0700, true);
    $picture = $folder . DIRECTORY_SEPARATOR . 'seen.png';
    file_put_contents($picture, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32));
    $seen = [\Aamio\Earshot\Card::make($address, 'stue-tv', $now + 3600, [$btHere], $key)];
    $said = Process::handle($request('command', 'read', ['file' => $picture]), $seams);
    $check(($said['result']['status'] ?? null) === 'seen' && ($said['result']['card']['via'] ?? null) === [$btHere]
        && str_contains($said['result']['bind'] ?? '', 'aamio transport bind stue-tv TRANSPORT --address ' . $btHere) && str_contains($said['result']['bind'] ?? '', 'in front of the camera'),
        'a card seen with where a medium is reached says the bind, and binds nothing', json_encode($said['result']));

    // A bad address is said before a bad via, as before 0.2.0, on the command line and over MCP alike.
    $said = [];
    foreach ([['command', 'card'], ['tool', 'aamio_addon_qrcast_show']] as [$kind, $call]) {
        $answer = Process::handle($request($kind, $call, ['address' => 'not-an-address', 'via' => 'x y', 'key' => $key]), $seams);
        $said[] = [$answer['exit_code'], $answer['result']['reason'] ?? null];
    }
    $check($said === [[2, 'not_a_write_address'], [2, 'not_a_write_address']], 'a bad address is said before a bad via, as before 0.2.0', json_encode($said));
})();

// Which transports this machine has (media), as aamio-python's test_qrcast_process.py says it: over MCP the reader names
// the one to bind, so nobody has to know which transport carries which medium; and a medium whose transport gives no
// address goes on the card alone, and nothing is wrong (the review of 19 November 2026).
(static function () use ($root, $check): void {
    $address = 'k7rq2m4xw5tbz3yd6ena';
    $key = 'ebVWLo_mVPlAeLES6KmLp5AfhTrmlb7X4OORC60ElmQ';
    $now = 1794150000;
    $btHere = 'bt:00:00:5E:00:53:01';
    $hereSaid = [['transport' => 'bt', 'medium' => 'bt', 'here' => [$btHere], 'at' => $now]];
    $mediaSaid = [['transport' => 'bt', 'medium' => 'bt'], ['transport' => 'lan', 'medium' => 'lan']];
    $request = static fn (string $kind, string $call, array $arguments = []): array => ['aamio_addon' => 2, 'kind' => $kind, 'name' => $call, 'arguments' => $arguments, 'subject' => null, 'own_key' => null, 'here' => null, 'media' => null, 'state_dir' => null, 'deadline_seconds' => 90, 'aamio' => ['version' => '0.4.1', 'runtime' => 'php']];
    $text = \Aamio\Earshot\Card::make($address, 'stue-tv', $now + 3600, ['ble', $btHere], $key);
    $shown = [];
    $seams = [
        'display' => static function (string $path) use (&$shown): string {
            $shown[] = $path;

            return 'fake-viewer';
        },
        'read_local' => static fn (string $data): array => [$text],
        'frames' => static function (int $seconds, ?string $which): \Generator {
            yield [4, 2, 'card'];
        },
        'read_frame' => static fn (int $width, int $height, string $gray): array => $gray === 'card' ? [$text] : [],
        'clock' => static fn (): int => $now,
    ];

    $folder = $root . DIRECTORY_SEPARATOR . 'qrcast-media';
    @mkdir($folder, 0700, true);
    $picture = $folder . DIRECTORY_SEPARATOR . 'seen.png';
    file_put_contents($picture, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32));
    $read = static fn (mixed $media): array => Process::handle(['media' => $media] + $request('tool', 'aamio_addon_qrcast_read', ['file' => $picture]), $seams);
    $said = $read($mediaSaid);
    $check(($said['result']['status'] ?? null) === 'seen'
        && str_contains($said['result']['bind'] ?? '', 'aamio partner add stue-tv ' . $key . ', then aamio transport bind stue-tv bt --address ' . $btHere . ' sends your messages to them over bt.'),
        'over MCP the bind names the transport of the first medium on the card this machine has', json_encode($said['result']));
    $said = $read([['transport' => 'lan', 'medium' => 'lan']]);
    $check(str_contains($said['result']['bind'] ?? '', 'no transport on this machine carries any of them') && !str_contains($said['result']['bind'] ?? 'aamio transport bind', 'aamio transport bind'),
        'when no transport on this machine carries a medium on the card, it says so, and names no bind', json_encode($said['result']));
    $said = Process::handle(['media' => $mediaSaid] + $request('tool', 'aamio_addon_qrcast_scan', ['seconds' => 5]), $seams);
    $check(($said['result']['status'] ?? null) === 'seen' && str_contains($said['result']['bind'] ?? '', 'aamio transport bind stue-tv bt --address ' . $btHere),
        'and scan takes the media the core gives as read does', json_encode($said['result']));
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'aamio-addon.json'), true);
    $needs = [];
    foreach ($manifest['tools'] ?? [] as $spec) {
        $needs[$spec['name']] = $spec['needs'] ?? null;
    }
    $check(($needs['aamio_addon_qrcast_read'] ?? null) === ['media'] && ($needs['aamio_addon_qrcast_scan'] ?? null) === ['media'],
        'read and scan ask which transports this machine has, and for nothing that starts one', json_encode($needs));

    // Over MCP a medium whose transport has no address goes on the card alone, as sound or Bluetooth LE.
    $tool = static fn (array $here): array => ['own_key' => $key, 'here' => $here] + $request('tool', 'aamio_addon_qrcast_show', ['address' => $address, 'via' => ['ble', 'bt']]);
    $said = Process::handle($tool(array_merge([['transport' => 'ble', 'medium' => 'ble', 'here' => [], 'at' => $now]], $hereSaid)), $seams);
    $note = $said['result']['note'] ?? '';
    $check($said['exit_code'] === 0 && str_ends_with($said['result']['card'] ?? '', '&v=ble,' . $btHere . '&k=' . $key)
        && str_contains($note, 'The card names ble without an address, as this machine\'s transport over ble gives none a card can carry')
        && !str_contains($note, 'No enabled transport on this machine says'), 'over MCP a medium whose transport has no address goes on the card alone, and nothing is wrong', json_encode($said['result']));
    $said = Process::handle($tool($hereSaid), $seams);
    $check(str_contains($said['result']['note'] ?? '', 'No enabled transport on this machine says where it is reached over ble'), 'and a medium no transport said anything of is said as before', json_encode($said['result']));
    foreach ($shown as $path) {
        Programs::clean(dirname($path));
    }
})();

// Signed cards, format 1, as aamio-python's test_qrcast_process.py says it: a signed card and its proof drawn here as
// two codes side by side, shown over MCP only when the card is this runtime's own, what the proofs seen beside a card
// say of it, and a scan that looks a moment longer for the proof of a card with a key.
echo "qrcast: signed cards\n";

(static function () use ($root, $check, $childPhp, $cliRun): void {
    $proofs = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/tests/card_vectors.json'), true, 512, JSON_THROW_ON_ERROR)['proof'];
    $cases = array_column($proofs['cases'], null, 'id');
    $signed = $cases['valid'];
    $wrong = $cases['wrong_signer']['proof'];
    $signer = $proofs['public_key'];
    $address = 'k7rq2m4xw5tbz3yd6ena';
    $other = 'm2n3p4q5r6s7t2u3v4w5';
    $key = 'ebVWLo_mVPlAeLES6KmLp5AfhTrmlb7X4OORC60ElmQ';
    $now = 1794150000;
    $plain = 'aamio:scope/' . $address . '?n=stue-tv&t=' . ($now + 3600);
    $folder = $root . DIRECTORY_SEPARATOR . 'qrcast-signed';
    @mkdir($folder, 0700, true);
    $request = static fn (string $kind, string $call, array $arguments = [], ?string $ownKey = null): array => ['aamio_addon' => 2, 'kind' => $kind, 'name' => $call, 'arguments' => $arguments, 'subject' => null, 'own_key' => $ownKey, 'state_dir' => null, 'deadline_seconds' => 90, 'aamio' => ['version' => '0.4.5', 'runtime' => 'php']];
    // Over MCP the core passes the runtime's own key, here the key of the vectors' signer unless another is given.
    $signedRequest = static fn (string $kind, array $arguments, ?string $ownKey = null): array => $request($kind, $kind === 'command' ? 'show-signed' : 'aamio_addon_qrcast_show_signed', $arguments, $kind === 'tool' ? ($ownKey ?? $signer) : null);
    $shown = [];
    $seams = static function (array $texts = [], ?int $at = null) use (&$shown, $now): array {
        return [
            'display' => static function (string $path) use (&$shown): string {
                $shown[] = $path;

                return 'fake-viewer';
            },
            'read_local' => static fn (string $data): array => $texts,
            'clock' => static fn (): int => $at ?? $now,
        ];
    };
    $both = ['card' => $signed['card'], 'proof' => $signed['proof']];
    $pair = new Pair(Symbol::encode($signed['card']), Symbol::encode($signed['proof']));

    $out = $folder . DIRECTORY_SEPARATOR . 'signed.png';
    $said = Process::handle($signedRequest('command', $both + ['out' => $out]), $seams());
    $result = $said['result'];
    $check($said['exit_code'] === 0 && ($result['status'] ?? null) === 'written' && ($result['engine'] ?? null) === 'local' && ($result['card'] ?? null) === $signed['card'] && ($result['proof'] ?? null) === $signed['proof']
        && ($result['signed_by'] ?? null) === $signer && ($result['code'] ?? null) === ['version' => 6, 'modules' => 41, 'proof_version' => 6, 'proof_modules' => 41, 'error_correction' => 'M', 'quiet_zone' => 4]
        && str_contains($result['note'] ?? '', 'the one on the right its signature') && str_ends_with($result['note'] ?? '', ' ' . Process::SIGNED) && file_get_contents($out) === Symbol::png($pair, 20) && $shown === [],
        'show-signed draws the card and its proof here as two codes side by side, and writes them to the new file', json_encode($result));
    $formats = [];
    foreach (['svg' => 'svg', 'txt' => 'text'] as $ending => $format) {
        $file = $folder . DIRECTORY_SEPARATOR . 'signed.' . $ending;
        $written = Process::handle($signedRequest('command', $both + ['out' => $file]), $seams());
        $formats[] = $written['exit_code'] === 0 && ($written['result']['format'] ?? null) === $format && file_get_contents($file) === ($format === 'svg' ? Symbol::svg($pair) : Symbol::text($pair));
    }
    $check($formats === [true, true], 'and as SVG or as text, by the ending');
    $seen = Process::handle($request('command', 'read', ['file' => $out]));
    $check(Programs::which('zbarimg') !== null
        ? ($seen['result']['signature'] ?? null) === 'verified' && ($seen['result']['signed_by'] ?? null) === $signer && str_contains($seen['result']['bind'] ?? '', 'signed by the key it carries')
        : $seen['exit_code'] === 5 && ($seen['result']['reason'] ?? null) === 'no_reader',
        Programs::which('zbarimg') !== null ? 'and the picture reads back with zbarimg as two codes: the card, signed' : 'and the picture is read with zbarimg, which this machine does not have, as it says', json_encode($seen['result']));

    // Over MCP only this runtime's own signed card is shown.
    $said = Process::handle($signedRequest('tool', $both), $seams());
    $check($said['exit_code'] === 0 && ($said['result']['status'] ?? null) === 'shown' && count($shown) === 1 && str_ends_with($said['result']['note'] ?? '', ' ' . Process::SIGNED)
        && str_contains($said['result']['note'] ?? '', 'aamio_board_find with scope and wait'), 'over MCP the runtime\'s own signed card is shown on this machine\'s screen', json_encode($said['result']));
    $said = Process::handle($signedRequest('tool', $both, $key), $seams());
    $check($said['exit_code'] === 2 && ($said['result']['reason'] ?? null) === 'not_this_runtimes_card' && count($shown) === 1, 'and a card signed by another key is refused there', json_encode($said['result']));
    foreach ($shown as $path) {
        Programs::clean(dirname($path));
    }

    // Shown only whole and fitting, and not past its end.
    $wrongs = [];
    foreach ([
        [['proof' => $signed['proof']], 'no_card'],
        [['card' => $signed['card']], 'no_proof'],
        [['card' => $signed['card'], 'proof' => $wrong], 'invalid_proof'],
        [['card' => $signed['card'], 'proof' => $signed['proof'] . "\n"], 'invalid_proof'],
        [['card' => $signed['card'] . "\n", 'proof' => $signed['proof']], 'invalid_card'],
        [['card' => 'aamio:scope/' . $address, 'proof' => $signed['proof']], 'invalid_proof'],
    ] as [$arguments, $reason]) {
        $shown = [];
        $said = Process::handle($signedRequest('command', $arguments), $seams());
        if ($said['exit_code'] !== 2 || ($said['result']['reason'] ?? null) !== $reason || $shown !== []) {
            $wrongs[] = $reason . ': ' . json_encode($said['result']);
        }
    }
    $check($wrongs === [], 'a signed card is shown only whole and fitting: no card, no proof, another key\'s, a line ending, a changed card or a card without a key are refused', implode('; ', $wrongs));
    $said = Process::handle($signedRequest('command', $both), $seams([], 2000000000));
    $check($said['exit_code'] === 2 && ($said['result']['reason'] ?? null) === 'card_expired' && str_contains($said['result']['fix'] ?? '', 'aamio scope card'), 'and a signed card past its end is not shown', json_encode($said['result']));

    // What a proof seen says of the card.
    $picture = $folder . DIRECTORY_SEPARATOR . 'seen.png';
    file_put_contents($picture, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32));
    $read = static fn (array $texts): array => Process::handle($request('command', 'read', ['file' => $picture]), $seams($texts));
    $one = $read([$signed['card'], $signed['proof']])['result'];
    $turned = $read([$signed['proof'], $signed['card']])['result'];
    $check(($one['signature'] ?? null) === 'verified' && ($one['signed_by'] ?? null) === $signer && ($turned['signature'] ?? null) === 'verified'
        && str_contains($one['bind'] ?? '', 'signed by the key it carries') && str_contains($one['bind'] ?? '', 'does not say whose key it is'), 'a card seen with its proof is verified, in either order', json_encode($one));
    $lone = $read([$signed['card']])['result'];
    $check(($lone['signature'] ?? null) === 'unverified' && !isset($lone['signed_by']) && str_contains($lone['bind'] ?? '', 'no signature was seen with it'), 'one seen without it is unverified', json_encode($lone));
    $bad = $read([$signed['card'], $wrong])['result'];
    $check(($bad['signature'] ?? null) === 'invalid_proof' && str_contains($bad['bind'] ?? '', 'does not fit it') && str_contains($bad['note'] ?? '', 'does not fit it'), 'and one seen with a proof that does not fit it is invalid_proof', json_encode($bad));
    $keyless = $read([$plain])['result'];
    $check(($keyless['signature'] ?? null) === 'unverified' && !array_key_exists('bind', $keyless), 'a card without a key reads as before', json_encode($keyless));
    $two = $read([$signed['card'], 'aamio:scope/' . $other . '?n=kjokken', $wrong])['result'];
    $check(($two['signature'] ?? null) === 'unverified', 'with two cards seen, a proof that fits neither is not pinned on the first', json_encode($two));
    $turned = $cases['signed_nonstandard_field_order'];
    $same = $read([$signed['card'], $turned['card'], $turned['proof']])['result'];
    $check(($same['signature'] ?? null) === 'verified' && !array_key_exists('also_seen', $same), 'one card written two ways: the proof fits the bytes it was made for', json_encode($same));
    $alone = $read([$signed['proof']]);
    $check($alone['exit_code'] === 3 && ($alone['result']['reason'] ?? null) === 'signature_without_card' && ($alone['result']['seen'] ?? null) === [['text' => $signed['proof'], 'reason' => 'signature_without_card']]
        && str_contains($alone['result']['note'] ?? '', 'not the card it signs'), 'and a proof seen alone is no card, and is said as the signature of one', json_encode($alone['result']));

    // A PHP without the sodium extension never calls a proof invalid: the card is read as unverified, the answer says why
    // and how to get it, and a signed card is not shown, since nothing here can check its proof.
    Card::$sodiumHere = false;
    try {
        $blind = $read([$signed['card'], $signed['proof']])['result'];
        $before = count($shown);
        $refusal = Process::handle($signedRequest('command', $both), $seams());
    } finally {
        Card::$sodiumHere = null;
    }
    $check(($blind['signature'] ?? null) === 'unverified' && !isset($blind['signed_by']) && str_contains($blind['note'] ?? '', 'this PHP cannot check one')
        && str_contains($blind['note'] ?? '', 'extension=sodium') && str_contains($blind['bind'] ?? '', 'this PHP cannot check it') && !str_contains($blind['bind'] ?? '', 'does not fit'),
        'a PHP without sodium reads a signed card as unverified and says why, and never calls its proof invalid', json_encode($blind));
    $check($refusal['exit_code'] === 5 && ($refusal['result']['reason'] ?? null) === 'no_sodium' && str_contains($refusal['result']['fix'] ?? '', 'extension=sodium') && count($shown) === $before,
        'and shows no signed card, as it cannot check the proof', json_encode($refusal['result']));

    // To a core that knocks on a signed card, which says so itself in what it says of aamio, a signed card seen says how.
    $readAs = static function (array $texts, string $kind = 'command', mixed $says = ['contact' => 1]) use ($request, $seams, $picture): array {
        $asked = $request($kind, $kind === 'command' ? 'read' : 'aamio_addon_qrcast_read', ['file' => $picture]);
        $asked['aamio'] = is_array($says) ? $says + $asked['aamio'] : $says;

        return Process::handle($asked, $seams($texts))['result'];
    };
    $knocked = $readAs([$signed['card'], $signed['proof']]);
    $check(($knocked['signature'] ?? null) === 'verified' && ($knocked['signed'] ?? null) === ['card' => $signed['card'], 'proof' => $signed['proof']],
        'a signed card seen gives the card and its proof as text', json_encode($knocked));
    $check(str_starts_with($knocked['knock'] ?? '', 'aamio poke send --card "' . $signed['card'] . '" --proof ' . $signed['proof'] . ' knocks on whoever made the card')
        && str_contains($knocked['knock'], 'a contact for up to an hour, and no partner') && str_contains($knocked['knock'], 'aamio poke pair ID')
        && str_ends_with($knocked['knock'], 'on the two machines, and binds lan when both machines have a transport for it.'),
        'and says how to knock on it, to a core that knocks', json_encode($knocked['knock'] ?? null));
    $order = array_keys($knocked);
    $check(array_search('knock', $order, true) < array_search('bind', $order, true) && str_contains($knocked['bind'] ?? '', 'aamio partner add field ' . $signer),
        'the knock is said before the way by hand, which is as before', json_encode($order));
    $overMcp = $readAs([$signed['card'], $signed['proof']], 'tool');
    $check(str_starts_with($overMcp['knock'] ?? '', 'aamio_poke_send with the card and the proof in signed knocks on whoever made the card')
        && str_contains($overMcp['knock'], 'aamio_poke_pair') && !str_contains($overMcp['knock'], '--card')
        && str_ends_with($overMcp['knock'], 'which each of them says in a form, and binds lan when both machines have a transport for it.'),
        'over MCP the knock names the tools', json_encode($overMcp['knock'] ?? null));
    $older = $readAs([$signed['card'], $signed['proof']], 'command', []);
    $check(!array_key_exists('knock', $older) && ($older['signed'] ?? null) === $knocked['signed'] && ($older['bind'] ?? null) === $knocked['bind'],
        'a core that says nothing of it is told of no knock', json_encode($older));
    $wrongs = [];
    foreach ([0, -1, 1.5, true, '1', null, [1], INF] as $said) {
        if (array_key_exists('knock', $readAs([$signed['card'], $signed['proof']], 'command', ['contact' => $said]))) {
            $wrongs[] = var_export($said, true);
        }
    }
    if (array_key_exists('knock', $readAs([$signed['card'], $signed['proof']], 'command', '0.7.10'))) {
        $wrongs[] = 'aamio said as text';
    }
    $check($wrongs === [] && array_key_exists('knock', $readAs([$signed['card'], $signed['proof']], 'command', ['contact' => 2]))
        && array_key_exists('knock', $readAs([$signed['card'], $signed['proof']], 'command', ['contact' => 1.0])),
        'a core knocks when contact is a whole number of 1 or more, and no other way', implode(', ', $wrongs));
    $twice = $readAs([$signed['card'], $turned['card'], $turned['proof']]);
    $check(($twice['signed'] ?? null) === ['card' => $turned['card'], 'proof' => $turned['proof']]
        && str_starts_with($twice['knock'] ?? '', 'aamio poke send --card "' . $turned['card'] . '" --proof ' . $turned['proof'] . ' '),
        'of one card written two ways, the one the proof was made for is the one knocked on', json_encode($twice['signed'] ?? null));
    $bare = $cases['valid_without_expiry'];
    $plainSigned = $readAs([$bare['card'], $bare['proof']]);
    $check(($plainSigned['signed'] ?? null) === ['card' => $bare['card'], 'proof' => $bare['proof']] && str_ends_with($plainSigned['knock'] ?? '', 'find the same six digits on the two machines.'),
        'a card that names no medium has none to bind', json_encode($plainSigned['knock'] ?? null));
    $unsigned = $readAs([$signed['card']]);
    $check(!array_key_exists('signed', $unsigned) && str_starts_with($unsigned['knock'] ?? '', 'aamio poke send --card knocks on a signed card only, and this one was seen without its signature.')
        && str_contains($unsigned['knock'], 'aamio scope add field --address ' . $address . ', then aamio poke send --door field'),
        'a card seen without its signature is not knocked on, and its address alone is a door', json_encode($unsigned['knock'] ?? null));
    $misfit = $readAs([$signed['card'], $wrong]);
    $check(!array_key_exists('signed', $misfit) && str_contains($misfit['knock'] ?? '', 'and this one came with a signature that does not fit it.'),
        'nor is one whose signature does not fit it', json_encode($misfit['knock'] ?? null));
    $toolAlone = $readAs([$signed['card']], 'tool');
    $check(str_starts_with($toolAlone['knock'] ?? '', 'aamio_poke_send takes a signed card only, as card and proof, and this one was seen without its signature.')
        && str_contains($toolAlone['knock'], 'aamio_scope_add with name field and address ' . $address . ', then aamio_poke_send with door field'),
        'and over MCP that is said with the tools', json_encode($toolAlone['knock'] ?? null));
    $check(!array_key_exists('knock', $readAs([$plain])), 'a card without a key has nobody to knock on');
    Card::$sodiumHere = false;
    try {
        $blindKnock = $readAs([$signed['card'], $signed['proof']]);
    } finally {
        Card::$sodiumHere = null;
    }
    $check(!array_key_exists('signed', $blindKnock) && str_contains($blindKnock['knock'] ?? '', 'and this one came with a signature this PHP cannot check, as the sodium extension is not loaded.'),
        'and a PHP without sodium says that it could not check the signature, never that there was none', json_encode($blindKnock['knock'] ?? null));

    // A scan looks a moment longer for the proof of a card with a key, by a clock that moves on a quarter second at each look.
    $scanWith = static function (array $frames, array $seen) use ($request, $now): array {
        $closed = false;
        $at = (float) $now;
        $said = Process::handle($request('command', 'scan', ['seconds' => '20']), [
            'read_local' => static fn (string $data): array => [],
            'display' => static fn (string $path): string => 'fake-viewer',
            'frames' => static function (int $seconds, ?string $which) use ($frames, &$closed): \Generator {
                try {
                    foreach ($frames as $frame) {
                        yield $frame;
                    }
                } finally {
                    $closed = true;
                }
            },
            'read_frame' => static fn (int $width, int $height, string $gray): array => $seen[$gray] ?? [],
            'clock' => static function () use (&$at): float {
                $at += 0.25;

                return $at;
            },
        ]);

        return [$said, $closed];
    };
    [$said, $closed] = $scanWith([[640, 480, 'card'], [640, 480, 'card'], [640, 480, 'both'], [640, 480, 'never']], ['card' => [$signed['card']], 'both' => [$signed['card'], $signed['proof']]]);
    $check(($said['result']['signature'] ?? null) === 'verified' && ($said['result']['frames'] ?? null) === 3 && $closed, 'scan holds a card with a key while it looks for the proof, and reads it as signed when the proof comes', json_encode($said['result']));
    [$said] = $scanWith(array_fill(0, 40, [640, 480, 'card']), ['card' => [$signed['card']]]);
    $check($said['exit_code'] === 0 && ($said['result']['signature'] ?? null) === 'unverified' && ($said['result']['frames'] ?? 99) < 10, 'and says it unverified when no proof comes in three seconds more: ' . ($said['result']['frames'] ?? '?') . ' frames', json_encode($said['result']));
    [$said] = $scanWith([[640, 480, 'proof'], [640, 480, 'card']], ['proof' => [$signed['proof']], 'card' => [$signed['card']]]);
    $check(($said['result']['signature'] ?? null) === 'verified' && ($said['result']['frames'] ?? null) === 2, 'a proof seen before its card counts', json_encode($said['result']));
    [$said] = $scanWith([[640, 480, 'plain'], [640, 480, 'never']], ['plain' => [$plain]]);
    $check(($said['result']['frames'] ?? null) === 1 && ($said['result']['signature'] ?? null) === 'unverified', 'and a card without a key is said at once, as before', json_encode($said['result']));

    // A card the core signed, shown and read back through the core. The add-on's process is the PHP the core runs on, with
    // the ini that PHP has: where sodium is loaded on the command line alone, as in this test, both are given an ini that
    // loads it, and nothing is loaded twice.
    [, $able] = $cliRun([PHP_BINARY, '-r', 'echo extension_loaded("sodium") && extension_loaded("curl") ? "yes" : "no";']);
    $savedIni = getenv('PHPRC');
    $php = $childPhp;
    if (trim($able) !== 'yes') {
        $ini = $folder . DIRECTORY_SEPARATOR . 'ini';
        @mkdir($ini, 0700, true);
        file_put_contents($ini . DIRECTORY_SEPARATOR . 'php.ini', 'extension_dir="' . ini_get('extension_dir') . "\"\nextension=sodium\nextension=curl\n");
        putenv('PHPRC=' . $ini);
        $php = [PHP_BINARY];
    }
    putenv('AAMIO_ADDONS=' . dirname(__DIR__));
    Addons::reset();
    AddonProcess::resetLimits();
    $cli = static fn (array $words, string $home): array => $cliRun(array_merge($php, [dirname(__DIR__, 3) . '/bin/aamio', '--home', $home, '--host', 'http://127.0.0.1:9', '--no-archive'], $words));
    $home = $root . DIRECTORY_SEPARATOR . 'qr-signed-home';
    [$code] = $cli(['scope', 'new', 'stue'], $home);
    [$code2, $out] = $cli(['scope', 'card', 'stue', '--name', 'stue-tv'], $home);
    $made = json_decode($out, true) ?? [];
    $written = $folder . DIRECTORY_SEPARATOR . 'cli-signed.png';
    [$code3, $out] = $cli(['addon', 'qrcast', 'show-signed', (string) ($made['card'] ?? ''), (string) ($made['proof'] ?? ''), '--out', $written], $home);
    $shownThere = json_decode($out, true) ?? [];
    $check($code === 0 && $code2 === 0 && $code3 === 0 && ($shownThere['status'] ?? null) === 'written' && ($shownThere['signed_by'] ?? null) === ($made['key'] ?? false) && is_file($written),
        'a card the core signed is drawn by show-signed in a process of its own', json_encode([$made, $shownThere]));
    [$code, $out] = $cli(['addon', 'qrcast', 'read', $written], $home);
    $back = json_decode($out, true) ?? [];
    $check(Programs::which('zbarimg') !== null
        ? $code === 0 && ($back['signature'] ?? null) === 'verified' && ($back['signed_by'] ?? null) === ($made['key'] ?? false) && ($back['card']['name'] ?? null) === 'stue-tv'
        : $code === 5 && ($back['reason'] ?? null) === 'no_reader',
        Programs::which('zbarimg') !== null ? 'and read through the core reads it back as signed by the home\'s key' : 'and read through the core says there is no zbarimg here, with what to do', json_encode($back));
    // Over MCP the core gives the add-on the runtime's own key: its own signed card is drawn, and another key's is refused.
    $runtime = new Runtime($home, 'https://fake.test', null, false, static function (string $line): void {
    });
    $server = new McpServer($runtime);
    $mcpOut = $folder . DIRECTORY_SEPARATOR . 'mcp-signed.svg';
    $own = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'aamio_addon_qrcast_show_signed', 'arguments' => ['card' => (string) ($made['card'] ?? ''), 'proof' => (string) ($made['proof'] ?? ''), 'out' => $mcpOut]]]);
    $theirs = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'aamio_addon_qrcast_show_signed', 'arguments' => $both + ['out' => $folder . DIRECTORY_SEPARATOR . 'mcp-theirs.svg']]]);
    $runtime->close();
    $check(($own['result']['isError'] ?? null) === false && ($own['result']['structuredContent']['status'] ?? null) === 'written' && is_file($mcpOut)
        && ($theirs['result']['isError'] ?? null) === true && ($theirs['result']['structuredContent']['reason'] ?? null) === 'not_this_runtimes_card',
        'over MCP through the core the runtime\'s own signed card is drawn, and one signed by another key is refused', json_encode([$own['result'] ?? $own, $theirs['result'] ?? $theirs]));
    $savedIni === false ? putenv('PHPRC') : putenv('PHPRC=' . $savedIni);
    putenv('AAMIO_ADDONS');
    Addons::reset();
    AddonProcess::resetLimits();
})();
