<?php

declare(strict_types=1);

use Aamio\AddonTransport;
use Aamio\Carrier;
use Aamio\CarryState;
use Aamio\Keys;
use Aamio\Runtime;
use Aamio\TransportFailed;
use Aamio\TransportProcess;
use Aamio\TransportService;
use Aamio\Transports;

echo "transports: retry after reported downtime\n";

(static function () use ($root, $check): void {
    $clock = new class () {
        public float $now = 1000.0;

        public function __invoke(): float
        {
            return $this->now;
        }
    };
    $down = '{"t":"status","state":"down"}';
    $up = '{"t":"status","state":"up"}';
    $ready = '{"t":"ready","credit":2,"sends_read":0}';
    $properties = ['max_frame_up' => 128, 'max_frame_down' => 128, 'rate_up' => 1000, 'rate_down' => 1000, 'direction' => 'duplex',
        'addressing' => 'none', 'link_ack' => false, 'airtime' => null, 'metadata_visible_to' => 'range', 'medium_encrypts' => false];
    $dir = $root . '/retry';
    $ups = 0;
    $owner = new Runtime($dir . '/home', 'http://127.0.0.1:9', null, false, static function (string $line) use (&$ups): void {
        if ($line === 'transport field: up') {
            ++$ups;
        }
    });
    $saved = [getenv('LOCALAPPDATA'), getenv('XDG_STATE_HOME')];
    putenv('LOCALAPPDATA=' . $dir);
    putenv('XDG_STATE_HOME=' . $dir);
    $service = new TransportService($owner, $clock);
    try {
        $peer = Keys::fromSeedHex(str_repeat('42', 32));
        $owner->partnerAdd('peer', $peer->public);
        $service->config->bind($peer->public, 'field', 'sealed');
        $attach = static function (TransportService $service) use ($owner, $clock, $properties): TransportProcess {
            $wire = new TransportProcess('field', '1', [], null, [], $clock);
            $wire->properties = $properties;
            $carrier = new Carrier(new CarryState($owner->keys), $wire, CarryState::profile('sealed'), [], $clock);
            $service->running['field'] ??= ['manifest' => null, 'down' => null, 'crashes' => [], 'next' => 0.0];
            $service->running['field']['process'] = $wire;
            $service->running['field']['carrier'] = $carrier;

            return $wire;
        };
        $state = static fn (): string => $service->status()['field'] ?? '';
        $wire = $attach($service);
        $check($state() === 'down: waiting for first ready', 'describe alone gives no ready');
        $wire->injected = [$ready, $down];
        $service->pump(0);
        $check($state() === 'down: reported by transport' && $wire->room() <= 0, 'a transport that reports down has no room');
        $clock->now += 59.9;
        $wire->injected = [$ready, $up];
        $service->pump(0);
        $check($state() === 'down: waiting for ready after reconnect' && $service->localLinkCounts()['up'] === 0 && $wire->room() <= 0,
            'neither ready before up nor up alone restores a link');
        $clock->now += 1;
        $wire->injected = [$ready];
        $service->pump(0);
        $check($state() === 'up' && $service->localLinkCounts()['up'] === 1 && $wire->room() === 2, 'fresh ready restores the link');

        // The same service sees a non-serial medium go down repeatedly. No new failure resets the timer by saying down again.
        $steps = [];
        foreach ([1, 5, 30, 60, 120, 120, 120] as $delay) {
            $wire = $attach($service);
            $wire->injected = [$down];
            $service->pump(0);
            $clock->now += 59.75;
            $wire->injected = [$down];
            $service->pump(0);
            $early = $wire->failed !== null;
            $clock->now += 0.25;
            $service->pump(0);
            $entry = $service->running['field'];
            $steps[] = !$early && $entry['process'] === null && $entry['carrier'] === null && $entry['down'] === null && $entry['crashes'] === []
                && $entry['next'] === $clock->now + $delay && $state() === 'down: retry in ' . $delay . ' seconds';
            $clock->now += $delay;
        }
        $check(!in_array(false, $steps, true), '60 seconds reported down retries at 1, 5, 30, 60, 120 and stays at 120 without spending crashes');
        $clock->now -= 120; // Last stop, before the final 120-second wait.
        foreach ([599 => 120, 600 => 1] as $interval => $delay) {
            $clock->now += $interval - 60;
            $wire = $attach($service);
            $wire->injected = [$down];
            $service->pump(0);
            $clock->now += 60;
            $service->pump(0);
            $check($state() === 'down: retry in ' . $delay . ' seconds', 'backoff after ' . $interval . ' seconds since the last outage stop');
        }

        // At the actual restart boundary start a local PHP child, without a device, sockets to the network or a sleep for the outage.
        $describe = ['t' => 'describe', 'aamio_addon' => 3, 'name' => 'field', 'version' => '1', 'medium' => 'field', 'properties' => $properties];
        $hello = json_encode($describe) . "\n";
        file_put_contents($dir . '/transport.php', '<?php fgets(STDIN); fwrite(STDOUT, ' . var_export($hello, true) . '); fgets(STDIN);');
        $manifest = ['aamio_addon' => 3, 'name' => 'field', 'version' => '1',
            'transport' => ['medium' => 'field', 'start' => ['php' => 'transport.php'], 'platforms' => ['linux', 'darwin', 'win32'], 'permissions' => []]];
        $service->running['field']['manifest'] = new AddonTransport(null, $dir, $dir . '/aamio-addon.json', $manifest, 'test');
        $clock->now += 0.75;
        $service->pump(0);
        $check($state() === 'down: retry in 1 seconds' && $service->running['field']['process'] === null,
            'the countdown rounds up and a retry does not start early');
        $clock->now += 0.25;
        $check($state() === 'down: retry in 0 seconds', 'the retry is due');
        $ups = 0;
        $service->pump(0);
        $child = $service->running['field']['process'];
        $check($child !== null && $state() === 'down: waiting for first ready' && $ups === 0, 'describe alone does not log up');
        // The child waits on stdin. Feed its control lines in the order a late ready can arrive.
        if ($child !== null) {
            $child->injected = [$down, $ready, $up];
            $service->pump(0);
            $check($state() === 'down: waiting for ready after reconnect' && $ups === 0, 'up without a fresh ready does not log up');
            $child->injected = [$ready];
            $service->pump(0);
            $check($ups === 1, 'the first usable ready logs up');
            $child->injected = [$ready];
            $service->pump(0);
            $check($ups === 1, 'further ready lines do not repeat up for the same child');
        }
        $check($state() === 'up' && $child?->room() === 2, 'a later retry reaches a live child and a fresh ready');
        // The child reads one more line and exits. A stale down timer cannot turn that exit into a retryable outage.
        $exit = null;
        if ($child !== null) {
            $child->send('end');
            $handle = (new ReflectionProperty(TransportProcess::class, 'process'))->getValue($child);
            $until = microtime(true) + 3;
            while (proc_get_status($handle)['running'] && microtime(true) < $until) {
                usleep(10000);
            }
            (new ReflectionProperty(TransportProcess::class, 'downSince'))->setValue($child, hrtime(true) / 1e9 - 61);
            try {
                $child->checkTime();
            } catch (TransportFailed $failure) {
                $exit = $failure;
            }
        }
        $check($exit?->transportCode === 'transport_down' && !($exit->reportedDown ?? false) && str_contains($exit->getMessage(), 'ended'),
            'an actual exit before the timeout check is still a crash');
        $service->stop();

        foreach ([-1, 0, 1] as $offset) {
            $wire = new TransportProcess('field', '1', [], null, [], $clock);
            $wire->injected = [$down];
            $wire->poll();
            $wire->waitingForRoomSince = $clock->now + $offset;
            $clock->now += 61;
            try {
                $wire->checkTime();
            } catch (TransportFailed) {
            }
            $check($wire->failed?->transportCode === 'transport_hung' && ($wire->failed->reportedDown ?? false) === ($offset >= 0),
                'a queue delayed by down keeps the code, an earlier silent stall still counts, offset ' . $offset);
        }

        // An exit, an outage, a protocol error and three unanswered frames. Only the three crashes count.
        $service = new TransportService($owner, $clock);
        $wire = $attach($service);
        $wire->failed = new TransportFailed('transport_down', 'the process ended');
        $wire->injected = ['bad'];
        $service->pump(0);
        $check(count($service->running['field']['crashes']) === 1, 'the same transport_down code on exit counts as a crash');
        $clock->now += 1;
        $wire = $attach($service);
        $wire->injected = [$down];
        $service->pump(0);
        $clock->now += 60;
        $service->pump(0);
        $check(count($service->running['field']['crashes']) === 1, 'an outage does not spend or erase earlier crashes');
        $clock->now += 1;
        $wire = $attach($service);
        $wire->injected = [$down];
        $service->pump(0);
        $clock->now += 60;
        $wire->injected = ['bad'];
        $service->pump(0);
        $check($wire->failed?->transportCode === 'transport_protocol' && count($service->running['field']['crashes']) === 2,
            'a protocol error at the outage boundary counts as a crash');
        $clock->now += 5;
        $wire = $attach($service);
        $wire->injected = [$down];
        $service->pump(0);
        $wire->frames = array_fill(0, 3, ['status' => 'waiting', 'deadline' => $clock->now + 1]);
        $clock->now += 60;
        $service->pump(0);
        $check($wire->failed?->transportCode === 'transport_hung' && str_contains($service->status()['field'], 'stopped 3 times')
            && $wire->status('0') === 'unknown', 'three unanswered frames still trip the third crash and delivery stays unknown');

        // A retry one second after a stop came before the next reading of the bindings, every two seconds: a transport
        // whose last partner was unbound in the pause was started again with nothing to carry (found in Python on
        // 16 December 2026). The bindings are read by the wall clock here and the retries go by $clock, so the pause
        // never reaches the next reading.
        $retryAfterStop = static function (bool $bound, bool $readable) use ($owner, $clock, $attach, $dir, $manifest, $down, $peer): array {
            $service = new TransportService($owner, $clock);
            if (!isset($service->config->bindings()[$peer->public])) {
                $service->config->bind($peer->public, 'field', 'sealed');
            }
            $wire = $attach($service);
            $wire->injected = [$down];
            $service->pump(0);
            $clock->now += 60;
            $service->pump(0);
            $service->running['field']['manifest'] = new AddonTransport(null, $dir, $dir . '/aamio-addon.json', $manifest, 'test');
            $bindings = $service->config->dir . DIRECTORY_SEPARATOR . 'bindings.json';
            $saved = (string) file_get_contents($bindings);
            if (!$bound) {
                $service->config->unbind($peer->public, 'field');
            }
            if (!$readable) {
                file_put_contents($bindings, '{');
            }
            $clock->now += 1;
            $service->pump(0);
            $entry = $service->running['field'] ?? null;
            $started = $entry !== null && $entry['process'] !== null;
            file_put_contents($bindings, $saved);
            $service->stop();
            return [$started, $entry !== null, $entry['next'] ?? null];
        };
        [$started] = $retryAfterStop(true, true);
        $check($started, 'a retry reads the bindings first: still bound, started again');
        [$started, $kept] = $retryAfterStop(false, true);
        $check(!$started && !$kept, 'a retry reads the bindings first: unbound in the pause, not started and taken out');
        $before = $clock->now;
        [$started, $kept, $next] = $retryAfterStop(true, false);
        $check(!$started && $kept && $next === $clock->now + Transports::KNOWN_REFRESH,
            'a retry waits for the next reading when the bindings cannot be read, and starts nothing before it');
    } finally {
        $service->stop();
        $owner->close();
        foreach (['LOCALAPPDATA', 'XDG_STATE_HOME'] as $i => $name) {
            putenv($saved[$i] === false ? $name : $name . '=' . $saved[$i]);
        }
    }
})();
