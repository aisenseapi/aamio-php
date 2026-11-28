<?php

declare(strict_types=1);

/*
 * One party of a carrier exchange over the simulated radio, for the tests across
 * runtimes. The same peer as tests/carry_peer.py in aamio-python, with the same
 * JSON file as its one argument, the same tasks (exchange, resave, deliver and
 * pending), the same story forget for a receiver that starts again with nothing
 * kept (contract 3, A7.1), and the same lines out, so any two runtimes can be
 * paired.
 */

require __DIR__ . '/bootstrap.php';

use Aamio\Carrier;
use Aamio\CarryRefused;
use Aamio\CarryState;
use Aamio\Keys;
use Aamio\TransportProcess;

$config = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$keys = Keys::fromSeedHex($config['seed']);
$partner = hex2bin($config['partner']);
$say = static function (array $value): void {
    echo json_encode($value), "\n";
};

$task = $config['task'] ?? 'exchange';
if ($task === 'resave') {
    // Read a state another runtime wrote and write it back: prune at the time floor deletes nothing.
    (new CarryState($keys, $config['state']))->prune($config['now']);
    $say(['resaved' => true]);
    exit(0);
}
if ($task === 'deliver') {
    $state = new CarryState($keys, $config['state']);
    try {
        [$result, $reply] = $state->deliver(hex2bin($config['envelope']), [$partner], CarryState::profile($config['mode']), 0.0, $config['now']);
    } catch (CarryRefused $refused) {
        [$result, $reply] = [$refused->carryCode, null];
    }
    $say(['result' => $result, 'receipt' => $reply !== null, 'challenges' => $state->durable['challenges']]);
    exit(0);
}
if ($task === 'pending') {
    $say(['pending' => array_column((new CarryState($keys, $config['state']))->pending(), 4)]);
    exit(0);
}

$base = [];
foreach (['PATH', 'SYSTEMROOT', 'TEMP', 'TMP'] as $name) {
    if (getenv($name) !== false) {
        $base[$name] = (string) getenv($name);
    }
}
$env = TransportProcess::environment([], $base) + ['PYTHONPATH' => $config['sim_path'], 'AAMIO_SIM_PORT' => (string) $config['port'], 'AAMIO_SIM_PEERS' => (string) $config['peer']];
foreach ($config['medium'] as $key => $value) {
    $env[$key] = (string) $value;
}
$folder = dirname($config['state']);
@mkdir($folder, 0700, true);
$radio = new TransportProcess('sim-radio', '0.1.0', array_merge($config['python'], ['-u', '-m', 'aamio_sim_radio.transport']), $folder, $env);
$radio->start('0.0.0-test', 'php', $folder);
$notes = new \ArrayObject();
$noted = static function (string $text) use ($notes): void {
    $notes[] = $text;
};
$state = new CarryState($keys, $config['state']);
$carrier = new Carrier($state, $radio, CarryState::profile($config['mode']), [$partner], null, null, 1.0, 3.0, note: $noted);
if (($config['story'] ?? 'exchange') === 'forget') {
    // The story of a receiver that forgets its sessions: the first sends three texts, the second starts again with nothing
    // kept once the first has come and its receipt has gone, the second text gets a receipt of kind 4, and the third goes
    // in a new session.
    $profile = CarryState::profile($config['mode']);
    $young = $profile['lifetime'] - $profile['challenge_window'];
    $until = microtime(true) + $config['seconds'];
    $stage = 'start';
    $marks = [];
    $old = null;
    $done = false;
    $at = null;
    $exit = 0;
    try {
        while (!file_exists($config['stop'])) {
            if (microtime(true) > $until) {
                $say(['done' => false, 'stage' => $stage, 'refused' => $carrier->refused]);
                $exit = 1;
                break;
            }
            $carrier->pump(0.01);
            if ($config['role'] === 'first') {
                $usable = $carrier->usableSession($partner, $young);
                if ($stage === 'start') {
                    $carrier->open($partner);
                    $stage = 'opening';
                } elseif ($stage === 'opening' && $usable !== null) {
                    $old = $usable;
                    $marks[] = $carrier->send($partner, $old, $config['texts'][0]);
                    $stage = 'first';
                } elseif ($stage === 'first' && $carrier->confirmed($marks[0])) {
                    // The second forgets a second after its receipt went: the next text goes well after that.
                    [$stage, $at] = ['pausing', microtime(true) + 3.0];
                } elseif ($stage === 'pausing' && microtime(true) >= $at) {
                    $marks[] = $carrier->send($partner, $old, $config['texts'][1]);
                    $stage = 'second';
                } elseif ($stage === 'second' && $carrier->outcome($marks[1]) !== 'waiting') {
                    $carrier->open($partner);
                    $stage = 'reopening';
                } elseif ($stage === 'reopening' && $usable !== null && $usable !== $old) {
                    $marks[] = $carrier->send($partner, $usable, $config['texts'][2]);
                    $stage = 'third';
                } elseif ($stage === 'third' && $carrier->confirmed($marks[2])) {
                    $stage = 'settling';
                }
            } elseif ($stage === 'start' && $carrier->inbox() !== [] && !$carrier->busy()) {
                // The receipt has gone; a copy still on the way gets one from the old state, as it would have.
                [$stage, $at] = ['waiting', microtime(true) + 1.0];
            } elseif ($stage === 'waiting' && microtime(true) >= $at) {
                // Started again with nothing kept, as a device with its sessions in memory: a new state on the same radio.
                $carrier = new Carrier(new CarryState($keys), $radio, $profile, [$partner], null, null, 1.0, 3.0, note: $noted);
                $stage = 'forgot';
            } elseif ($stage === 'forgot' && $carrier->inbox() !== []) {
                $stage = 'settling';
            }
            if ($stage === 'settling' && !$done) {
                $done = true;
                $say(['done' => true]);
            }
        }
        if ($exit === 0) {
            $refused = (object) array_count_values($carrier->refused);
            if ($config['role'] === 'first') {
                $say(['stopped' => true, 'outcomes' => array_map(static fn (string $key): string => $carrier->outcome($key), $marks),
                    'tries' => array_map(static fn (string $key): int => $state->durable['outbox'][$key]['tries'], $marks),
                    'notes' => (array) $notes, 'refused' => $refused]);
            } else {
                $say(['stopped' => true, 'received' => array_column($carrier->inbox(), 3), 'refused' => $refused]);
            }
        }
    } finally {
        $radio->stop();
    }
    exit($exit);
}
$until = microtime(true) + $config['seconds'];
$stage = 'start';
$sent = null;
$envelope = null;
$done = false;
$exit = 0;
try {
    while (!file_exists($config['stop'])) {
        if (microtime(true) > $until) {
            $say(['done' => false, 'stage' => $stage, 'refused' => $carrier->refused]);
            $exit = 1;
            break;
        }
        $carrier->pump(0.01);
        $opened = $carrier->openSession($partner);
        if ($config['role'] === 'first') {
            if ($stage === 'start') {
                $carrier->open($partner);
                $stage = 'opening';
            } elseif ($stage === 'opening' && $opened !== null) {
                $sent = $carrier->send($partner, $opened, $config['text']);
                $envelope = $carrier->messages[$sent]['envelope'];
                $stage = 'sending';
            } elseif ($stage === 'sending' && $carrier->confirmed($sent) && $carrier->inbox() !== []) {
                $stage = 'settling';
            }
        } else {
            if ($stage === 'start' && $carrier->inbox() !== []) {
                $carrier->open($partner);
                $stage = 'opening';
            } elseif ($stage === 'opening' && $opened !== null) {
                $sent = $carrier->send($partner, $opened, $config['text']);
                $envelope = $carrier->messages[$sent]['envelope'];
                $stage = 'sending';
            } elseif ($stage === 'sending' && $carrier->confirmed($sent)) {
                $stage = 'settling';
            }
        }
        if ($stage === 'settling' && !$done) {
            $done = true;
            $say(['done' => true]);
        }
    }
    if ($exit === 0) {
        $fromPartner = true;
        foreach ($carrier->inbox() as $entry) {
            $fromPartner = $fromPartner && $entry[0] === $partner;
        }
        $say(['stopped' => true, 'received' => array_column($carrier->inbox(), 3), 'from_partner' => $fromPartner,
            'sent' => $envelope === null ? null : bin2hex($envelope), 'refused' => (object) array_count_values($carrier->refused)]);
    }
} finally {
    $radio->stop();
}
exit($exit);
