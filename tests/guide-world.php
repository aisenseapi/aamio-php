<?php

declare(strict_types=1);

/**
 * What aamio guide verify reaches for, from one case of testdata/guide_vectors.json: the keys, the files, the TXT records
 * and the clock.
 *
 * tests/guide.php puts a case in place with it. For the command it is loaded before the command line, with the case's name
 * in GUIDE_CASE, and what the command asks for is then written to the file GUIDE_ASKED names. The command itself has no
 * option or variable that does the same.
 *
 *     GUIDE_CASE='long after' php -d auto_prepend_file=tests/guide-world.php bin/aamio --home DIR guide verify
 *
 * Run by itself it answers the cases, so that the answers can be laid beside those of the other clients:
 *
 *     php tests/guide-world.php answers VECTORS BASE OUT   case i with the home BASE/i/home, and one line of JSON for it in OUT
 *     php tests/guide-world.php one VECTORS NAME HOME      the line of --json for the case with that name, and its exit code
 */

require_once __DIR__ . '/bootstrap.php';

use Aamio\Guide;

final class GuideWorld
{
    /** @var list<string> every address and every name asked for, in turn */
    public array $asked = [];
    /** @var array<string, string|null> what is at each address, null for nothing, and a test can change it */
    public array $files;
    /** @var array<string, list<string>|null> the TXT records at each name, null for no answer */
    public array $records;

    /** Puts a case in place of the keys, the network and the clock. */
    public function __construct(array $vectors, array $case)
    {
        $this->files = ($case['files'] ?? []) + $vectors['files'];
        $this->records = ($case['dns'] ?? []) + $vectors['dns'];
        Guide::$override = [
            'keys' => $vectors['keys'],
            'newest' => $case['newest'] ?? $vectors['newest'],
            'clock' => static fn (): int => $case['clock'] ?? $vectors['clock'],
            'fetch' => $this->fetch(...),
            'look' => $this->look(...),
            'again' => 0,
        ];
    }

    private function note(string $what): void
    {
        $this->asked[] = $what;
        if (getenv('GUIDE_ASKED') !== false) {
            file_put_contents(getenv('GUIDE_ASKED'), $what . "\n", FILE_APPEND);
        }
    }

    public function fetch(string $url, int $most): string
    {
        $this->note($url);
        $data = $this->files[$url] ?? throw new RuntimeException('HTTP 404');

        return strlen($data) <= $most ? $data : throw new RuntimeException('more than ' . $most . ' bytes');
    }

    public function look(array $lists): array
    {
        $found = [];
        foreach (array_merge(...$lists) as $name) {
            $this->note($name);
            $found[$name] = $this->records[$name];
        }

        return $found;
    }

    public static function vectors(string $path = __DIR__ . '/../testdata/guide_vectors.json'): array
    {
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The case with that name. */
    public static function named(array $vectors, string $name): array
    {
        return array_column($vectors['cases'], null, 'name')[$name] ?? throw new RuntimeException('no case is called ' . $name);
    }

    /** Leaves the notes of earlier checks beside a home, by their names alone. */
    public static function remembered(string $home, array $names): void
    {
        $folder = Guide::folderOf($home);
        is_dir($folder) || mkdir($folder, 0700, true);
        foreach ($names as $name) {
            touch($folder . DIRECTORY_SEPARATOR . $name);
        }
    }

    /** The answer to one case from a home that is not there. */
    public static function answer(array $vectors, array $case, string $home): array
    {
        new self($vectors, $case);
        if (isset($case['known'])) {
            self::remembered($home, $case['known']);
        }

        return Guide::verify($home, $case['all'] ?? false);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    if (getenv('GUIDE_CASE') !== false) {
        $guideVectors = GuideWorld::vectors();
        new GuideWorld($guideVectors, GuideWorld::named($guideVectors, getenv('GUIDE_CASE')));
        unset($guideVectors);
    }

    return;
}

if ($argc === 5 && $argv[1] === 'answers') {
    $vectors = GuideWorld::vectors($argv[2]);
    $out = fopen($argv[4], 'wb');
    foreach ($vectors['cases'] as $i => $case) {
        $answer = GuideWorld::answer($vectors, $case, $argv[3] . '/' . $i . '/home');
        fwrite($out, json_encode(['i' => $i, 'exit' => Guide::EXITS[$answer['status']], 'json' => Guide::json($answer), 'text' => Guide::told($answer)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
    exit(0);
}
if ($argc === 5 && $argv[1] === 'one') {
    $vectors = GuideWorld::vectors($argv[2]);
    $answer = GuideWorld::answer($vectors, GuideWorld::named($vectors, $argv[3]), $argv[4]);
    fwrite(STDOUT, Guide::json($answer) . "\n");
    exit(Guide::EXITS[$answer['status']]);
}
fwrite(STDERR, "guide-world.php answers VECTORS BASE OUT, or guide-world.php one VECTORS NAME HOME\n");
exit(2);
