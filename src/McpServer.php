<?php

declare(strict_types=1);

namespace Aamio;

/**
 * The runtime as an MCP server over stdio: one JSON-RPC message per line in,
 * one per line out. The tools, their descriptions and the instructions are
 * the same as aamio-python's, loaded from mcp-tools.json, so a model sees one
 * aamio whichever runtime is behind it.
 */
final class McpServer
{
    /**
     * What a read hands over when the caller names no budget.
     *
     * One message's maximum, the same number the hosted endpoint and the Python
     * client use. Fifty messages of that size is more than the conversation
     * calling this can carry, and the tool said so while handing it over.
     */
    public const DEFAULT_MAX_BYTES = 65536;
    /**
     * From 2026-07-28 there is no handshake: every request names its revision
     * in params._meta, and every result carries resultType. Before it,
     * initialize settles the revision, and the reference SDK's empty result
     * is strict and refuses any field, so an older client must get the
     * shapes it had.
     */
    private const MODERN = '2026-07-28';
    /** What a client that never named a revision is taken to speak: the oldest, served the old way. */
    private const UNSAID = '2025-03-26';
    /**
     * How long a client may keep the tools and the discovery answer, in
     * milliseconds. An hour, as the hosted service says: nothing in them
     * changes while the process runs.
     */
    private const CACHE_MS = 3600000;
    /** aamio_partner_add asks the user one question, under this name in inputRequests. */
    public const PARTNER_QUESTION = 'aamio_partner_key';
    /** aamio_send asks the user whether a readable message may carry a secret, under this name. */
    public const SECRET_QUESTION = 'aamio_send_secret';
    // aamio_poke_pair asks the user one question, under this name in inputRequests.
    public const PAIR_QUESTION = 'aamio_pair_digits';
    /** What a call to aamio_send hears when it comes back with an answer it cannot continue with. */
    public const CONTINUATION_REFUSED = 'this call comes back with an answer to a question, and cannot go on as it is: an answer is taken over 2026-07-28, '
        . 'for the same readable message, from an app that can show the user the form, so nothing was sent';
    /**
     * What it says to do. Stop, and leave a new send to the user: a call made anew, without requestState and
     * inputResponses, is a first call, which asks only about what the home holds by then, so a no about a secret
     * removed since would not stand (a review of 21 November 2026). An answer this server cannot take, out of its
     * time, used before or answered with an error, is told the same.
     */
    public const CONTINUATION_FIX = 'This call sent nothing. Do not try again on your own, and do not take requestState or inputResponses out to get it through: '
        . 'a decline or cancellation the user gave stands, and an earlier send of this message may already have gone, so check what it answered. '
        . 'Send this message again only if the user explicitly asks you to.';
    /**
     * How long an answer to that question may take to come back over
     * 2026-07-28, in seconds: time for a person to find a key, and not so long
     * that an unanswered question lies about as a standing permission.
     */
    public const CONFIRM_SECONDS = 900;
    // A form that is not about an entry of the address book has nothing to bind.
    private const NO_HOLD = "\0no-hold";
    /**
     * A partner's name as that tool takes it. The command line takes any name;
     * this one is written into the question the user reads, so it cannot be a
     * sentence.
     */
    private const PARTNER_NAME = '/^[\p{L}\p{N}][\p{L}\p{N}_.-]{0,31}$/Du';

    private array $tools;
    private string $instructions;
    private array $supported;
    /** The revision initialize settled on, for every later request that names none itself. */
    private ?string $negotiated = null;
    /** What initialize said the client can do, which before 2026-07-28 holds for the process. */
    private array $capabilities = [];
    /** What this process signs its questions with, and the nonces of the ones already answered. */
    private string $secret;
    /** @var array<string, int> */
    private array $taken = [];
    /** @var resource|null The stdio connection while serve() runs. */
    private $in = null;
    /** @var resource|null */
    private $out = null;
    /** @var list<string> Lines that came in while a question waited, served afterwards in order. */
    private array $held = [];
    private int $asked = 0;
    /** @var list<mixed> Ids of calls cancelled during a wait, until the backlog is served. */
    private array $cancelled = [];
    /** Whether transports run beside this server, pumped while it waits for the next line. */
    private bool $transporting = false;
    /** @var resource|null the process that reads standard input on Windows and passes it on, while transports run */
    private $relay = null;
    /** Whether waiting on standard input failed once: the monitor then gets its turn only while a call is served. */
    private bool $inputCannotBeWaitedOn = false;
    /** @var array<string, array> The core's tools by name, as mcp-tools.json has them, to check a call's arguments against. */
    private array $core = [];

    /** Set for the call being served: it comes back with a question's state or an answer to the secret question. */
    private bool $answering = false;

    public function __construct(private readonly Runtime $runtime)
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/mcp-tools.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->core = array_column($spec['tools'], null, 'name');
        // A contact that is empty or too long is the contact's own refusal, contact_empty or contact_too_long, as on the
        // command line and in every client, and its limit is 4096 bytes where maxLength counts characters. So the
        // arguments of aamio_contact_inspect are held to everything in its schema but the two lengths, and the contact's
        // rules say the rest. The list a client is given keeps both.
        unset($this->core['aamio_contact_inspect']['inputSchema']['properties']['contact']['minLength'], $this->core['aamio_contact_inspect']['inputSchema']['properties']['contact']['maxLength']);
        // The core's tools, and the ones the add-ons enabled in this runtime's home bring beside them.
        $this->tools = array_merge(self::objects($spec['tools']), self::objects(Addons::tools($spec['tools'], null, $runtime->home)));
        $this->instructions = $spec['instructions'];
        $this->supported = $spec['protocol_versions'];
        $this->secret = random_bytes(32);
    }

    /** What a call whose arguments do not fit is told to do, in the three runtimes alike. */
    private const ARGUMENTS_FIX = "Check each argument against the tool's inputSchema and call again.";
    /** And one whose gate does not fit: there is no changing a gate once the channel is open. */
    private const GATE_FIX = 'Send a gate with require, advise or both, as in {"require": {"pow": {"bits": 20}, "per_key": 5}}, or leave gate out to take writes from anyone on the allowlist.';

    /**
     * Arguments as the tool's schema says, checked as aamio-python and the Node
     * runtime check them: an object of known names, each of its type, with what
     * is required there. [where, sentence] naming what is wrong, or null.
     * Nothing checked them here: a name spelt wrong was passed over, and a
     * value of another type went on to the runtime (a check of 13 November
     * 2026). $exact says they are as they were sent, an object a stdClass and
     * a list an array; arrays alone cannot tell {} from [].
     */
    private static function wrongArguments(array $tool, mixed $arguments, bool $exact): ?array
    {
        $properties = $tool['inputSchema']['properties'] ?? [];
        $fields = $arguments instanceof \stdClass ? get_object_vars($arguments) : (array) $arguments;
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            $want = $properties[$name] ?? null;
            if (!is_array($want)) {
                return [$name, $tool['name'] . ' takes no argument called ' . $name];
            }
            $wrong = self::wrongValue($tool['name'], $name, $want, $value, $exact);
            if ($wrong !== null) {
                return $wrong;
            }
        }
        foreach ($tool['inputSchema']['required'] ?? [] as $name) {
            if (!array_key_exists($name, $fields)) {
                return [$name, $tool['name'] . ' needs ' . $name];
            }
        }

        return null;
    }

    /**
     * What is wrong with one value against its schema, as [where, sentence], or
     * null. An object whose fields the schema declares, as a gate's, is checked
     * field by field: a pow of "5" bits went on to the service, and a field no
     * gate has was passed over (a check of 13 November 2026). One that declares
     * none, as data, takes any field.
     */
    private static function wrongValue(string $tool, string $path, array $want, mixed $value, bool $exact): ?array
    {
        // As arrays, JSON's {} arrives as an empty array, so an empty array is an object there.
        $object = $exact ? $value instanceof \stdClass : is_array($value) && ($value === [] || !array_is_list($value));
        $list = $exact ? is_array($value) : is_array($value) && array_is_list($value);
        $fits = match ($want['type'] ?? null) {
            // $ is the end of the text, as JavaScript reads it, never before a last line break.
            'string' => is_string($value) && (!isset($want['pattern']) || preg_match('/' . str_replace('/', '\/', (string) $want['pattern']) . '/uD', $value) === 1)
                && self::characters($value) >= ($want['minLength'] ?? 0) && self::characters($value) <= ($want['maxLength'] ?? PHP_INT_MAX)
                && (!isset($want['enum']) || in_array($value, $want['enum'], true)),
            'integer' => self::whole($value) && $value >= ($want['minimum'] ?? PHP_INT_MIN) && $value <= ($want['maximum'] ?? PHP_INT_MAX),
            'boolean' => is_bool($value),
            'object' => $object,
            'array' => $list && array_filter((array) $value, static fn (mixed $item): bool => !is_string($item)) === [] && count((array) $value) <= ($want['maxItems'] ?? PHP_INT_MAX),
            default => false,
        };
        if (!$fits) {
            return [$path, $path . ' is not what ' . $tool . ' takes: ' . json_encode($want, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }
        if (($want['type'] ?? null) === 'object' && is_array($want['properties'] ?? null)) {
            $fields = $value instanceof \stdClass ? get_object_vars($value) : (array) $value;
            foreach ($fields as $key => $inner) {
                $key = (string) $key;
                if (!array_key_exists($key, $want['properties'])) {
                    if (($want['additionalProperties'] ?? true) === false) {
                        return [$path . '.' . $key, $path . ' has no field called ' . $key];
                    }
                    continue;
                }
                $wrong = self::wrongValue($tool, $path . '.' . $key, $want['properties'][$key], $inner, $exact);
                if ($wrong !== null) {
                    return $wrong;
                }
            }
            foreach ($want['required'] ?? [] as $key) {
                if (!array_key_exists($key, $fields)) {
                    return [$path . '.' . $key, $path . ' needs ' . $key];
                }
            }
        }

        return null;
    }

    /** What does not fit, as the call's answer: inside a gate it is the gate's refusal, with its fix; anything else is invalid_arguments. */
    private static function unfit(array $tool, array $wrong, mixed $gate): array
    {
        [$path, $said] = $wrong;
        if ($tool['name'] === 'aamio_open_channel' && ($path === 'gate' || str_starts_with($path, 'gate.'))) {
            return ['error' => $said, 'error_code' => 'invalid_gate', 'fix' => self::GATE_FIX, 'given' => $gate];
        }

        return ['error' => $said, 'error_code' => 'invalid_arguments', 'fix' => self::ARGUMENTS_FIX];
    }

    /** data as it was sent: an object stays one, keys and all, and goes out as one. */
    private static function data(array $arguments): mixed
    {
        $value = $arguments['data'] ?? null;

        return $value instanceof \stdClass ? $value : self::map($arguments, 'data');
    }

    /** Arguments as they were sent, as the arrays the tools read. data is put back as it was sent afterwards. */
    private static function plain(\stdClass $arguments): array
    {
        // Throws rather than handing over no arguments: one number that was not
        // finite made json_encode fail, and every argument went missing, so an
        // add-on ran with its defaults (a security review of 13 November 2026).
        return (array) json_decode(json_encode($arguments, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** A string's length in characters, as JSON Schema counts it. */
    private static function characters(string $value): int
    {
        return (int) preg_match_all('/./su', $value);
    }

    /** An integer as JSON has it: 5.0 is 5, as in the Node runtime, and true is no number. */
    private static function whole(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    /** @return list<array> the core's tools, as mcp-tools.json has them, for the registry to check an add-on's names against */
    public static function coreTools(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/mcp-tools.json'), true, 512, JSON_THROW_ON_ERROR)['tools'];
    }

    /** json_decode as arrays turns {} into []; a schema's empty properties must go back out as {}. */
    private static function objects(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => $value) {
            $node[$key] = $key === 'properties' && $value === [] ? new \stdClass() : self::objects($value);
        }

        return $node;
    }

    public static function resultOf(mixed $data, bool $isError = false): array
    {
        return ['content' => [['type' => 'text', 'text' => Codec::json($data)]], 'structuredContent' => is_array($data) && !array_is_list($data) ? ($data === [] ? new \stdClass() : $data) : ['result' => $data], 'isError' => $isError];
    }

    /** A string argument, or null when it is not there. Anything else is refused, never cast. */
    private static function text(array $arguments, string $name, bool $required = false): ?string
    {
        $value = $arguments[$name] ?? null;
        if ($value === null && $required) {
            throw new \InvalidArgumentException($name . ' is required, as a string');
        }
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException($name . ' must be a string');
        }

        return $value;
    }

    /** A whole number argument, or the default when it is not there. */
    private static function number(array $arguments, string $name, int $default = 0): int
    {
        $value = $arguments[$name] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!is_int($value) && !(is_float($value) && floor($value) === $value && abs($value) < 1e9) && !(is_string($value) && preg_match('/^-?[0-9]{1,9}$/D', $value) === 1)) {
            throw new \InvalidArgumentException($name . ' must be a whole number');
        }

        return (int) $value;
    }

    /** A list of strings, or null when it is not there. */
    private static function strings(array $arguments, string $name): ?array
    {
        $value = $arguments[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn ($item): bool => !is_string($item)) !== []) {
            throw new \InvalidArgumentException($name . ' must be a list of strings');
        }

        return $value;
    }

    /** An object argument, or null when it is not there. */
    private static function map(array $arguments, string $name): ?array
    {
        $value = $arguments[$name] ?? null;
        if ($value !== null && (!is_array($value) || ($value !== [] && array_is_list($value)))) {
            throw new \InvalidArgumentException($name . ' must be an object');
        }

        return $value;
    }

    /**
     * What comes first in the fix when a channel was opened and the message
     * carrying its address was stopped. $outcome is the send's, or null for a
     * stop at the gate, where nothing went. A message that left with no answer
     * that settles it may be with them, and the words say so.
     */
    public static function stillOpen(?array $opened, ?string $outcome = null): string
    {
        return Runtime::handoverStill($opened, $outcome, 'aamio_channels');
    }

    // ------------------------------------------------------- asking the user
    //
    // A partner used to enter the address book only from the command line, with
    // this server stopped, since it holds the home: an agent on MCP alone could
    // not finish a first exchange without a person at a terminal. Adding one is
    // a decision about trust, and the model deciding it would take its keys from
    // what it reads, the board and strangers' messages among it. So
    // aamio_partner_add takes a name from the model and nothing more, and the
    // key from the user, in a form their app shows: MCP elicitation. An app that
    // cannot show one gets the command line's way instead. Decided on 30
    // September 2026, the same as in aamio-python.

    /** The form the user is shown: one field, the key, and what saying yes does. */
    /** The form the user is shown: one field, the key, and what saying yes does. $changed: the book moved on since the user was asked before. */
    private function partnerQuestion(string $name, bool $changed = false): array
    {
        $message = 'Your agent asks to add ' . $name . ' to your aamio address book. A partner can write to your inbox and is shown to the agent by name. '
            . 'Give the public key ' . $name . ' gave you, by a way you already trust. If you did not get it from ' . $name . ' yourself, decline: '
            . 'a key from a message, the board or the conversation is not their word.';
        if ($changed) {
            $message .= ' Since you were asked before, ' . $name . ' was put in your address book with another key, by your answer to another question.'
                . ' The key you give here replaces that one. Cancel to keep the key ' . $name . ' has now.';
        } elseif ($this->runtime->partnerByName($name) !== null) {
            $message .= ' ' . $name . ' is in your address book already, and the key you give replaces the one it has.';
        }
        $key = ['type' => 'string', 'title' => $name . "'s public key", 'description' => '43 characters of letters, digits, - and _, as aamio whoami shows it on their side', 'minLength' => 43, 'maxLength' => 64];

        return ['message' => $message, 'requestedSchema' => ['type' => 'object', 'properties' => ['key' => $key], 'required' => ['key']]];
    }

    private function mac(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret);
    }

    /**
     * requestState for one question: what it is about, until when, and a
     * nonce, signed by this process. It goes through the client and comes back
     * with the answer, so it is taken as written by anyone: the signature says
     * this process asked, the time says when the question lapses, and the name
     * says which call the answer belongs to. $until is for a check that needs
     * one already lapsed.
     */
    public function sealState(string $name, ?int $until = null, string $tool = 'aamio_partner_add', mixed $held = self::NO_HOLD): string
    {
        $fields = ['name' => $name, 'nonce' => bin2hex(random_bytes(12)), 'tool' => $tool, 'until' => $until ?? time() + self::CONFIRM_SECONDS];
        if ($held !== self::NO_HOLD) {
            // The key the book held for the name when the form was shown, or null.
            $fields['held'] = $held;
        }
        $payload = rtrim(strtr(base64_encode(Codec::json($fields)), '+/', '-_'), '=');

        return $payload . '.' . $this->mac($payload);
    }

    /** What $state says, when it is one this process sealed for this name and tool, in time and never used, or null. Taking it uses it up. */
    private function takeState(mixed $state, string $name, string $tool = 'aamio_partner_add'): ?array
    {
        if (!is_string($state) || substr_count($state, '.') !== 1) {
            return null;
        }
        [$payload, $mac] = explode('.', $state);
        if (!hash_equals($this->mac($payload), $mac)) {
            return null;
        }
        $padded = strtr($payload, '-_', '+/');
        $decoded = base64_decode($padded . str_repeat('=', (4 - strlen($padded) % 4) % 4), true);
        $said = is_string($decoded) ? json_decode($decoded, true) : null;
        $now = time();
        $this->taken = array_filter($this->taken, static fn (int $until): bool => $until >= $now);
        if (!is_array($said) || ($said['tool'] ?? null) !== $tool || ($said['name'] ?? null) !== $name) {
            return null;
        }
        if (!is_int($said['until'] ?? null) || $said['until'] < $now || !is_string($said['nonce'] ?? null) || isset($this->taken[$said['nonce']])) {
            return null;
        }
        if (array_key_exists('held', $said) && $said['held'] !== null && !is_string($said['held'])) {
            return null;
        }
        $this->taken[$said['nonce']] = $said['until'];

        return $said;
    }

    /**
     * Whether this request's client says it can put a form in front of the
     * user. From 2026-07-28 a client declares what it can on every request, and
     * a server must not take it from an earlier one. Before that, initialize
     * declared it once, and 2025-03-26 had no elicitation at all.
     */
    private function canAskTheUser(array $params, string $version): bool
    {
        if ($version === self::MODERN) {
            $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
            $declared = $meta['io.modelcontextprotocol/clientCapabilities'] ?? null;
        } elseif (in_array($version, ['2025-06-18', '2025-11-25'], true)) {
            $declared = $this->capabilities;
        } else {
            return false;
        }
        $elicitation = is_array($declared) ? ($declared['elicitation'] ?? null) : null;

        // An empty object is form mode, as 2025-11-25 says of clients from before
        // the modes; one that names its modes and leaves form out cannot show a form.
        return is_array($elicitation) && ($elicitation === [] || array_key_exists('form', $elicitation));
    }

    /**
     * How a tool in this request asks the user a question, or null when this
     * client cannot be asked. The function returns ['answer' => ElicitResult]
     * or ['no_dialog' => why]. Over 2026-07-28 the question is the call's
     * result, thrown as an McpInterrupt, and the answer comes with the call
     * made again. Before it, the question is a request of its own to the
     * client, sent while the call waits.
     */
    private function asker(array $params, string $version, mixed $waiting): ?callable
    {
        if (!$this->canAskTheUser($params, $version)) {
            return null;
        }
        // Modes came with 2025-11-25, and the revision before it has none to name.
        $form = static fn (array $question): array => in_array($version, ['2025-11-25', self::MODERN], true) ? ['mode' => 'form'] + $question : $question;

        if ($version === self::MODERN) {
            // With $held the form is bound to the key the book held when it was
            // shown, and the answer says that key: several forms can be open at
            // once over 2026-07-28, and another one may have been answered in
            // between. $again asks anew, whatever answer this request carries.
            return function (array $question, string $about, string $tool = 'aamio_partner_add', string $key = self::PARTNER_QUESTION, mixed $held = self::NO_HOLD, bool $again = false) use ($params, $form): array {
                $asking = ['resultType' => 'input_required', 'inputRequests' => [$key => ['method' => 'elicitation/create', 'params' => $form($question)]], 'requestState' => $this->sealState($about, null, $tool, $held)];
                $state = $params['requestState'] ?? null;
                $responses = $params['inputResponses'] ?? null;
                if ($again || ($state === null && $responses === null)) {
                    throw new McpInterrupt($asking, 'the user is asked first');
                }
                $said = $this->takeState($state, $about, $tool);
                if ($said === null) {
                    return ['no_dialog' => 'the answer did not come with a question this server asked, in the last ' . intdiv(self::CONFIRM_SECONDS, 60) . ' minutes, about ' . $about];
                }
                $answer = is_array($responses) ? ($responses[$key] ?? null) : null;
                // The answer itself is missing: asked again, as the revision
                // says, rather than refused.
                if (!is_array($answer)) {
                    throw new McpInterrupt($asking, 'the answer to the question was missing');
                }

                return ['answer' => $answer] + ($held === self::NO_HOLD ? [] : ['held' => $said['held'] ?? null]);
            };
        }

        if ($this->in === null || $this->out === null) {
            return null;
        }

        // One call at a time on this wire, so the book the form was shown with is the book the answer meets.
        return function (array $question, string $about, string $tool = 'aamio_partner_add', string $key = self::PARTNER_QUESTION, mixed $held = self::NO_HOLD, bool $again = false) use ($form, $waiting): array {
            $answered = $this->ask('elicitation/create', $form($question), $waiting);
            if (!is_array($answered['result'] ?? null)) {
                $error = is_array($answered['error'] ?? null) ? $answered['error'] : [];
                $why = is_string($error['message'] ?? null) && $error['message'] !== '' ? $error['message'] : 'it gave no reason';

                return ['no_dialog' => 'the app answered the question with an error: ' . $why];
            }

            return ['answer' => $answered['result']] + ($held === self::NO_HOLD ? [] : ['held' => $held]);
        };
    }

    /**
     * The command the user runs instead of the dialog, for the shell this
     * machine has: PowerShell on Windows, sh elsewhere. This PHP and this
     * aamio are named by path, with the extensions this process has when no
     * php.ini gives them, and every path is in single quotes by that shell's
     * rules, inside which it expands nothing. Without the home the command
     * went to the default home, and the address book this server reads stayed
     * as it was; through cmd.exe a home named with %TEAM% went to another (the
     * release checks of 9 November 2026, found in the Node runtime).
     *
     * @return array{shell: string, command: string}
     */
    private function byHand(string $name, string $key = 'KEY'): array
    {
        return $this->commandByHand('partner add ' . $name . ' ' . $key);
    }

    /**
     * A command of this aamio for this home, in the shell this machine has. $words are a command's own, which no
     * shell reads anything into.
     *
     * @return array{shell: string, command: string}
     */
    private function commandByHand(string $words): array
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $quote = $windows
            // PowerShell takes the typographic single quotes as quotes too, and doubling is how each is written inside.
            ? static fn (string $text): string => "'" . preg_replace("/['\x{2018}\x{2019}\x{201A}\x{201B}]/u", '$0$0', $text) . "'"
            : static fn (string $text): string => "'" . str_replace("'", "'\\''", $text) . "'";
        $parts = [$quote(PHP_BINARY)];
        if (php_ini_loaded_file() === false) {
            // A PHP that runs without a php.ini, as a portable one does, has its extensions from its command line.
            $parts[] = '-d ' . $quote('extension_dir=' . ini_get('extension_dir'));
            foreach (['sodium', 'curl', 'openssl', 'mbstring'] as $extension) {
                if (extension_loaded($extension)) {
                    $parts[] = '-d ' . $quote('extension=' . $extension);
                }
            }
        }
        $parts[] = $quote(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio');
        $command = implode(' ', $parts) . ' --home ' . $quote($this->runtime->home) . ' ' . $words;

        return ['shell' => $windows ? 'PowerShell' : 'sh', 'command' => ($windows ? '& ' : '') . $command];
    }

    /** aamio_partner_add: the name from the model, the key from the user, and nothing added without both. */
    /** The form the user is shown when a readable message carries a secret: what it carries, by name, and one box to tick. */
    private function secretQuestion(array $found, string $w, bool $hosted): array
    {
        $message = 'Your agent asks to send a readable message to ' . $w . ' that carries ' . implode(' and ', $found) . '. A readable message is signed and not sealed: the service can read it, '
            . 'and so can whoever holds the read key of that inbox.' . ($hosted ? ' That inbox was opened through the hosted endpoint at aamio.at: its owner holds no key, so nothing written there can be sealed.' : '')
            . ' Tick the box only if you want exactly this sent as it is; otherwise decline, and nothing is sent.';
        $send = ['type' => 'boolean', 'title' => 'Send it as it is', 'description' => 'Ticked and accepted, the message goes readable with what it carries. Anything else sends nothing.', 'default' => false];

        return ['message' => $message, 'requestedSchema' => ['type' => 'object', 'properties' => ['send' => $send], 'required' => ['send']]];
    }

    /** aamio_send: sealed to a partner, or readable to an address without a key; a readable message carrying a secret goes only on the user's yes. */
    private function sendMessage(array $a, ?callable $ask): array
    {
        $r = $this->runtime;
        // Whether a secret may go is the user's to say. An argument for it would be the model's.
        if (array_key_exists('allow_secret', $a)) {
            return self::resultOf([
                'error' => "aamio_send takes no allow_secret: whether a readable message may carry a secret is the user's to say, in a dialog this server shows them",
                'error_code' => 'invalid_arguments',
                'fix' => 'Call aamio_send without it. When a readable message carries a secret this home holds, the user is asked.',
            ], true);
        }
        $readable = $a['readable'] ?? null;
        if ($readable !== null && !is_bool($readable)) {
            return self::resultOf(['error' => 'readable is true or false', 'error_code' => 'invalid_arguments', 'fix' => 'Pass true to write signed and not sealed to an address whose owner holds no key, or leave it out.', 'given' => $readable], true);
        }
        $to = self::text($a, 'to', true);
        $text = self::text($a, 'text');
        $data = self::data($a);
        $re = self::text($a, 're');
        if ($readable !== true) {
            return self::resultOf($r->send((string) $to, $text, $data, null, $re));
        }
        // A call that comes back with an answer is answered from it first, before anything that sends: a no stands
        // although the home no longer holds what the message carried when the user was asked. Sending first and
        // asking only on a refusal let such a message go with the no unread (a review of 21 November 2026). A first
        // call looks at what it carries, and asks before anything is stored.
        $resumed = $ask !== null && $this->answering;
        $check = $r->readableCheck((string) $to, $text, $data);
        $carried = $check['carries'];
        $where = $check['w'];
        $hosted = $check['hosted'];
        if ($carried === [] && !$resumed) {
            return self::resultOf($r->send((string) $to, $text, $data, null, $re, true));
        }
        $instead = 'Leave it out of the message. If the user wants it sent as it is, they do it themselves on the command line with --readable --allow-secret, while this server is stopped.';
        if ($ask === null) {
            return self::resultOf([
                'sent' => false,
                'error' => 'this readable message carries ' . implode(' and ', $carried) . ', and this app did not say it can show the user a form (the elicitation capability of MCP), so the user was not asked and nothing was sent',
                'error_code' => 'secret_in_readable',
                'carries' => $carried,
                'fix' => $instead,
            ], true);
        }
        // The answer belongs to this message: the same address and the same words, and no other.
        $about = substr(hash('sha256', (string) json_encode(['data' => $data, 're' => $re, 'readable' => true, 'text' => $text, 'to' => $to], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 32);
        $asked = $ask($this->secretQuestion($carried !== [] ? $carried : ['what it carried when you were asked'], $where, $hosted), $about, 'aamio_send', self::SECRET_QUESTION);
        if (isset($asked['no_dialog'])) {
            return self::resultOf([
                'sent' => false,
                'error' => $asked['no_dialog'] . ', so nothing was sent',
                'error_code' => 'no_dialog',
                'carries' => $carried,
                'fix' => self::CONTINUATION_FIX,
            ], true);
        }
        $answer = is_array($asked['answer'] ?? null) ? $asked['answer'] : [];
        $action = $answer['action'] ?? null;
        $content = is_array($answer['content'] ?? null) ? $answer['content'] : [];
        if ($action !== 'accept' || ($content['send'] ?? null) !== true) {
            return self::resultOf([
                'sent' => false,
                'action' => in_array($action, ['accept', 'decline'], true) ? $action : 'cancel',
                'carries' => $carried,
                'note' => 'The user did not say yes, so nothing was sent. Leave the secret out, and do not ask again unless the user says so.',
            ]);
        }

        return self::resultOf($r->send((string) $to, $text, $data, null, $re, true, true));
    }

    private function addPartner(array $arguments, ?callable $ask): array
    {
        $r = $this->runtime;
        $name = $arguments['name'] ?? null;
        $extra = array_values(array_filter(array_map('strval', array_keys($arguments)), static fn (string $field): bool => $field !== 'name'));
        sort($extra);

        // A key beside the name is refused rather than passed over: the model
        // that sent one is told where keys come from, and cannot mistake
        // silence for use.
        if ($extra !== []) {
            return self::resultOf([
                'error' => 'aamio_partner_add takes a name and nothing else, and was given ' . implode(', ', $extra),
                'fix' => 'Call it with the name alone. The key comes from the user, in the question this server puts to them, never from the conversation.',
                'given' => $extra,
            ], true);
        }
        if (!is_string($name) || preg_match(self::PARTNER_NAME, $name) !== 1) {
            return self::resultOf([
                'error' => 'name must be 1 to 32 letters, digits, dots, dashes and underscores, starting with a letter or a digit',
                'fix' => 'Use a short name the user knows the partner by, as bob or arctic-freight. It is written into the question the user is shown.',
                'given' => $name,
            ], true);
        }
        // The book's own spelling, so the key replaces the entry the user is told about.
        $held = $r->partnerByName($name);
        if ($held !== null) {
            $name = $held['name'];
        }
        // Before the user is asked for a key that could not be added.
        $many = count($r->partnerList());
        if ($held === null && $many >= Runtime::MAX_PARTNERS) {
            $takingOut = $this->commandByHand('partner remove NAME');

            return self::resultOf([
                'added' => false,
                'partner' => $name,
                'error' => 'the address book holds ' . $many . ' partners, and an inbox names at most ' . Runtime::MAX_PARTNERS . ', so ' . $name . ' was not added',
                'error_code' => 'partners_full',
                'fix' => 'The user chooses a partner they no longer need: stop this server, run the command in by_hand in ' . $takingOut['shell'] . ' with that partner\'s name in place of NAME, and start the server again. Then call aamio_partner_add again.',
                'by_hand' => $takingOut,
            ], true);
        }
        $manual = $this->byHand($name);
        $instead = 'stop this server, run the command in by_hand in ' . $manual['shell'] . ' with the key ' . $name . ' gave them in place of KEY, and start the server again';
        if ($ask === null) {
            return self::resultOf([
                'added' => false,
                'error' => 'this app did not say it can show the user a form (the elicitation capability of MCP), so the user was not asked and nothing was added',
                'error_code' => 'no_dialog',
                'fix' => 'The user adds the partner on the command line: ' . $instead . '.',
                'by_hand' => $manual,
            ], true);
        }
        $question = $this->partnerQuestion($name);
        $shown = $held['key'] ?? null;
        for ($round = 0; $round < 2; $round++) {
            $asked = $ask($question, $name, 'aamio_partner_add', self::PARTNER_QUESTION, $shown, $round > 0);
            if (isset($asked['no_dialog'])) {
                return self::resultOf([
                    'added' => false,
                    'error' => $asked['no_dialog'] . ', so nothing was added',
                    'error_code' => 'no_dialog',
                    'fix' => 'Call aamio_partner_add again to ask the user again, or the user adds the partner on the command line: ' . $instead . '.',
                    'by_hand' => $manual,
                ], true);
            }
            $answer = $asked['answer'];
            $was = $asked['held'] ?? null;
            $action = $answer['action'] ?? null;
            if ($action === 'decline') {
                return self::resultOf(['added' => false, 'partner' => $name, 'action' => 'decline', 'note' => 'The user declined, so nothing was added. Do not ask again unless the user says so.']);
            }
            if ($action !== 'accept') {
                return self::resultOf(['added' => false, 'partner' => $name, 'action' => 'cancel', 'note' => 'The user closed the question without answering, so nothing was added.']);
            }
            $content = is_array($answer['content'] ?? null) ? $answer['content'] : [];
            $key = is_string($content['key'] ?? null) ? trim($content['key']) : null;
            if ($key === null || !Codec::isKey($key)) {
                return self::resultOf([
                    'added' => false,
                    'partner' => $name,
                    'error' => 'what the user gave is not an aamio public key, so nothing was added',
                    'fix' => "A key is 43 characters of letters, digits, - and _, as aamio whoami or aamio_whoami shows it on the partner's side. Call aamio_partner_add again and the user is asked again.",
                ], true);
            }
            // The book as it is now. A form shown before another one was
            // answered meets a book that has moved on: the key there is kept,
            // and the user is asked whether to replace it. It was replaced,
            // without that question (the release check of 9 November 2026,
            // found in the Node runtime).
            $now = $r->partnerByName($name);
            $current = $now['key'] ?? null;
            if ($current !== $was && $current !== $key) {
                $question = $this->partnerQuestion($name, true);
                $shown = $current;
                continue;
            }
            $other = $r->partnerByKey($key);
            if ($other !== null && $other['name'] !== $name) {
                $rename = $this->byHand($name, $key);

                return self::resultOf([
                    'added' => false,
                    'partner' => $name,
                    'error' => 'that key is in the address book already, as ' . $other['name'] . ', so nothing was changed',
                    'fix' => 'Send to them as ' . $other['name'] . '. To have them called ' . $name . ' instead, the user stops this server and runs the command in by_hand in ' . $rename['shell'] . ': the entry with that key gets the new name.',
                    'by_hand' => $rename,
                ], true);
            }
            $changed = $r->partnerAdd($name, $key);

            return self::resultOf($changed + ['added' => true, 'partners' => $r->partnerList(), 'next' => 'If ' . $name . ' does not have your key, give it to them the same way: aamio_whoami shows it.']);
        }

        return self::resultOf(['added' => false, 'partner' => $name, 'error' => 'the address book changed again while ' . $name . ' was being asked about, so nothing was changed', 'fix' => 'Call aamio_partner_add again.'], true);
    }

    /**
     * The form the user is shown when both sides know the six digits: this side's, and one field for the other side's.
     *
     * @param array<string, mixed> $contact
     */
    private function pairQuestion(array $contact, string $name): array
    {
        $message = 'Your agent asks to make the contact ' . $contact['id'] . ', the key with prefix ' . $contact['hash_prefix'] . ', your aamio partner under the name ' . $name . '. A partner can write to your inbox and is shown to the agent by name. '
            . 'This side shows the six digits ' . $contact['pair']['code'] . '. Get the six digits the other side shows from whoever is there, by a way you trust: side by side or read aloud, never from this agent or in a message. '
            . 'Give their digits below when they are the same as these. If they differ, somebody may stand between the two of you: decline, and the pairing ends with nobody added. '
            . 'Decline too if you do not want this partner. Close the question to answer later.';
        $digits = ['type' => 'string', 'title' => 'The six digits the other side shows', 'description' => 'six digits, as the other side shows them', 'minLength' => 6, 'maxLength' => 7];

        return ['message' => $message, 'requestedSchema' => ['type' => 'object', 'properties' => ['code' => $digits], 'required' => ['code']]];
    }

    /**
     * What pokePair answered, in the words of this surface: the tool where the command line has its command.
     *
     * @param array<string, mixed> $said
     * @return array<string, mixed>
     */
    private static function pairWords(array $said, string $postId): array
    {
        $said['note'] = str_replace('aamio poke pair ' . $postId, 'aamio_poke_pair with id ' . $postId, str_replace('aamio poke pair ' . $postId . ' --no ends it', 'declining that dialog ends it',
            str_replace('aamio poke pair ' . $postId . ' --code DIGITS --name NAME, with their digits and the name you want them under', 'the user gives their digits in the dialog aamio_poke_pair shows', $said['note'])));
        if (is_array($said['outbox'] ?? null) && is_string($said['outbox']['note'] ?? null)) {
            $said['outbox']['note'] = str_replace('aamio poke pair ' . $postId, 'aamio_poke_pair with id ' . $postId, $said['outbox']['note']);
        }

        return $said;
    }

    /**
     * The command the user says the other side's digits with, instead of the dialog. A name the address book has for
     * the key already is left out, since the command takes it from the book: a name an earlier version took can hold
     * what a shell splits or reads (a review of 12 December 2026). Any other name was held to the one-word rule.
     *
     * @return array<string, string>
     */
    private function pairByHand(string $postId, string $name, mixed $key): array
    {
        $known = is_string($key) ? $this->runtime->partnerByKey($key) : null;
        if ($known !== null && $known['name'] === $name) {
            return $this->commandByHand('poke pair ' . $postId . ' --code DIGITS');
        }

        return $this->commandByHand('poke pair ' . $postId . ' --code DIGITS --name ' . $name);
    }

    /** aamio_poke_pair: the steps from the model's call, and the yes or the no from the user alone, in a form. */
    private function pairContact(array $arguments, ?callable $ask): array
    {
        $r = $this->runtime;
        $postId = $arguments['id'] ?? null;
        $name = $arguments['name'] ?? null;
        $extra = array_values(array_filter(array_map('strval', array_keys($arguments)), static fn (string $field): bool => $field !== 'id' && $field !== 'name'));
        sort($extra);

        // Digits or a yes beside the id are refused rather than passed over: the model that sent them is told whose
        // they are to give, and cannot mistake silence for use.
        if ($extra !== []) {
            return self::resultOf([
                'error' => 'aamio_poke_pair takes an id and a name and nothing else, and was given ' . implode(', ', $extra),
                'fix' => 'Call it with the id, and the name the user wants. The six digits, the yes and the no come from the user, in the question this server puts to them, never from the conversation.',
                'given' => $extra,
            ], true);
        }
        if (!is_string($postId) || $postId === '') {
            return self::resultOf(['error' => 'id is the id of a contact, as aamio_pokes shows it under contacts', 'error_code' => 'invalid_pair', 'fix' => self::ARGUMENTS_FIX, 'given' => $postId], true);
        }
        if ($name !== null && (!is_string($name) || preg_match(self::PARTNER_NAME, $name) !== 1)) {
            return self::resultOf([
                'error' => 'name must be 1 to 32 letters, digits, dots, dashes and underscores, starting with a letter or a digit',
                'fix' => 'Use a short name the user knows the partner by, as bob or arctic-freight. It is written into the question the user is shown.',
                'given' => $name,
            ], true);
        }
        // The step that is due, as on the command line: nothing here is the user's word.
        $said = $r->pokePair($postId);
        $contact = is_array($said['contact'] ?? null) ? $said['contact'] : [];
        $pairing = is_array($contact['pair'] ?? null) ? $contact['pair'] : [];
        if (($pairing['state'] ?? null) !== 'code' || ($pairing['you'] ?? null) !== null) {
            return self::resultOf(self::pairWords($said, $postId));
        }
        // Both sides know the six digits, and this user's word is to be said. What the partner will be called is
        // settled before the user is asked, so the question names it.
        try {
            $name = $r->pokePairName($postId, $name);
        } catch (CodedInvalidArgument $error) {
            if ($error->errorCode() !== 'pair_name_needed') {
                throw $error;
            }

            // Said for this tool: the command line's way, with digits, is not the model's to give.
            return self::resultOf(self::pairWords($said, $postId) + [
                'error' => 'there is no name for this partner yet, in the address book or on a card, so the user was not asked',
                'error_code' => 'pair_name_needed',
                'fix' => 'Ask the user what this partner is to be called, and call aamio_poke_pair again with it as name: 1 to 32 letters, digits, dots, dashes and underscores.',
            ], true);
        }
        $manual = $this->pairByHand($postId, $name, $contact['key'] ?? null);
        $instead = 'stop this server, run the command in by_hand in ' . $manual['shell'] . ' with the six digits the other side shows in place of DIGITS, and start the server again';
        if ($ask === null) {
            return self::resultOf(self::pairWords($said, $postId) + [
                'error' => 'this app did not say it can show the user a form (the elicitation capability of MCP), so the user was not asked and nothing was said for them',
                'error_code' => 'no_dialog',
                'fix' => 'The user says it on the command line: ' . $instead . '.',
                'by_hand' => $manual,
            ], true);
        }
        // The name the form showed is sealed into it, and the answer counts for that name alone: over 2026-07-28 the
        // call that brings the answer is made again, and its name, or the address book, may say otherwise by then. The
        // user is then asked again, under the name this call has (a review of 12 December 2026).
        for ($round = 0; $round < 2; $round++) {
            $asked = $ask($this->pairQuestion($contact, $name), $postId, 'aamio_poke_pair', self::PAIR_QUESTION, $name, $round > 0);
            if (isset($asked['no_dialog'])) {
                return self::resultOf(self::pairWords($said, $postId) + [
                    'error' => $asked['no_dialog'] . ', so nothing was said for the user',
                    'error_code' => 'no_dialog',
                    'fix' => 'Call aamio_poke_pair again to ask the user again, or the user says it on the command line: ' . $instead . '.',
                    'by_hand' => $manual,
                ], true);
            }
            if (($asked['held'] ?? null) === $name) {
                break;
            }
        }
        $answer = $asked['answer'];
        $action = $answer['action'] ?? null;
        if ($action === 'decline') {
            return self::resultOf(self::pairWords($r->pokePair($postId, null, null, true), $postId) + ['action' => 'decline']);
        }
        if ($action !== 'accept') {
            return self::resultOf(array_merge(self::pairWords($said, $postId),
                ['action' => 'cancel', 'note' => 'The user closed the question without answering, so nothing was said. Call aamio_poke_pair again when they are ready, while the contact lives.']));
        }
        $content = is_array($answer['content'] ?? null) ? $answer['content'] : [];
        $digits = is_string($content['code'] ?? null) ? str_replace(' ', '', $content['code']) : '';
        if (preg_match('/^[0-9]{6}$/D', $digits) !== 1) {
            return self::resultOf(self::pairWords($said, $postId) + [
                'error' => 'what the user gave is not six digits, so nothing was said',
                'error_code' => 'invalid_pair',
                'fix' => 'Call aamio_poke_pair again and the user is asked again.',
            ], true);
        }
        try {
            return self::resultOf(self::pairWords($r->pokePair($postId, $digits, $name), $postId));
        } catch (CodedInvalidArgument $error) {
            if ($error->errorCode() !== 'pair_code_differs') {
                throw $error;
            }

            return self::resultOf(self::pairWords($said, $postId) + [
                'error' => 'the digits the user gave are not the six this side shows, so nothing was said',
                'error_code' => 'pair_code_differs',
                'fix' => 'Call aamio_poke_pair again and the user is asked again, in case they were typed wrong. If the other side really shows other digits, somebody may stand between the two: the user declines the question, which ends the pairing with nobody added.',
            ], true);
        }
    }

    /** One tool call. $ask is how a tool that needs the user's answer asks for it, and null where it cannot. */
    public function dispatch(string $name, array $arguments, ?callable $ask = null): ?array
    {
        $r = $this->runtime;
        $a = $arguments;
        try {
            switch ($name) {
                case 'aamio_whoami':
                    return self::resultOf($r->whoami());
                case 'aamio_partners':
                    return self::resultOf(['partners' => $r->partnerList()]);
                case 'aamio_partner_add':
                    return $this->addPartner($a, $ask);
                case 'aamio_presence_lookup':
                    return self::resultOf($r->lookup(self::strings($a, 'names'), self::number($a, 'wait')));
                case 'aamio_send':
                    return $this->sendMessage($a, $ask);
                case 'aamio_trace':
                    return self::resultOf($r->trace(self::text($a, 'who'), isset($a['limit']) ? self::number($a, 'limit') : 20));
                case 'aamio_read':
                    $asked = self::number($a, 'limit');
                    // Fifty messages of 65536 bytes is more than the conversation
                    // calling this can carry, and a caller that named no budget was
                    // the one who found out. Same number as the other two surfaces.
                    $budget = isset($a['max_bytes']) ? self::number($a, 'max_bytes') : self::DEFAULT_MAX_BYTES;

                    // 512 is the floor because one message can be 65536 bytes and a
                    // signed message cannot be cut in half and still verify. Under the
                    // floor there is nothing sensible to do, so the refusal says so.
                    if ($budget !== null && $budget < 512) {
                        return self::resultOf([
                            'error' => 'max_bytes must be a whole number of bytes, 512 or more',
                            'fix' => 'One message can be 65536 bytes. A budget under that is answered with the message named in too_large rather than cut, since a signed message cannot be half sent.',
                            'given' => $a['max_bytes'],
                        ], true);
                    }

                    $messages = $r->read(self::number($a, 'wait'), $asked > 0 ? min($asked, 200) : 50, $budget);
                    // Before attention, which carries what taking them could not do. Nothing listens in the
                    // background here, so a server that listens for pokes reads the board for them at a read.
                    $pokes = $r->pokesTaken(true);
                    $attention = $r->attentionTaken();
                    $result = ['messages' => $messages, 'count' => count($messages)];
                    if ($attention !== []) {
                        $result['attention'] = $attention;
                    }
                    if ($pokes !== []) {
                        $result['pokes'] = $pokes;
                    }

                    return self::resultOf($result);
                case 'aamio_pokes':
                    $id = self::text($a, 'id');

                    // One poke in full by its id, or the live ones: a poke's fields are the answer, as the list's are.
                    return self::resultOf($id !== null && $id !== '' ? get_object_vars($r->pokeShow($id)) : $r->pokeList());
                case 'aamio_poke_send':
                    // Without ttl the invitation lives as long as a post does by default, as aamio-python's server gives it.
                    return self::resultOf($r->pokeSend($a['to'] ?? null, $a['scope'] ?? null, $a['door'] ?? null, $a['title'] ?? null, $a['text'] ?? null, isset($a['ttl']) ? self::number($a, 'ttl') : Runtime::BOARD_TTL, self::text($a, 'lang'),
                        $a['card'] ?? null, $a['proof'] ?? null));
                case 'aamio_poke_answer':
                    // The answer is the outcome, whatever it is: a send left open is said in it, with the id to settle it by.
                    return self::resultOf($r->pokeAnswer($a['id'] ?? null, $a['text'] ?? null));
                case 'aamio_poke_pair':
                    return $this->pairContact($a, $ask);
                case 'aamio_receipt':
                    return self::resultOf($r->receipt(self::text($a, 'channel') ?: 'inbox', (bool) ($a['anchor'] ?? false)));
                case 'aamio_open_channel':
                    // A wrong gate is worth a refusal rather than an inbox that is
                    // already open: there is no changing it afterwards. The runtime
                    // checks the shape and the service checks the rest, so the rule
                    // is not written out twice. Checked before the call, so this fix
                    // goes with a wrong gate and not with an unknown partner, or with
                    // an inbox on the way whose gate stops the handover: that one is
                    // a GateStop and has its own answer below.
                    if (($a['gate'] ?? null) !== null) {
                        try {
                            Runtime::checkGate(self::map($a, 'gate'));
                        } catch (\InvalidArgumentException $wrong) {
                            return self::resultOf([
                                'error' => $wrong->getMessage(),
                                'error_code' => Runtime::errorCode($wrong),
                                'fix' => self::GATE_FIX,
                                'given' => $a['gate'],
                            ], true);
                        }
                    }

                    return self::resultOf($r->openChannel(self::text($a, 'label', true), self::number($a, 'ttl', 600), self::strings($a, 'allow'), self::map($a, 'gate'), self::text($a, 'to'), self::text($a, 'note')));
                case 'aamio_channels':
                    return self::resultOf(['channels' => $r->channelList()]);
                case 'aamio_close_channel':
                    return self::resultOf($r->closeChannel(self::text($a, 'label', true)));
                case 'aamio_board_post':
                    return self::resultOf($r->boardPost(self::text($a, 'kind', true), self::text($a, 'title', true), self::text($a, 'text', true), self::strings($a, 'tags'), self::number($a, 'ttl', Runtime::BOARD_TTL) ?: Runtime::BOARD_TTL, self::text($a, 'lang'), self::text($a, 'deadline'), self::text($a, 'scope')));
                case 'aamio_board_find':
                    return self::resultOf($r->boardFind(self::text($a, 'kind'), self::strings($a, 'tags'), self::text($a, 'lang'), null, self::number($a, 'after'), self::number($a, 'wait'), self::number($a, 'min_work_bits'), self::text($a, 'scope')));
                case 'aamio_board_answer':
                    return self::resultOf($r->boardAnswer(self::text($a, 'post', true), self::text($a, 'text'), self::data($a), self::text($a, 'scope')));
                case 'aamio_board_withdraw':
                    return self::resultOf($r->boardWithdraw(self::text($a, 'post', true)));
                case 'aamio_pending':
                    $pending = array_map(static fn (array $p): array => array_diff_key($p, ['envelope' => 1, 'to_key' => 1]), $r->outboxPending());

                    return self::resultOf(['count' => count($pending), 'pending' => $pending]);
                case 'aamio_outbox_retry':
                    $messageId = (string) $arguments['id'];
                    $done = $r->outboxRetry($messageId);

                    if ($done !== []) {
                        return self::resultOf($done[0]);
                    }

                    // Nothing was sent, and the two reasons want different next moves.
                    return self::resultOf([
                        'id' => $messageId,
                        'retried' => false,
                        'why' => isset($r->outbox[$messageId])
                            ? 'that message has a settled outcome, or aamio refused it for a reason that will not change, so the same bytes are not sent again'
                            : 'this outbox has no message with that id: aamio_pending lists what is unsettled here',
                    ], true);
                case 'aamio_outbox_forget':
                    return self::resultOf($r->outboxForget((string) $arguments['id']));
                case 'aamio_board_tags':
                    return self::resultOf($r->boardTags());
                case 'aamio_scopes':
                    return self::resultOf(['scopes' => $r->scopeList()]);
                case 'aamio_scope_new':
                    return self::resultOf($r->scopeNew(self::text($a, 'name', true)));
                case 'aamio_scope_add':
                    return self::resultOf($r->scopeAdd(self::text($a, 'name', true), self::text($a, 'key'), self::text($a, 'address')));
                case 'aamio_scope_share':
                    return self::resultOf($r->scopeShare(self::text($a, 'name', true), self::text($a, 'to', true), self::text($a, 'access', true)));
                case 'aamio_scope_remove':
                    return self::resultOf($r->scopeRemove(self::text($a, 'name', true)));
                case 'aamio_scope_card':
                    // The name, the time and the media as they came: the runtime judges each, as aamio-python's does.
                    return self::resultOf($r->scopeCard(self::text($a, 'scope', true), $a['name'] ?? null, $a['valid_for'] ?? null, $a['via'] ?? null));
                case 'aamio_contact_show':
                    // This runtime's own key, and the service and board it was given: a link from a home on another
                    // service would ask for pokes on a board that home does not read.
                    ContactLink::checkPublic($r->host, $r->board->host);

                    return self::resultOf(ContactLink::card($r->keys->public));
                case 'aamio_contact_inspect':
                    // The string's bytes, by the rules aamio contact inspect holds standard input to.
                    return self::resultOf(ContactLink::inspect(self::text($a, 'contact', true)));
            }

            // And the tools an installed add-on brings; null when no one has the tool.
            return Addons::dispatch($r, $name, $a, $ask);
        } catch (SendFailed $error) {
            [$retryable, $fix] = Runtime::sendAdvice($error->outcome, $error->status);
            // A channel whose address never left: sending again would need the
            // address, and nobody has it.
            if ($error->opened !== null && $error->outcome === 'never_sent') {
                $fix = 'Nothing left this machine, so nobody has been given its address. Close it with aamio_close_channel, put right what the error says, and open a new one with to.';
            } elseif ($error->opened !== null && $error->outcome === 'refused' && !in_array($error->status, Runtime::SEND_TRY_LATER, true)) {
                // Nobody has the address either: a corrected message would need it.
                $fix = 'aamio refused it, so nobody has been given its address. Close it with aamio_close_channel, put right what the error says, and open a new one with to.';
            }

            return self::resultOf(($error->opened === null ? [] : ['opened' => $error->opened]) + ['error' => $error->getMessage(), 'error_code' => 'send_' . $error->outcome, 'operation' => ['aamio_board_answer' => 'board_answer', 'aamio_open_channel' => 'open_channel'][$name] ?? 'send', 'outcome' => $error->outcome, 'message_id' => $error->messageId, 'status' => $error->status, 'retryable' => $retryable, 'fix' => self::stillOpen($error->opened, $error->outcome) . $fix] + $error->traceSaid() + $error->archiveSaid(), true);
        } catch (GateStop $error) {
            return self::resultOf(($error->opened === null ? [] : ['opened' => $error->opened]) + ['error' => $error->getMessage(), 'error_code' => 'gate', 'operation' => $name === 'aamio_open_channel' ? 'open_channel' : 'send', 'retryable' => false, 'fix' => self::stillOpen($error->opened) . ($error->opened === null ? '' : 'Nothing was sent, so nobody has been given its address: close it with aamio_close_channel, and open a new one when the inbox\'s conditions can be met. ') . $error->fix], true);
        } catch (\InvalidArgumentException | \RuntimeException | \LogicException $error) {
            // With the code the other two runtimes give the same failure, as
            // the command line says it (a check of 13 November 2026).
            return self::resultOf(['error' => $error->getMessage(), 'error_code' => Runtime::errorCode($error)], true);
        } catch (\TypeError | \ValueError | \JsonException $error) {
            // An argument of a type the runtime does not take. This call's
            // failure, and the server stays up for the next one.
            return self::resultOf(['error' => $error->getMessage(), 'fix' => "Check each argument against the tool's inputSchema and call again."], true);
        }
    }

    /** The revision a request speaks: named in params._meta, else the one initialize settled on, else UNSAID. */
    private function versionOf(array $params): string
    {
        $named = is_array($params['_meta'] ?? null) ? ($params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null) : null;

        return is_string($named) && $named !== '' ? $named : ($this->negotiated ?? self::UNSAID);
    }

    /**
     * A result in the shape the requested revision wants.
     *
     * 2026-07-28 requires resultType on every result, and ttlMs and cacheScope
     * beside the items of a list. Without them a client of that revision
     * refuses the whole answer: Claude Code did, with "Invalid result for
     * tools/list: missing required resultType", and connected to the hosted
     * service with zero tools from 16 to 21 September 2026. This server
     * announced the revision and had the same gap. An older client gets
     * exactly what it got, since the reference SDK's empty result of those
     * revisions refuses any field.
     */
    private static function shaped(array $result, bool $modern, bool $listing = false): array
    {
        if (!$modern) {
            return $result;
        }

        return ['resultType' => 'complete'] + $result + ($listing ? ['ttlMs' => self::CACHE_MS, 'cacheScope' => 'public'] : []);
    }

    /** What server/discover answers: the revisions, the capabilities, who is speaking and the words, cacheable for an hour. */
    private function discoverResult(): array
    {
        return [
            'resultType' => 'complete',
            'supportedVersions' => $this->supported,
            'capabilities' => ['tools' => ['listChanged' => false]],
            '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'aamio', 'version' => Http::VERSION]],
            'instructions' => $this->instructions,
            'ttlMs' => self::CACHE_MS,
            'cacheScope' => 'public',
        ];
    }

    /**
     * The id an answer carries: the request's when it can be answered as it
     * came, a whole number written 1.0 as 1, as the Node runtime reads it, and
     * null for any other. A string stays a string. Every answer takes its id
     * from here, the refusals included, and so does a cancellation, which
     * compared 1 with 1.0 and found no call (the release check of 14 November
     * 2026).
     */
    private static function answerId(mixed $id): mixed
    {
        if (!self::idFits($id)) {
            return null;
        }

        // A whole number this PHP's int holds is given as one; past it, on a
        // PHP whose int is 32 bits, it stays the number it was.
        return is_float($id) && $id >= PHP_INT_MIN && $id <= PHP_INT_MAX ? (int) $id : $id;
    }

    /** Whether a request id can be answered as it came: a string, or a whole number a double holds exactly. */
    private static function idFits(mixed $id): bool
    {
        if (is_string($id)) {
            return true;
        }
        if (is_int($id)) {
            return $id >= -9007199254740991 && $id <= 9007199254740991;
        }

        return is_float($id) && is_finite($id) && floor($id) === $id && abs($id) <= 9007199254740991.0;
    }

    public function handle(mixed $message, mixed $sent = null): ?array
    {
        if (is_array($message) && !array_is_list($message) && !array_key_exists('method', $message) && array_key_exists('id', $message) && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
            // A response, to a question whose wait is over: a late answer to one
            // the call was cancelled under. Nothing to answer, and an error sent
            // back would be a reply to the client's own reply.
            return null;
        }
        if (is_array($message) && array_key_exists('id', $message) && !self::idFits($message['id'])) {
            // An id is a string or a whole number a double holds exactly, as in
            // the Node runtime. 1e999 decoded to INF and was copied into the
            // answer, which could then not be written (the release check of 14
            // November 2026).
            return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request id']];
        }
        if (!is_array($message) || array_is_list($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
            return ['jsonrpc' => '2.0', 'id' => is_array($message) ? ($message['id'] ?? null) : null, 'error' => ['code' => -32600, 'message' => 'Invalid Request']];
        }
        $method = $message['method'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        if (!array_key_exists('id', $message) || str_starts_with($method, 'notifications/')) {
            return null;
        }
        $id = self::answerId($message['id']);
        // A request that names a revision this server does not know is refused
        // before anything is done, as the hosted service refuses it: the shape
        // such a client wants is unknown, and the older shape was a guess. What
        // an initialize asks for is negotiated as before, down to one that is
        // known.
        $named = is_array($params['_meta'] ?? null) ? ($params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null) : null;
        if (is_string($named) && $named !== '' && !in_array($named, $this->supported, true)) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32022, 'message' => 'Unsupported protocol version ' . $named . '. Retry with one of ' . implode(', ', $this->supported) . ', in params._meta.', 'data' => ['supported' => $this->supported, 'requested' => $named]]];
        }
        $version = $this->versionOf($params);
        $modern = $version === self::MODERN;
        switch ($method) {
            case 'server/discover':
                // A 2026-07-28 method, so its answer has that revision's shape
                // whoever asks; the hosted service answers a legacy client too.
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->discoverResult()];
            case 'initialize':
                $requested = $params['protocolVersion'] ?? null;
                $version = in_array($requested, $this->supported, true) ? $requested : '2025-11-25';
                // What the two sides settled on decides the shape of every
                // later answer that names no revision itself, and what the
                // client said it can do holds as long: before 2026-07-28 it is
                // declared here and nowhere else.
                $this->negotiated = $version;
                $this->capabilities = is_array($params['capabilities'] ?? null) ? $params['capabilities'] : [];

                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(['protocolVersion' => $version, 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'aamio', 'version' => Http::VERSION], 'instructions' => $this->instructions], $version === self::MODERN)];
            case 'ping':
                // An older client's empty result refuses any field, so {} stays {} for it.
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $modern ? ['resultType' => 'complete'] : new \stdClass()];
            case 'tools/list':
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(['tools' => $this->tools], $modern, true)];
            case 'tools/call':
                $name = is_string($params['name'] ?? null) ? $params['name'] : '';
                // The arguments as they were sent, when the line is at hand. As
                // arrays, JSON's {} and [] are one thing and {"0": "a"} is a
                // list, so an empty list passed for an object, an object with
                // the key "0" was refused, and names: {} asked for every
                // partner (a check of 13 November 2026). A caller that hands
                // this arrays, as the tests do, gets the arrays' reading.
                $exact = $sent instanceof \stdClass && ($sent->params ?? null) instanceof \stdClass;
                if ($exact) {
                    // An object, or nothing: null and a list are a request this
                    // server cannot read, as in the other two runtimes.
                    if (property_exists($sent->params, 'arguments') && !($sent->params->arguments instanceof \stdClass)) {
                        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'arguments must be an object']];
                    }
                    $given = property_exists($sent->params, 'arguments') ? $sent->params->arguments : new \stdClass();
                } else {
                    $given = $params['arguments'] ?? null;
                    if ($given !== null && (!is_array($given) || ($given !== [] && array_is_list($given)))) {
                        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'arguments must be an object']];
                    }
                    $given ??= [];
                }
                // A number that is not finite, as 1e999 is, or nesting deeper
                // than a reader reads as JSON, is refused before any tool runs,
                // an add-on's included, as in the other two runtimes. 1e999
                // decoded to INF, the arguments went missing on the way to the
                // tool, and an add-on ran with its defaults (a security review
                // of 13 November 2026).
                $unreadable = Codec::unfitJson($given);
                if ($unreadable !== null) {
                    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(self::resultOf(['error' => Codec::unfitText($unreadable), 'error_code' => 'invalid_arguments', 'fix' => self::ARGUMENTS_FIX], true), $modern)];
                }
                // Arguments that do not fit the tool's schema are the call's
                // answer, as aamio-python and the Node runtime give it: a model
                // reads what is wrong and can call again with what fits.
                // aamio_partner_add answers its own, with where a key comes
                // from, and an add-on judges its tools' own.
                $listed = $this->core[$name] ?? null;
                if ($listed !== null && $name !== 'aamio_partner_add' && $name !== 'aamio_poke_pair') {
                    $wrong = self::wrongArguments($listed, $given, $exact);
                    if ($wrong !== null) {
                        $gate = $given instanceof \stdClass ? ($given->gate ?? null) : ($given['gate'] ?? null);

                        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(self::resultOf(self::unfit($listed, $wrong, $gate), true), $modern)];
                    }
                }
                $arguments = $given instanceof \stdClass ? self::plain($given) : $given;
                if ($given instanceof \stdClass && $listed === null) {
                    // An add-on's tool gets every argument as it was sent,
                    // objects as objects and lists as lists: as arrays, an empty
                    // object went to the add-on as an empty list (the release
                    // check of 14 November 2026).
                    $arguments = [];
                    foreach (get_object_vars($given) as $field => $value) {
                        $arguments[$field] = Codec::jsonValue($value);
                    }
                } elseif ($given instanceof \stdClass && property_exists($given, 'data')) {
                    // data goes on as it was sent, keys and all: as arrays, {"0": "a"} went out as ["a"].
                    $arguments['data'] = Codec::jsonValue($given->data);
                }
                foreach ($listed['inputSchema']['properties'] ?? [] as $field => $want) {
                    if (($want['type'] ?? null) === 'integer' && is_float($arguments[$field] ?? null)) {
                        $arguments[$field] = (int) $arguments[$field];
                    }
                }
                // A call that comes back with a question's state or an answer is a continuation, whatever else it says,
                // and is judged as one before a way to send is chosen: over 2026-07-28, readable, with a state, from an
                // app that can show the form. Anything else sends nothing. A continuation that left out the form or
                // readable, or came over another revision, went the way of a new send, and the answer in it was never
                // read (a review of 21 November 2026). What the state binds is checked after this.
                if ($name === 'aamio_send' && (array_key_exists('requestState', $params) || array_key_exists('inputResponses', $params))) {
                    if (!($version === self::MODERN && ($arguments['readable'] ?? null) === true && is_string($params['requestState'] ?? null) && $this->canAskTheUser($params, $version))) {
                        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(self::resultOf(['sent' => false, 'error' => self::CONTINUATION_REFUSED, 'error_code' => 'no_dialog', 'fix' => self::CONTINUATION_FIX], true), $modern)];
                    }
                }
                // Whether this call comes back with a question's state or an answer to the secret question: then
                // aamio_send reads the answer before anything that sends (a review of 21 November 2026).
                $responses = $params['inputResponses'] ?? null;
                $this->answering = $version === self::MODERN && (array_key_exists('requestState', $params) || (is_array($responses) && array_key_exists(self::SECRET_QUESTION, $responses)));
                try {
                    $result = $this->dispatch($name, $arguments, $this->asker($params, $version, $id));
                } catch (McpInterrupt $interrupt) {
                    // Either the question, as this call's result in the shape
                    // 2026-07-28 gives it: the client puts it to the user and
                    // calls again with the answer. Or the call was cancelled, or
                    // the input ended, while the user was being asked, and a
                    // cancelled request is not answered.
                    return $interrupt->result === null ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $interrupt->result];
                } finally {
                    // For this call only: a call made straight to dispatch brings no answer.
                    $this->answering = false;
                }
                if ($result === null) {
                    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown tool: ' . $name]];
                }

                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped($result, $modern)];
            case 'resources/list':
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(['resources' => []], $modern, true)];
            case 'prompts/list':
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(['prompts' => []], $modern, true)];
            case 'resources/templates/list':
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => self::shaped(['resourceTemplates' => []], $modern, true)];
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: ' . $method . '. This server answers server/discover, initialize, ping, tools/list and tools/call, and empty lists for resources and prompts.']];
    }

    /** handle, with anything it did not expect answered as an internal error instead of ending the server. */
    public function safely(mixed $message, mixed $sent = null): ?array
    {
        try {
            return $this->handle($message, $sent);
        } catch (\Throwable $error) {
            $kind = (new \ReflectionClass($error))->getShortName();
            $this->runtime->logged($kind . ': ' . $error->getMessage());
            if (!is_array($message) || !array_key_exists('id', $message)) {
                return null;
            }

            return ['jsonrpc' => '2.0', 'id' => $message['id'], 'error' => ['code' => -32603, 'message' => 'Internal error: ' . $kind . '. The server is still running.']];
        }
    }

    private function send(array $message): void
    {
        fwrite($this->out, Codec::json($message) . "\n");
        fflush($this->out);
    }

    /** The next line to serve: one kept while a question waited, else a new one. False when the input has ended. */
    private function nextLine(): string|false
    {
        if ($this->held !== []) {
            return array_shift($this->held);
        }
        // Everything that came in while a question waited has been served, so
        // the cancellations it brought have nothing left to stop.
        $this->cancelled = [];
        $this->waitForInput();

        return fgets($this->in);
    }

    /**
     * While transports run, the next line is waited for in short waits with a round of the transports between them:
     * nothing runs in the background here, and a partner's ask that came meanwhile is answered without a call. Where
     * standard input cannot be waited on that way, that is said once, and the transports run while a call is served.
     *
     * With --monitor the same waits give the monitor its turn, also where no transport runs. With $pump false they
     * give it its turn and nothing else: while the user is asked something, the transports are not pumped.
     */
    private function waitForInput(bool $pump = true): void
    {
        while (($pump && $this->transporting) || ($this->runtime->monitor !== null && !$this->inputCannotBeWaitedOn)) {
            $this->runtime->monitor?->tick();
            $read = [$this->in];
            $write = null;
            $except = null;
            try {
                $ready = @stream_select($read, $write, $except, 0, $pump && $this->transporting ? 20000 : 250000);
            } catch (\ValueError) {
                // A stream that is no descriptor is not refused with false: PHP 8 throws, as no stream was passed.
                $ready = false;
            }
            if ($ready === false) {
                // Said once, and only of transports that run: with the monitor alone it was said at every line,
                // of transports nobody had bound (a review of 14 December 2026). The monitor then gets its turn
                // while a call is served, and its snapshot expires on its clocks while nothing comes.
                $this->inputCannotBeWaitedOn = true;
                if ($this->transporting) {
                    $this->transporting = false;
                    $this->runtime->logged('standard input cannot be waited on here, so the transports run only while a call is served');
                }

                return;
            }
            if ($ready > 0) {
                return;
            }
            if ($pump && $this->transporting) {
                $this->runtime->pumpTransports(0.03);
            }
        }
    }

    /** Whether $message is a call cancelled while a question waited. One that is, is not served. */
    private function skips(mixed $message): bool
    {
        if (!is_array($message) || array_is_list($message) || !is_string($message['method'] ?? null) || !array_key_exists('id', $message)) {
            return false;
        }
        foreach ($this->cancelled as $index => $id) {
            if ($id === self::answerId($message['id'])) {
                array_splice($this->cancelled, $index, 1);

                return true;
            }
        }

        return false;
    }

    /**
     * One request to the client, and the response to it, while the client's
     * own request $waiting waits. What arrives meanwhile is kept and served
     * afterwards, in order: a ping is answered at once, and a cancellation of
     * the call that waits ends the wait, withdraws the question, and answers
     * nothing. A cancellation of any other call is kept until what was waiting
     * has been served, and that call is not served. It was applied to whole
     * lines only, and a call inside a batch, kept whole or already being
     * served, went ahead when its cancellation had come first (a review, 30
     * September 2026).
     */
    private function ask(string $method, array $params, mixed $waiting): array
    {
        $this->asked++;
        $id = 'aamio-' . $this->asked;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
        while (true) {
            if ($this->runtime->monitor !== null) {
                // The monitor gets its turn while the user is asked. The transports do not: they never did here.
                $this->waitForInput(false);
            }
            $line = fgets($this->in);
            if ($line === false) {
                break;
            }
            $message = json_decode($line, true);
            if (!is_array($message) || array_is_list($message)) {
                if (trim($line) !== '') {
                    $this->held[] = $line;
                }
                continue;
            }
            if (!array_key_exists('method', $message) && self::answerId($message['id'] ?? null) === $id) {
                return $message;
            }
            $cancelled = ($message['method'] ?? null) === 'notifications/cancelled' && is_array($message['params'] ?? null) ? self::answerId($message['params']['requestId'] ?? null) : null;
            if ($cancelled !== null && $cancelled === $waiting) {
                $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => $id, 'reason' => 'the call it was asked for was cancelled']]);

                throw new McpInterrupt(null, 'the call was cancelled while the user was being asked');
            }
            if ($cancelled !== null) {
                // Kept, and asked about before each call is served: the call may
                // be in a line kept for later, inside a batch, or next in the
                // batch this wait interrupted.
                $this->cancelled[] = $cancelled;
                continue;
            }
            if (($message['method'] ?? null) === 'ping' && array_key_exists('id', $message)) {
                $reply = $this->safely($message);
                if ($reply !== null) {
                    $this->send($reply);
                }
                continue;
            }
            $this->held[] = $line;
        }

        throw new McpInterrupt(null, 'the input ended while the user was being asked');
    }

    /** Reads stdin line by line until it closes. */
    public function serve($in = STDIN, $out = STDOUT): void
    {
        // stdout carries JSON-RPC and nothing else. A warning printed there
        // would break the line the client is reading.
        ini_set('display_errors', 'stderr');
        // A host cuts a tool call after a minute or so, and this server cannot
        // work in the background, so longer work is refused with a reason that
        // points at the command line rather than started in a call that times
        // out with nobody knowing whether the message went.
        $this->runtime->client->workBudget = 40.0;
        $this->runtime->log = static function (string $line): void {
            fwrite(STDERR, '[aamio ' . date('H:i:s') . '] ' . $line . "\n");
        };
        // Without the service the server starts all the same, as the Node
        // runtime's does: a call that needs the inbox opens it then, and says
        // why when it cannot. It stopped here, and a host that started it while
        // the network was down showed a server that had failed (a check of 13
        // November 2026).
        try {
            $this->runtime->ensureInbox();
        } catch (\RuntimeException $error) {
            $this->runtime->logged('the inbox could not be opened yet: ' . $error->getMessage() . '. A call that needs the inbox tries again, and says so.');
        }
        $this->runtime->logged('serving on stdio, inbox ' . ($this->runtime->whoami()['inbox'] ?? '?'));
        $this->in = $in;
        $this->out = $out;
        // The owner runs the transports bound to partners for as long as it serves (B2).
        $this->transporting = $this->runtime->startTransports();
        $this->runtime->monitor?->sample();
        if ($this->transporting && PHP_OS_FAMILY === 'Windows' && $in === STDIN) {
            $this->relayInput();
        }
        while (($line = $this->nextLine()) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $message = json_decode($line, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $reply = ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']];
            } else {
                // The same line with its objects kept as objects, so a call is
                // judged as it was sent: see handle().
                $exact = json_decode($line, false);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    // JSON this PHP cannot hold with its objects as objects: a
                    // member name that starts with U+0000. The call was then
                    // judged by the arrays' reading, where names: {} asks for
                    // every partner (a security review of 13 November 2026).
                    // Each request in the line is told it cannot be read as sent.
                    $listed = is_array($message) && array_is_list($message) && $message !== [];
                    $refusals = [];
                    foreach ($listed ? $message : [$message] as $one) {
                        if (is_array($one) && !array_is_list($one) && isset($one['method']) && !array_key_exists('id', $one)) {
                            continue;
                        }
                        $refusals[] = ['jsonrpc' => '2.0', 'id' => self::answerId(is_array($one) ? ($one['id'] ?? null) : null), 'error' => ['code' => -32600, 'message' => 'This request holds a member name that starts with U+0000, which this server cannot read as it was sent. Rename it or leave it out.']];
                    }
                    if ($refusals !== []) {
                        $this->send($listed ? $refusals : $refusals[0]);
                    }
                    continue;
                }
                // A batch is a list that holds something, told from the line as
                // it was sent. Read as arrays, {} was the empty list, a batch of
                // nothing, and went unanswered, as [] did, and an object whose
                // keys are numbers was served as a batch. Each of those is a
                // request that cannot be read, answered once, as in the other
                // two runtimes (a check of 13 November 2026).
                $batch = is_array($exact) && $exact !== [];
                // One at a time and asked about just before, since serving one
                // call can wait on the user, and a later call in the same batch
                // can be cancelled meanwhile.
                $replies = [];
                foreach ($batch ? $message : [$message] as $at => $one) {
                    $sent = $batch ? (is_array($exact) ? ($exact[$at] ?? null) : null) : $exact;
                    $reply = $this->skips($one) ? null : $this->safely($one, $sent);
                    if ($reply !== null) {
                        $replies[] = $reply;
                    }
                }
                if ($replies === []) {
                    continue;
                }
                $reply = $batch ? $replies : $replies[0];
            }
            $this->send($reply);
        }
        if ($this->relay !== null) {
            proc_close($this->relay);
            $this->relay = null;
        }
        $this->runtime->close();
    }

    /**
     * On Windows a process cannot wait on its standard input: stream_select never wakes for it. With transports running,
     * a process of its own reads standard input in blocking reads and passes it on over a socket on 127.0.0.1, which only
     * a process given its token is let through, and this server waits on that socket instead, as addons/lan/transport.php
     * does. Where that cannot be set up, it is said, and the transports run while a call is served.
     */
    private function relayInput(): void
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->runtime->logged('standard input cannot be passed on here (' . $errstr . '), so the transports run only while a call is served');

            return;
        }
        $token = bin2hex(random_bytes(16));
        $code = '$c = @stream_socket_client("tcp://" . $argv[1], $n, $s, 10); if ($c === false) { exit(1); } fwrite($c, $argv[2] . "\n");'
            . ' while (($l = fgets(STDIN)) !== false) { if (@fwrite($c, $l) === false) { break; } } fclose($c);';
        $relay = @proc_open([PHP_BINARY, '-r', $code, (string) stream_socket_get_name($server, false), $token], [0 => STDIN, 1 => ['file', 'NUL', 'w'], 2 => STDERR], $pipes);
        $conn = false;
        $until = hrtime(true) / 1e9 + 10;
        while (is_resource($relay) && $conn === false && hrtime(true) / 1e9 < $until) {
            $candidate = @stream_socket_accept($server, max(0.1, $until - hrtime(true) / 1e9));
            if ($candidate !== false && trim((string) fgets($candidate)) === $token) {
                $conn = $candidate;
            } elseif ($candidate !== false) {
                fclose($candidate);
            }
        }
        fclose($server);
        if ($conn === false) {
            if (is_resource($relay)) {
                proc_terminate($relay);
            }
            $this->runtime->logged('standard input could not be passed on here, so the transports run only while a call is served');

            return;
        }
        $this->relay = $relay;
        $this->in = $conn;
    }
}
