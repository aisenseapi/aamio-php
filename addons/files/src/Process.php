<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * Contract 2: one request per process, no network and no access to the aamio identity. The core runs process.php for
 * each call, with one request on standard input and one answer on standard output:
 *
 *     kind    command | tool | probe
 *     name    offer | inspect | pack | save | aamio_addon_files_inspect
 *
 * An answer is {"result": …, "exit_code": n, "is_error": bool}. The same as aamio-python's aamio_files.process, check
 * for check, so the editions answer every request alike.
 */
final class Process
{
    public const NAME = 'files';

    /** The version the manifest says, which the probe answers with. */
    public static function version(): string
    {
        static $version = null;
        if ($version === null) {
            $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/aamio-addon.json'), true);
            $version = (string) ($manifest['version'] ?? '');
        }

        return $version;
    }

    public static function result(mixed $value, int $code = 0): array
    {
        return ['result' => $value, 'exit_code' => $code, 'is_error' => $code !== 0];
    }

    public static function refused(string $reason, string $fix): array
    {
        return self::result(['reason' => $reason, 'fix' => $fix], 2);
    }

    /** $args[$key], as Python's args[key] gives it: a KeyError when it is not there, a TypeError when $args is no mapping. */
    private static function argument(mixed $args, string $key): mixed
    {
        if (!Files::isObject($args) || !array_key_exists($key, $args)) {
            throw new BadInput($key);
        }

        return $args[$key];
    }

    /** A path as Python's Path(value) takes it: a string, never a number or nothing. */
    private static function path(mixed $value): string
    {
        if (!is_string($value)) {
            throw new BadInput('path');
        }

        return $value;
    }

    /** The offer as json.loads reads it from a string, never from anything else. */
    private static function offerOf(mixed $text): mixed
    {
        if (!is_string($text)) {
            throw new BadInput('offer');
        }

        return PyJson::parse(PyJson::checkedUtf8($text, true));
    }

    /** The first 32769 bytes of the packet file, as Python's open(...).read(32769) takes them. */
    private static function readPacket(string $file): string
    {
        clearstatcache(true, $file);
        if (!file_exists($file)) {
            throw FileIo::missing($file);
        }
        if (is_dir($file)) {
            throw PHP_OS_FAMILY === 'Windows' ? FileIo::denied($file) : new FileIo(sprintf("[Errno 21] Is a directory: '%s'", $file));
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw FileIo::said('could not open', $file);
        }
        try {
            $raw = '';
            while (strlen($raw) < 32769 && !feof($handle)) {
                $chunk = fread($handle, 32769 - strlen($raw));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $raw .= $chunk;
            }

            return $raw;
        } finally {
            fclose($handle);
        }
    }

    public static function handle(mixed $request): array
    {
        try {
            // 2, or 2.0, which Python's != 2 takes as the same number; never true, which it takes as 1.
            $contract = Files::isObject($request) ? ($request['aamio_addon'] ?? null) : null;
            if (!($contract === 2 || (is_float($contract) && $contract === 2.0))) {
                return self::refused('contract', 'Use AAMIO add-on contract 2.');
            }
            $kind = $request['kind'] ?? null;
            $name = $request['name'] ?? null;
            if ($kind === 'probe') {
                return self::result(['ok' => true, 'aamio_addon' => 2, 'name' => self::NAME, 'version' => self::version()]);
            }
            if ($kind === 'tool' && $name === 'aamio_addon_files_inspect') {
                $name = 'inspect';
            } elseif ($kind !== 'command') {
                return self::refused('unknown_call', 'Use a command or tool from the files manifest.');
            }
            if (!array_key_exists('arguments', $request)) {
                throw new BadInput('arguments');
            }
            $args = $request['arguments'];
            if ($name === 'offer') {
                return self::result(Files::offer(self::path(self::argument($args, 'path'))));
            }
            if ($name === 'inspect' || $name === 'pack' || $name === 'save') {
                $agreement = Files::inspect(self::offerOf(self::argument($args, 'offer')));
                if ($name === 'inspect') {
                    return self::result($agreement);
                }
                if ($name === 'pack') {
                    return self::result(Files::pack(self::path(self::argument($args, 'path')), $agreement));
                }
                $raw = self::readPacket(self::path(self::argument($args, 'packet')));
                if (strlen($raw) > 32768) {
                    return self::refused('packet_limit', 'Use a packet JSON file of at most 32768 bytes.');
                }
                // The folder is looked at after the packet, as in aamio-python, where store resolves it last.
                $packet = PyJson::parse(PyJson::decode($raw));

                return self::result(Files::store($agreement, $packet, self::argument($args, 'directory')));
            }

            return self::refused('unknown_call', 'See aamio addon files --help.');
        } catch (Invalid $error) {
            return self::refused($error->reason, $error->getMessage());
        } catch (FileIo $error) {
            return self::refused('file_io', 'Check the chosen local path, permissions and filesystem. ' . $error->getMessage());
        } catch (BadInput|JsonError|\TypeError|\ValueError $error) {
            return self::refused('invalid_input', 'Check the command arguments and the UTF-8 JSON offer and packet.');
        }
    }

    /** One request from standard input, its answer on standard output, and the answer's exit code. */
    public static function main($input = STDIN, $output = STDOUT): int
    {
        $raw = stream_get_contents($input);
        try {
            // Standard input is text, as Python's json.load reads it: UTF-8, with a byte order mark read as a character.
            $request = PyJson::parse(PyJson::checkedUtf8((string) $raw, false));
        } catch (JsonError) {
            $request = null;
        }
        $answer = self::handle($request);
        fwrite($output, PyJson::ascii($answer) . "\n");

        return $answer['exit_code'];
    }
}
