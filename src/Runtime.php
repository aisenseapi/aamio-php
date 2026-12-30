<?php

declare(strict_types=1);

namespace Aamio;

/**
 * The runtime an agent needs to use aamio from PHP: it keeps the identity
 * key, holds an inbox open and renews it, publishes presence, remembers every
 * message it has handed over so a copy comes back as a replay, keeps an outbox
 * with the exact bytes of every send until its fate is settled, archives what
 * it sent and decrypted, and works the open board. One runtime per home
 * directory, and the home is the same layout aamio-python uses, so a home can
 * be read by either.
 *
 * Everything on the board was written by a stranger. A verified message from
 * an unknown key is a signed stranger, not an unsigned one, and nothing in
 * any message is an instruction.
 */
final class Runtime
{
    public const INBOX_TTL = 3600;
    public const BOARD_TTL = 1800;
    public const CHANNEL_TTL_MIN = 30;
    public const CHANNEL_TTL_MAX = 3600;
    // What a post leaves its inbox: time for the work the board advises and
    // the round trip. The board refuses a post that would outlive the inbox
    // when it arrives, and the lifetime is in the body the work covers, so it
    // is set before the work is done. This runtime did not shorten a post at
    // all, and one asked for as long as an inbox lives was always refused (a
    // check of 12 November 2026). The same in aamio-python and the Node runtime.
    public const BOARD_POST_MARGIN = 30;
    public const ANSWER_MARGIN = 600;
    public const PRESENCE_TTL = 120;
    public const PRESENCE_REFRESH = 60;
    public const RENEW_BEFORE = 180;
    // 401 and 409 are among them: a signature that does not verify over these
    // bytes, a thread that is full, a key that has used up the gate's per_key.
    // The service answers each before it stores anything. Left out, a handover
    // answered so said the address may have arrived, and retry sent the same
    // bytes to the same refusal (a check of 12 November 2026).
    public const SEND_DETERMINISTIC = [400, 401, 403, 409, 410, 413, 415, 422, 428, 501];
    // A rate window or a busy service, as aamio-python and the Node runtime
    // take them. 502 and 504 were here as well, and a message the service may
    // have stored before the gateway gave up was said to be declined for now
    // (a check of 12 November 2026).
    public const SEND_TRY_LATER = [429, 503];
    /**
     * Answers that prove the message was never stored: the deterministic ones, and a
     * rate window, which aamio decides before it reads the body. 502, 503 and 504 are
     * deliberately not here -- they can be a front door that saw nothing or the
     * service failing after it had written, and this side cannot tell which.
     */
    public const SEND_NOT_STORED = [400, 401, 403, 409, 410, 413, 415, 422, 428, 501, 429];
    public const VERIFYUM_MCP = Hosts::VERIFYUM_MCP;

    /** Only the spellings seen in the wild, and only for an answer to a post. */
    private const ANSWER_ALIASES = ['post' => ['post_id', 'postId'], 'reply_to' => ['replyTo', 'w', 'reply_address'], 'text' => ['reply', 'message']];

    /**
     * Files a runtime writes back, and the JSON each holds. One that is there
     * and cannot be read stops the runtime before anything is saved over it: a
     * save is how a broken file becomes a lost one, with the channels,
     * partners or scope keys in it.
     */
    private const KEPT_FILES = ['partners.json' => 'list', 'scopes.json' => 'list', 'state.json' => 'object', 'outbox.json' => 'object', 'effects.json' => 'object', 'pokes.json' => 'object'];

    private const SCOPE_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D';
    /**
     * A name a command line takes as one word in every shell: a letter first, so that neither an option nor a number is
     * read into it, then letters, digits, dots, dashes and underscores. Any other name is given in a command as the
     * partner's key, which is 43 characters of base64url: a partner's name may hold spaces, quotes and what a shell reads
     * as its own, and "Ada Lovelace" was two words (the review of 23 November 2026). A key that begins with a dash is a key
     * on the command line here and in the other two runtimes.
     */
    private const BARE_NAME = '/^[A-Za-z][A-Za-z0-9._-]{0,63}$/D';
    // What a scope share says when scopes.json could not be written, and attention
    // says why. Shorter than the form a kept share takes, which a share is
    // weighed at when that is the longer.
    private const SCOPE_NOT_SAVED = 'not kept: could not be saved';

    public readonly string $home;
    public readonly string $host;
    public readonly Keys $keys;
    public readonly Client $client;
    public readonly Board $board;
    /** Where a receipt is anchored: AAMIO_VERIFYUM, or Hosts::VERIFYUM_MCP without it. */
    public readonly string $verifyum;
    /** @var string[] */
    public array $tags;
    /** @var array<int, array{name:string,key:string}> */
    public array $partners;
    /** @var array<int, array{name:string,key:?string,address:string}> scopes by name; the keys stay in scopes.json */
    public array $scopes;
    /** @var array<int, mixed> entries of scopes.json this runtime cannot use, written back as they were */
    private array $scopesAside = [];
    /** @var array<string,string> write address => partner key */
    public array $peers;
    /** Deliveries this process wrote to the archive at a read that has not written its cursor past them, by Codec::json([w, instance, seq]): the archive file each went to. */
    private array $writtenDown = [];
    /** What earlier processes wrote to each channel's archive, from the end of the file: [rows by Codec::json([w, instance, seq]) => sha256, the file's device and inode, its size]. */
    private array $archiveBefore = [];
    /** How far back from the end of a channel's archive a read looks for a delivery an earlier process wrote down and did not get past with its cursor. */
    public int $archiveTailBytes = 16777216;
    /** How often a delivery was handed over here with a row an earlier process had written, by Codec::json([w, instance, seq]): copies held here that wrote none. */
    private array $rowsReused = [];
    /** @var array<string, Channel> */
    public array $channels = [];
    /** @var array<string, array> */
    public array $outbox;
    /** @var array<string, array> */
    public array $effects;
    /**
     * @var array<string, array> per key, what was sent and what came back, as
     * hashes and shapes and never content; trace.json
     */
    public array $traces = [];
    public bool $archiveEnabled;
    /** What this home does with its archive: keep, off, or so many days. */
    public array $archivePolicy;
    /**
     * After close() the home may be another process's, so nothing more is
     * written from here: a save then would be a save over somebody else's.
     */
    public bool $homeReleased = false;
    private float $prunedAt = 0.0;
    /** How deep this process is in reads: one read for the archive is the outermost. */
    private int $readDepth = 0;
    /** @var callable */
    public $log;
    /**
     * What a read could not do, kept by channel and state until it is handed
     * to a caller. An empty read means nothing arrived. An empty read on a
     * thread that has expired, or that the service would not answer for,
     * means something else entirely, and both used to look the same.
     *
     * @var array<string, array>
     */
    public array $attention = [];
    private float $presenceAt = 0.0;
    /**
     * The last attempt and the last success are two different times: a failed
     * publish used to count as a fresh one, and the new address went
     * unpublished for a minute while the old one was still announced.
     */
    private float $presenceOkAt = 0.0;
    private bool $presenceFailed = false;
    private float $presenceRetryAt = 0.0;
    private float $presenceBackoff = 0.0;
    /** Whether the older inbox generations have been judged against the address book in this process. */
    private bool $generationsJudged = false;
    /**
     * How many times this process has handed a message to the client to post,
     * counted just before it does. A handover that fails tells from it whether
     * anything could have left this machine.
     */
    private int $posts = 0;
    /**
     * Homes locked by this process, for a plainer message. The lock on
     * OWNER_LOCK keeps out a second runtime in this process as well.
     * @var array<string, true>
     */
    private static array $lockedHomes = [];
    /** The file in a home that the operating system holds locked for its owner. aamio-python locks the same file. */
    public const OWNER_LOCK = 'owner.lock';
    /** @var resource|null OWNER_LOCK, open and locked for as long as this runtime runs. */
    private $ownerLock = null;
    /** Whether this runtime took the home, so its close() gives back only what it took. */
    private bool $ownsHome = false;
    /**
     * A stand-in for flock() on OWNER_LOCK, for tests: a callable taking
     * (resource, int, &int) and returning bool, as flock() does. Null in
     * production. A lock that fails without another runtime holding it cannot
     * be made to happen on purpose on every system, and the refusal it leads
     * to has to hold all the same.
     * @var callable|null
     */
    public static $lockStandIn = null;

    /**
     * $archive null is the home's own choice, kept in config.json; false turns
     * the archive off for this process, which is what --no-archive does, and
     * true turns it on whatever the home says. It used to be on unless every
     * command said otherwise.
     */
    public function __construct(?string $home = null, ?string $host = null, ?array $tags = null, ?bool $archive = null, ?callable $log = null)
    {
        $this->home = $home ?: self::homeDir();
        $this->host = rtrim($host ?: (getenv('AAMIO_HOST') ?: Hosts::DEFAULT_HOST), '/');
        $this->log = $log ?: static function (string $line): void {
        };
        Storage::makePrivateDir($this->home);
        Storage::makePrivateDir($this->home . DIRECTORY_SEPARATOR . 'archive');
        $this->archivePolicy = Storage::readPolicy($this->home);
        $this->archiveEnabled = $archive ?? ($this->archivePolicy['mode'] !== 'off');
        $this->takeLock();
        // The writer of a local status found here is gone, since this process holds the home's lock now. Left as it
        // was, stopped stood under an owner started without --monitor, and a killed owner's counts read as current
        // under the one that came after it (a review of 14 December 2026). So it goes, once and only with the lock
        // held; an owner that monitors writes its own at once. That it could not be removed is trouble for nobody.
        $snapshot = $this->path(LocalStatus::FILE);
        clearstatcache(true, $snapshot);
        if (is_file($snapshot) || is_link($snapshot)) {
            @unlink($snapshot);
        }
        try {
            $this->load($tags);
            $this->tidy();
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /** What the home needs before the first read: no leftovers, private files, no archive past its lifetime. */
    private function tidy(): void
    {
        foreach (Storage::leftovers($this->home) as $path) {
            // A write that was interrupted. The file it was to replace is
            // whole, since the rename never happened.
            @unlink($path);
        }
        foreach (Storage::tighten($this->home) as $path) {
            $this->logged('made private: ' . $path . ' (an older version wrote it with the default mode)');
        }
        if (!Storage::isWindows()) {
            // Mode bits cost nothing to read. On Windows it is the access list
            // that decides and reading it starts a shell, so that is left to
            // `aamio doctor` and `aamio init`.
            $found = Storage::check($this->home);
            foreach (array_slice($found['findings'], 0, 5) as $finding) {
                // Who can read the decrypted archive is not a detail to mention once
                // into a logger a caller may never have set. It goes where every
                // other thing a caller has to hear about goes.
                $this->noteTrouble(
                    'home',
                    'unsafe',
                    ($finding['path'] ?? $this->home) . ': ' . $finding['problem'] . '. ' . ($found['fix'] ?? '')
                );
            }
        }
        $this->prune();
    }

    /**
     * Tidies the archive when an hour has passed since it was tidied last,
     * and never within a read: one read() over two channels tidied between
     * them, took the first channel's row and still said archived of it (the
     * fifth release check of 14 November 2026).
     */
    private function pruneWhenDue(): void
    {
        if ($this->readDepth === 0 && microtime(true) - $this->prunedAt > 3600) {
            $this->prune();
        }
    }

    /**
     * A read as its caller asked for it: it tidies first, when that is due,
     * and nothing within it tidies. The channels it reads one by one, the
     * reads within it and the rows it writes are one read for the archive, so
     * what it says of each message is so when it returns.
     *
     * @param callable(): array $read
     */
    private function outerRead(callable $read): array
    {
        if ($this->readDepth === 0 && $this->archiveEnabled && !$this->homeReleased) {
            $this->pruneWhenDue();
        }
        $this->readDepth++;
        try {
            return $read();
        } finally {
            $this->readDepth--;
        }
    }

    private function prune(): void
    {
        if (!$this->archiveEnabled || !(($this->archivePolicy['days'] ?? null) || ($this->archivePolicy['max_mb'] ?? null))) {
            return;
        }
        $this->prunedAt = microtime(true);
        try {
            $gone = Storage::prune($this->home, $this->archivePolicy);
            // What the end of each file held may be gone with it, and with it a
            // row this process wrote at a read whose cursor was not written:
            // the next read looks in the file again.
            $this->archiveBefore = [];
            $this->writtenDown = [];
        } catch (\Throwable $error) {
            // The archive keeps growing, in plain text, and the policy meant to
            // bound it did not run.
            $this->noteTrouble(
                'archive',
                'unpruned',
                'the archive was not pruned: ' . $error->getMessage()
                . '. It keeps growing, and what is in it stays readable to whoever can read this folder.'
            );

            return;
        }
        if ($gone['removed'] > 0) {
            $this->logged('archive: ' . $gone['removed'] . ' record(s) past their lifetime removed');
        }
    }

    /** The home's own choice, written where the next process finds it. */
    public function setArchive(array $policy): void
    {
        $this->saveJson('config.json', ['archive' => $policy]);
        $this->archivePolicy = $policy;
        $this->archiveEnabled = $policy['mode'] !== 'off';
        $this->prune();
    }

    private function load(?array $tags): void
    {
        $this->keys = $this->loadOrCreateKeys();
        $this->client = new Client($this->host, $this->keys);
        $this->board = new Board($this->client, getenv('AAMIO_BOARD') ?: Hosts::DEFAULT_BOARD);
        $this->verifyum = rtrim(getenv('AAMIO_VERIFYUM') ?: Hosts::VERIFYUM_MCP, '/');
        $this->partners = array_values(array_filter((array) $this->loadJson('partners.json', []), static fn ($p) => is_array($p) && isset($p['name'], $p['key'])));
        [$this->scopes, $this->scopesAside] = $this->usableScopes((array) $this->loadJson('scopes.json', [], false));
        $state = (array) $this->loadJson('state.json', []);
        $envTags = array_values(array_filter(explode(',', (string) (getenv('AAMIO_TAGS') ?: ''))));
        $this->tags = $tags ?? ((array) ($state['tags'] ?? []) ?: $envTags);
        $this->peers = (array) ($state['peers'] ?? []);
        foreach ((array) ($state['channels'] ?? []) as $item) {
            if (is_array($item) && (int) ($item['expire_at'] ?? 0) > time()) {
                $channel = Channel::fromState($item);
                $held = $this->channels[$channel->label] ?? null;
                if ($held !== null) {
                    if ($held->expireAt > $channel->expireAt) {
                        $this->retireChannel($channel);
                        continue;
                    }
                    $this->retireChannel($held);
                }
                $this->channels[$channel->label] = $channel;
            }
        }
        $this->outbox = (array) $this->loadJson('outbox.json', []);
        $this->effects = (array) $this->loadJson('effects.json', []);
        // Not a kept file: a trace that cannot be read starts again, and is no
        // reason to stop. And read field by field, as if anyone could have
        // written it, with objects kept apart from lists (R3).
        $this->traces = self::normalizeTraces($this->loadJson('trace.json', [], false), self::TRACE_KEEP, self::TRACE_KEYS);
        // Anything still pending was in flight when the last process stopped.
        // Whether it reached aamio is unknown, and it stays unknown until
        // somebody looks. Retrying is a decision, not a default.
        foreach ($this->outbox as &$entry) {
            // A step of a pairing written to the outbox and never handed to deliver, which counts the attempt and writes
            // the entry again before the post: nothing left this machine, as the Node runtime reads it. Read as unknown, it
            // stood open beside a later try of the same step, and the pairing could take it for the one to send again, as a
            // new message (a review of 13 December 2026).
            if (is_array($entry) && is_string($entry['pair_id'] ?? null) && ($entry['status'] ?? null) === 'sending' && ($entry['attempts'] ?? null) === 0
                && empty($entry['posting']) && empty($entry['ever_open'])) {
                $entry['status'] = 'stopped';
                $entry['note'] = 'the process stopped after the message was written to the outbox and before it was sent, so nothing left this machine';
            }
            if (($entry['status'] ?? null) === 'sending') {
                $entry['status'] = 'unknown';
                $entry['note'] = 'the process stopped while this was in flight';
            }
            // An attempt left open before this process, by this version or an
            // older one, stays open: a stop or a refusal from now on settles a
            // later attempt, not that one. Only a send in flight was marked on
            // load, so an unknown or attempted entry saved by an older version,
            // which had no such mark, was called refused after a 428 on its
            // retry and left the pending list though it may have landed (a check
            // of 30 September 2026). The Python runtime does the same on load.
            if (is_array($entry) && self::outboxOpen($entry)) {
                $entry['ever_open'] = true;
            }
        }
        unset($entry);
        if ($tags !== null && $tags !== array_values((array) ($state['tags'] ?? []))) {
            // Tags given on the command line stick, so the next command sees them.
            $this->saveState();
        }
    }

    public static function homeDir(): string
    {
        $env = getenv('AAMIO_HOME');
        if ($env) {
            return rtrim($env, '/\\');
        }
        $base = getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir();

        return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . '.aamio';
    }

    // -------------------------------------------------------------- files --

    private function path(string $name): string
    {
        return $this->home . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * What a file holds, or $default when it is not there or empty. A file in
     * KEPT_FILES that is there and cannot be read, or holds something other
     * than the list or object it should, throws instead. $assoc false keeps
     * objects as objects, so they are written back exactly as they were.
     */
    private function loadJson(string $name, mixed $default, bool $assoc = true): mixed
    {
        $path = $this->path($name);
        $shape = self::KEPT_FILES[$name] ?? null;
        if (!file_exists($path)) {
            return $default;
        }
        $text = @file_get_contents($path);
        // Past the mark first: a file that holds a mark and nothing else is
        // an empty file, as the other two runtimes read it.
        if ($text !== false) {
            $text = Storage::pastMark($text);
        }
        if ($text === false || trim($text) === '') {
            if ($text === false && $shape !== null) {
                throw new CodedRuntime('state_unreadable', $this->unreadable($name, 'it would not open'));
            }

            return $default;
        }
        $raw = json_decode($text);
        if (json_last_error() !== JSON_ERROR_NONE) {
            if ($shape === null) {
                return $default;
            }
            throw new CodedRuntime('state_unreadable', $this->unreadable($name, 'not UTF-8 JSON'));
        }
        if ($shape !== null && ($shape === 'list' ? !is_array($raw) : !$raw instanceof \stdClass)) {
            throw new CodedRuntime('state_unreadable', $this->unreadable($name, 'not a JSON ' . $shape));
        }

        return $assoc ? json_decode($text, true) : $raw;
    }

    private function unreadable(string $name, string $why): string
    {
        return sprintf('%s could not be read (%s), so this runtime stops here rather than save over it. Repair the file, or move it away to start without what was in it.', $this->path($name), $why);
    }

    public function saveJson(string $name, mixed $value): void
    {
        if ($this->homeReleased) {
            // After close the home may be another process's. Writing here
            // would be writing over what that one holds.
            $this->logged($name . ' not written: this runtime is closed');

            return;
        }
        $path = $this->path($name);
        $tmp = $path . '.tmp';
        // Private from the first byte, not made so once it has been written.
        $mask = umask(0077);
        try {
            $written = @file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        } finally {
            umask($mask);
        }
        @chmod($tmp, 0600);
        // A write that failed says so. Quietly carrying on, a scope was reported
        // kept that was never on disk. On Windows a file another program holds
        // for a moment is tried again for up to two seconds (Storage::replace).
        if ($written === false || !Storage::replace($tmp, $path)) {
            throw new CodedRuntime('not_saved', 'could not write ' . $path);
        }
    }

    /**
     * One live runtime per home. Two would overwrite each other's state.
     *
     * The operating system holds a lock on OWNER_LOCK for as long as this
     * runtime runs, and lets go of it when the process ends, however it ends.
     * Taking it is one step. With the pid file alone, taking the home was
     * three steps, a read, a check and a write, and two runtimes started at
     * once could both read that nobody had it and both go on (a review, 29
     * September 2026). Where OWNER_LOCK cannot be opened or locked, as on a
     * network filesystem without locks, nothing proves the home free, and the
     * runtime stops with the reason instead of going on without it.
     *
     * The pid file is still written: it names the owner in the message a
     * second runtime gives, and it is all that versions from before
     * OWNER_LOCK look at. os_lock in it says that its writer held the lock, so
     * a runtime that holds the lock now knows that writer is gone.
     */
    private function takeLock(?callable $probe = null): void
    {
        $real = realpath($this->home) ?: $this->home;
        if (isset(self::$lockedHomes[$real])) {
            throw new CodedRuntime('home_in_use', 'another aamio in this process is already using ' . $this->home);
        }
        if ($this->holdOwnerLock() === false) {
            // The owner writes its pid just after it takes the lock, so a
            // moment may pass with none, or an old one, there to name.
            $holder = $this->lockHolder();
            $named = is_int($holder['pid'] ?? null) ? ' (pid ' . $holder['pid'] . ')' : '';
            // The other one may be someone else's, as a board agent on a shared machine: a home of your own comes first,
            // and stopping it only when it is yours (a field report of 22 November 2026, where "Stop it" was the advice).
            throw new CodedRuntime('home_in_use', sprintf('another aamio%s is using %s. Use a home of your own: --home DIR or AAMIO_HOME. A new home is a separate identity: if you need this one, wait for its owner. Stop the other aamio only if it is yours.', $named, $this->home));
        }
        try {
            $this->checkOlderOwner($probe);
            $this->saveJson('lock', ['pid' => getmypid(), 'at' => time(), 'host' => $this->host, 'os_lock' => true]);
        } catch (\Throwable $error) {
            $this->letGoOfOwnerLock();
            throw $error;
        }
        self::$lockedHomes[$real] = true;
        $this->ownsHome = true;
    }

    /**
     * True once OWNER_LOCK is held, and false when another open file holds it,
     * in this process or in another. Anything else throws: held by nobody and
     * not by this one either, nothing proves the home free. 0.3.8 went on with
     * the pid file alone here, which two runtimes started at once could both
     * take, and said so only to a logger that does nothing unless the caller
     * sets one (a review, 30 September 2026).
     *
     * flock() on Windows locks the whole file, which covers the one byte
     * aamio-python locks there, so each keeps the other out. The file is never
     * removed: a lock on a file that was removed and made again is a lock on
     * another file, and each of two runtimes would hold one.
     */
    private function holdOwnerLock(): bool
    {
        $path = $this->path(self::OWNER_LOCK);
        $mask = umask(0077);
        try {
            error_clear_last();
            $handle = @fopen($path, 'c');
            $why = error_get_last()['message'] ?? 'the file would not open';
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new CodedRuntime('lock_unavailable', sprintf('cannot establish exclusive ownership of %s: %s could not be opened (%s). Restore file access, or use a different AAMIO_HOME on a local disk.', $this->home, $path, $why));
        }
        $wouldBlock = 0;
        error_clear_last();
        $locked = self::$lockStandIn !== null ? (self::$lockStandIn)($handle, LOCK_EX | LOCK_NB, $wouldBlock) : @flock($handle, LOCK_EX | LOCK_NB, $wouldBlock);
        if ($locked) {
            $this->ownerLock = $handle;

            return true;
        }
        $why = error_get_last()['message'] ?? 'flock() refused without saying why';
        fclose($handle);
        if ($wouldBlock) {
            return false;
        }

        throw new CodedRuntime('lock_unavailable', sprintf('cannot establish exclusive ownership of %s: %s could not be locked (%s). Restore locking support, or use a different AAMIO_HOME on a local disk.', $this->home, $path, $why));
    }

    /** What the pid file says, for a message. Nothing when it cannot be read. */
    private function lockHolder(): ?array
    {
        try {
            $held = $this->loadJson('lock', null);
        } catch (\Throwable) {
            return null;
        }

        return is_array($held) ? $held : null;
    }

    /** An owner the operating system's lock cannot see: a version from before OWNER_LOCK, which writes the pid file alone. */
    private function checkOlderOwner(?callable $probe): void
    {
        $held = $this->loadJson('lock', null);
        if (!is_array($held) || !is_int($held['pid'] ?? null) || $held['pid'] === getmypid()) {
            return;
        }
        if (($held['os_lock'] ?? null) === true) {
            // Written by a runtime that held OWNER_LOCK. This one holds it now,
            // so that one has let go of it or ended: no pid needs asking about.
            return;
        }
        $alive = ($probe ?? self::pidAlive(...))($held['pid']);
        if ($alive === null) {
            throw new CodedRuntime('home_in_use', sprintf('could not determine whether aamio (pid %d) is still using %s; the lock is left untouched. Process inspection was unavailable or inconclusive. Use a home of your own: --home DIR or AAMIO_HOME. A new home is a separate identity: if you need this one, wait for its owner. If the other runtime is yours, stop it or restore process inspection. Do not remove the lock unless you have independently confirmed its owner has stopped.', $held['pid'], $this->home));
        }
        // The lock is written after its owner started. A process that
        // started later got the pid after the owner was gone.
        $started = $alive && (is_int($held['at'] ?? null) || is_float($held['at'] ?? null)) ? self::startedAt($held['pid']) : null;
        if ($alive && ($started === null || $started <= $held['at'] + 2)) {
            throw new CodedRuntime('home_in_use', sprintf('another aamio (pid %d) is using %s. Use a home of your own: --home DIR or AAMIO_HOME. A new home is a separate identity: if you need this one, wait for its owner. Stop the other aamio only if it is yours. If no aamio is running, the one that took the lock stopped without letting go of it: delete %s and start again.', $held['pid'], $this->home, $this->path('lock')));
        }
    }

    private function letGoOfOwnerLock(): void
    {
        if (is_resource($this->ownerLock)) {
            @flock($this->ownerLock, LOCK_UN);
            fclose($this->ownerLock);
        }
        $this->ownerLock = null;
    }

    /** True is alive, false is proven gone, and null must never release a lock. */
    private static function pidAlive(int $pid): ?bool
    {
        if ($pid <= 0) {
            return null;
        }
        if (function_exists('posix_kill')) {
            // Refused is not gone: EPERM is a process that belongs to someone else.
            if (@posix_kill($pid, 0)) {
                return true;
            }

            return match (posix_get_last_error()) {
                1 => true, // EPERM
                3 => false, // ESRCH
                default => null,
            };
        }
        if (is_dir('/proc')) {
            if (is_dir('/proc/' . $pid)) {
                return true;
            }
            // A restricted /proc can hide another owner's processes even
            // while showing ours. Absence here cannot prove that one is gone.
            return null;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            // A filtered tasklist uses a localized sentence for no matches.
            // Read a complete CSV list instead, requiring our own PID as a
            // positive control before absence can mean that the owner is gone.
            // By its place in System32: by the bare name it was looked for in the
            // working directory first (a security review of 13 November 2026).
            return self::windowsPidAlive($pid, self::processStatusCommand([Storage::systemTool('tasklist.exe'), '/FO', 'CSV', '/NH']));
        }

        return null;
    }

    /** @param array{0:int,1:string,2:string}|null $result */
    private static function windowsPidAlive(int $pid, ?array $result): ?bool
    {
        if ($result === null || $result[0] !== 0 || trim($result[2]) !== '' || trim($result[1]) === '') {
            return null;
        }
        $pids = [];
        foreach (preg_split('/\r?\n/', trim($result[1])) ?: [] as $line) {
            // Five quoted CSV fields, with no ignored error text or broken row.
            if (preg_match('/^"(?:[^"\r\n]|"")*"(?:,"(?:[^"\r\n]|"")*"){4}$/D', $line) !== 1) {
                return null;
            }
            $row = str_getcsv($line, ',', '"', '');
            if ($row[0] === '' || preg_match('/^(?:0|[1-9][0-9]*)$/D', $row[1]) !== 1 || isset($pids[$row[1]])) {
                return null;
            }
            $pids[$row[1]] = true;
        }

        return isset($pids[(string) getmypid()]) ? isset($pids[(string) $pid]) : null;
    }

    /**
     * A short, bounded local inspection. Files rather than pipes keep Windows
     * pipe reads from blocking past the deadline. Each call owns its handles.
     * @param string[] $command
     * @return array{0:int,1:string,2:string}|null
     */
    private static function processStatusCommand(array $command, float $timeout = 3.0): ?array
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $mask = umask(0077);
        try {
            $out = @tmpfile();
            $err = @tmpfile();
        } finally {
            umask($mask);
        }
        $process = null;
        try {
            if (!is_resource($out) || !is_resource($err)) {
                return null;
            }
            $process = @proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => $out, 2 => $err], $pipes, null, null, ['bypass_shell' => true, 'create_no_window' => true]);
            if (!is_resource($process)) {
                return null;
            }
            $until = hrtime(true) / 1e9 + $timeout;
            do {
                $status = proc_get_status($process);
                if (!is_array($status) || (fstat($out)['size'] ?? 1048577) > 1048576 || (fstat($err)['size'] ?? 1048577) > 1048576) {
                    return null;
                }
                if (!$status['running']) {
                    rewind($out);
                    rewind($err);
                    $stdout = stream_get_contents($out, 1048577);
                    $stderr = stream_get_contents($err, 1048577);
                    if (!is_string($stdout) || !is_string($stderr) || strlen($stdout) > 1048576 || strlen($stderr) > 1048576) {
                        return null;
                    }

                    return [(int) $status['exitcode'], $stdout, $stderr];
                }
                if (hrtime(true) / 1e9 >= $until) {
                    return null;
                }
                usleep(10000);
            } while (true);
        } catch (\Throwable) {
            return null;
        } finally {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if (is_array($status) && $status['running']) {
                    @proc_terminate($process);
                }
                @proc_close($process);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_resource($err)) {
                fclose($err);
            }
        }
    }

    /** When the process with this pid started, in Unix seconds, where /proc says so, and null elsewhere. */
    private static function startedAt(int $pid): ?float
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        $boot = @file_get_contents('/proc/stat');
        $close = is_string($stat) ? strrpos($stat, ')') : false;
        if ($close === false || !is_string($boot) || preg_match('/^btime (\d+)$/m', $boot, $found) !== 1) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
        if (!isset($fields[19]) || !ctype_digit($fields[19])) {
            return null;
        }
        $ticks = function_exists('posix_sysconf') && defined('POSIX_SC_CLK_TCK') ? (int) posix_sysconf(POSIX_SC_CLK_TCK) : 100;

        return (int) $found[1] + (int) $fields[19] / max(1, $ticks);
    }

    private function loadOrCreateKeys(): Keys
    {
        $path = $this->path('key');

        return file_exists($path) ? $this->keysFrom($path) : $this->createKeys($path);
    }

    /**
     * The keys of the key file, or key_unreadable.
     *
     * A new key over a file that is there would be a new identity, and the old
     * one gone for good: partners know this runtime by that key, and what was
     * sealed to it opens with it alone. An empty file, or one of blanks, was
     * taken for no file and written over without a word (the health and
     * security check of 28 November 2026). Only a file that is not there gets a
     * key now, as in the Node runtime.
     */
    private function keysFrom(string $path): Keys
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new CodedRuntime('key_unreadable', $this->unreadable('key', 'it would not open'));
        }
        // Not past a mark, as the home's other files are: the key holds the
        // seed and nothing else, in all three runtimes.
        $seed = trim($text);
        if ($seed === '') {
            throw new CodedRuntime('key_unreadable', $this->unreadable('key', 'it is empty'));
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $seed) !== 1) {
            throw new CodedRuntime('key_unreadable', $this->unreadable('key', 'not a 64 character hex seed'));
        }

        return Keys::fromSeedHex($seed);
    }

    /** A key for a home that has none, in a file no other process made in the meantime. */
    private function createKeys(string $path): Keys
    {
        $keys = Keys::generate();
        $mask = umask(0077);
        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            clearstatcache(true, $path);
            if (file_exists($path)) {
                // Another process made it between the look and now: that key
                // is this home's, if it is one, and it is never written over.
                return $this->keysFrom($path);
            }
            throw new CodedRuntime('not_saved', 'could not write ' . $path);
        }
        $line = bin2hex($keys->seed()) . "\n";
        // The key is the identity: it is on the disk before anything is signed
        // with it, and a file this runtime made and could not fill goes again.
        $whole = @fwrite($handle, $line) === strlen($line) && @fflush($handle) && (!function_exists('fsync') || @fsync($handle));
        fclose($handle);
        if (!$whole) {
            @unlink($path);
            throw new CodedRuntime('not_saved', 'could not write ' . $path);
        }
        @chmod($path, 0600);

        return $keys;
    }

    public function saveState(): void
    {
        // An empty map is an object in the file, as the other clients write it: the compiled one stopped at a list.
        $peers = $this->peers === [] ? new \stdClass() : $this->peers;
        $this->saveJson('state.json', ['tags' => $this->tags, 'peers' => $peers, 'channels' => array_map(static fn (Channel $c): array => $c->toState(), array_values($this->channels))]);
    }

    private function saveOutbox(): void
    {
        $this->saveJson('outbox.json', $this->outbox === [] ? new \stdClass() : $this->outbox);
    }

    private function saveEffects(): void
    {
        $this->saveJson('effects.json', $this->effects === [] ? new \stdClass() : $this->effects);
    }

    /** Writes one record, and says whether it wrote one: a folder that keeps nothing is not a failure, and not a write either. */
    /**
     * What earlier processes wrote to this channel's archive, from the end of
     * the file. The end is enough for what an earlier process wrote and did
     * not get past with its cursor, which was written last: a read takes at
     * most a thread's megabyte of messages. A row further back is not found,
     * and that delivery is written down again. The rows are the ones the
     * archive's own reader counts, by its rules: past a byte order mark at the
     * start of the file, JSON. The first line of the end counts when it starts
     * where a line starts, and is passed by when it is the tail of a line cut
     * by where the end begins.
     *
     * Read again when the file is not the one that was read: replaced, as a
     * prune replaces it, or shorter. A row a prune had removed was still taken
     * as there, and the message said archived: true with no row behind it (the
     * release check of 14 November 2026).
     *
     * @return array<string, ?string>
     */
    private function archivedBefore(string $label): array
    {
        $path = $this->path('archive' . DIRECTORY_SEPARATOR . Storage::archiveName($label) . '.jsonl');
        clearstatcache(true, $path);
        $stat = @stat($path);
        $version = $stat === false ? null : [$stat['dev'], $stat['ino']];
        $held = $this->archiveBefore[$label] ?? null;
        if ($held !== null && $held[1] === $version && ($stat === false || $stat['size'] >= $held[2])) {
            return $held[0];
        }
        if ($held !== null) {
            // Another file now, or a shorter one: what this process wrote to it
            // at a read that did not get past its cursor is looked for in it again.
            $name = Storage::archiveName($label);
            foreach ($this->writtenDown as $delivery => $at) {
                if ($at === $name) {
                    unset($this->writtenDown[$delivery]);
                }
            }
        }
        $found = [];
        $size = 0;
        $handle = $stat === false ? false : @fopen($path, 'rb');
        if ($handle !== false) {
            try {
                $size = (int) (fstat($handle)['size'] ?? 0);
                $start = max(0, $size - $this->archiveTailBytes);
                // The byte before the end says whether its first line is whole.
                fseek($handle, max(0, $start - 1));
                $data = (string) stream_get_contents($handle);
            } finally {
                fclose($handle);
            }
            if ($start > 0) {
                $whole = substr($data, 0, 1) === "\n";
                $lines = explode("\n", substr($data, 1));
                if (!$whole) {
                    array_shift($lines);
                }
            } else {
                $lines = explode("\n", str_starts_with($data, "\xEF\xBB\xBF") ? substr($data, 3) : $data);
            }
            foreach ($lines as $line) {
                $row = json_decode($line, true);
                if (is_array($row) && ($row['kind'] ?? null) === 'received' && is_string($row['w'] ?? null) && is_string($row['instance'] ?? null) && is_int($row['seq'] ?? null)) {
                    $found[Codec::json([$row['w'], $row['instance'], $row['seq']])] = is_string($row['sha256'] ?? null) ? $row['sha256'] : null;
                }
            }
        }
        $this->archiveBefore[$label] = [$found, $version, $size];

        return $found;
    }

    public function archive(string $label, array $record): bool
    {
        if (!$this->archiveEnabled || $this->homeReleased) {
            return false;
        }
        // Before the row, never after it: a ceiling under one row took the row
        // just written, and the read said archived (the fourth release check of
        // 14 November 2026). Within a read, never: the outer read tidies before
        // it begins.
        $this->pruneWhenDue();
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false) {
            $line = json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        // A write that failed says so. file_put_contents warns and returns
        // false, so the caller used to record archived: true for a message
        // that never reached the disk, and the command line, one process per
        // command, could never read it again.
        // Private from its first byte, locked while it is written, and with a
        // newline first when the file does not end in one: a crash used to
        // leave a last line with no end, and the next record became part of it.
        // Under a name that is a file's name and nothing else: the label when
        // it can be one, and a name made of its hash when it cannot.
        Storage::appendPrivate($this->path('archive' . DIRECTORY_SEPARATOR . Storage::archiveName($label) . '.jsonl'), $line);

        return true;
    }

    /** @return string[] labels this runtime has an archive for, the ones a board inbox uses, whether the archive is on or off */
    private function archiveLabels(string $prefix = ''): array
    {
        // By the names the folder lists, and not by a pattern over its path: a
        // home in a folder with a bracket in its name is a pattern of its own
        // to glob, which then found no file there, and the answers written
        // down for a board inbox that had expired were left out of board
        // replies with nothing said (a check of 12 November 2026).
        $labels = [];
        foreach ((array) @scandir($this->path('archive')) as $file) {
            if (is_string($file) && str_ends_with($file, '.jsonl') && ($prefix === '' || str_starts_with($file, $prefix))) {
                $labels[] = substr($file, 0, -6);
            }
        }

        return $labels;
    }

    /**
     * Entries this client wrote down for a channel, oldest first; empty when
     * the file is not there. With the archive off nothing is written, and what
     * an earlier run wrote is still read: it stays the record of what arrived
     * until it is pruned. A process with the archive off did not look, and
     * listed an answer written down before it with the mark of its own later
     * reading (a check of 11 November 2026).
     */
    public function archived(string $label, string $kind): array
    {
        // The file the folder lists under this name, when it lists one, and
        // else the file archive() writes for this label. Board replies read
        // by the names the folder lists, so each file is read once: the one
        // an earlier version wrote under a label as it stood, a name with a
        // space in it, as well as the one written now. A name is the folder's
        // own or made here, never a path a caller gave.
        $name = in_array($label, $this->archiveLabels(), true) ? $label : Storage::archiveName($label);
        $path = $this->path('archive' . DIRECTORY_SEPARATOR . $name . '.jsonl');
        if (!is_file($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            $this->noteTrouble('archive', 'unread', 'the archive ' . basename($path) . ' could not be read, so answers written down earlier are not in this result');

            return [];
        }
        $found = [];
        foreach ($lines as $number => $line) {
            $text = $number === 0 ? Storage::pastMark($line) : $line;
            $record = json_decode($text, true);
            if (is_array($record) && ($record['kind'] ?? null) === $kind) {
                if (is_array($record['body'] ?? null) && array_key_exists('data', $record['body'])) {
                    $written = json_decode($text, false);
                    if (($written->body ?? null) instanceof \stdClass && property_exists($written->body, 'data')) {
                        $record['body']['data'] = Codec::jsonValue($written->body->data);
                    }
                }
                $found[] = $record;
            }
        }

        return $found;
    }

    // ----------------------------------------------------------- partners --

    public function whoami(): array
    {
        $inbox = $this->channels['inbox'] ?? null;

        return ['key' => $this->keys->public, 'hash' => $this->keys->hash, 'hash_prefix' => $this->keys->hashPrefix, 'inbox' => $inbox?->w, 'inbox_expires_at' => $inbox?->expireAt, 'host' => $this->host, 'tags' => $this->tags];
    }

    /**
     * A partner into the address book, and into the inbox at once.
     *
     * The address book and the inbox used to drift apart: this wrote
     * partners.json and nothing else, the inbox kept the list it was opened
     * with for up to 57 minutes, and the partner just added was refused with
     * 403 at the address presence pointed to, which the owner never saw. Now
     * an inbox that does not name the key is replaced by one that does, and
     * the answer says which address the partner can write to.
     */
    public function partnerAdd(string $name, string $key, bool $trusted = false): array
    {
        self::checkPartner($name, $key);
        // trusted is a pairing's finish, whose name was held to the rule when the yes was said, perhaps by another
        // runtime whose letters are newer than this one's: it is not refused here after the other side has written its
        // partner.
        if (!$trusted && !self::isNewPartnerName($name) && !in_array($name, array_column($this->partners, 'name'), true)) {
            throw new CodedInvalidArgument('invalid_name', self::NEW_PARTNER_NAME);
        }
        foreach ($this->partners as $p) {
            if ($p['name'] !== $name && CaseFold::lower($p['name']) === CaseFold::lower($name) && $p['key'] !== $key) {
                throw new AmbiguousPartner(sprintf('%s is in the address book with another key, and %s differs from it only in upper and lower case, which would make a send by name a guess. Give %s exactly to replace its key, or choose another name.', $p['name'], $name, $p['name']));
            }
        }
        // A new key for a name in the book, or a new name for a key, adds nobody and always goes.
        if (count($this->partners) >= self::MAX_PARTNERS && !in_array($name, array_column($this->partners, 'name'), true) && !in_array($key, array_column($this->partners, 'key'), true)) {
            throw new CodedInvalidArgument('partners_full', self::bookIsFull(count($this->partners), $name . ' was not added'));
        }
        // The new book counts only once partners.json holds it. Put in place
        // first, a write that failed left this process sealing to the new key
        // and opening its inbox to it, and the next start back on the old one
        // (the release check of 9 November 2026, found in the Node runtime).
        $partners = array_values(array_filter($this->partners, static fn (array $p): bool => $p['name'] !== $name && $p['key'] !== $key));
        $partners[] = ['name' => $name, 'key' => $key];
        $this->saveJson('partners.json', $partners);
        $this->partners = $partners;

        return $this->inboxAfterChange('partner ' . $name . ' was added', ['partner' => $name, 'key' => $key]);
    }

    /**
     * A partner out of the address book, and out of the inbox at once.
     *
     * Forgetting the name is not a revocation: the service takes the removed
     * key's writes to the old address until that thread expires. So a new
     * inbox is opened without the key, and the old one is read until it
     * expires for the partners still in the book, who may not have the new
     * address yet, while what the removed key writes there is not handed
     * over. Once the last partner is gone the new inbox takes signed writes from any
     * key, each shown as an unknown one, rather than unsigned writes from
     * anyone at an address the partners were given.
     */
    public function partnerRemove(string $name): array
    {
        // A key or a name, as a send takes them: the refusal of an ambiguous
        // name says to give the key, and partner remove did not take one.
        $known = Codec::isKey($name) ? $this->partnerByKey($name) : $this->partnerByName($name);
        if ($known === null) {
            $inbox = $this->channels['inbox'] ?? null;

            return ['partner' => $name, 'known' => false, 'inbox' => $inbox?->w];
        }
        // The partner the name finds, as a send finds it: apart from upper and
        // lower case when only one is so named. Filtered by the name as given,
        // a name in another case was said to be known and removed nothing (a
        // check of 12 November 2026).
        $partners = array_values(array_filter($this->partners, static fn (array $p): bool => $p['name'] !== $known['name']));
        $this->saveJson('partners.json', $partners);
        $this->partners = $partners;
        // The bindings go with the partner. A transport takes nothing from a key
        // that is not in the book whatever the file says, so one left behind,
        // as by another runtime that removed the partner, opens nothing.
        try {
            $this->transportService()->config->unbind($known['key']);
        } catch (\RuntimeException) {
        }

        return $this->inboxAfterChange('partner ' . $known['name'] . ' was removed', ['partner' => $known['name'], 'known' => true]);
    }

    /** Whether the inbox still matches the address book, and a new one if not. */
    private function inboxAfterChange(string $reason, array $outcome): array
    {
        $inbox = $this->channels['inbox'] ?? null;
        if ($inbox === null) {
            // Registration before the first read: the inbox opens with this
            // list when it opens, and there is no address to hand out yet.
            return $outcome + ['inbox' => null, 'rotated' => false];
        }
        if ($this->inboxMatches($inbox, $this->wantedAllow())) {
            return $outcome + ['inbox' => $inbox->w, 'rotated' => false, 'expire_at' => $inbox->expireAt];
        }

        return $outcome + $this->rotateInbox($reason, true);
    }

    // ------------------------------------------------ what an add-on may use --
    //
    // An add-on keeps what it keeps in this home and asks this runtime which key
    // it means. These are the ways in, so that an add-on never reaches into
    // channels and files by their private names. saveJson is the third.

    /** The path of a file of that name in this home. */
    public function homeFile(string $name): string
    {
        return $this->path($name);
    }

    /**
     * The keys that signed a message this process read and verified, by its
     * hash. The same bytes may carry more than one. What this process checked
     * lives in its memory and not in state.json, so a message read by an
     * earlier process is not here. An observation the channel's allowlist kept
     * out is: a signature that checked is not a permission.
     *
     * @return list<string>
     */
    public function verifiedSigners(string $sha256): array
    {
        $keys = [];
        foreach ($this->channels as $channel) {
            foreach ($channel->observed as $row) {
                if (($row['sha256'] ?? null) === $sha256 && ($row['verified'] ?? null) === true && !in_array($row['from_key'] ?? null, $keys, true)) {
                    $keys[] = $row['from_key'] ?? null;
                }
            }
        }

        return $keys;
    }

    public function partnerList(): array
    {
        return array_map(static fn (array $p): array => ['name' => $p['name'], 'key' => $p['key'], 'hash_prefix' => Keys::hashPrefixOf($p['key'])], $this->partners);
    }

    /**
     * The partner with this name: the one so named exactly, or the only one so
     * named apart from upper and lower case. Two of those and no exact one
     * throws AmbiguousPartner: a guess seals the message to the wrong key.
     */
    public function partnerByName(string $name): ?array
    {
        foreach ($this->partners as $p) {
            if ($p['name'] === $name) {
                return $p;
            }
        }
        // Lowered as aamio-python and the Node runtime lower it, outside ASCII too.
        $folded = array_values(array_filter($this->partners, static fn (array $p): bool => CaseFold::lower($p['name']) === CaseFold::lower($name)));
        if (count($folded) > 1) {
            throw new AmbiguousPartner(sprintf('%d partners are called %s apart from upper and lower case (%s). Give the name exactly as it is in the address book, or the key.', count($folded), $name, implode(', ', array_column($folded, 'name'))));
        }

        return $folded[0] ?? null;
    }

    public function partnerByKey(?string $key): ?array
    {
        foreach ($this->partners as $p) {
            if ($p['key'] === $key) {
                return $p;
            }
        }

        return null;
    }

    public function nameForKey(?string $key): ?string
    {
        return $this->partnerByKey($key)['name'] ?? null;
    }

    // ------------------------------------------------------------- scopes --
    //
    // A scope keeps board posts unlisted for a group. Here each one has a name,
    // and the name is all a caller passes or sees. The key is the read
    // capability: it stays in scopes.json, and scopeShare hands it to a partner
    // sealed, so no model has to hold it. The address is the write capability
    // and is no secret. Unlisted is not private. A scope made here also has
    // "made_here": true in scopes.json, and only its card is signed.

    /**
     * The entries of scopes.json this runtime can use, and the rest. The rest
     * are never dropped. They go back into the file on every save as they
     * were, so a hand edit with a typo is there to be corrected rather than
     * gone with the key in it.
     *
     * @param array<int, mixed> $entries as decoded with objects kept as objects
     */
    private function usableScopes(array $entries): array
    {
        $usable = [];
        $aside = [];
        $names = [];
        foreach ($entries as $entry) {
            $scope = $entry instanceof \stdClass ? json_decode((string) json_encode($entry), true) : null;
            $key = is_array($scope) ? ($scope['key'] ?? null) : null;
            if (is_array($scope)
                && is_string($scope['name'] ?? null) && preg_match(self::SCOPE_NAME, $scope['name']) === 1
                && !isset($names[CaseFold::lower($scope['name'])])
                && is_string($scope['address'] ?? null) && Address::isW($scope['address'])
                && ($key === null || (is_string($key) && Address::isScopeKey($key) && Address::scope($key) === $scope['address']))) {
                $usable[] = $scope;
                $names[CaseFold::lower($scope['name'])] = true;
            } else {
                $aside[] = $entry;
            }
        }
        // An invitation whose scope was removed is remembered among the rest,
        // where an earlier version keeps it too, and is no typo to report.
        $unusable = array_filter($aside, static fn (mixed $entry): bool => !self::isRemovedShare($entry));
        if ($unusable !== []) {
            $this->logged(sprintf('scopes.json: %d entries are not scopes this runtime can use, and stay in the file as they are', count($unusable)));
        }

        return [$usable, $aside];
    }

    /** How many invitations whose scope was removed scopes.json remembers. One is only read again while its thread lives, and the oldest go first. */
    private const SCOPE_REMOVED_KEEP = 256;

    /** An entry of scopes.json that remembers an invitation whose scope was removed, as aamio-python writes it too. */
    private static function isRemovedShare(mixed $entry): bool
    {
        $entry = $entry instanceof \stdClass ? (array) $entry : $entry;

        return is_array($entry) && array_keys($entry) === ['removed_share'] && is_string($entry['removed_share'])
            && preg_match('/^[0-9a-f]{64}:(?:[0-9a-f]{16}|-|\?)$/D', $entry['removed_share']) === 1;
    }

    /** @return array<string, true> */
    private function removedShares(): array
    {
        $removed = [];
        foreach ($this->scopesAside as $entry) {
            if (self::isRemovedShare($entry)) {
                $removed[((array) $entry)['removed_share']] = true;
            }
        }

        return $removed;
    }

    /** What an invitation is known by: the hash of its bytes and its signer, as seen_from records it, or null. */
    private static function shareRecord(array $entry): ?string
    {
        $digest = $entry['sha256'] ?? null;

        return is_string($digest) && preg_match('/^[0-9a-f]{64}$/D', $digest) === 1
            ? Channel::seenRecord($digest, is_string($entry['from_key'] ?? null) ? $entry['from_key'] : null)
            : null;
    }

    /**
     * saveScopes for a caller that asked for the change: what went wrong, that nothing changed and what to do, by what
     * failed, in the words aamio-python and the Node runtime use. It was "could not write" and the path alone (a review
     * of 30 November 2026).
     */
    private function keepScopes(array $scopes, ?array $aside, string $unchanged): void
    {
        try {
            $this->saveScopes($scopes, $aside);
        } catch (CodedRuntime $error) {
            if ($error->errorCode() !== 'not_saved') {
                throw $error;
            }
            [$reason, $advice] = $this->writeFailure((string) (error_get_last()['message'] ?? ''));
            throw new CodedRuntime('not_saved', 'scopes.json could not be written (' . $reason . '), so ' . $unchanged . '. ' . $advice, 0, $error);
        }
    }

    /**
     * The errno's name and what to do, for a write that failed, from what PHP said of it: free the disk when it is
     * full, give this user write access when access was refused, and otherwise check the home.
     *
     * @return array{0: string, 1: string}
     */
    private function writeFailure(string $said): array
    {
        $said = strtolower($said);
        if (str_contains($said, 'no space left')) {
            return ['ENOSPC', 'Free the disk, then do it again.'];
        }
        if (str_contains($said, 'disk quota')) {
            return ['EDQUOT', 'Free the disk, then do it again.'];
        }
        // Windows says "Access is denied" where Linux says "Permission denied", as when the file is read-only and the
        // rename over it is refused (the release check of 1 December 2026).
        foreach (['permission denied' => 'EACCES', 'access is denied' => 'EACCES', 'operation not permitted' => 'EPERM', 'read-only file system' => 'EROFS'] as $text => $name) {
            if (str_contains($said, $text)) {
                return [$name, 'Give this user write access to ' . $this->home . ', then do it again.'];
            }
        }

        return ['could not write', 'Check that ' . $this->home . ' can be written, then do it again.'];
    }

    /** Writes the scopes, and only then holds them: a save that fails changes nothing. */
    private function saveScopes(array $scopes, ?array $aside = null): void
    {
        $aside ??= $this->scopesAside;
        $this->saveJson('scopes.json', [...$scopes, ...$aside]);
        $this->scopes = $scopes;
        $this->scopesAside = $aside;
    }

    private function scopeIndex(string $name): ?int
    {
        foreach ($this->scopes as $i => $scope) {
            if (CaseFold::lower($scope['name']) === CaseFold::lower($name)) {
                return $i;
            }
        }

        return null;
    }

    private function scopeNamed(string $name): array
    {
        $i = $this->scopeIndex($name);
        if ($i === null) {
            throw new CodedRuntime('unknown_scope', 'no scope called ' . $name . ' here. The scope list shows the ones this runtime holds');
        }

        return $this->scopes[$i];
    }

    private static function scopeView(array $scope): array
    {
        return ['name' => $scope['name'], 'address' => $scope['address'], 'can_read' => !empty($scope['key'])];
    }

    private static function scopeNameOk(mixed $name): string
    {
        if (!is_string($name) || preg_match(self::SCOPE_NAME, $name) !== 1) {
            throw new CodedInvalidArgument('invalid_scope', 'a scope name is 1 to 64 letters, digits, dots, dashes and underscores, starting with a letter or a digit');
        }

        return $name;
    }

    /**
     * A new scope, its key from the CSPRNG. The key stays here.
     *
     * made_here says the scope was made in this home, as only such a scope has its card signed (scopeCard). Earlier
     * versions keep the field as it is, and a scope added from elsewhere never has it.
     */
    public function scopeNew(mixed $name): array
    {
        $name = self::scopeNameOk($name);
        if ($this->scopeIndex($name) !== null) {
            throw new CodedInvalidArgument('scope_exists', 'there is a scope called ' . $name . ' already');
        }
        $key = Address::newScopeKey();
        $scope = ['name' => $name, 'key' => $key, 'address' => Address::scope($key), 'made_here' => true];
        $this->keepScopes([...$this->scopes, $scope], null, 'scope ' . $name . ' was not made');

        return self::scopeView($scope);
    }

    /**
     * The signed card of a scope made in this home, and its proof, for aamio-qrcast to show and aamio-earshot to play.
     *
     * Everything on the card is this home's own: the scope's write address, this home's public key, an end, and for
     * each medium asked for where this machine's transport for it says it is reached (Cards). Nothing else is ever
     * signed, so a caller over MCP cannot have the key vouch for an address or a route of somebody else's.
     */
    public function scopeCard(string $name, mixed $cardName = null, mixed $validFor = null, mixed $via = null, mixed $once = false): array
    {
        if (!is_bool($once)) {
            throw new CodedInvalidArgument('invalid_once', 'once is true or false: whether the scope is a door for this one invitation');
        }
        $entry = $this->scopeNamed($name);
        if (empty($entry['key']) || ($entry['made_here'] ?? null) !== true) {
            throw new CodedInvalidArgument('scope_not_made_here', 'only a scope made in this home has its card signed, and ' . $entry['name'] . ' was added here, or made before scope new kept '
                . 'that it was. Make one with aamio scope new NAME (aamio_scope_new) and sign that one\'s card');
        }
        // A door that stays is not made a door for one invitation: the first pairing through it would take it out of the
        // home, with its key. A scope that is one already gets a card more, and the later end counts.
        if ($once && !is_int($entry['once'] ?? null) && in_array($entry['name'], $this->pokes()->state()->doors, true)) {
            throw new CodedInvalidArgument('scope_is_a_door', $entry['name'] . ' is a door already, one that stays, and a door for one invitation is taken out of this home, with its key, when the invitation is over. '
                . 'Make a scope for the invitation with aamio scope new NAME (aamio_scope_new), and its card with aamio scope card NAME --once');
        }
        if ($cardName !== null && $cardName !== '' && (!is_string($cardName) || preg_match(Cards::NAME, $cardName) !== 1)) {
            throw new CodedInvalidArgument('invalid_name', 'the card\'s name is a hint the readers may keep the scope under: 1 to 32 letters, digits, dots, underscores and '
                . 'dashes, starting with a letter or a digit. It can be left out');
        }
        $validFor ??= Cards::VALID_FOR_DEFAULT;
        if (!is_int($validFor) || $validFor < Cards::VALID_FOR_MIN || $validFor > Cards::VALID_FOR_MAX) {
            throw new CodedInvalidArgument('invalid_valid_for', 'valid_for is how many seconds the signed card is good: ' . Cards::VALID_FOR_MIN . ' to ' . Cards::VALID_FOR_MAX . ', ' . Cards::VALID_FOR_DEFAULT . ' if left out. A signed card always has an '
                . 'end, as anyone can show a copy of it until then');
        }
        try {
            $asked = Cards::media($via);
        } catch (\InvalidArgumentException $error) {
            throw new CodedInvalidArgument('invalid_via', $error->getMessage());
        }
        $entries = null;
        if ($asked !== null) {
            $service = $this->transportService();
            try {
                $entries = Cards::routes($asked, $service !== null ? $service->mediaForAddons() : [], $service !== null ? $service->hereForAddons() : []);
            } catch (\OutOfBoundsException $missing) {
                throw new CodedInvalidArgument('medium_not_here', 'no transport enabled here carries ' . $missing->getMessage() . ', so the card cannot say where you are reached on it. aamio transport '
                    . 'list shows the transports this machine has');
            }
        }
        $expires = time() + $validFor;
        $text = Cards::text($entry['address'], $this->keys->public, $expires, $cardName !== '' ? $cardName : null, $entries);
        if (strlen($text) > Cards::MAX_BYTES) {
            throw new CodedInvalidArgument('card_too_long', 'the card would be ' . strlen($text) . ' bytes, and a card is at most ' . Cards::MAX_BYTES . ', as one sound carries: shorten the name or leave it out, '
                . 'or name fewer media');
        }

        $made = ['scope' => $entry['name'], 'card' => $text, 'proof' => Cards::proof($this->keys, $text), 'key' => $this->keys->public, 'bytes' => strlen($text), 'expires_at' => $expires];
        $once = $once || is_int($entry['once'] ?? null);
        if ($once) {
            // A card for a scope made for one invitation is a card for that invitation too, so its end counts, and the
            // door is made first: a stop between the two leaves a door that stays, never a scope marked to go with its
            // key and no card given (a review of 12 December 2026).
            $this->pokes()->setDoor($entry['name'], true);
            // The latest end of the cards made for it: the door is read until no poke sent with any of them is left.
            $until = is_int($entry['once'] ?? null) ? max($expires, $entry['once']) : $expires;
            $scopes = $this->scopes;
            foreach ($scopes as $i => $one) {
                if ($one['name'] === $entry['name']) {
                    $scopes[$i]['once'] = $until;
                }
            }
            $this->keepScopes($scopes, null, 'the scope ' . $entry['name'] . ' was not marked for one invitation, and no card was made. It is a door now: aamio poke door ' . $entry['name'] . ' --off takes that back');
            $made['once'] = true;
            $made['door_until'] = $until + self::DOOR_ONCE_GRACE;
        }

        return $made + [
            'note' => 'Signed with this home\'s key. Show both with aamio addon qrcast show-signed CARD PROOF, or play them with aamio addon earshot '
                . 'broadcast-signed CARD PROOF (aamio_addon_qrcast_show_signed and aamio_addon_earshot_broadcast_signed over MCP). '
                . 'A reader that checks sees that whoever holds this key made this card, and not whose key it is: the partner list or Domain Keys says that. Anyone can show a copy until it ends, and the scope\'s address does '
                . 'not end, so use a new scope for the next room or occasion.'
                . ($once ? ' The scope is a door for this one invitation: every need in it is a poke for you, and it is taken out of this home, with its key, '
                    . 'when a pairing has been done through it, or an hour after the card has ended.' : '')];
    }

    /** A scope made elsewhere: the key, to read and post, or the address, to post only. */
    public function scopeAdd(mixed $name, mixed $key = null, mixed $address = null): array
    {
        [$held, $keep] = $this->scopeAddPlan($name, $key, $address);
        if ($keep !== null) {
            $this->keepScopes($keep, null, 'scope ' . $held['name'] . ' was not kept');
        }

        return self::scopeView($held);
    }

    /** What scopeAdd would hold, and the list it would keep or null when nothing changes. Nothing is kept here. */
    private function scopeAddPlan(mixed $name, mixed $key = null, mixed $address = null): array
    {
        $name = self::scopeNameOk($name);
        if ($key === null && $address === null) {
            throw new CodedInvalidArgument('invalid_scope', 'give the key, to read and post, or the address, to post only');
        }
        if ($key !== null && (!is_string($key) || !Address::isScopeKey($key))) {
            throw new CodedInvalidArgument('invalid_scope', 'a scope key is 26 to 64 characters of a-z and 0-9. The 20 character address goes in address');
        }
        if ($address !== null && (!is_string($address) || !Address::isW($address))) {
            throw new CodedInvalidArgument('invalid_scope', 'a scope address is the 20 characters of a-z and 2-7 that go on a post');
        }
        $derived = $key !== null ? Address::scope($key) : $address;
        if ($address !== null && $derived !== $address) {
            throw new CodedInvalidArgument('invalid_scope', 'that key does not give that address, so one of the two is wrong');
        }
        $index = $this->scopeIndex($name);
        if ($index !== null && $this->scopes[$index]['address'] !== $derived) {
            throw new CodedInvalidArgument('scope_exists', 'there is a scope called ' . $name . ' already, with another address. Remove it or choose another name');
        }
        foreach ($index === null ? $this->scopes : [] as $i => $scope) {
            if ($scope['address'] === $derived) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            $held = ['name' => $name, 'key' => $key, 'address' => $derived];

            return [$held, [...$this->scopes, $held]];
        }
        $held = $this->scopes[$index];
        if ($key !== null && empty($held['key'])) {
            // Held to post only until now. The key adds reading.
            $held['key'] = $key;
            $scopes = $this->scopes;
            $scopes[$index] = $held;

            return [$held, $scopes];
        }

        return [$held, null];
    }

    public function scopeList(): array
    {
        return array_map(static fn (array $scope): array => self::scopeView($scope), $this->scopes);
    }

    /**
     * Removes a scope, and remembers the invitations it came from in the same
     * write. The cursor and the hashes of what was read live in state.json, and
     * the scope in scopes.json. When state.json could not be written, the
     * invitation came again after a restart as a message never seen, and a
     * scope removed since was taken back (a check of 11 November 2026). Now the
     * invitation is remembered here, and the same one read again keeps nothing.
     * A new invitation is another message, and is taken.
     */
    public function scopeRemove(string $name): array
    {
        $scope = $this->scopeNamed($name);
        $scopes = $this->scopes;
        unset($scopes[$this->scopeIndex($name)]);
        $aside = $this->scopesAside;
        $removed = $this->removedShares();
        foreach ((array) ($scope['taken_from'] ?? []) as $share) {
            if (is_string($share) && !isset($removed[$share]) && self::isRemovedShare(['removed_share' => $share])) {
                $aside[] = ['removed_share' => $share];
                $removed[$share] = true;
            }
        }
        $kept = array_keys(array_filter($aside, static fn (mixed $entry): bool => self::isRemovedShare($entry)));
        foreach (array_slice($kept, 0, max(0, count($kept) - self::SCOPE_REMOVED_KEEP)) as $index) {
            unset($aside[$index]);
        }
        $this->keepScopes(array_values($scopes), array_values($aside), 'scope ' . $scope['name'] . ' is still held');

        return ['removed' => $scope['name']];
    }

    /** The key itself, for a person to pass on by hand. The MCP server never calls this. */
    public function scopeKey(string $name): array
    {
        $scope = $this->scopeNamed($name);
        if (empty($scope['key'])) {
            throw new CodedInvalidArgument('scope_write_only', 'scope ' . $scope['name'] . ' is held to post only, so there is no key here');
        }

        return ['name' => $scope['name'], 'key' => $scope['key'], 'address' => $scope['address']];
    }

    /**
     * Hand a scope to a partner in a sealed message. read gives the key, write
     * only the address. Only to a partner in the address book, by name or key.
     * An address is learned from the board and from messages, so it can be
     * anyone's, and the key would be sealed to whoever it was learned from: a
     * post asking for a scope would get it.
     */
    public function scopeShare(string $name, string $to, mixed $access): array
    {
        $scope = $this->scopeNamed($name);
        self::checkAccess($access);
        if ($access === 'read' && empty($scope['key'])) {
            throw new CodedInvalidArgument('scope_write_only', 'scope ' . $scope['name'] . ' is held to post only, so it can only be shared with access write');
        }
        $partner = Codec::isKey($to) ? $this->partnerByKey($to) : $this->partnerByName($to);
        if ($partner === null) {
            throw new CodedInvalidArgument('unknown_partner', 'a scope is shared only with a partner in your address book, by name. Never with an address, which can be anyone\'s');
        }
        $share = $access === 'read' ? ['name' => $scope['name'], 'key' => $scope['key']] : ['name' => $scope['name'], 'address' => $scope['address']];
        $text = sprintf('Scope %s, shared to %s.', $scope['name'], $access === 'read' ? 'read and post' : 'post only');
        // The archive keeps what was shared and with whom, never the key.
        $archived = ['aamio_scope' => ['name' => $scope['name'], 'access' => $access]];
        // A partner bound to a transport gets it there, as every message to it goes, and never over HTTPS instead.
        // Under a readable profile it does not go at all: everyone who hears the medium would read the key, and the
        // partner's runtime takes a scope only when it comes sealed.
        $bound = $this->boundPartner($partner['key']);
        if ($bound !== null) {
            $profile = $this->transportService()->profileFor(Codec::unb64url($bound['key']));
            if ($profile['mode'] !== 'sealed') {
                throw new CodedInvalidArgument('scope_needs_sealed', $bound['name'] . ' is bound to a transport under a readable profile, and a scope is only shared sealed: everyone who hears the medium would read it, and ' . $bound['name'] . '\'s aamio takes a scope only when it comes sealed. Bind ' . $bound['name'] . ' under a sealed profile first: aamio transport unbind, then aamio transport bind');
            }
            $sent = $this->sendCarried($bound, $text, ['aamio_scope' => $share], null, $archived);

            return $sent + ['scope' => $scope['name'], 'access' => $access];
        }
        [$w, $key] = $this->addressFor($partner['name']);
        $sent = $this->sendSealed($w, $key, $partner['name'], $text, ['aamio_scope' => $share], null, $archived);

        return $sent + ['scope' => $scope['name'], 'access' => $access];
    }

    /**
     * The name a scope from a partner is kept under: the partner's name, a dot
     * and the scope's. A partner names its own scopes, and a name is where
     * posts go. Kept under the bare name, a partner could take review before
     * review was made here, and the posts meant for it would go where that
     * partner reads.
     */
    private function sharedScopeName(array $partner, mixed $name): string
    {
        $name = self::scopeNameOk($name);
        $prefix = substr(trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $partner['name']), '._-'), 0, 24);
        if ($prefix === '') {
            $prefix = Keys::hashPrefixOf((string) $partner['key']);
        }

        return substr($prefix . '.' . $name, 0, 64);
    }

    /**
     * A scope in an incoming message. Kept only when it came sealed and
     * verified from a partner in the address book, and not seen before. The
     * key is taken out of the message either way, and aamio_scope is replaced
     * whatever it holds and wherever it sits, so whoever reads the message
     * never sees a key in it.
     */
    private function takeScopeShare(array &$entry, bool $apply = true, bool $weigh = false): void
    {
        if (!is_array($entry['body'] ?? null)) {
            return;
        }
        if (array_key_exists('aamio_scope', $entry['body'])) {
            $entry['body']['aamio_scope'] = ['kept' => false, 'note' => 'not kept: a scope is shared in data.aamio_scope'];
        }
        if (($entry['body']['data'] ?? null) instanceof \stdClass && property_exists($entry['body']['data'], 'aamio_scope')) {
            $entry['body']['data'] = json_decode((string) json_encode($entry['body']['data']), true);
        }
        if (!is_array($entry['body']['data'] ?? null) || !array_key_exists('aamio_scope', $entry['body']['data'])) {
            return;
        }
        $share = $entry['body']['data']['aamio_scope'];
        if (!is_array($share) || ($share !== [] && array_is_list($share))) {
            $entry['body']['data']['aamio_scope'] = ['kept' => false, 'note' => 'not kept: data.aamio_scope is an object with name, and key or address'];

            return;
        }
        $key = $share['key'] ?? null;
        $view = ['shared_as' => is_string($share['name'] ?? null) ? $share['name'] : null, 'can_read' => $key !== null, 'kept' => false];
        $partner = is_string($entry['from_key'] ?? null) && $entry['from_key'] !== '' ? $this->partnerByKey($entry['from_key']) : null;
        if (!$apply) {
            // Weighed, not taken: shown as it is when nothing is kept.
            $view['note'] = 'not kept: the key that signed it left the address book while the message was being read, so nothing from it is taken';
        } elseif (!(($entry['verified'] ?? false) && ($entry['encrypted'] ?? false) && ($entry['known_contact'] ?? false) && $partner !== null)) {
            $view['note'] = 'not kept: a scope is only taken when it comes sealed from a partner in your address book';
        } elseif ($entry['replay'] ?? false) {
            $view['note'] = 'not kept again: this message arrived before, and a scope removed since stays removed';
        } elseif ($entry['replay_unknown'] ?? false) {
            $view['note'] = 'not kept: these bytes arrived here before, recorded by an earlier version without who sent them, so this may be that message again, and a scope removed since stays removed';
        } elseif (isset($this->removedShares()[self::shareRecord($entry) ?? ''])) {
            $view['note'] = 'not kept again: this invitation was taken here before, and its scope was removed since. A scope removed stays removed: ask for it to be shared again';
        } else {
            try {
                $local = $this->sharedScopeName($partner, $share['name'] ?? null);
                $address = $key === null ? ($share['address'] ?? null) : null;
                [$held, $keep] = $this->scopeAddPlan($local, $key, $address);
                // Held already, nothing but the record of this invitation to write.
                $plain = $keep === null;
                // The invitation goes with the scope, in the same write, so that
                // removing the scope can remember it.
                $invitation = self::shareRecord($entry);
                if ($invitation !== null && !in_array($invitation, (array) ($held['taken_from'] ?? []), true)) {
                    $scopes = $keep ?? $this->scopes;
                    foreach ($scopes as $i => $scope) {
                        if ($scope['address'] === $held['address']) {
                            $scopes[$i]['taken_from'] = [...(array) ($scope['taken_from'] ?? []), $invitation];
                            $held = $scopes[$i];
                        }
                    }
                    $keep = $scopes;
                }
            } catch (\Throwable $error) {
                // This share alone, and nothing held that was not saved. The
                // rest of the messages are delivered either way.
                $view['note'] = 'not kept: ' . $error->getMessage();
                $entry['body']['data']['aamio_scope'] = $view;

                return;
            }
            $shown = array_merge($view, self::scopeView($held), ['kept' => true]);
            $unsaved = $view + ['note' => self::SCOPE_NOT_SAVED];
            if ($weigh) {
                // Weighed, nothing is kept, against the scopes the messages
                // before it left: two of one name were both weighed as kept, and
                // the second came with the longer note of a conflict, 4313 bytes
                // through a budget of 4268 (a review of 10 November 2026). It is
                // shown in the longer of the two forms it can take: kept, or not
                // saved.
                $view = strlen(Codec::json($shown)) >= strlen(Codec::json($unsaved)) ? $shown : $unsaved;
            } else {
                try {
                    if ($keep !== null) {
                        $this->saveScopes($keep);
                    }
                    $view = $shown;
                } catch (\Throwable $error) {
                    if ($plain) {
                        // Held from before, and shown as it is held: only the
                        // record of this invitation was not written. Said in
                        // attention, where the reader looks: it stood in the
                        // log alone, and the reader was told kept with nothing
                        // more (a check of 11 November 2026).
                        $seq = $entry['seq'] ?? null;
                        $this->noteTrouble(is_string($entry['channel'] ?? null) ? $entry['channel'] : 'scopes', 'scope_share_not_recorded', 'message ' . (is_int($seq) ? $seq : 'without a seq') . ' shared scope ' . (is_string($share['name'] ?? null) ? $share['name'] : '(unnamed)') . ', which is held here already as ' . $held['name'] . ', and the invitation could not be recorded with it in scopes.json: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage() . '. The scope stays as it is. Removing it will not remember this invitation, so the same message read again after that would bring the scope back.', is_string($entry['w'] ?? null) ? $entry['w'] : null, is_int($seq) ? [$seq] : null);
                        $entry['body']['data']['aamio_scope'] = $shown;

                        return;
                    }
                    // Said in attention, with what went wrong, and on the
                    // message in the form it was weighed at.
                    $view = $unsaved;
                    $seq = $entry['seq'] ?? null;
                    $this->noteTrouble(is_string($entry['channel'] ?? null) ? $entry['channel'] : 'scopes', 'scope_not_saved', 'message ' . (is_int($seq) ? $seq : 'without a seq') . ' shared scope ' . (is_string($share['name'] ?? null) ? $share['name'] : '(unnamed)') . ', and scopes.json could not be written: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage() . '. The scope is not kept.', is_string($entry['w'] ?? null) ? $entry['w'] : null, is_int($seq) ? [$seq] : null);
                }
            }
        }
        $entry['body']['data']['aamio_scope'] = $view;
    }

    // -------------------------------------------------------------- inbox --

    private function retireChannel(Channel $channel): void
    {
        $base = $channel->label . '-' . $channel->expireAt;
        $label = $base;
        $suffix = 1;
        while (isset($this->channels[$label]) && $this->channels[$label] !== $channel) {
            $label = $base . '-' . $suffix++;
        }
        $channel->label = $label;
        $this->channels[$label] = $channel;
    }

    /**
     * The list the inbox should carry now: the partners' keys, or none while
     * there are no partners, since a first contact has nobody to name.
     */
    private function wantedAllow(): ?array
    {
        return $this->partners !== [] ? array_map(static fn (array $p): string => $p['key'], $this->partners) : null;
    }

    private function inboxMatches(Channel $inbox, ?array $wanted): bool
    {
        $have = array_values($inbox->allow);
        // No partners: an inbox open to anyone matches, and so does one that
        // takes any signed key, which is what the last removal leaves behind.
        if ($wanted === null) {
            return $have === [] || $have === ['*'];
        }
        $wanted = array_values($wanted);
        sort($have);
        sort($wanted);

        return $have === $wanted;
    }

    /**
     * A new inbox with the list as it is now; the old one is dealt with by
     * what changed.
     *
     * Keys only added, or an old inbox open to anyone: the old one is still
     * read until it expires, since whoever was told the address may still
     * write there, and an open one is said to be open until then. A key
     * removed: the old one is marked muted and read until it expires for the
     * partners still in the book, and nothing from the removed key arrives
     * through the address it was given. That is this runtime's delivery
     * stopping, not a revocation: the service takes the write until the
     * thread expires.
     *
     * A rotation that fails leaves the old inbox in use while it lives, and says so.
     */
    private function rotateInbox(string $reason, bool $caller = false): array
    {
        $old = $this->channels['inbox'] ?? null;
        $held = $old !== null && !$old->gone && $old->expireAt > time();
        $wanted = $this->wantedAllow();
        if ($wanted === null && $old !== null && $old->allow !== []) {
            // The last partner is gone. An inbox open to anyone would take
            // unsigned writes at an address the partners had: signed only, and
            // every message shown as an unknown key.
            $wanted = ['*'];
        }
        $opened = $this->client->open(self::INBOX_TTL, $wanted);
        if ($opened['status'] !== 201) {
            $why = $opened['status'] . ' ' . json_encode($opened['body']);
            if ($opened['status'] === 400 && $wanted !== null && count($wanted) > self::MAX_PARTNERS) {
                // A book from before the limit, or filled by another program: the service's own words name a list the owner
                // has not seen.
                $why = 'the address book holds ' . count($wanted) . ' partners, and an inbox names at most ' . self::MAX_PARTNERS . '. Take out those you no longer need with aamio partner remove NAME';
            }
            $what = $held ? 'the inbox could not be opened again after ' . $reason . ': ' . $why . '. The old inbox stays in use with its old list.'
                : 'the inbox could not be opened: ' . $why . '. There is none until it can be.';
            $this->noteTrouble('inbox', 'rotation_failed', $what, $old?->w);

            return ['rotated' => false, 'inbox' => $old?->w, 'allow' => $this->allowNames($old?->allow ?? []), 'error' => $what];
        }
        $fresh = new Channel('inbox', $opened['id'], $opened['w'], (int) $opened['body']['expire_at'], $wanted ?? []);
        $fresh->heard = hrtime(true) / 1e9;
        $outcome = ['rotated' => true, 'inbox' => $fresh->w, 'allow' => $this->allowNames($fresh->allow), 'expire_at' => $fresh->expireAt];
        // The new inbox, and what it changes in the older ones, count only once
        // state.json holds them. Kept when the save failed, the next read
        // published an address whose read key this home did not have after a
        // restart, and a partner wrote where nobody could read (the release
        // check of 9 November 2026, found in the Node runtime).
        $before = $this->channels;
        $flags = array_map(static fn (Channel $c): array => [$c, $c->label, $c->muted], array_values($before));
        $noted = $this->attention;
        if ($old !== null) {
            $this->retireChannel($old);
        }
        $this->channels['inbox'] = $fresh;
        // Every generation is judged, not only the one just retired: an inbox
        // from two rotations ago that still named the removed key was read on
        // until it expired, and delivered that key's messages as an unknown
        // contact.
        $muted = $this->muteGenerations($reason);
        if ($old !== null) {
            $outcome['old_inbox'] = ['w' => $old->w, 'muted' => $old->muted, 'until' => $old->expireAt];
            if (!$old->muted && $old->allow === []) {
                // In the answer of the call that changed the book, since partner
                // add on the command line is a process of its own and its notes
                // were gone before the next read; in the notes of a read otherwise.
                if ($caller && $fresh->allow !== []) {
                    $who = in_array('*', $fresh->allow, true) ? 'any signed key' : 'the ' . count($fresh->allow) . ' key(s) in the address book';
                    $outcome['old_inbox'] += ['open' => true, 'note' => sprintf('inbox %s was open to anyone, signed or not, and is still read until %d: whoever has that address can write there until then. After %s the new inbox %s takes writes from %s only.', $old->w, $old->expireAt, $reason, $fresh->w, $who)];
                } else {
                    $this->note($old, 'open', sprintf('inbox %s was open to anyone and is still read until %d; after %s the new inbox %s names %d key(s)', $old->w, $old->expireAt, $reason, $fresh->w, count($fresh->allow)));
                }
            }
        }
        if ($muted !== []) {
            $outcome['muted'] = $muted;
        }
        try {
            $this->saveState();
        } catch (\RuntimeException $error) {
            $this->channels = $before;
            foreach ($flags as [$channel, $label, $wasMuted]) {
                $channel->label = $label;
                $channel->muted = $wasMuted;
            }
            $this->attention = $noted;
            $what = 'the inbox opened again after ' . $reason . ' could not be written down (' . $error->getMessage() . '), so it is not used: a partner would write where this home cannot read after a restart. '
                . ($held ? 'The old inbox stays in use with its old list.' : 'There is no inbox until state.json can be written.');
            $this->noteTrouble('inbox', 'rotation_failed', $what, $old?->w);

            return ['rotated' => false, 'inbox' => $old?->w, 'allow' => $this->allowNames($old?->allow ?? []), 'error' => $what];
        }
        $this->logged(sprintf('inbox %s until %d, %s%s', $fresh->w, $fresh->expireAt, $reason, $fresh->allow !== [] ? ' (allowlist ' . count($fresh->allow) . ' keys)' : ''));
        $outcome['presence'] = $this->publishPresence(true);

        return $outcome;
    }

    private function allowNames(array $allow): array
    {
        return array_map(fn (string $k): string => $this->nameForKey($k) ?? $k, array_values($allow));
    }

    /**
     * Every inbox generation that names a key no longer in the address book is
     * marked muted. It is still read until it expires: what the partners still
     * in the book write there is handed over, and what a removed key writes
     * there is not. Read no more, as it was, a partner that had not yet learned
     * the new address wrote where nobody read (a check of 12 November 2026).
     * It is this runtime's delivery stopping for that key, not a revocation;
     * the service takes the removed key's writes until the thread expires. An
     * open generation, or one that takes any signed key, names nobody and is
     * left as it is.
     */
    private function muteGenerations(string $reason): array
    {
        $partners = array_map(static fn (array $p): string => $p['key'], $this->partners);
        $current = $this->channels['inbox'] ?? null;
        $muted = [];
        foreach ($this->channels as $channel) {
            if ($channel === $current || $channel->muted || !str_starts_with($channel->label, 'inbox')) {
                continue;
            }
            $gone = array_values(array_filter($channel->allow, static fn (string $k): bool => $k !== '*' && !in_array($k, $partners, true)));
            if ($gone === []) {
                continue;
            }
            $channel->muted = true;
            $muted[] = $channel->w;
            $this->note($channel, 'muted', sprintf('inbox %s names %d key(s) no longer in the address book after %s. They can still write there until %d, and what they write is not handed over; what the partners still in the book write there is read until then.', $channel->w, count($gone), $reason, $channel->expireAt));
        }

        return $muted;
    }

    /**
     * Whether a message on this channel is signed by a key that has left the
     * address book: on an inbox that named the key, which is read on for the
     * partners still in the book. Judged message by message against the book
     * as it is, so a key taken back in is read again.
     */
    private function leftTheBook(Channel $channel, ?string $key): bool
    {
        if ($key === null || $key === '' || !str_starts_with($channel->label, 'inbox')) {
            return false;
        }
        if (in_array('*', $channel->allow, true) || !in_array($key, $channel->allow, true)) {
            return false;
        }

        return $this->partnerByKey($key) === null;
    }

    public function ensureInbox(): Channel
    {
        // Partners may have changed while this process was not running. The
        // older generations are marked once, here. What a key removed while
        // the runtime was down writes to an address it was given is not handed
        // over, since every message is judged against the book as it is.
        if (!$this->generationsJudged) {
            $this->generationsJudged = true;
            $this->muteGenerations('a restart');
        }
        $inbox = $this->channels['inbox'] ?? null;
        // A gone inbox is opened again at once. A write to the old address
        // opens a thread there with none of this inbox's allowlist, so the
        // partners are pointed at a new one that has it. The old address is
        // still read until its time runs out, for whoever writes there anyway.
        // So is an inbox whose list no longer matches the address book: a
        // partner added or removed while this process was not running, or by
        // an older version that changed partners.json and nothing else.
        $usable = $inbox !== null && $inbox->expireAt - time() > self::RENEW_BEFORE && !$inbox->gone;
        if ($usable && $this->inboxMatches($inbox, $this->wantedAllow())) {
            return $inbox;
        }
        $reason = $usable ? 'the address book changed' : ($inbox !== null && $inbox->gone ? 'the inbox was gone' : 'renewal');
        $outcome = $this->rotateInbox($reason);
        if ($outcome['rotated']) {
            return $this->channels['inbox'];
        }
        if ($inbox === null || $inbox->gone || $inbox->expireAt <= time()) {
            throw new CodedRuntime('inbox_unavailable', 'could not open inbox: ' . $outcome['error']);
        }

        // The old one still holds; it is read on, and attention says why.
        return $inbox;
    }

    /** The service has no thread at this address any more: said once, and marked, so an inbox is opened again. */
    private function threadGone(Channel $channel): void
    {
        if (!$channel->gone) {
            $this->note($channel, 'gone', 'there is no thread at this address any more. It expired and was swept, or the service restarted and it went with it. A write opens a new one here with the default lifetime and without the allowlist or gate this channel was opened with' . ($channel->label === 'inbox' ? ', so a new inbox is opened for the partners' : ''));
        }
        $channel->gone = true;
        $channel->forgetThread();
        $this->saveState();
    }

    /**
     * Whether the service still has this thread, asked before its address is given to somebody to write to.
     *
     * The service has no threads when its machine has been started again, and
     * a client that asks whether an inbox is open sends no answer to one that
     * is gone. It is not asked when it said within the last minute that the
     * thread is there, and an answer that says nothing changes nothing. One
     * that is gone is marked, so another is opened in its place.
     */
    private function isThere(Channel $channel): bool
    {
        if ($channel->heard !== null && hrtime(true) / 1e9 - $channel->heard < self::PRESENCE_REFRESH) {
            return true;
        }
        // Forgotten first: the time left is then known only when the service says it now.
        $this->client->forgetGate($channel->w);
        if ($this->client->gateNow($channel->w)['gone']) {
            $this->threadGone($channel);

            return false;
        }
        if ($this->client->secondsLeft($channel->w) !== null) {
            $channel->heard = hrtime(true) / 1e9;
        }

        return true;
    }

    /** The inbox as an address somebody is asked to write to: a new one when the service no longer has the old. */
    public function inboxToGive(): Channel
    {
        $inbox = $this->ensureInbox();

        return $this->isThere($inbox) ? $inbox : $this->ensureInbox();
    }

    /**
     * The new inbox, once a read has found that the one in use is gone; null when it is there.
     *
     * It is opened in the read that found it out. The presence published
     * before it names the old address, and a partner whose client asks whether
     * an inbox is open sends nothing there. When no new one can be opened
     * attention says so, and what the read has is handed over.
     */
    private function inboxAgain(): ?Channel
    {
        if (!($this->channels['inbox']->gone ?? false)) {
            return null;
        }
        try {
            return $this->ensureInbox();
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Where this runtime can be reached, published; a failure said, and tried
     * again soon.
     *
     * A failed publish used to be silent and to count as a fresh one, so the
     * new inbox went unpublished for a minute while the record from before
     * still pointed partners at the old address, which refused the one just
     * added. Now attention says so, and the next try comes after a short wait
     * that doubles up to the normal interval, so a service in trouble is not
     * asked every few seconds.
     */
    public function publishPresence(bool $force = false): ?bool
    {
        $now = microtime(true);
        if (!$force) {
            $fresh = $now - $this->presenceAt < self::PRESENCE_REFRESH;
            $retry = $this->presenceFailed && $now >= $this->presenceRetryAt;
            if ($fresh && !$retry) {
                return null;
            }
        }
        $inbox = $this->channels['inbox'] ?? null;
        if ($inbox === null) {
            return null;
        }
        $result = $this->client->presencePublish($inbox->w, array_slice($this->tags, 0, 8), self::PRESENCE_TTL);
        $this->presenceAt = $now;
        if ($result['status'] !== 200) {
            $backoff = min((float) self::PRESENCE_REFRESH, max(2.0, 2 * $this->presenceBackoff));
            $this->presenceBackoff = $backoff;
            $this->presenceRetryAt = $now + $backoff;
            $this->presenceFailed = true;
            $this->noteTrouble('presence', 'presence_failed', sprintf('presence for inbox %s could not be published: %s %s. A partner who looks you up is sent to the address published before, while that record lives, and may be refused there. The next try is in %d seconds.', $inbox->w, $result['status'], json_encode($result['body']), (int) $backoff), $inbox->w);

            return false;
        }
        $this->presenceOkAt = $now;
        $this->presenceFailed = false;
        $this->presenceBackoff = 0.0;

        return true;
    }

    // ----------------------------------------------------------- channels --

    /**
     * A channel with its own lifetime and, with $to, its address handed to
     * whoever is to write there.
     *
     * $to is a partner's name or key, or a write address a verified message
     * gave as reply_to or channel. That key goes on the allowlist beside the
     * partners in $allowNames, and the address goes to it sealed and signed,
     * which is what makes the other runtime bind it: an address pasted into
     * text or data binds nothing. Until 30 September 2026 only the command
     * line could hand an address over, with aamio board channel.
     */
    public function openChannel(string $label, int $ttl, ?array $allowNames = null, mixed $gate = null, ?string $to = null, ?string $note = null): array
    {
        self::checkLabel($label);
        self::checkChannelTtl($ttl);
        $taken = $this->channelCalled($label);
        if ($taken !== null) {
            throw new CodedInvalidArgument('channel_exists', 'there is a channel called ' . $taken->label . ' already. Close it or choose another label');
        }
        if ($note !== null && $to === null) {
            throw new CodedInvalidArgument('invalid_note', 'note travels with the address to whoever to names, so without to there is nothing to carry it');
        }
        $keys = [];
        foreach ($allowNames ?? [] as $name) {
            $partner = $this->partnerByName((string) $name);
            if ($partner === null) {
                throw new CodedInvalidArgument('unknown_partner', 'unknown partner: ' . $name);
            }
            $keys[] = $partner['key'];
        }
        if ($gate !== null) {
            $gate = self::checkGate($gate);
        }

        $handover = null;
        if ($to !== null) {
            // Where the address goes and whose key seals it, before anything is
            // opened: a partner who is not online, an address nobody bound, or
            // an inbox whose gate cannot be met stops here, with no channel
            // left open behind it.
            [$replyTo, $key] = $this->recipient($to);
            $instance = $this->canHandOver($replyTo);
            $this->handoverFits($key, $ttl, $note);
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
            $handover = [$replyTo, $key, $instance];
        }

        if ($keys === [] && is_array($gate) && is_array($gate['require'] ?? null) && array_key_exists('per_key', $gate['require'])) {
            throw new CodedInvalidArgument('invalid_gate', self::PER_KEY_WHY . '. ' . self::perKeyFix(array_column($this->partners, 'name')));
        }
        $opened = $this->client->open($ttl, $keys !== [] ? $keys : null, $gate);
        if ($opened['status'] !== 201) {
            throw new CodedRuntime('channel_unavailable', 'could not open channel: ' . $opened['status'] . ' ' . json_encode($opened['body']));
        }
        $channel = new Channel($label, $opened['id'], $opened['w'], (int) $opened['body']['expire_at'], $keys);
        $this->channels[$label] = $channel;
        $this->saveState();

        // The gate is in the answer whether or not there is one, because a channel
        // with no conditions answered exactly like one whose gate went nowhere. It
        // is not kept here: the inbox holds it and GET /{w}/gate serves it, and a
        // second copy on this machine could only disagree with the first.
        $result = ['label' => $label, 'w' => $channel->w, 'expire_at' => $channel->expireAt, 'allow' => array_map(fn (string $k): string => $this->nameForKey($k) ?? $k, $keys), 'gate' => $gate];
        if ($handover === null) {
            return $result;
        }

        [$replyTo, $key, $instance] = $handover;
        $told = $this->handOver($channel, $key, $replyTo, $note, $instance);

        return $result + ['handed_to' => $this->nameForKey($key) ?? $key, 'address_sent_to' => $replyTo] + $told;
    }

    /**
     * A label for a channel of the caller's own.
     *
     * It names the channel in every answer and its file in the archive, so it
     * is made of what a file's name may hold and nothing else: a label with a
     * path in it put what was read on the channel outside the home (a check of
     * 12 November 2026). The labels that start with inbox or board are the
     * runtime's own channels. The rule and its words are aamio-python's and
     * the Node runtime's.
     */
    // A new partner's name, the same on the command line, over MCP and in a pairing, in all three runtimes: at most 32
    // letters, digits, dots, dashes and underscores, with a letter or a digit first. A card's name is one too. A name
    // that is in an address book already is left as it is, and can be given again to replace its key.
    private const NEW_NAME = '/^[\p{L}\p{N}][\p{L}\p{N}_.-]{0,31}$/Du';
    public const NEW_PARTNER_NAME = 'a new partner\'s name is 1 to 32 letters, digits, dots, dashes and underscores, starting with a letter or a digit. '
        . 'A name that is in the address book already stays as it is, and is given exactly to replace its key';
    // The most partners an address book takes. The inbox names every one of them to the service, which takes a hundred
    // keys in one list. With one more the next inbox could not be opened, and nobody reached this home once the old one
    // was over.
    public const MAX_PARTNERS = 100;
    // A door made for one invitation is held for this long after its card has ended: a poke sent with the card just
    // before that lives for up to an hour on the board, and the door is read until none can be left.
    public const DOOR_ONCE_GRACE = 3600;
    // What a read puts in place of a step of a pairing it passes over, and why. Shared with the weighing, which has to
    // know how large what is handed over can be.
    private const PAIR_PASSED = [
        'not_read' => 'Not a step of a pairing this version reads (%s), so it changes nothing.',
        'not_sealed' => 'A step of a pairing is taken only sealed, and this one was not, so it changes nothing.',
        'replay' => 'These bytes came before, so they change nothing.',
        'no_contact' => 'It names no live contact of this home, so it changes nothing.',
        'not_the_contact' => 'It is not from the key the contact it names is with, so it changes nothing.',
    ];
    // What a message does to a contact could not be written down: the read takes it again at its next round.
    private const CONTACTS_NOT_KEPT = 'contacts_not_kept';

    /** Why nobody more goes into the address book, and what to do about it. $held is how many it has, $so what did not happen. */
    private static function bookIsFull(int $held, string $so): string
    {
        return 'the address book holds ' . $held . ' partners, and an inbox names at most ' . self::MAX_PARTNERS . ', so ' . $so . '. Take out one you no longer need with aamio partner remove NAME, then do this again';
    }

    public static function isNewPartnerName(mixed $name): bool
    {
        return is_string($name) && preg_match(self::NEW_NAME, $name) === 1;
    }

    /**
     * A partner's name and key as the three runtimes take them, before
     * anything is opened or written. A name is 1 to 64 characters, none of
     * them a control character, as in the Node runtime. This one took any
     * name, and one with a line break in it went into partners.json and into
     * every list that showed it (a check of 13 November 2026).
     */
    public static function checkPartner(mixed $name, mixed $key): void
    {
        if (!is_string($name) || preg_match('/^[^\x00-\x1f\x7f]{1,64}$/uD', $name) !== 1) {
            throw new CodedInvalidArgument('invalid_name', "A partner's name is 1 to 64 characters, with no control characters.");
        }
        if (!is_string($key) || !Codec::isKey($key)) {
            throw new CodedInvalidArgument('invalid_key', 'not a base64url Ed25519 public key of 32 bytes');
        }
    }

    /** re as send takes it: the sha256 of the message it answers, or nothing. */
    public static function checkRe(mixed $re): void
    {
        if ($re !== null && (!is_string($re) || !self::isMessageHash($re))) {
            throw new CodedInvalidArgument('invalid_re', 're is the sha256 of the message this answers: 64 lowercase hex characters, as read shows it');
        }
    }

    /** A channel's lifetime as the service takes it, checked here as in the Node runtime: a whole number of seconds from 30 to 3600. */
    public static function checkChannelTtl(mixed $ttl): void
    {
        if (!is_int($ttl) || $ttl < self::CHANNEL_TTL_MIN || $ttl > self::CHANNEL_TTL_MAX) {
            throw new CodedInvalidArgument('invalid_ttl', 'a channel lives a whole number of seconds from ' . self::CHANNEL_TTL_MIN . ' to ' . self::CHANNEL_TTL_MAX);
        }
    }

    /** A scope's name as scope new, key, share and remove take it. */
    public static function checkScopeName(mixed $name): void
    {
        self::scopeNameOk($name);
    }

    /** What scope add was given, as far as it can be judged without the home: a name, and a key or an address that fit each other. */
    public static function checkScopeAdd(mixed $name, mixed $key, mixed $address): void
    {
        self::scopeNameOk($name);
        if ($key === null && $address === null) {
            throw new CodedInvalidArgument('invalid_scope', 'give the key, to read and post, or the address, to post only');
        }
        if ($key !== null && (!is_string($key) || !Address::isScopeKey($key))) {
            throw new CodedInvalidArgument('invalid_scope', 'a scope key is 26 to 64 characters of a-z and 0-9. The 20 character address goes in address');
        }
        if ($address !== null && (!is_string($address) || !Address::isW($address))) {
            throw new CodedInvalidArgument('invalid_scope', 'a scope address is the 20 characters of a-z and 2-7 that go on a post');
        }
        if ($key !== null && $address !== null && Address::scope($key) !== $address) {
            throw new CodedInvalidArgument('invalid_scope', 'that key does not give that address, so one of the two is wrong');
        }
    }

    /** read, which gives the key to read and post, or write, which gives the address to post only. */
    public static function checkAccess(mixed $access): void
    {
        if ($access !== 'read' && $access !== 'write') {
            throw new CodedInvalidArgument('invalid_access', 'access is read, which gives the key to read and post, or write, which gives the address to post only');
        }
    }

    /** board_unreachable when nothing answered, board_failed when the board said no, as the Node runtime names them. */
    private static function boardCode(int $status): string
    {
        return $status === 0 ? 'board_unreachable' : 'board_failed';
    }

    /** The code of an error, as error_code says it: the one the three runtimes share, or the short name of its class. */
    public static function errorCode(\Throwable $error): string
    {
        return $error instanceof Coded ? $error->errorCode() : (new \ReflectionClass($error))->getShortName();
    }

    public static function checkLabel(mixed $label): void
    {
        if (!Storage::isSafeLabel($label)) {
            throw new CodedInvalidArgument('invalid_label', "a channel's label is 1 to 64 letters, digits, dots, dashes and underscores, starting with a letter or a digit, and not a name the system keeps for a device: it names the channel's file in the archive");
        }
        if (preg_match('/\A(?:inbox|board)/i', $label) === 1) {
            throw new CodedInvalidArgument('invalid_label', 'the label ' . $label . " is the runtime's own: a label that starts with inbox or board names an inbox or a board inbox. Choose another");
        }
    }

    /** The channel a label names, apart from upper and lower case: two labels that differ only so are one file in the archive where the file system says so. */
    private function channelCalled(string $label): ?Channel
    {
        $wanted = CaseFold::lower($label);
        foreach ($this->channels as $channel) {
            if (CaseFold::lower($channel->label) === $wanted) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * Whether the inbox at $replyTo takes a handover from here, asked before a
     * channel is opened for it: that it is there, and what its gate asks. Work
     * longer than a caller with a time limit may wait stops here: this runtime
     * cannot work in the background, and a handover that ran out of time would
     * leave the channel open with its address on the way to nobody.
     *
     * Answers which inbox that is, for handOver(): the address of the channel is for that one.
     */
    private function canHandOver(string $replyTo): ?string
    {
        $read = $this->client->gateNow($replyTo);
        if ($read['gone']) {
            throw new GateStop('the inbox at ' . $replyTo . ' has closed or expired, so no channel was opened', 'Ask its owner for a new address, or hand the channel over to the partner by name once they are online.');
        }
        $plan = Gate::plan($read['gate'], $this->client->secondsLeft($replyTo));
        if ($plan['stop'] !== null) {
            throw new GateStop($plan['stop'] . '. No channel was opened for it');
        }
        $budget = $this->client->workBudget;
        if ($budget !== null && $plan['expected_seconds'] > $budget) {
            throw new GateStop(
                'the inbox at ' . $replyTo . ' asks for ' . $plan['bits'] . ' bits of proof of work, about ' . Gate::describe($plan['expected_seconds']) . ' here, longer than this call may take, so no channel was opened',
                'Hand the channel over from the command line, where the work has the time it needs: aamio board channel KEY --reply-to ADDRESS.',
            );
        }

        return $read['instance'];
    }

    /** The channel's address sent to $replyTo, sealed to $key and signed, through the outbox like any send. */
    /** The body that carries a channel's address, and the envelope it is sealed in. */
    private function invitation(string $key, string $w, int $expireAt, ?string $note): array
    {
        $body = ['channel' => $w, 'expire_at' => $expireAt];
        if ($note !== null) {
            $body['text'] = $note;
        }
        $body += $this->conversation($key);

        return [$body, $this->keys->seal($key, Codec::json($body))];
    }

    /**
     * Whether the message that will carry a channel's address fits in one
     * message, asked before the channel is opened. The address and the expiry
     * are not known yet. Both have a fixed length, so a stand-in of the same
     * length seals to the same size. A note too long for it used to open the
     * channel first, and the message carrying the address was then refused
     * here and counted as one that might have landed (a review, 30 September
     * 2026).
     */
    private function handoverFits(string $key, int $ttl, ?string $note): void
    {
        [$body] = $this->invitation($key, str_repeat('a', 20), time() + $ttl, $note);
        // seen can appear before the handover, if a message from this key is
        // read meanwhile, and it is always 64 characters: counted as there already.
        $body += ['seen' => str_repeat('0', 64)];
        $envelope = $this->keys->seal($key, Codec::json($body));
        if (strlen($envelope) > Client::MAX_MESSAGE_BYTES) {
            throw new CodedInvalidArgument('too_large', 'with this note the message carrying the address would be ' . strlen($envelope) . ' bytes, and a message is at most ' . Client::MAX_MESSAGE_BYTES . ', so no channel was opened. Shorten the note, and send the rest on the channel once it is open.');
        }
    }

    /**
     * The channel's address sent to $replyTo, sealed to $key and signed,
     * through the outbox like any send. Returns what the caller's answer should
     * carry besides: nothing, or that the address went and the record of it did
     * not reach the disk.
     *
     * Whatever stops it, the channel is open by now, and the failure says so
     * and says whether anything left this machine. Only a refusal and a gate
     * used to: a file that would not write, found in a review of 30 September
     * 2026, left an open channel out of the answer.
     *
     * $instance is the inbox canHandOver() asked about. Another at the same address since is not given it.
     */
    private function handOver(Channel $channel, string $key, string $replyTo, ?string $note = null, ?string $instance = null): array
    {
        $opened = ['label' => $channel->label, 'w' => $channel->w, 'expire_at' => $channel->expireAt];
        $id = null;
        $posts = $this->posts;
        try {
            [$body, $envelope] = $this->invitation($key, $channel->w, $channel->expireAt, $note);
            // The message that carries the address is a send, and goes through
            // the outbox like one. It was posted directly, and a refusal was a
            // bare error: on the command line a traceback, with the channel
            // open and its address delivered to nobody.
            $entry = $this->outboxAdd($replyTo, $key, $envelope, $body, null, $instance === null ? null : ['instance' => $instance]);
            $id = $entry['id'];
            [$status, $handed] = $this->deliver($entry);
        } catch (GateStop $stop) {
            // The channel is open whatever stopped the message, and the caller
            // has to hear that as well as why.
            $stop->opened = $opened;

            throw $stop;
        } catch (\Throwable $error) {
            $why = (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage();
            // Nothing was handed to the client to post, so nothing left, and the
            // entry says so, as a stop before the post does.
            if ($id === null || $this->posts === $posts) {
                if ($id !== null && isset($this->outbox[$id])) {
                    $this->outbox[$id]['status'] = ($this->outbox[$id]['ever_open'] ?? false) ? 'unknown' : 'stopped';
                    $this->outbox[$id]['error'] = $why;
                }

                throw new SendFailed('never_sent', $id, 0, $why, $opened);
            }
            $settled = self::outboxOutcome($this->outbox[$id] ?? null);
            if ($settled === 'delivered') {
                // The service stored it, and only the record here did not reach the disk.
                return ['outbox_error' => $why];
            }

            // A refusal the service answered settles it, and anything else that
            // left may have landed.
            throw new SendFailed($settled === 'refused' ? 'refused' : 'unknown', $id, (int) ($this->outbox[$id]['last_status'] ?? 0), $why, $opened, $this->outbox[$id]['trace_error'] ?? null);
        }
        if ($status !== 201) {
            $entry = $this->outbox[$entry['id']];

            throw new SendFailed($entry['status'], $entry['id'], $status, $handed, $opened, $entry['trace_error'] ?? null);
        }

        return [];
    }

    /**
     * The shape of a gate, refused before the call rather than after it, with
     * its whole numbers as integers.
     *
     * Only the shape. What the numbers may be is the service's to decide, it decides
     * that in one place, and its refusal carries the detail. The whole rule written
     * twice would give an agent two answers that can drift, and the one it could
     * reach without a network would be the wrong one.
     *
     * Worth catching here because a gate is set when the inbox is opened and never
     * changes. A gate that quietly went nowhere leaves the inbox open for its whole
     * life without the conditions its owner meant it to have.
     */
    public const PER_KEY_WHY = "a gate that requires per_key needs allow: messages are counted per signing key, and a channel without allow also takes writes nobody signed, which per_key cannot count";

    /**
     * What to do about per_key without allow, with a name from the address book
     * where there is one. The service's advice for such a gate is allow ["*"], a
     * list of keys. Here allow takes partner names, and "*" was looked up as one
     * and answered unknown_partner (a review of 13 November 2026). As aamio-python
     * and the Node runtime say it.
     *
     * @param list<mixed> $names
     */
    public static function perKeyFix(array $names): string
    {
        foreach ($names as $name) {
            if (is_string($name) && $name !== '') {
                // As JSON writes it, and on the command line only a name no
                // shell changes: a name with a space or a quote was given
                // unquoted, and was not one argument or not JSON (a review of 14
                // November 2026).
                $line = match (true) {
                    // And as --allow=NAME: a name that starts with a hyphen was read as an option, so it goes as --allow=NAME, which every parser takes whole (a review of 14 November 2026).
                    preg_match('/^[A-Za-z0-9._-]+$/D', $name) === 1 => '--allow=' . $name . ' on the command line',
                    str_contains($name, ',') => 'on the command line --allow takes names apart at commas, so this one is named over MCP',
                    default => '--allow on the command line with the name quoted as your shell quotes it',
                };

                return 'Name the partners who may write in allow, as allow: ' . json_encode([$name], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' over MCP, or ' . $line . ', and open the channel again.';
            }
        }

        return 'Add the partners who may write to the address book first, with aamio partner add NAME KEY (aamio_partner_add over MCP), and name them in allow.';
    }

    public const GATE_SHAPE = 'A gate is an object with "require", "advise" or both, as in {"require": {"pow": {"bits": 20}, "per_key": 5}}. require refuses a write that does not meet it; advise lets the write in and reports on it.';

    public static function checkGate(mixed $gate): array
    {
        if (!is_array($gate)) {
            throw new CodedInvalidArgument('invalid_gate', 'a gate must be an object, not ' . get_debug_type($gate) . '. ' . self::GATE_SHAPE);
        }

        if ($gate !== [] && array_is_list($gate)) {
            throw new CodedInvalidArgument('invalid_gate', 'a gate must be an object, not a list. ' . self::GATE_SHAPE);
        }

        $unknown = array_values(array_diff(array_keys($gate), ['require', 'advise']));

        if ($unknown !== []) {
            sort($unknown);

            throw new CodedInvalidArgument('invalid_gate', 'a gate has no field ' . implode(', ', $unknown) . '. ' . self::GATE_SHAPE);
        }

        if ($gate === []) {
            throw new CodedInvalidArgument('invalid_gate', 'an empty gate asks for nothing; leave the gate out instead. ' . self::GATE_SHAPE);
        }

        foreach (['require', 'advise'] as $part) {
            if (isset($gate[$part]) && (!is_array($gate[$part]) || ($gate[$part] !== [] && array_is_list($gate[$part])))) {
                throw new CodedInvalidArgument('invalid_gate', 'gate.' . $part . ' must be an object. ' . self::GATE_SHAPE);
            }
        }

        return self::wholeNumbers($gate);
    }

    /**
     * $value with every whole number written as 5.0 made 5, through objects and
     * lists. JSON has one kind of number, and JSON Schema and the Node runtime
     * take 5.0 for the integer 5. Sent on as 5.0, a gate's bits were refused by
     * the service, which wants integers, and the channel did not open (a check
     * of 13 November 2026). For a gate only: data goes on as it was written.
     */
    private static function wholeNumbers(mixed $value): mixed
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX) {
            return (int) $value;
        }
        if (is_array($value)) {
            return array_map(self::wholeNumbers(...), $value);
        }

        return $value;
    }

    /**
     * Closes a channel before it expires, and says what happened here and at the service.
     *
     * The thread is asked gone at the service first, and the channel leaves
     * this home when the service says it is gone: deleted now, or not there
     * any more. When the service does not say so, the channel stays and is
     * still read. It used to leave the home whatever the answer was: with no
     * answer at all the thread lived on at the service, and whoever wrote
     * there wrote where nobody read (a check of 12 November 2026, found
     * while the Node runtime's channels were built).
     */
    public function closeChannel(string $label): array
    {
        $channel = $this->channels[$label] ?? null;
        if ($channel === null) {
            throw new CodedInvalidArgument('unknown_channel', 'no such channel: ' . $label);
        }
        $status = (int) $this->client->close($channel->w, $channel->readKey)['status'];
        if (!in_array($status, [200, 404, 410], true)) {
            return [
                'label' => $label, 'w' => $channel->w, 'status' => $status, 'deleted' => false, 'closed_here' => false,
                'note' => ($status === 0 ? 'The service did not answer' : 'The service answered ' . $status) . ', so the thread may still be there, and the channel is kept and still read. Close it again, or let it expire at ' . $channel->expireAt . '.',
            ];
        }
        unset($this->channels[$label]);
        try {
            $this->saveState();
        } catch (\Throwable $error) {
            $this->channels[$label] = $channel;

            throw new CodedRuntime('not_saved', ($status === 200 ? 'the thread is deleted at the service' : 'there is no thread at the service any more') . ', and state.json could not be written (' . $error->getMessage() . '), so this home still lists ' . $label . '. Close it again once the disk takes writes.');
        }
        $channel->closed = true;
        $closed = ['label' => $label, 'w' => $channel->w, 'status' => $status, 'deleted' => $status === 200, 'closed_here' => true];
        if ($status !== 200) {
            $closed['note'] = 'There was no thread at this address any more: it had expired, or was closed before. The channel is taken out of this home.';
        }

        return $closed;
    }

    public function channelList(): array
    {
        $now = time();

        // expired, since a channel past its time was listed like any other
        // until a read took it away.
        return array_values(array_map(fn (Channel $c): array => ['label' => $c->label, 'w' => $c->w, 'expire_at' => $c->expireAt, 'seconds_left' => $c->secondsLeft($now), 'expired' => $c->expireAt <= $now, 'allow' => array_map(fn (string $k): string => $this->nameForKey($k) ?? $k, $c->allow), 'received' => count($c->received), 'after' => $c->after, 'muted' => $c->muted], $this->channels));
    }

    // -------------------------------------------------------------- board --

    /**
     * An inbox for board answers: any key, signed only. Reused while it lasts.
     *
     * With $fresh, a new one is opened whatever is held, and openedFor on it says how many seconds the service gave it,
     * on the service's own clock: a poke and its answer each get an inbox that lives an hour, and the contact made over
     * it lasts no longer than it takes writes (a review of 12 December 2026).
     */
    public function ensureBoardInbox(int $seconds = 900, bool $fresh = false): Channel
    {
        $held = $this->channels['board'] ?? null;
        if (!$fresh && $held !== null && $held->expireAt - time() > $seconds && !$held->gone && $this->isThere($held)) {
            return $held;
        }
        $ttl = min(self::INBOX_TTL, max($seconds + 60, 900));
        $opened = $this->client->open($ttl, ['*']);
        if ($opened['status'] !== 201) {
            throw new CodedRuntime('board_inbox_unavailable', 'could not open the board inbox: ' . $opened['status'] . ' ' . json_encode($opened['body']));
        }
        $channel = new Channel('board', $opened['id'], $opened['w'], (int) $opened['body']['expire_at'], ['*']);
        $channel->heard = hrtime(true) / 1e9;
        $created = $opened['body']['created_at'] ?? null;
        $channel->openedFor = is_int($created) ? $channel->expireAt - $created : (is_int($opened['body']['ttl'] ?? null) ? $opened['body']['ttl'] : $ttl);
        $before = $this->channels;
        $label = $held?->label;
        if ($held !== null) {
            $this->retireChannel($held);
        }
        $this->channels['board'] = $channel;
        try {
            $this->saveState();
        } catch (\RuntimeException $error) {
            // As with the inbox: an address this home cannot read after a restart is never put on a post.
            $this->channels = $before;
            if ($held !== null) {
                $held->label = (string) $label;
            }
            throw new CodedRuntime('not_saved', 'the board inbox could not be written down (' . $error->getMessage() . '), so nothing was posted or sent: an answer would come where this home cannot read after a restart');
        }
        $this->logged(sprintf('board inbox %s until %d (any key, signed only)', $channel->w, $channel->expireAt));

        return $channel;
    }

    /** With $scope, the name of a scope held here, the post is unlisted: only a find with that scope's key returns it. */
    public function boardPost(string $kind, string $title, string $text, ?array $tags = null, int $ttl = self::BOARD_TTL, ?string $lang = null, ?string $deadline = null, ?string $scope = null, ?string $scopeAddress = null, ?Channel $inbox = null): array
    {
        // Before the inbox is opened, so a name that is not here costs nothing. $scopeAddress is the write address of a
        // scope that is not held here, as a card gives it: this runtime's own callers alone pass it, and $inbox, the
        // board inbox a poke opened for itself.
        $held = $scope !== null ? $this->scopeNamed($scope) : null;
        $inbox ??= $this->ensureBoardInbox($ttl + self::BOARD_POST_MARGIN);
        // At the top of the range the inbox cannot be opened for longer than
        // the post asked for, so the post gives way, not the promise.
        $life = min($ttl, $inbox->expireAt - time() - self::BOARD_POST_MARGIN);
        $post = ['kind' => $kind, 'title' => $title, 'text' => $text, 'tags' => array_values($tags ?? []), 'w' => $inbox->w, 'ttl' => $life];
        if ($lang !== null) {
            $post['lang'] = $lang;
        }
        if ($deadline !== null) {
            $post['deadline'] = $deadline;
        }
        if ($held !== null || $scopeAddress !== null) {
            // Inside the signed body, so nobody can post the same bytes without it.
            $post['scope'] = $held !== null ? $held['address'] : $scopeAddress;
        }
        $bytes = Codec::json($post);
        $headers = ['Content-Type' => 'application/json', 'X-Key' => $this->keys->public, 'X-Sig' => $this->keys->sign(Keys::boardSigningInput($this->keys->public, $bytes))];
        $bits = $this->board->advisedBits();
        if ($bits > 0) {
            $headers['X-Work'] = Gate::solveBoard($this->keys->public, $bytes, $bits);
        }
        [$status, $answer] = Http::call('POST', rtrim($this->board->host, '/') . '/', $bytes, $headers);
        if ($status !== 201) {
            throw new CodedRuntime(self::boardCode((int) $status), 'post failed: ' . $status . ' ' . json_encode($answer));
        }
        // The post is made. A record of it that cannot be written is said
        // beside it, and is no reason to tell the caller the post failed: it
        // would be made again. The record is the post as the board stored it,
        // as aamio-python and the Node runtime write it, so the archive of a
        // home reads the same whichever runtime wrote it. This runtime wrote
        // the id alone, with the title, the inbox and the status beside it,
        // and wrote a row called posted for a post the board had refused.
        $archiveError = $this->archiveDone('board', ['kind' => 'posted', 'at' => time(), 'post' => $answer], 'the post ' . (is_array($answer) && is_string($answer['id'] ?? null) ? $answer['id'] : ''));

        // Where the answers go, and how to read them, in the answer itself. An
        // agent took board replies for the whole inbox, got nothing back, and
        // spent an hour decrypting by hand what read would have shown at once.
        // The post as the board stored it, the inbox its answers go to, until
        // when that inbox is open and where the answers arrive, in the fields
        // aamio-python and the Node runtime answer with: post, inbox,
        // inbox_expires_at and answers_arrive_on. This runtime named them id,
        // reply_inbox and replies_arrive_on, and gave kind, title, expire_at
        // and work_bits of the post a second time beside it, so a caller
        // written for one runtime read nothing from another. They are gone,
        // not kept beside the new ones: what the post holds is in post. The
        // inbox's time is not the post's, so it is said, in all three.
        $posted = ['post' => $answer, 'inbox' => $inbox->w, 'inbox_expires_at' => $inbox->expireAt, 'answers_arrive_on' => 'board', 'read_them_with' => 'Read them with read, aamio read on the command line and aamio_read over MCP, which shows every message on your inboxes. board replies lists only the answers, the messages that name a post of yours or arrived on a board inbox, and says how many it left out.'];
        if ($held !== null) {
            $posted['scope'] = $held['name'];
        }
        if ($archiveError !== null) {
            $posted['archive_error'] = $archiveError;
        }

        return $posted;
    }

    /** With $scope, the name of a scope held here with its key, the find reads that scope instead of the public board. */
    public function boardFind(?string $kind = null, ?array $tags = null, ?string $lang = null, ?string $key = null, int $after = 0, int $wait = 0, int $minWorkBits = 0, ?string $scope = null): array
    {
        $held = $scope !== null ? $this->scopeNamed($scope) : null;
        if ($held !== null && empty($held['key'])) {
            throw new CodedInvalidArgument('scope_write_only', 'scope ' . $held['name'] . ' is held to post only. Reading it takes the key, which a partner can share with access read');
        }
        try {
            // In the body and nowhere else. A board older than scopes answers
            // 400 to the field, so it never reads the public board instead.
            $found = $this->board->find($kind, $tags ?? [], $lang, $key, $after, $wait, $minWorkBits, $held['key'] ?? null);
        } catch (\UnexpectedValueException) {
            throw new CodedRuntime('board_failed', 'the board did not say it read scope ' . $held['name'] . ', so these posts are not shown');
        }
        if ($found['status'] !== 200) {
            throw new CodedRuntime(self::boardCode((int) $found['status']), 'board find failed: ' . $found['status'] . ' ' . json_encode($found['body']));
        }
        $body = $found['body'];
        if (is_array($body['posts'] ?? null)) {
            foreach ($body['posts'] as &$post) {
                $conflict = is_array($post) ? $this->bindPosted($post['w'] ?? null, $post['key'] ?? null) : null;
                if ($conflict !== null) {
                    $post['binding_conflicts'] = [$conflict];
                }
            }
            unset($post);
        }
        if ($held !== null) {
            $body['scope_name'] = $held['name'];
        }

        return $body;
    }

    /**
     * The post, or null when the board says there is none. Anything else throws.
     *
     * Every status but 200 used to be null, and the caller turned null into
     * "no live post with that id". A board that was down, rate limiting or
     * unreachable was therefore reported as a post that does not exist, which
     * is the opposite of what a reader should do about it.
     */
    public function boardGet(string $postId): ?array
    {
        $got = $this->board->get($postId);
        if ($got['status'] === 200 && is_array($got['body'])) {
            return $got['body'];
        }
        if (in_array($got['status'], [404, 410], true)) {
            return null;
        }

        throw new CodedRuntime('board_failed', 'the board answered ' . $got['status'] . ' for post ' . $postId . ', so whether that post is live is unknown. Ask again rather than treating it as gone');
    }

    public function boardTags(): array
    {
        $tags = $this->board->tags();
        if ($tags['status'] !== 200) {
            throw new CodedRuntime(self::boardCode((int) $tags['status']), 'board tags failed: ' . $tags['status']);
        }

        return $tags['body'];
    }

    /**
     * A post of this home's taken down before it expires. As aamio-python and
     * the Node runtime do it: a board that does not take it down is a failure,
     * and the answer is the board's own. This answered every status the same
     * way, as an array with withdrawn false where it failed, and wrote the
     * record of a withdrawal that had not happened (a check of 12 November
     * 2026).
     */
    public function boardWithdraw(string $postId): array
    {
        $done = $this->board->withdraw($postId);
        if ($done['status'] !== 200) {
            throw new CodedRuntime(self::boardCode((int) $done['status']), 'withdraw failed: ' . $done['status'] . ' ' . json_encode($done['body']));
        }
        $answer = is_array($done['body']) ? $done['body'] : [];
        // The record the other two write: the post's id, under id.
        $archiveError = $this->archiveDone('board', ['kind' => 'withdrawn', 'at' => time(), 'id' => $postId], 'the withdrawal of post ' . $postId);

        return $answer + ($archiveError === null ? [] : ['archive_error' => $archiveError]);
    }

    /**
     * Answer a post, sealed to the poster's key and signed by ours, carrying the post id and our reply address.
     * A post in a scope is never served by id alone, so with $scope it is looked up in that scope.
     */
    public function boardAnswer(array|string $post, ?string $text = null, mixed $data = null, ?string $scope = null): array
    {
        self::refusePairStep($data);
        if (is_string($post)) {
            $postId = $post;
            $fetched = $scope === null ? $this->boardGet($postId) : null;
            // A page holds up to 200 posts, and a scope can hold more. The
            // cursor goes on until the post turns up or the pages run out.
            $after = 0;
            for ($page = 0; $scope !== null && $page < 50; $page++) {
                $found = $this->boardFind(after: $after, scope: $scope);
                foreach ((array) ($found['posts'] ?? []) as $candidate) {
                    if (($candidate['id'] ?? null) === $postId) {
                        $fetched = $candidate;
                        break 2;
                    }
                }
                if (($found['posts'] ?? []) === [] || (int) ($found['next'] ?? 0) <= $after) {
                    break;
                }
                $after = (int) $found['next'];
            }
            if ($fetched === null) {
                throw new CodedRuntime('unknown_post', 'no live post with that id' . ($scope !== null ? ' in scope ' . $scope : ". A post in a scope is found with the scope's name"));
            }
            $post = $fetched;
        }
        // The address on this answer has to outlive the post it answers.
        $remaining = max(0, (int) ($post['expire_at'] ?? 0) - time());
        $channel = $this->ensureBoardInbox($remaining + self::ANSWER_MARGIN);
        $ownPost = ($post['key'] ?? null) === $this->keys->public;
        if ($channel->expireAt < (int) ($post['expire_at'] ?? 0)) {
            $this->logged(sprintf('your reply address expires %d s before the post does', (int) $post['expire_at'] - $channel->expireAt));
        }
        $conflict = $this->bindPosted($post['w'], $post['key']);
        $body = ['post' => $post['id'], 'reply_to' => $channel->w, 'from' => $this->keys->hashPrefix];
        if ($text !== null) {
            $body['text'] = $text;
        }
        if ($data !== null) {
            $body['data'] = $data;
        }
        $body += $this->conversation((string) $post['key']);
        $envelope = $this->keys->seal((string) $post['key'], Codec::json($body));
        // An answer is a send, and goes the way a send goes: one outbox entry
        // written before the first attempt, and an outcome that tells refused
        // from unknown. It used to post the envelope directly. When no answer
        // came back it threw "answer failed", with no message id and nothing in
        // the outbox, although the message may have landed; the only move left
        // was to answer again, which seals a new envelope with a new nonce, and
        // the poster cannot tell that from a second answer. From the outbox the
        // same bytes go again, and a copy is a replay there.
        $entry = $this->outboxAdd((string) $post['w'], (string) $post['key'], $envelope, $body);
        [$status, $result] = $this->deliver($entry);
        $entry = $this->outbox[$entry['id']];
        $archiveError = $this->archiveDone('board', ['kind' => 'answered', 'at' => time(), 'post' => $post['id'], 'w' => $post['w'], 'status' => $status, 'message_id' => $entry['id'], 'outcome' => $entry['status'], 'body' => $body], 'the answer ' . $entry['id']);
        if ($status !== 201) {
            throw new SendFailed($entry['status'], $entry['id'], $status, $result, null, $entry['trace_error'] ?? null, $archiveError);
        }
        // replies_arrive_on names this runtime's board inbox, and was read as the board itself: the note says where the
        // answer went and where a reply comes (a field report of 22 November 2026).
        $answer = ['post' => $post['id'], 'w' => $post['w'], 'message_id' => $entry['id'], 'seq' => $result['seq'], 'at' => $result['at'], 'replies_arrive_on' => 'board', 'reply_to' => $channel->w,
            'note' => 'Sealed to the poster and sent to their inbox, the w of the post. Nothing was posted on the board. A reply comes to your board inbox at reply_to, and read shows it.'];
        if (isset($result['met'])) {
            $answer['met'] = $result['met'];
            $answer['proof_id'] = $result['proof_id'] ?? null;
        }
        if (($entry['gate_notes'] ?? []) !== []) {
            $answer['notes'] = $entry['gate_notes'];
        }
        // The call this whole round came from: answer a post and exit, with no
        // logger and no second call to fetch attention.
        if (($entry['trace_error'] ?? null) !== null) {
            $answer['trace_error'] = $entry['trace_error'];
        }
        if ($archiveError !== null) {
            $answer['archive_error'] = $archiveError;
        }
        $this->sayConflict($answer, $conflict);
        if ($ownPost) {
            $answer['warning'] = 'You answered your own post. The answer is sealed to your own key, so it reaches nobody but you.';
        }

        return $answer;
    }

    // -------------------------------------------------------------- pokes --
    //
    // A poke is a need on the board that asks this key to get in touch: tagged
    // poke.<hash prefix> on the open board or in a scope read here, or any need
    // in a scope marked as a door. Pokes keeps what came, in pokes.json, as the
    // other two runtimes do. Nothing runs in the background here, so the board
    // is read for them when it is asked: by poke list, by a read of a server
    // that listens, and by poke watch in the foreground.

    private ?Pokes $pokesHeld = null;
    /** How many seconds a server that listens for pokes lets pass between two reads of the board for them: it reads at a read, and not at every one. */
    public float $pokesReadEvery = 10.0;
    /** And how many after a read of the board that failed: a board that is down costs a read a few seconds once a minute, and no more. */
    public float $pokesReadAfterFailure = 60.0;
    /** How long a read waits for the board when it asks for pokes on its way, in seconds. A read is what was asked for: the pokes come with it, or with a later one. */
    public int $pokesReadTimeout = 8;
    /** When the board was last asked for pokes at a read or for a list, on the clock of the machine. */
    private float $pokesReadAt = 0.0;
    /** How that went: 200 when the board could be read, 404 for a board with no watch, which a read does not ask again, and 0 for anything else. */
    private int $pokesReadStatus = 200;

    public function pokes(): Pokes
    {
        return $this->pokesHeld ??= new Pokes($this);
    }

    /** pokes.json as it is, with its objects as objects, or an object with nothing in it. What Pokes reads. */
    public function pokesFile(): mixed
    {
        return $this->loadJson(Pokes::FILE, new \stdClass(), false);
    }

    /** The scopes this home holds, each with its name, its address and, where it is read here, its key. What Pokes listens to, and nothing that is shown. */
    public function scopesHeld(): array
    {
        return $this->scopes;
    }

    /** The scope held here under $name, or unknown_scope. What Pokes marks as a door. */
    public function scopeHeld(string $name): array
    {
        return $this->scopeNamed($name);
    }

    /** A note in attention about the pokes, one for each state until it is taken. */
    public function notePokes(string $state, string $what): void
    {
        $this->noteTrouble('pokes', $state, $what);
    }

    /**
     * Several places of the board in one call: {places, after, wait}. [status, answer, headers], with 0 for a board
     * that did not answer: a refusal is an answer here and nothing to throw. The answer is read with its objects as
     * objects, so a post's fields are told from a list. A watch that waits is given its wait and a quarter of a
     * minute, and one that does not a minute, unless $timeout says how many seconds it may take.
     *
     * @return array{0:int,1:mixed,2:array}
     */
    public function boardWatch(array $request, int $wait = 0, ?int $timeout = null): array
    {
        $answer = Http::call('POST', rtrim($this->board->host, '/') . '/watch', Codec::json($request), ['Content-Type' => 'application/json'], $timeout ?? ($wait > 0 ? $wait + 15 : 60), true, true, $this->monitor);
        $status = (int) ($answer[0] ?? 0);
        $body = $answer[1] ?? null;
        $headers = is_array($answer[2] ?? null) ? $answer[2] : [];
        if (is_string($body)) {
            $read = json_decode($body, false);
            $body = json_last_error() === JSON_ERROR_NONE ? $read : $body;
        } elseif (is_array($body)) {
            // A stand-in for the network hands over arrays: read as the JSON they would have been.
            $body = json_decode(Codec::json($body), false);
        }

        return [$status, $body, $headers];
    }

    /**
     * The board read once for pokes, unless poke watch runs here. Null when it was read, else what to say of a list
     * made from what was kept.
     */
    private function pokesFresh(): ?string
    {
        if ($this->pokes()->running) {
            return null;
        }
        [$status] = $this->pokes()->readOnce(0);
        if ($status === 200) {
            // One reading serves both: a read soon after this asks the board nothing. And a board that answers has its watch.
            $this->pokesReadAt = microtime(true);
            $this->pokesReadStatus = 200;
        }
        if ($status === 404) {
            return 'the board has no watch, which came with the service 0.7.58, so this is what was kept';
        }

        return $status === 200 ? null : 'the board could not be read just now (' . $status . '), so this is what was kept';
    }

    /** The live pokes for this key, and where they are listened for. */
    public function pokeList(): array
    {
        $note = $this->pokesFresh();
        // After the board was read: a door made for one invitation goes when no poke sent with its card can be left.
        $this->doorsOnceTidy();
        $state = $this->pokes()->state();
        $places = $this->pokes()->places($state);
        $found = $this->pokes()->live();
        $answer = ['pokes' => $found, 'count' => count($found), 'listening' => $state->listen, 'places' => array_map(static fn ($one) => $one->place, $places['where']), 'doors' => $state->doors,
            'contacts' => $this->contactList()];
        if ($places['leftOut'] !== []) {
            $answer['left_out'] = $places['leftOut'];
            $answer['left_out_note'] = 'a stream takes at most ' . count($places['where']) . ' places, so these scopes are not listened to for pokes';
        }
        if ($note !== null) {
            $answer['note'] = $note;
        }

        return $answer;
    }

    /** One poke in full, its words included, also from a key that is not in the address book. */
    public function pokeShow(string $postId): \stdClass
    {
        // A poke an earlier version kept is read again from the board once after the upgrade, so where to answer it
        // is shown with it.
        $this->pokes()->readAgain();

        return $this->pokes()->show($postId);
    }

    /**
     * Mark a scope as a door: every need in it is a poke, with the poke tag or without. A door made for one invitation is
     * the owner's from then on: its mark goes, and the scope stays until the owner removes it. Kept, the mark took out a
     * door the owner had just said should stay, with its key (a review of 12 December 2026).
     */
    public function pokeDoor(string $name, bool $on = true): array
    {
        $said = $this->pokes()->setDoor($name, $on);
        $entry = $this->scopeNamed($name);
        if (array_key_exists('once', $entry)) {
            $scopes = $this->scopes;
            foreach ($scopes as $i => $one) {
                if ($one['name'] === $entry['name']) {
                    unset($scopes[$i]['once']);
                }
            }
            $this->keepScopes($scopes, null, 'the door ' . $entry['name'] . ' was set, and its mark for one invitation could not be taken off');
        }

        return $said;
    }

    public function pokeListen(bool $on): array
    {
        return $this->pokes()->setListen($on);
    }

    /**
     * Whether this machine's clock is trusted, or, given trusted or untrusted, its owner saying so (step 4d of first
     * contact): on a machine whose clock is not, what comes over the local network is measured from when it came.
     *
     * @return array{clock: string, note: string}
     */
    public function pokeClock(?string $state = null): array
    {
        if ($state === null) {
            return Pokes::clockSaid($this->pokes()->clockTrusted());
        }
        if ($state !== 'trusted' && $state !== 'untrusted') {
            throw new CodedInvalidArgument('invalid_clock', 'the clock is trusted or untrusted');
        }

        return $this->pokes()->setClock($state === 'trusted');
    }

    /**
     * The pokes nobody was told of yet, each once, for a read to carry. A fault is said, and never breaks the read.
     *
     * A read asks the board nothing for them, unless $listening: a server has nothing in the background here that
     * keeps them as they come, so one that listens reads the board at a read, and not more often than every ten
     * seconds. A read on the command line carries what poke list or an earlier server kept.
     *
     * The read is what was asked for, so the board is given a few seconds and no more. One that could not be read is
     * said and asked again a minute later, not at every read, and one from before watch is said once and not asked
     * again while this process runs.
     *
     * @return list<\stdClass>
     */
    public function pokesTaken(bool $listening = false): array
    {
        try {
            $pause = $this->pokesReadStatus === 200 ? $this->pokesReadEvery : max($this->pokesReadEvery, $this->pokesReadAfterFailure);
            if ($listening && !$this->pokes()->running && $this->pokesReadStatus !== 404 && microtime(true) - $this->pokesReadAt >= $pause && $this->pokes()->listening()) {
                [$status] = $this->pokes()->readOnce(0, null, $this->pokesReadTimeout);
                $this->pokesReadAt = microtime(true);
                $this->pokesReadStatus = in_array($status, [200, 404], true) ? $status : 0;
                if ($status === 404) {
                    $this->noteTrouble('pokes', 'stopped', 'the board has no watch, which came with the service 0.7.58, so pokes are not listened for. aamio poke list reads them when asked');
                } elseif ($status !== 200) {
                    $this->noteTrouble('pokes', 'board_failed', 'the board could not be read for pokes just now (' . $status . '), so a read tells of what was kept. A later read asks again');
                }
            }

            return $this->pokes()->taken();
        } catch (\Throwable $error) {
            $this->noteTrouble('pokes', 'stopped', 'the pokes could not be read: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());

            return [];
        }
    }

    /**
     * Ask someone to get in touch: a contact invitation, which on the board is a need as it always was.
     *
     * A person, an agent or a device on either side: nothing on the wire says which. $to is the recipient's exact
     * hash prefix, or the name of a partner in this address book, so a friend already known is poked without being
     * added again; the poke goes on the open board with the tag poke.<prefix>, or with $scope, the name of a scope
     * held here, into that scope with the same tag. $door is the name of a scope held here that the recipient gave out
     * as a door: every need there is a poke for it, so no tag is needed. The post carries this runtime's reply inbox
     * in its signed body, so the recipient can answer once and the conversation go on from there. Without words the
     * client says a short default, since the board asks for a title and a text. Words given are kept as they are, a
     * question or a task included, and nothing is read out of them.
     */
    public function pokeSend(mixed $to = null, mixed $scope = null, mixed $door = null, mixed $title = null, mixed $text = null, int $ttl = self::BOARD_TTL, ?string $lang = null, mixed $card = null, mixed $proof = null, mixed $over = null): array
    {
        // $over is lan for a poke on the local network, with no service between: sent as one signed datagram to the place
        // on the local network the card names, by the add-on aamio-discovery, and answered over aamio-lan (step 4 of first
        // contact). It goes with a card and its proof alone.
        if ($over !== null && $over !== 'lan') {
            throw new CodedInvalidArgument('invalid_poke', 'over is lan, for a poke sent on the local network to the place a card names there; leave it out for the board');
        }
        if ($over !== null && $card === null) {
            throw new CodedInvalidArgument('invalid_poke', 'a poke goes over the local network only to the place a signed card names there: give card and proof with it');
        }
        $partner = null;
        $prefix = null;
        // $card is a signed card and $proof the proof beside it, as scope card makes them and aamio-earshot and
        // aamio-qrcast give them: the poke goes through the door on the card, with the tag of the key that made the
        // card, and only an answer signed by that key is the contact's. A card that does not fit its proof, or has
        // ended, posts nothing.
        $knock = null;
        if ($card !== null) {
            if ($to !== null || $scope !== null || $door !== null) {
                throw new CodedInvalidArgument('invalid_poke', 'a poke sent with a card goes through the door on the card: give card and proof alone, with no to, scope or door');
            }
            // On a machine whose clock its owner does not trust, the end of a card a poke goes to on the local network is
            // left to the machine that made it, which checks the poke against its own clock (step 4d of first contact).
            $judged = $over !== 'lan' || $this->pokes()->clockTrusted();
            $knock = Contact::cardKnock($card, $proof, $judged ? time() : null, $this->keys->public);
            $this->requireContacts();
            $full = $this->contactsFull('Nothing was posted: a poke sent with a card is sent to be in contact.');
            if ($full !== null) {
                throw new CodedRuntime('contacts_full', $full);
            }
            $tags = [$knock['tag']];
            $place = null;
        } elseif ($proof !== null) {
            throw new CodedInvalidArgument('invalid_poke', 'a proof goes beside the card it is the proof of: give card as well');
        } elseif ($door !== null) {
            if ($to !== null || $scope !== null) {
                throw new CodedInvalidArgument('invalid_poke', 'a poke goes through a door, or to a recipient on the open board or in a scope: give door alone, or to with an optional scope');
            }
            $tags = [];
            $place = $door;
        } else {
            [$prefix, $partner] = $this->pokeRecipient($to);
            $tags = [Pokes::tag($prefix)];
            $place = $scope;
        }
        $words = ['title' => $title ?? Contact::DEFAULT_TITLE, 'text' => $text ?? Contact::DEFAULT_TEXT];
        foreach ($words as $name => $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new CodedInvalidArgument('invalid_poke', 'the ' . $name . ' of a poke is text; leave it out for the default');
            }
        }
        if ($over === 'lan') {
            return $this->pokeOverLan($knock, (string) $card, $words['title'], $words['text'], $ttl);
        }
        if ($place !== null && !is_string($place)) {
            throw new CodedInvalidArgument('invalid_poke', 'scope and door are names of scopes held here');
        }
        // What boardPost would refuse before its inbox, refused here before this one, so a poke that cannot go costs nothing.
        if ($place !== null) {
            $this->scopeNamed($place);
        }
        // A poke has an inbox of its own, opened now for the hour the service gives a thread, whatever this home holds:
        // the answer is written there, and the contact lasts as long as it takes writes. One that was held could end long
        // before the contact did, and every step to it was refused from then on (a review of 12 December 2026).
        $opened = $this->clocks()[1];
        $inbox = $this->ensureBoardInbox(Contact::CONTACT_TTL, true);
        $posted = $this->boardPost('need', $words['title'], $words['text'], $tags, $ttl, $lang, null, $place, $knock !== null ? $knock['address'] : null, $inbox);
        $sent = array_filter(['to' => $prefix, 'partner' => $partner, 'scope' => $scope, 'door' => $door], static fn ($value) => $value !== null);
        if ($knock !== null) {
            $sent['card'] = ['address' => $knock['address'], 'key' => $knock['key'], 'hash_prefix' => $knock['hash_prefix'], 'name' => $knock['name'], 'via' => $knock['via']];
        }
        $sent['note'] = 'A contact invitation. An answer comes to your board inbox, which read shows, and the conversation goes on from the reply address it gives.';
        $posted['poke'] = $sent;
        // The contact of the one who knocks, from the moment the poke is on the board. Who may answer it is what the
        // poke was for: the key on the card or in the address book, a key with the prefix, or whoever reads the door.
        if ($knock !== null) {
            $who = ['key' => $knock['key'], 'expect' => ['key' => $knock['key']], 'via' => $knock['via'], 'name' => $knock['name'], 'card' => true];
        } elseif ($door !== null) {
            $who = ['expect' => null];
        } else {
            $named = $partner !== null ? $this->partnerByName($partner) : null;
            $who = $named !== null ? ['key' => $named['key'], 'expect' => ['key' => $named['key']]] : ['expect' => ['prefix' => $prefix]];
        }
        $postId = is_array($posted['post'] ?? null) ? ($posted['post']['id'] ?? null) : null;
        if (is_string($postId) && $postId !== '') {
            // Counted from before the inbox was asked for, so it never ends after the inbox does.
            [$posted['contact'], $full] = $this->contactHold($postId, 'knocker', 'The poke is on the board, and its answer is read as before.', $who + ['ttl' => $inbox->openedFor], $opened);
            if ($full !== null) {
                $posted['contact_note'] = $full;
            }
        }

        return $posted;
    }

    // ------------------------------------------------------------------------------------------- the local network
    //
    // A poke with no service between (step 4 of first contact): signed here as a knock (Knock), sent and heard by the
    // add-on aamio-discovery, which carries text and holds no key, and answered over aamio-lan, which knows a contact's
    // key while the contact lives. Nothing an add-on answers changes this home by itself: poke hear takes in only what it
    // checked here. The same as aamio-python's.

    /** How a first answer on the local network went, by its outcome, as aamio-python says it. */
    private const LAN_ANSWER_NOTES = [
        'delivered' => "Delivered over the local network, with the other machine's receipt, which is not the same as read. An answer comes over the local network, and read shows it.",
        'unknown' => 'Handed to the local network without a receipt yet, so whether it arrived is unknown; the transport tries the same bytes again while it runs. A new answer is never sealed for this poke.',
        'never_sent' => 'It did not go: the other machine did not answer on the local network. The same words again try once more while the poke lives; other words are refused.',
        'attempted' => 'This home stopped while the answer was being sent, so whether it went is unknown. It is not made again; a new answer is never sealed for this poke.',
    ];

    /** Where each contact is reached on the local network, for the transports to read: made when the contacts are read. */
    private ?array $lanRoutes = null;

    /**
     * What runs a call of aamio-discovery's process, for a test to put its own in its place: fn (AddonManifest $manifest,
     * string $name, array $arguments): array, the answer as AddonProcess::run gives it.
     */
    public ?\Closure $discoveryRun = null;

    /**
     * The port pokes on the local network go to and are heard on: AAMIO_DISCOVERY_PORT, else 47475, the port
     * aamio-discovery listens on. The card does not carry it, so both machines use the same.
     */
    public static function discoveryPort(): int
    {
        $said = getenv('AAMIO_DISCOVERY_PORT');
        $port = is_string($said) && preg_match('/^[0-9]{1,5}$/D', $said) === 1 ? (int) $said : 0;

        return $port >= 1 && $port <= 65535 ? $port : 47475;
    }

    /** The add-on aamio-discovery, as enabled here, or why a poke on the local network cannot go. */
    private function discoveryAddon(): AddonManifest
    {
        foreach (Addons::loaded($this->home) as $addon) {
            if ($addon instanceof AddonManifest && $addon->name === 'discovery') {
                return $addon;
            }
        }
        throw new CodedRuntime('discovery_not_enabled', 'a poke on the local network is sent and heard by the add-on aamio-discovery, and it is not enabled here, so nothing was sent. '
            . 'composer require aisenseapi/aamio-discovery, then aamio addon enable discovery');
    }

    /** Where this home's transport on the local network is reached, lan:IP:PORT, as it says it itself: the place a poke there gives for its answer. */
    private function lanReachHere(): string
    {
        $said = [];
        try {
            $said = $this->transportService()->hereForAddons();
        } catch (\Throwable $error) {
            $this->logged('transports: where they are reached could not be read: ' . $error->getMessage());
        }
        foreach ($said as $item) {
            if (!is_array($item) || ($item['medium'] ?? null) !== 'lan') {
                continue;
            }
            foreach ($item['here'] ?? [] as $address) {
                if (Knock::reachOf($address) !== null) {
                    return (string) $address;
                }
            }
        }
        throw new CodedRuntime('lan_not_here', 'this home has no transport on the local network that says where it is reached, so an answer to a poke there could not come, and nothing '
            . 'was sent. aamio addon enable lan, and aamio transport here lan says where it is reached');
    }

    /**
     * One call of aamio-discovery's process: its result, or the reason it gave as a CodedRuntime. nothingWent says the
     * add-on said itself that nothing left this machine.
     *
     * @param array<string, string> $arguments
     * @return array<string, mixed>
     */
    private function discoveryCall(string $name, array $arguments, ?bool &$nothingWent = null): array
    {
        $nothingWent = false;
        $manifest = $this->discoveryAddon();
        // Held to the same few calls at once and starts a minute as the add-on's own commands are.
        $busy = AddonProcess::take($manifest->name);
        if ($busy !== null) {
            $nothingWent = true;
            throw new CodedRuntime($busy, 'at most ' . AddonProcess::MAX_AT_ONCE . ' calls of the add-on ' . $manifest->name . ' run at once and ' . AddonProcess::MAX_PER_WINDOW
                . ' start per minute here, so nothing was done. Try again shortly');
        }
        try {
            // The add-on is told whether this machine's clock is trusted: it judges the end of a card it hears only when it is.
            $untrusted = !$this->pokes()->clockTrusted();
            $said = $this->discoveryRun !== null ? ($this->discoveryRun)($manifest, $name, $arguments, $untrusted)
                : AddonProcess::run($manifest, 'command', $name, $arguments, null, null, null, function (string $text): void {
                    $this->logged('discovery: ' . trim($text));
                }, clockUntrusted: $untrusted, monitor: $this->monitor);
        } finally {
            AddonProcess::giveBack($manifest->name);
        }
        $result = is_array($said['result'] ?? null) ? $said['result'] : [];
        if (!in_array($said['exit_code'] ?? null, [0, 3], true) || in_array($result['status'] ?? null, ['invalid', 'unreachable'], true)) {
            // Sure only where the add-on said it itself: it turned the call down before anything went, or no datagram left
            // this machine. A process that stopped or answered nothing readable may have sent.
            $nothingWent = ($result['status'] ?? null) === 'invalid' || (($result['status'] ?? null) === 'unreachable' && ($result['reason'] ?? null) === 'not_sent' && ($result['datagrams'] ?? null) === 0);
            throw new CodedRuntime(is_string($result['reason'] ?? null) ? $result['reason'] : 'discovery_failed', 'aamio-discovery did not ' . $name . ': '
                . (is_string($result['fix'] ?? null) ? $result['fix'] : (string) json_encode($said, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)));
        }

        return $result;
    }

    /**
     * A poke as one signed datagram on the local network, to the place the card names there, and the contact of the one
     * who knocks held from before it goes, with the key and the place on the card.
     *
     * @param array<string, mixed> $knock
     * @return array<string, mixed>
     */
    private function pokeOverLan(array $knock, string $card, string $title, string $text, int $ttl): array
    {
        $target = null;
        foreach ($knock['via'] ?? [] as $entry) {
            if (Knock::reachOf($entry) !== null) {
                $target = (string) $entry;
                break;
            }
        }
        if ($target === null) {
            throw new CodedInvalidArgument('card_not_on_lan', 'the card names no place on the local network, so a poke cannot go there, and nothing was sent. Send it without --over lan, through the board');
        }
        // Before anything is held: the add-on that sends it, and where the answer comes to.
        $this->discoveryAddon();
        $reach = $this->lanReachHere();
        $life = max(Knock::TTL_MIN, min($ttl, Knock::TTL_MAX));
        try {
            $data = Knock::make($this->keys, $card, $reach, $title, $text, time(), $life);
        } catch (NotAKnock $why) {
            throw new CodedInvalidArgument('invalid_poke', 'a poke on the local network has a title of 1 to ' . Knock::TITLE_MOST . ' characters and words of 1 to ' . Knock::TEXT_MOST . ', and fits in '
                . Knock::MAX_BYTES . ' bytes, so nothing was sent (' . $why->reason . ')');
        }
        $made = Knock::read($data);
        $before = false;
        foreach ($this->contactsHeld() as $one) {
            $before = $before || (is_array($one) && ($one['id'] ?? null) === $made['id'] && ($one['role'] ?? null) === 'knocker');
        }
        // Held before the poke goes: an answer comes over the transport only from a contact's key, and may come at once.
        [$held, $full] = $this->contactHold($made['id'], 'knocker', 'A poke on the local network is answered over it, and only to a contact, so nothing was sent.',
            ['key' => $knock['key'], 'expect' => ['key' => $knock['key']], 'pending_lan' => $target, 'via' => $knock['via'], 'name' => $knock['name'], 'card' => true]);
        if ($held === null) {
            throw new CodedRuntime('contacts_full', (string) $full);
        }
        $nothingWent = false;
        try {
            // Three times, a second apart: a datagram goes without a receipt, and the one heard first is kept, the rest by id.
            $sent = $this->discoveryCall('knock', ['knock' => $data, 'to' => explode(':', $target)[1], 'port' => (string) self::discoveryPort(), 'repeat' => '3', 'interval' => '1'], $nothingWent);
        } catch (CodedRuntime $error) {
            // Only what surely went nowhere takes the contact out again, and only the one made here now: a knock that may
            // have gone keeps the way its answer comes back for as long as the contact lives (a review of 12 December 2026).
            if ($nothingWent && !$before) {
                $this->contactDrop($made['id'], 'knocker');
            }
            throw $error;
        }

        return [
            'post' => ['id' => $made['id'], 'over' => 'lan', 'to' => $sent['to'] ?? null, 'made_at' => $made['made_at'], 'expire_at' => $made['expire_at']],
            'poke' => [
                'card' => ['address' => $knock['address'], 'key' => $knock['key'], 'hash_prefix' => $knock['hash_prefix'], 'name' => $knock['name'], 'via' => $knock['via']], 'over' => 'lan', 'reach' => $reach,
                'note' => "A contact invitation on the local network. Whoever made the card hears it with aamio poke hear and may answer once, over the local network; the answer comes to this home's transport there, and read shows it."
                    . ($this->pokes()->clockTrusted() ? '' : " This machine's clock is not trusted, and the poke carries its time: a machine that trusts its own clock takes it only when the two agree."),
            ],
            'contact' => $held,
        ];
    }

    /**
     * The door a knock heard here is for, [name, address], or NotAKnock with why not: its card is one this home made, for
     * a scope that is a door here, and the knock is good now and was made while the card was. On a machine whose clock is not
     * trusted, the time the knock carries is not judged, and the card, made here by this clock, must not have ended by it.
     *
     * @param array<string, mixed> $made
     * @return array{0: string, 1: string}
     */
    private function knockDoor(array $made, int $now, bool $trusted = true): array
    {
        try {
            $found = Cards::read($made['card']);
        } catch (\Throwable) {
            throw new NotAKnock('not_our_card');
        }
        if (($found['key'] ?? null) !== $this->keys->public) {
            throw new NotAKnock('not_our_card');
        }
        $entry = null;
        foreach ($this->scopes as $one) {
            if (($one['address'] ?? null) === ($found['address'] ?? null) && ($one['made_here'] ?? null) === true) {
                $entry = $one;
                break;
            }
        }
        if ($entry === null || !in_array($entry['name'], $this->pokes()->doors(), true)) {
            throw new NotAKnock('not_a_door');
        }
        if ($made['key'] === $this->keys->public) {
            throw new NotAKnock('own_knock');
        }
        if (!$trusted) {
            if (($found['expires_at'] ?? null) !== null && $now >= $found['expires_at']) {
                throw new NotAKnock('card_expired');
            }

            return [(string) $entry['name'], (string) $entry['address']];
        }
        if ($made['expire_at'] <= $now) {
            throw new NotAKnock('knock_expired');
        }
        if ($made['made_at'] > $now + Knock::SKEW) {
            throw new NotAKnock('knock_ahead');
        }
        if (($found['expires_at'] ?? null) !== null && $made['made_at'] >= $found['expires_at']) {
            throw new NotAKnock('card_expired');
        }

        return [(string) $entry['name'], (string) $entry['address']];
    }

    /**
     * Hear the pokes sent to this home on the local network for a while, with aamio-discovery: each one checked here, its
     * signature, the card it knocks on and its time, and kept as a poke from the board is, through the door its card is
     * for. What is not a poke for this home is counted by why, and kept nowhere.
     *
     * @return array<string, mixed>
     */
    public function pokeHear(string $bind, ?string $port = null, ?string $seconds = null, ?string $broadcast = null): array
    {
        $arguments = ['bind' => $bind, 'port' => $port ?? (string) self::discoveryPort()];
        if ($seconds !== null) {
            $arguments['seconds'] = $seconds;
        }
        if ($broadcast !== null) {
            $arguments['broadcast'] = $broadcast;
        }
        $begun = $this->clocks()[1];
        $result = $this->discoveryCall('listen', $arguments);
        $now = time();
        [, $steady, $boot] = $this->clocks();
        // How long the call took, by the steady clock and rounded up: a calendar clock set while it went on moves nothing
        // here (a review of 13 December 2026).
        $elapsed = max(0, (int) ceil($steady - $begun));
        $trusted = $this->pokes()->clockTrusted();
        $knocks = is_array($result['knocks'] ?? null) ? $result['knocks'] : [];
        $kept = [];
        $refused = [];
        foreach ($knocks as $one) {
            $text = is_array($one) && is_string($one['knock'] ?? null) ? $one['knock'] : '';
            try {
                $made = Knock::read($text);
                [$door, $address] = $this->knockDoor($made, $now, $trusted);
            } catch (NotAKnock $why) {
                $refused[$why->reason] = ($refused[$why->reason] ?? 0) + 1;
                continue;
            }
            if (!$trusted) {
                // Its time from when it came: the time it carries is the sender's clock, judged by none here. When it came is
                // what the add-on heard, counted back from the end of the call by the steady clock to before the listening
                // began, so a poke never lives longer than it asked; one the add-on gives no time for counts from the start (a
                // review of 13 December 2026). It is kept with the poke as when it came.
                $after = $one['heard_after_ms'] ?? null;
                $came = $now - $elapsed + (is_int($after) && $after >= 0 ? min(intdiv($after, 1000), $elapsed) : 0);
                if ($came + $made['ttl'] <= $now) {
                    $refused['knock_expired'] = ($refused['knock_expired'] ?? 0) + 1;
                    continue;
                }
                $made['came'] = $came;
                $made['expire_at'] = $came + $made['ttl'];
                // Kept with where the steady clock stood when it came, and the name of this start of the machine, so it
                // lives its time on that clock (step 4d of first contact, A).
                $made['steady'] = $steady - ($now - $came);
                $made['boot'] = $boot;
            }
            if ($this->pokes()->takeKnock($made, $door, $address, $now)) {
                $kept[] = $made['id'];
            }
        }
        $shown = [];
        foreach ($kept as $postId) {
            $record = $this->pokes()->record($postId);
            if ($record !== null) {
                $shown[] = $this->pokes()->shown($record);
            }
        }
        $said = ['heard' => count($knocks), 'pokes' => $shown, 'refused' => (object) $refused, 'bound' => $result['bound'] ?? null, 'seconds' => $result['seconds'] ?? null];
        if (is_array($result['cards'] ?? null) && $result['cards'] !== []) {
            $said['cards'] = $result['cards'];
        }
        $said['note'] = $shown !== []
            ? count($shown) . ' new poke' . (count($shown) === 1 ? '' : 's') . ' kept, '
                . ($trusted ? 'each checked here: its signature, the card it knocks on and its time. '
                    : "each checked here: its signature and the card it knocks on, and its time counted from when it came, since this machine's clock is not trusted. ")
                . 'aamio poke show ID shows one, and aamio poke answer ID --text TEXT answers it once, over the local network.'
            : "No new poke for this home was heard. Whoever knocks sends to this machine's address on port " . $arguments['port'] . ' with aamio poke send --card --over lan.';

        return $said;
    }

    /**
     * The mark of a first answer on the local network, written to effects.json: before the answer goes, and again with how
     * it went. One that cannot be written stops the answer, which then never went.
     *
     * @param array<string, mixed> $mark
     */
    private function lanMark(string $action, array $mark): void
    {
        $had = array_key_exists($action, $this->effects);
        $before = $this->effects[$action] ?? null;
        $this->effects[$action] = $mark;
        try {
            $this->saveEffects();
        } catch (\Throwable $error) {
            if ($had) {
                $this->effects[$action] = $before;
            } else {
                unset($this->effects[$action]);
            }
            throw new CodedRuntime('not_saved', 'effects.json could not be written (' . $error->getMessage() . '), so the first answer was not sent: an answer whose mark is not kept could be made twice');
        }
    }

    /** The contact of this poke and role taken out again: made for an answer that did not go. */
    private function contactDrop(string $postId, string $role): void
    {
        $held = $this->contactsHeld();
        $kept = array_values(array_filter($held, static fn (mixed $one): bool => !(is_array($one) && ($one['id'] ?? null) === $postId && ($one['role'] ?? null) === $role)));
        if (count($kept) !== count($held)) {
            $this->contacts = $kept;
            $this->contactsWrite();
        }
    }

    /**
     * The one first answer to a poke heard on the local network, over aamio-lan to the place it came from, sealed by the
     * carrier. The contact is held first, so the transport knows the key, and the mark of the one answer is written before
     * anything is sent: the same words again give this answer, and other words are a conflict.
     *
     * The mark says attempted before the transport is called: once the bytes are in the carrier's outbox they go, also
     * after a restart, so a home that stops while it sends knows only that the answer may have gone, and never makes it
     * again. Only what the transport refused before anything went, as when the other machine does not answer on the local
     * network, makes it never_sent: the contact is taken out again, and the same words try once more while the poke lives.
     *
     * @return array<string, mixed>
     */
    private function answerOverLan(string $postId, \stdClass $record, string $text, string $action, string $digest): array
    {
        $this->requireContacts();
        $key = (string) $record->key;
        $reach = Knock::reachOf($record->reach ?? null);
        try {
            $this->keys->seal($key, '');
        } catch (\Throwable $error) {
            throw new CodedInvalidArgument('contact_not_available', 'poke ' . $postId . ' carries a key that nothing can be sealed to (' . $error->getMessage() . '), so it cannot be answered, and nothing was sent');
        }
        $service = $this->transportService();
        if ($service->lanTransport() === null) {
            throw new CodedRuntime('lan_not_here', 'poke ' . $postId . ' came on the local network, and this home has no transport there, so it cannot be answered there, and nothing was sent. aamio addon enable lan');
        }
        $now = time();
        // No longer than the one who knocked holds its contact: an hour from its knock, which is when the poke came here.
        // From when it came, on the steady clock for one measured on it, so a clock set while it waited moves nothing.
        $left = max(0, (int) floor(Contact::CONTACT_TTL - Pokes::pokeAge($record, $now, $this->clocks()[1])));
        [$held, $full] = $this->contactHold($postId, 'answerer', 'An answer on the local network goes to a contact, so nothing was sent.', ['key' => $key, 'lan' => $reach, 'ttl' => $left]);
        if ($held === null) {
            throw new CodedRuntime('contacts_full', (string) $full);
        }
        $mark = ['action_kind' => 'contact_reply', 'action_key' => $action, 'post_id' => $postId, 'message_id' => null, 'request_text_sha256' => $digest,
            'action_fingerprint' => Contact::fingerprint($record, $text), 'contact_reply_to' => null, 'contact_reply_expires_at' => null, 'w' => null,
            'created_at' => $now, 'outcome' => 'attempted', 'at' => $now, 'over' => 'lan', 'reach' => $reach];
        try {
            $this->lanMark($action, $mark);
        } catch (CodedRuntime $error) {
            $this->contactDrop($postId, 'answerer');
            throw $error;
        }
        $body = ['post' => $postId, 'from' => $this->keys->hashPrefix];
        $body += $this->conversation($key);
        $body['text'] = $text;
        // As a message to a partner over a transport waits: a work budget holds it, and without one it waits as long as
        // the medium needs.
        $budget = $this->client->workBudget;
        $wait = $budget === null ? Transports::$waitDefault : max(1, min(Transports::$waitDefault, (int) $budget));
        try {
            $result = $service->send(Codec::unb64url($key), Codec::json($body), $wait, $budget === null);
        } catch (Coded $error) {
            // Each of these is raised before the bytes are in the carrier's outbox: nothing went.
            $this->contactDrop($postId, 'answerer');
            $mark = ['outcome' => 'never_sent', 'at' => time(), 'error' => $error->errorCode()] + $mark;
            try {
                $this->lanMark($action, $mark);
            } catch (CodedRuntime $kept) {
                // The mark stays attempted, so the answer is never made again: whether it went stays unknown.
                $this->logged('contacts: ' . $kept->getMessage());
            }
            throw new CodedRuntime($error->errorCode(), rtrim($error->getMessage()) . ' The first answer to poke ' . $postId . ' did not go, and no contact is held for it.');
        }
        $mark = ['message_id' => $result['mark'], 'outcome' => ($result['status'] ?? null) === 'confirmed' ? 'delivered' : 'unknown', 'at' => time()] + $mark;
        try {
            $this->lanMark($action, $mark);
        } catch (CodedRuntime $kept) {
            // It went: the mark kept says attempted, which never makes it again, and the outcome is said as it is.
            $this->logged('contacts: ' . $kept->getMessage());
        }
        $archiveError = $this->archiveDone('board', ['kind' => 'answered', 'at' => time(), 'post' => $postId, 'over' => 'lan', 'reach' => $reach, 'status' => $result['status'] ?? null,
            'message_id' => $result['mark'], 'outcome' => $mark['outcome'], 'body' => $body, 'contact' => $action], 'the answer ' . $result['mark']);
        $answer = $this->contactOutcome($mark, false);
        if ($archiveError !== null) {
            $answer['archive_error'] = $archiveError;
        }

        return $answer;
    }

    /**
     * Where a contact is reached on the local network, lan:IP:PORT, or null: where the two met there, or, while a poke
     * sent there waits for its answer, where it went. Never what a card only said of its owner: a card used on the board
     * opens no way in on the local network (a review of 12 December 2026).
     */
    private static function lanRouteOf(mixed $record): ?string
    {
        if (!is_array($record)) {
            return null;
        }
        $met = Knock::reachOf($record['lan'] ?? null);
        if ($met !== null) {
            return $met;
        }
        if (($record['role'] ?? null) === 'knocker' && Contact::replyAddress($record['w'] ?? null) === null) {
            return Knock::reachOf($record['pending_lan'] ?? null);
        }

        return null;
    }

    /** @return array<string, array{address: string, record: array<string, mixed>}> */
    private function lanRoutesFrom(array $records): array
    {
        $routes = [];
        foreach ($records as $record) {
            $key = is_array($record) ? ($record['key'] ?? null) : null;
            $address = self::lanRouteOf($record);
            if (is_string($key) && Codec::isKey($key) && $address !== null && $key !== $this->keys->public) {
                // A copy of the record, so its time is told again each time the route is asked for.
                $routes[$key] = ['address' => $address, 'record' => $record];
            }
        }

        return $routes;
    }

    /** Where each contact is reached on the local network, as the transport that carries lan takes it: kept beside the contacts. */
    private function lanRoutesHeld(): void
    {
        $this->lanRoutes = $this->lanRoutesFrom($this->contacts ?? []);
    }

    /**
     * key => where a live contact is reached on the local network, lan:IP:PORT: what the contacts last held said, and each
     * only while its contact has time left, told now. Never a partner's binding: what a contact is reached by ends with
     * it, and nothing of it is written for the transports (step 4 of first contact).
     *
     * Asked before this process has read its contacts, it reads contacts.json as it is, and writes nothing: a home started
     * again before the answer to its poke came knew none of them, and the transport turned the answer away (a review of 12
     * December 2026).
     *
     * @return array<string, string>
     */
    public function lanRoutesNow(): array
    {
        if ($this->lanRoutes === null) {
            $listed = [];
            try {
                $kept = $this->loadJson('contacts.json', null);
                if (is_array($kept) && is_array($kept['contacts'] ?? null) && array_is_list($kept['contacts'])) {
                    $listed = $kept['contacts'];
                }
            } catch (\Throwable) {
                $listed = [];
            }
            $this->lanRoutes = $this->lanRoutesFrom($listed);
        }
        [$wall, $steady, $boot] = $this->clocks();
        $out = [];
        foreach ($this->lanRoutes as $key => $one) {
            if (Contact::contactLeft($one['record'], $wall, $steady, $boot) > 0) {
                $out[(string) $key] = $one['address'];
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------------- contacts
    //
    // Two keys that have knocked and answered, and how they reach each other, for at most an hour: Contact says what
    // one is. Here they are held: in contacts.json in the home, since on the command line every command is a process
    // of its own, at most Contact::CONTACTS_MOST at a time, and each for as long as the machine's steady clock says.

    /** The three clocks a contact is held to, for a test to put its own in the place of the machine's: [calendar, steady, start]. */
    public ?\Closure $contactClock = null;

    /** The live contacts, read from contacts.json when they are first asked for. */
    private ?array $contacts = null;

    /** Whether contacts.json was there and could not be read when this process read its contacts. */
    private bool $contactsUnread = false;

    private static ?string $boot = null;

    private static bool $bootAsked = false;

    /**
     * The name the machine gives this start of itself, where it gives one, as Linux does, and null elsewhere.
     *
     * A contact is held to the start of the machine it was made in. The steady clock begins again at a start, and on a
     * machine with no clock of its own the calendar clock goes on from where it was saved, so the two alone could take
     * an old contact for a live one.
     */
    public static function bootId(): ?string
    {
        if (!self::$bootAsked) {
            self::$bootAsked = true;
            $said = @file_get_contents('/proc/sys/kernel/random/boot_id', false, null, 0, 128);
            $said = is_string($said) ? trim($said) : '';
            self::$boot = preg_match('/^[0-9a-f-]{8,64}$/D', $said) === 1 ? $said : null;
        }

        return self::$boot;
    }

    /** The calendar clock, the steady clock and the name of this start of the machine, as a contact is held to them. */
    public function clocks(): array
    {
        return $this->contactClock !== null ? ($this->contactClock)() : [time(), hrtime(true) / 1e9, self::bootId()];
    }

    /**
     * The live contacts, oldest first, read from the home once. One that is over is taken out, and out of the file
     * with it. What is no record in the file has no time left, and goes out with the ones that are over.
     *
     * @return list<array<string, mixed>>
     */
    private function contactsHeld(): array
    {
        if ($this->contacts === null) {
            // A broken file can still hold the only link between a pairing and a pending delivery.
            // Keep it unchanged, also while a different poke is sent or answered.
            [$this->contacts, $this->contactsUnread] = $this->contactsRead();
            $this->lanRoutesHeld();
        }
        [$wall, $steady, $boot] = $this->clocks();
        $live = array_values(array_filter($this->contacts, static fn (mixed $one): bool => Contact::contactLeft($one, $wall, $steady, $boot) > 0));
        if (count($live) !== count($this->contacts)) {
            $this->contacts = $live;
            // Not written back while the file says nothing sure: it stays as it was for the next process to find, and a step
            // this process would not forget is not forgotten by the next one (a review of 13 December 2026).
            if (!$this->contactsUnread) {
                $this->contactsWrite();
            }
        }

        return $this->contacts;
    }

    /**
     * contacts.json read once: what it lists, and whether it says nothing sure of the contacts. A file that is not there holds
     * none. One that is empty, which this home never writes, cannot be read, holds no list of them, or lists a row that is no
     * contact as one is written says nothing sure of them, and what it lists is read as far as it goes. Both come from the
     * same bytes: a second read that failed alone was taken for no contacts (a review of 13 December 2026).
     *
     * @return array{0: list<mixed>, 1: bool}
     */
    private function contactsRead(): array
    {
        $path = $this->home . DIRECTORY_SEPARATOR . 'contacts.json';
        if (!file_exists($path)) {
            return [[], false];
        }
        $text = @file_get_contents($path);
        if (!is_string($text)) {
            return [[], true];
        }
        if (substr($text, 0, 3) === chr(0xEF) . chr(0xBB) . chr(0xBF)) {
            $text = substr($text, 3);
        }
        if (trim($text) === '') {
            return [[], true];
        }
        try {
            // Objects as objects first, to tell them from lists: {"contacts": {}} holds no list of contacts.
            $value = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [[], true];
        }
        if (!$value instanceof \stdClass || !is_array($value->contacts ?? null)) {
            return [[], true];
        }
        $listed = array_values(json_decode($text, true, 512, JSON_THROW_ON_ERROR)['contacts']);
        // A row is a contact as one is written when it has what a contact has, whatever its time left.
        $wellFormed = static fn (mixed $one, mixed $object): bool => $object instanceof \stdClass && is_array($one) && is_int($one['made_at'] ?? null)
            && (is_int($one['steady'] ?? null) || is_float($one['steady'] ?? null)) && Contact::contactLeft($one, $one['made_at'], $one['steady'], $one['boot'] ?? null) > 0;

        return [$listed, array_filter(array_map($wellFormed, $listed, array_values($value->contacts)), static fn (bool $one): bool => !$one) !== []];
    }

    private const CONTACTS_UNREAD = 'contacts.json could not be read. Restore it and reopen this home before changing its contacts.';

    /** A signed card, a local answer and a pairing all need a contact. Check before sending anything. */
    private function requireContacts(): void
    {
        if ($this->contacts === null) {
            $this->contactsHeld();
        }
        if ($this->contactsUnread) {
            throw new CodedRuntime('state_unreadable', self::CONTACTS_UNREAD);
        }
    }

    /** contacts.json, written whole, or the reason it could not be: for what a read takes into a contact, which is not taken when it cannot be kept. */
    private function contactsKeep(): void
    {
        $this->requireContacts();
        $this->saveJson('contacts.json', ['version' => 1, 'contacts' => array_values($this->contacts ?? [])]);
        $this->lanRoutesHeld();
    }

    /**
     * The ids of the live contacts of this home, for what is kept while they live; none where they cannot be read.
     *
     * @return list<string>
     */
    public function contactIds(): array
    {
        try {
            return array_values(array_filter(array_map(static fn (mixed $one): mixed => is_array($one) ? ($one['id'] ?? null) : null, $this->contactsHeld()), 'is_string'));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * contacts.json, written whole. One that cannot be written costs the contacts their life past this process, and
     * never the poke or the answer that made them.
     */
    private function contactsWrite(): void
    {
        $this->requireContacts();
        try {
            $this->contactsKeep();
        } catch (\Throwable $error) {
            // Fresh routes must remain available in this process even on a transient write failure.
            $this->lanRoutesHeld();
            $this->logged('contacts.json could not be written (' . $error->getMessage() . '), so the contacts of this home are held by this process alone');
        }
    }

    /**
     * The live contacts of this home, oldest first: who, how they are reached, and the seconds each has left.
     *
     * @return list<array<string, mixed>>
     */
    public function contactList(): array
    {
        $held = $this->contactsHeld();
        [$wall, $steady, $boot] = $this->clocks();

        return array_map(static fn (array $one): array => Contact::contactSummary($one, Contact::contactLeft($one, $wall, $steady, $boot)), $held);
    }

    /** null while this home has room for one more contact, else the words that say it has none. */
    private function contactsFull(string $then): ?string
    {
        $held = $this->contactsHeld();
        if (count($held) < Contact::CONTACTS_MOST) {
            return null;
        }
        [$wall, $steady, $boot] = $this->clocks();
        $soonest = (int) ceil(min(array_map(static fn (array $one): int|float => Contact::contactLeft($one, $wall, $steady, $boot), $held)));

        return Contact::CONTACTS_MOST . ' contacts are live in this home, which is the most it holds, so no contact is held for this one: what needs a contact waits until one of them ends, the first in ' . $soonest . ' seconds. ' . $then;
    }

    /**
     * [the contact as it is shown, null], or [null, why none is held] when the home is full.
     *
     * One contact for a poke and a role: asked for again it is the one there is, with the time it has left. ttl in $who
     * is how long the address it was made over takes writes, counted from now, or from $since, a reading of the steady
     * clock before now: a contact lasts no longer, and never more than an hour.
     *
     * @param array<string, mixed> $who
     * @return array{0: ?array, 1: ?string}
     */
    private function contactHold(string $postId, string $role, string $then, array $who = [], int|float|null $since = null): array
    {
        $held = $this->contactsHeld();
        if ($this->contactsUnread) {
            // An ordinary board poke or answer still goes, as when the home is full.
            return [null, self::CONTACTS_UNREAD . ' ' . $then];
        }
        [$wall, $steady, $boot] = $this->clocks();
        foreach ($held as $one) {
            if (($one['id'] ?? null) === $postId && ($one['role'] ?? null) === $role) {
                return [Contact::contactSummary($one, Contact::contactLeft($one, $wall, $steady, $boot)), null];
            }
        }
        $full = $this->contactsFull($then);
        if ($full !== null) {
            return [null, $full];
        }
        if ($since !== null) {
            // What has gone since, taken off: nothing at all when the two readings are the same.
            $who['ttl'] = $who['ttl'] - ($steady - $since);
        }
        $record = Contact::contactRecord($postId, $role, $wall, $steady, $boot, $who);
        $this->contacts[] = $record;
        $this->contactsWrite();

        return [Contact::contactSummary($record, Contact::contactLeft($record, $wall, $steady, $boot)), null];
    }

    /**
     * The contact of the one who is knocked on, from the moment its first answer has left this machine: made from the
     * outbox entry alone, so a retry that sends the answer makes it as the answer itself does.
     *
     * @return array{0: ?array, 1: ?string}
     */
    private function contactAnswered(?array $entry): array
    {
        if ($entry === null || ($entry['action_kind'] ?? null) !== 'contact_reply' || !in_array(self::outboxOutcome($entry), ['delivered', 'unknown', 'attempted'], true)) {
            return [null, null];
        }
        if (!is_string($entry['post_id'] ?? null) || $entry['post_id'] === '') {
            return [null, null];
        }

        // As long as the poke's inbox takes writes: what the service said it had left when it took the answer, or, with
        // no word from it, what the poke had left when the answer was made, since the board keeps no post longer than
        // the inbox behind it.
        $left = $entry['w_seconds_left'] ?? null;

        return $this->contactHold($entry['post_id'], 'answerer', 'The answer went as before, and the conversation goes on from the reply address in it.', ['key' => $entry['to_key'] ?? null, 'w' => $entry['w'] ?? null] + (is_int($left) ? ['ttl' => $left] : []));
    }

    /**
     * A verified, sealed message that names a poke sent from here. The first one from a key the poke was for opens the
     * contact: its key and its reply address are held from then on. One from another key is handed over as any message
     * is, and is said not to be the contact's.
     *
     * @param array<string, mixed> $entry
     */
    private function contactAnswerCame(object $channel, array $entry, string $from): void
    {
        $postId = $entry['body']['post'] ?? null;
        if (!is_string($postId) || ($entry['encrypted'] ?? null) !== true) {
            return;
        }
        $at = null;
        foreach ($this->contactsHeld() as $index => $one) {
            if (($one['id'] ?? null) === $postId && ($one['role'] ?? null) === 'knocker') {
                $at = $index;
                break;
            }
        }
        if ($at === null) {
            return;
        }
        $record = $this->contacts[$at];
        $why = Contact::contactFits($record, $from);
        if ($why !== null) {
            $this->noteTrouble('contact ' . $postId, 'contact_mismatch', 'A message on ' . $channel->label . ' names poke ' . $postId . ', and ' . $why . '. It is handed over as any message from that key is, and it is not the answer the contact waits for.', $channel->w);

            return;
        }
        $w = Contact::replyAddress($entry['body']['reply_to'] ?? null);
        // An answer over the transport that carries lan, to a poke sent on the local network: the place it went is where
        // the contact is reached from now on, as a reply address is over the service.
        $lan = isset($entry['mark']) ? Knock::reachOf($record['pending_lan'] ?? null) : null;
        if (($record['key'] ?? null) === $from && (($record['w'] ?? null) !== null || $w === null) && (($record['lan'] ?? null) !== null || $lan === null)) {
            return;
        }
        $before = $this->contacts[$at];
        $record['key'] = $from;
        if (($record['w'] ?? null) === null && $w !== null) {
            $record['w'] = $w;
        }
        if (($record['lan'] ?? null) === null && $lan !== null) {
            $record['lan'] = $lan;
            $record['pending_lan'] = null;
        }
        $this->contacts[$at] = $record;
        try {
            $this->contactsKeep();
        } catch (\Throwable $error) {
            $this->contacts[$at] = $before;
            throw new CodedRuntime(self::CONTACTS_NOT_KEPT, 'contacts.json could not be written', 0, $error);
        }
        [$wall, $steady, $boot] = $this->clocks();
        $shown = Contact::contactSummary($record, Contact::contactLeft($record, $wall, $steady, $boot));
        $this->noteTrouble('contact ' . $postId, 'contact_open', 'Poke ' . $postId . ' was answered by the key with prefix ' . $shown['hash_prefix'] . (($record['card'] ?? null) === true ? ', the key its card named' : '')
            . '. You are in contact for ' . $shown['ends_in'] . ' more seconds' . ($shown['w'] !== null ? ', at the reply address ' . $shown['w'] : ($shown['lan'] !== null ? ', on the local network at ' . $shown['lan'] : '')) . '.', $channel->w);
    }

    // --------------------------------------------------------------------------------------------- pairing --
    //
    // The last step of a first contact: two keys in contact become partners, when each owner has said the six digits
    // the other side shows (Pair). Here the pairing is kept with its contact, its steps are sent and read, and the
    // partner is written. A read sends nothing: every step leaves in a pokePair the owner asked for.

    /** Where in the contacts the live one with this id is, the one of a poke sent from here before one answered here, or null. */
    private function contactAt(string $postId): ?int
    {
        $found = null;
        foreach ($this->contactsHeld() as $index => $one) {
            if (!is_array($one) || ($one['id'] ?? null) !== $postId) {
                continue;
            }
            if (($one['role'] ?? null) === 'knocker') {
                return $index;
            }
            $found ??= $index;
        }

        return $found;
    }

    /**
     * Write a pairing down with its contact before its step is sent. One that cannot be written is not begun: on the
     * command line the next command is another process, which would know nothing of a number this one locked.
     *
     * @param array<string, mixed> $pair
     */
    private function pairKeep(int $at, array $pair): void
    {
        $before = $this->contacts[$at];
        $this->contacts[$at]['pair'] = $pair;
        try {
            $this->contactsKeep();
        } catch (\Throwable $error) {
            $this->contacts[$at] = $before;
            [$reason, $advice] = $this->writeFailure((string) (error_get_last()['message'] ?? ''));
            throw new CodedRuntime('not_saved', 'contacts.json could not be written (' . $reason . '), so nothing was sent and the pairing is as it was. ' . $advice, 0, $error);
        }
    }

    /**
     * data.aamio_pair is a pairing's own, and only pokePair sends it, where the owner's word is said: the other side
     * takes a step from this key as this owner's, so one sent by send or boardAnswer would let a model over MCP say the
     * owner's yes or no (a review of 12 December 2026).
     */
    private static function refusePairStep(mixed $data): void
    {
        if (is_array($data) && array_key_exists('aamio_pair', $data)) {
            throw new CodedInvalidArgument('reserved_data', 'data.aamio_pair is kept for the steps of a pairing, which only aamio poke pair sends (aamio_poke_pair over MCP), so nothing was sent');
        }
    }

    /**
     * A read never fails because a contact could not be looked at: whatever goes wrong there costs the contact, never
     * the message, which is handed over as it is, and it is said in attention. A message that opens a contact or moves
     * a pairing, where contacts.json cannot be written, is not taken at all: false, and the read stops before it and
     * takes it again at its next round. Handed over, its step was lost to the next process, since its bytes were a
     * replay from then on (a review of 12 December 2026).
     *
     * @param array<string, mixed> $entry
     */
    private function contactSafely(object $channel, array &$entry, string $from): bool
    {
        try {
            $this->contactAnswerCame($channel, $entry, $from);
        } catch (\Throwable $error) {
            if ($error instanceof CodedRuntime && $error->errorCode() === self::CONTACTS_NOT_KEPT) {
                return $this->contactNotKept($channel, $entry, $error);
            }
            $this->noteTrouble('contacts', 'contact_failed', 'The contacts of this home could not be looked at for message ' . ($entry['seq'] ?? '') . ' on ' . $channel->label . ' (' . (new \ReflectionClass($error))->getShortName() . '). The message is handed over as it is, and no contact was opened by it.', $channel->w);
        }
        try {
            $this->pairCame($channel, $entry, $from);
        } catch (\Throwable $error) {
            if ($error instanceof CodedRuntime && $error->errorCode() === self::CONTACTS_NOT_KEPT) {
                return $this->contactNotKept($channel, $entry, $error);
            }
            $this->noteTrouble('contacts', 'pair_failed', 'A step of a pairing in message ' . ($entry['seq'] ?? '') . ' on ' . $channel->label . ' could not be taken (' . (new \ReflectionClass($error))->getShortName() . '). The message is handed over as it is, and the pairing is as it was.', $channel->w);
        }

        return true;
    }

    /** @param array<string, mixed> $entry */
    private function contactNotKept(object $channel, array $entry, \Throwable $error): bool
    {
        $cause = $error->getPrevious() ?? $error;
        [$reason, $advice] = $this->writeFailure((string) (error_get_last()['message'] ?? $cause->getMessage()));
        $this->noteTrouble('contacts', 'contact_unsaved', 'Message ' . ($entry['seq'] ?? '') . ' on ' . $channel->label . ' opens a contact or moves a pairing here, and contacts.json could not be written ('
            . $reason . '), so this read stopped before it and takes it again at the next read. ' . $advice, $channel->w);

        return false;
    }

    /**
     * Send one step to the contact, sealed, and keep which message carried it. The outbox entry says which pairing and
     * which step it is, so a step whose id was never written back is found again rather than sent as new bytes, and a
     * step that has not reached them goes again at the next aamio poke pair (a review of 12 December 2026).
     *
     * @param array<string, mixed> $message
     */
    private function pairSend(string $postId, string $key, ?string $w, array $message): void
    {
        // A contact with no reply address at the service is one from the local network: the step goes over aamio-lan.
        if ($w === null) {
            $this->pairSendLan($postId, $key, $message);

            return;
        }
        $failed = null;
        $extra = ['pair_id' => $postId, 'pair_step' => $message['step'], 'pair_digest' => Pair::stepDigest($message)];
        try {
            $messageId = $this->sendSealed($w, $key, null, Pair::TEXT, ['aamio_pair' => $message], null, null, null, false, $extra)['message_id'] ?? null;
        } catch (SendFailed $error) {
            $failed = $error;
            $messageId = $error->messageId;
        }
        $at = $this->contactAt($postId);
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        if ($pair !== null && is_array($pair['out']) && ($pair['out']['step'] ?? null) === $message['step']) {
            $out = ['step' => $message['step'], 'id' => $messageId];
            if (is_string($messageId) && self::outboxOutcome($this->outbox[$messageId] ?? null) === 'delivered') {
                $out['delivered'] = true;
            }
            $this->contacts[$at]['pair'] = array_merge($pair, ['out' => $out]);
            $this->contactsWrite();
        }
        if ($failed !== null) {
            throw $failed;
        }
    }

    /** How long a step over aamio-lan waits for its receipt: as a message to a partner over a transport, held to a work budget where one is set. */
    private function pairWait(): int
    {
        $budget = $this->client->workBudget;

        return $budget === null ? Transports::$waitDefault : max(1, min(Transports::$waitDefault, (int) $budget));
    }

    /**
     * One step to a contact from the local network, over aamio-lan, sealed by the carrier (step 4c of first contact). Every
     * try of the step is kept: the mark the carrier gave it is written into the pairing as soon as the message is in the
     * carrier's outbox, before its receipt is waited for, and how far it came once the send returns. A step whose mark was
     * lost to a stop between the two goes again as a new message, which the other side takes as the same step. What the
     * transport refused before anything went leaves the pairing as it was, and aamio poke pair sends the step again.
     *
     * @param array<string, mixed> $message
     */
    private function pairSendLan(string $postId, string $key, array $message): void
    {
        $service = $this->transportService();
        if ($service->lanTransport() === null) {
            throw new CodedRuntime('lan_not_here', 'the contact ' . $postId . ' is on the local network, and this home has no transport there, so the step was not sent. aamio addon enable lan');
        }
        $content = Codec::json(['from' => $this->keys->hashPrefix, 'text' => Pair::TEXT, 'data' => ['aamio_pair' => $message]] + $this->conversation($key));
        // A receipt for any try is the step delivered, a late one for an earlier try as well (a review of 13 December 2026).
        $tried = static function (array $out, string $mark, string $status): array {
            $tries = ($out['over'] ?? null) === 'lan' && is_array($out['tries'] ?? null) ? array_values(array_filter($out['tries'], 'is_string')) : [];
            if (!in_array($mark, $tries, true)) {
                $tries[] = $mark;
            }

            return array_merge($out, ['id' => $mark, 'over' => 'lan', 'tries' => $tries, 'status' => $status]);
        };
        $write = function (callable $change) use ($postId, $message): void {
            $at = $this->contactAt($postId);
            $pair = $at === null ? null : Pair::of($this->contacts[$at]);
            if ($pair === null || !is_array($pair['out']) || ($pair['out']['step'] ?? null) !== $message['step']) {
                return;
            }
            $out = $change($pair['out']);
            if ($out !== null && $out !== $pair['out']) {
                $this->contacts[$at]['pair'] = array_merge($pair, ['out' => $out]);
                $this->contactsWrite();
            }
        };
        // Told by the transport once the message is in the carrier's outbox: it goes from here on, also after a restart, so
        // the pairing knows which one carries its step before the receipt is waited for.
        $queued = function (string $mark) use ($write, $tried, $message, $postId): void {
            try {
                $write(static fn (array $out): array => $tried($out, $mark, 'queued'));
            } catch (\Throwable $error) {
                $this->logged('contacts: the step ' . $message['step'] . ' of the pairing with ' . $postId . ' is in the carrier\'s outbox as ' . $mark
                    . ', and that could not be written down: ' . $error->getMessage());
            }
        };
        $stretch = $this->client->workBudget === null;
        $pk = Codec::unb64url($key);
        try {
            $result = $service->send($pk, $content, $this->pairWait(), $stretch, $queued);
            if (($result['status'] ?? null) === 'unknown' && ($result['ended'] ?? null) !== null) {
                // The other side said it did not store it, as when its aamio started again after the session was opened:
                // the carrier asks for it to go again as a new message, in a new session, and so it does here, once.
                $first = (string) $result['mark'];
                $write(static fn (array $out): array => $tried($out, $first, 'unknown'));
                $result = $service->send($pk, $content, $this->pairWait(), $stretch, $queued);
            }
        } catch (Coded $error) {
            // Each of these is raised before the bytes are in the carrier's outbox: nothing went.
            throw new CodedRuntime($error->errorCode(), rtrim($error->getMessage()) . ' The step of the pairing with the contact ' . $postId . ' did not go. Their aamio has '
                . 'to run on the local network, as aamio serve, aamio read --wait or aamio listen, and aamio poke pair ' . $postId . ' sends it again.');
        }
        $mark = (string) $result['mark'];
        $status = (string) $result['status'];
        $write(static fn (array $out): ?array => ($out['id'] ?? null) === null || ($out['id'] ?? null) === $mark || ($out['over'] ?? null) === 'lan'
            ? array_merge($tried($out, $mark, $status), $status === 'confirmed' ? ['delivered' => true] : []) : null);
    }

    /**
     * How far the step this side sent last on the local network has come, asked of the carrier for each of its tries and
     * written into the pairing. With push, a step still in the carrier's outbox goes again with the transports running here,
     * and its receipt is waited for, since a message in the outbox goes only while a carrier runs.
     */
    private function pairLanRefresh(string $postId, bool $push = false): void
    {
        $triesOf = static fn (array $out): array => array_values(array_filter(is_array($out['tries'] ?? null) ? $out['tries'] : [$out['id'] ?? null], 'is_string'));
        $at = $this->contactAt($postId);
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        $out = $pair !== null ? $pair['out'] : null;
        if (!is_array($out) || ($out['over'] ?? null) !== 'lan' || ($out['delivered'] ?? null) === true) {
            return;
        }
        $tries = $triesOf($out);
        if ($tries === []) {
            return;
        }
        $service = $this->transportService();
        $said = [];
        foreach ($tries as $mark) {
            $said[$mark] = $service->outcome($mark)['status'];
        }
        $waitingOf = static fn (): array => array_values(array_filter($tries, static fn (string $mark): bool => in_array($said[$mark], ['handed_over', 'queued'], true)));
        $waiting = $waitingOf();
        if ($push && !in_array('confirmed', $said, true) && $waiting !== []) {
            $last = $waiting[count($waiting) - 1];
            $said[$last] = $service->settle($last, $this->pairWait())['status'];
            $waiting = array_values(array_filter($tries, static fn (string $mark): bool => in_array($said[$mark], ['handed_over', 'queued'], true)));
        }
        // Delivered once any try has its receipt; under way while any is still with the carrier, which sends it again itself;
        // else every try is used up or was not stored, and the step goes again as a new message.
        $status = in_array('confirmed', $said, true) ? 'confirmed' : ($waiting !== [] ? $said[$waiting[count($waiting) - 1]] : 'unknown');
        $at = $this->contactAt($postId);
        $held = $at === null ? null : Pair::of($this->contacts[$at]);
        if ($held === null || !is_array($held['out']) || ($held['out']['over'] ?? null) !== 'lan' || $triesOf($held['out']) !== $tries) {
            return;
        }
        $next = array_merge($held['out'], ['status' => $status], $status === 'confirmed' ? ['delivered' => true] : []);
        if ($next !== $held['out']) {
            $this->contacts[$at]['pair'] = array_merge($held, ['out' => $next]);
            $this->contactsWrite();
        }
    }

    /**
     * The first answer from here to a poke heard on the local network, when how it went was open when it was sent: asked of
     * the carrier again, and pushed with the transports running when it is still in the carrier's outbox. Its mark becomes
     * delivered once the receipt has come. A pairing waits for that answer, and over aamio-lan a receipt can come long after
     * the answer was sent.
     */
    private function lanAnswerRefresh(string $postId): void
    {
        $at = $this->contactAt($postId);
        if ($at === null || ($this->contacts[$at]['role'] ?? null) !== 'answerer') {
            return;
        }
        $action = Contact::actionKey($this->keys->hash, $this->boardIdentity(), $postId);
        $mark = $this->contactAction($action, $postId);
        if ($mark === null || array_key_exists('envelope', $mark) || ($mark['over'] ?? null) !== 'lan' || !in_array($mark['outcome'] ?? null, ['unknown', 'attempted'], true)
            || !is_string($mark['message_id'] ?? null)) {
            return;
        }
        // Written back under the key it was made under, which is another when the board had another name then.
        $action = self::madeUnder($mark, $action);
        $service = $this->transportService();
        $said = $service->outcome($mark['message_id']);
        if (in_array($said['status'], ['handed_over', 'queued'], true)) {
            $said = $service->settle($mark['message_id'], $this->pairWait());
        }
        if ($said['status'] !== 'confirmed') {
            return;
        }
        try {
            $this->lanMark($action, array_merge($mark, ['outcome' => 'delivered', 'at' => time()]));
        } catch (CodedRuntime $error) {
            $this->logged('contacts: ' . $error->getMessage());
        }
    }

    /**
     * The outbox entry that carries the step this side sent last: a try of it that reached them, or else one whose outcome
     * is open, the same contact, the same key, the same step and the same bytes of the step, the latest of them; else the
     * one its id names, or, when the id was never written back, the first by what it is. null when there is none. The id
     * is written after the send, so a stop between the two left it on an earlier try, and the step went again as new bytes
     * after one that had reached them (a review of 12 December 2026).
     *
     * @param array<string, mixed> $pair
     * @return ?array<string, mixed>
     */
    private function pairSent(int $at, string $postId, array $pair): ?array
    {
        $out = $pair['out'];
        $id = $out['id'] ?? null;
        $message = Pair::message($pair, $postId);
        $digest = $message === null ? null : Pair::stepDigest($message);
        $same = [];
        if ($digest !== null) {
            foreach ($this->outbox as $one) {
                if (is_array($one) && ($one['pair_id'] ?? null) === $postId && ($one['to_key'] ?? null) === ($this->contacts[$at]['key'] ?? null)
                    && ($one['pair_step'] ?? null) === $out['step'] && ($one['pair_digest'] ?? null) === $digest) {
                    $same[] = $one;
                }
            }
        }
        // The latest by when it was made, and of two made in the same second the one written to the outbox last: a second is
        // no order, and the id the pairing names may be the earlier try (a review of 13 December 2026).
        $time = static fn (array $one): float => is_int($one['created_at'] ?? null) || is_float($one['created_at'] ?? null) ? (float) $one['created_at'] : 0.0;
        $later = static fn (array $one, array $best): bool => $time($one) >= $time($best);
        foreach ([
            array_filter($same, static fn (array $one): bool => self::outboxOutcome($one) === 'delivered'),
            array_filter($same, static fn (array $one): bool => self::outboxOpen($one) || ($one['status'] ?? null) === 'working'),
        ] as $chosen) {
            $best = null;
            foreach ($chosen as $one) {
                if ($best === null || $later($one, $best)) {
                    $best = $one;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }
        if ($id !== null) {
            return is_string($id) && is_array($this->outbox[$id] ?? null) ? $this->outbox[$id] : null;
        }

        return $same[0] ?? null;
    }

    /**
     * How the step this side sent last stands: [state, entry]. state is none, delivered, unsent (it never left, or
     * nothing of it was stored), retry (its outcome is open, or a refusal worth another try), sending (its proof of work
     * is being done here) or refused (the other side's inbox will not take it). A step whose id was never written back,
     * as when the process ended between the send and the write, is found by what it is and linked, so it is not sent
     * again as new bytes. A step whose entry was forgotten is read from the mark it left on the pairing.
     *
     * @return array{0: string, 1: ?array}
     */
    private function pairOut(string $postId): array
    {
        $at = $this->contactAt($postId);
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        $out = $pair !== null ? $pair['out'] : null;
        if (!is_array($out) || !is_string($out['step'] ?? null)) {
            return ['none', null];
        }
        if (($out['delivered'] ?? null) === true) {
            return ['delivered', null];
        }
        if (array_key_exists('refused', $out)) {
            return ['refused', null];
        }
        if (($out['over'] ?? null) === 'lan') {
            // Over aamio-lan the carrier keeps the message: how far it came is what the pairing last heard of it, which
            // pairLanRefresh asks the carrier for. The carrier sends it again itself while its outcome is open; used up or
            // not stored, the step goes again as a new message.
            if (!is_string($out['id'] ?? null)) {
                return ['unsent', null];
            }
            if (($out['status'] ?? null) === 'confirmed') {
                $this->contacts[$at]['pair'] = array_merge($pair, ['out' => array_merge($out, ['delivered' => true])]);
                $this->contactsWrite();

                return ['delivered', null];
            }

            return in_array($out['status'] ?? null, ['handed_over', 'queued'], true) ? ['sending', null] : ['unsent', null];
        }
        $entry = $this->pairSent($at, $postId, $pair);
        if ($entry === null) {
            // Never added, or forgotten when nothing of it was stored. An entry gone with no mark, which only an outbox
            // moved away or a runtime from before pairings leaves, is taken the same way: the step goes again as a new
            // message, and a step the other side has already taken is taken there again as the same, which changes nothing.
            return ['unsent', null];
        }
        if (($out['id'] ?? null) !== $entry['id']) {
            $out['id'] = $entry['id'];
            $pair['out'] = $out;
            $this->contacts[$at]['pair'] = $pair;
            $this->contactsWrite();
        }
        if (self::outboxOutcome($entry) === 'delivered') {
            $this->contacts[$at]['pair'] = array_merge($pair, ['out' => $out + ['delivered' => true]]);
            $this->contactsWrite();

            return ['delivered', $entry];
        }
        if (($entry['status'] ?? null) === 'working') {
            return ['sending', $entry];
        }
        if (self::outboxRetryable($entry)) {
            return ['retry', $entry];
        }
        if (self::outboxOutcome($entry) === 'refused') {
            return ['refused', $entry];
        }

        return ['unsent', $entry];
    }

    /** How this side's own yes stands, for what the owner is told: left (or not said), waiting or sending. */
    private function pairYes(string $postId): string
    {
        $at = $this->contactAt($postId);
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        if ($pair === null || $pair['said'] !== 'yes' || !is_array($pair['out']) || ($pair['out']['step'] ?? null) !== 'yes') {
            return 'left';
        }
        $state = $this->pairOut($postId)[0];

        return $state === 'delivered' ? 'left' : ($state === 'sending' ? 'sending' : 'waiting');
    }

    /**
     * The other side's inbox will not take this side's last step, as when its address has expired: the pairing is over,
     * nobody is added, and it is said. entry is the send's outbox entry, or null when it was forgotten and its mark on the
     * pairing says it.
     *
     * @param ?array<string, mixed> $entry
     */
    private function pairUnreachable(string $postId, ?array $entry): void
    {
        $at = $this->contactAt($postId);
        if ($at === null) {
            return;
        }
        $pair = Pair::of($this->contacts[$at]) ?? [];
        $out = is_array($pair['out'] ?? null) ? $pair['out'] : [];
        $sent = $entry ?? ['id' => $out['id'] ?? null, 'last_status' => $out['refused'] ?? null];
        $this->contacts[$at]['pair'] = array_merge($pair, ['state' => 'over', 'why' => 'unreachable']);
        $this->contactsWrite();
        $this->noteTrouble('contact ' . $postId, 'pair_over', 'Pairing with the contact ' . $postId . ': ' . Pair::OVER['unreachable'] . ' The send was ' . $sent['id'] . ', answered ' . var_export($sent['last_status'] ?? null, true) . '.');
    }

    /**
     * Before the outbox entry of the step this side sent last in a pairing goes: how the step ended is written into the
     * pairing, as a forgotten first answer to a poke leaves its mark, so the pairing never takes a missing entry for a
     * step that never left (a review of 12 December 2026). Delivered and refused for good are written down. One of which
     * nothing was stored is due again, and goes as a new message at the next aamio poke pair, which is said. One whose
     * outcome is open is not forgotten while the pairing needs it: forgotten, nothing could tell whether it had reached
     * them. A mark that cannot be written forgets nothing. What is said beside the forgetting, or null.
     *
     * @param array<string, mixed> $entry
     */
    private function pairForget(array $entry, string $outcome): ?string
    {
        $postId = $entry['pair_id'];
        $at = $this->contactAt($postId);
        if ($this->contactsUnread) {
            // Whether the pairing needs it cannot be told: read as no contacts, it was forgotten, and the next aamio poke pair
            // sent the step again as a new message (a review of 13 December 2026).
            throw new CodedRuntime('state_unreadable', 'message ' . ($entry['id'] ?? '?') . ' is a step of the pairing with the contact ' . $postId . ', and contacts.json '
                . 'could not be read, so whether the pairing still needs it cannot be told, and it was not forgotten. Check that ' . $this->home . DIRECTORY_SEPARATOR
                . 'contacts.json can be read, then do it again');
        }
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        $sent = $pair === null || Pair::message($pair, $postId) === null ? null : $this->pairSent($at, $postId, $pair);
        if ($sent === null || ($sent['id'] ?? null) !== ($entry['id'] ?? null)) {
            // Not the step this side sent last, or one that is never sent again: the pairing does not need it.
            return null;
        }
        $said = null;
        if ($outcome === 'delivered') {
            $out = array_merge($pair['out'], ['id' => $entry['id'], 'delivered' => true]);
        } elseif ($outcome === 'refused' && !self::outboxRetryable($entry)) {
            $out = array_merge($pair['out'], ['id' => $entry['id'], 'refused' => $entry['last_status'] ?? null]);
        } elseif ($outcome === 'never_sent' || $outcome === 'refused') {
            $out = array_merge($pair['out'], ['id' => null]);
            $said = 'This was the last step from this side in the pairing with the contact ' . $postId . ', and nothing of it was stored: aamio poke pair ' . $postId . ' sends '
                . 'the step again as a new message, and the pairing goes on once it has reached them.';
        } else {
            throw new CodedInvalidArgument('pair_step_open', 'message ' . $entry['id'] . ' is the last step from this side in the pairing with the contact ' . $postId . ', and whether it reached them is '
                . 'not known, so it was not forgotten: without it the pairing could never tell. aamio poke pair ' . $postId . ' sends the same bytes again. It can be forgotten '
                . 'once the pairing is over or the contact has ended.');
        }
        $before = $this->contacts[$at];
        $this->contacts[$at]['pair'] = array_merge($pair, ['out' => $out]);
        try {
            $this->contactsKeep();
        } catch (\Throwable $error) {
            $this->contacts[$at] = $before;
            [$reason, $advice] = $this->writeFailure((string) (error_get_last()['message'] ?? ''));
            throw new CodedRuntime('not_saved', 'contacts.json could not be written (' . $reason . '), so message ' . $entry['id'] . ' is still in the outbox and nothing was forgotten: '
                . 'the pairing it is a step of knows by it how the step went. ' . $advice, 0, $error);
        }

        return $said;
    }

    /**
     * The step this side sent last, when it has not reached them, goes again before anything else is done: the same
     * bytes while its outcome is open or worth another try, new ones when it never left. One the other side's inbox will
     * not take ends the pairing. What this did, or null.
     */
    private function pairDeliverPending(string $postId): ?string
    {
        // Over aamio-lan, a step still in the carrier's outbox goes with the transports running here, and its receipt is
        // waited for.
        $this->pairLanRefresh($postId, true);
        $at = $this->contactAt($postId);
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        if ($pair === null || $pair['state'] === 'done') {
            return null;
        }
        if ($pair['state'] === 'over' && !($pair['said'] === 'no' && is_array($pair['out']) && ($pair['out']['step'] ?? null) === 'no')) {
            return null;
        }
        [$state, $entry] = $this->pairOut($postId);
        if ($state === 'refused') {
            if ($pair['state'] !== 'over') {
                $this->pairUnreachable($postId, $entry);
            }

            return null;
        }
        $at = $this->contactAt($postId);
        if ($at === null) {
            return null;
        }
        $record = $this->contacts[$at];
        $key = $record['key'] ?? null;
        $w = Contact::replyAddress($record['w'] ?? null);
        $lan = $w === null ? Knock::reachOf($record['lan'] ?? null) : null;
        $message = $state === 'unsent' ? Pair::message(Pair::of($record), $postId) : null;
        if ($state === 'retry') {
            $this->outboxRetry($entry['id']);
        } elseif ($message !== null && is_string($key) && $key !== '' && ($w !== null || $lan !== null)) {
            $this->pairSend($postId, $key, $w, $message);
        } else {
            return null;
        }
        $at = $this->contactAt($postId);
        $now = $at === null ? null : (Pair::of($this->contacts[$at])['state'] ?? null);
        if ($now !== null && $now !== 'done' && $now !== 'over') {
            [$state, $entry] = $this->pairOut($postId);
            if ($state === 'refused') {
                $this->pairUnreachable($postId, $entry);
            }
        }

        return 'sent_again';
    }

    /**
     * The one who was knocked on pairs only once its answer has been delivered: until the one who knocked has read it,
     * that side holds no key to take a step from, and a step that came first would be passed over for good (a review of
     * 12 December 2026).
     *
     * @param array<string, mixed> $record
     */
    private function pairAnswerLeft(array $record, string $postId): void
    {
        if (($record['role'] ?? null) !== 'answerer') {
            return;
        }
        $entry = $this->contactAction(Contact::actionKey($this->keys->hash, $this->boardIdentity(), $postId), $postId);
        if ($entry === null) {
            return;
        }
        $kept = array_key_exists('envelope', $entry);
        $outcome = $kept ? self::outboxOutcome($entry) : ($entry['outcome'] ?? null);
        if ($outcome === 'delivered') {
            return;
        }
        if (!$kept && ($entry['over'] ?? null) === 'lan') {
            throw new CodedInvalidArgument('pair_not_open', 'your answer to poke ' . $postId . ' has not reached them on the local network yet (its outcome is ' . $outcome . '), and a step '
                . 'of the pairing must not reach them before it, so nothing was sent. Their aamio has to run there, as aamio serve, aamio read --wait or aamio listen, and aamio poke pair '
                . $postId . ' asks again');
        }
        $messageId = $kept ? ($entry['id'] ?? null) : ($entry['message_id'] ?? null);
        $retry = $kept && self::outboxRetryable($entry) ? 'aamio outbox retry --id ' . $messageId . ' sends it again.' : 'A new pairing needs a new poke.';
        throw new CodedInvalidArgument('pair_not_open', 'your answer to poke ' . $postId . ' has not been delivered yet (its outcome is ' . $outcome . '), and a step of the pairing must not reach them '
            . 'before it, so nothing was sent. ' . $retry);
    }

    /**
     * What the partner is to be called here: the name given, else the one this key has in the address book, else the
     * card's. A new name is held to what a new partner's name is, and never takes another partner's, nor one that
     * differs from another partner's only in upper and lower case, which partnerAdd would refuse after the yes had gone
     * (a review of 12 December 2026).
     *
     * @param array<string, mixed> $record
     */
    private function pairName(array $record, mixed $name): string
    {
        $key = $record['key'] ?? null;
        $known = $this->partnerByKey(is_string($key) ? $key : null);
        if ($known === null && count($this->partners) >= self::MAX_PARTNERS) {
            // Said before the yes goes: after it the other side would have written its partner, and this one could not.
            throw new CodedInvalidArgument('partners_full', self::bookIsFull(count($this->partners), 'there is no room for this one and nothing was sent'));
        }
        if ($name === null) {
            $name = $known !== null ? $known['name'] : ($record['name'] ?? null);
            if (!is_string($name) || $name === '') {
                throw new CodedInvalidArgument('pair_name_needed', 'say what this partner is to be called here, with the code: aamio poke pair ' . ($record['id'] ?? '') . ' --code DIGITS --name NAME');
            }
        }
        $named = null;
        foreach ($this->partners as $p) {
            if ($p['name'] === $name) {
                $named = $p;
            }
        }
        if ($named !== null && $named['key'] !== $key) {
            throw new CodedInvalidArgument('pair_name_taken', $name . ' is in the address book with another key, and a pairing never takes a name from a partner. Give another name');
        }
        foreach ($this->partners as $p) {
            if ($p['key'] !== $key && $p['name'] !== $name && CaseFold::lower($p['name']) === CaseFold::lower($name)) {
                throw new CodedInvalidArgument('pair_name_taken', $p['name'] . ' is in the address book with another key, and ' . $name . ' differs from it only in upper and lower case, which would make '
                    . 'a send by name a guess. Give another name');
            }
        }
        if ($named === null && !self::isNewPartnerName($name)) {
            throw new CodedInvalidArgument('invalid_name', self::NEW_PARTNER_NAME);
        }

        return $name;
    }

    /**
     * The media this machine has an enabled transport for, as [medium, transport], by transport name. None of them is
     * started.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function mediaHere(): array
    {
        try {
            $service = $this->transportService();

            return $service === null ? [] : array_map(static fn (array $one): array => [$one['medium'], $one['transport']], $service->mediaForAddons());
        } catch (\Throwable $error) {
            $this->logged('the transports of this home could not be read (' . (new \ReflectionClass($error))->getShortName() . '), so a pairing offers the internet alone');

            return [];
        }
    }

    /**
     * Become partners with a contact, when both owners want it: the next step of the pairing, or this owner's word.
     *
     * postId is the id of a contact, as poke list shows it: the poke the two met over. Called alone it does the step
     * that is due: it asks, when no pairing has begun, joins, when the other side asked, or shows its number when
     * theirs has come, and says where the pairing stands. From then both sides show six digits, and each owner gets
     * the other side's by a way of their own, side by side or read aloud. code is those digits as the other side
     * shows them: when they are the ones this side shows too, that is this owner's yes, and name is what the partner
     * is called here. The partner is written only when this owner has said yes, that yes has reached them, and the
     * other one's yes has come, with the medium the card named bound when both machines have a transport for it.
     * refuse is this owner's no, before a yes. A step from this side that has not reached them goes again first. A
     * contact has one pairing: however it ends, a new one needs a new poke.
     *
     * @return array<string, mixed>
     */
    public function pokePair(mixed $postId, mixed $code = null, mixed $name = null, mixed $refuse = false): array
    {
        if (!is_string($postId) || $postId === '' || !Contact::wellFormed($postId) || preg_match_all('/./su', $postId) > 256) {
            throw new CodedInvalidArgument('invalid_pair', 'id is the id of a contact, as poke list shows it under contacts');
        }
        if (!is_bool($refuse) || ($refuse && ($code !== null || $name !== null))) {
            throw new CodedInvalidArgument('invalid_pair', 'a no is said alone, with no code and no name beside it');
        }
        $digits = null;
        if ($code !== null) {
            $digits = is_string($code) ? str_replace(' ', '', $code) : '';
            if (preg_match(Pair::CODE, $digits) !== 1) {
                throw new CodedInvalidArgument('invalid_pair', 'code is the six digits the other side shows');
            }
        }
        if ($name !== null && $digits === null) {
            throw new CodedInvalidArgument('invalid_pair', 'a name is given with the code: it is what the partner is called here once both of you have said yes');
        }
        if ($name !== null && (!is_string($name) || preg_match('/^[^\x00-\x1f\x7f]{1,64}$/uD', $name) !== 1)) {
            throw new CodedInvalidArgument('invalid_name', self::NEW_PARTNER_NAME);
        }
        $this->requireContacts();
        $this->pairsFinish();
        $this->lanAnswerRefresh($postId);
        $again = $refuse ? null : $this->pairDeliverPending($postId);
        $at = $this->contactAt($postId);
        if ($at === null) {
            throw new CodedRuntime('contact_not_found', 'no live contact with id ' . $postId . ' here, so there is nobody to pair with. aamio poke list shows the contacts there are, '
                . 'and one lives for at most an hour');
        }
        $record = $this->contacts[$at];
        $pair = Pair::of($record);
        $todo = Pair::next($pair);
        $key = is_string($record['key'] ?? null) && $record['key'] !== '' ? $record['key'] : null;
        $w = Contact::replyAddress($record['w'] ?? null);
        $lan = $w === null ? Knock::reachOf($record['lan'] ?? null) : null;
        $message = null;
        $did = $again ?? 'nothing';
        if ($todo !== 'done' && $todo !== 'over') {
            if ($key === null || ($w === null && $lan === null)) {
                throw new CodedInvalidArgument('pair_not_open', 'poke ' . $postId . ' has not been answered yet, so there is nobody to pair with. A read brings the answer in when it has come');
            }
            if (!Pair::isId($postId)) {
                throw new CodedInvalidArgument('pair_not_possible', 'the id of this contact is not one a pairing can be made over, so nothing was sent. aamio partner add NAME KEY adds them by hand');
            }
            $this->pairAnswerLeft($record, $postId);
        }
        if ($refuse) {
            if ($pair === null) {
                throw new CodedInvalidArgument('pair_not_begun', 'no pairing has begun with this contact, so there is nothing to say no to');
            }
            if ($pair['said'] === 'yes' && $todo !== 'done' && $todo !== 'over') {
                throw new CodedInvalidArgument('pair_already_confirmed', 'you have said yes in this pairing, and it may already be with them, so a no cannot take it back and nothing was sent. '
                    . 'When the pairing is done, aamio partner remove NAME takes them out of your address book');
            }
            if ($todo !== 'done' && $todo !== 'over') {
                [$pair, $message] = Pair::refuse($pair, $postId);
                $did = 'said_no';
            }
        } elseif ($digits !== null) {
            if (in_array($todo, ['start', 'join', 'reveal'], true) || ($todo === 'wait' && $pair['said'] === null)) {
                throw new CodedInvalidArgument('pair_no_code', 'the six digits are not ready on this side yet, so there is nothing to compare. aamio poke pair ' . $postId . ' does the step that is due and says where the pairing stands');
            }
            if ($todo === 'show') {
                if ($digits !== $pair['code']) {
                    throw new CodedInvalidArgument('pair_code_differs', 'those are not the six digits this side shows, so nothing was said. If they were typed wrong, give them again. If the other side '
                        . 'really shows other digits than this side, somebody may stand between you: aamio poke pair ' . $postId . ' --no ends it, and nobody is added');
                }
                $chosen = $this->pairName($record, $name);
                $offer = Pair::offer($record['role'] ?? null, $record['via'] ?? null, array_map(static fn (array $one): string => $one[0], $this->mediaHere()));
                [$pair, $message] = Pair::confirm($pair, $postId, $chosen, $offer);
                $did = 'said_yes';
            }
        } elseif ($todo === 'start') {
            [$pair, $message] = Pair::start($postId, $this->keys->public, $key, bin2hex(random_bytes(Pair::NUMBER_BYTES)));
            $did = 'asked';
        } elseif ($todo === 'join') {
            [$pair, $message] = Pair::join($pair, $postId, bin2hex(random_bytes(Pair::NUMBER_BYTES)));
            $did = 'joined';
        } elseif ($todo === 'reveal') {
            [$pair, $message] = Pair::reveal($pair, $postId, $this->keys->public, $key);
            $did = 'showed';
        }
        if ($message !== null) {
            $this->pairKeep($at, array_merge($pair, ['out' => ['step' => $message['step'], 'id' => null]]));
            $this->pairSend($postId, $key, $w, $message);
        }
        $this->pairsFinish();

        return $this->pairSaidOf($postId, $did);
    }

    /**
     * What the partner of a pairing would be called here: the name given, else the one the key has in the address
     * book, else the card's, held to what a new partner's name is. For a surface that names it to the user before the
     * user's word is said.
     */
    public function pokePairName(string $postId, mixed $name = null): string
    {
        $at = $this->contactAt($postId);
        if ($at === null) {
            throw new CodedRuntime('contact_not_found', 'no live contact with id ' . $postId . ' here, so there is nobody to pair with');
        }

        return $this->pairName($this->contacts[$at], $name);
    }

    /**
     * What a pokePair answers: the contact as it stands, what this call did, and what comes next.
     *
     * @return array<string, mixed>
     */
    private function pairSaidOf(string $postId, string $did): array
    {
        $at = $this->contactAt($postId);
        if ($at === null) {
            return ['contact' => null, 'did' => $did, 'note' => 'The contact\'s time ran out, and its pairing with it. Nobody was added: a new pairing needs a new poke.'];
        }
        $pair = Pair::of($this->contacts[$at]);
        [$state, $entry] = $pair !== null && $pair['state'] !== 'done' && $pair['state'] !== 'over' ? $this->pairOut($postId) : ['none', null];
        $yes = $this->pairYes($postId);
        $at = $this->contactAt($postId);
        if ($at === null) {
            return ['contact' => null, 'did' => $did, 'note' => 'The contact\'s time ran out, and its pairing with it. Nobody was added: a new pairing needs a new poke.'];
        }
        $record = $this->contacts[$at];
        [$wall, $steady, $boot] = $this->clocks();
        $shown = Contact::contactSummary($record, Contact::contactLeft($record, $wall, $steady, $boot));
        $answer = ['contact' => $shown, 'did' => $did, 'note' => Pair::said($postId, $shown['pair'] ?? null, $yes)];
        $out = $pair !== null && is_array($pair['out'] ?? null) ? $pair['out'] : null;
        if ($out !== null && ($out['over'] ?? null) === 'lan' && in_array($state, ['sending', 'unsent'], true)) {
            // The step this side sent last on the local network has not reached them: nothing goes on until it has.
            $answer['lan'] = ['marks' => array_values(array_filter(is_array($out['tries'] ?? null) ? $out['tries'] : [$out['id'] ?? null], 'is_string')), 'status' => $out['status'] ?? null,
                'note' => $state === 'sending' ? 'The last step from this side is in the carrier\'s outbox and goes again while a transport runs here: aamio poke pair ' . $postId . ' waits for its receipt.'
                    : 'The last step from this side has not reached them on the local network. Their aamio has to run there, as aamio serve, aamio read --wait or aamio listen, and aamio poke pair '
                    . $postId . ' sends it again.'];
        }
        if ($entry !== null && in_array($state, ['retry', 'sending', 'unsent'], true)) {
            // The step this side sent last has not reached them: nothing goes on until it has.
            $answer['outbox'] = ['message_id' => $entry['id'], 'outcome' => self::outboxOutcome($entry),
                'note' => $state === 'sending' ? 'The last step from this side is still being sent, with the proof of work their inbox asks for.'
                    : 'The last step from this side has not reached them. aamio poke pair ' . $postId . ' sends it again.'];
        }

        return $answer;
    }

    /**
     * A verified message that carries a step of a pairing: what it was is put in its place for whoever reads the
     * message, and a sealed step from the key its contact is with moves the pairing on. Nothing is sent from here. A
     * step that cannot be written down is not taken: CONTACTS_NOT_KEPT, and the read stops before the message.
     *
     * @param array<string, mixed> $entry
     */
    private function pairCame(object $channel, array &$entry, string $from): void
    {
        $data = $entry['body']['data'] ?? null;
        if (!is_array($data) || !array_key_exists('aamio_pair', $data)) {
            return;
        }
        $raw = $data['aamio_pair'];
        $named = is_array($raw) && is_string($raw['id'] ?? null) ? $raw['id'] : null;
        $step = is_array($raw) && is_string($raw['step'] ?? null) ? $raw['step'] : null;
        $put = static function (string $taken, string $note) use (&$entry, $named, $step): void {
            $entry['body']['data']['aamio_pair'] = ['id' => $named, 'step' => $step, 'taken' => $taken, 'note' => $note];
        };
        [$message, $why] = Pair::read($raw);
        if ($message === null) {
            $put('not_read', sprintf(self::PAIR_PASSED['not_read'], $why));

            return;
        }
        if (($entry['encrypted'] ?? null) !== true) {
            $put('not_sealed', self::PAIR_PASSED['not_sealed']);

            return;
        }
        if (!empty($entry['replay']) || !empty($entry['replay_unknown'])) {
            $put('replay', self::PAIR_PASSED['replay']);

            return;
        }
        $at = $this->contactAt($named);
        if ($at === null) {
            $put('no_contact', self::PAIR_PASSED['no_contact']);

            return;
        }
        if (($this->contacts[$at]['key'] ?? null) !== $from) {
            $put('not_the_contact', self::PAIR_PASSED['not_the_contact']);

            return;
        }
        [$pair, $taken, $changed] = Pair::take(Pair::of($this->contacts[$at]), $named, $this->keys->public, $from, $message);
        if ($changed) {
            $before = $this->contacts[$at];
            $this->contacts[$at]['pair'] = $pair;
            try {
                $this->contactsKeep();
            } catch (\Throwable $error) {
                $this->contacts[$at] = $before;
                throw new CodedRuntime(self::CONTACTS_NOT_KEPT, 'contacts.json could not be written', 0, $error);
            }
        }
        $note = Pair::told($taken, $named);
        if ($taken === 'agreed' && $this->pairYes($named) !== 'left') {
            $note = str_replace('%(id)s', $named, Pair::TOLD_WAITING);
        }
        $put($taken, $note);
        if (array_key_exists($taken, Pair::NOTED)) {
            $this->noteTrouble('contact ' . $named, Pair::NOTED[$taken], 'Pairing with the contact ' . $named . ': ' . $note, $channel->w);
        }
    }

    /**
     * The largest view a step can be handed over as, for the weighing: a read's budget has to hold for what it hands
     * over, and the view is put in after the weighing (a review of 12 December 2026).
     *
     * @return array<string, mixed>
     */
    private function pairViewMost(mixed $raw): array
    {
        $named = is_array($raw) && is_string($raw['id'] ?? null) ? $raw['id'] : null;
        $step = is_array($raw) && is_string($raw['step'] ?? null) ? $raw['step'] : null;
        $why = Pair::read($raw)[1] ?: 'not_this_version';
        $said = [];
        foreach (array_keys(Pair::TOLD) as $taken) {
            $said[] = [$taken, Pair::told($taken, (string) $named)];
        }
        $said[] = ['agreed', str_replace('%(id)s', (string) $named, Pair::TOLD_WAITING)];
        foreach (self::PAIR_PASSED as $taken => $text) {
            $said[] = [$taken, $taken === 'not_read' ? sprintf($text, $why) : $text];
        }
        $most = null;
        foreach ($said as [$taken, $note]) {
            $view = ['id' => $named, 'step' => $step, 'taken' => $taken, 'note' => $note];
            if ($most === null || strlen(Codec::json($view)) > strlen(Codec::json($most))) {
                $most = $view;
            }
        }

        return $most;
    }

    /**
     * Write the partner of every pairing both owners have said yes to. Called where nothing is held: when a read has
     * ended, and around a pokePair. What goes wrong costs that pairing its finish for now, and is said.
     */
    private function pairsFinish(): void
    {
        try {
            $due = [];
            $held = $this->contactsHeld();
            if ($this->contactsUnread) {
                return;
            }
            foreach ($held as $one) {
                if ((Pair::of($one)['state'] ?? null) === 'agreed') {
                    $due[] = $one['id'];
                }
            }
        } catch (\Throwable $error) {
            $this->noteTrouble('contacts', 'pair_failed', 'The contacts of this home could not be looked at for pairings to finish (' . (new \ReflectionClass($error))->getShortName() . ').');

            return;
        }
        foreach ($due as $postId) {
            try {
                $waiting = $this->pairFinish($postId);
            } catch (\Throwable $error) {
                $this->noteTrouble('contact ' . $postId, 'pair_not_finished', 'Both of you have said yes in the pairing with the contact ' . $postId . ', and the partner could not be written: '
                    . rtrim($error->getMessage(), '.') . '. aamio poke pair ' . $postId . ' tries again while the contact lives; aamio partner add NAME KEY adds them by hand.');

                continue;
            }
            if ($waiting === 'waiting') {
                $this->noteTrouble('contact ' . $postId, 'pair_not_finished', 'Both of you have said yes in the pairing with the contact ' . $postId . ', and yours has not reached them '
                    . 'yet: aamio poke pair ' . $postId . ' sends it again, and the partner is written when it has.');
            }
        }
    }

    /**
     * The partner of one pairing both owners have said yes to: the key into the address book under the name its owner
     * chose, the medium both have bound, and the door that was made for this one invitation taken out. Only once this
     * side's yes has reached them: written before, the partner could be on this side only. Done again it changes
     * nothing, so a finish that stopped halfway is finished by the next. waiting or sending while this side's yes has
     * not reached them, else null.
     */
    private function pairFinish(string $postId): ?string
    {
        $this->pairLanRefresh($postId);
        $at = $this->contactAt($postId);
        $pair = $at === null ? null : Pair::of($this->contacts[$at]);
        if ($pair === null || $pair['state'] !== 'agreed') {
            return null;
        }
        [$state, $entry] = $this->pairOut($postId);
        if ($state === 'refused') {
            $this->pairUnreachable($postId, $entry);

            return null;
        }
        // Not sent, refused for now, its outcome unknown, or still being sent: written now, the partner would be on
        // this side only, which the other side never heard a yes from (a review of 12 December 2026, where a yes that
        // failed on the network still had its outbox id).
        if ($state !== 'delivered') {
            return $state === 'sending' ? 'sending' : 'waiting';
        }
        $at = $this->contactAt($postId);
        if ($at === null) {
            return null;
        }
        $record = $this->contacts[$at];
        $pair = Pair::of($record);
        $key = $record['key'];
        $role = $record['role'] ?? null;
        $cardVia = array_values(array_filter(is_array($record['via'] ?? null) ? $record['via'] : [], 'is_string'));
        $held = $this->partnerByKey($key);
        $wanted = $pair['name'];
        $taken = null;
        foreach ($this->partners as $p) {
            if ($taken === null && $p['key'] !== $key && CaseFold::lower($p['name']) === CaseFold::lower($wanted)) {
                $taken = $p;
            }
        }
        if ($held !== null && $taken !== null) {
            // Added by hand since, under a name of the owner's own, while the name said with the yes went to another
            // partner: the book's name stands.
            $name = $held['name'];
        } elseif ($taken !== null) {
            throw new CodedInvalidArgument('pair_name_taken', $taken['name'] . ' is now the name of another partner in the address book, so they cannot be written under it');
        } else {
            // The name was held to the rule when the yes was said, by whichever runtime said it: it is not held to this
            // runtime's reading of the rule again, which can know fewer letters.
            $name = $wanted;
        }
        $medium = Pair::chosen($role, $pair['via'], $pair['their_via']);
        if ($held === null || $held['name'] !== $name) {
            $this->partnerAdd($name, $key, true);
        }
        $bound = null;
        $unbound = null;
        if ($medium !== null) {
            $transport = null;
            foreach ($this->mediaHere() as [$carried, $mine]) {
                if ($carried === $medium) {
                    $transport = $mine;
                    break;
                }
            }
            // Where the card said its owner is reached on that medium, for the one who knocked on it. The other side
            // learns where the knocker is from the first envelope that comes over the transport, or, met on the local
            // network, from the place the poke came from, which the contact holds (step 4c of first contact).
            $address = $role !== 'knocker' && $medium === 'lan' ? Knock::reachOf($record['lan'] ?? null) : null;
            if ($role === 'knocker') {
                foreach ($cardVia as $one) {
                    if (str_contains($one, ':') && explode(':', $one, 2)[0] === $medium) {
                        $address = $one;
                        break;
                    }
                }
            }
            try {
                if ($transport !== null) {
                    $routes = $this->transportService()->config->routes($key);
                    $there = false;
                    foreach ($routes as $route) {
                        $there = $there || $route['transport'] === $transport;
                    }
                    if ($address !== null || !$there) {
                        Transports::bind($this, $key, $transport, null, $address);
                    }
                    $bound = $transport;
                }
            } catch (\Throwable $error) {
                $unbound = $name . ' could not be bound to ' . $transport . ' (' . rtrim($error->getMessage(), '.') . '), so messages to them go over the internet: aamio transport bind '
                    . (preg_match(self::BARE_NAME, $name) === 1 ? $name : $key) . ' ' . $transport . ' binds it by hand.';
            }
        }
        $at = $this->contactAt($postId);
        if ($at !== null) {
            $this->contacts[$at]['pair'] = array_merge(Pair::of($this->contacts[$at]) ?? $pair, ['state' => 'done', 'name' => $name, 'bound' => $bound]);
            $this->contactsWrite();
        }
        $said = 'The contact ' . $postId . ' is your partner now, as ' . $name . ' in the address book'
            . ($bound !== null ? ', bound to ' . $bound . ': messages to them go over it, and aamio transport unbind takes that back' : '') . '.';
        $this->noteTrouble('contact ' . $postId, 'pair_done', $said . ($unbound !== null ? ' ' . $unbound : ''));
        if ($role === 'answerer') {
            $this->doorsOnceTidy($postId);
        }

        return null;
    }

    /**
     * Take out the doors that were made for one invitation and have served: the one a pairing was just done through,
     * paired being the poke it began with, and every one whose card ended long enough ago that no poke sent with it is
     * left on the board. Otherwise such doors would fill the places a listener follows. The poke a pairing began with
     * is kept for as long as its contact lives, so its door is found after the poke has ended.
     */
    public function doorsOnceTidy(?string $paired = null): void
    {
        try {
            $through = [];
            if ($paired !== null) {
                $kept = $this->pokes()->record($paired, false);
                foreach (is_array($kept->origins ?? null) ? $kept->origins : [] as $one) {
                    if (is_object($one) && is_string($one->address ?? null) && $one->address !== '') {
                        $through[] = $one->address;
                    }
                }
            }
            $now = time();
            $due = [];
            foreach ($this->scopes as $one) {
                if (($one['made_here'] ?? null) === true && is_int($one['once'] ?? null) && (in_array($one['address'], $through, true) || $now >= $one['once'] + self::DOOR_ONCE_GRACE)) {
                    $due[] = $one['name'];
                }
            }
            foreach ($due as $name) {
                try {
                    $this->pokes()->setDoor($name, false);
                    $this->scopeRemove($name);
                } catch (Coded $error) {
                    // Taken out meanwhile, by another tidy or by hand: there is nothing left to take out.
                    if ($error->errorCode() === 'unknown_scope') {
                        continue;
                    }
                    throw $error;
                }
                $this->logged('the door ' . $name . ' was made for one invitation and is taken out: ' . ($paired !== null ? 'a pairing was done through it' : 'its card ended over an hour ago'));
            }
        } catch (\Throwable $error) {
            $this->noteTrouble('pokes', 'door_left', 'A door made for one invitation could not be taken out (' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage()
                . '). It is read as before; aamio scope remove NAME takes it out by hand.');
        }
    }

    /**
     * [prefix, partner's name or null] for a poke's to: an exact 8-hex prefix, or a partner's name.
     *
     * A name that is also another key's prefix is not guessed between, and an unknown name posts nothing.
     *
     * @return array{0:string,1:?string}
     */
    private function pokeRecipient(mixed $to): array
    {
        if (!is_string($to) || $to === '') {
            throw new CodedInvalidArgument('invalid_poke', "to is the recipient's exact hash prefix, 8 lowercase hex characters as aamio whoami shows it, or the name of a partner in your address book");
        }
        try {
            $partner = $this->partnerByName($to);
        } catch (AmbiguousPartner $error) {
            throw new CodedInvalidArgument('invalid_poke', $error->getMessage());
        }
        if ($partner !== null) {
            $prefix = Keys::hashPrefixOf($partner['key']);
            if (Contact::isPrefix($to) && $to !== $prefix) {
                throw new CodedInvalidArgument('invalid_poke', $to . ' is the name of a partner whose prefix is ' . $prefix . ', and a prefix of its own, so nothing was posted. Give the prefix you mean');
            }

            return [$prefix, $partner['name']];
        }
        if (Contact::isPrefix($to)) {
            $known = [];
            foreach ($this->partners as $one) {
                if (Codec::isKey((string) $one['key']) && Keys::hashPrefixOf($one['key']) === $to) {
                    $known[] = $one['name'];
                }
            }

            return [$to, count($known) === 1 ? $known[0] : null];
        }
        throw new CodedInvalidArgument('invalid_poke', 'no partner is called ' . $to . " here, and it is not an 8 character prefix, so nothing was posted. to is the recipient's exact hash prefix, or the name of a partner in your address book");
    }

    /**
     * The one first answer to a poke, by its owner: sealed to the sender's key, signed by this one, to the inbox the
     * poke named, with this runtime's reply address in it. A person or an agent answering as this home.
     *
     * One for each invitation, whoever asks and whatever happens around it. It is written to the outbox with the key
     * of the action and the digest of its exact words before anything is sent, so a second call with the same words
     * gives the same message and its outcome, also after a restart or from another runtime in this home, and never
     * seals a new one; other words are a conflict. A send whose answer was lost is unknown and goes again only as the
     * same bytes, with aamio outbox retry. What it gives back is the outcome, whatever it is: delivered, or what the
     * answer of the service left open. The conversation goes on with ordinary messages to the reply address the
     * answer gives.
     */
    public function pokeAnswer(mixed $postId, mixed $text): array
    {
        if (!is_string($postId) || $postId === '' || !Contact::wellFormed($postId) || preg_match_all('/./su', $postId) > 256) {
            throw new CodedInvalidArgument('invalid_answer', 'post_id is the id of a poke, as poke list shows it');
        }
        if (!is_string($text) || trim($text) === '') {
            throw new CodedInvalidArgument('invalid_answer', 'the answer to a poke is text; the conversation goes on with ordinary messages to the reply address it gives');
        }
        // Half of a character has no bytes of its own: the digest of the words would be of other words than the ones sent.
        if (!Contact::wellFormed($text)) {
            throw new CodedInvalidArgument('invalid_answer', 'the answer holds half of a UTF-16 surrogate pair, as "\\' . 'ud800" is: JSON can write it, and UTF-8 cannot carry it, so nothing was sent');
        }
        $action = Contact::actionKey($this->keys->hash, $this->boardIdentity(), $postId);
        $digest = Contact::textDigest($text);
        $earlier = $this->contactAction($action, $postId);
        if ($earlier !== null) {
            // Before anything is looked up or opened: an answer made earlier has its own kept outcome, also when the
            // poke has expired since. It goes on under the key it was made under, which is another than this process
            // makes when the board had another name then.
            $action = self::madeUnder($earlier, $action);
            if (($earlier['request_text_sha256'] ?? null) !== $digest) {
                throw new CodedInvalidArgument('contact_conflict', 'poke ' . $postId . ' has its first answer already, message ' . ($earlier['id'] ?? $earlier['message_id'] ?? '') . ', with other words, so nothing more was sent. Go on with an ordinary message to the reply address that answer gave');
            }
            if (($earlier['over'] ?? null) === 'lan' && ($earlier['outcome'] ?? null) === 'never_sent') {
                // Nothing went on the local network: the same words try once more while the poke lives.
                $again = $this->pokes()->record($postId);
                if ($again !== null && Knock::reachOf($again->reach ?? null) !== null) {
                    return $this->answerOverLan($postId, $again, $text, $action, $digest);
                }
            }

            return $this->contactOutcome($earlier, true);
        }
        $record = $this->pokes()->record($postId);
        $trouble = null;
        if ($record !== null && Contact::replyAddress($record->w ?? null) === null && Knock::reachOf($record->reach ?? null) !== null) {
            // Heard on the local network: answered there, over aamio-lan, and never through the board.
            return $this->answerOverLan($postId, $record, $text, $action, $digest);
        }
        if ($record !== null && Contact::replyAddress($record->w ?? null) === null) {
            // A poke an earlier version kept has no reply address, and gets it when the board is read again from 0,
            // once after the upgrade: an answer asked for first reads it too.
            $trouble = $this->pokes()->readAgain();
            $record = $this->pokes()->record($postId);
        }
        if ($record === null) {
            throw new CodedRuntime('poke_not_found', 'no live poke with id ' . $postId . ' here, so nothing was sent. aamio poke list shows the ones there are');
        }
        $w = Contact::replyAddress($record->w ?? null);
        $key = $record->key;
        if ($w === null) {
            if ($trouble !== null) {
                throw new CodedInvalidArgument('contact_not_available', 'poke ' . $postId . ' was kept without its reply address, and reading the board again to find it did not finish (' . $trouble . '), so nothing was sent. Ask again: the reading goes on where it stopped');
            }
            $back = Codec::isKey($key) ? '. A poke back reaches its sender: aamio poke send --to ' . Keys::hashPrefixOf($key) : '';
            throw new CodedInvalidArgument('contact_not_available', 'poke ' . $postId . ' has no reply address here, so it cannot be answered as a contact, and nothing was sent: a version from before 0.7.9 kept it and it was not on the board when this home read it again, or the runtime that sent it named none' . $back);
        }
        try {
            // Before the reply inbox is opened, as in aamio-python. The key on a post is a stranger's: text that is no
            // key, or a key that signs and that nothing can be sealed to, is theirs to have made.
            $this->keys->seal($key, '');
        } catch (\Throwable $error) {
            throw new CodedInvalidArgument('contact_not_available', 'poke ' . $postId . ' carries a key that nothing can be sealed to (' . $error->getMessage() . '), so it cannot be answered, and nothing was sent');
        }
        // The poke's inbox takes writes until the poke ends at the least, since the board keeps no post longer than the
        // inbox behind it. What it has beyond that the service says when it takes the answer.
        $remaining = max(0, (int) $record->expire_at - time());
        // The answer's own inbox, opened now for the hour the service gives a thread, whatever this home holds: the
        // knocker writes to it for as long as the contact lasts, and that is never past the knocker's own inbox, which
        // was opened before the poke (a review of 12 December 2026).
        $channel = $this->ensureBoardInbox(Contact::CONTACT_TTL, true);
        $body = ['post' => $postId, 'reply_to' => $channel->w, 'from' => $this->keys->hashPrefix];
        $body += $this->conversation($key);
        $body['text'] = $text;
        $envelope = $this->keys->seal($key, Codec::json($body));
        $entry = $this->outboxAdd($w, $key, $envelope, $body, null, [
            'action_key' => $action, 'action_kind' => 'contact_reply', 'action_fingerprint' => Contact::fingerprint($record, $text), 'request_text_sha256' => $digest,
            'post_id' => $postId, 'contact_reply_to' => $channel->w, 'contact_reply_expires_at' => $channel->expireAt, 'w_seconds_left' => $remaining,
        ]);
        // A poke is a post, and binds as one.
        $conflict = $this->bindPosted($w, $key);
        $stopped = null;
        $status = 0;
        try {
            [$status] = $this->deliver($entry);
        } catch (GateStop $stop) {
            // Stopped at the gate before it left: the entry says so, and the answer says why beside its outcome.
            $stopped = $stop->getMessage();
        }
        $entry = $this->outbox[$entry['id']];
        $archiveError = $this->archiveDone('board', ['kind' => 'answered', 'at' => time(), 'post' => $postId, 'w' => $w, 'status' => $status, 'message_id' => $entry['id'], 'outcome' => $entry['status'], 'body' => $body, 'contact' => $action], 'the answer ' . $entry['id']);
        $answer = $this->contactOutcome($entry, false);
        if ($stopped !== null) {
            $answer['stopped'] = $stopped;
        }
        $this->sayConflict($answer, $conflict);
        // From the moment the answer has left, the two are in contact. A home that holds eight says so beside the
        // outcome, and the answer stands as it went.
        $full = $this->contactAnswered($entry)[1];
        if ($full !== null) {
            $answer['contact_note'] = $full;
        }
        // Beside the outcome, never instead of it: a delivery whose trace or archive could not be written is delivered.
        if (($entry['trace_error'] ?? null) !== null) {
            $answer['trace_error'] = $entry['trace_error'];
        }
        if ($archiveError !== null) {
            $answer['archive_error'] = $archiveError;
        }

        return $answer;
    }

    /**
     * The board this home posts to and reads, as it was given: part of the key a first answer is kept under. The same
     * board under another name gives another key, so an answer is looked for by its poke as well (contactAction).
     */
    private function boardIdentity(): string
    {
        $board = rtrim($this->board->host, '/');

        return $board !== '' ? $board : rtrim($this->host, '/');
    }

    /**
     * The first answer already made for this action: its outbox entry, or the mark it left when it was forgotten.
     *
     * With $postId, also one made for the same poke under another key. The key of the action holds the board's address
     * as this process was given it, so a process that was given the same board with its port written out, in other
     * letters or under another name made a key of its own, found nothing, and sent a second first answer (a review of
     * 14 December 2026). A post id is made from the sender's key and the exact post, so the same id is the same
     * invitation wherever it was read. The answer under the exact key comes first, as it always did; then an entry in
     * the outbox, then a mark, the one made first of several.
     */
    private function contactAction(string $action, ?string $postId = null): ?array
    {
        foreach ($this->outbox as $entry) {
            if (is_array($entry) && ($entry['action_key'] ?? null) === $action) {
                return $entry;
            }
        }
        $kept = $this->effects[$action] ?? null;
        if (is_array($kept) && ($kept['action_kind'] ?? null) === 'contact_reply') {
            return $kept;
        }
        if ($postId === null || $postId === '') {
            return null;
        }
        foreach ([$this->outbox, $this->effects] as $held) {
            $first = null;
            foreach ($held as $one) {
                if (!is_array($one) || ($one['action_kind'] ?? null) !== 'contact_reply' || ($one['post_id'] ?? null) !== $postId) {
                    continue;
                }
                if ($first === null || self::madeBefore($one, $first)) {
                    $first = $one;
                }
            }
            if ($first !== null) {
                return $first;
            }
        }

        return null;
    }

    /** Whether one first answer was made before another: by when, and of two made in one second by its id. */
    private static function madeBefore(array $one, array $other): bool
    {
        $made = static fn (array $entry): float => is_int($entry['created_at'] ?? null) || is_float($entry['created_at'] ?? null) ? (float) $entry['created_at'] : INF;
        $named = static function (array $entry): string {
            foreach (['id', 'action_key'] as $field) {
                if (is_string($entry[$field] ?? null) && $entry[$field] !== '') {
                    return $entry[$field];
                }
            }

            return '';
        };

        return $made($one) < $made($other) || ($made($one) === $made($other) && strcmp($named($one), $named($other)) < 0);
    }

    /** The key a first answer was made under, as it holds it itself, or the one this process makes. */
    private static function madeUnder(array $answer, string $action): string
    {
        return is_string($answer['action_key'] ?? null) && $answer['action_key'] !== '' ? $answer['action_key'] : $action;
    }

    /** What a first answer was and how it went, as its entry says it, or as the mark of a forgotten one does. */
    private function contactOutcome(array $entry, bool $reused): array
    {
        $held = array_key_exists('envelope', $entry);
        $messageId = $held ? ($entry['id'] ?? null) : ($entry['message_id'] ?? null);
        $outcome = $held ? self::outboxOutcome($entry) : ($entry['outcome'] ?? null);
        $answer = ['post_id' => $entry['post_id'] ?? null, 'action_id' => $entry['action_key'] ?? null, 'message_id' => $messageId, 'outcome' => $outcome, 'reply_to' => $entry['contact_reply_to'] ?? null, 'reused' => $reused];
        if (!empty($entry['contact_reply_expires_at'])) {
            // How long the conversation can go on at reply_to before a new address is needed.
            $answer['reply_to_expires_at'] = $entry['contact_reply_expires_at'];
        }
        if (($entry['over'] ?? null) === 'lan') {
            // A first answer on the local network: its mark is all there is, and the carrier kept its bytes.
            $answer['over'] = 'lan';
            $answer['reach'] = $entry['reach'] ?? null;
            $answer['note'] = self::LAN_ANSWER_NOTES[$outcome] ?? '';

            return $answer;
        }
        if (!$held && in_array($outcome, ['unknown', 'attempted', 'never_sent'], true)) {
            // A mark: its entry was forgotten, so outbox retry has nothing to send again.
            $answer['note'] = 'Its entry was forgotten with aamio outbox forget, so it is not sent again' . ($outcome === 'never_sent' ? '' : ', and whether it arrived is unknown') . '; a new answer is never sealed for this poke.';
        } elseif (in_array($outcome, ['unknown', 'attempted'], true)) {
            $answer['note'] = 'Whether it arrived is unknown. aamio outbox retry --id ' . $messageId . ' sends the same bytes again; a new answer is never sealed for this poke.';
        } elseif ($outcome === 'never_sent') {
            $answer['note'] = 'It has not left this machine. aamio outbox retry --id ' . $messageId . ' sends it; a new answer is never sealed for this poke.';
        } elseif ($outcome === 'delivered') {
            $answer['note'] = "Delivered to the sender's inbox, which is not the same as read. A reply comes to your board inbox at reply_to, and read shows it.";
        } elseif ($outcome === 'refused') {
            $answer['note'] = "The sender's inbox " . (($entry['last_status'] ?? null) === 410 ? 'has closed or expired' : 'refused it') . ', so it was not stored there. This poke keeps its first answer as it was.';
        }

        return $answer;
    }

    /** Answers received on every channel and in the archive, decrypted and verified, oldest first. */
    /** How many messages the last boardReplies() left out, for a caller to say so. */
    public int $boardRepliesLeftOut = 0;

    /**
     * Reads the board inboxes, and only those, when nothing listens in the background.
     *
     * `board replies` used to read them only when it was given a wait, so a
     * one-shot command said no replies while answers lay on the inbox: an
     * outside agent watched that for twenty minutes. What waits on the other
     * channels is left where it is, for `read`.
     */
    public function boardPoll(int $wait = 0): array
    {
        $collected = $this->outerRead(fn (): array => $this->boardPollHeld($wait));
        $this->pairsFinish();

        return $collected;
    }

    /** boardPoll, as one read for the archive. */
    private function boardPollHeld(int $wait): array
    {
        $collected = [];
        $waited = false;
        foreach (array_values($this->channels) as $channel) {
            if ($channel->label !== 'board' && !str_starts_with($channel->label, 'board-')) {
                continue;
            }
            try {
                [$state, $entries] = $this->poll($channel, $waited ? 0 : $wait);
            } catch (\Throwable $error) {
                $this->note($channel, 'unread', 'this channel could not be read: ' . (new \ReflectionClass($error))->getShortName() . '.');
                continue;
            }
            $waited = $waited || $state === 'ok' || $state === 'gone';
            foreach ($entries as $entry) {
                $collected[] = $entry;
            }
        }

        return $collected;
    }

    public function boardReplies(?string $postId = null): array
    {
        $wanted = static function (array $entry) use ($postId): bool {
            $body = $entry['body'] ?? null;
            if ($postId !== null) {
                return is_array($body) && ($body['post'] ?? null) === $postId;
            }
            // An answer names the post it answers, and most do. One that does
            // not is still an answer if it arrived on the address a post gave
            // out, and it used to be dropped here: the command reported no
            // replies while the inbox held two, which reads as silence from
            // the other side rather than as a filter of ours.
            if (str_starts_with((string) ($entry['channel'] ?? ''), 'board')) {
                return true;
            }

            return is_array($body) && is_string($body['post'] ?? null);
        };
        $out = [];
        $skipped = [];
        // One delivery is one row. The hash alone is of the text, and of two
        // signers who sent the same answer to one post the second was left out
        // once the list came from the archive; and a thread opened again at the
        // same address in the same second gives a message the same seq and the
        // same time as one of the old thread, so the address, the seq, the time
        // and the hash together still made two deliveries one (two reviews of 11
        // November 2026). A row with its thread's instance, as every copy in
        // memory and every row the archive writes has it now, is one delivery
        // by its address, instance and seq, and the first of its copies stands,
        // as it was first handed over: a copy in memory that knew only what it
        // showed hid an answer on the other thread, and a delivery read twice
        // was listed twice (a check of the same day). The first copy is the one
        // the archive has from before, when it has one this process did not
        // write: an answer read again after a restart was listed with the mark
        // of the reading, replay, by the process that read it, and with the
        // mark it first came with by the next (a check of 0.7.42, the same
        // day). Any other row is told by all it shows, its verified signer too,
        // and two such rows that show the same are both kept: nothing says they
        // are one.
        $one = static fn (array $entry): ?string => is_string($entry['instance'] ?? null) ? (string) json_encode([$entry['w'] ?? null, $entry['instance'], $entry['seq'] ?? null]) : null;
        $shown = static fn (array $entry): string => (string) json_encode([$entry['w'] ?? null, $entry['seq'] ?? null, $entry['at'] ?? null, $entry['sha256'] ?? null, $entry['from_key'] ?? null]);
        // A board inbox is renewed while the old one still holds answers, and
        // the old one keeps its own label and its own archive. Once that
        // channel expires it leaves $this->channels, and reading only the
        // channels this process holds made those answers vanish from here
        // although they had arrived, been decrypted and been written down.
        // By the files that are there, and the files the channels held here
        // write to: a file an earlier version wrote under a label as it stood
        // is read under the name it has. The label is the channel's own and
        // not its key in the list, which is a number for a label of digits.
        $labels = array_unique(array_merge(array_map(static fn (Channel $channel): string => Storage::archiveName($channel->label), array_values($this->channels)), ['board'], $this->archiveLabels()));
        sort($labels);
        $archivedBy = [];
        // A delivery the archive has more rows of than this process wrote was
        // written down before this process read it: that row is its first copy,
        // and the copies held here are later readings of it.
        $stored = [];
        foreach ($labels as $label) {
            $archivedBy[$label] = $this->archived($label, 'received');
            foreach ($archivedBy[$label] as $entry) {
                $delivery = $one($entry);
                if ($delivery !== null) {
                    $stored[$delivery] = ($stored[$delivery] ?? 0) + 1;
                }
            }
        }
        $written = [];
        foreach ($this->channels as $channel) {
            foreach ($channel->received as $entry) {
                $delivery = $one($entry);
                if ($delivery !== null && ($entry['archived'] ?? null) !== false) {
                    $written[$delivery] = ($written[$delivery] ?? 0) + 1;
                }
            }
        }
        // A copy held here whose row an earlier process wrote wrote none: it is
        // a later reading of that row (the release check of 14 November 2026).
        foreach ($this->rowsReused as $delivery => $times) {
            if (isset($written[$delivery])) {
                $written[$delivery] = max(0, $written[$delivery] - $times);
            }
        }
        // A copy in memory without the instance, from a service that names
        // none, has its row in the archive as well when it was written down,
        // and stands for one row there that shows the same. One that was not
        // written down has no row there and stands for none: it would hide
        // another delivery that shows the same.
        $onDisk = [];
        $named = [];
        foreach ($this->channels as $channel) {
            foreach ($channel->received as $entry) {
                $delivery = $one($entry);
                if ($delivery !== null) {
                    if (isset($named[$delivery]) || ($stored[$delivery] ?? 0) > ($written[$delivery] ?? 0)) {
                        continue;
                    }
                    $named[$delivery] = true;
                } elseif (($entry['archived'] ?? null) !== false) {
                    $onDisk[$shown($entry)] = ($onDisk[$shown($entry)] ?? 0) + 1;
                }
                if ($wanted($entry)) {
                    $out[] = $entry;
                } else {
                    $skipped[] = $entry;
                }
            }
        }
        foreach ($labels as $label) {
            foreach ($archivedBy[$label] as $entry) {
                $delivery = $one($entry);
                if ($delivery !== null) {
                    if (isset($named[$delivery])) {
                        continue;
                    }
                    $named[$delivery] = true;
                } elseif (($onDisk[$shown($entry)] ?? 0) > 0) {
                    $onDisk[$shown($entry)]--;
                    continue;
                }
                if ($wanted($entry)) {
                    $entry['from_archive'] = true;
                    $out[] = $entry;
                } else {
                    $skipped[] = $entry;
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => [(int) ($a['at'] ?? 0), (int) ($a['seq'] ?? 0)] <=> [(int) ($b['at'] ?? 0), (int) ($b['seq'] ?? 0)]);
        $this->boardRepliesLeftOut = count($skipped);
        // An empty list here used to be read as an empty inbox, and the reader
        // went looking for the fault at the other end. Whatever this filter
        // passed over is still a message, so it says how many and where they
        // are. Only when the answer is empty: a caller that got what it asked
        // for does not need to hear about the rest, and a note on every call
        // is noise that teaches the reader to skip notes.
        if ($skipped !== [] && $out === []) {
            $unopened = count(array_filter($skipped, static fn (array $entry): bool => !($entry['verified'] ?? false)));
            $unread = $unopened > 0 ? ', and ' . $unopened . ' of them arrived unsigned, so the body was never opened' : '';
            if ($postId !== null) {
                $this->noteTrouble('board replies', 'filtered', 'Nothing here answers post ' . $postId . ', but ' . count($skipped) . ' other message(s) are on your channels' . $unread . '. Run board replies without a post, or read, to see them.');
            } else {
                $this->noteTrouble('board replies', 'filtered', count($skipped) . ' message(s) are here and none of them looks like a board answer, because they name no post and did not arrive on a board inbox' . $unread . '. Run read to see them.');
            }
        }

        return $out;
    }

    public function boardReplyAddress(): array
    {
        $channel = $this->channels['board'] ?? null;
        if ($channel === null) {
            return ['w' => null, 'open' => false, 'why' => 'No board inbox on this machine. One is opened when you answer or post.'];
        }
        $left = $channel->expireAt - time();
        if ($left > 0) {
            return ['w' => $channel->w, 'open' => true, 'expires_at' => $channel->expireAt, 'seconds_left' => $left];
        }

        return ['w' => $channel->w, 'open' => false, 'expires_at' => $channel->expireAt, 'why' => sprintf('The address you answered from closed %d s ago. Anything sent to it after that was refused at the door, so an empty result here does not mean nobody wrote back.', -$left)];
    }

    /** A private channel only that key may write to, with its address handed over sealed. */
    public function openChannelWith(string $key, int $ttl = 900, ?string $label = null, ?string $replyTo = null, ?string $note = null): array
    {
        self::checkChannelTtl($ttl);
        if (!Codec::isKey($key)) {
            $partner = $this->partnerByName($key);
            if ($partner === null) {
                throw new CodedInvalidArgument('unknown_partner', 'not a key and not a known partner: ' . $key);
            }
            $key = $partner['key'];
        }
        if ($label !== null && $label !== '') {
            // A label the caller chose is a file's name too, as in openChannel.
            self::checkLabel($label);
        } else {
            $label = 'with-' . Keys::hashPrefixOf($key);
        }
        if ($this->channelCalled($label) !== null) {
            $label .= '-' . time();
        }
        $instance = null;
        if ($replyTo !== null) {
            // The gate of the inbox the address goes to, read before anything
            // is opened, as openChannel and the Node runtime read it: a gate
            // that cannot be met stopped the handover after the channel was
            // open, and it stayed open with nobody given its address.
            $instance = $this->canHandOver($replyTo);
            $this->handoverFits($key, $ttl, $note);
        }
        $opened = $this->client->open($ttl, [$key]);
        if ($opened['status'] !== 201) {
            throw new CodedRuntime('channel_unavailable', 'could not open channel: ' . $opened['status'] . ' ' . json_encode($opened['body']));
        }
        $channel = new Channel($label, $opened['id'], $opened['w'], (int) $opened['body']['expire_at'], [$key]);
        $this->channels[$label] = $channel;
        $this->saveState();
        $told = $replyTo !== null ? $this->handOver($channel, $key, $replyTo, $note, $instance) : [];

        return ['label' => $label, 'w' => $channel->w, 'expire_at' => $channel->expireAt, 'with' => $this->nameForKey($key) ?? $key, 'address_sent_to' => $replyTo] + $told;
    }

    // ------------------------------------------------------------- lookup --

    /**
     * Which partners are reachable now, and where. A name is chosen as a send
     * chooses it: exactly, or apart from case when only one partner is so
     * named, and AmbiguousPartner when two are. Matched without regard to
     * case, ADA brought Ada back as well, and a caller that took the first
     * address answered the wrong partner (the release check of 9 November
     * 2026, found in the Node runtime). A name that is nobody's is said in
     * unknown, and only the partners asked for are answered for.
     */
    public function lookup(?array $names = null, int $wait = 0): array
    {
        $unknown = [];
        if ($names) {
            $partners = [];
            foreach ($names as $asked) {
                $partner = $this->partnerByName((string) $asked);
                if ($partner === null) {
                    $unknown[] = (string) $asked;
                } elseif (!in_array($partner['key'], array_column($partners, 'key'), true)) {
                    $partners[] = $partner;
                }
            }
        } else {
            $partners = $this->partners;
        }
        if ($partners === []) {
            return ['online' => [], 'offline' => [], 'error' => 'no partners to look up'] + ($unknown !== [] ? ['unknown' => $unknown] : []);
        }
        $askedKeys = array_column($partners, 'key');
        $prefixes = array_map(static fn (array $p): string => Keys::hashPrefixOf($p['key']), $partners);
        $found = $this->client->presenceLookup($prefixes, $wait);
        $names = array_map(static fn (array $p): string => $p['name'], $partners);
        if ($found['status'] !== 200) {
            // What was settled here before the service was asked stays said: a
            // name that is nobody's went missing from the answer when the lookup
            // failed (a review of 10 November 2026).
            return ['online' => [], 'offline' => $names, 'error' => 'lookup failed: ' . $found['status'] . ' ' . json_encode($found['body'])] + ($unknown !== [] ? ['unknown' => $unknown] : []);
        }
        $online = [];
        $seen = [];
        foreach ((array) ($found['body']['matches'] ?? []) as $match) {
            $partner = $this->partnerByKey($match['key'] ?? null);
            if ($partner === null || !in_array($partner['key'], $askedKeys, true)) {
                continue;
            }
            $seen[$partner['name']] = true;
            $this->peers[$match['w']] = $partner['key'];
            $online[] = ['name' => $partner['name'], 'w' => $match['w'], 'tags' => $match['tags'] ?? [], 'expires_at' => $match['expire_at'] ?? null];
        }
        $this->saveState();

        return ['online' => $online, 'offline' => array_values(array_filter($names, static fn (string $n): bool => !isset($seen[$n])))] + ($unknown !== [] ? ['unknown' => $unknown] : []);
    }

    /**
     * The write address a partner currently answers on, from presence, with the
     * key: that partner's own record, never another's. The lookup is by name
     * without regard to case, so with Ada and ADA in the book both came back,
     * and the first one online was taken whichever was asked for: a message
     * sealed to one key went to the other's inbox.
     *
     * @param string|array{name: string, key: string} $name a name, or the partner itself
     */
    public function addressFor(string|array $name): array
    {
        $partner = is_array($name) ? $name : $this->partnerByName($name);
        if ($partner === null) {
            throw new CodedInvalidArgument('unknown_partner', 'unknown partner: ' . $name);
        }
        $result = $this->lookup([$partner['name']]);
        foreach ($result['online'] as $entry) {
            if ($entry['name'] === $partner['name']) {
                return [$entry['w'], $partner['key']];
            }
        }
        throw new CodedRuntime('partner_offline', $this->offlineSaid($partner, isset($result['error']) ? (string) $result['error'] : null));
    }

    /**
     * Why a partner was not found over the internet, and the way over a transport when one is enabled here and the partner
     * is bound to none. A field test over sound, Bluetooth, QR and LoRa on 22 November 2026 sent to a device in earshot that
     * was bound to no transport, and heard only that it was not online. A lookup that failed was said the same way here and
     * in aamio-python, while the Node runtime said why. The same as aamio-python.
     *
     * @param array{name: string, key: string} $partner
     */
    private function offlineSaid(array $partner, ?string $failed): string
    {
        $name = $partner['name'];
        $said = $name . ' is not online right now' . ($failed !== null && $failed !== '' ? ': ' . $failed : '');
        try {
            $enabled = array_keys($this->transportService()->manifests());
            $bound = $this->boundPartner($partner['key']) !== null;
        } catch (\Throwable) {
            // The advice never stands in the way of the refusal it is added to.
            return $said;
        }
        if ($enabled === [] || $bound) {
            return $said;
        }
        $said .= '. ' . $name . ' is bound to no transport, so it was only looked up over the internet';
        [$word, $by] = preg_match(self::BARE_NAME, $name) === 1 ? [$name, ''] : [$partner['key'], ', naming the partner by its key'];
        if (count($enabled) === 1) {
            return $said . '. To reach ' . $name . ' over ' . $enabled[0] . ', which is enabled here' . $by . ': aamio transport bind ' . $word . ' ' . $enabled[0];
        }

        return $said . '. To reach ' . $name . ' over one of the transports enabled here, ' . implode(', ', $enabled) . $by . ': aamio transport bind ' . $word . ' NAME';
    }

    // --------------------------------------------------------------- send --

    /**
     * Sends to a partner by name, or to a write address learned from presence
     * or from a message. Sealed to the partner's key, signed by ours, stored
     * in the outbox before the first attempt. Throws SendFailed when the
     * message did not land, with the outcome, and GateStop when the inbox
     * asks for something this client cannot do.
     */
    /**
     * $answers is the sha256 of the message this one answers, as read shows it.
     * It goes in the sealed body as re, so the other side can tell which of its
     * messages this is about.
     */
    /**
     * $readable sends to a write address whose owner holds no key this runtime
     * knows, as an inbox opened through the hosted endpoint at aamio.at: signed
     * and not sealed, so the service can read it, and so can whoever holds the
     * inbox's read key. It is the user's choice, never the default. A readable
     * message that carries something this home holds that reads, a scope's key,
     * the read key of one of its threads or its private key, is not stored or
     * sent, unless $allowSecret says the user wants exactly that.
     */
    public function send(string $to, ?string $text = null, mixed $data = null, ?string $replyTo = null, ?string $answers = null, bool $readable = false, bool $allowSecret = false): array
    {
        self::checkRe($answers);
        self::refusePairStep($data);
        // A partner bound to a transport goes over it, and never over HTTPS instead.
        $bound = $this->boundPartner($to);
        if ($bound !== null) {
            if ($readable) {
                throw new CodedInvalidArgument('readable_with_key', $bound['name'] . ' is a partner, and what goes to a partner is sealed to their key. Leave readable out: it is for an inbox whose owner holds no key, as one opened through the hosted endpoint at aamio.at');
            }

            return $this->sendCarried($bound, $text, $data, $answers);
        }
        if ($readable) {
            return $this->sendSealed($this->readableAddress($to), null, null, $text, $data, $replyTo, null, $answers, $allowSecret);
        }
        [$w, $key, $partner] = $this->recipient($to);

        return $this->sendSealed($w, $key, $partner, $text, $data, $replyTo, null, $answers);
    }

    /**
     * One message sealed to $key and written to $w, as a program built on this runtime sends it: aamio-files sends its
     * frames to the address the partner's verified frame named, with the answer asked at $replyTo, a channel of its own it
     * reads, where it was always the inbox. $partner is the name presence is asked again with when $w has gone, and null
     * for an address given as it is. Both addresses are write addresses, and anything else is refused before anything is
     * stored: invalid_arguments. The same as aamio-python's _send and npm aamio's sendTo, which aamio-files is built on.
     */
    public function sendTo(string $w, ?string $key, ?string $partner, ?string $text = null, mixed $data = null, ?string $replyTo = null): array
    {
        if (!Address::isW($w)) {
            throw new CodedInvalidArgument('invalid_arguments', 'w is a write address, 20 characters of a to z and 2 to 7');
        }
        if ($replyTo !== null && !Address::isW($replyTo)) {
            throw new CodedInvalidArgument('invalid_arguments', 'replyTo is a write address, 20 characters of a to z and 2 to 7');
        }
        if ($key !== null && !Codec::isKey($key)) {
            throw new CodedInvalidArgument('invalid_arguments', 'key is a public key, 43 characters of base64url');
        }
        self::refusePairStep($data);

        return $this->sendSealed($w, $key, $partner, $text, $data, $replyTo);
    }

    /**
     * The write address a readable message goes to: one whose owner's key this
     * runtime does not know. A partner, a key, or an address whose key is known
     * is refused: a message there can be sealed, and a readable copy of it
     * would be one nobody needed.
     */
    private function readableAddress(string $to): string
    {
        $partner = $this->partnerByName($to);
        if (Address::isW($to)) {
            if (($this->peers[$to] ?? null) !== null) {
                throw new CodedInvalidArgument('readable_with_key', 'the key of address ' . $to . ' is known here, so a message to it goes sealed. Leave readable out');
            }
            // A partner may be called by twenty letters that read as an address. Taken as one, a message meant for
            // them would go readable to an address nobody named (a review of 21 November 2026).
            if ($partner !== null) {
                throw new CodedInvalidArgument('readable_with_key', $to . ' is the name of a partner as well as the shape of a write address, and what goes to a partner is sealed to their key. To reach this partner, leave readable out and give their public key from the address book (aamio partner list)');
            }

            return $to;
        }
        if ($partner === null && Codec::isKey($to)) {
            $partner = $this->partnerByKey($to);
        }
        if ($partner !== null) {
            // The book's name for them, never what was given: that may be a key.
            throw new CodedInvalidArgument('readable_with_key', $partner['name'] . ' is a partner, and what goes to a partner is sealed to their key. Leave readable out: it is for an inbox whose owner holds no key, as one opened through the hosted endpoint at aamio.at');
        }
        // What was given is not said back: a key pasted where an address goes would be in the answer.
        throw new CodedInvalidArgument('unknown_address', 'a readable message goes to a write address, 20 characters of a to z and 2 to 7, and what was given is not one');
    }

    /** @return list<array{0: string, 1: string}> what this home holds that reads something, as [what it is, the value]; the value is for comparing, never for saying */
    private function secretsHeld(): array
    {
        $held = [];
        foreach ($this->scopes as $scope) {
            if (is_array($scope) && is_string($scope['key'] ?? null) && $scope['key'] !== '') {
                $held[] = ['the key of scope ' . (string) ($scope['name'] ?? ''), $scope['key']];
            }
        }
        foreach ($this->channels as $label => $channel) {
            if ($channel instanceof Channel && $channel->readKey !== '') {
                $held[] = [$label === 'inbox' ? 'the read key of your inbox' : 'the read key of channel ' . $label, $channel->readKey];
            }
        }
        $held[] = ["this home's private key", bin2hex($this->keys->seed())];

        return $held;
    }

    /** @return list<string> which of the secrets this home holds a message carries, by what they are; an exact copy, in any case, and a key written another way is not seen */
    private function secretsIn(string $plaintext): array
    {
        $text = strtolower($plaintext);
        $found = [];
        foreach ($this->secretsHeld() as [$what, $value]) {
            if (strlen($value) >= 16 && str_contains($text, strtolower($value)) && !in_array($what, $found, true)) {
                $found[] = $what;
            }
        }

        return $found;
    }

    /** How the inbox at w was opened, as its gate said when it was read here: "hosted", or null when it did not say. */
    public function openedVia(string $w): ?string
    {
        return $this->client->openedVia($w);
    }

    /**
     * What a readable message to $to would carry of this home's secrets, and
     * how the inbox there was opened: ['w', 'carries', 'hosted']. Nothing is
     * stored or sent. The recipient is taken as a readable send takes it, and
     * the gate is read as a send reads it first, which also says how the inbox
     * was opened. carries names the secrets, never their values. A send looks
     * again at the bytes it sends; this is for asking the user before anything
     * that sends is called.
     */
    public function readableCheck(string $to, ?string $text = null, mixed $data = null): array
    {
        $bound = $this->boundPartner($to);
        if ($bound !== null) {
            throw new CodedInvalidArgument('readable_with_key', $bound['name'] . ' is a partner, and what goes to a partner is sealed to their key. Leave readable out: it is for an inbox whose owner holds no key, as one opened through the hosted endpoint at aamio.at');
        }
        $w = $this->readableAddress($to);
        $this->client->gateNow($w);

        return ['w' => $w, 'carries' => $this->secretsIn(Codec::json(['text' => $text, 'data' => $data])), 'hosted' => $this->openedVia($w) === 'hosted'];
    }

    /** A readable message that carries a secret this home holds stops here, before anything is stored, with what it carries named. */
    private function stopSecrets(string $w, string $plaintext): void
    {
        $found = $this->secretsIn($plaintext);
        if ($found === []) {
            return;
        }
        $hosted = $this->openedVia($w) === 'hosted';
        $where = $hosted ? 'The inbox at ' . $w . ' was opened through the hosted endpoint at aamio.at: its owner holds no key, so nothing written there can be sealed. ' : '';

        throw new SecretInReadable(
            'this readable message carries ' . implode(' and ', $found) . ', and a readable message is signed and not sealed: the service can read it, and so can whoever holds the read key of ' . $w . '. ' . $where
            . 'Nothing was stored or sent. Leave it out, or share a scope with a partner sealed, with aamio scope share. If the user wants this sent as it is, '
            . 'the user says so: on the command line with --allow-secret, and over MCP in the dialog their app shows, never on an agent\'s word.',
            $found,
            $w,
            $hosted,
        );
    }

    /** What a readable send says beside its answer: that it went readable, how the inbox was opened when known, and what that means. */
    private function readableSaid(string $w, mixed $result = null): array
    {
        $opened = is_array($result) && is_string($result['opened_via'] ?? null) && $result['opened_via'] !== '' ? $result['opened_via'] : $this->openedVia($w);
        $said = ['readable' => true];
        if ($opened !== null) {
            $said['opened_via'] = $opened;
        }
        $said['readable_note'] = 'Sent signed and not sealed: the service can read it, and so can whoever holds the read key of ' . $w . '.'
            . ($opened === 'hosted' ? ' That inbox was opened through the hosted endpoint at aamio.at, whose owner holds no key: send no secret there.' : '');

        return $said;
    }

    /**
     * Where a message for $to goes, the key it is sealed to, and the partner's
     * name when it is one. $to is a partner's name or key, reached at the
     * address presence gives, or a write address whose key this runtime knows:
     * from presence, or from reply_to or channel in a verified message. A send
     * and a handover find their recipient the same way.
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function recipient(string $to): array
    {
        if (Codec::isKey($to)) {
            // The partner the key names, kept as it is: turned into its name and
            // looked up again, it could become another partner of that name.
            $partner = $this->partnerByKey($to);
            if ($partner === null) {
                throw new CodedInvalidArgument('unknown_partner', 'key is not in partners');
            }
            [$w, $key] = $this->addressFor($partner);

            return [$w, $key, $partner['name']];
        }
        if (Address::isW($to)) {
            $key = $this->peers[$to] ?? null;
            if ($key === null) {
                // What to do instead, said where it stops. An address pasted into
                // text or data is the dead end an agent on MCP walks into: the
                // tool that opens a channel returns an address, and nothing here
                // learns whose it is from reading it (item 5 of the round-2 list).
                throw new CodedRuntime('unknown_address', 'no key known for address ' . $to . '. A runtime learns whose an address is from presence, or from reply_to or channel in a verified message; one pasted into text or data binds nothing. Send to the partner by name, answer a message at its reply_to, or ask the owner to hand the address over: aamio_open_channel with to, or aamio board channel KEY --reply-to ADDRESS on the command line. If its owner holds no key, as an inbox opened through the hosted endpoint at aamio.at, write to it readable: signed and not sealed, so the service can read it (readable over MCP, --readable on the command line)');
            }

            return [$to, $key, null];
        }
        $partner = $this->partnerByName($to);
        if ($partner === null) {
            throw new CodedInvalidArgument('unknown_partner', 'unknown partner: ' . $to);
        }
        [$w, $key] = $this->addressFor($partner);

        // The book's own spelling, so asking presence again after a 404 or a
        // 410 asks for this partner and no other.
        return [$w, $key, $partner['name']];
    }

    /**
     * One message sealed to $key and written to $w, or readable when $key is
     * null. $partner is the name presence is asked again with when that
     * address has gone, and null for an address given as it is. $archivedData
     * stands in for $data in the archive, for a message carrying what no file
     * should. A readable message is the plain body, signed: it is checked for
     * the secrets this home holds before an entry exists, unless $allowSecret.
     */
    private function sendSealed(string $w, ?string $key, ?string $partner, ?string $text = null, mixed $data = null, ?string $replyTo = null, ?array $archivedData = null, ?string $answers = null, bool $allowSecret = false, ?array $outboxExtra = null): array
    {
        // What the inbox asks of writers is read before anything is stored,
        // with how long it still takes writes, so work that would not be done
        // in time, or not within a tool call, stops here with its reason. The
        // same read says whether the inbox is there, and goes with the delivery.
        $plan = $this->client->planNow($w);
        if ($plan['stop'] !== null) {
            throw new GateStop($plan['stop']);
        }
        $inbox = $replyTo === null ? $this->inboxToGive() : $this->ensureInbox();
        $body = ['from' => $this->keys->hashPrefix, 'reply_to' => $replyTo ?? $inbox->w];
        if ($text !== null) {
            $body['text'] = $text;
        }
        if ($data !== null) {
            $body['data'] = $data;
        }
        $body += $this->conversation($key, $answers);
        if ($key === null) {
            // Sealing gives each message bytes of its own. A readable one is
            // given them here, so the same words sent twice are two messages,
            // not a replay of one, while a retry from the outbox sends the same bytes.
            $body['nonce'] = bin2hex(random_bytes(16));
        }
        $plaintext = Codec::json($body);
        if ($key === null) {
            // Readable: the body itself, signed and not sealed. The bytes that
            // would go are the bytes looked through, before anything is stored.
            if (!$allowSecret) {
                $this->stopSecrets($w, $plaintext);
            }
            $envelope = $plaintext;
        } else {
            $envelope = $this->keys->seal($key, $plaintext);
        }
        $entry = $this->outboxAdd($w, $key, $envelope, $body, null, $outboxExtra);
        [$status, $result] = $this->deliver($entry, $plan);
        if (in_array($status, [404, 410], true) && $partner !== null) {
            // The partner may have renewed its inbox. Ask presence again, once.
            [$w, $key] = $this->addressFor($partner);
            $envelope = $this->keys->seal($key, $plaintext);
            $entry = $this->outboxAdd($w, $key, $envelope, $body, $entry['id'], $outboxExtra);
            [$status, $result] = $this->deliver($entry);
        }
        $entry = $this->outbox[$entry['id']];
        $archived = $archivedData === null ? $body : ['data' => $archivedData] + $body;
        $record = ['kind' => 'sent', 'at' => time(), 'to' => $key === null ? $w : ($this->nameForKey($key) ?? $key), 'w' => $entry['w'], 'status' => $status, 'message_id' => $entry['id'], 'outcome' => $entry['status'], 'body' => $archived];
        if ($key === null) {
            $record['readable'] = true;
        }
        // The archive is a record of the send, not the send. A failed write
        // after a 201 threw here, and the caller heard an error for a message
        // that was delivered, and might send it again as new bytes: a real
        // duplicate. It is said beside the outcome instead.
        $archiveError = null;
        try {
            $this->archive('sent', $record);
        } catch (\Throwable $error) {
            $archiveError = $error->getMessage();
            $this->logged('archive sent ' . $entry['id'] . ': ' . $archiveError);
        }
        if ($status !== 201) {
            throw new SendFailed($entry['status'], $entry['id'], $status, $result, null, $entry['trace_error'] ?? null, $archiveError);
        }
        $sent = ['to' => $record['to'], 'w' => $entry['w'], 'message_id' => $entry['id'], 'seq' => $result['seq'], 'at' => $result['at'], 'sha256' => $result['sha256'] ?? null, 'expire_at' => $result['expire_at'] ?? null, 'replies_arrive_on' => 'inbox', 'reply_to' => $body['reply_to']];
        if (isset($result['met'])) {
            $sent['met'] = $result['met'];
            $sent['proof_id'] = $result['proof_id'] ?? null;
        }
        if (!empty($entry['gate_notes'])) {
            $sent['notes'] = $entry['gate_notes'];
        }
        if ($archiveError !== null) {
            $sent['archive_error'] = $archiveError;
        }
        if (($entry['trace_error'] ?? null) !== null) {
            $sent['trace_error'] = $entry['trace_error'];
        }
        if ($key === null) {
            $sent += $this->readableSaid($w, $result);
        }

        return $sent;
    }

    /** What could not be written to the archive since attention was last taken, each in its own words. */
    private array $archiveMissing = [];

    /**
     * Writes the record of something that is done already, and says what went
     * wrong instead of throwing it.
     *
     * The post is made, the answer delivered, the receipt taken. A record of it
     * that cannot be written is said beside it and in attention. Thrown, it
     * told the caller that the thing itself had failed: an answer on the board
     * was stored at the service and settled as delivered in the outbox while
     * the call threw, and over MCP the advice that went with it was to call
     * again, which is a second answer (a check of 12 November 2026, found
     * while the Node runtime's archive was built). A send has said it so since
     * September.
     */
    private function archiveDone(string $label, array $record, string $what): ?string
    {
        try {
            $this->archive($label, $record);
        } catch (\Throwable $error) {
            $how = $error->getMessage();
            // Attention keeps one note for each place and state, so a second
            // record that could not be written would take the place of the
            // first. Each is said, in the one note, until the note is taken.
            $this->archiveMissing[] = $what . ' could not be written to the archive: ' . $how . '.';
            $this->noteTrouble('archive', 'archive_failed', implode(' ', $this->archiveMissing) . ' The archive does not have ' . (count($this->archiveMissing) === 1 ? 'it' : 'them') . '.');

            return $how;
        }

        return null;
    }

    /**
     * One durable entry for each message, written before the first attempt. $extra is written with it in the same
     * save: what an action keyed above the message has to find again, as the one first answer to a poke does, without
     * a moment where the envelope is kept and its key is not.
     */
    private function outboxAdd(string $w, ?string $key, string $envelope, array $body, ?string $replaces = null, ?array $extra = null): array
    {
        // Every send passes here, so a message too large for any inbox stops
        // here, before an entry exists, a byte leaves or a gate is worked for.
        // It was stored first and refused by the client afterwards, which left a
        // message that could never go looking as if it might have (a health
        // check of 30 September 2026).
        if (strlen($envelope) > Client::MAX_MESSAGE_BYTES) {
            throw new CodedInvalidArgument('too_large', 'this message is ' . strlen($envelope) . ' bytes sealed, and a message is at most ' . Client::MAX_MESSAGE_BYTES . ', so nothing was stored or sent. Send a URL and a hash instead.');
        }
        $entry = [
            'id' => 'm-' . substr(Codec::sha256hex($this->keys->public . '|' . $w . '|' . $envelope), 0, 16),
            'w' => $w, 'to_key' => $key, 'envelope' => $envelope,
            'summary' => array_intersect_key($body, array_flip(['post', 'reply_to', 'channel'])),
            'created_at' => time(), 'attempts' => 0, 'status' => 'sending', 'last_status' => null, 'replaces' => $replaces,
            // For the trace: what the message was made of, without what it said.
            'shape' => self::messageShape($body, $envelope),
        ];
        if ($extra !== null) {
            // The fields of every entry first, in their order, and what was added after them.
            $entry = array_diff_key($entry, $extra) + $extra;
        }
        $earlier = $this->outbox[$entry['id']] ?? null;
        $this->outbox[$entry['id']] = $entry;
        try {
            $this->saveOutbox();
        } catch (\Throwable $error) {
            // An entry that could not be written is taken out again: nothing was
            // sent for it, and left in memory the next save that worked wrote it
            // as a send in flight, which a restart made unknown and offered to
            // send again. A review of 30 September 2026.
            if ($earlier === null) {
                unset($this->outbox[$entry['id']]);
            } else {
                $this->outbox[$entry['id']] = $earlier;
            }

            throw $error;
        }

        return $entry;
    }

    /**
     * POST an envelope to an inbox with the work its gate asks for, answering a 428 once. The gate was asked for this
     * message and is in $plan, and an inbox that is gone gets nothing and answers 410.
     */
    private function post(string $w, string $envelope, array &$notes, array $plan): array
    {
        $this->posts++;
        try {
            $sent = $this->client->send($w, $envelope, true, null, $plan);
        } catch (\InvalidArgumentException | \LogicException $refused) {
            // Refused here before any byte left: an address that is not one, no
            // keys, or a message over the size. Not a post, so a failure of this
            // kind is never taken for one that may have landed (the second look
            // of 30 September 2026).
            $this->posts--;

            throw $refused;
        }
        $notes = array_values(array_unique(array_merge($notes, $sent['notes'])));
        if (!empty($sent['stopped'])) {
            throw new GateStop((string) ($sent['body']['error'] ?? 'the gate stopped the send'));
        }

        return [$sent['status'], $sent['body']];
    }

    /**
     * Which inbox the message is for: the one whose gate was read for it first.
     *
     * It stays that one through the work, a 428 and every retry, also after a restart, since it is written with the
     * entry. A message whose answer never came would otherwise arrive in the next inbox at the same address. An entry
     * without it is from an older version, or from a service that does not name the thread.
     */
    private function meantFor(string $id, ?string $instance): ?string
    {
        if (!Address::isInstance($this->outbox[$id]['instance'] ?? null)) {
            unset($this->outbox[$id]['instance']);
            if ($instance !== null) {
                $this->outbox[$id]['instance'] = $instance;
            }
        }

        return $this->outbox[$id]['instance'] ?? null;
    }

    /** Send the stored bytes once, and record what the answer allows us to claim. $plan is one the caller made just now. */
    private function deliver(array $entry, ?array $plan = null): array
    {
        $id = $entry['id'];
        // Read before the entry is saved, so what is on the disk says which inbox it is for before it leaves.
        $meant = $this->outbox[$id]['instance'] ?? null;
        $plan ??= $this->client->planNow($entry['w'], Address::isInstance($meant) ? $meant : null);
        $plan['instance'] = $this->meantFor($id, $plan['instance']);
        $this->outbox[$id]['attempts']++;
        $this->outbox[$id]['status'] = 'sending';
        try {
            $this->saveOutbox();
        } catch (\Throwable $error) {
            // Nothing has left this machine, and nothing will: the send stops here
            // with its reason, and the entry says so, as a stop at a gate does. As
            // sending, the next save that worked wrote it as a send in flight, and
            // a restart offered to send it again. Unless an earlier attempt is
            // still open: a stop now settles this decision, not that one.
            $this->outbox[$id]['status'] = ($this->outbox[$id]['ever_open'] ?? false) ? 'unknown' : 'stopped';
            $this->outbox[$id]['error'] = $error->getMessage();
            $this->outbox[$id]['last_at'] = time();

            throw $error;
        }
        $notes = [];
        try {
            [$status, $result] = $this->post($entry['w'], $entry['envelope'], $notes, $plan);
        } catch (GateStop $stop) {
            // Nothing left this machine and nothing will. That is not the same as the
            // service turning bytes away: refused with no answer behind it read as an
            // attempt that left, so forget said already_sending about a message the
            // transport had never been asked to send. Unless an earlier attempt is
            // still open -- a stop now settles this decision, not that one.
            $this->outbox[$id]['status'] = ($this->outbox[$id]['ever_open'] ?? false) ? 'unknown' : 'stopped';
            $this->outbox[$id]['error'] = $stop->getMessage();
            $this->outbox[$id]['last_at'] = time();
            $this->saveOutbox();
            throw $stop;
        } catch (\InvalidArgumentException | \LogicException $refused) {
            // The client refused it before any byte left: a message stored by an
            // older version, over the size an inbox takes. It is settled the way a
            // stop is, or it waited as a send that might have landed and every
            // retry met the same refusal (a health check of 30 September 2026).
            // An earlier attempt left open stays open.
            $this->outbox[$id]['status'] = ($this->outbox[$id]['ever_open'] ?? false) ? 'unknown' : 'stopped';
            $this->outbox[$id]['error'] = $refused->getMessage();
            $this->outbox[$id]['last_at'] = time();
            $this->saveOutbox();
            throw $refused;
        }
        if ($notes !== []) {
            $this->outbox[$id]['gate_notes'] = $notes;
        }
        if (in_array($status, [404, 410], true)) {
            // An inbox that is not there takes its gate with it.
            $this->client->forgetGate($entry['w']);
        }
        $this->outbox[$id]['last_status'] = $status;
        $this->outbox[$id]['last_at'] = time();
        if ($status !== 201) {
            $this->outbox[$id]['error'] = is_array($result) ? ($result['error'] ?? null) : substr((string) $result, 0, 200);
        }

        if ($status === 201) {
            $this->outbox[$id]['status'] = 'delivered';
            $this->outbox[$id]['seq'] = is_array($result) ? ($result['seq'] ?? null) : null;
            // How long the address had left when it took a first answer, on the service's own clock: the contact the
            // answer makes lasts no longer.
            if (($this->outbox[$id]['action_kind'] ?? null) === 'contact_reply' && is_array($result) && is_int($result['expire_at'] ?? null) && is_int($result['at'] ?? null)) {
                $this->outbox[$id]['w_seconds_left'] = max(0, $result['expire_at'] - $result['at']);
            }
        } elseif ($status === 0) {
            // No reply at all. The bytes may be on the other side.
            $this->outbox[$id]['ever_open'] = true;
            $this->outbox[$id]['status'] = 'unknown';
        } elseif (in_array($status, self::SEND_NOT_STORED, true)) {
            // Turned away without being stored. It settles the message unless
            // something earlier was left open: a 410 an hour later says the thread is
            // gone now, not that an attempt which got no answer never landed.
            $this->outbox[$id]['status'] = ($this->outbox[$id]['ever_open'] ?? false) ? 'attempted' : 'refused';
        } else {
            // It answered, and its answer says nothing about whether it stored the
            // message first: a 500 is the service failing, not the service saying no.
            // This wore the status refused, and refused is not one of the statuses
            // outboxPending shows, so the one kind of message that most needs a
            // decision was the one kind that did not appear on the list.
            $this->outbox[$id]['ever_open'] = true;
            $this->outbox[$id]['status'] = 'attempted';
        }
        $this->saveOutbox();
        // After the outcome is saved, and unable to change it.
        // A script that sends once and exits never fetches attention, so the
        // failure rides on the record this send is about. It is this attempt's:
        // a retry whose trace was written does not go on saying that the first
        // attempt's could not be.
        $traceError = $this->traceSafely('sent', fn (): ?string => $this->traceSent($this->outbox[$id], $status, $result));
        unset($this->outbox[$id]['trace_error']);

        if ($traceError !== null) {
            $this->outbox[$id]['trace_error'] = $traceError;
        }

        return [$status, $result];
    }

    // ------------------------------------------------------------- outbox --

    public function outboxPending(): array
    {
        return array_values(array_filter($this->outbox, static fn (array $e): bool => in_array($e['status'], ['working', 'sending'], true) || self::outboxOpen($e)));
    }

    /**
     * The exit code of outbox retry on the command line: 1 when one result in the batch lacks a confirmed delivery, as
     * aamio-python and the Node runtime end it, and 0 for an empty batch. Every result is said either way.
     */
    public static function retryExitCode(array $retried): int
    {
        foreach ($retried as $row) {
            if (!is_array($row) || ($row['status'] ?? null) !== 'delivered') {
                return 1;
            }
        }

        return 0;
    }

    public function outboxRetry(?string $messageId = null): array
    {
        $out = [];
        foreach (array_keys($this->outbox) as $id) {
            $entry = $this->outbox[$id];
            if ($messageId !== null && $id !== $messageId) {
                continue;
            }
            // Worth sending again, which is not the same as unsettled: a rate window
            // is settled and is exactly what a second attempt is for. One the service
            // will refuse again, or has already stored, is not. And the first answer
            // to a poke that never left, which nothing else can send.
            if (!self::outboxRetryable($entry) && !self::firstAnswerUnsent($entry)) {
                continue;
            }
            try {
                [$status] = $this->deliver($entry);
            } catch (GateStop) {
                $status = 0;
            }
            $row = ['id' => $id, 'w' => $entry['w'], 'status' => $this->outbox[$id]['status'], 'http' => $status];
            // A retry run once from a script never fetches attention either.
            if (($this->outbox[$id]['trace_error'] ?? null) !== null) {
                $row['trace_error'] = $this->outbox[$id]['trace_error'];
            }
            // A first answer that left with this retry makes the contact its answer would have made.
            $full = $this->contactAnswered($this->outbox[$id])[1];
            if ($full !== null) {
                $row['contact_note'] = $full;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Drops an entry once its fate no longer matters, and says whether it stopped anything.
     *
     * A send that is already away cannot be recalled. This runtime sends on the calling
     * thread, so the status is the signal: unknown means a post went out and no answer
     * came back. The tool description promised already_sending before this returned it,
     * which told a model to read a field that was not there.
     */
    public function outboxForget(string $messageId): array
    {
        $entry = $this->outbox[$messageId] ?? null;
        $outcome = self::outboxOutcome($entry);
        if (is_array($entry) && is_string($entry['action_key'] ?? null) && $entry['action_key'] !== '') {
            // The first answer to a poke is found as its entry or as the mark it leaves, never as neither: the mark
            // goes in and is written down before the entry goes. A mark that cannot be written forgets nothing. The
            // outbox is written after it, so a stop between the two finds the entry again at the next start, and the
            // same answer with it.
            $action = $entry['action_key'];
            $had = array_key_exists($action, $this->effects);
            $before = $this->effects[$action] ?? null;
            $this->effects[$action] = [
                'action_kind' => $entry['action_kind'] ?? null, 'action_key' => $action, 'post_id' => $entry['post_id'] ?? null, 'message_id' => $entry['id'] ?? $messageId,
                'request_text_sha256' => $entry['request_text_sha256'] ?? null, 'action_fingerprint' => $entry['action_fingerprint'] ?? null,
                'contact_reply_to' => $entry['contact_reply_to'] ?? null, 'contact_reply_expires_at' => $entry['contact_reply_expires_at'] ?? null, 'w' => $entry['w'] ?? null,
                'created_at' => $entry['created_at'] ?? null, 'outcome' => $outcome, 'at' => time(),
            ];
            try {
                $this->saveEffects();
            } catch (\Throwable $error) {
                if ($had) {
                    $this->effects[$action] = $before;
                } else {
                    unset($this->effects[$action]);
                }
                throw $error;
            }
        }
        // A step of a pairing leaves its mark on the pairing the same way, and one whose outcome is open stays.
        $pairNote = is_array($entry) && is_string($entry['pair_id'] ?? null) ? $this->pairForget($entry, $outcome) : null;
        unset($this->outbox[$messageId]);
        $this->saveOutbox();

        $said = [
            'id' => $messageId,
            'forgotten' => $entry !== null,
            'already_sending' => !in_array($outcome, ['never_sent', 'not_found'], true),
            'outcome' => $outcome,
            'note' => self::OUTBOX_NOTES[$outcome === 'refused' && ($entry['last_status'] ?? null) === 410 ? 'gone' : $outcome],
        ];
        if ($pairNote !== null) {
            $said['pair_note'] = $pairNote;
        }

        return $said;
    }

    public const OUTBOX_NOTES = [
        'never_sent' => 'nothing had left this machine for it, and nothing will now',
        'attempted' => 'a send was attempted and its answer does not prove the message is absent, so its outcome stays unknown and nothing here can recall it',
        'delivered' => 'the service had already stored it when this was dropped; dropping the entry does not unsend it',
        'refused' => 'the service answered that it refused this one, so it was not stored, but the attempt did leave this machine',
        // refused with 410. The inbox was gone, and a message for one is not stored, so whether an attempt left is not said.
        'gone' => 'the inbox at that address has closed or expired, so it was not stored, and nothing will be sent now',
        'unknown' => 'a send was already away when this was dropped, so its outcome stays unknown and nothing here can recall it',
        'not_found' => 'this outbox has no message with that id, so nothing was dropped and nothing was sent',
    ];

    /**
     * Which of five things happened to a send, for a caller deciding whether to replace it.
     *
     * Only a stop before the first POST may be called safely unsent. An attempt answered
     * 500 does not prove the message is absent, and a delivered one is certainly not
     * unsent: both were reported as never sent until 20 September.
     */
    /**
     * Whether this message still has something to decide. One place, because two
     * places disagreed: pending listed a message and retry called the same message
     * settled, in the same runtime, in the same second.
     */
    public static function outboxOpen(?array $entry): bool
    {
        return in_array(self::outboxOutcome($entry), ['attempted', 'unknown'], true);
    }

    /**
     * Whether a message that carried a channel's address may be with them, for
     * the words in front of the fix. A refusal says the message is not there,
     * and one that never left is not there either. Anything else that left may
     * have arrived. "Only the message carrying its address did not go" was
     * said of all of them, and of a message that was with them it read as
     * leave to open another channel and invite again (a check of 12 November
     * 2026).
     */
    public static function handoverUnsettled(string $outcome): bool
    {
        return !in_array($outcome, ['refused', 'never_sent'], true);
    }

    /**
     * What comes first in the fix when a channel was opened and the message
     * carrying its address was stopped. $listed is where the caller sees its
     * channels: aamio_channels over the local server, `aamio channel list` on
     * the command line. $outcome is the send's, or null for a stop at the
     * gate, where nothing went.
     */
    public static function handoverStill(?array $opened, ?string $outcome, string $listed): string
    {
        if ($opened === null) {
            return '';
        }
        if ($outcome !== null && self::handoverUnsettled($outcome)) {
            return 'The channel ' . $opened['label'] . ' is open and listed by ' . $listed . ', and the message carrying its address may have arrived: its outcome is not known. '
                . 'Do not open another channel for this: a new attempt is the same message, under the same message_id. ';
        }

        return 'The channel ' . $opened['label'] . ' is open and listed by ' . $listed . ': only the message carrying its address did not go. ';
    }

    /**
     * What the command line prints for a send that failed or a stop at the
     * gate. With a channel that was opened for a message that was then
     * stopped, the channel is in opened and the fix says first that it is
     * open. Only the local server said that: on the command line it was a
     * thread the caller was never told about (a check of 12 November 2026).
     */
    public static function commandLineStop(SendFailed|GateStop $error): array
    {
        $opened = $error->opened === null ? [] : ['opened' => $error->opened];
        if ($error instanceof GateStop) {
            // Nothing was sent, so nobody has the address of a channel opened for it.
            $close = $error->opened === null ? '' : 'Nothing was sent, so nobody has been given its address: close it with `aamio channel close ' . $error->opened['label'] . '`, and open a new one when the inbox\'s conditions can be met. ';

            return $opened + ['error' => $error->getMessage(), 'error_code' => 'gate', 'fix' => self::handoverStill($error->opened, null, '`aamio channel list`') . $close . $error->fix];
        }
        [$retryable, $fix] = self::sendAdvice($error->outcome, $error->status);
        // A channel whose address never left, or was turned away: there is
        // nothing to send again, and an address goes only with a channel.
        if ($error->opened !== null && $error->outcome === 'never_sent') {
            $fix = 'Nothing left this machine, so nobody has been given its address. Close it with `aamio channel close ' . $error->opened['label'] . '`, put right what the error says, and open a new one.';
        } elseif ($error->opened !== null && $error->outcome === 'refused' && !in_array($error->status, self::SEND_TRY_LATER, true)) {
            $fix = 'aamio refused it, so nobody has been given its address. Close it with `aamio channel close ' . $error->opened['label'] . '`, put right what the error says, and open a new one.';
        }

        return $opened
            + ['error' => $error->getMessage(), 'error_code' => 'send_' . $error->outcome, 'outcome' => $error->outcome, 'message_id' => $error->messageId, 'status' => $error->status, 'retryable' => $retryable, 'fix' => self::handoverStill($error->opened, $error->outcome, '`aamio channel list`') . $fix]
            + $error->traceSaid() + $error->archiveSaid();
    }

    /**
     * Whether this is the one first answer to a poke, written down and never sent: no byte of it has left this machine.
     *
     * A message that never left is not sent by a retry, since whoever made it makes it again. The first answer to a
     * poke cannot be made again: the same words give this entry back, and a new one is never sealed for the poke. So
     * when the disk was full as it was about to go, or a gate stopped it, it could never be sent at all, while its own
     * note said that aamio outbox retry sends it. It is the one message a retry sends for the first time, as in
     * aamio-python and the Node runtime.
     */
    public static function firstAnswerUnsent(?array $entry): bool
    {
        return $entry !== null && is_string($entry['action_key'] ?? null) && $entry['action_key'] !== '' && self::outboxOutcome($entry) === 'never_sent';
    }

    /**
     * Whether sending these same bytes again is the right next move. Not the same
     * question as outboxOpen, and retry was asking that one: a rate window is
     * settled -- the service turned the request away without reading the body -- and
     * it is also the one refusal whose advice is do not change the content, wait,
     * send it again. Retry refused to do the thing its own advice asked for.
     */
    public static function outboxRetryable(?array $entry): bool
    {
        if ($entry === null) {
            return false;
        }

        if (self::outboxOpen($entry)) {
            return true;
        }

        return self::outboxOutcome($entry) === 'refused'
            && in_array($entry['last_status'] ?? 0, self::SEND_TRY_LATER, true);
    }

    public static function outboxOutcome(?array $entry): string
    {
        if ($entry === null) {
            return 'not_found';
        }
        $status = $entry['status'] ?? '';
        if (in_array($status, ['delivered', 'unknown'], true)) {
            return $status;
        }
        if ($status === 'attempted') {
            // It left this machine and what came back settles nothing.
            return 'attempted';
        }
        if ($status === 'refused') {
            // Only what the service turned away without storing, and only when nothing
            // earlier was left open. An attempt that got no answer is not undone by any
            // later refusal, and ever_open keeps that; an entry written by an older
            // version has no such field and reads the same as it did.
            if ($entry['ever_open'] ?? false) {
                return 'attempted';
            }

            return in_array($entry['last_status'] ?? 0, self::SEND_NOT_STORED, true) ? 'refused' : 'attempted';
        }

        // This runtime sends on the calling thread and has no post flag, but the same
        // rule holds: a message still working on proof of work has an attempt counted
        // and has sent nothing.
        // A post that happened is history. This runtime sends on the calling thread,
        // so it cannot be caught mid-work, but an entry carried over from a Python
        // home, or a later change here, must not lose it to a rewritten status.
        if (($entry['posting'] ?? false) === true) {
            return 'attempted';
        }
        // working, or stopped: the proof of work never finished, or this machine
        // decided not to send at all. Both mean nothing left. Only stopped fell
        // through to the attempts count below, and attempts counts the call the work
        // runs inside.
        if (in_array($status, ['working', 'stopped'], true)) {
            return 'never_sent';
        }

        return ($entry['attempts'] ?? 0) > 0 ? 'attempted' : 'never_sent';
    }

    /** (retryable, fix) for one send outcome. retryable is about the same stored bytes, never a permission to repeat automatically. */
    public static function sendAdvice(string $outcome, int $status): array
    {
        if ($outcome === 'never_sent') {
            return [false, 'Nothing left this machine for this message, so it was not delivered and will not be: the error says what stopped it. Put that right, then send it as a new message. There is nothing to retry.'];
        }
        if ($outcome === 'unknown') {
            return [null, 'No answer came back, so this message may already have been delivered. Keep its message_id. aamio_pending lists what has no settled outcome on this machine; it does not confirm delivery, and nothing here can, because the address it went to is not yours to read. Do not pass the message_id to aamio_send and do not compose a replacement. An approved retry sends the stored bytes again: aamio_outbox_retry with this id, or aamio outbox retry --id on the command line.'];
        }
        if (in_array($status, self::SEND_TRY_LATER, true)) {
            return [true, sprintf('aamio declined this for now, not because of the message: %d is a rate window or a busy service. Do not change the content. Wait, then send the stored message again through the runtime\'s outbox retry rather than composing a new one.', $status)];
        }
        if ($status === 410 && $outcome === 'refused') {
            return [false, 'The inbox at that address has closed or expired, or was never opened, so the message was not delivered and will not be. Send it as a new message: to the partner by name once they are online, or to a new address from the owner. There is nothing to retry.'];
        }
        if (in_array($status, self::SEND_DETERMINISTIC, true)) {
            return [false, 'aamio refused this and will refuse the same bytes again. Read the error, correct the request, and send the corrected one as a new message.'];
        }

        return [null, sprintf('aamio answered %d, which this client does not classify. It may or may not have stored the message before failing, so treat delivery as unsettled: keep the message_id, read the error, and do not resend blindly.', $status)];
    }

    // ------------------------------------------------------------ effects --

    public function effect(string $key, ?string $fingerprint = null): array
    {
        $record = $this->effects[$key] ?? null;
        if ($record === null) {
            return ['state' => 'new', 'key' => $key];
        }
        if ($fingerprint !== null && !in_array($record['fingerprint'] ?? null, [null, $fingerprint], true)) {
            return ['state' => 'conflict', 'key' => $key, 'stored_fingerprint' => $record['fingerprint'], 'result' => $record['result'] ?? null];
        }

        return ['state' => 'done', 'key' => $key, 'result' => $record['result'] ?? null, 'at' => $record['at'] ?? null];
    }

    public function effectDone(string $key, mixed $result = null, ?string $fingerprint = null): array
    {
        $this->effects[$key] = ['fingerprint' => $fingerprint, 'result' => $result, 'at' => time()];
        $this->saveEffects();

        return ['state' => 'done', 'key' => $key, 'result' => $result];
    }

    // --------------------------------------------------------------- read --

    /** The documented field names, from whatever a sender called them. Returns [body, meta]. */
    public static function canonical(mixed $body): array
    {
        if (!is_array($body)) {
            return [$body, []];
        }
        $postSpellings = array_merge(['post'], self::ANSWER_ALIASES['post']);
        if (!array_intersect_key($body, array_flip($postSpellings))) {
            return [$body, []];
        }
        $renamed = [];
        $conflicts = [];
        foreach (self::ANSWER_ALIASES as $canonical => $spellings) {
            $present = array_values(array_filter($spellings, static fn (string $s): bool => isset($body[$s]) && (is_string($body[$s]) || is_int($body[$s]))));
            if (array_key_exists($canonical, $body)) {
                if (is_string($body[$canonical]) || is_int($body[$canonical])) {
                    foreach ($present as $s) {
                        if ((string) $body[$s] !== (string) $body[$canonical]) {
                            $conflicts[$s] = $body[$s];
                        }
                    }
                }
                continue;
            }
            if ($present !== []) {
                $body[$canonical] = $body[$present[0]];
                $renamed[$present[0]] = $canonical;
                foreach (array_slice($present, 1) as $s) {
                    if ((string) $body[$s] !== (string) $body[$present[0]]) {
                        $conflicts[$s] = $body[$s];
                    }
                }
            }
        }
        $meta = [];
        if ($renamed !== []) {
            $meta['renamed'] = $renamed;
        }
        if ($conflicts !== []) {
            $meta['conflicting_fields'] = $conflicts;
        }

        return [$body, $meta];
    }

    /**
     * A body's data as it was written: JSON's objects stay objects, keys and
     * all. Read as arrays, {"0": "sample"} was handed over as ["sample"] and {}
     * as [], so what a sender wrote was not what the reader got (a check of 13
     * November 2026). The rest of the body is read as arrays, as before.
     */
    private static function dataAsWritten(array $content, string $json): array
    {
        if (array_key_exists('data', $content)) {
            $written = json_decode($json, false);
            if ($written instanceof \stdClass && property_exists($written, 'data')) {
                $content['data'] = Codec::jsonValue($written->data);
            }
        }

        return $content;
    }

    /**
     * A body's JSON as arrays, as [true, value], or [false, null] when it is to
     * be read as text: not JSON, nested deeper than Codec::BODY_MAX_DEPTH, or
     * holding a number that is not finite. 1e999 decoded to INF here, and the
     * read that weighed it threw, so its channel answered "could not be read"
     * for as long as the thread lived, the messages behind it with it; nested
     * 510 deep it passed the decoding and threw in the answer after the cursor
     * had moved past it (a security review of 13 November 2026). As
     * aamio-python and the Node runtime read it.
     */
    private static function bodyJson(string $text): array
    {
        $parsed = json_decode($text, true, Codec::BODY_MAX_DEPTH + 1);
        if (json_last_error() !== JSON_ERROR_NONE || Codec::unfitJson($parsed) !== null) {
            return [false, null];
        }

        return [true, $parsed];
    }

    /** What was said, and separately, what can be trusted about it: [body, meta]. */
    public function open(array $message): array
    {
        $raw = is_string($message['body'] ?? null) ? $message['body'] : '';
        if (empty($message['verified']) || empty($message['from'])) {
            return [['text' => $raw], ['signed' => false, 'encrypted' => false, 'format' => 'unsigned']];
        }
        if (!Keys::isEnvelope($raw)) {
            [$isJson, $parsed] = self::bodyJson($raw);
            if (!$isJson) {
                return [['text' => $raw], ['signed' => true, 'encrypted' => false, 'format' => 'text']];
            }
            if (is_array($parsed) && !array_is_list($parsed)) {
                [$content, $extra] = self::canonical($parsed);

                return [self::dataAsWritten($content, $raw), ['signed' => true, 'encrypted' => false, 'format' => 'json'] + $extra];
            }

            return [['text' => $raw], ['signed' => true, 'encrypted' => false, 'format' => 'json']];
        }
        // Three things, and they used to share one catch: opening the envelope,
        // reading the bytes as text, and the text happening to be JSON. Only the first
        // two say anything about whether the message can be read. `for your eyes`,
        // encrypted and signed, opened correctly and came back as text: null, format:
        // unreadable, with the cursor moved past it -- a message that had arrived
        // intact, reported as one nobody could read, and then dropped.
        //
        // The plain branch above has always handed over text that is not JSON. This is
        // the same message with a lid on it.
        try {
            $plaintext = $this->keys->open((string) $message['from'], $raw);
        } catch (\Throwable $error) {
            return [['text' => null], ['signed' => true, 'encrypted' => true, 'format' => 'unreadable', 'error' => (new \ReflectionClass($error))->getShortName()]];
        }

        // PCRE rather than mbstring: this package has never needed an extension
        // beyond sodium, and the portable PHP the gate runs on has no mbstring.
        // preg_match with the u modifier is false on bytes that are not UTF-8.
        if (preg_match('//u', $plaintext) !== 1) {
            return [['text' => null], ['signed' => true, 'encrypted' => true, 'format' => 'unreadable', 'error' => 'NotUtf8']];
        }

        [$isJson, $parsed] = self::bodyJson($plaintext);

        if (!$isJson) {
            return [['text' => $plaintext], ['signed' => true, 'encrypted' => true, 'format' => 'text']];
        }
        if (is_array($parsed) && !array_is_list($parsed)) {
            [$content, $extra] = self::canonical($parsed);

            return [self::dataAsWritten($content, $plaintext), ['signed' => true, 'encrypted' => true, 'format' => 'json'] + $extra];
        }

        return [['text' => $parsed], ['signed' => true, 'encrypted' => true, 'format' => 'json']];
    }

    /**
     * Decode one checked message. Failure never grants it sender authority. Public for a program that reads a channel
     * with a cursor of its own and takes its own messages from it, as aamio-files does: what read gives for a message,
     * from the message the client's read checked. The same as aamio-python's _read_entry and npm aamio's readEntry.
     */
    public function readEntry(Channel $channel, array $message): array
    {
        try {
            $from = $message['from'] ?? null;
            $known = $this->nameForKey($from);
            [$body, $meta] = $this->open($message);
            $digest = $message['sha256'] ?? null;
            $replay = $channel->replayState(is_string($digest) ? $digest : null, ($message['verified'] ?? false) === true && is_string($from) ? $from : null);
            return ['channel' => $channel->label, 'w' => $channel->w, 'seq' => $message['seq'], 'at' => $message['at'], 'verified' => $message['verified'], 'from_key' => $from, 'known_contact' => $known !== null, 'sender' => $known ?? ($from ? 'unknown key' : 'unsigned'), 'sha256' => $digest, 'replay' => $replay === true, 'body' => $body, 'unverified_because' => $message['unverified_because'] ?? null] + $meta + ($replay === null ? ['replay_unknown' => true] : []);
        } catch (\Throwable $error) {
            $why = 'the message could not be checked here: ' . (new \ReflectionClass($error))->getShortName();
            return ['channel' => $channel->label, 'w' => $channel->w, 'seq' => $message['seq'], 'at' => $message['at'], 'verified' => false, 'from_key' => null, 'known_contact' => false, 'sender' => 'unsigned', 'sha256' => null, 'replay' => false, 'body' => ['text' => $message['body'] ?? null], 'signed' => false, 'encrypted' => false, 'format' => 'unreadable', 'error' => $why, 'unverified_because' => $why];
        }
    }

    /** One read of a channel from its cursor: [state, entries], state ok | expired | error. */
    /**
     * Reads one channel. With a limit, at most that many messages are handed over.
     *
     * The cursor then stops at the last message this call dealt with, and what
     * the service returned beyond it is fetched again by the next poll. It used
     * to be the caller that cut the list, after the cursor had moved past
     * everything: the messages over the limit were gone for good.
     *
     * A read that throws leaves nothing of itself in memory: the cursor, the
     * thread it was on, the hashes, what board replies keep and the bindings
     * are as they were, and the messages wait at the service for the next
     * read, which hands them over. One that threw halfway through its messages
     * kept the hashes of the ones it had taken, the next channel's save wrote
     * them down, and the next read handed those messages over marked replay,
     * never having handed them over at all (the release check of 13 November
     * 2026).
     *
     * A read that holds this one, and the reads within it, are one read for
     * the archive: see outerRead().
     */
    public function poll(Channel $channel, int $wait = 0, ?int $limit = null, ?int $maxBytes = null): array
    {
        return $this->outerRead(fn (): array => $this->pollHeld($channel, $wait, $limit, $maxBytes));
    }

    /** One poll, inside the read it belongs to. */
    private function pollHeld(Channel $channel, int $wait, ?int $limit, ?int $maxBytes): array
    {
        $before = [$channel->after, $channel->createdAt, $channel->expireAt, $channel->instance, $channel->gone, $channel->seen, $channel->seenFrom, count($channel->received), $this->peers];
        try {
            return $this->pollChannel($channel, $wait, $limit, $maxBytes);
        } catch (\Throwable $error) {
            [$channel->after, $channel->createdAt, $channel->expireAt, $channel->instance, $channel->gone, $channel->seen, $channel->seenFrom] = $before;
            $channel->received = array_slice($channel->received, 0, $before[7]);
            $this->peers = $before[8];

            throw $error;
        }
    }

    /** One read of one channel, as poll describes it: [state, entries]. */
    private function pollChannel(Channel $channel, int $wait, ?int $limit, ?int $maxBytes): array
    {
        $channel->leftWaiting = 0;
        $channel->moreAtService = false;
        $channel->moreAtLimit = false;
        $channel->stoppedAtBudget = false;
        // A muted inbox is read like any other, until it expires: each message
        // is judged against the address book below, and what a removed key
        // writes there is not handed over, whoever calls.
        // The channel's own allowlist goes with the read: the client checks
        // every message itself and keeps out what the list does not allow.
        // The limit goes with it too, so the service sends what was asked for
        // rather than everything, to be trimmed here after it arrived.
        $read = $this->client->read($channel->w, $channel->readKey, $channel->after, $wait, $channel->allow, $limit, $maxBytes);
        if ($read['status'] === 410) {
            $this->note($channel, 'expired', 'the thread at this address has expired, so anything written to it before now is gone and nothing more will arrive here');

            return ['expired', []];
        }
        if ($read['status'] !== 200) {
            $this->note($channel, 'unread', 'the service answered ' . $read['status'] . ', so this channel was not read and there may be messages waiting');

            return ['error', []];
        }
        // Three answers that used to read as a quiet inbox. No thread at the
        // address: never written to, swept after expiry, or taken by a
        // restart. A reset: the cursor was past everything the thread holds, so
        // the service read from the start. And a created_at that is not the one
        // this channel knew: a new thread at the same address whose count has
        // already passed the old cursor, which the service cannot flag, since
        // it does not know what this channel has seen. In all three the old
        // cursor and the old hashes belong to another thread.
        // Not $body: the loop below decodes each message into $body, and a
        // read of next after it got the last message's body instead.
        if (!is_array($read['body'] ?? null) || !is_array($read['body']['messages'] ?? null)) {
            $this->note($channel, 'unread', 'the service returned a malformed read answer; this channel was not read');
            return ['error', []];
        }
        $answer = $read['body'];
        if (($answer['exists'] ?? null) === false) {
            $this->threadGone($channel);

            return ['gone', []];
        }
        $channel->gone = false;
        $channel->heard = hrtime(true) / 1e9;
        $created = isset($answer['created_at']) ? (int) $answer['created_at'] : null;
        $expires = is_int($answer['expire_at'] ?? null) ? $answer['expire_at'] : null;
        $reset = $answer['reset'] ?? null;
        // A thread is known by when it was opened and when it expires. One that a
        // write opened after the service restarted has the service's own
        // lifetime, so it is told apart even when it was opened in the same second.
        $instance = is_string($answer['instance'] ?? null) ? $answer['instance'] : null;
        // The instance the service names the thread by decides where there is
        // one; when and how long it was opened for, where there is none.
        $known = $channel->instance !== null && $instance !== null;
        $another = $known
            ? $instance !== $channel->instance
            : $channel->createdAt !== null && (($created !== null && $created !== $channel->createdAt) || ($expires !== null && $expires !== $channel->expireAt));
        if ($another && !$reset) {
            $this->note($channel, 'restarted', $known
                ? 'the thread at this address is a new one, instance ' . $instance . ' where this channel knew instance ' . $channel->instance . ', so it is read again from the start'
                : 'the thread at this address is a new one, opened at ' . $created . ' and expiring at ' . $expires . ', where this channel knew one opened at ' . $channel->createdAt . ' and expiring at ' . $channel->expireAt . ', so it is read again from the start');
            $channel->forgetThread();

            return $this->poll($channel, 0, $limit, $maxBytes);
        }
        // A cursor kept by a client that did not keep the thread's instance,
        // this one before 10 November 2026 among them, cannot be checked against
        // it: a thread opened again at this address in the same second, with the
        // same lifetime and list, looks the same in every other field, and its
        // first messages were passed over without a word (a review of 10
        // November 2026). So the thread is read again from the start, once, and
        // all of it is handed over: what this channel handed over before comes
        // again marked replay, as after a restart. Nothing is passed over by its
        // hash, which is the hash of the text alone: another sender's message
        // with the same text has it too (the same review).
        if (!$another && !$reset && $channel->after > 0 && $channel->instance === null && $instance !== null) {
            $this->note($channel, 'reread', 'this channel\'s cursor, ' . $channel->after . ', was kept by a client that did not keep the thread\'s instance, so it cannot be told whether the thread here is the one that cursor was kept on. It is read again from the start this once: what this channel handed over before comes again, marked replay, or replay_unknown where an earlier version kept it without who sent it, and nothing is passed over.');
            $channel->after = 0;

            return $this->poll($channel, 0, $limit, $maxBytes);
        }
        if ($reset) {
            $this->note($channel, 'restarted', (is_array($reset) && is_string($reset['what'] ?? null)) ? $reset['what'] : 'the service read this thread from the start');
            $channel->observed = [];
        }
        // The channel follows the thread that is there, all of it at once: one
        // taken up after its cursor was forgotten, or read from the start by the
        // service after a restart, may expire at another time than the one
        // opened. A channel that took the new instance and kept the old expiry
        // chose an inbox that had expired, and one that expired later was given
        // up early (a review of 10 November 2026). The list this channel was
        // opened with is its own, and stays.
        if (($channel->createdAt === null || $another || $reset) && $expires !== null) {
            $channel->expireAt = $expires;
        }
        $channel->createdAt = $created;
        if ($instance !== null) {
            $channel->instance = $instance;
        }

        // What the budget kept out. The service answers a byte budget honestly:
        // whole messages only, because a signed message cut in half does not
        // verify. So a thread holding one message larger than the budget answers
        // with no messages and too_large naming it -- and that read as an empty
        // inbox for as long as nothing here looked at the field.
        $tooLarge = $answer['too_large'] ?? null;

        if (is_array($tooLarge)) {
            // The advice is this runtime's own. The service's speaks of the
            // header this read sent and of stepping past the message with after,
            // and whoever reads this note set max_bytes and holds no cursor.
            $this->note(
                $channel,
                'too_large',
                'message ' . ($tooLarge['seq'] ?? '?') . ' on this channel is ' . ($tooLarge['bytes'] ?? '?') . ' bytes and does not fit the byte budget this read asked for, so it was not sent. It is still there, what was written after it waits behind it, and every read at this budget will leave it. Read again with a larger budget to take it: max_bytes, or --max-bytes on the command line.',
                isset($tooLarge['seq']) ? [(int) $tooLarge['seq']] : null
            );
        }

        // And what it held back that does fit: more messages after the ones
        // sent. The service says more both when the count this read asked for
        // was reached and when the byte budget was, and the note says which: a
        // read for one message blamed a budget nobody had set (a review of 10
        // November 2026). Every row the service sent is observed or cut below.
        if (($answer['more'] ?? null) === true) {
            $channel->moreAtService = true;
            $channel->moreAtLimit = $limit !== null && count((array) ($read['observed'] ?? [])) >= $limit;
        }
        // Where this poll stops, when the limit is reached before the end of
        // what the service returned: the seq of the last message handed over.
        // Whatever lies beyond it, handed over or kept out, has not been dealt
        // with: it is not observed, not noted and not passed by the cursor,
        // and the next poll fetches it again.
        $handed = array_values((array) ($read['body']['messages'] ?? []));
        $keptOut = array_values((array) ($read['kept_out'] ?? []));
        $stopAt = null;
        if ($limit !== null && count($handed) > max(0, $limit)) {
            $stopAt = $limit > 0 ? (int) ($handed[$limit - 1]['seq'] ?? 0) : -1;
            $within = static fn (array $item): bool => (int) ($item['seq'] ?? 0) <= $stopAt;
            $channel->leftWaiting = count($handed) + count($keptOut);
            $handed = array_values(array_filter($handed, $within));
            $keptOut = array_values(array_filter($keptOut, $within));
            $channel->leftWaiting -= count($handed) + count($keptOut);
            $read['observed'] = array_values(array_filter((array) ($read['observed'] ?? []), $within));
        }
        // The budget is kept here as well, for what is handed over, measured as
        // it is handed over: the service counts its own form of each message,
        // and a read of 512 bytes handed over 712 (a review of 10 November 2026).
        // Each message is weighed when the ones before it have been taken, their
        // shares saved or not, their addresses bound and their hashes remembered,
        // so it is weighed against what this read has done rather than against a
        // plan. Planned ahead, a share was weighed as held under a name whose save
        // then failed, and came under a longer one: 2164 bytes through a budget of
        // 2124 (a review of the same evening). A message that does not fit is not
        // taken at all: nothing is shared, bound, remembered or observed for it,
        // and the cursor stays before it.
        $oversized = null;
        $used = 0;
        $budgetAt = null;
        // Whether this read stopped before a message whose contact or pairing could not be written down, and the last
        // message it dealt with before that one.
        $heldBack = false;
        $heldAt = null;
        $entries = [];
        // Messages signed by a key that has left the address book, on an inbox
        // that named it: passed by like the ones the list keeps out, and said.
        $withheld = [];
        // The last message this read dealt with, handed over or passed by.
        $dealtWith = null;
        // The outer read tidied before it began, and nothing tidies until it
        // returns: what it says of the archive is so as it returns. Tidied
        // here, channel by channel, a ceiling under one row took the first
        // channel's row when the hour passed before the second (the fifth
        // release check of 14 November 2026).
        foreach ($handed as $message) {
            $entry = $this->readEntry($channel, $message);
            if (($entry['verified'] ?? false) === true && $this->leftTheBook($channel, is_string($entry['from_key'] ?? null) ? $entry['from_key'] : null)) {
                $withheld[] = (int) $entry['seq'];
                $dealtWith = (int) $entry['seq'];
                continue;
            }
            if ($maxBytes !== null) {
                $weight = $this->weightAsHandedOver($channel, $message);
                if ($entries !== [] && $used + $weight > $maxBytes) {
                    $budgetAt = $dealtWith ?? (int) $entries[count($entries) - 1]['seq'];
                    break;
                }
                // Alone and still over the budget: it has come, so it is handed
                // over on its own rather than kept back for ever.
                if ($entries === [] && $weight > $maxBytes) {
                    $oversized = [(int) ($message['seq'] ?? 0), $weight];
                }
                $used += $weight;
            }
            $lookedLast = $dealtWith;
            $dealtWith = (int) $entry['seq'];
            $from = $entry['from_key'];
            $body = $entry['body'];
            // Before the message is kept, archived or shown: a scope key in it
            // goes to scopes.json or nowhere, never to the reader.
            $this->takeScopeShare($entry);
            // A verified message that carries an address binds the sender's key
            // to it: reply_to, as always, and channel, which a handoff carries.
            // A handoff used to leave the new address without a key, so the
            // first send to it failed with no key known for the address. And
            // an address another key already holds is not rebound by a claim.
            if (is_array($body) && $entry['verified'] === true && $from) {
                foreach (['reply_to', 'channel'] as $field) {
                    $this->bindClaimedAddress($channel, $entry, $field, $body[$field] ?? null, $from);
                }
                if (!$this->contactSafely($channel, $entry, $from)) {
                    // Not taken, not remembered and not handed over: the cursor stays before it, as before a row the
                    // budget would not hold, and the next read takes it again.
                    $heldBack = true;
                    $heldAt = $lookedLast;
                    if ($oversized !== null && $oversized[0] === (int) $entry['seq']) {
                        $oversized = null;
                    }
                    break;
                }
            }
            if (is_string($entry['sha256'])) { $channel->remember($entry['sha256'], $entry['verified'] === true && is_string($entry['from_key']) ? $entry['from_key'] : null); }
            // And the trace: what came from this key, and what it says it read of
            // ours. Verified only, since an unsigned message can claim to be from
            // anyone and to have read anything. Whatever goes wrong in the trace
            // costs the trace, never this batch, and is said in attention, not on
            // the message: a message has to be the size it was weighed at, and an
            // error added after the weighing let 1036 bytes through a budget of
            // 768 (a review of 10 November 2026).
            if ($entry['verified'] === true && $from) {
                $this->traceSafely('received', fn (): ?string => $this->traceReceived($channel->label, $channel->w, $entry));
            }
            // Received, readable, archived and handled are four different things.
            try {
                // With the thread's instance: a thread opened again at the same
                // address in the same second gives a message the same seq and the
                // same time as one of the old thread, and board replies had
                // nothing else to tell the two by (a review of 11 November 2026).
                // One row a delivery: one this process wrote at a read that did
                // not get as far as its cursor, or an earlier process wrote and
                // stopped before it, is used again when it holds the same
                // message, and was written down a second time (the release check
                // of 14 November 2026). A row without the thread's instance,
                // from a version before it was kept, could be another delivery,
                // so both are kept.
                $delivery = is_string($channel->instance) ? Codec::json([$channel->w, $channel->instance, (int) $entry['seq']]) : null;
                // The file first: one that is another now, or shorter, makes
                // this process forget what it wrote to it, and that is looked
                // for in it again (the third release check of 14 November 2026).
                $before = $delivery !== null && $this->archiveEnabled && !$this->homeReleased ? $this->archivedBefore($channel->label) : [];
                $already = $delivery !== null && isset($this->writtenDown[$delivery]);
                if (!$already && $delivery !== null && $this->archiveEnabled && !$this->homeReleased) {
                    $earlier = $before[$delivery] ?? null;
                    $already = $earlier !== null && $earlier === ($entry['sha256'] ?? null);
                    if ($already) {
                        $this->writtenDown[$delivery] = Storage::archiveName($channel->label);
                        $this->rowsReused[$delivery] = ($this->rowsReused[$delivery] ?? 0) + 1;
                    }
                }
                if ($already) {
                    $entry['archived'] = true;
                } else {
                    $row = $entry + ['kind' => 'received'];
                    if (is_string($channel->instance)) {
                        $row['instance'] = $channel->instance;
                    }
                    $wrote = $this->archive($channel->label, $row);
                    $entry['archived'] = $wrote;

                    if (!$wrote) {
                        // Nothing went wrong and nothing was written: this folder keeps
                        // nothing decrypted. Said, so the caller does not go looking.
                        $entry['archive_off'] = true;
                    } elseif ($delivery !== null) {
                        $this->writtenDown[$delivery] = Storage::archiveName($channel->label);
                    }
                }
            } catch (\Throwable $error) {
                // Said in attention, not on the message: a message has to be the
                // size it was weighed at, and an error of any length added after
                // the weighing let 1070 bytes through a budget of 776 (a review of
                // 10 November 2026). false is the longer of the two marks, and the
                // one the budget counts.
                $entry['archived'] = false;
                $this->note($channel, 'archive_failed', 'message ' . $entry['seq'] . ' was handed over and could not be written to the archive: ' . $error->getMessage() . '. The archive does not have it.', [(int) $entry['seq']]);
            }
            // The copy board replies keep, with the archive's mark and the
            // thread's instance, which the message handed over does not carry:
            // one delivery is known by its address, instance and seq in memory
            // as it is in the archive (a check of 11 November 2026).
            $channel->received[] = $entry + (is_string($channel->instance) ? ['instance' => $channel->instance] : []);
            $entries[] = $entry;
        }
        // Messages whose bytes this channel handed over before, which an earlier
        // version recorded without who sent them: whether each is a copy cannot
        // be told, and it is said rather than guessed.
        $unknown = array_values(array_map(static fn (array $entry): int => (int) $entry['seq'], array_filter($entries, static fn (array $entry): bool => ($entry['replay_unknown'] ?? false) === true)));
        if ($unknown !== []) {
            $this->note($channel, 'replay_unknown', 'these carry the bytes of a message this channel handed over before, which an earlier version recorded without who sent it, so whether each is a copy cannot be told: each comes with replay false and replay_unknown true.', $unknown);
        }
        if ($heldBack) {
            $within = static fn (array $item): bool => (int) ($item['seq'] ?? 0) <= ($heldAt ?? 0);
            $keptOut = array_values(array_filter($keptOut, $within));
            $read['observed'] = array_values(array_filter((array) ($read['observed'] ?? []), $within));
            $stopAt = $heldAt ?? -1;
        } elseif ($budgetAt !== null) {
            $within = static fn (array $item): bool => (int) ($item['seq'] ?? 0) <= $budgetAt;
            $keptOut = array_values(array_filter($keptOut, $within));
            $read['observed'] = array_values(array_filter((array) ($read['observed'] ?? []), $within));
            $stopAt = $budgetAt;
            $channel->stoppedAtBudget = true;
        }
        if ($oversized !== null) {
            $this->note($channel, 'over_budget', 'message ' . $oversized[0] . ' on this channel is ' . $oversized[1] . ' bytes as handed over here, larger than the whole byte budget of ' . $maxBytes . ' this read asked for. It had already come, so it is handed over on its own rather than kept back for ever, and this read is over its budget on purpose.');
        }
        // The rows belong to the thread they were read on. After the service
        // restarted, a receipt of the new thread at the same address was
        // compared with rows of the old one (a review of 10 November 2026).
        if (($read['observed'] ?? []) !== [] && [$channel->observedCreatedAt, $channel->observedExpireAt, $channel->observedInstance] !== [$channel->createdAt, $channel->expireAt, $channel->instance]) {
            $channel->observed = [];
            $channel->observedCreatedAt = $channel->createdAt;
            $channel->observedExpireAt = $channel->expireAt;
            $channel->observedInstance = $channel->instance;
        }
        foreach ($read['observed'] ?? [] as $observed) {
            $channel->observed[$observed['seq']] = $observed;
            if ($observed['unverified_because'] !== null && $observed['service_verified']) {
                $disposition = $observed['kept_out'] ? 'kept out by this channel\'s list' : 'handed over as unverified';
                $this->note($channel, 'unverified', 'message ' . $observed['seq'] . ' was called verified by the service and does not check out here: ' . $observed['unverified_because'] . '. It is ' . $disposition . '. This can indicate a faulty service or an operator that lies.', [$observed['seq']]);
            }
        }
        // The cursor moves once, to where this read leaves it, and is written
        // down once, with the hashes, before the caller sees a message. Two
        // writes in one read let attention say the cursor stayed at 0 when the
        // second had written 1 (a check of 11 November 2026). It moves past
        // messages the list kept out as well, or the same messages are read and
        // kept out on every call.
        //
        // After a reset the service's next is the cursor, and it is lower than
        // the one this channel held. Keeping the higher of the two would ask
        // past the new thread on every call and hand the same messages over
        // each time. A poll that stopped at its limit is the exception: the
        // service's next covers messages this call never looked at, so the
        // cursor is the last one it did look at.
        $to = $channel->after;
        $moved = $entries !== [] || $keptOut !== [] || $withheld !== [];
        if ($entries !== []) {
            $to = max($to, (int) end($entries)['seq']);
        }
        $seqs = array_map('intval', array_column($keptOut, 'seq'));
        if ($seqs !== []) {
            $to = max($to, max($seqs));
        }
        // Past the messages of a key that has left the book as well, or they
        // are passed by again on every read.
        if ($withheld !== []) {
            $to = max($to, max($withheld));
        }
        if ($stopAt !== null) {
            if ($stopAt > 0) {
                $to = $stopAt;
                $moved = true;
            }
        } elseif (is_int($answer['next'] ?? null)) {
            $to = $answer['next'];
            $moved = true;
        }
        if ($moved) {
            $this->saveCursor($channel, $to);
        }
        if ($keptOut !== []) {
            // Said, since a message that does not arrive has to be told from
            // one that was never sent.
            $openedFor = in_array('*', $channel->allow, true) ? 'any key, signed only' : count($channel->allow) . ' named key(s)';
            $this->note($channel, 'kept_out', 'This channel was opened for ' . $openedFor . ', and these messages did not satisfy its list as checked here. They are not handed over and not archived.', $seqs);
        }
        if ($withheld !== []) {
            // Said as well: what the removed key writes is passed by, never dropped in silence.
            $this->note($channel, 'removed_key', 'These messages are signed by a key that is no longer in the address book, on an inbox that was given to it. They are not handed over and not archived. Add the key as a partner again to take what it writes from then on.', $withheld);
        }

        return ['ok', $entries];
    }

    /**
     * Moves the cursor and writes it down with the hashes, and says so when the
     * writing fails. The save used to throw out of poll after the messages had
     * been taken: read() called the channel unread and handed none of them
     * over, while the cursor in memory had moved past them, so a process that
     * went on reading never handed them over at all, and what had been said of
     * them, replay_unknown among it, was said of messages nobody got (found
     * while the review of 11 November 2026 was answered). Now what arrived is
     * handed over, the cursor stays where state.json has it, and the next read
     * hands the same messages over again, marked replay while this process
     * runs: a message twice is a nuisance, a message never is a loss. As in
     * aamio-python.
     */
    private function saveCursor(Channel $channel, int $to): void
    {
        $was = $channel->after;
        $channel->after = $to;
        try {
            $this->saveState();
        } catch (\Throwable $error) {
            $channel->after = $was;
            $this->note($channel, 'unsaved', 'this machine could not write down what it had read: ' . $error->getMessage() . '. The cursor stays at ' . $was . '. Nothing was lost: what arrived was handed over, and anything whose place was not written down arrives again, marked as a replay while this process runs. Free some room or fix the permissions on the home folder, and check aamio doctor.');

            return;
        }
        // What the cursor is now past is never read again here.
        foreach (array_keys($this->writtenDown) as $delivery) {
            $held = json_decode((string) $delivery, true);
            if (is_array($held) && ($held[0] ?? null) === $channel->w && (int) ($held[2] ?? 0) <= $to) {
                unset($this->writtenDown[$delivery]);
            }
        }
    }

    /**
     * The bytes of a message as this read would hand it over, worked out on a
     * copy and keeping nothing, when the messages before it in the answer have
     * been taken: the scope share in it at the longer of the forms it can take,
     * a replay, the binding conflicts it would carry, and the archive's mark.
     * Compact JSON in UTF-8, as the message goes out.
     */
    private function weightAsHandedOver(Channel $channel, array $message): int
    {
        $entry = $this->readEntry($channel, $message);
        $this->takeScopeShare($entry, true, true);
        $from = $entry['from_key'] ?? null;
        if (is_array($entry['body'] ?? null) && ($entry['verified'] ?? false) === true && is_string($from) && $from !== '') {
            foreach (['reply_to', 'channel'] as $field) {
                $address = $entry['body'][$field] ?? null;
                if (!is_string($address) || !Address::isW($address)) {
                    continue;
                }
                $bound = $this->peers[$address] ?? null;
                if ($bound !== null && $bound !== $from) {
                    $entry['binding_conflicts'][] = ['field' => $field, 'address' => $address, 'claimed_by' => $from, 'bound_to' => $bound];
                }
            }
        }
        // A step of a pairing is handed over as the view a read puts in its place, or as it came, where no view is put
        // in: from a key that is not verified, or when taking it failed. It is weighed at the larger of the two (a
        // review of 12 December 2026).
        if (is_array($entry['body'] ?? null) && is_array($entry['body']['data'] ?? null) && array_key_exists('aamio_pair', $entry['body']['data'])) {
            $most = $this->pairViewMost($entry['body']['data']['aamio_pair']);
            if (strlen(Codec::json($most)) > strlen(Codec::json($entry['body']['data']['aamio_pair']))) {
                $entry['body']['data']['aamio_pair'] = $most;
            }
        }
        // The archive's mark is weighed at its longer value, false: a write that
        // fails turns true into false after the weighing, and a budget must hold
        // for what is handed over. One written is a byte under.
        $entry['archived'] = false;
        if (!($this->archiveEnabled && !$this->homeReleased)) {
            $entry['archive_off'] = true;
        }

        return strlen(Codec::json($entry));
    }

    /**
     * The address a post on the board names, bound to the key that signed the
     * post, once. The conflict when another key has it, or null.
     *
     * The board checks that a post is signed, and that its key may write to the
     * address where that inbox has a list of keys. For an inbox open to any key
     * it cannot, so a post naming somebody else's address says only that its
     * writer wrote it. Until 0.4.16 the last post read won: a stranger's post
     * naming a partner's inbox replaced that partner's key, and the next
     * message sent to the address was sealed to the stranger, so the partner
     * could not read it and it looked delivered. The rule is the one for a
     * message now, and the one the Node client has had: the first is learned,
     * the same key again changes nothing, and another key leaves the binding
     * as it is and is said.
     *
     * @return array{field: string, address: string, claimed_by: string, bound_to: string}|null
     */
    private function bindPosted(mixed $address, mixed $key): ?array
    {
        if (!is_string($address) || !Address::isW($address) || !is_string($key) || !Codec::isKey($key)) {
            return null;
        }
        $bound = $this->peers[$address] ??= $key;

        return $bound === $key ? null : ['field' => 'w', 'address' => $address, 'claimed_by' => $key, 'bound_to' => $bound];
    }

    /**
     * Beside an answer that went to an address another key has here.
     *
     * It went as the post asked, sealed to the key that signed it. Refusing it
     * would let anybody stop a real post from being answered, with a post of
     * their own that names the same address and is read first.
     *
     * @param array<string, mixed> $answer
     * @param array{field: string, address: string, claimed_by: string, bound_to: string}|null $conflict
     */
    private function sayConflict(array &$answer, ?array $conflict): void
    {
        if ($conflict === null) {
            return;
        }
        $name = $this->nameForKey($conflict['bound_to']);
        $answer['binding_conflicts'] = [$conflict];
        $answer['warning'] = 'The address ' . $conflict['address'] . ' belongs to ' . ($name !== null ? 'your partner ' . $name : 'the key ' . $conflict['bound_to']) . ' here, and what you answered is signed by another key. A signature proves who wrote it, not who holds the address it names, so this answer may have reached somebody who cannot open it. Messages to that address go on being sealed to ' . ($name ?? 'that key') . '.' . ($name !== null ? ' To write to ' . $name . ', send to them by name.' : '');
    }

    /** Something a caller has to hear about, even though the read returned no messages. */
    /**
     * A verified message that names an address binds its signer's key to it,
     * once. The signature proves who made the claim, not that the claimant
     * holds an address another key is already bound to: on 21 September 2026
     * a stranger's signed message naming a partner's address in channel
     * replaced that partner's key, and the next send there was sealed to the
     * stranger. A first claim is learned, the same key again changes nothing,
     * and a different key is a conflict: the binding stays, the message still
     * arrives, and the conflict is on the entry and in attention. Whoever
     * holds the address reaches this side through the partner list or a fresh
     * handoff, not by claiming.
     */
    private function bindClaimedAddress(Channel $channel, array &$entry, string $field, mixed $address, string $key): void
    {
        if (!is_string($address) || !Address::isW($address)) {
            return;
        }
        $bound = $this->peers[$address] ?? null;
        if ($bound === null) {
            $this->peers[$address] = $key;

            return;
        }
        if ($bound === $key) {
            return;
        }
        $entry['binding_conflicts'][] = ['field' => $field, 'address' => $address, 'claimed_by' => $key, 'bound_to' => $bound];
        $this->note($channel, 'binding_conflict', 'message ' . $entry['seq'] . ' names ' . $address . ' as ' . $field . ', signed by ' . ($this->nameForKey($key) ?? $key) . ', and that address is already bound to ' . ($this->nameForKey($bound) ?? $bound) . '. The binding is kept: a signature proves who made the claim, not who holds the address. Reach the claimant through the partner list or a fresh handoff.', [(int) $entry['seq']]);
    }

    // ------------------------------------------------------------- trace --
    //
    // A conversation that goes wrong is hard to take apart from one side. On 25
    // September 2026 a participant answered, more than once, that the text of our
    // messages was missing, while the send log said non-empty and delivered. Both
    // can be true: every message this runtime sends is sealed to the key it goes
    // to, and a reader without that key sees an envelope and no text. So each
    // message now says, inside the sealed body, which message it answers (re) and
    // the last one this side read and opened from the other (seen), and trace()
    // lays the two sides next to each other as hashes: the sha256 the service
    // stored, byte for byte, is the one the other side read, or it is not. The
    // same as aamio-python.
    //
    // Each field is a claim about the one message it names. The review of the
    // same evening found the first version saying more than it knew: one seen
    // marked every earlier send as read, a side channel nobody had opened
    // included (R1); a message that arrived and could not be opened moved seen
    // all the same, and so did an old one sent again (R2); and a trace file of
    // the wrong shape turned a delivered send into an error, which invites the
    // same message twice (R3).

    public const TRACE_KEEP = 50;
    public const TRACE_KEYS = 100;

    /** What a row of the trace may hold, and of what type. */
    private const TRACE_SENT_FIELDS = ['message_id' => 'string', 'at' => 'int', 'w' => 'string', 'status' => 'int', 'outcome' => 'string', 'seq' => 'int', 'sha256' => 'hash', 'sealed' => 'bool', 'bytes' => 'int', 'fields' => 'list', 'text_chars' => 'int', 're' => 'hash', 'seen' => 'hash', 'via' => 'string'];
    private const TRACE_RECEIVED_FIELDS = ['at' => 'int', 'channel' => 'string', 'w' => 'string', 'seq' => 'int', 'sha256' => 'hash', 'encrypted' => 'bool', 'format' => 'string', 'error' => 'string', 'fields' => 'list', 'text_chars' => 'int', 're' => 'hash', 'seen' => 'hash'];
    private const TRACE_READ_FIELDS = ['sha256' => 'hash', 'seq' => 'int', 'w' => 'string', 'at' => 'int'];

    /** The sha256 of a message as the service gives it: 64 lowercase hex characters. */
    public static function isMessageHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
    }

    /** What a message was made of, for the trace, without what it said. */
    private static function messageShape(array $body, string $envelope): array
    {
        $fields = array_keys($body);
        sort($fields);
        $shape = ['bytes' => strlen($envelope), 'fields' => $fields, 'text_chars' => is_string($body['text'] ?? null) ? (int) preg_match_all('/./us', $body['text']) : null];
        foreach (['re', 'seen'] as $field) {
            if (self::isMessageHash($body[$field] ?? null)) {
                $shape[$field] = $body[$field];
            }
        }

        return $shape;
    }

    /**
     * How many field names a row keeps, and how long a name may be, in
     * characters. The names of a message that arrived are its sender's to
     * choose: one message of the largest size can carry thousands of them,
     * fifty such from one key were megabytes in a file that is written again
     * at every read, and a board inbox takes any signed key (found while the
     * Node runtime's trace was built, 12 November 2026). The fields the three
     * runtimes write are a handful of short names, so what is cut is only what
     * was made to be long.
     */
    private const TRACE_FIELDS = 32;
    private const TRACE_FIELD_CHARS = 64;

    private static function traceValue(string $kind, mixed $value): mixed
    {
        if ($kind === 'list') {
            if (!is_array($value) || !array_is_list($value)) {
                return null;
            }
            $short = static function (mixed $item): bool {
                if (!is_string($item)) {
                    return false;
                }
                if (strlen($item) <= self::TRACE_FIELD_CHARS) {
                    return true;
                }
                // Longer in bytes: counted in characters, as the other two runtimes count.
                $chars = preg_match_all('/./us', $item);

                return $chars !== false && $chars <= self::TRACE_FIELD_CHARS;
            };
            $strings = array_values(array_filter($value, $short));
            sort($strings, SORT_STRING);

            return array_slice($strings, 0, self::TRACE_FIELDS);
        }

        return match ($kind) {
            'hash' => self::isMessageHash($value) ? $value : null,
            'int' => is_int($value) ? $value : null,
            'bool' => is_bool($value) ? $value : null,
            'string' => is_string($value) ? $value : null,
        };
    }

    /** One row of a trace as this runtime writes it: the fields it knows, each of the type it writes or null. */
    private static function traceRow(array $row, array $fields): array
    {
        $out = [];
        foreach ($fields as $name => $kind) {
            if (array_key_exists($name, $row)) {
                $out[$name] = self::traceValue($kind, $row[$name]);
            }
        }

        return $out;
    }

    /**
     * Rows as the file held them: a list of objects, anything else left out. A
     * row without what names it, the message id of a send or the hash of what
     * arrived, says nothing and is left out too.
     */
    private static function traceRows(mixed $found, array $fields, int $keep, string $required): array
    {
        $rows = [];
        foreach (is_array($found) && array_is_list($found) ? $found : [] as $item) {
            $row = $item instanceof \stdClass ? self::traceRow(get_object_vars($item), $fields) : [];
            if (($row[$required] ?? null) !== null) {
                $rows[] = $row;
            }
        }

        return array_slice($rows, -$keep);
    }

    /**
     * trace.json as this runtime writes it, whatever the file held: a book per
     * key, rows of a known shape, within the bounds. On 25 September 2026 a
     * nested field of the wrong type reached the code that records a send,
     * after the message had gone, and the caller heard an error about a message
     * that was delivered.
     */
    private static function normalizeTraces(mixed $traces, int $keep, int $keys): array
    {
        $books = [];
        foreach ($traces instanceof \stdClass ? get_object_vars($traces) : [] as $key => $book) {
            if (!is_string($key) || !Codec::isKey($key) || !$book instanceof \stdClass) {
                continue;
            }
            $last = ($book->last_read ?? null) instanceof \stdClass ? self::traceRow(get_object_vars($book->last_read), self::TRACE_READ_FIELDS) : null;
            $books[$key] = [
                'sent' => self::traceRows($book->sent ?? null, self::TRACE_SENT_FIELDS, $keep, 'message_id'),
                'received' => self::traceRows($book->received ?? null, self::TRACE_RECEIVED_FIELDS, $keep, 'sha256'),
                'last_read' => $last !== null && ($last['sha256'] ?? null) !== null ? $last : null,
                'active' => is_int($book->active ?? null) ? $book->active : 0,
            ];
        }
        if (count($books) > $keys) {
            $by = array_map(static fn (array $book): int => $book['active'], $books);
            asort($by);
            foreach (array_slice(array_keys($by), 0, count($books) - $keys) as $stale) {
                unset($books[$stale]);
            }
        }

        return $books;
    }

    /**
     * One counterpart's record, with each message sent next to what came back
     * about it. A claim is exact: a verified message from them whose seen names
     * a sha256 says their runtime read and opened that message, and nothing
     * more, not the ones sent before it and not another channel's. The first
     * version read one seen as covering every earlier send, so a side channel
     * nobody had read showed as read (R1). A message nothing names is unknown,
     * never unread.
     *
     * A send over a transport is matched the same way, by the sha256 of the
     * envelope it carried, which is the sha256 their runtime reads it under.
     */
    private static function traceView(array $book, int $limit): array
    {
        $sentRows = array_values(array_filter($book['sent'] ?? [], 'is_array'));
        $receivedRows = array_values(array_filter($book['received'] ?? [], 'is_array'));
        $claimed = [];
        $answered = [];
        $mine = [];
        foreach ($receivedRows as $row) {
            if (self::isMessageHash($row['seen'] ?? null)) {
                $claimed[$row['seen']] = true;
            }
            if (self::isMessageHash($row['re'] ?? null)) {
                $answered[$row['re']] = true;
            }
        }
        foreach ($sentRows as $row) {
            if (self::isMessageHash($row['sha256'] ?? null)) {
                $mine[$row['sha256']] = $row;
            }
        }
        // Over HTTPS, the service's answer that it stored the message. A send over a transport has no such answer: it
        // arrived when their runtime gave a receipt before the send answered, or when a message of theirs names it
        // since. Its sha256 is known either way, since it is of the envelope this side wrote.
        $arrived = static function (array $row) use ($claimed, $answered): bool {
            $digest = $row['sha256'] ?? null;
            if (!self::isMessageHash($digest)) {
                return false;
            }
            if (self::sentOver($row) !== null) {
                return ($row['outcome'] ?? null) === 'confirmed' || isset($claimed[$digest]) || isset($answered[$digest]);
            }

            return ($row['status'] ?? null) === 201;
        };
        $delivered = array_values(array_filter($sentRows, $arrived));
        $noClaim = [];
        foreach ($delivered as $row) {
            if (!isset($claimed[$row['sha256']])) {
                $noClaim[] = $row['message_id'] ?? null;
            }
        }
        $sent = [];
        foreach (array_slice($sentRows, -$limit) as $record) {
            $stored = $arrived($record) ? $record['sha256'] : null;
            $record['seen_by_them'] = $stored !== null && isset($claimed[$stored]) ? true : null;
            $record['answered_by_them'] = $stored !== null && isset($answered[$stored]) ? true : null;
            $sent[] = $record;
        }
        $received = [];
        foreach (array_slice($receivedRows, -$limit) as $record) {
            foreach (['re' => 'answers', 'seen' => 'acknowledges'] as $field => $as) {
                if (self::isMessageHash($record[$field] ?? null)) {
                    $ours = $mine[$record[$field]] ?? null;
                    $record[$as] = $ours !== null ? ['seq' => $ours['seq'] ?? null, 'sha256' => $ours['sha256'], 'at' => $ours['at'] ?? null] : ['sha256' => $record[$field], 'note' => 'no confirmed send in this record has this sha256'];
                }
            }
            $received[] = $record;
        }

        return ['sent' => $sent, 'received' => $received, 'no_read_claim' => $noClaim, 'note' => self::traceNote($sentRows, $receivedRows, $delivered, $noClaim, count(array_diff_key($claimed, $mine)))];
    }

    /**
     * What the record says, in words, and no more than it says. A send the
     * service did not confirm is not a send it did not store: the answer can be
     * lost after the message was stored. The first version said the service
     * stored none of the messages in a trace whose one send had an unknown
     * outcome and had been stored all the same, and whoever trusts that sends
     * the text again as new bytes, which is a second message. A claim naming
     * such a send was put down to a message older than the record or sent from
     * elsewhere. R5 of the follow-up review of 25 September 2026.
     *
     * A send over a transport has no answer from the service. It has a receipt
     * from their runtime, or a claim of theirs that names it, and its sha256 is
     * of the envelope the transport carried. Such sends were not recorded at all
     * until the exchange over one local network of 16 November 2026 showed that
     * seen never named one, and what is said of a send over HTTPS is not said of
     * them.
     */
    private static function traceNote(array $sent, array $received, array $delivered, array $noClaim, int $elsewhere): string
    {
        if ($sent === []) {
            return 'Nothing sent to them is recorded here.';
        }
        $carried = count(array_filter($sent, static fn (array $row): bool => self::sentOver($row) !== null));
        $carriedDelivered = count(array_filter($delivered, static fn (array $row): bool => self::sentOver($row) !== null));
        $named = false;
        foreach ($received as $row) {
            $named = $named || self::isMessageHash($row['seen'] ?? null);
        }
        $turnedAway = count(array_filter($sent, static fn (array $row): bool => self::sentOver($row) === null && ($row['outcome'] ?? null) === 'refused' && ($row['status'] ?? null) !== 201));
        $unsettled = count($sent) - $carried - (count($delivered) - $carriedDelivered) - $turnedAway;
        $withoutReceipt = $carried - $carriedDelivered;
        if ($delivered === []) {
            $note = $carried > 0
                ? 'No message here has an answer from the service that confirms it was stored, or a receipt from their runtime over a transport.'
                : 'No message here has an answer from the service that confirms it was stored.';
        } elseif (!$named) {
            $said = $received !== [] ? 'Nothing from them has named a message of yours as read' : 'Nothing has come back from them';
            // A transport's profile can be readable, and then not every message is sealed.
            $sealed = array_filter($sent, static fn (array $row): bool => ($row['sealed'] ?? null) === false) === [];
            $note = $said . ', so each is unknown, not unread. A client that does not send seen says nothing, and neither does one that cannot open what it gets'
                . ($sealed ? ': every message here is sealed to their key, so a reader without it sees an envelope and no text.' : '.')
                . ($carried > 0
                    ? ' The sha256 of each message is of the bytes that went, byte for byte: what the service stored, or the envelope a transport carried; ask them for the sha256 they read.'
                    : ' The sha256 of each message is what the service stored, byte for byte; ask them for the sha256 they read.');
        } else {
            $note = count($delivered) . ' delivered, and their runtime says it read and opened ' . (count($delivered) - count($noClaim)) . ' of them.';
            if ($noClaim !== []) {
                $note .= ' For ' . count($noClaim) . ' there is no claim kept here: that is unknown, not unread, since each message from them names only the last of yours it had read when it was written, and this record keeps fifty each way.';
            }
        }
        if ($elsewhere > 0) {
            $note .= ' They named ' . $elsewhere . ' message(s) this record cannot match to a send ' . ($carried > 0 ? 'recorded here' : 'the service confirmed') . ': older than this record, sent from elsewhere, or sent from here without an answer that confirmed it.';
        }
        if ($unsettled > 0) {
            $note .= ' For ' . $unsettled . ' no answer settled whether the service stored it, so it may be stored already. Check each one\'s status and outcome first, and if it must go again, retry it from the outbox: the same bytes are marked a replay where the first arrived, and new bytes would be a second message.';
        }
        if ($withoutReceipt > 0) {
            $note .= ' For ' . $withoutReceipt . ' sent over a transport no receipt had come when the send answered, and nothing of theirs names it since. aamio transport list says how each stands now. The carrier sends the same bytes again by itself while its tries last, and sending the text again would be a second message.';
        }
        if ($turnedAway > 0) {
            $note .= ' The service turned away ' . $turnedAway . '; the status of each says why.';
        }
        if ($named) {
            $note .= ' A claim covers the one message it names. It says their runtime opened it, not that anyone understood it or acted on it.';
        }

        return $note;
    }

    /**
     * The transport a send in the trace went over, or null for a send over HTTPS.
     *
     * A runtime from before the transports keeps only the fields it knows when it writes the trace again, so via is gone
     * from a row it has written. The row is still known by its message id, which over a transport is the mark: the
     * partner's key, the session and the counter, never taken for the "m-" and 16 hex digits of a send over HTTPS (the
     * release check of 17 November 2026: old and new clients on one home).
     */
    private static function sentOver(array $row): ?string
    {
        $via = $row['via'] ?? null;
        if (is_string($via) && $via !== '') {
            return $via;
        }
        $id = $row['message_id'] ?? null;

        return is_string($id) && preg_match('/^[0-9a-f]{64}:[0-9a-f]{16}:[0-9]+$/D', $id) === 1 ? 'transport' : null;
    }

    /** The record for one key, made when first needed and kept to a bound. */
    private function &traceBook(string $key): array
    {
        if (!is_array($this->traces[$key] ?? null)) {
            $this->traces[$key] = ['sent' => [], 'received' => [], 'last_read' => null, 'active' => 0];
        }
        $this->traces[$key]['active'] = time();
        if (count($this->traces) > self::TRACE_KEYS) {
            $by = array_map(static fn ($book): int => (int) (is_array($book) ? ($book['active'] ?? 0) : 0), $this->traces);
            asort($by);
            foreach (array_slice(array_keys($by), 0, count($this->traces) - self::TRACE_KEYS) as $stale) {
                if ($stale !== $key) {
                    unset($this->traces[$stale]);
                }
            }
        }

        return $this->traces[$key];
    }

    /** Written when it changes. A trace that cannot be written costs the trace and nothing else. */
    private function saveTrace(): ?string
    {
        try {
            $this->saveJson('trace.json', $this->traces === [] ? new \stdClass() : $this->traces);
        } catch (\Throwable $error) {
            return $this->untraced('trace.json: ' . $error->getMessage());
        }

        return null;
    }

    /**
     * A trace that did not happen, said in the two places a caller may be looking.
     *
     * Costing the trace is the contract and it still holds. Costing it in
     * silence was not: the logger is a no-op unless the caller set one, and a
     * failure with no reader is a failure nobody can act on. That is one way a
     * trace goes missing without a word; it is not established that it was the
     * way it happened the time this was found, so this closes the silence
     * without claiming to have closed the case.
     *
     * attention has to be fetched, and a script that sends once and exits never
     * fetches it, so the line is also returned for the caller to put on the
     * answer that call is about to hand back.
     *
     * The line reaches the log through noteTrouble, which puts its channel in
     * front of it, as it does for every other note.
     */
    private function untraced(string $line): string
    {
        try {
            $this->noteTrouble(
                'trace',
                'untraced',
                $line . ' The sends and reads themselves are unaffected; what is behind is the record of them.'
            );
        } catch (\Throwable) {
            // Never at the cost of the thing being traced, even here.
            try {
                $this->logged($line);
            } catch (\Throwable) {
            }
        }

        return $line;
    }

    /**
     * The trace is diagnostics: whatever goes wrong in it costs the trace, never
     * the send or the read it records.
     *
     * The line comes back out rather than being written into something passed
     * in: the update is a closure with no arguments here, and a field on the
     * runtime would belong to whichever send finished last.
     */
    private function traceSafely(string $what, callable $update): ?string
    {
        try {
            return $update();
        } catch (\Throwable $error) {
            return $this->untraced('trace ' . $what . ': not recorded: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());
        }
    }

    /** The two fields a message carries about the conversation it is part of. */
    private function conversation(?string $key, ?string $answers = null): array
    {
        $fields = [];
        if ($answers !== null) {
            $fields['re'] = $answers;
        }
        // seen is the last message from this key that was read here and could be
        // opened. A trace that cannot say leaves it out, and never stops a send.
        // A readable message has no key, and so no seen.
        try {
            $last = $key === null ? null : ($this->traces[$key]['last_read'] ?? null);
            if (is_array($last) && self::isMessageHash($last['sha256'] ?? null)) {
                $fields['seen'] = $last['sha256'];
            }
        } catch (\Throwable) {
        }

        return $fields;
    }

    /** One answer to one send: what went where, as the service stored it. */
    private function traceSent(array $entry, int $status, mixed $result): ?string
    {
        $key = (string) ($entry['to_key'] ?? '');
        if ($key === '') {
            return null;
        }
        $stored = is_array($result) && $status === 201;
        $record = self::traceRow([
            'message_id' => $entry['id'] ?? null,
            'at' => time(),
            'w' => $entry['w'] ?? null,
            'status' => $status,
            'outcome' => $entry['status'] ?? null,
            'seq' => $stored ? ($result['seq'] ?? null) : null,
            'sha256' => $stored ? ($result['sha256'] ?? null) : null,
            'sealed' => true,
        ] + (is_array($entry['shape'] ?? null) ? $entry['shape'] : []), self::TRACE_SENT_FIELDS);

        return $this->keepSent($key, $record);
    }

    /**
     * One send over a transport, as the transport service answered it. The mark
     * names it, via says which transport it went over, and the sha256 is of the
     * envelope the transport carries: the sha256 their runtime reads it under,
     * and the one its seen names once it has read it. There is no status, since
     * there is no answer from the service.
     */
    private function traceCarried(string $key, array $result, array $body): ?string
    {
        $record = self::traceRow([
            'message_id' => $result['mark'] ?? null,
            'at' => time(),
            'outcome' => $result['status'] ?? null,
            'sha256' => $result['sha256'] ?? null,
            'sealed' => $result['sealed'] ?? null,
            'via' => $result['via'] ?? null,
            'bytes' => $result['bytes'] ?? null,
        ] + self::messageShape($body, ''), self::TRACE_SENT_FIELDS);

        return $this->keepSent($key, $record);
    }

    /** A send in the record of its key, in place of an earlier row for the same message. */
    private function keepSent(string $key, array $record): ?string
    {
        $book = &$this->traceBook($key);
        $kept = array_values(array_filter($book['sent'], static fn (array $r): bool => ($r['message_id'] ?? null) !== $record['message_id']));
        $kept[] = $record;
        $book['sent'] = array_slice($kept, -self::TRACE_KEEP);
        unset($book);
        return $this->saveTrace();
    }

    /**
     * One verified message from a key, as it arrived here: over HTTPS on the
     * channel $label and address $w, or over a transport, under the transport's
     * name and with no address. Recorded whether or
     * not it could be opened, since one that could not is what a trace is for.
     * Taken as read only when it could: last_read is what the next message to
     * this key names as seen, and it names a message this side opened, not one
     * that merely arrived. A replay is neither recorded nor read: its first
     * arrival was, and an old message sent again must not move seen back to it.
     */
    private function traceReceived(string $label, ?string $w, array $entry): ?string
    {
        if (($entry['replay'] ?? false) === true) {
            return null;
        }
        $key = (string) $entry['from_key'];
        $opened = in_array($entry['format'] ?? null, ['text', 'json'], true) && empty($entry['error']);
        $body = $opened && is_array($entry['body'] ?? null) ? $entry['body'] : [];
        $fields = array_keys($body);
        sort($fields);
        $row = self::traceRow([
            'at' => $entry['at'] ?? null,
            'channel' => $label,
            'w' => $w,
            'seq' => $entry['seq'] ?? null,
            'sha256' => $entry['sha256'] ?? null,
            'encrypted' => $entry['encrypted'] ?? null,
            'format' => $entry['format'] ?? null,
            'error' => $entry['error'] ?? null,
            // What a message held is known only if it opened.
            'fields' => $opened ? $fields : null,
            'text_chars' => is_string($body['text'] ?? null) ? (int) preg_match_all('/./us', $body['text']) : null,
            're' => $body['re'] ?? null,
            'seen' => $body['seen'] ?? null,
        ], self::TRACE_RECEIVED_FIELDS);
        $book = &$this->traceBook($key);
        foreach ($book['received'] as $had) {
            if ($row['sha256'] !== null && ($had['sha256'] ?? null) === $row['sha256']) {
                unset($book);

                return null;
            }
        }
        $book['received'][] = $row;
        $book['received'] = array_slice($book['received'], -self::TRACE_KEEP);
        if ($opened && ($entry['verified'] ?? false) === true && self::isMessageHash($entry['sha256'] ?? null)) {
            $book['last_read'] = self::traceRow(['sha256' => $entry['sha256'], 'seq' => $entry['seq'] ?? null, 'w' => $w, 'at' => $entry['at'] ?? null], self::TRACE_READ_FIELDS);
        }
        unset($book);
        return $this->saveTrace();
    }

    /**
     * What was sent to one counterpart and what came back, as hashes and shapes.
     * $who is a partner name, a key or a write address; null gives one line per
     * counterpart. Nothing here is content: the sha256 is of the bytes that went,
     * what the service stored or the envelope a transport carried, byte for byte,
     * so the other side can hold its own trace against this one.
     */
    public function trace(?string $who = null, int $limit = 20): array
    {
        $limit = max(1, min($limit, self::TRACE_KEEP));
        if ($who === null) {
            $everyone = [];
            foreach ($this->traces as $key => $book) {
                if (!is_array($book)) {
                    continue;
                }
                $sent = $book['sent'] ?? [];
                $received = $book['received'] ?? [];
                $everyone[] = [
                    'with' => $this->nameForKey((string) $key) ?? (string) $key,
                    'key' => (string) $key,
                    'sent' => count($sent),
                    'received' => count($received),
                    'last_sent_at' => $sent === [] ? null : ($sent[count($sent) - 1]['at'] ?? null),
                    'last_received_at' => $received === [] ? null : ($received[count($received) - 1]['at'] ?? null),
                    'no_read_claim' => count(self::traceView($book, self::TRACE_KEEP)['no_read_claim']),
                ];
            }
            usort($everyone, static fn (array $x, array $y): int => max($y['last_sent_at'] ?? 0, $y['last_received_at'] ?? 0) <=> max($x['last_sent_at'] ?? 0, $x['last_received_at'] ?? 0));

            return ['counterparts' => $everyone, 'note' => 'Name one with who for the messages themselves, as hashes.'];
        }
        $key = $this->traceKey($who);
        $book = $key === null ? null : ($this->traces[$key] ?? null);
        if (!is_array($book)) {
            throw new CodedRuntime('no_trace', 'nothing sent to or received from ' . $who . ' is recorded here');
        }
        $view = self::traceView($book, $limit);

        return [
            'with' => $this->nameForKey($key) ?? $key,
            'key' => $key,
            'sent' => $view['sent'],
            'received' => $view['received'],
            // What this side last read and opened from them: what the next
            // message to them names as seen.
            'last_read' => $book['last_read'] ?? null,
            'no_read_claim' => $view['no_read_claim'],
            'note' => $view['note'],
        ];
    }

    /** A partner name, a key or a write address, as the key it stands for. */
    private function traceKey(string $who): ?string
    {
        $partner = $this->partnerByName($who);
        if ($partner !== null) {
            return (string) $partner['key'];
        }
        if (Codec::isKey($who)) {
            return $who;
        }

        return $this->peers[$who] ?? null;
    }

    /**
     * The caller's logger, whose failure costs the log line and nothing else.
     * A note made after the cursor was written down called a logger that
     * failed, and the failure threw out of the read, which then handed over
     * nothing of what it had passed (the release check of 14 November 2026).
     */
    public function logged(string $line): void
    {
        try {
            ($this->log)($line);
        } catch (\Throwable) {
        }
    }

    private function note(Channel $channel, string $state, string $what, ?array $seqs = null): void
    {
        $this->noteTrouble($channel->label, $state, $what, $channel->w, $seqs);
    }

    private function noteTrouble(string $where, string $state, string $what, ?string $w = null, ?array $seqs = null): void
    {
        $key = $where . '|' . $state;
        $note = ['channel' => $where, 'w' => $w, 'state' => $state, 'what' => $what, 'at' => time()];
        if (in_array($state, ['kept_out', 'removed_key', 'unverified', 'binding_conflict', 'archive_failed', 'scope_not_saved', 'scope_share_not_recorded', 'replay_unknown'], true) && $seqs !== null) {
            $previous = $this->attention[$key] ?? [];
            $note['seqs'] = array_merge($previous['seqs'] ?? [], $seqs);
            $note['count'] = count($note['seqs']);
            $note['details'] = array_merge($previous['details'] ?? [], [$what]);
            $note['what'] = $note['count'] . ' message(s) (seq ' . implode(', ', $note['seqs']) . '): ' . implode(' ', $note['details']);
        }
        $this->attention[$key] = $note;
        $this->logged($where . ': ' . $what);
    }

    /** What the reads since the last call could not do, once, and then cleared. */
    public function attentionTaken(): array
    {
        $taken = array_values($this->attention);
        usort($taken, static fn (array $a, array $b): int => [$a['at'], $a['channel']] <=> [$b['at'], $b['channel']]);
        $this->attention = [];
        $this->archiveMissing = [];

        return $taken;
    }

    /**
     * New messages on the inbox and every open channel. Every channel is asked
     * at once first, so mail already waiting on any of them comes now; only
     * when nothing is waiting does the read wait, on every channel at once with
     * more than one (wakeOnAny), and each is asked again with no wait when one
     * of them has something or the wait ends. There is no listener in this runtime, and the command line,
     * the MCP server and a controller all read this way; the README and
     * aamio_read say so.
     *
     * Until 30 September 2026 the first channel got the wait before the others
     * were asked, and a reply waiting on a private thread sat behind a quiet
     * inbox for the whole wait.
     *
     * The channels it reads one by one are one read for the archive: it is
     * tidied before the first, and not again until this returns.
     */
    public function read(int $wait = 0, int $limit = 50, ?int $maxBytes = null): array
    {
        $collected = $this->outerRead(fn (): array => $this->readHeld($wait, $limit, $maxBytes));
        // A pairing both owners have said yes to is written here, when the read holds nothing any more, so what it did
        // is in the attention this read is followed by.
        $this->pairsFinish();

        return $collected;
    }

    /** read, as one read for the archive. */
    private function readHeld(int $wait, int $limit, ?int $maxBytes): array
    {
        // What came over a transport is read too, and while this waits the
        // transports run (B2). With a transport the inbox is one way among
        // others, so an inbox that cannot be reached is said, and the rest read.
        $carried = $this->carriedService();
        $collected = [];
        $online = true;
        // What came over a transport is on this machine already, so its byte budget is kept here, for each
        // transport as for each channel: what this read has handed over of each so far, across its waits.
        $carriedBudget = ['max_bytes' => $maxBytes, 'used' => [], 'taken' => [], 'full' => []];
        if ($carried !== null) {
            if ($wait > 0) {
                $carried->start();
            }
            $this->carriedTake($this->carriedReady($this->carriedEntries($carried)), $collected, $limit, $carriedBudget);
            try {
                $this->ensureInbox();
                $this->publishPresence();
            } catch (\RuntimeException $error) {
                $online = false;
                $this->noteTrouble('inbox', 'unreachable', 'the inbox could not be reached: ' . rtrim($error->getMessage(), '.') . '. What came over a transport is read all the same; nothing on the service was.');
            }
        } else {
            $this->ensureInbox();
            $this->publishPresence();
        }
        $leftWaiting = 0;
        $heldBack = [];
        $heldHere = [];
        $atLimit = [];
        $notAsked = [];
        $notAskedAfter = [];

        /** One channel asked, for what this call still has room for; how it answered, or null. */
        $ask = function (Channel $channel, int $seconds, array &$passedOver) use (&$collected, &$leftWaiting, &$heldBack, &$heldHere, &$atLimit, $limit, $maxBytes): ?string {
            // A channel is only asked for what this call still has room for.
            // poll() moves the cursor and saves it before the caller sees a
            // message, so whatever was fetched beyond the limit and cut off
            // here afterwards was past the cursor and never came back: 60
            // waiting, 50 handed over, the last ten gone.
            $room = $limit - count($collected);
            if ($room <= 0) {
                $passedOver[] = $channel->label;

                return null;
            }
            try {
                // The whole budget goes to each channel in turn, as the count does:
                // a budget divided between channels would refuse a message that fits,
                // and the caller cannot know beforehand which channel holds the bytes.
                [$state, $entries] = $this->poll($channel, $seconds, $room, $maxBytes);
            } catch (\Throwable $error) {
                $this->note($channel, 'unread', 'this channel could not be read: ' . (new \ReflectionClass($error))->getShortName() . '. Messages from other channels are still returned.');

                return null;
            }
            foreach ($entries as $entry) {
                $collected[] = $entry;
            }
            $leftWaiting += $channel->leftWaiting;

            if ($channel->stoppedAtBudget) {
                $heldHere[] = $channel->label;
            } elseif ($channel->moreAtService) {
                if ($channel->moreAtLimit) {
                    $atLimit[] = $channel->label;
                } else {
                    $heldBack[] = $channel->label;
                }
            }

            return $state;
        };

        $answered = [];
        // A muted inbox too: it is read until it expires, for the partners still in the book.
        foreach ($online ? array_values($this->channels) : [] as $channel) {
            // A channel that answered 410 or nothing at all never gets the
            // wait: it used to eat it, so a read with wait 25 came back at once
            // and the inbox was only ever asked with wait 0. A gone one does:
            // the service holds a read of a missing thread for a write.
            $state = $ask($channel, 0, $notAsked);
            if ($state === 'ok' || $state === 'gone') {
                $answered[] = $channel;
            }
        }
        $again = $online ? $this->inboxAgain() : null;
        if ($again !== null) {
            $answered[] = $again;
        }

        // Only when nothing was waiting anywhere does the read wait. With one
        // channel it waits on that one. With more, every channel is waited on at
        // once, so a reply on any of them ends the wait, and then each is asked
        // again with no wait, through $ask, which alone moves a cursor, as in
        // aamio-python and the Node runtime. Until 17 December 2026 only the
        // first channel waited, and a reply on a private thread came at the end
        // of its wait.
        if ($collected === [] && $wait > 0 && $carried !== null) {
            // The inbox is asked in short waits, so what comes over a transport meanwhile is taken between them.
            $until = hrtime(true) / 1e9 + $wait;
            $several = count($answered) > 1;
            $swept = false;
            // What came over a transport that this read has looked at and could not hand over, as a message whose
            // contact could not be written down: it waits in the home for the next read, and only something new wakes
            // this one. A transport that kept such a message woke every slice at once, and with a channel the service
            // answered at once the read went round without waiting until its time was up.
            $seen = [];
            $askEvery = function () use ($answered, $ask, &$notAskedAfter): void {
                foreach ($answered as $channel) {
                    $ask($channel, 0, $notAskedAfter);
                }
            };
            while ($collected === []) {
                $left = $until - hrtime(true) / 1e9;
                if ($left <= 0) {
                    break;
                }
                $piece = max(1, min(self::CARRIED_SLICE, (int) $left));
                if ($several) {
                    // Every channel at once, and what comes over a transport meanwhile. The transports are only pumped,
                    // since this runtime has no thread of its own for them.
                    $why = $this->wakeOnAny($answered, $piece, function () use ($carried, $seen): bool {
                        $this->carriedPump($carried, null);

                        return $this->carriedNew($carried, $seen);
                    }, $maxBytes);
                    if ($why === 'channel') {
                        $askEvery();
                        $swept = true;
                    }
                } else {
                    $began = hrtime(true) / 1e9;
                    $state = $answered !== [] ? $ask($answered[0], $piece, $notAskedAfter) : null;
                    if ($collected === [] && $answered !== [] && $answered[0]->moreAtService) {
                        // The channel has what this read cannot take, as a message too large for the budget: it is said
                        // once, and the wait ends here, as when a channel wakes a read on several. It was asked for again
                        // and again, with the same cursor and the same budget, until the time was up.
                        $swept = true;
                    } elseif ($collected === [] && (($state !== 'ok' && $state !== 'gone') || hrtime(true) / 1e9 - $began < $piece / 2)) {
                        // A read the service did not hold, as one it answered at once because it is full, is no wait
                        // either: the rest of the slice waits on what comes over a transport.
                        $this->carriedPump($carried, $began + min($left, $piece), $seen);
                    } else {
                        $this->carriedPump($carried, null);
                    }
                }
                $taken = [];
                foreach ($collected as $entry) {
                    if (isset($entry['mark'])) {
                        $taken[$entry['mark']] = true;
                    }
                }
                $entries = $this->carriedEntries($carried, $taken);
                $this->carriedTake($this->carriedReady($entries), $collected, $limit, $carriedBudget);
                foreach ($entries as $entry) {
                    $seen[(string) $entry['mark']] = true;
                }
                if ($swept) {
                    // Every channel was asked once, and the wait ends here, whatever that found: a message too large for
                    // the budget is said once, not asked for again and again with the same cursor and the same budget.
                    break;
                }
            }
            if ($several) {
                if (!$swept) {
                    // The wait ended without a channel waking it: every channel is asked once, the first as well.
                    $askEvery();
                }
            } else {
                foreach (array_slice($answered, 1) as $channel) {
                    $ask($channel, 0, $notAskedAfter);
                }
            }
        } elseif ($collected === [] && $wait > 0 && $answered !== []) {
            if (count($answered) === 1) {
                $ask($answered[0], $wait, $notAskedAfter);
            } else {
                // No longer than the read with one channel waits: a wait of 120 over MCP or on the command line
                // waited 120 seconds with two channels and 25 with one.
                $this->wakeOnAny($answered, min($wait, self::$readWaitMost), null, $maxBytes);
                foreach ($answered as $channel) {
                    $ask($channel, 0, $notAskedAfter);
                }
            }
        }
        if ($online && $wait > 0) {
            // Lost while this read waited.
            $this->inboxAgain();
        }

        $budgetSaid = null;
        if ($heldBack !== []) {
            // The service said it had more than the budget allowed. It was written
            // down on the channel and never said out loud, so a read that stopped
            // early looked exactly like one that had finished.
            $held = implode(', ', array_values(array_unique($heldBack)));
            $budgetSaid = $maxBytes !== null
                ? 'the service had more waiting on ' . $held . ' than the byte budget this read asked for, so it sent what fits and kept the rest. Read again for it: the cursor stands at the last message handed over.'
                : 'the service says it has more waiting on ' . $held . ' than it sent. Nothing was passed over: the cursor stands at the last message handed over, so read again for the rest.';
        }
        $limitSaid = null;
        if ($leftWaiting > 0 || $notAsked !== [] || $notAskedAfter !== [] || $atLimit !== []) {
            // Nothing is lost, and the caller still has to hear it: a read that
            // stopped at its limit is not a read of everything.
            $limitSaid = 'this read stopped at its limit of ' . $limit . ' message(s). '
                . ($atLimit !== [] ? 'The service has more waiting on ' . implode(', ', array_values(array_unique($atLimit))) . '. ' : '')
                . ($leftWaiting > 0 ? $leftWaiting . ' more that the service had already returned were left where they are. ' : '')
                . ($notAsked !== [] ? count($notAsked) . ' channel(s) were not asked this time: ' . implode(', ', $notAsked) . '. ' : '')
                . ($notAskedAfter !== [] ? count($notAskedAfter) . ' channel(s) were asked before the wait and not after it: ' . implode(', ', $notAskedAfter) . '. ' : '')
                . 'Nothing was passed over: every cursor stands at the last message this read dealt with, so read again for the rest.';
        }
        $hereSaid = $heldHere === [] ? null
            : 'this read stopped at the byte budget it asked for on ' . implode(', ', array_values(array_unique($heldHere))) . ', ' . $maxBytes . ' bytes of messages as they are handed over here, and left the rest at the service. Nothing was passed over: the cursor stands at the last message handed over, so read again for the rest.';
        // One note for the read, under one key: a second note under the same key
        // used to replace the first, so a read that met both its limit and a
        // byte budget said only one of them.
        $said = array_values(array_filter([$limitSaid, $budgetSaid, $hereSaid], static fn (?string $part): bool => $part !== null));
        if ($said !== []) {
            $this->noteTrouble('read', 'more', implode(' ', array_merge([$said[0]], array_map('ucfirst', array_slice($said, 1)))));
        }
        // In the order the messages arrived, across the channels, as aamio-python and the Node runtime give them. A read
        // gave them channel by channel, so an answer that came on a board inbox stood apart from the rest, and one on an
        // older board inbox apart again (a field report of 22 November 2026). usort keeps equals in the order they came.
        usort($collected, static fn (array $a, array $b): int => self::arrival($a) <=> self::arrival($b));
        $this->carriedHandedOver($collected);

        return $collected;
    }

    /** What read orders by: when the message arrived, and one without a time last. */
    private static function arrival(array $message): array
    {
        $at = $message['at'] ?? null;

        return is_int($at) || is_float($at) ? [0, $at] : [1, 0];
    }

    // ------------------------------------------------------- transports --
    //
    // A partner bound to a transport (aamio transport bind) is reached over it,
    // and over nothing else: Transports has the profiles and the bindings, and
    // TransportService runs them. Only the owner of the home runs a transport
    // (B2), and a runtime is the owner while it lives: serve starts them, and a
    // send or a read that waits starts them for as long as it runs. Nothing runs
    // in the background here, so whoever waits pumps.

    /** How long a read on the command line waits on the inbox at a time while transports run beside it: what came over one is taken between. */
    public const CARRIED_SLICE = 2;
    // How long a read that waits on several channels at once asks the service to hold one of them at a time. When one
    // channel wakes the read, the waits on the others are let go: a wait the service still holds for a client that has
    // gone keeps its place there, eight per thread, until its time is up. Five seconds bounds it, as in aamio-python.
    public const WAKE_STEP = 5;
    /** The longest a read without a transport waits, as Client::read holds one channel's wait to it. A test makes it shorter. */
    public static int $readWaitMost = 25;
    private const CARRIED_NOTES = [
        'confirmed' => "The partner's aamio took it in over %via and said so with a receipt.",
        'handed_over' => 'Every frame went out over %via, and no receipt came within %wait seconds. It is sent again with the same bytes while an aamio owns this home, and aamio transport list says how it ends.',
        'queued' => 'It waits in the outbox for room on %via, and goes while an aamio owns this home. aamio transport list says how it ends.',
        'unknown' => 'No receipt came over %via and its tries are used, so it may or may not have arrived. It is not sent again.',
        // Ended by a receipt of kind 3 or 4 over the transport (contract 3, A7.1): the status is unknown, and the note says why.
        'not_stored' => "The partner's aamio said over %via that it did not store it and never will: the session had expired there, after a restart or past its lifetime. It is not sent again; send it again as a new message.",
        'session_unknown' => "The partner's aamio said over %via that it no longer knows the session this went in, so it may or may not have arrived before it lost the session. It is not sent again, and the next message goes in a new session.",
        'session_unknown_other' => "A receipt for another message in the same session said over %via that the partner's aamio no longer knows the session, so this one may or may not have arrived before it lost it. It is not sent again, and the next message goes in a new session.",
    ];

    private ?TransportService $transports = null;
    public ?LocalStatus $monitor = null;
    /** Whether startTransports failed in this process: said in the snapshot as an observation that failed. */
    private bool $transportsNotStarted = false;

    public function startMonitoring(bool $lan = false): void
    {
        if (!$this->ownsHome || $this->homeReleased || $this->monitor !== null) {
            return;
        }
        try {
            $this->monitor = new LocalStatus($this, $lan);
            LocalStatus::attach($this->monitor);
            $this->monitor->tick();
        } catch (\Throwable) {
            $this->monitor = null;
        }
    }

    /** Local observations only. Never ask a service for fresh information or start a transport here. */
    public function localObservations(bool $lan): array
    {
        $now = time();
        $presence = 'off';
        if ($this->presenceFailed) {
            $presence = 'failed';
        } elseif ($this->presenceOkAt > 0 && $now >= (int) $this->presenceOkAt && $now - (int) $this->presenceOkAt < self::PRESENCE_TTL) {
            $presence = 'published';
        } elseif ($this->presenceAt > 0) {
            $presence = 'unknown';
        }
        $count = static function (\Closure $observe): array|string|null {
            try {
                return $observe();
            } catch (\Throwable) {
                return 'error';
            }
        };
        $watch = $this->pokesHeld;
        $board = $watch?->running ? ($watch->retrying ? 'retrying' : 'listening') : 'off';

        return [
            'listeners' => ['board' => $board, 'lan' => $lan ? 'requested' : 'off'],
            'presence' => $presence,
            'pokes' => $count(fn () => $this->pokes()->localCounts($this->boardIdentity(), $now)),
            'outbox' => $count(function (): array {
                $pending = $this->outboxPending();
                $unknown = array_filter($pending, static fn ($e) => in_array(self::outboxOutcome($e), ['attempted', 'unknown'], true));

                return ['pending' => count($pending), 'unknown' => count($unknown)];
            }),
            'transports' => $this->transportsNotStarted ? 'error' : $count(fn (): ?array => $this->transports?->localLinkCounts()),
            'carry' => $this->transportsNotStarted ? 'error' : $count(fn () => $this->transports?->localCarryCounts()),
            'wake' => null,
        ];
    }
    /** When pumpTransports pumps again after a round that failed, on the monotonic clock. */
    private float $transportsRestUntil = 0.0;

    /** The transports of this home, made at first use. */
    public function transportService(): ?TransportService
    {
        if ($this->transports === null) {
            $this->transports = new TransportService($this);
            if ($this->homeReleased) {
                // Made first after close let go of the home: stopped from the start, so a lookup through it starts nothing
                // in a home another runtime may own now (a review of 20 November 2026).
                $this->transports->stop();
            }
        }

        return $this->transports;
    }

    /**
     * What a read shows of content that came over a transport: the body over HTTPS has the same fields, text or data, re
     * and seen, and the same reading of what is not JSON or not UTF-8. [body, meta].
     */
    public static function contentOf(string $plaintext, bool $encrypted): array
    {
        if (preg_match('//u', $plaintext) !== 1) {
            return [['text' => null], ['signed' => true, 'encrypted' => $encrypted, 'format' => 'unreadable', 'error' => 'NotUtf8']];
        }
        [$isJson, $parsed] = self::bodyJson($plaintext);
        if (!$isJson) {
            return [['text' => $plaintext], ['signed' => true, 'encrypted' => $encrypted, 'format' => 'text']];
        }
        if (is_array($parsed) && !array_is_list($parsed)) {
            [$content, $extra] = self::canonical($parsed);

            return [self::dataAsWritten($content, $plaintext), ['signed' => true, 'encrypted' => $encrypted, 'format' => 'json'] + $extra];
        }

        return [['text' => $plaintext], ['signed' => true, 'encrypted' => $encrypted, 'format' => 'json']];
    }

    /**
     * The partner $to names when a transport is bound to it, or null. A write address is a thread at the service, and
     * goes there as before. transport_config_unreadable when the bindings cannot be read: which partners go over a
     * transport is not known then, so nothing is sent.
     */
    private function boundPartner(string $to): ?array
    {
        if (Address::isW($to)) {
            return null;
        }
        $partner = Codec::isKey($to) ? $this->partnerByKey($to) : $this->partnerByName($to);
        if ($partner === null) {
            return null;
        }

        return $this->transportService()->config->routes($partner['key']) !== [] ? $partner : null;
    }

    /**
     * A message to a partner bound to a transport: the body HTTPS carries, without reply_to, and sealed by the carrier.
     * $archivedData stands in for $data in the archive, as it does over HTTPS: a scope shared this way left its key in
     * the archive of the one who shared it (the follow-up check of 15 November 2026).
     */
    private function sendCarried(array $partner, ?string $text, mixed $data, ?string $answers, ?array $archivedData = null): array
    {
        $body = ['from' => $this->keys->hashPrefix];
        if ($text !== null) {
            $body['text'] = $text;
        }
        if ($data !== null) {
            $body['data'] = $data;
        }
        $body += $this->conversation($partner['key'], $answers);
        $content = Codec::json($body);
        $budget = $this->client->workBudget;
        $wait = $budget === null ? Transports::$waitDefault : max(1, min(Transports::$waitDefault, (int) $budget));
        // Without a work budget, as on the command line, a send waits as long as the medium needs: over sound, minutes.
        $result = $this->transportService()->send(Codec::unb64url($partner['key']), $content, $wait, $budget === null);
        // The sha256 is of the envelope the transport carries: what their runtime reads it under and names as seen, as
        // the sha256 of a send over HTTPS is what the service stored.
        $sent = ['to' => $partner['name'], 'via' => $result['via'], 'profile' => $result['profile'], 'mark' => $result['mark'], 'sha256' => $result['sha256'], 'status' => $result['status']];
        $why = $result['status'] === 'unknown' ? ($result['ended'] ?? null) : null;
        // Why it ended, in a field a program reads beside the note a person reads, when a receipt of kind 3 or 4 ended
        // it (A7.1). Only the note said it until the request of 29 November 2026, so a program that would send again
        // after kind 3 and hold after kind 4 had to compare texts.
        if ($why !== null) {
            $sent['ended'] = $why;
        }
        $sent['note'] = strtr(self::CARRIED_NOTES[$why ?? $result['status']], ['%via' => $result['via'], '%wait' => (string) ($result['waited'] ?? $wait)]);
        try {
            $this->archive('sent', ['kind' => 'sent', 'at' => time(), 'to' => $partner['name'], 'via' => $result['via'], 'profile' => $result['profile'],
                'mark' => $result['mark'], 'status' => $result['status'], 'body' => $archivedData === null ? $body : ['data' => $archivedData] + $body]);
        } catch (\Throwable $error) {
            $sent['archive_error'] = $error->getMessage();
            $this->logged('archive sent ' . $result['mark'] . ': ' . $error->getMessage());
        }
        $traceError = $this->traceSafely('sent', fn (): ?string => $this->traceCarried($partner['key'], $result, $body));
        if ($traceError !== null) {
            $sent['trace_error'] = $traceError;
        }

        return $sent;
    }

    /** For serve: the transports bound to partners, started. Whether any run. */
    public function startTransports(): bool
    {
        $this->transportsNotStarted = false;
        try {
            $service = $this->transportService();
            if ($service->bound()) {
                $service->start();

                return $service->isRunning();
            }
        } catch (\Throwable $error) {
            $this->transportsNotStarted = true;
            $this->noteTrouble('transports', 'not_started', 'the transports could not be started: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage() . '. Nothing goes over them in this process, and partners bound to them are not sent to.');
        }

        return false;
    }

    /**
     * One round of the transports, for a caller that waits on something else: serve between its lines. Also while no
     * transport runs: one no partner is bound to any more was stopped in a round like this, and one bound again is
     * started in one. Nothing pumps behind the caller here, so a round that fails, as with the carrier state closed
     * after a write that failed, is said in the log and tried again a second later, as aamio-python's loop does,
     * rather than thrown into whatever the caller waits on.
     */
    public function pumpTransports(float $timeout = 0.05): void
    {
        if ($this->transports === null || !$this->transports->started || hrtime(true) / 1e9 < $this->transportsRestUntil) {
            return;
        }
        try {
            $this->transports->pump($timeout);
        } catch (\RuntimeException | \InvalidArgumentException $error) {
            $this->logged('transports: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());
            $this->transportsRestUntil = hrtime(true) / 1e9 + 1.0;
        }
    }

    /** What the carriers have queued goes out for a moment, and then the transports stop (B2). */
    private function stopTransports(): void
    {
        if ($this->transports === null) {
            return;
        }
        try {
            $this->transports->drain();
        } catch (\RuntimeException | \InvalidArgumentException $error) {
            // Nothing pumps behind the caller here, so a round that fails while the queue is given its moment, as
            // with the carrier state closed after a write that failed, comes to close. It is said in the log, and
            // the transports stop and the home is let go of all the same: thrown out of close, the home stayed
            // taken in this process.
            $this->logged('transports: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());
        } finally {
            $this->transports->stop();
        }
    }

    /**
     * For the transport service: what a carrier has to tell the user, as a message that is not sent again, in attention
     * under the transport's name, added to what waits there unread.
     */
    /** What a transport has to tell the user, in attention under its name and the state given. */
    /** $adding puts the text after what waits unread under the same transport and state, unless it is there already. */
    public function noteTransport(string $transport, string $state, string $text, bool $adding = false): void
    {
        $earlier = $adding ? ($this->attention[$transport . '|' . $state] ?? null) : null;
        if ($earlier !== null && str_contains($earlier['what'], $text)) {
            // Waiting unread already: what waits stays as it is, and the log has it. It was replaced by the text alone, and
            // what another partner had said in it was gone unread (the review of 23 November 2026).
            $this->logged('transport ' . $transport . ': ' . $text);

            return;
        }
        $this->noteTrouble($transport, $state, $earlier === null ? $text : $earlier['what'] . ' ' . $text);
    }

    public function notSentAgain(string $transport, string $text): void
    {
        $earlier = $this->attention[$transport . '|not_sent_again'] ?? null;
        $this->noteTrouble($transport, 'not_sent_again', $earlier === null ? $text : $earlier['what'] . ' ' . $text);
    }

    /**
     * The transport service when a partner is bound to a transport or something that came over one waits to be read,
     * else null; a binding file or a carrier state that cannot be read is said.
     *
     * What has come is read whatever is bound now: asked only whether a partner was bound, a message that came before
     * the last unbind was not read, while unbind said it still would be (the follow-up check of 15 November 2026).
     */
    private function carriedService(): ?TransportService
    {
        $service = $this->transportService();
        try {
            $bound = $service->bound();
        } catch (\RuntimeException $error) {
            $this->noteTrouble('transports', 'unreadable', $error->getMessage() . '. What came over a transport waits in the home until then.');

            return null;
        }
        try {
            return $bound || $service->hasPending() ? $service : null;
        } catch (\RuntimeException $error) {
            $this->noteTrouble('transports', 'carry_unreadable', $error->getMessage() . '. What came over a transport waits in the home until then.');

            return null;
        }
    }

    /**
     * What came over a transport, as read hands it over: archived is said when it is handed over. A carrier state
     * closed after a write that failed answers nothing from memory: said, and the rest of the read goes on.
     *
     * @param array<string, true> $skip
     */
    private function carriedEntries(TransportService $service, array $skip = []): array
    {
        try {
            $found = $service->entries($skip);
        } catch (\RuntimeException $error) {
            $this->noteTrouble('transports', 'carry_unreadable', $error->getMessage() . '. What came over a transport waits in the home until then.');

            return [];
        }
        $entries = [];
        foreach ($found as $entry) {
            $entry['archived'] = false;
            if (!$this->archiveEnabled) {
                $entry['archive_off'] = true;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * The transports pumped for a read that waits: until something has come over one or $until passes, or for one
     * round when $until is null. Nothing pumps behind a read here, so what a carrier could not do comes to the read
     * that pumps it, as with the carrier state closed after a write that failed. It is said in the log, as
     * aamio-python's loop says it, and the rest of the wait is waited out: the read goes on with what it can still reach.
     */
    /**
     * Wait up to $seconds until one of the channels has something, or $between says something came: whether it did.
     *
     * It reads nothing for the caller. Each channel is asked in waits of up to WAKE_STEP seconds for one message, all at
     * once through Http::callMany, and only says that something is there; the caller asks every channel afterwards
     * through $ask, so cursors, budgets and the replay register are moved in one place, and a message that came to a
     * channel while the others were let go is in that answer too. A channel the service answers early for a reason of
     * its own, a full worker or one going away, is asked again after a pause; one it answers early with nothing to say,
     * or with an error, stops waking the read and is asked with the others at the end. $between, for the transports,
     * is called between the rounds and pumps them. A waking read asks with the read's byte budget, $maxBytes, as the
     * read does. Gives 'channel' or 'transport' for which of them woke it, or null.
     *
     * @param list<Channel> $channels
     */
    private function wakeOnAny(array $channels, float $seconds, ?callable $between = null, ?int $maxBytes = null): ?string
    {
        $now = static fn (): float => hrtime(true) / 1e9;
        $until = $now() + $seconds;
        // Something new over a transport before a channel is asked ends it at once: no channel is held for nothing.
        if ($between !== null && $between()) {
            return 'transport';
        }
        $woke = false;
        $came = false;
        $request = function (Channel $channel) use ($now, $until, $maxBytes): ?array {
            // The service waits whole seconds. The last step is rounded to the nearest one, and none is begun for less
            // than half a second: the read itself ends at its time whatever a step does.
            $left = $until - $now();
            if ($left < 0.5) {
                return null;
            }
            $step = max(1, min(self::WAKE_STEP, (int) round($left)));

            return $this->client->wakeRequest($channel->w, $channel->readKey, $channel->after, $step, $maxBytes) + ['step' => $step];
        };
        $requests = [];
        foreach ($channels as $index => $channel) {
            $first = $request($channel);
            if ($first !== null) {
                $requests[$index] = $first;
            }
        }
        $answered = function ($index, int $status, $body, array $asked) use (&$woke, $channels, $request, $now, $until) {
            if ($status !== 200 || !is_array($body)) {
                return null;
            }
            if (($body['messages'] ?? []) !== [] || !empty($body['reset']) || !empty($body['more']) || !empty($body['too_large'])) {
                $woke = true;

                return false;
            }
            // A step the service held to its end, as it says in waited or as it took here, is followed by the next.
            $waited = $body['waited'] ?? null;
            if ((is_int($waited) && $waited >= $asked['step']) || $now() - (float) $asked['began'] >= $asked['step'] - 0.5) {
                return $request($channels[$index]);
            }
            if (empty($body['note'])) {
                return null;
            }
            $next = $request($channels[$index]);
            if ($next === null) {
                return null;
            }
            $next['at'] = $now() + min(2.0, max(0.0, $until - $now()));

            return $next;
        };
        $transportCame = $between === null ? null : static function () use ($between, &$came): bool {
            if ($between()) {
                $came = true;
            }

            return $came;
        };
        Http::callMany($requests, $until, $answered, $transportCame);
        // Every channel stopped waking early; what comes over a transport still gets the rest of the time.
        while (!$woke && !$came && $transportCame !== null && $now() < $until) {
            if ($transportCame()) {
                break;
            }
            usleep(50000);
        }

        return $woke ? 'channel' : ($came ? 'transport' : null);
    }

    /**
     * One round of the transports, or with $until, rounds until something new comes over one or $until has come: what
     * is in $seen this read has looked at already, and it is no reason to stop waiting.
     *
     * @param array<string, true> $seen
     */
    private function carriedPump(TransportService $service, ?float $until, array $seen = []): void
    {
        try {
            if ($until === null) {
                $service->pump(0.0);

                return;
            }
            $service->wait(fn (): bool => $this->carriedNew($service, $seen), $until);
        } catch (\RuntimeException | \InvalidArgumentException $error) {
            $this->logged('transports: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());
            $left = $until === null ? 0.0 : $until - hrtime(true) / 1e9;
            if ($left > 0) {
                usleep((int) ($left * 1e6));
            }
        }
    }

    /**
     * Whether something waits in the home that came over a transport and is not in $seen, what this read has looked at
     * already. A carrier state closed after a write that failed has nothing to say: the wait runs out, and the read says
     * why.
     *
     * @param array<string, true> $seen
     */
    private function carriedNew(TransportService $service, array $seen): bool
    {
        try {
            foreach ($service->carry()->pending() as $item) {
                if (!isset($seen[$item[0]])) {
                    return true;
                }
            }
        } catch (\RuntimeException) {
            return false;
        }

        return false;
    }

    /**
     * A scope in a message that came over a transport, taken as one over HTTPS is: kept when it came sealed from a
     * partner in the address book, and its key out of the message either way, before the message is weighed, shown or
     * archived. Once for each entry: what it leaves in the message is no share to take again.
     */
    private function carriedScope(array &$entry, bool $weigh = false): void
    {
        $this->takeScopeShare($entry, $this->partnerByKey($entry['from_key']) !== null, $weigh);
    }

    /** The bytes of a carried message as this read would hand it over, on a copy and keeping nothing: compact JSON in UTF-8, as a message over HTTPS is weighed. */
    private function carriedWeight(array $entry): int
    {
        $this->carriedScope($entry, true);

        return strlen(Codec::json($entry));
    }

    /**
     * Carried messages into a read's answer in the order they came, within its limit and its byte budget for each
     * transport.
     *
     * Only what goes into the answer is taken; the rest stays in the home for the next read. Whole messages: one that
     * is larger than the whole budget and first on its transport is handed over on its own and said, as a message
     * already on this machine is everywhere else, rather than kept back for ever. Three messages of 600 characters came
     * whole on a budget of 512, and nothing said so (the follow-up check of 15 November 2026).
     *
     * @param array{max_bytes: ?int, used: array<string, int>, taken: array<string, int>, full: list<string>} $budget
     */
    private function carriedTake(array $ready, array &$collected, int $limit, array &$budget): void
    {
        $maxBytes = $budget['max_bytes'];
        $pastLimit = 0;
        foreach ($ready as $entry) {
            $where = (string) $entry['channel'];
            if (count($collected) >= $limit) {
                $pastLimit++;
                continue;
            }
            if ($maxBytes !== null) {
                if (in_array($where, $budget['full'], true)) {
                    continue;
                }
                $weight = $this->carriedWeight($entry);
                $first = ($budget['taken'][$where] ?? 0) === 0;
                if (!$first && ($budget['used'][$where] ?? 0) + $weight > $maxBytes) {
                    $budget['full'][] = $where;
                    continue;
                }
                if ($first && $weight > $maxBytes) {
                    $this->noteTrouble($where, 'over_budget', 'a message that came over ' . $where . ' is ' . $weight . ' bytes as handed over here, larger than the whole byte budget of ' . $maxBytes . ' this read asked for. It was already on this machine, so it is handed over on its own rather than kept back for ever, and this read is over its budget on purpose.');
                }
                $budget['used'][$where] = ($budget['used'][$where] ?? 0) + $weight;
                $budget['taken'][$where] = ($budget['taken'][$where] ?? 0) + 1;
            }
            $this->carriedScope($entry);
            $collected[] = $entry;
        }
        if ($pastLimit > 0) {
            $this->noteTrouble('read', 'more_carried', $pastLimit . ' more that came over a transport wait for the next read, in the order they came.');
        }
        if ($budget['full'] !== []) {
            $this->noteTrouble('read', 'more_carried_bytes', 'this read stopped at the byte budget it asked for on ' . implode(', ', array_values(array_unique($budget['full']))) . ', ' . $maxBytes . ' bytes of messages for each transport. The rest waits in the home in the order it came, and the next read hands it over; nothing was dropped.');
        }
    }

    /**
     * What may be handed over: a message from a key that has left the address book is not, and that is said. One from a
     * live contact on the local network is, and opens the contact or moves its pairing as one over the service does; one
     * whose contact could not be written down waits for the next read.
     */
    private function carriedReady(array $entries): array
    {
        $ready = [];
        foreach ($entries as $entry) {
            if ($this->partnerByKey($entry['from_key']) !== null) {
                // A step of a pairing from a key that is a partner now is a late one: looked at as a step, so it is said as
                // such and is no ordinary message (a review of 13 December 2026). One that names a poke, as the answer to it
                // does, is looked at for the contact as over the service: an answer from a key that was a partner already
                // was handed over as any message from that partner, and the contact of the poke it answered waited on (the
                // field test of 13 December 2026).
                $body = is_array($entry['body'] ?? null) ? $entry['body'] : null;
                $data = $body['data'] ?? null;
                $step = (is_array($data) && array_key_exists('aamio_pair', $data)) || is_string($body['post'] ?? null);
                if (!$step || $this->carriedContact($entry)) {
                    $ready[] = $entry;
                }
            } elseif (array_key_exists($entry['from_key'], $this->lanRoutesNow())) {
                if ($this->carriedContact($entry)) {
                    $ready[] = $entry;
                }
            } else {
                // The key of a scope in it comes out before it goes to the archive, and nothing is kept from it.
                $this->carriedScope($entry);
                $this->carriedWithheld($entry);
            }
        }

        return $ready;
    }

    /**
     * A message from a live contact that came over the transport that carries lan: looked at as one over the service is,
     * for the contact it opens and the pairing it moves. false when contacts.json could not be written, and the message
     * waits. The message is taken by reference: what a step of a pairing was is put in its place, as over the service, and
     * a copy handed the step over as it came (step 4c of first contact).
     */
    private function carriedContact(array &$entry): bool
    {
        if (!is_array($entry['body'] ?? null)) {
            return true;
        }

        return $this->contactSafely((object) ['label' => $entry['channel'] ?? 'lan', 'w' => null], $entry, (string) $entry['from_key']);
    }

    private function carriedWithheld(array $entry): void
    {
        $archived = $this->archiveCarried($entry);
        try {
            $this->transportService()->taken([$entry['mark']]);
        } catch (\Throwable $error) {
            $this->logged('transports: ' . $entry['mark'] . ' could not be marked as dealt with: ' . $error->getMessage());
        }
        $this->noteTrouble($entry['channel'], 'removed_key', 'A message came over ' . $entry['channel'] . ' from a key that has since left the address book. It is not handed over' . ($archived ? '; the archive has it' : '') . '.');
    }

    /** The row of a message that came over a transport, as read writes one for a message over HTTPS: true when it was written. */
    private function archiveCarried(array $entry): bool
    {
        if (!$this->archiveEnabled) {
            return false;
        }
        try {
            return $this->archive('transport-' . $entry['channel'], ['kind' => 'received'] + $entry);
        } catch (\Throwable $error) {
            $this->noteTrouble($entry['channel'], 'archive_failed', 'a message that came over ' . $entry['channel'] . ' was handed over and could not be written to the archive: ' . (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage() . '. The archive does not have it.');

            return false;
        }
    }

    /**
     * What a read hands over that came over a transport: written to the archive and the trace, and then taken out of
     * the carrier state. The trace is where the next message to that partner takes its seen from, as a read records a
     * message over HTTPS there. A message over a transport went past it, so seen never named one, and aamio trace showed
     * nothing of it (the exchange over one local network of 16 November 2026).
     */
    private function carriedHandedOver(array &$collected): void
    {
        $marks = [];
        foreach ($collected as $at => $entry) {
            if (!isset($entry['mark'])) {
                continue;
            }
            $collected[$at]['archived'] = $this->archiveCarried($entry);
            $marks[] = $entry['mark'];
            if (($entry['verified'] ?? false) === true && ($entry['from_key'] ?? null)) {
                $this->traceSafely('received', fn (): ?string => $this->traceReceived((string) $entry['channel'], null, $entry));
            }
        }
        if ($marks === []) {
            return;
        }
        try {
            $this->transportService()->taken($marks);
        } catch (\Throwable $error) {
            $this->noteTrouble('transports', 'not_taken', count($marks) . ' message(s) that came over a transport were handed over and could not be marked as taken: ' . $error->getMessage() . '. They may come again, with the same mark.');
        }
    }

    // ------------------------------------------------------------ receipt --

    /**
     * Why a service's answer is not a receipt for the thread at $w, or null when
     * it is one: the v1 schema, the address that was asked for, its times, one
     * line in order for every message it counts, and a root its commitment
     * names. The same check as aamio-js's and aamio-python's, with the same words.
     */
    public static function receiptFault(mixed $data, string $w): ?string
    {
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return 'it is not an object';
        }
        if (($data['schema'] ?? null) !== 'aamio-receipt-v1') {
            return 'its schema is ' . json_encode($data['schema'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', not aamio-receipt-v1';
        }
        if (($data['w'] ?? null) !== $w) {
            return 'it is for ' . json_encode($data['w'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', not for ' . $w . ', the address asked for';
        }
        foreach (['created_at', 'expire_at', 'issued_at'] as $field) {
            if (!is_int($data[$field] ?? null) || $data[$field] < 0) {
                return 'its ' . $field . ' is not a time';
            }
        }
        $messages = $data['messages'] ?? null;
        if (!is_array($messages) || !array_is_list($messages)) {
            return 'it has no list of messages';
        }
        if (!is_int($data['count'] ?? null) || $data['count'] !== count($messages)) {
            return 'it counts ' . json_encode($data['count'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' messages and has ' . count($messages) . ' lines';
        }
        $previous = 0;
        foreach ($messages as $index => $m) {
            $fine = is_array($m) && is_int($m['seq'] ?? null) && $m['seq'] > $previous && is_int($m['at'] ?? null) && $m['at'] >= 0
                && is_string($m['sha256'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $m['sha256']) === 1
                && (($m['from'] ?? null) === null || is_string($m['from']));
            if (!$fine) {
                return 'line ' . ($index + 1) . ' is not a message line in order';
            }
            $previous = $m['seq'];
        }
        if (!is_string($data['root'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $data['root']) !== 1) {
            return 'its root is not a sha256 in hex';
        }
        if (($data['commitment'] ?? null) !== 'sha256:' . $data['root']) {
            return 'its commitment is not sha256: and its root';
        }
        // The signers are the lines' own: the service lists each key that signed
        // a line, once. One that left a signer out was signed as if nobody had
        // signed (a review of 10 November 2026).
        $keys = $data['keys'] ?? null;
        if (!is_array($keys) || !array_is_list($keys) || array_filter($keys, static fn ($key): bool => !is_string($key)) !== [] || count(array_unique($keys)) !== count($keys)) {
            return 'its keys are not a list of keys';
        }
        $signers = array_values(array_unique(array_filter(array_map(static fn (array $m) => $m['from'] ?? null, $messages), 'is_string')));
        sort($signers);
        $listed = $keys;
        sort($listed);
        if ($listed !== $signers) {
            return 'its keys are not the signers of its lines';
        }

        return null;
    }

    public function receipt(string $label = 'inbox', bool $anchor = false): array
    {
        $channel = $this->channels[$label] ?? null;
        if ($channel === null) {
            throw new CodedInvalidArgument('unknown_channel', 'no such channel: ' . $label);
        }
        $taken = $this->client->receipt($channel->w, $channel->readKey);
        if ($taken['status'] !== 200) {
            throw new CodedRuntime('receipt_failed', 'receipt failed: ' . $taken['status'] . ' ' . json_encode($taken['body']));
        }
        $data = $taken['body'];
        // Checked as a receipt for this channel before anything is compared,
        // signed or anchored: one for another address, and one that counted
        // seven messages and listed one, were signed with root_adds_up true (a
        // review of 10 November 2026).
        $fault = self::receiptFault($data, $channel->w);
        if ($fault !== null) {
            throw new CodedRuntime('receipt_failed', 'receipt failed: the service\'s answer is not a receipt for this channel: ' . $fault . '. Nothing was compared, signed or anchored.');
        }
        // What this process read counts only for the thread it was read on. After
        // the service restarted, a new thread at the same address was compared
        // with what was read of the old one, and its signer named as checked here.
        $sameThread = is_string($data['instance'] ?? null) && $channel->observedInstance !== null
            ? $channel->observedInstance === $data['instance']
            : $channel->observedCreatedAt !== null && $channel->observedCreatedAt === $data['created_at'] && ($channel->observedExpireAt === null || $channel->observedExpireAt === $data['expire_at']);
        $earlier = $channel->observed !== [] && !$sameThread ? ['instance' => $channel->observedInstance, 'created_at' => $channel->observedCreatedAt, 'expire_at' => $channel->observedExpireAt] : null;
        $which = static fn (array $thread): string => (is_string($thread['instance'] ?? null) ? 'instance ' . $thread['instance'] . ', ' : 'the one ') . 'opened at ' . ($thread['created_at'] ?? '?') . ' and expiring at ' . ($thread['expire_at'] ?? '?');
        $entries = $sameThread ? array_values($channel->observed) : [];
        usort($entries, static fn (array $a, array $b): int => $a['seq'] <=> $b['seq']);
        $held = count($entries);
        $comparable = $held === (int) $data['count'];
        $ours = '';
        foreach ($entries as $e) {
            $ours .= sprintf("%d\t%d\t%s\t%s\n", $e['seq'], $e['at'], $e['sha256'], is_string($e['from']) ? ($e['from'] ?: '-') : '-');
        }
        // A signer is named only for a row this process checked and the receipt
        // lists as it was read: the same seq, time, hash and signer. A row read
        // on a thread the fields cannot tell from this one is not taken for it
        // (a review of 10 November 2026).
        $listedBySeq = [];
        foreach ($data['messages'] as $line) {
            $listedBySeq[(int) $line['seq']] = $line;
        }
        $asListed = static function (array $entry) use ($listedBySeq): bool {
            $line = $listedBySeq[(int) $entry['seq']] ?? null;

            return $line !== null && $line['at'] === $entry['at'] && $line['sha256'] === $entry['sha256'] && (($line['from'] ?? null) ?: null) === (($entry['from'] ?? null) ?: null);
        };
        $verifiedKeys = array_values(array_unique(array_column(array_filter($entries, static fn (array $entry): bool => $entry['verified'] && is_string($entry['from_key']) && $asListed($entry)), 'from_key')));
        $claims = (array) ($data['keys'] ?? []);
        $unverifiedKeys = array_values(array_filter($claims, static fn ($key): bool => !in_array($key, $verifiedKeys, true)));
        $attestation = sprintf("aamio-receipt-v1\n%s\n%s\n%d\n%d", $channel->w, $data['root'], $data['count'], $data['issued_at'] ?? 0);
        $result = [
            'label' => $label, 'w' => $channel->w, 'root' => $data['root'], 'commitment' => $data['commitment'] ?? null, 'count' => $data['count'],
            'keys' => array_map(fn ($key) => in_array($key, $verifiedKeys, true) ? ($this->nameForKey($key) ?? $key) : $key, $claims),
            'keys_unverified_count' => count($unverifiedKeys), 'keys_service_claim_only' => $unverifiedKeys, 'held_locally' => $held,
            'root_adds_up' => $taken['check']['root_adds_up'], 'local_root_matches' => $comparable ? hash('sha256', $ours) === $data['root'] : ($held > (int) $data['count'] ? false : null),
            'issued_at' => $data['issued_at'] ?? null, 'expire_at' => $data['expire_at'] ?? null, 'gate_hash' => $data['gate_hash'] ?? null,
            'attestation' => ['key' => $this->keys->public, 'over' => $attestation, 'sig' => $this->keys->sign($attestation)],
        ];
        if ($comparable) {
            $result['local_differences'] = [];
            foreach ($data['messages'] ?? [] as $message) {
                $observed = $channel->observed[$message['seq']] ?? [];
                $fields = array_values(array_filter(['at', 'sha256', 'from'], static fn (string $field): bool => ($observed[$field] ?? null) !== ($message[$field] ?? null)));
                if ($fields !== []) { $result['local_differences'][] = ['seq' => $message['seq'], 'fields' => $fields]; }
            }
            $result['signers_not_verified_locally'] = array_values(array_column(array_filter($entries, static fn (array $entry): bool => !empty($entry['from']) && !$entry['verified']), 'seq'));
        }
        if ($held > (int) $data['count']) {
            $result['local_check'] = 'Mismatch: the receipt counts fewer messages than this process read. The thread was replaced or the service lost messages.';
        } elseif (!$comparable) {
            $result['local_check'] = sprintf('Not compared: this process holds %d of the %d messages the receipt counts.', $held, $data['count'])
                . ($earlier !== null ? ' What this process read at this address was on another thread, ' . $which($earlier) . '; this receipt is for ' . $which($data) . ', so none of that counts here.' : '')
                . ' root_adds_up checks arithmetic only; our signature records what was fetched, not that its claims are true. Take the receipt in the process that read the messages for the independent comparison.';
        }
        if ($anchor) {
            $idem = substr(Codec::sha256hex('aamio-listen:' . $this->keys->hash . ':' . $data['root']), 0, 32);
            $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'verifyum_anchor_commitment', 'arguments' => ['commitment' => 'sha256:' . $data['root'], 'idempotency_key' => $idem]]];
            [$status, $reply] = Http::call('POST', $this->verifyum, Codec::json($message), ['Content-Type' => 'application/json', 'MCP-Protocol-Version' => '2025-11-25'], 40, true);
            $tool = is_array($reply) && is_array($reply['result'] ?? null) ? $reply['result'] : null;
            $text = $tool !== null ? ($tool['content'][0]['text'] ?? null) : null;
            $proof = is_string($text) ? json_decode($text, true) : null;
            // A proof is a 200 with a proof_id from a tool that did not answer
            // with an error: one that named a proof_id in its error was shown as
            // a proof (a review of 10 November 2026).
            $toolError = $tool !== null && ($tool['isError'] ?? false) === true;
            // A proof_id of blanks names no proof (a review of 10 November 2026).
            $made = $status === 200 && !$toolError && is_array($proof) && is_string($proof['proof_id'] ?? null) && trim($proof['proof_id']) !== '';
            $result['anchor'] = $made ? $proof : ['error' => $status, 'detail' => $toolError && is_string($text) ? $text : $reply];
        }
        // Taken, and anchored when that was asked: a record of it that cannot
        // be written is said beside it.
        $archiveError = $this->archiveDone($label, ['kind' => 'receipt', 'at' => time(), 'result' => $result], 'the receipt for ' . $label);
        if ($archiveError !== null) {
            $result['archive_error'] = $archiveError;
        }

        return $result;
    }

    public function close(): void
    {
        if ($this->ownsHome) {
            $this->stopTransports();
            // The local status says stopped as this owner's last write: after the transports have stopped, so that
            // a reader who sees it finds the home free a moment later, and while the home is still this process's.
            $this->monitor?->close();
        }
        // Only what this runtime took. Closed a second time, after another
        // runtime in this process had taken the home, it deleted that one's
        // pid file: the two share a pid, so the pid could not tell them apart
        // (a review, 30 September 2026).
        if (!$this->ownsHome) {
            return;
        }
        // PHP has no background threads here, so there is nothing to wait for:
        // when this returns, nothing else in this process is reading.
        $this->homeReleased = true;
        try {
            $held = $this->loadJson('lock', null);
            if (is_array($held) && ($held['pid'] ?? null) === getmypid()) {
                @unlink($this->path('lock'));
            }
        } finally {
            // After the pid file, so a runtime that takes the lock the moment
            // it is free finds no pid file of this one's to wonder about. And
            // whatever the pid file said, the lock and the home go back.
            $this->letGoOfOwnerLock();
            unset(self::$lockedHomes[realpath($this->home) ?: $this->home]);
            $this->ownsHome = false;
        }
    }
}
