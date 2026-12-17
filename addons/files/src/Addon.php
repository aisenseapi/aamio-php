<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * Invoke the enabled contract-2 add-on through the core, with its normal argument parsing and deadline: aamio --home
 * HOME addon files COMMAND ..., as the Python edition runs python -m aamio. Its standard input is empty, so it never
 * takes a line the owner types for the question on the terminal.
 */
final class Addon
{
    public const TIMEOUT = 40;

    public function __construct(public readonly string $home, public readonly string $bin)
    {
    }

    public function call(string $command, string ...$args): array
    {
        $scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aamio-files-call-' . bin2hex(random_bytes(6));
        if (!@mkdir($scratch, 0700)) {
            throw new TransferError('Tillegget svarte ikke: fant ingen plass til svaret i ' . sys_get_temp_dir());
        }
        $out = $scratch . DIRECTORY_SEPARATOR . 'out';
        $err = $scratch . DIRECTORY_SEPARATOR . 'err';
        try {
            $process = @proc_open([PHP_BINARY, $this->bin, '--home', $this->home, 'addon', 'files', $command, ...$args],
                [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);
            if (!is_resource($process)) {
                throw new TransferError('Tillegget svarte ikke: ' . (error_get_last()['message'] ?? 'kunne ikke startes'));
            }
            $until = hrtime(true) / 1e9 + self::TIMEOUT;
            $code = null;
            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $code = (int) $status['exitcode'];
                    break;
                }
                if (hrtime(true) / 1e9 >= $until) {
                    proc_terminate($process);
                    proc_close($process);
                    throw new TransferError('Tillegget svarte ikke: aamio addon files ' . $command . ' brukte mer enn ' . self::TIMEOUT . ' sekunder.');
                }
                usleep(20000);
            }
            proc_close($process);
            $stdout = (string) @file_get_contents($out);
            $stderr = (string) @file_get_contents($err);
        } finally {
            @unlink($out);
            @unlink($err);
            @rmdir($scratch);
        }
        try {
            $answer = PyJson::parse(PyJson::checkedUtf8($stdout, true));
        } catch (JsonError) {
            throw new TransferError(trim($stderr) !== '' ? trim($stderr) : 'Fikk ikke JSON fra tillegget. Er files aktivert?');
        }
        if ($code !== 0) {
            // The add-on answers agents in English, over MCP too; on the terminal its refusals are said in Norwegian.
            $reason = Files::isObject($answer) ? ($answer['reason'] ?? null) : null;
            $said = is_string($reason) && isset(Transfer::REFUSED[$reason]) ? Transfer::REFUSED[$reason] : null;
            $fix = null;
            foreach (Files::isObject($answer) ? ['fix', 'error'] : [] as $field) {
                if (is_string($answer[$field] ?? null) && $answer[$field] !== '') {
                    $fix = $answer[$field];
                    break;
                }
            }
            $message = $said ?? $fix ?? 'Tillegget avslo kallet.';
            // Only for the offer: the same answer to a later call comes after the partner has heard of the file.
            if ($command === 'offer' && in_array($reason, Transfer::NOT_OFFERED, true)) {
                throw new Refused($message);
            }
            throw new TransferError($message);
        }

        return is_array($answer) ? $answer : [];
    }
}
