<?php

declare(strict_types=1);

/**
 * Whole transfers with the program aamio-files, each side a process of its own, against the fake aamio from aamio-js's
 * tests over HTTP on the loopback, and over the lan transport on 127.0.0.1 with the service out of the way. PHP to PHP
 * always, taken by the owner's rule, declined and taken on the terminal; PHP to Python and Python to PHP, and PHP to Node
 * and Node to PHP, over both, when those editions are named. The same transfers as the Node edition's
 * test/roundtrip.test.mjs.
 *
 * Needs AAMIO_TEST_NODE, a Node 20 or newer, and AAMIO_JS_CHECKOUT, a checkout of aamio-js, for the fake service and the
 * Node edition. AAMIO_TEST_PYTHON with AAMIO_PYTHON_CHECKOUT, a checkout of aamio-python whose src and addons/lan/src the
 * Python side runs from, and AAMIO_FILES_PYTHON_SRC, the folder of the Python edition's aamio_files, add the Python
 * side. Skipped without the first two. Homes, logs and files go under the system's temporary folder, and the
 * transports' working folders too; nothing goes anywhere but 127.0.0.1.
 *
 *   php addons/files/tests/roundtrip.php
 */

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

ini_set('display_errors', 'stderr');

$node = (string) getenv('AAMIO_TEST_NODE');
$js = rtrim((string) getenv('AAMIO_JS_CHECKOUT'), '/\\');
$python = (string) getenv('AAMIO_TEST_PYTHON');
$pyCheckout = rtrim((string) getenv('AAMIO_PYTHON_CHECKOUT'), '/\\');
$pyFiles = rtrim((string) getenv('AAMIO_FILES_PYTHON_SRC'), '/\\');
if ($node === '' || $js === '') {
    echo "skipped: AAMIO_TEST_NODE and AAMIO_JS_CHECKOUT name Node and a checkout of aamio-js, whose fake service the transfers use\n";
    exit(0);
}
$withPython = $python !== '' && $pyCheckout !== '' && $pyFiles !== '';
$only = array_filter(explode(',', (string) getenv('AAMIO_FILES_ROUNDTRIPS')));

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $detail === '' ? '' : "\n" . $detail) . "\n";
};

$core = dirname(__DIR__, 3);
$filesDir = dirname(__DIR__);
$lanDir = $core . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'lan';
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-roundtrip-' . bin2hex(random_bytes(4));
mkdir($root, 0700, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

$serve = <<<'JS'
import { createServer } from "node:http";
import { createHash } from "node:crypto";
import { writeFileSync } from "node:fs";
import { join } from "node:path";
import { pathToFileURL } from "node:url";
const [checkout, out, broken] = process.argv.slice(2);
const { FakeAamio, BOARD } = await import(pathToFileURL(join(checkout, "test", "fake-aamio.mjs")).href);
const fake = new FakeAamio({ now: Math.floor(Date.now() / 1000) });
// With broken, every other read that waits on a channel fails, the first of them too: dropped, and then a proxy's 502.
const reads = new Map();
if (broken) {
  const answer = fake.answer.bind(fake);
  fake.answer = async (url, init) => {
    const at = init.method === "GET" && /^\/([a-z2-7]{20})\/.*wait\//.exec(url.pathname)?.[1];
    if (!at) return answer(url, init);
    reads.set(at, (reads.get(at) ?? 0) + 1);
    if (reads.get(at) % 2 === 0) return answer(url, init);
    if (reads.get(at) % 4 === 1) throw new Error("the connection is dropped here");
    return new Response("<html>Bad gateway</html>", { status: 502, headers: { "Content-Type": "text/html" } });
  };
}
const objects = new Map();
const sha = data => createHash("sha256").update(data).digest("hex");
const uuid = "abbc1234-fabc-47bd-abcd-001122334455";
// The token each upload gives for its deletion, and the requests of a store. /custom takes the deletion, /changed gives
// other bytes than it was given, /refuses does not delete, /hangs does not answer the deletion, and /silent not the fetch.
const deleting = "d".repeat(64);
const uuidStores = ["custom", "changed", "refuses", "hangs", "silent"];
const seen = [];
function storage(req, res, body) {
  const [, provider, id] = req.url.split("/");
  const error = () => { res.writeHead(400); res.end(); };
  seen.push([req.method, req.url]);
  writeFileSync(out + ".seen", JSON.stringify(seen));
  if (uuidStores.includes(provider) && req.method === "POST" && req.url === `/${provider}/${uuid}/delete`) {
    if (req.headers.authorization !== "Bearer " + deleting || req.headers["content-length"] !== "0") return error();
    if (provider === "hangs") return undefined;
    if (provider === "refuses") return error();
    objects.delete(uuid);
    return res.end(JSON.stringify({ ok: true, id: uuid, deleted: true }));
  }
  if (req.headers.authorization !== "Bearer local-test") return error();
  if (req.method === "GET") {
    const stored = objects.get(id);
    if (!stored || (uuidStores.includes(provider) && req.url !== `/${provider}/${uuid}/sha256/${sha(stored)}`)) return error();
    if (provider === "silent") return undefined;
    return res.end(provider === "changed" ? Buffer.alloc(stored.length) : stored);
  }
  if (body.includes("private-content")) return error();
  if (uuidStores.includes(provider) && req.method === "POST" && req.url === `/${provider}/max_downloads/3`) {
    const boundary = /^multipart\/form-data; boundary=([-a-zA-Z0-9]+)$/.exec(req.headers["content-type"])?.[1];
    if (!boundary) return error();
    const start = Buffer.from('--' + boundary + '\r\nContent-Disposition: form-data; name="file"; filename="blob.bin"\r\nContent-Type: application/octet-stream\r\n\r\n');
    const end = Buffer.from('\r\n--' + boundary + '--\r\n');
    if (!body.subarray(0, start.length).equals(start) || !body.subarray(-end.length).equals(end)) return error();
    body = body.subarray(start.length, -end.length);
    if (body.length !== 65536 + 40) return error();
    objects.set(uuid, body);
    return res.end(JSON.stringify({ storage_id: uuid, sha256_hash: sha(body), bytes: body.length, delete_token: deleting,
      delete_url: "https://invalid.example/elsewhere" }));
  }
  if (provider !== "webdav" || body.length !== 65536 + 40 || req.headers["content-type"] !== "application/octet-stream") return error();
  if (req.method !== "PUT" || req.headers["if-none-match"] !== "*" || !/^[a-f0-9]{32}$/.test(id) || objects.has(id)) return error();
  objects.set(id, body);
  res.writeHead(201);
  res.end();
}
function listen(origin) {
  const server = createServer(async (request, response) => {
    try {
      const parts = [];
      for await (const part of request) parts.push(part);
      if (/^\/(custom|changed|refuses|hangs|silent|webdav)\//.test(request.url)) return storage(request, response, Buffer.concat(parts));
      const init = { method: request.method, headers: { ...request.headers } };
      if (request.method !== "GET" && request.method !== "HEAD") init.body = Buffer.concat(parts).toString("utf8");
      const answer = await fake.fetch(origin + request.url, init);
      const text = await answer.text();
      response.writeHead(answer.status, { "Content-Type": answer.headers.get("content-type") || "application/json" });
      response.end(text);
    } catch {
      request.socket.destroy();
    }
  });
  return new Promise((resolve, reject) => {
    server.once("error", reject);
    server.listen(0, "127.0.0.1", () => resolve(server));
  });
}
const service = await listen("https://fake.aamio");
const board = await listen(BOARD);
writeFileSync(out, JSON.stringify({ AAMIO_HOST: `http://127.0.0.1:${service.address().port}`, AAMIO_BOARD: `http://127.0.0.1:${board.address().port}` }));
setInterval(() => {}, 1 << 30);
JS;
file_put_contents($root . DIRECTORY_SEPARATOR . 'serve.mjs', $serve);

/** The environment of a child: this one's, with $more over it, and nothing that would send a request through a proxy. */
$envWith = static function (array $more): array {
    $env = getenv();
    foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy', 'ALL_PROXY', 'AAMIO_ADDONS', 'AAMIO_HOME', 'PYTHONPATH',
        'AAMIO_STORAGE_PARTNER_KEY', 'AAMIO_BIG_FILES_STORAGE', 'AAMIO_STORAGE_URL', 'AAMIO_STORAGE_AUTHORIZATION',
        'AAMIO_STORAGE_DIR'] as $name) {
        unset($env[$name]);
    }

    return array_merge($env, ['NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost'], $more);
};

/** A process, its output going to files, its standard input a pipe the test may write to. */
// Every process this test starts, stopped at the end whatever ends it, a fatal error too: a fake service left running
// would hold its ports for good.
$children = new \ArrayObject();
register_shutdown_function(static function () use ($children): void {
    foreach ($children as $process) {
        if (is_resource($process) && (proc_get_status($process)['running'] ?? false)) {
            proc_terminate($process);
        }
    }
});
$start = static function (array $command, array $env, string $name) use ($root, $children): array {
    $out = $root . DIRECTORY_SEPARATOR . $name . '.out';
    $err = $root . DIRECTORY_SEPARATOR . $name . '.err';
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, null, $env);
    if (!is_resource($process)) {
        throw new \RuntimeException('could not start ' . $command[0]);
    }
    $children[] = $process;

    return ['process' => $process, 'stdin' => $pipes[0], 'out' => $out, 'err' => $err, 'code' => null];
};
$output = static fn (array $child): string => (string) @file_get_contents($child['out']);
/**
 * A child's status, with the exit code kept from the first status after its end. Before PHP 8.3 only that one carries the
 * code on Linux and macOS, and every later one says -1. A receive that is refused at once is first seen ended by the wait
 * for its line, so its code was lost there and the test failed on PHP 8.1 on Linux, where the program had ended with 2.
 */
$exitCodes = [];
$statusOf = static function (array $child) use (&$exitCodes): array {
    $status = proc_get_status($child['process']);
    if (!$status['running']) {
        $id = get_resource_id($child['process']);
        $exitCodes[$id] ??= (int) $status['exitcode'];
        $status['exitcode'] = $exitCodes[$id];
    }

    return $status;
};
/** Until the process has written $text, for $seconds at the most. */
$lineWith = static function (array $child, string $text, float $seconds = 60.0) use ($output, $statusOf): bool {
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if (str_contains($output($child), $text)) {
            return true;
        }
        $status = $statusOf($child);
        if (!$status['running']) {
            return str_contains($output($child), $text);
        }
        usleep(100000);
    }

    return false;
};
/** The process to its end, for $seconds at the most: [code, stdout, stderr]. */
$finished = static function (array &$child, float $seconds = 180.0) use ($output, $statusOf): array {
    $until = microtime(true) + $seconds;
    while ($child['code'] === null) {
        $status = $statusOf($child);
        if (!$status['running']) {
            $child['code'] = (int) $status['exitcode'];
            break;
        }
        if (microtime(true) >= $until) {
            proc_terminate($child['process']);
            $child['code'] = -1;
            break;
        }
        usleep(100000);
    }
    if (is_resource($child['stdin'])) {
        @fclose($child['stdin']);
    }
    @proc_close($child['process']);

    return [$child['code'], $output($child), (string) @file_get_contents($child['err'])];
};
/** One command to its end: [code, stdout, stderr]. */
$run = static function (array $command, array $env, string $name) use ($start, $finished): array {
    $child = $start($command, $env, $name);
    fclose($child['stdin']);
    $child['stdin'] = null;

    return $finished($child, 120.0);
};
/** A UDP port on 127.0.0.1 that nothing holds now, as the system gives one. */
$freeUdpPort = static function (): int {
    $socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    if ($socket === false) {
        throw new \RuntimeException('no UDP port: ' . $error);
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
};
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0700, true);
        foreach ((array) scandir($from) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $copy($from . DIRECTORY_SEPARATOR . $entry, $to . DIRECTORY_SEPARATOR . $entry);
            }
        }

        return;
    }
    copy($from, $to);
};

/**
 * A world for one transfer: the fake service of its own, and homes of each runtime's kind that know each other, with
 * the add-on in them and, over lan, the lan transport bound both ways.
 */
$world = static function (string $label, array $kinds, bool $lan, bool $broken = false) use ($root, $node, $js, $python, $pyCheckout, $pyFiles, $core, $filesDir, $lanDir, $envWith, $start, $finished, $run, $freeUdpPort, $copy, $null): array {
    $dir = $root . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9]+/i', '-', $label);
    mkdir($dir, 0700, true);
    $ready = $dir . DIRECTORY_SEPARATOR . 'fake.json';
    $fake = $start(array_merge([$node, $root . DIRECTORY_SEPARATOR . 'serve.mjs', $js, $ready], $broken ? ['broken'] : []), $envWith([]), basename($dir) . '-fake');
    $until = microtime(true) + 30;
    while (!is_file($ready) && microtime(true) < $until) {
        usleep(100000);
    }
    $hosts = json_decode((string) @file_get_contents($ready), true);
    if (!is_array($hosts)) {
        throw new \RuntimeException('the fake service did not start: ' . @file_get_contents($fake['err']));
    }
    $base = $envWith($hosts + ['AAMIO_VERIFYUM' => 'http://127.0.0.1:9', 'LOCALAPPDATA' => $dir . DIRECTORY_SEPARATOR . 'local', 'XDG_STATE_HOME' => $dir . DIRECTORY_SEPARATOR . 'state']);
    @mkdir($dir . DIRECTORY_SEPARATOR . 'local', 0700, true);
    $ports = $lan ? [$freeUdpPort(), $freeUdpPort()] : [0, 0];
    $homes = [];
    foreach (['card', 'pc'] as $index => $name) {
        $kind = $kinds[$index];
        $home = $dir . DIRECTORY_SEPARATOR . $name;
        $env = $base;
        if ($lan) {
            $env += [];
            $env['AAMIO_LAN_PORT'] = (string) $ports[$index];
            $env['AAMIO_LAN_BIND'] = '127.0.0.1';
            $env['AAMIO_LAN_BROADCAST'] = 'none';
            $env['AAMIO_LAN_PEERS'] = '127.0.0.1:' . $ports[1 - $index];
        }
        if ($kind === 'php') {
            $env['AAMIO_ADDONS'] = $filesDir . ($lan ? ',' . $lanDir : '');
            $cli = [PHP_BINARY, $core . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio', '--home', $home];
            $program = [PHP_BINARY, $filesDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio-files', '--home', $home, '--timeout', '25'];
        } elseif ($kind === 'python') {
            $env['PYTHONPATH'] = implode(PATH_SEPARATOR, [$pyCheckout . DIRECTORY_SEPARATOR . 'src', $pyFiles, $pyCheckout . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'lan' . DIRECTORY_SEPARATOR . 'src']);
            $env['AAMIO_ADDONS'] = 'aamio_files,aamio_lan';
            $env += ['PYTHONUTF8' => '1', 'PYTHONIOENCODING' => 'utf-8', 'PYTHONDONTWRITEBYTECODE' => '1'];
            $cli = [$python, '-m', 'aamio', '--home', $home];
            $program = [$python, '-u', '-m', 'aamio_files', '--home', $home, '--timeout', '25'];
        } else {
            $env['AAMIO_FILES_CORE'] = $js;
            $cli = [$node, $js . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio.js', '--home', $home];
            $program = [$node, $js . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio-files.js', '--home', $home, '--timeout', '25'];
        }
        $call = static function (string ...$words) use ($run, $cli, $env, $name, $dir): array {
            [$code, $out, $err] = $run(array_merge($cli, $words), $env, basename($dir) . '-' . $name . '-' . preg_replace('/[^a-z0-9]+/i', '-', implode('-', $words)));
            if ($code !== 0) {
                throw new \RuntimeException($name . ' ' . implode(' ', $words) . ' ended with ' . $code . ': ' . $err . $out);
            }

            return json_decode($out, true) ?? [];
        };
        $made = $call('init');
        if ($kind === 'node') {
            // The add-on and the lan transport in the home, as npm install --prefix leaves them, without running npm.
            $packages = $home . DIRECTORY_SEPARATOR . 'addon-packages' . DIRECTORY_SEPARATOR . 'npm';
            $deps = [];
            foreach ($lan ? ['files', 'lan'] : ['files'] as $package) {
                $from = $js . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . $package;
                $to = $packages . DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR . 'aamio-' . $package;
                @mkdir($to, 0700, true);
                foreach (['package.json', 'aamio-addon.json', 'process.js', 'transport.js', 'src'] as $entry) {
                    if (file_exists($from . DIRECTORY_SEPARATOR . $entry)) {
                        $copy($from . DIRECTORY_SEPARATOR . $entry, $to . DIRECTORY_SEPARATOR . $entry);
                    }
                }
                $deps['aamio-' . $package] = json_decode((string) file_get_contents($from . DIRECTORY_SEPARATOR . 'package.json'), true)['version'];
            }
            file_put_contents($packages . DIRECTORY_SEPARATOR . 'package.json', json_encode(['dependencies' => $deps]));
            $call('addon', 'enable', 'files');
            if ($lan) {
                $call('addon', 'enable', 'lan');
            }
        }
        $homes[$name] = ['kind' => $kind, 'home' => $home, 'env' => $env, 'key' => $made['key'] ?? '', 'call' => $call, 'program' => $program];
    }
    ($homes['pc']['call'])('partner', 'add', 'card', $homes['card']['key']);
    ($homes['card']['call'])('partner', 'add', 'pc', $homes['pc']['key']);
    if ($lan) {
        ($homes['pc']['call'])('transport', 'bind', 'card', 'lan');
        ($homes['card']['call'])('transport', 'bind', 'pc', 'lan');
    }

    return ['dir' => $dir, 'homes' => $homes, 'fake' => $fake, 'seen' => $ready . '.seen'];
};

/** card sends a file to pc. null selects a rule, a string supplies the exact input, '' closes stdin without a line. */
$transfer = static function (string $label, string $from, string $to, bool $lan, ?string $consent = null, ?string $storage = null, ?string $there = null, bool $broken = false, ?string $ready = null) use ($world, $start, $finished, $lineWith): array {
    $w = $world($label, [$from, $to], $lan, $broken);
    $dir = $w['dir'];
    $source = $dir . DIRECTORY_SEPARATOR . ($lan ? 'rapport.txt' : 'måling.bin');
    file_put_contents($source, $lan ? str_repeat("over lokalnettet\n", 400) : implode('', array_map('chr', array_map(static fn (int $i): int => $i % 256, range(0, 16383)))));
    $folder = $dir . DIRECTORY_SEPARATOR . 'out';
    mkdir($folder);
    $rule = $consent === null ? ['--accept-if', $lan ? 'name=rapport.txt' : 'name=måling.bin,max-bytes=16384'] : [];
    $pc = $w['homes']['pc'];
    $card = $w['homes']['card'];
    $sendOptions = [];
    if ($storage !== null) {
        file_put_contents($source, 'private-content' . random_bytes(65536 - 15));
        $shared = $dir . DIRECTORY_SEPARATOR . 'shared';
        mkdir($shared, 0700);
        $provider = in_array($storage, ['folder', 'webdav'], true) ? $storage : 'custom';
        $params = [
            'AAMIO_BIG_FILES_STORAGE' => $provider,
            'AAMIO_STORAGE_URL' => $card['env']['AAMIO_HOST'] . '/' . (in_array($storage, ['changed', 'refuses', 'hangs', 'silent'], true) ? $storage : $provider),
            'AAMIO_STORAGE_AUTHORIZATION' => 'Bearer local-test', 'AAMIO_STORAGE_DIR' => $shared,
        ];
        $card['env'] = $params + $card['env'];
        $pc['env'] = $params + $pc['env'];
        $pc['env']['AAMIO_STORAGE_PARTNER_KEY'] = $storage === 'decline' ? $pc['key'] : $card['key'];
        $rule = match ($storage) {
            'pipe' => ['--allow-storage'],
            'off' => ['--big-files-storage', 'off', '--allow-storage', '--accept-if', 'name=måling.bin'],
            default => ['--accept-if', 'name=måling.bin,max-bytes=65536'],
        };
        $sendOptions = ['--big-files-storage', $provider, '--allow-storage'];
        if ($storage === 'again') {
            copy($source, $folder . DIRECTORY_SEPARATOR . basename($source));
        }
    }
    if ($there !== null) {
        file_put_contents($folder . DIRECTORY_SEPARATOR . basename($source), $there);
    }
    if ($ready !== null) {
        if ($ready !== 'sender-only') {
            $rule[] = '--ready';
        }
        if ($ready !== 'receiver-only') {
            $sendOptions[] = '--ready';
        }
        if (str_ends_with($ready, '-only')) {
            $card['program'][] = '--timeout';
            $card['program'][] = '3';
            $pc['program'][] = '--timeout';
            $pc['program'][] = '3';
        }
    }
    $launch = static fn () => $start(array_merge($card['program'], ['send', 'pc', $source], $sendOptions), $card['env'], basename($dir) . '-send');
    if ($ready === 'sender-first') {
        $send = $launch();
        usleep(1300000);
    }
    $receive = $start(array_merge($pc['program'], ['receive', 'card', $folder], $rule), $pc['env'], basename($dir) . '-receive');
    $waiting = $lineWith($receive, 'Waiting for a file offer from');
    if ($storage === 'pipe') {
        fwrite($receive['stdin'], "yes\n");
    }
    $send ??= $launch();
    fclose($send['stdin']);
    $send['stdin'] = null;
    if ($storage === 'silent') {
        // The receiver is gone in the middle of its download, so the sender never hears how it went.
        $until = microtime(true) + 30;
        while (!str_contains((string) @file_get_contents($w['seen']), '"GET"') && microtime(true) < $until) {
            usleep(100000);
        }
        proc_terminate($receive['process']);
    }
    if ($consent !== null) {
        if (!$lineWith($receive, 'Accept and save this file? [y/N]', 30.0)) {
            throw new \RuntimeException('Missing terminal question for ' . $label);
        }
        if ($consent !== '') {
            fwrite($receive['stdin'], $consent);
        }
    }
    fclose($receive['stdin']);
    $receive['stdin'] = null;
    [$sentCode, $sentOut, $sentErr] = $finished($send);
    [$takenCode, $takenOut, $takenErr] = $finished($receive);
    $fake = $w['fake'];
    proc_terminate($fake['process']);
    @proc_close($fake['process']);
    $saved = $folder . DIRECTORY_SEPARATOR . basename($source);

    $archive = (string) @file_get_contents($card['home'] . '/archive/sent.jsonl');
    $told = $sentOut . $sentErr . $takenOut . $takenErr;
    foreach ([$card['home'], $pc['home']] as $home) {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $told .= $file->isFile() ? (string) @file_get_contents($file->getPathname()) : '';
        }
    }

    return ['waiting' => $waiting, 'from' => [$sentCode, $sentOut, $sentErr], 'to' => [$takenCode, $takenOut, $takenErr],
        'archivedReference' => str_contains($archive, 'blob_sha256'), 'tokenTold' => str_contains($told, str_repeat('d', 64)),
        'store' => array_map(static fn (array $row): string => $row[0] . (str_ends_with($row[1], '/delete') ? ' delete' : ''), json_decode((string) @file_get_contents($w['seen']), true) ?? []),
        'same' => is_file($saved) && file_get_contents($saved) === file_get_contents($source), 'folder' => $folder];
};
$said = static fn (array $result): string => "send: " . $result['from'][0] . "\n" . $result['from'][1] . $result['from'][2] . "receive: " . $result['to'][0] . "\n" . $result['to'][1] . $result['to'][2];
$named = ['php' => 'PHP', 'python' => 'Python', 'node' => 'Node'];
$wanted = static fn (string $name): bool => $only === [] || in_array($name, $only, true);

echo "files: whole transfers over HTTPS\n";
if ($wanted('https-php-php')) {
    $result = $transfer('https php php rule', 'php', 'php', false);
    $check($result['waiting'] && $result['from'][0] === 0 && $result['to'][0] === 0 && str_contains($result['from'][1], 'Offer sent to pc: måling.bin (16384 bytes), transfer ')
        && preg_match('/Received by pc: måling\.bin  SHA-256 [0-9a-f]{64}/u', $result['from'][1]) === 1 && str_contains($result['to'][1], 'Accepted: rule 1 fits')
        && str_contains($result['to'][1], 'Saved and checked:') && $result['same'],
        'a file of 16 KiB goes from PHP to PHP, taken by the owner\'s rule, checked and saved', $said($result));
}
if ($wanted('https-php-php-no')) {
    $result = $transfer('https php php no', 'php', 'php', false, "nei\n");
    $check($result['from'][0] === 2 && $result['to'][0] === 2 && str_contains($result['from'][1], 'The receiver declined. No file content was sent.')
        && str_contains($result['to'][1], 'Declined.') && array_values(array_diff((array) scandir($result['folder']), ['.', '..'])) === [],
        'a no on the terminal declines, both ends say so with code 2, and nothing is saved', $said($result));
}
$refusedFor = static fn (array $result): bool => $result['from'][0] === 2 && $result['to'][0] === 2 && str_contains($result['from'][1], 'The receiver declined. No file content was sent.')
    && str_contains($result['to'][1], 'the receiving folder has another file named måling.bin, and it is not overwritten')
    && !str_contains($result['to'][1], 'External storage') && !$result['archivedReference']
    && file_get_contents($result['folder'] . DIRECTORY_SEPARATOR . 'måling.bin') === 'keep';
if ($wanted('https-php-php-taken')) {
    $result = $transfer('https php php taken', 'php', 'php', false, null, null, 'keep');
    $check($refusedFor($result), 'a name another file has in the folder is declined before the content is sent, and the file there is kept', $said($result));
}
if ($wanted('https-php-php-yes')) {
    $result = $transfer('https php php yes', 'php', 'php', false, "ja\n");
    $check($result['from'][0] === 0 && $result['to'][0] === 0 && $result['same'], 'a yes on the terminal takes the file', $said($result));
}
foreach (['y' => "y\n", 'yes-full' => " YES\t\r\n", 'marked' => "\u{FEFF}y\r\n", 'empty' => "\n", 'eof' => '', 'partial' => 'yes', 'invalid' => "yesterday\n"] as $case => $answer) {
    if ($wanted('https-php-php-' . $case)) {
        $result = $transfer('https php php ' . $case, 'php', 'php', false, $answer);
        $ok = in_array($case, ['y', 'yes-full', 'marked'], true);
        $status = $ok ? 0 : 2;
        $filesOk = $ok ? $result['same'] : array_diff(scandir($result['folder']), ['.', '..']) === [];
        $check($result['from'][0] === $status && $result['to'][0] === $status && $filesOk,
            'terminal consent ' . $case, $said($result));
    }
}
$pairs = [];
if ($withPython) {
    $pairs[] = ['php', 'python'];
    $pairs[] = ['python', 'php'];
}
$pairs[] = ['php', 'node'];
$pairs[] = ['node', 'php'];
if ($wanted('ready')) {
    $readyPairs = [['php', 'php']];
    foreach ($pairs as $pair) {
        $other = $pair[0] === 'php' ? $pair[1] : $pair[0];
        if (in_array($other, explode(',', (string) getenv('AAMIO_FILES_READY_PEERS')), true)) {
            $readyPairs[] = $pair;
        }
    }
    foreach ($readyPairs as [$from, $to]) {
        foreach (['sender-first' => null, 'both' => 'custom'] as $order => $storage) {
            $label = "ready $from $to $order";
            $result = $transfer($label, $from, $to, false, storage: $storage, ready: $order);
            $check($result['from'][0] === 0 && $result['to'][0] === 0 && $result['same']
                && substr_count($result['from'][1], 'Offer sent to pc:') === 1
                && $result['store'] === ($storage === null ? [] : ['POST', 'GET', 'POST delete']),
                "$label, one offer and an identical file", $said($result));
        }
    }
    $result = $transfer('ready-no', 'php', 'php', false, "no\n", ready: 'both');
    $check($result['from'][0] === 2 && $result['to'][0] === 2 && !$result['same'], 'ready does not grant consent', $said($result));
    foreach (['sender-only', 'receiver-only'] as $side) {
        $result = $transfer("ready-$side", 'php', 'php', false, storage: 'custom', ready: $side);
        // A sender without --ready, as aamio-files 0.5.2 sends, is told at once that its offer is declined, and the
        // receiver says why: until the review of 1 January 2027 both waited out their time without a word.
        $check($result['from'][0] === 2 && $result['to'][0] === 1 && !$result['same'] && $result['store'] === []
            && ($side === 'sender-only'
                ? !str_contains($result['from'][1], 'Offer sent') && str_contains($result['from'][2], 'No ready signal from pc within 3 s. No file offer was sent')
                : str_contains($result['from'][1], 'The receiver declined. No file content was sent.') && str_contains($result['to'][1], 'came without a ready request')),
            "ready $side, no transfer with a legacy peer, and both are told why", $said($result));
    }
}
if ($wanted('ready-review')) {
    // The cases the review of 1 January 2027 found, between two PHP homes.
    $pair = static function (string $label) use ($world, $start, $finished, $statusOf): array {
        $w = $world($label, ['php', 'php'], false);
        $dir = $w['dir'];
        $source = $dir . DIRECTORY_SEPARATOR . 'sample.bin';
        file_put_contents($source, random_bytes(4096));
        $folder = $dir . DIRECTORY_SEPARATOR . 'out';
        mkdir($folder, 0700, true);
        $card = $w['homes']['card'];
        $pc = $w['homes']['pc'];
        $started = 0;
        $command = static function (array $home, int $seconds, array $words) use ($start, $dir, &$started): array {
            $child = $start(array_merge($home['program'], ['--timeout', (string) $seconds], $words, ['--ready']), $home['env'], basename($dir) . '-' . ++$started);
            fclose($child['stdin']);
            $child['stdin'] = null;

            return $child;
        };
        $all = static fn (array $child): string => (string) @file_get_contents($child['out']) . (string) @file_get_contents($child['err']);
        /** The home gets an inbox, and takes it to have 180 s and $seconds left: the runtime renews one with 180 or less. */
        $renewsSoon = static function (array $home, string $partner, int $seconds) use ($command, $finished, $folder): void {
            $first = $command($home, 1, ['receive', $partner, $folder, '--accept-if', 'name=none.bin']);
            $finished($first, 60.0);
            $path = $home['home'] . DIRECTORY_SEPARATOR . 'state.json';
            $state = json_decode((string) file_get_contents($path));
            foreach ($state->channels as $channel) {
                if ($channel->label === 'inbox') {
                    $channel->expire_at = time() + 180 + $seconds;
                }
            }
            file_put_contents($path, json_encode($state));
        };

        return [
            'card' => $card, 'pc' => $pc, 'source' => $source, 'renewsSoon' => $renewsSoon,
            'send' => static fn (int $seconds): array => $command($card, $seconds, ['send', 'pc', $source]),
            'receive' => static fn (int $seconds): array => $command($pc, $seconds, ['receive', 'card', $folder, '--accept-if', 'name=sample.bin,max-bytes=16384']),
            /** Until the process has written $text on either stream. */
            'wrote' => static function (array $child, string $text, float $seconds = 40.0) use ($all, $statusOf): bool {
                $until = microtime(true) + $seconds;
                while (microtime(true) < $until && !str_contains($all($child), $text) && $statusOf($child)['running']) {
                    usleep(100000);
                }

                return str_contains($all($child), $text);
            },
            /** Both to their end: the two codes, whether the file came over as it was, and what was written. */
            'ended' => static function (array $from, array $to) use ($finished, $all, $folder, $source): array {
                $codes = [$finished($from, 120.0)[0], $finished($to, 120.0)[0]];
                $taken = $folder . DIRECTORY_SEPARATOR . 'sample.bin';

                return [$codes, is_file($taken) && file_get_contents($taken) === file_get_contents($source), "send:\n" . $all($from) . "receive:\n" . $all($to)];
            },
        ];
    };

    // The reader of a renewed inbox needs a floor, or no ready frame counts there. This client gave it one from the
    // start, and the Python and Node editions did not: the program wrote that the inbox was renewed, and heard nobody.
    $p = $pair('ready renewed receive');
    ($p['renewsSoon'])($p['pc'], 'card', 4);
    $to = ($p['receive'])(40);
    $renewed = ($p['wrote'])($to, 'The inbox is renewed');
    $from = ($p['send'])(20);
    [$codes, $same, $told] = ($p['ended'])($from, $to);
    $check($renewed && $codes === [0, 0] && $same, 'a ready receive whose inbox is renewed during the wait still answers', $told);

    $p = $pair('ready renewed send');
    $first = ($p['receive'])(1);
    $finished($first, 60.0);
    ($p['renewsSoon'])($p['card'], 'pc', 3);
    $from = ($p['send'])(30);
    $renewed = ($p['wrote'])($from, 'The inbox is renewed');
    $to = ($p['receive'])(30);
    [$codes, $same, $told] = ($p['ended'])($from, $to);
    $check($renewed && $codes === [0, 0] && $same, 'a ready send whose inbox is renewed during the wait still hears the answer', $told);

    // The first request held the receive for the rest of its wait: a sender that asked, stopped before its offer and was
    // started again got no answer, while the receiver stood there waiting.
    $p = $pair('ready sender again');
    $to = ($p['receive'])(30);
    $waiting = ($p['wrote'])($to, 'Waiting for a file offer');
    // What a sender that asked and went away left behind: its request, as the program writes it.
    $gone = ['v' => 1, 'kind' => 'ready_request', 'id' => str_repeat('ab', 16), 'sha256' => hash_file('sha256', $p['source'])];
    ($p['card']['call'])('send', 'pc', 'aamio-files ready_request', '--data', (string) json_encode(['files' => $gone]));
    $from = ($p['send'])(15);
    [$codes, $same, $told] = ($p['ended'])($from, $to);
    $check($waiting && $codes === [0, 0] && $same, 'a ready sender that starts again is answered while the receiver still waits', $told);
}
if ($wanted('ready-guards')) {
    $result = $transfer('ready-no-storage', 'php', 'php', false, storage: 'decline', ready: 'both');
    $check($result['from'][0] === 2 && $result['to'][0] === 2 && !$result['same'] && $result['store'] === [],
        'ready does not authorize using a store approved for a different partner', $said($result));
    $result = $transfer('ready-occupied', 'php', 'php', false, storage: 'custom', there: 'keep', ready: 'both');
    $check($refusedFor($result) && $result['store'] === [], 'ready does not replace an occupied file or begin uploading', $said($result));
    $result = $transfer('ready-lan', 'php', 'php', true, ready: 'both');
    $check($result['from'][0] === 2 && $result['to'][0] === 2 && !$result['same']
        && str_contains($result['from'][2], '--ready requires') && str_contains($result['to'][2], '--ready requires'),
        'ready refuses a transport-bound partner on both ends', $said($result));
}
foreach ($pairs as [$from, $to]) {
    if (!$wanted('https-' . $from . '-' . $to)) {
        continue;
    }
    $result = $transfer('https ' . $from . ' ' . $to, $from, $to, false);
    $check($result['from'][0] === 0 && $result['to'][0] === 0 && str_contains($result['from'][1], 'Received by pc') && $result['same'],
        'a file goes from ' . $named[$from] . "'s aamio-files to " . $named[$to] . "'s over HTTPS, and is saved there", $said($result));
}

foreach (array_merge([['php', 'php']], $pairs) as [$from, $to]) {
    if (!$wanted('broken-' . $from . '-' . $to)) {
        continue;
    }
    $result = $transfer('broken ' . $from . ' ' . $to, $from, $to, false, null, null, null, true);
    $check($result['from'][0] === 0 && $result['to'][0] === 0 && str_contains($result['from'][1], 'Received by pc') && $result['same']
        && str_contains($result['from'][2], 'No answer from aamio (no connection). Trying again.') && str_contains($result['to'][2], 'No answer from aamio (no connection). Trying again.'),
        'a file from ' . $named[$from] . ' to ' . $named[$to] . ' comes through a network that breaks every other read, and both ends are told', $said($result));
}

echo "files: external storage over loopback and a shared folder\n";
$deleted = "The encrypted file is deleted from the storage service.\n";
foreach (array_merge([['php', 'php']], $pairs) as [$from, $to]) {
    foreach (['custom', 'changed', 'refuses', 'hangs', 'silent'] as $name) {
        // The deletion is the sender's own, so every sender is tried with it, and one of them with each way it may go.
        if (!$wanted('deletion-' . $name . '-' . $from . '-' . $to) || ($name !== 'custom' && $from . $to !== 'phpphp')) {
            continue;
        }
        $result = $transfer('deletion ' . $name . ' ' . $from . ' ' . $to, $from, $to, false, null, $name);
        [$code, $out, $err] = $result['from'];
        $left = static fn (string $why): bool => str_contains(str_replace("\r\n", "\n", $err), 'Deletion of the encrypted file was not confirmed. ' . $why . " The copy may remain until it expires.\n");
        $out = str_replace("\r\n", "\n", $out);
        $received = preg_match('/\nReceived by pc: [^\n]*\n(.*)\z/su', $out, $after) === 1 ? $after[1] : null;
        $check(!$result['tokenTold'] && match ($name) {
            'custom' => $code === 0 && $result['to'][0] === 0 && $result['same'] && $received === $deleted && $result['store'] === ['POST', 'GET', 'POST delete'],
            'changed' => $code === 1 && $result['to'][0] === 1 && !$result['same'] && $received === null && str_ends_with($out, "\n" . $deleted)
                && str_contains($err, 'The receiver could not save and check the file.') && $result['store'] === ['POST', 'GET', 'POST delete'],
            'refuses' => $code === 0 && $result['same'] && $received === '' && $left('The storage service answered with HTTP 400.'),
            'hangs' => $code === 0 && $result['same'] && $received === '' && $left('The storage service did not answer in 15 s.'),
            'silent' => $code === 1 && $received === null && str_contains($err, 'Saving is not confirmed.') && !str_contains($out . $err, 'The encrypted file') && $result['store'] === ['POST', 'GET'],
        }, 'a large file from ' . $named[$from] . ' to ' . $named[$to] . ': ' . ['custom' => 'the sender deletes the encrypted file when it is received', 'changed' => 'and when the receiver could not check it',
            'refuses' => 'a store that refuses to delete it is quoted, and the send is still done', 'hangs' => 'and one that does not answer is waited for 15 seconds',
            'silent' => 'it is left when the receiver is gone without a word'][$name], $said($result) . json_encode($result['store']));
    }
}
foreach (['folder', 'webdav', 'again', 'taken', 'decline', 'pipe', 'off'] as $name) {
    if (!$wanted('storage-' . $name)) {
        continue;
    }
    $result = $transfer('storage ' . $name, 'php', 'php', false, null, $name, $name === 'taken' ? 'keep' : null);
    if ($name === 'taken') {
        $check($refusedFor($result), 'and so is a large one, before it is uploaded', $said($result));
    } elseif ($name === 'again') {
        $check($result['from'][0] === 0 && $result['to'][0] === 0 && $result['same'] && str_contains($result['from'][1], 'already has the file, so it was not uploaded again.')
            && str_contains($result['from'][1], 'Received by pc') && str_contains($result['to'][1], 'The file was already here, and is checked') && !str_contains($result['to'][1], 'External storage'),
            'a file the receiver has from before is confirmed at once, and nothing goes to the store', $said($result));
    } elseif (in_array($name, ['decline', 'pipe', 'off'], true)) {
        $check($result['from'][0] === 2 && $result['to'][0] === 2 && array_diff(scandir($result['folder']), ['.', '..']) === []
            && str_contains($result['from'][1], 'The receiver declined'),
            'no external transfer with ' . ['decline' => 'approval for another key', 'pipe' => 'a piped yes', 'off' => 'storage off'][$name], $said($result));
    } else {
        $check($result['from'][0] === 0 && $result['to'][0] === 0 && $result['same'] && !$result['archivedReference'] && str_contains($result['from'][1], 'Received by pc')
            && !str_contains($result['from'][1] . $result['from'][2], 'The encrypted file'),
            $name . ' transfers encrypted bytes, confirms saving and keeps the reference out of the sent archive', $said($result));
    }
}

echo "files: whole transfers over the local network\n";
$lanPairs = array_merge([['php', 'php']], $pairs);
foreach ($lanPairs as [$from, $to]) {
    if (!$wanted('lan-' . $from . '-' . $to)) {
        continue;
    }
    $result = $transfer('lan ' . $from . ' ' . $to, $from, $to, true);
    $check($result['from'][0] === 0 && $result['to'][0] === 0 && str_contains($result['from'][1], 'Over lan: the frames take less than one second on the medium')
        && str_contains($result['from'][1], 'Received by pc: rapport.txt') && str_contains($result['to'][1], 'Via: lan, less than one second on the medium')
        && str_contains($result['to'][1], 'card has acknowledged that the file is saved.') && $result['same'],
        'a file goes over the local network from ' . $named[$from] . ' to ' . $named[$to] . ', both homes bound to the lan transport', $said($result));
}
if (!$withPython) {
    echo "  (the Python side was left out: AAMIO_TEST_PYTHON, AAMIO_PYTHON_CHECKOUT and AAMIO_FILES_PYTHON_SRC name it)\n";
}

$remove = static function (string $dir) use (&$remove): void {
    foreach ((array) @scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        is_dir($path) && !is_link($path) ? $remove($path) : @unlink($path);
    }
    @rmdir($dir);
};
if ($failed === 0) {
    $remove($root);
} else {
    echo "left for a look: $root\n";
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
