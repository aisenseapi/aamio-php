<?php

declare(strict_types=1);

/**
 * aamio guide verify, against testdata/guide_vectors.json and against servers of the test's own.
 *
 *   php tests/guide.php
 *
 * The file is made by tests/make_guide_vectors.py in aamio-python with signatures by OpenSSL, and every client is held to
 * it, so a guide one client verifies or refuses is verified or refused alike by the others. The rest is what a file of
 * cases cannot show: how a file is fetched, how a name is looked up, what is written beside the home, and what the command
 * prints.
 *
 * Nothing here asks aamio.at, another domain or Verifyum. The servers listen on this machine alone, and AAMIO_HOME, HOME
 * and USERPROFILE point into the test's own folder.
 */
require __DIR__ . '/guide-world.php';
require __DIR__ . '/guide-server.php';
require __DIR__ . '/guide-dns.php';

use Aamio\Codec;
use Aamio\DnsTxt;
use Aamio\Ed448;
use Aamio\Guide;
use Aamio\Http;
use Aamio\Runtime;
use Aamio\Shake256;

$checks = 0;
function checkGuide(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    ++$checks;
}

// What PHP says and nobody silenced: a check that warns has failed, whatever it answered.
$diagnostics = [];
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $text, string $file, int $line) use (&$diagnostics): bool {
    if ((error_reporting() & $level) !== 0) {
        $diagnostics[] = $text . ' (' . basename($file) . ':' . $line . ')';
    }

    return true;
});

function clearGuideFixture(string $dir): void
{
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            clearGuideFixture($path);
        } else {
            @unlink($path) || @rmdir($path);
        }
    }
    @rmdir($dir);
}

/** What a folder holds, with sizes, all the way down. */
function guideTree(string $dir): array
{
    $found = [];
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        $path = $dir . '/' . $name;
        $found[$name] = is_dir($path) ? guideTree($path) : filesize($path);
    }

    return $found;
}

/** Starts one run of the command, with a case in place of the network. */
function startGuide(string $root, array $words, string $case, array $more = []): array
{
    $env = array_filter(getenv(), static fn (string $name): bool => preg_match('/^(AAMIO_.*|GUIDE_CASE|.*_proxy)$/i', $name) !== 1, ARRAY_FILTER_USE_KEY);
    $env = $more + ['AAMIO_HOME' => $root . '/default-home', 'HOME' => $root . '/user', 'USERPROFILE' => $root . '/user', 'GUIDE_CASE' => $case] + $env;
    $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/guide-world.php', __DIR__ . '/../bin/aamio', ...$words],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $env);
    fclose($pipes[0]);

    return [$process, $pipes];
}

/** And ends it: the exit code, standard output and standard error. */
function endGuide(array $started): array
{
    [$process, $pipes] = $started;
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out, $err];
}

function guideCli(string $root, array $words, string $case = 'the guide, its signatures and its proof', array $more = []): array
{
    return endGuide(startGuide($root, $words, $case, $more));
}

// A proxy this machine goes through is not asked for what is on it.
putenv('NO_PROXY=127.0.0.1');
putenv('no_proxy=127.0.0.1');
$released = ['keys' => Guide::KEYS, 'newest' => Guide::NEWEST];
$vectors = GuideWorld::vectors();
$three = ['/llms.txt', '/llms.txt.jws', '/llms.txt.jws.verifyum.json'];
$more = ['https://aamio.at/llms-verify.md', 'https://aamio.at/api.md', 'https://aamio.at/llms-full.txt'];
$proofUrl = 'https://70123456789abcdefghjkmnpqr.verifyum.com/.well-known/verifyum.json';
$keysUrl = 'https://verifyum.com/.well-known/verifyum-service-keys.json';
$good = 'the guide, its signatures and its proof';
// As the lines are in the repository: a checkout on Windows may give each a carriage return, which no answer has.
$first = str_replace("\r\n", "\n", <<<'TEXT'
    Guide verified

      Revision      7
      Signatures    Ed448 (2/3)
      DNS           5/5 domains
      Verifyum      Finalized (+137s)
      Valid until   2028-02-19
    TEXT);
$root = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'aamio-guide-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($root, 0700);
$folder = static function (string $name) use ($root): string {
    mkdir($root . DIRECTORY_SEPARATOR . $name);

    return $root . DIRECTORY_SEPARATOR . $name;
};
/** A home of its own, which is not there. */
$home = static fn (string $name): string => $folder($name) . DIRECTORY_SEPARATOR . 'home';
$put = static fn (string $case): GuideWorld => new GuideWorld($vectors, GuideWorld::named($vectors, $case));
$notes = static fn (string $home): array => is_dir(Guide::folderOf($home)) ? array_values(array_diff(scandir(Guide::folderOf($home)), ['.', '..'])) : [];
$asks = static fn (GuideWorld $world): int => count(array_keys($world->asked, Guide::URL, true));
$servers = $owner = null;

try {
    echo "what this client stands on\n";
    // As the file is in the repository: a checkout on Windows may give each line a carriage return, which is not the file's.
    checkGuide(hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../testdata/guide_vectors.json'))) === 'a6293f3cebadac76ec9b3d5f02bc46773c00b009d80e814fc5b48573aa4f1138',
        'the cases are those of aamio-python, byte for byte');
    checkGuide($released === $vectors['released'], 'this client carries what was released');
    checkGuide(Guide::URL === 'https://aamio.at/llms.txt' && Guide::$override === null, 'and nothing stands in for the network until a test puts it there');

    echo "SHAKE256 and Ed448\n";
    checkGuide(bin2hex(Shake256::hash('', 32)) === '46b9dd2b0ba88d13233b3feb743eeb243fcd52ea62b81b82b50c27646ed5762f', 'SHAKE256 of nothing');
    checkGuide(bin2hex(Shake256::hash('abc', 32)) === '483366601360a8771c6863080cc4114d8db44530f8f1e1ee4f94ea37e78b5739', 'SHAKE256 of abc');
    // By Python's hashlib: the first 300 bytes for each length from 0 to 300, past the end of one block and of two.
    $long = '';
    for ($i = 0; $i <= 300; $i++) {
        $long .= Shake256::hash(str_repeat('a', $i), 300);
    }
    checkGuide(hash('sha256', $long) === '60934e928ede9bd21611ca7b0d7ad6494671c0aeb6ec02b00e294939372c200f', 'SHAKE256 at every length around a block');
    checkGuide(count($vectors['signatures']) === 33, 'all the signatures are there');
    foreach ($vectors['signatures'] as $row) {
        checkGuide(Ed448::verify((string) hex2bin($row['key']), (string) hex2bin($row['message']), (string) hex2bin($row['signature'])) === $row['valid'], 'signature: ' . $row['name']);
    }

    // p - 1, p, p + 1 and 2^448 - 1. A number has one way of being written, whatever a step before it left.
    $field = static fn (string $name, mixed $given): mixed => (new ReflectionMethod(Ed448::class, $name))->invoke(null, $given);
    [$ones, $most, $none] = [str_repeat('f', 56), str_repeat('f', 55), str_repeat('0', 56)];
    foreach ([[$most . 'e' . $most . 'e', $most . 'e' . $most . 'e'], [$most . 'e' . $ones, $none . $none], [$ones . $none, $none . substr($none, 1) . '1'], [$ones . $ones, substr($none, 1) . '1' . $none]] as [$given, $as]) {
        checkGuide($field('whole', $field('limbs', $given)) === $field('limbs', $as), 'a number past the field is what is left of it: ' . $given);
    }
    // A point has one way of being written as well. Nobody knows a signature by the points here, so the signatures above cannot show it.
    $point = static fn (int $y, int $last = 0, bool $past = false): ?array => $field('point', strrev(hex2bin($past ? $ones . sprintf('%056x', $y - 1) : sprintf('%0112x', $y))) . chr($last));
    $others = array_values(array_filter(range(2, 12), static fn (int $y): bool => $point($y) !== null && !$field('small', $point($y))));
    checkGuide(count($others) > 3, 'some small numbers are the y of a point');
    foreach ($others as $y) {
        checkGuide($point($y, 0x80) !== null && $point($y, 0x80) !== $point($y) && $point($y, 0, true) === null && $point($y, 0x80, true) === null, 'y past the field is none: p + ' . $y);
    }
    for ($bit = 0; $bit < 7; $bit++) {
        checkGuide($point($others[0], 1 << $bit) === null, 'the last byte has the sign and nothing else: ' . $bit);
    }
    checkGuide($point(1) !== null && $point(1, 0x80) === null, 'and nothing has no sign');

    echo "every case ends as it has to\n";
    checkGuide(array_count_values(array_column($vectors['cases'], 'status')) === ['verified' => 25, 'invalid' => 109, 'expired' => 2, 'unavailable' => 20], 'all the cases are there');
    foreach ($vectors['cases'] as $i => $case) {
        $at = $home('case-' . $i);
        $world = new GuideWorld($vectors, $case);
        if (isset($case['known'])) {
            GuideWorld::remembered($at, $case['known']);
        }
        $answer = Guide::verify($at, $case['all'] ?? false);
        $said = $case['name'] . ': ' . Guide::json($answer);
        checkGuide([$answer['status'], $answer['error_code'] ?? null] === [$case['status'], $case['error_code'] ?? null], $said);
        checkGuide($answer['status'] === 'verified' ? !isset($answer['error']) && !isset($answer['fix']) : !str_ends_with($answer['error'], '.') && str_ends_with($answer['fix'], '.'), $said);
        checkGuide(!isset($case['matching']) || $answer['dns']['matching'] === $case['matching'], $said);
        checkGuide(!isset($case['expect_files']) || array_column($answer['files'], 'status') === array_values($case['expect_files']) && array_keys($answer['files']) === array_keys($case['expect_files']), $said);
        checkGuide(isset($answer['files']) === ($case['status'] === 'verified' || in_array($case['error_code'], ['file_changed', 'file_unavailable', 'files_unclear'], true)), $said);
        // Only what was wrong is looked at twice: what could not be had is not, and neither is a guide that has run out.
        checkGuide($asks($world) === ($case['status'] === 'invalid' ? 2 : 1), $said);
        checkGuide(($case['all'] ?? false) || array_intersect($world->asked, $more) === [], 'no more is fetched than was asked for: ' . $said);
        checkGuide(!file_exists($at), 'no home is made: ' . $said);
        $whole = isset($answer['files']) || ($answer['error_code'] ?? null) === 'guide_conflict' ? [$answer['revision'] . '-' . $answer['package_id']] : [];
        $kept = array_values(array_unique([...$case['known'] ?? [], ...$whole]));
        sort($kept);
        checkGuide($notes($at) === $kept, 'nothing but a verified guide is remembered: ' . $said);
    }

    echo "the answer and the words for it\n";
    $at = $home('words');
    $put('with the three files it names');
    $answer = Guide::verify($at, true);
    checkGuide(array_keys($answer) === ['status', 'revision', 'issued_at', 'valid_until', 'signatures', 'dns', 'verifyum', 'package_id', 'history', 'files'], 'the fields in their order');
    checkGuide($answer['signatures'] === ['algorithm' => 'Ed448', 'valid' => 2, 'keys' => 3, 'by' => ['k1', 'k2']], 'the signatures');
    checkGuide($answer['dns'] === ['matching' => 5, 'needed' => 3, 'domains' => ['aamio.at' => 'match', 'aamio.no' => 'match', 'aamio.pl' => 'match', 'aamio.org' => 'match', 'aamio.la' => 'match']], 'the domains');
    checkGuide($answer['verifyum'] === ['status' => 'finalized', 'proof' => 'https://70123456789abcdefghjkmnpqr.verifyum.com/', 'block_time' => '2027-01-15T08:02:17Z', 'seconds' => 137], 'the proof');
    checkGuide([$answer['issued_at'], $answer['valid_until']] === ['2027-01-15T08:00:00Z', '2028-02-19T08:00:00Z'], 'the times');
    checkGuide($answer['history'] === ['first' => true, 'saved' => true, 'folder' => $at . '-guide'], 'the history');
    checkGuide(array_keys($answer['files']) === [...$three, '/llms-verify.md', '/api.md', '/llms-full.txt'], 'the files');
    foreach ($answer['files'] as $path => $file) {
        checkGuide($file === ['status' => 'verified', 'sha256' => hash('sha256', $vectors['files']['https://aamio.at' . $path])], 'the sum of ' . $path);
    }
    checkGuide(Guide::told($answer) === $first . "\n  Files         6/6 verified", 'the lines for a person');
    checkGuide(Guide::told($answer, true) === "\u{2713} " . $first . "\n  Files         6/6 verified", 'and with a mark for a terminal');
    checkGuide(Guide::json(['a' => "/\u{2028}\xff"]) === "{\"a\":\"/\u{2028}\u{fffd}\"}", 'JSON has every sign as it is, and one that is not UTF-8 replaced');
    $again = Guide::verify($at);
    checkGuide($again['history']['first'] === false && Guide::told($again) === $first, 'a second check is not the first, and without all the files are not counted');

    foreach (['the text a byte longer' => 'Guide not verified', 'long after' => 'Guide expired', 'not there: /llms.txt' => 'Guide could not be checked'] as $case => $head) {
        $put($case);
        $answer = Guide::verify($root . '/told');
        checkGuide(Guide::told($answer, true) === "\u{2717} $head\n\n  " . strtoupper($answer['error'][0]) . substr($answer['error'], 1) . ".\n  " . $answer['fix'], 'three lines for ' . $case);
    }
    $put('a file it names, changed');
    checkGuide(Guide::told(Guide::verify($root . '/told', true)) === str_replace('Guide verified', 'Not every file verified', $first)
        . "\n  Files         5/6 verified\n\n  Not the file the guide names: https://aamio.at/api.md.\n  The guide itself is verified. Do not follow a file that is not.", 'a file that fails is told under what was verified');
    $put('one changed and one not there');
    $answer = Guide::verify($root . '/told', true);
    checkGuide($answer['error'] === 'not the file the guide names: https://aamio.at/llms-full.txt, and could not be fetched: https://aamio.at/api.md (HTTP 404)', 'both kinds of trouble with the files are told');
    checkGuide([$answer['files']['/api.md'], $answer['files']['/llms-full.txt']] === [['status' => 'unavailable', 'sha256' => hash('sha256', $vectors['files'][$more[1]])], ['status' => 'invalid', 'sha256' => hash('sha256', $vectors['files'][$more[2]])]],
        'with the sum that each of them has to have');
    $put('two domains, two with none and one with other keys');
    $answer = Guide::verify($root . '/told');
    checkGuide($answer['dns']['domains'] === ['aamio.at' => 'match', 'aamio.no' => 'none', 'aamio.pl' => 'differs', 'aamio.org' => 'match', 'aamio.la' => 'none']
        && str_ends_with($answer['error'], '. No record came from aamio.no, aamio.la') && !str_contains($answer['fix'], 'Do not follow'), 'which domains were quiet is said');
    $put('two domains, and three that do not answer');
    checkGuide(Guide::verify($root . '/told')['dns']['domains']['aamio.la'] === 'unanswered', 'and which gave no answer');

    echo "the second look\n";
    $at = $home('second');
    $world = $put('a file it names, changed');
    $answer = Guide::verify($at, true);
    checkGuide($asks($world) === 2 && [$answer['error_code'], $answer['history']['first'], $answer['history']['saved']] === ['file_changed', true, true], "a second look does not take the first one's note for an older check");
    checkGuide(Guide::verify($at, true)['history']['first'] === false, 'and the next check is not the first');
    $world = $put('the text a byte longer');
    Guide::$override['fetch'] = static function (string $url, int $most) use ($world, $vectors, $three): string {
        $data = $world->fetch($url, $most);
        if (str_ends_with($url, $three[2])) {
            $world->files = $vectors['files'];
        }

        return $data;
    };
    $answer = Guide::verify($home('between'));
    checkGuide($answer['status'] === 'verified' && $asks($world) === 2 && !isset($answer['error_code']), 'a guide put out between two of its files is fetched again');
    $world = $put('a file it names, changed');
    Guide::$override['fetch'] = static function (string $url, int $most) use ($world, $asks): string {
        if ($url === Guide::URL && $asks($world) === 1) {
            $world->files[$url] = null;
        }

        return $world->fetch($url, $most);
    };
    $answer = Guide::verify($home('gone'), true);
    checkGuide([array_keys($answer), $answer['error_code']] === [['status', 'error', 'error_code', 'fix'], 'guide_unavailable'], 'the second look says nothing of what the first one found: ' . Guide::json($answer));

    echo "what is asked of whom\n";
    $world = $put($good);
    Guide::verify($home('asked'));
    $domains = ['aamio.at', 'aamio.no', 'aamio.pl', 'aamio.org', 'aamio.la'];
    $named = array_merge(...array_map(static fn (string $domain): array => array_map(static fn (string $label): string => $label . '_aamio-sign.' . $domain, ['', 'k1.', 'k2.', 'k3.']), $domains));
    checkGuide(count($named) === 20 && array_diff($named, $world->asked) === [] && array_values(array_diff($world->asked, $named)) === [...array_map(static fn (string $path): string => 'https://aamio.at' . $path, $three), $proofUrl, $keysUrl],
        'the files, the names and the proof, each once: ' . implode(' ', $world->asked));
    $world = $put('two domains, and three with other keys');
    $world->files[$proofUrl] = null;
    $answer = Guide::verify($home('both'));
    checkGuide($answer['error_code'] === 'dns_mismatch' && array_intersect($world->asked, [$proofUrl, $keysUrl]) === [], 'the domains come before the proof, and Verifyum is not asked when they decide');

    echo "what is remembered\n";
    $at = $home('newer');
    $put($good);
    $answer = Guide::verify($at);
    $note = (string) file_get_contents($at . '-guide/7-' . $answer['package_id']);
    checkGuide(preg_match('/^\{"revision":7,"package_id":"' . $answer['package_id'] . '","shake256":"([0-9a-f]{64})","verified_at":"2027-01-15T09:00:00Z"\}\n\z/', $note, $noted) === 1
        && $noted[1] === bin2hex(Shake256::hash($vectors['files'][Guide::URL], 32)), 'the note says which guide and when');
    checkGuide(PHP_OS_FAMILY === 'Windows' || [fileperms($at . '-guide') & 0777, fileperms($at . '-guide/7-' . $answer['package_id']) & 0111] === [0700, 0], 'and is for this user alone');
    GuideWorld::remembered($at, ['8-' . str_repeat('c', 64)]);
    $older = Guide::verify($at);
    checkGuide($older['error_code'] === 'guide_older' && $older['error'] === 'aamio.at serves revision 7, and revision 8 is known here already', 'a newer guide refuses the older one from then on');
    checkGuide(Guide::verify($home('other'))['status'] === 'verified', 'another home has a memory of its own');
    $put($good);
    Guide::$override['clock'] = static fn (): int => $vectors['clock'] + 3600;
    checkGuide(Guide::verify($later = $home('later'))['status'] === 'verified' && file_get_contents($later . '-guide/7-' . $answer['package_id']) !== $note, 'an hour later a note says so');
    copy($at . '-guide/7-' . $answer['package_id'], $later . '-guide/7-' . $answer['package_id']);
    checkGuide(Guide::verify($later)['history']['saved'] && file_get_contents($later . '-guide/7-' . $answer['package_id']) === $note, 'and the note of an earlier check stays as it was');
    $at = $home('torn');
    GuideWorld::remembered($at, ['7-' . str_repeat('a', 64), 'something else', '07-' . str_repeat('b', 64), '9-' . str_repeat('b', 63), '9-' . str_repeat('b', 64) . '.txt']);
    checkGuide([Guide::verify($at)['error_code'], Guide::verify($at)['error_code'], count($notes($at))] === ['guide_conflict', 'guide_conflict', 6], 'a conflict is remembered after one of the two is gone, and other names count for nothing');

    // Another check from the same home makes the folder between this one's look into it and its question whether it is there.
    $meanwhile = static function (array $names) use (&$looks, $put, $good): void {
        $put($good);
        $looks = 0;
        Guide::$override['list'] = static function (string $folder) use (&$looks, $names): array|false {
            $found = scandir($folder);
            if (++$looks === 1) {
                mkdir($folder, 0700);
                array_map(static fn (string $name): bool => touch($folder . '/' . $name), $names);
            }

            return $found;
        };
    };
    $meanwhile([]);
    $answer = Guide::verify($at = $home('meanwhile'));
    checkGuide([$answer['status'], $answer['history']['first'] ?? null, $answer['history']['saved'] ?? null, $looks, count($notes($at))] === ['verified', true, true, 2, 1],
        'a folder that another check makes meanwhile is looked into again, and is no folder that cannot be read: ' . Guide::json($answer));
    $meanwhile(['9-' . str_repeat('b', 64)]);
    $answer = Guide::verify($home('meanwhile-newer'));
    checkGuide([$answer['error'] ?? null, $looks] === ['aamio.at serves revision 7, and revision 9 is known here already', 3], 'and what that check noted counts: ' . Guide::json($answer));

    echo "a memory that cannot be used\n";
    $at = $home('unread');
    file_put_contents($at . '-guide', 'a file where the folder goes');
    $world = $put($good);
    $answer = Guide::verify($at);
    checkGuide([$answer['status'], $answer['error_code'], $world->asked] === ['unavailable', 'history_unreadable', []] && str_contains($answer['error'], $at . '-guide') && preg_match('/ \([A-Z][A-Za-z0-9 ]+\)$/', $answer['error']) === 1,
        'one that cannot be read verifies nothing, and nothing is asked of the network for it: ' . $answer['error']);
    checkGuide(file_get_contents($at . '-guide') === 'a file where the folder goes', 'and it is left as it is');
    if (PHP_OS_FAMILY === 'Windows') {
        // A drive that is not there. Asking for one after another could wait for a network drive that is away.
        for ($letter = 'Z'; file_exists($letter . ':\\'); $letter = chr(ord($letter) - 1)) {
        }
        $at = $letter . ':\\home';
    } else {
        $at = $home('nowhere');
        symlink($root . '/gone/further', $at . '-guide');
    }
    $answer = Guide::verify($at);
    checkGuide([$answer['status'], $answer['history']['first'], $answer['history']['saved']] === ['verified', true, false] && preg_match('/^[A-Z][A-Za-z0-9 ]+$/', $answer['history']['error']) === 1, 'one that cannot be written is said: ' . Guide::json($answer));
    checkGuide(Guide::told($answer) === $first . "\n\n  " . $at . '-guide could not be written (' . $answer['history']['error'] . '), so the next check cannot tell an older guide from this one.', 'and in the lines as well');

    echo "the folder beside the home\n";
    $slash = DIRECTORY_SEPARATOR;
    $before = getcwd();
    chdir($folder('a place'));
    $here = (string) getcwd();
    foreach (['home' => $here . $slash . 'home', './home/' => $here . $slash . 'home', 'x/../home//' => $here . $slash . 'home', 'my home/.aamio' => $here . $slash . 'my home' . $slash . '.aamio',
        '' => $here, '..' => dirname($here), $here . '/home/' => $here . $slash . 'home', $here . '/./x/../home/.' => $here . $slash . 'home', '/tmp/demo' => (PHP_OS_FAMILY === 'Windows' ? substr($here, 0, 2) . '\\tmp\\demo' : '/tmp/demo')] as $given => $full) {
        checkGuide(Guide::folderOf((string) $given) === $full . '-guide', 'the folder beside ' . $given . ' is ' . Guide::folderOf((string) $given));
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $letter = $here[0] === 'C' ? 'D' : 'C';
        foreach (['C:/a b\\home/' => 'C:\\a b\\home', $letter . ':home' => $letter . ':\\home', $here[0] . ':home' => $here . '\\home', '\\\\server\\share\\x\\..\\home' => '\\\\server\\share\\home', '//server/share/home' => '\\\\server\\share\\home'] as $given => $full) {
            checkGuide(Guide::folderOf($given) === $full . '-guide', 'the folder beside ' . $given . ' is ' . Guide::folderOf($given));
        }
    }
    chdir($before);
    putenv('AAMIO_HOME=' . $home('named') . '/');
    checkGuide([Guide::verify()['history']['folder'], Guide::verify('')['history']['folder']] === array_fill(0, 2, $root . $slash . 'named' . $slash . 'home-guide'), 'without a home it is the one of the command line');
    putenv('AAMIO_HOME');

    echo "a machine or an answer that is not as usual\n";
    $put($good);
    Guide::$override['wide'] = false;
    $answer = Guide::verify($home('narrow'));
    checkGuide([$answer['status'], $answer['error_code'], array_keys($answer)] === ['unavailable', 'no_ed448', ['status', 'error', 'error_code', 'fix']] && $notes($root . '/narrow/home') === [], 'a PHP that counts in 32 bits verifies nothing');
    // The name of Verifyum's key stands in two places, and no shared case has it as a number. One number is the same however
    // it is written, as it is to aamio-python and to aamio for Node, and a text is no number.
    $folder('called');
    $called = static function (string $inProof, string $inList) use ($vectors, $proofUrl, $keysUrl, $put, $good, $root): string {
        $world = $put($good);
        $world->files[$proofUrl] = str_replace('"key_id":"test-1"', '"key_id":' . $inProof, $vectors['files'][$proofUrl], $one);
        $world->files[$keysUrl] = str_replace('"key_id":"test-1"', '"key_id":' . $inList, $vectors['files'][$keysUrl], $other);
        $answer = Guide::verify($root . '/called/home');

        return [$one, $other] === [1, 1] ? $answer['error_code'] ?? $answer['status'] : 'the name is not there once';
    };
    foreach ([['7', '7'], ['7', '7.0'], ['7.0', '7'], ['1e0', '1'], ['70e-1', '7'], ['-0.0', '0'], ['7.5', '7.5']] as [$inProof, $inList]) {
        checkGuide($called($inProof, $inList) === 'verified', 'a key called ' . $inProof . ' in the proof and ' . $inList . ' in the list is the same key');
    }
    foreach ([['7', '8'], ['7', '7.5'], ['"7"', '7'], ['7', '"7"']] as [$inProof, $inList]) {
        checkGuide($called($inProof, $inList) === 'proof_invalid', 'and one called ' . $inProof . ' and ' . $inList . ' is not');
    }
    // A proof signed by a key of the test's own, with signs in it that JSON writers treat differently.
    $plain = json_decode($vectors['files'][$proofUrl], true);
    unset($plain['service_signature']);
    $pair = sodium_crypto_sign_seed_keypair(str_repeat("\7", 32));
    $written = static function (array $fields) use (&$written): string {
        ksort($fields);

        return '{' . implode(',', array_map(static fn (string $name, mixed $value): string => '"' . $name . '":' . (is_array($value) ? $written($value) : (is_int($value) ? $value : '"' . $value . '"')), array_keys($fields), $fields)) . '}';
    };
    $signedAs = static function (string $canonical, string $served) use ($vectors, $pair, $proofUrl, $keysUrl, $put, $good): array {
        $world = $put($good);
        $by = ['value' => Codec::b64url(sodium_crypto_sign_detached($canonical, sodium_crypto_sign_secretkey($pair))), 'algorithm' => 'ed25519', 'key_id' => 'test'];
        $world->files[$proofUrl] = substr($served, 0, -1) . ',"service_signature":' . json_encode($by) . '}';
        $world->files[$keysUrl] = json_encode(['keys' => [['key_id' => 'other'], 'odd', ['key_id' => 'test', 'network' => 'mainnet-beta', 'algorithm' => 'ed25519', 'status' => 'active', 'public_key' => Codec::b64url(sodium_crypto_sign_publickey($pair))]]]);

        return Guide::verify($GLOBALS['root'] . '/proofs/home');
    };
    $folder('proofs');
    checkGuide($signedAs($written($plain), json_encode($plain))['status'] === 'verified', "a proof signed by the test's own key");
    $odd = ['submitted_at' => "a/b <\u{2028}\u{2029}\u{e5}\u{1f600}\x7f> \1\t\n\"\\"] + $plain;
    $canonical = $written(['submitted_at' => "a/b <\u{2028}\u{2029}\u{e5}\u{1f600}\x7f> \\u0001\\t\\n\\\"\\\\"] + $plain);
    checkGuide($signedAs($canonical, json_encode($odd))['status'] === 'verified', 'the signed form has every sign as it is, whatever way it came');
    checkGuide($signedAs($canonical, json_encode($odd, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))['status'] === 'verified', 'and in another layout');
    $served = json_encode($plain);
    checkGuide($signedAs($written($plain), str_replace('"version":2', '"version":2.0', $served))['status'] === 'verified', '2.0 is 2');
    checkGuide($signedAs($written($plain), '{"version":1,' . substr($served, 1))['status'] === 'verified', 'of a field given twice the last counts, as in aamio-python and aamio for Node');
    checkGuide($signedAs($written($plain), substr($served, 0, -1) . ',"version":1}')['error_code'] === 'proof_invalid', 'and so a wrong one after the right one is refused');
    foreach (['[]', '{}', 'true', 'null', '1e400', '9007199254740992', '-9007199254740992', '92233720368547758080', '0.5'] as $value) {
        $answer = $signedAs($written($plain), (string) preg_replace('/"slot":[0-9]+/', '"slot":' . $value, $served));
        checkGuide([$answer['error_code'], $answer['error']] === ['proof_invalid', 'the proof at Verifyum is not a finalized one for these signatures'], $value . ' where a number goes is refused');
    }
    foreach (['-9007199254740991' => '-9007199254740991', '-0' => '0', '-0.0' => '0', '12e2' => '1200'] as $value => $as) {
        $answer = $signedAs((string) preg_replace('/"slot":[0-9]+/', '"slot":' . $as, $written($plain)), (string) preg_replace('/"slot":[0-9]+/', '"slot":' . $value, $served));
        checkGuide($answer['status'] === 'verified', $value . ' is written ' . $as . ' where the signature is checked');
    }
    foreach (['{}', '[]', '""', '{"0":"x"}'] as $value) {
        $answer = $signedAs($written($plain), (string) preg_replace('/"anchor":\{.*?\}/', '"anchor":' . $value, $served));
        checkGuide($answer['error_code'] === 'proof_invalid', 'an anchor that is ' . $value . ' is refused');
    }

    // Half a character, \ud800 to \udfff by itself, is JSON to the other clients and no text PHP's own reader takes. Nobody
    // has signed one, whatever stands in its place, and where nobody looks it is no matter: the answers are theirs.
    $halved = static fn (string $half): string => str_replace('"submitted_at":"', '"submitted_at":"' . $half, $served);
    $with = static fn (string $sign): string => $written(['submitted_at' => $sign . $plain['submitted_at']] + $plain);
    foreach (['\ud800', '\udc00', '\udc00\ud800', '\uD83D'] as $half) {
        $answer = $signedAs($written($plain), $halved($half));
        checkGuide([$answer['error_code'], $answer['error']] === ['proof_invalid', 'the proof is not signed by a key Verifyum names'], 'half a character is in no text that was signed: ' . $half);
    }
    checkGuide($signedAs($with("\u{fffd}"), $halved('\ud800'))['error_code'] === 'proof_invalid', 'nor does it stand for the sign that is put where a character is missing');
    checkGuide($signedAs($with("\u{f0000}"), $halved('\ud800'))['error_code'] === 'proof_invalid', 'nor for the sign it has here');
    checkGuide($signedAs($with("\u{f0000}"), $halved("\u{f0000}"))['status'] === 'verified' && $signedAs($with("\u{1f600}"), $halved('\ud83d\ude00'))['status'] === 'verified',
        'that sign is a sign like any other where it was signed, and two halves that belong together are one character');
    $told = static function (array ...$changes) use ($put, $good, $root): string {
        $world = $put($good);
        foreach ($changes as [$url, $was, $is]) {
            $world->files[$url] = str_replace($was, $is, $world->files[$url], $count);
            if ($count !== 1) {
                return 'not there once: ' . $was;
            }
        }
        $answer = Guide::verify($root . '/proofs/home');

        return $answer['error_code'] ?? $answer['status'];
    };
    checkGuide([$told([$keysUrl, '{"schema"', '{"n":"\ud800","schema"']), $told([$keysUrl, '{"schema"', '{"\ud800":1,"schema"']), $told([$proofUrl, '"service_signature":{', '"service_signature":{"n":"\ud800",'])] === array_fill(0, 3, 'verified'),
        'where nobody looks, half a character is no matter');
    $name = '"key_id":"test-1"';
    checkGuide([$told([$proofUrl, $name, '"key_id":"\ud800"'], [$keysUrl, $name, '"key_id":"\ud800"']), $told([$proofUrl, $name, '"key_id":"\ud800"'], [$keysUrl, $name, '"key_id":"\ud801"'])] === ['verified', 'proof_invalid'],
        "the same half in both places is one name for Verifyum's key, and two halves are two names");

    echo "how a file is fetched\n";
    [$servers, $web, $names, $one, $tls] = GuideServer::start($root . '/servers');
    $fetched = static function (string $url, int $most, float $seconds = 5) {
        try {
            return Guide::fetch($url, $most, $seconds);
        } catch (RuntimeException $error) {
            return $error;
        }
    };
    foreach (GuideServer::files() as $name => [, $said]) {
        $got = $fetched("http://$web/$name", 10);
        $whole = ['whole' => "he\r\nj", 'chunks' => "hej\r\n", 'after-another' => 'hej'][$name] ?? null;
        checkGuide($said === null ? $got === $whole : $got instanceof RuntimeException && $got->getMessage() === $said, $name . ': ' . ($got instanceof RuntimeException ? $got->getMessage() : $got));
    }
    checkGuide($fetched("http://$web/whole", 5) === "he\r\nj" && $fetched("http://$web/whole", 4)->getMessage() === 'more than 4 bytes', 'the limit is the last byte that is taken');
    foreach (GuideServer::endless() as $name => [, , $seconds, $said]) {
        $began = hrtime(true);
        checkGuide($fetched("http://$web/$name", 10000, $seconds)->getMessage() === $said && hrtime(true) - $began < 6e9, 'a server that never ends is left: ' . $name);
    }
    // What the servers were asked, where a field is this.
    $asked = static fn (string $field, string $is): array => array_values(array_filter(array_map(static fn (string $line): array => json_decode($line, true), file($root . '/servers/asked')),
        static fn (array $row): bool => ($row[$field] ?? null) === $is));
    if ($tls !== null) {
        $got = $fetched("https://$tls/whole", 10);
        checkGuide($got instanceof RuntimeException && $got->getMessage() === curl_strerror(CURLE_SSL_CACERT) && $asked('how', 'tls') === [], 'a server nobody vouches for is not believed, and is asked for nothing');
        $handle = curl_init("https://$tls/whole");
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_TIMEOUT => 10]);
        checkGuide(curl_exec($handle) === "he\r\nj" && count($asked('how', 'tls')) === 1, 'and it has the file for one that does not look: ' . curl_error($handle));
    }
    $free = stream_socket_server('tcp://127.0.0.1:0');
    $nobody = (string) stream_socket_get_name($free, false);
    fclose($free);
    // Windows takes two seconds to say that nobody is there, and more on a busy machine: this is given the time a guide has.
    $got = $fetched("http://$nobody/llms.txt", 10, 30);
    checkGuide($got->getMessage() === curl_strerror(CURLE_COULDNT_CONNECT), 'nobody there is said in a few words, and without the address: ' . $got->getMessage());
    $heads = array_column($asked('how', 'web'), 'head');
    checkGuide(count(array_filter($heads, static fn (string $head): bool => str_starts_with($head, "GET /whole HTTP/1.1\r\n"))) === 3, 'a file is asked for once each time, and what moved is not looked for elsewhere');
    foreach ($heads as $head) {
        checkGuide(str_contains($head, "\r\nAccept-Encoding: identity\r\n") && str_contains($head, "\r\nCache-Control: no-cache\r\n") && str_contains($head, "\r\nUser-Agent: aamio-php/" . Http::VERSION . "\r\n")
            && preg_match('/^(?:cookie|authorization|x-[a-z-]+):/mi', $head) !== 1, 'asked plainly, with nothing of anybody: ' . $head);
    }

    echo "how a name is looked up\n";
    $table = GuideServer::names();
    $full = array_map(GuideServer::full(...), array_combine(array_keys($table), array_keys($table)));
    $found = DnsTxt::ask(array_values($full), [$names], 2, 6);
    foreach ($table as $label => $row) {
        checkGuide(array_key_exists($full[$label], $found) && $found[$full[$label]] === $row[0], $label . ': ' . json_encode($found[$full[$label]] ?? null));
    }
    checkGuide(count($asked('name', 'joined')) === 1 && substr($asked('name', 'joined')[0]['query'], 4) === '01000001000000000000' . bin2hex("\6joined\5guide\4test\0\0\x10\0\1"), 'a name is asked for once, and with one plain question');
    checkGuide(array_column($asked('name', 'over-tcp'), 'how') === ['udp', 'tcp'] && $asked('name', 'over-tcp')[0]['query'] === $asked('name', 'over-tcp')[1]['query'], 'an answer too long for UDP is asked for over TCP');
    checkGuide(count($asked('name', 'not-well')) === 2 && count($asked('name', 'silent')) === 2, 'a server is tried twice');
    checkGuide(count(array_unique(array_map(static fn (array $row): string => substr($row['query'], 0, 4), $asked('how', 'udp')))) > 30, 'every question has a number of its own');
    $failing = array_values(array_intersect_key($full, array_filter($table, static fn (array $row): bool => $row[0] === null)));
    $found = DnsTxt::ask($failing, [$names, $one], 1, 6);
    checkGuide(count($found) === count($failing) && array_filter($found, static fn (?array $got): bool => $got !== ['one']) === [], 'after an answer that is none the next server is asked: ' . json_encode($found));
    checkGuide(DnsTxt::ask([$full['joined']], [$nobody, $names], 1, 4) === [$full['joined'] => ['v=aamio1; pk=abc']], 'and after a server that is not there');
    $began = hrtime(true);
    $gone = [$full['cut-over-tcp'], $full['gone-over-tcp']];
    // A connection that is waited for takes the 30 seconds a server has here, and one that is not takes none: a busy machine has 20.
    checkGuide(DnsTxt::ask($gone, [$names], 30, 60) === array_fill_keys($gone, null) && hrtime(true) - $began < 20e9, 'nor is a connection waited for when it has ended');
    $began = hrtime(true);
    $silent = array_map(static fn (int $i): string => 'silent.' . $i . '.guide.test', range(1, 20));
    // One after another they would take twenty seconds, and together one: a busy machine has ten.
    checkGuide(array_filter(DnsTxt::ask($silent, [$names, $names, $names], 0.5, 1)) === [] && hrtime(true) - $began < 10e9, 'silence ends, for twenty names as soon as for one');

    $inside = static fn (string $name, mixed ...$given): mixed => (new ReflectionMethod(DnsTxt::class, $name))->invoke(null, ...$given);
    file_put_contents($root . '/resolv.conf', "# nameserver 192.0.2.9\n; nameserver 192.0.2.8\noptions timeout:1\nnameserver 192.0.2.1\n nameserver\t2001:db8::1 # one\nnameserver\nnameservers 192.0.2.7\nnameserver 192.0.2.2\nnameserver 192.0.2.3\n");
    checkGuide($inside('servers', $root . '/resolv.conf') === ['192.0.2.1:53', '[2001:db8::1]:53', '192.0.2.2:53'], 'the name servers are those of the machine, three at most');
    file_put_contents($root . '/resolv.conf', "options timeout:1\n");
    checkGuide($inside('servers', $root . '/resolv.conf') === ['127.0.0.1:53'] && $inside('servers', $root . '/none') === [], 'this machine when none is named, and none when that cannot be read');

    // The way it goes on Windows, with what PHP was seen to give there.
    $row = static fn (string $host, string ...$entries): array => ['host' => $host, 'class' => 'IN', 'ttl' => 3600, 'type' => 'TXT', 'txt' => implode('', $entries), 'entries' => $entries];
    $guideDnsAsked = [];
    $guideDns = ['a.test.' => [$row('a.test', 'v=aamio1; ', 'pk=abc')], 'b.test.' => [$row('B.Test', 'one'), $row('b.test', 'two')], 'c.test.' => [], 'd.test.' => [$row('elsewhere.test', 'one')], 'g.test.' => [$row('g.test', '')]];
    checkGuide($inside('system', [['a.test', 'b.test', 'c.test', 'd.test'], ['e.test', 'f.test'], ['g.test']]) === ['a.test' => ['v=aamio1; pk=abc'], 'b.test' => ['one', 'two'], 'c.test' => [], 'd.test' => [], 'e.test' => null, 'f.test' => null, 'g.test' => ['']],
        'strings are joined, records stay apart, an alias has none, and no answer is not no record');
    checkGuide($guideDnsAsked === ['a.test.', 'b.test.', 'c.test.', 'd.test.', 'e.test.', 'g.test.'], 'names go out as they stand, and a silent domain is asked once');
    checkGuide($inside('system', [['a.test'], ['b.test']], 0.0) === ['a.test' => null, 'b.test' => null] && count($guideDnsAsked) === 6, 'and when the time is up nothing more is asked');

    echo "the command\n";
    foreach ([$good => 0, 'signatures: a bit changed in the second' => 1, 'long after' => 3, 'not there: /llms.txt' => 4] as $case => $code) {
        $place = $folder('exit-' . $code);
        $json = startGuide($place, ['guide', 'verify', '--json', '--home', 'mine'], $case);
        $lines = startGuide($place, ['guide', 'verify'], $case);
        [$json, $lines] = [endGuide($json), endGuide($lines)];
        $answer = GuideWorld::answer($vectors, GuideWorld::named($vectors, $case), $home('same-' . $code));
        checkGuide([$json[0], $json[2]] === [$code, ''] && $json[1] === str_replace(json_encode($root . $slash . 'same-' . $code . $slash . 'home-guide', JSON_UNESCAPED_SLASHES), json_encode($place . $slash . 'mine-guide', JSON_UNESCAPED_SLASHES), Guide::json($answer)) . "\n", 'the exit code is the status, and the JSON is one line: ' . $json[1] . $json[2]);
        checkGuide($lines === [$code, Guide::told($answer) . "\n", ''], 'and for a person the lines, with no mark in a pipe: ' . $lines[1] . $lines[2]);
        checkGuide(array_keys(guideTree($place)) === ($code === 0 ? ['default-home-guide', 'mine-guide'] : []), 'no home is made, and only a verified guide is remembered');
    }
    $place = $folder('all');
    [$code, $out] = guideCli($place, ['--home', $place . "/mitt hjem \u{e6}\u{f8}/", 'guide', 'verify', '--all']);
    checkGuide([$code, $out, array_keys(guideTree($place))] === [0, $first . "\n  Files         6/6 verified\n", ["mitt hjem \u{e6}\u{f8}-guide"]], 'all, and the home given: ' . $out);
    foreach ([['--json', '--all'], ['--all', '--json']] as $words) {
        [, $out] = guideCli($place, ['guide', 'verify', ...$words, '--home', "mitt hjem \u{e6}\u{f8}"]);
        checkGuide(count(json_decode($out, true)['files']) === 6 && str_contains($out, "mitt hjem \u{e6}\u{f8}-guide\"}"), 'the switches in either order, and a name as it is: ' . $out);
    }
    foreach ([['--json', 'guide', 'verify'], ['guide', '--json', 'verify']] as $words) {
        [$code, $out] = guideCli($place, ['--home', "mitt hjem \u{e6}\u{f8}", ...$words]);
        checkGuide($code === 0 && json_decode($out, true)['status'] === 'verified', 'a switch can stand before the words, as with status: ' . $out);
    }
    checkGuide(count(guideTree($place)) === 1, 'the same home in another spelling has the same memory');
    checkGuide(guideCli($place, ['guide', 'verify'], $good, ['AAMIO_HOST' => 'http://' . $nobody, 'AAMIO_BOARD' => 'http://' . $nobody])[0] === 0, 'the service in use is not asked for the guide');

    // An owner that holds its home, with add-ons that cannot be read, in it and in the environment.
    $held = $root . $slash . 'held';
    $owner = new Runtime($held);
    file_put_contents($held . '/addons.json', '{broken');
    $before = guideTree($held);
    [$code, $out, $err] = guideCli($root, ['--home', $held, 'guide', 'verify'], $good, ['AAMIO_ADDONS' => 'Nowhere\\Addon']);
    checkGuide([$code, $out, $err, guideTree($held)] === [0, $first . "\n", '', $before] && $before !== [], 'a home in use and broken add-ons are no matter, and the home is as it was: ' . $err);
    $owner->close();

    $place = $folder('many');
    $all = array_map(static fn (): array => startGuide($place, ['guide', 'verify', '--json'], $good), range(1, 8));
    foreach (array_map('endGuide', $all) as [$code, $out, $err]) {
        checkGuide([$code, $err, json_decode($out, true)['history']['saved']] === [0, '', true], 'many checks at once: ' . $out . $err);
    }
    checkGuide(count(guideTree($place)['default-home-guide']) === 1, 'leave one note');

    $place = $folder('wrong');
    foreach ([['guide'], ['guide', 'read'], ['guide', 'verify', 'https://aamio.la/llms.txt'], ['guide', 'verify', '--all=no'], ['guide', 'verify', '--json=1'], ['guide', 'verify', '--key'], ['guide', 'verify', '--key', 'x'],
        ['guide', 'verify', '--home'], ['guide', 'verify', '--home', ''], ['guide', 'verify', '--home', '--all'], ['--host', 'https://aamio.at', 'guide', 'verify'], ['guide', 'verify', '--host=https://aamio.la'], ['guide', 'verify', '--', '--all'], ['guide', 'verify', '-a']] as $words) {
        [$code, $out, $err] = guideCli($place, $words, $good, ['GUIDE_ASKED' => $root . '/asked.txt']);
        checkGuide([$code, $out] === [2, ''] && $err !== '' && !file_exists($root . '/asked.txt'), implode(' ', $words) . ' is wrong use, and nothing is asked for: ' . $code . $out . $err);
        checkGuide(!str_contains(implode(' ', $words), '--host') || $err === "guide verify reads https://aamio.at/llms.txt and no other host, so it takes no --host.\n", 'and a host is refused as such: ' . $err);
    }
    checkGuide(guideTree($place) === [], 'and nothing is written for it');
    [$code] = guideCli($place, ['guide', 'verify'], $good, ['GUIDE_ASKED' => $root . '/asked.txt']);
    checkGuide([$code, array_keys(guideTree($place)), count(file($root . '/asked.txt'))] === [0, ['default-home-guide'], 25], 'where the command given right asks for 25 things, and is seen to');
    clearGuideFixture($place . '/default-home-guide');
    foreach ([['guide', 'verify', '--help'], ['guide', 'verify', '-h']] as $words) {
        [$code, $out, $err] = guideCli($place, $words);
        $said = (string) preg_replace('/\s+/', ' ', $out);
        checkGuide([$code, $err] === [0, ''] && str_starts_with($out, "aamio guide verify [--all] [--json]\n") && str_contains($said, 'nobody permission to act')
            && str_contains($said, '0 for verified, 1 for invalid, 3 for expired and 4 when it could not be checked'), 'the help says what it is and is not: ' . $out . $err);
    }
    checkGuide($diagnostics === [], 'nothing in all of this made PHP say anything: ' . implode(' | ', $diagnostics));
    echo "$checks checks passed\n";
} finally {
    Guide::$override = null;
    $owner?->close();
    if (is_resource($servers)) {
        touch($root . '/servers/stop');
        proc_close($servers);
    }
    clearGuideFixture($root);
}
