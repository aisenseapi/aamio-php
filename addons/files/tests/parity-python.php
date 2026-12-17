<?php

declare(strict_types=1);

/**
 * The same requests to this edition's process and to aamio-python's aamio_files.process, and the same answers back:
 * every check, its order and its reason. Each side gets its own copy of the same files, since a save changes them. And
 * an owner's rules, read and decided by both. The same requests as the Node edition's test/parity-python.test.mjs.
 *
 * Needs AAMIO_TEST_PYTHON, a Python 3.10 or newer, and AAMIO_FILES_PYTHON_SRC, the folder that holds the Python edition's
 * aamio_files package (addons/files/python/src in aamio-python). Skipped without them.
 *
 *   php addons/files/tests/parity-python.php
 */

require dirname(__DIR__, 3) . '/tests/bootstrap.php';
require dirname(__DIR__) . '/autoload.php';

use Aamio\Files\AcceptRules;
use Aamio\Files\JsonError;
use Aamio\Files\Process;
use Aamio\Files\PyJson;

ini_set('display_errors', 'stderr');

$python = (string) getenv('AAMIO_TEST_PYTHON');
$source = (string) getenv('AAMIO_FILES_PYTHON_SRC');
if ($python === '' || $source === '') {
    echo "skipped: AAMIO_TEST_PYTHON and AAMIO_FILES_PYTHON_SRC name the Python edition\n";
    exit(0);
}

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($detail !== '' ? "\n" . $detail : '') . "\n";
};

const ID = '0123456789abcdef0123456789abcdef';
$json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$content = str_repeat("hei\n", 100);
$sha = static fn (string $data): string => hash('sha256', $data);
$offerFor = static fn (string $name, string $data, array $extra = []): array => array_merge(['v' => 1, 'kind' => 'offer', 'id' => ID, 'name' => $name, 'size' => strlen($data), 'sha256' => $sha($data)], $extra);
$join = static fn (string ...$parts): string => implode(DIRECTORY_SEPARATOR, $parts);

/** The same files on each side. */
$files = static function (string $root) use ($content, $sha, $json, $join): void {
    foreach (['in', 'out', 'taken', 'packets'] as $dir) {
        mkdir($join($root, $dir), 0700, true);
    }
    file_put_contents($join($root, 'in', 'rapport.txt'), $content);
    file_put_contents($join($root, 'in', 'tom.txt'), '');
    file_put_contents($join($root, 'in', 'full.bin'), str_repeat("\x07", 16384));
    file_put_contents($join($root, 'in', 'over.bin'), str_repeat("\x07", 16385));
    file_put_contents($join($root, 'in', 'Øvelse 1.txt'), 'ø');
    file_put_contents($join($root, 'taken', 'rapport.txt'), $content);
    file_put_contents($join($root, 'taken', 'annen.txt'), 'noe annet');
    file_put_contents($join($root, 'taken', 'stor.bin'), str_repeat("\x01", 20000));
    $good = ['v' => 1, 'kind' => 'data', 'id' => ID, 'sha256' => $sha($content), 'base64' => base64_encode($content)];
    $goodText = $json($good);
    $packets = [
        'good' => $goodText,
        'floatV' => str_replace('"v":1', '"v":1.0', $goodText),
        'floatBase64' => str_replace('"__F__"', '1.0', $json(['base64' => '__F__'] + $good)),
        'extra' => $json($good + ['more' => 1]),
        'kind' => $json(['kind' => 'saved'] + $good),
        'short' => $json(['base64' => substr($good['base64'], 4)] + $good),
        'badChar' => $json(['base64' => '*' . substr($good['base64'], 1)] + $good),
        'nonAscii' => $json(['base64' => 'ø' . substr($good['base64'], 1)] + $good),
        'padMiddle' => $json(['base64' => substr($good['base64'], 0, 2) . '=' . substr($good['base64'], 3)] + $good),
        'nan' => str_replace('"__N__"', 'NaN', $json(['v' => '__N__'] + $good)),
        'notJson' => '{' . $goodText,
    ];
    foreach ($packets as $name => $text) {
        file_put_contents($join($root, 'packets', $name . '.json'), $text);
    }
    file_put_contents($join($root, 'packets', 'bom.json'), "\xef\xbb\xbf" . $goodText);
    $utf16 = '';
    foreach (unpack('C*', $goodText) as $byte) {
        $utf16 .= chr($byte) . "\x00";
    }
    file_put_contents($join($root, 'packets', 'utf16.json'), "\xff\xfe" . $utf16);
    file_put_contents($join($root, 'packets', 'big.json'), str_repeat(' ', 40000) . $goodText);
};

/** Every request, as JSON text, with paths under root, in the Node edition's order. */
$requests = static function (string $root) use ($content, $offerFor, $json, $join): array {
    $p = static fn (string ...$parts): string => $join($root, ...$parts);
    $req = static fn (string $kind, string $name, mixed $args): string => $json(['aamio_addon' => 2, 'kind' => $kind, 'name' => $name, 'arguments' => $args]);
    $command = static fn (string $name, mixed $args): string => $req('command', $name, $args);
    $good = $offerFor('rapport.txt', $content);
    $none = new \stdClass();
    $list = [
        ['probe', $json(['aamio_addon' => 2, 'kind' => 'probe'])],
        ['probe 2.0', '{"aamio_addon": 2.0, "kind": "probe"}'],
        ['contract 1', $json(['aamio_addon' => 1, 'kind' => 'probe'])],
        ['contract true', $json(['aamio_addon' => true, 'kind' => 'probe'])],
        ['contract text', $json(['aamio_addon' => '2', 'kind' => 'probe'])],
        ['no request', 'null'],
        ['a list', '[]'],
        ['unknown kind', $json(['aamio_addon' => 2, 'kind' => 'event', 'name' => 'offer', 'arguments' => $none])],
        ['another tool', $req('tool', 'aamio_addon_files_offer', $none)],
        ['unknown command', $command('delete', $none)],
        ['no arguments', $json(['aamio_addon' => 2, 'kind' => 'command', 'name' => 'offer'])],
        ['arguments a list', $command('offer', [])],
        ['offer', $command('offer', ['path' => $p('in', 'rapport.txt')])],
        ['offer empty', $command('offer', ['path' => $p('in', 'tom.txt')])],
        ['offer 16384', $command('offer', ['path' => $p('in', 'full.bin')])],
        ['offer 16385', $command('offer', ['path' => $p('in', 'over.bin')])],
        ['offer a folder', $command('offer', ['path' => $p('in')])],
        ['offer missing', $command('offer', ['path' => $p('in', 'borte.txt')])],
        ['offer path number', $command('offer', ['path' => 5])],
        ['offer no path', $command('offer', $none)],
        ['offer unicode name', $command('offer', ['path' => $p('in', 'Øvelse 1.txt')])],
    ];
    foreach (['CON.txt', 'con .txt', 'Nul .tar.gz', 'lpt9', 'COM¹.txt', '.skjult', 'x.', 'x ', 'a+b.txt', 'a😀.txt', str_repeat('a', 97), '日本語.txt', str_repeat('ø', 91)] as $name) {
        $list[] = ['offer name ' . $name, $command('offer', ['path' => $p('in', $name)])];
    }
    $offer = static fn (array $o): string => $json($o);
    $withoutSha = $good;
    unset($withoutSha['sha256']);
    $bad = [
        'v 1.0' => str_replace('"v":1', '"v":1.0', $offer($good)),
        'size 1e2' => str_replace('"__S__"', '1e2', $offer(['size' => '__S__'] + $good)),
        'size NaN' => str_replace('"__S__"', 'NaN', $offer(['size' => '__S__'] + $good)),
        'size -1' => $offer(['size' => -1] + $good),
        'size 16385' => $offer(['size' => 16385] + $good),
        'extra key' => $offer($good + ['more' => 1]),
        'no sha256' => $offer($withoutSha),
        'id upper' => $offer(['id' => strtoupper(ID)] + $good),
        'sha short' => $offer(['sha256' => 'ab'] + $good),
        'kind data' => $offer(['kind' => 'data'] + $good),
        'v true' => $offer(['v' => true] + $good),
        'name CON' => $offer(['name' => 'CON'] + $good),
        'name number' => $offer(['name' => 7] + $good),
        'not json' => '{',
        'a number' => '7',
        'duplicate' => str_replace('"v":1', '"v":2,"v":1', $offer($good)),
    ];
    $list[] = ['inspect', $command('inspect', ['offer' => $offer($good)])];
    $list[] = ['tool inspect', $req('tool', 'aamio_addon_files_inspect', ['offer' => $offer($good)])];
    $list[] = ['inspect offer number', $command('inspect', ['offer' => 5])];
    foreach ($bad as $label => $text) {
        $list[] = ['inspect ' . $label, $command('inspect', ['offer' => $text])];
    }
    $list[] = ['pack', $command('pack', ['path' => $p('in', 'rapport.txt'), 'offer' => $offer($good)])];
    $list[] = ['pack changed', $command('pack', ['path' => $p('in', 'tom.txt'), 'offer' => $offer($good)])];
    $list[] = ['pack bad offer', $command('pack', ['path' => $p('in', 'rapport.txt'), 'offer' => $bad['v 1.0']])];
    $list[] = ['pack no path', $command('pack', ['offer' => $offer($good)])];
    $save = static fn (string $packet, mixed $directory, ?array $o = null): string => $command('save', ['offer' => $offer($o ?? $good), 'packet' => $p('packets', $packet . '.json'), 'directory' => $directory]);
    $list[] = ['save', $save('good', $p('out'))];
    $list[] = ['save again same', $save('good', $p('out'))];
    $list[] = ['save taken same', $save('good', $p('taken'))];
    $list[] = ['save taken other', $save('good', $p('taken'), $offerFor('annen.txt', $content))];
    $list[] = ['save over a big file', $save('good', $p('taken'), $offerFor('stor.bin', $content))];
    foreach (['floatV', 'floatBase64', 'extra', 'kind', 'short', 'badChar', 'nonAscii', 'padMiddle', 'nan', 'notJson', 'big'] as $packet) {
        $list[] = ['save ' . $packet, $save($packet, $p('out'), $offerFor('ny.txt', $content))];
    }
    $list[] = ['save bom', $save('bom', $p('out'), $offerFor('bom.txt', $content))];
    $list[] = ['save utf16', $save('utf16', $p('out'), $offerFor('utf16.txt', $content))];
    $list[] = ['save missing folder', $save('good', $p('borte'), $offerFor('x.txt', $content))];
    $list[] = ['save folder a file', $save('good', $p('in', 'rapport.txt'), $offerFor('x.txt', $content))];
    $list[] = ['save folder number and a bad packet', $command('save', ['offer' => $offer($good), 'packet' => $p('packets', 'kind.json'), 'directory' => 5])];
    $list[] = ['save folder number', $command('save', ['offer' => $offer($good), 'packet' => $p('packets', 'good.json'), 'directory' => 5])];
    $list[] = ['save missing packet', $command('save', ['offer' => $offer($good), 'packet' => $p('packets', 'borte.json'), 'directory' => $p('out')])];

    return $list;
};

/** An answer with what cannot be the same on two machines taken out: a new offer's id, the side's own folder, and the system's words for a failed path. */
$comparable = static function (mixed $answer, string $root): mixed {
    $text = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $escaped = substr(json_encode($root, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);
    $text = str_replace('\\\\', '/', str_replace($escaped, '<root>', (string) $text));
    $value = json_decode($text, true);
    if (is_array($value['result'] ?? null) && ($value['result']['kind'] ?? null) === 'offer' && preg_match('/\A[0-9a-f]{32}\z/', (string) ($value['result']['id'] ?? '')) === 1) {
        $value['result']['id'] = '<new id>';
    }
    if (($value['result']['reason'] ?? null) === 'file_io') {
        $value['result']['fix'] = '<system words>';
    }

    return $value;
};

/** Python with this code and this standard input: what it printed, as JSON. */
$runPython = static function (string $code, string $input) use ($python, $source): mixed {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-parity-run-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    file_put_contents($dir . '/in.json', $input);
    $process = proc_open([$python, '-I', '-B', '-X', 'utf8', '-c', $code, $source],
        [0 => ['file', $dir . '/in.json', 'r'], 1 => ['file', $dir . '/out.json', 'w'], 2 => ['file', $dir . '/err.txt', 'w']], $pipes);
    $status = is_resource($process) ? proc_close($process) : -1;
    $out = (string) @file_get_contents($dir . '/out.json');
    $err = (string) @file_get_contents($dir . '/err.txt');
    foreach (['in.json', 'out.json', 'err.txt'] as $name) {
        @unlink($dir . '/' . $name);
    }
    @rmdir($dir);
    if ($status !== 0) {
        throw new \RuntimeException('Python ended with ' . $status . ': ' . $err);
    }

    return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
};

echo "files: the same answers as the Python edition\n";
$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-parity-' . bin2hex(random_bytes(4));
[$pySide, $phpSide] = [$base . DIRECTORY_SEPARATOR . 'py', $base . DIRECTORY_SEPARATOR . 'php'];
foreach ([$pySide, $phpSide] as $side) {
    mkdir($side, 0700, true);
    $files($side);
}
[$pyRoot, $phpRoot] = [(string) realpath($pySide), (string) realpath($phpSide)];
[$pyList, $phpList] = [$requests($pyRoot), $requests($phpRoot)];
$code = "import json, sys\nsys.path.insert(0, sys.argv[1])\nfrom aamio_files import process\n"
    . "texts = json.load(sys.stdin)\nout = []\nfor text in texts:\n    try:\n        request = json.loads(text)\n    except ValueError:\n        request = None\n"
    . "    out.append(process.handle(request))\nprint(json.dumps(out))\n";
$pyAnswers = $runPython($code, $json(array_column($pyList, 1)));
$phpAnswers = [];
foreach ($phpList as [, $text]) {
    try {
        $request = PyJson::parse($text);
    } catch (JsonError) {
        $request = null;
    }
    // Through the JSON an answer goes out as, so both are compared as they are read.
    $phpAnswers[] = json_decode(PyJson::ascii(Process::handle($request)), true);
}
$differ = [];
foreach ($phpList as $index => [$label]) {
    [$one, $other] = [$comparable($pyAnswers[$index] ?? null, $pyRoot), $comparable($phpAnswers[$index], $phpRoot)];
    if ($one !== $other) {
        $differ[] = $label . ":\n  python " . json_encode($one, JSON_UNESCAPED_UNICODE) . "\n  php    " . json_encode($other, JSON_UNESCAPED_UNICODE);
    }
}
$check($differ === [] && count($phpList) >= 80, 'this edition answers every request as aamio-python\'s process does (' . count($phpList) . ' requests)', implode("\n", $differ));
// What the PHP side saved is what the Python side saved.
$same = true;
foreach (['out', 'taken'] as $dir) {
    $pyNames = array_values(array_diff((array) scandir($pyRoot . DIRECTORY_SEPARATOR . $dir), ['.', '..']));
    $phpNames = array_values(array_diff((array) scandir($phpRoot . DIRECTORY_SEPARATOR . $dir), ['.', '..']));
    $same = $same && $pyNames === $phpNames;
    foreach ($pyNames as $name) {
        $same = $same && file_get_contents($pyRoot . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $name) === @file_get_contents($phpRoot . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $name);
    }
}
$check($same, 'and leaves the same files, byte for byte, where it saves');

$texts = ['name=rapport-*.txt', 'name=Rapport-?.txt,max-bytes=100', 'name=*.bin', 'name=a b.txt', 'name=*', 'name=?*', 'name=ø*.txt',
    'name=a.b.c', 'sha256=' . str_repeat('AB', 32), 'max-bytes=10', 'name=a,name=b', 'name=a/b', 'name=[a]', 'navn=a', 'name=', 'name',
    'name=a,max-bytes=16384', 'name=a,max-bytes=16385', 'name=a,max-bytes=00012', 'name=a,max-bytes=123456', 'name=a,max-bytes=-1', 'sha256=xyz',
    'name=' . str_repeat('a', 96), 'name=' . str_repeat('a', 97), 'name=日本*.txt', 'name=a😀'];
$offers = [];
foreach ([['rapport-2026.txt', 50], ['Rapport-3.txt', 100], ['Rapport-3.txt', 101], ['data.bin', 16384], ['a b.txt', 1], ['ø-liste.txt', 5], ['a.b.c', 0], ['abc', 7], ['日本語.txt', 9]] as [$name, $size]) {
    $offers[] = ['name' => $name, 'size' => $size, 'sha256' => str_repeat($name === 'abc' ? 'ab' : 'cd', 32)];
}
$phpSideRules = [];
foreach ($texts as $text) {
    try {
        $rule = AcceptRules::parseRule($text);
    } catch (\InvalidArgumentException $error) {
        $phpSideRules[] = ['error' => $error->getMessage()];
        continue;
    }
    $phpSideRules[] = ['rule' => $rule, 'decisions' => array_map(static fn (array $offer): array => AcceptRules::decide([$rule], $offer), $offers)];
}
$code = "import json, sys\nsys.path.insert(0, sys.argv[1])\nfrom aamio_files import accept_rules\n"
    . "texts, offers = json.load(sys.stdin)\nout = []\nfor text in texts:\n    try:\n        rule = accept_rules.parse_rule(text)\n    except ValueError as e:\n        out.append({'error': str(e)})\n        continue\n"
    . "    out.append({'rule': rule, 'decisions': [list(accept_rules.decide([rule], o)) for o in offers]})\nprint(json.dumps(out))\n";
$pyRules = $runPython($code, $json([$texts, $offers]));
$check(json_decode($json($phpSideRules), true) === $pyRules, "an owner's rules are read and decided as aamio-python's accept_rules reads and decides them (" . count($texts) . ' rules, ' . count($offers) . ' offers)');

$probe = $runPython("import json, sys\nsys.path.insert(0, sys.argv[1])\nfrom aamio_files import process\nprint(json.dumps(process.handle({'aamio_addon': 2, 'kind': 'probe'})))\n", 'null');
$check(($probe['result']['version'] ?? null) === Process::version(), 'the Python edition probed is the same version, ' . Process::version());

$remove = static function (string $dir) use (&$remove): void {
    foreach ((array) scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        is_dir($path) && !is_link($path) ? $remove($path) : @unlink($path);
    }
    @rmdir($dir);
};
$remove($base);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
