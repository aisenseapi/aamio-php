<?php

declare(strict_types=1);

namespace Aamio;

/**
 * Pairing: the last step of a first contact, the one in which two keys in
 * contact become partners, if both owners want.
 *
 * A contact is two keys that have knocked and answered (Contact). Neither
 * owner knows yet whose key the other one is: a card can be copied and shown
 * by somebody else, and whoever stands between two machines can hold a contact
 * with each of them. Pairing closes that. The two runtimes make a code of six
 * digits that nobody can steer, each owner sees it, and each says the digits
 * the other side shows. Only when both have said so is the partner written,
 * with the transport the card named when both machines have one for it.
 *
 * Three messages inside the contact, and then one from each side:
 *
 *     commit   A, the one who starts, sends sha256 over its own number, with the contact and both keys
 *     number   B sends its number
 *     reveal   A shows its number, and B checks it against the commitment
 *     yes, no  each owner's word, once the owner has compared the six digits
 *
 * A's number is locked before B shows its own, and B's is given before A's is
 * known, so neither of them can try numbers until the digits come out as it
 * wants: whoever stands between gets one chance in a million, once. The
 * commitment and the code are made over the label, the contact's id and both
 * keys in a fixed order, A's first, so nothing made for one contact fits
 * another, and the two sides can not count with the keys in different orders.
 *
 * One attempt for each contact. After it the contact takes no new one,
 * however it ended, and a new attempt needs a new poke, which the owner sees.
 * When both start at once, the key that sorts first as text stays A, and the
 * other gives way: it forgets its own number, which nobody saw, and answers
 * as B.
 *
 * The same as aamio-python's aamio.pair, and tested against the same file,
 * tests/pair_vectors.json: the two sides of a pairing may run any two of the
 * runtimes, and a home is read by whichever of them runs in it. Everything
 * here is a plain function of what it is given. The runtime does the rest: it
 * keeps the state with the contact, sends and reads the messages, asks the
 * owner, and writes the partner.
 *
 * A pairing and a message are arrays with names for keys, as JSON read here
 * gives an object. An object with nothing in it and a list with nothing in it
 * are the same array here, and are read as the object.
 */
final class Pair
{
    public const LABEL = 'aamio-pair-v1';
    public const VERSION = 1;
    public const STEPS = ['commit', 'number', 'reveal', 'yes', 'no'];
    // invited: we sent the commitment. asked: theirs has come, and we have not joined. joined: we sent our number.
    // answered: their number has come, and our reveal is due. code: the digits are known. agreed: both owners said yes.
    public const STATES = ['invited', 'asked', 'joined', 'answered', 'code', 'agreed', 'done', 'over'];
    public const FIELDS = ['role', 'state', 'mine', 'theirs', 'commit', 'code', 'said', 'heard', 'name', 'via', 'their_via', 'out', 'why', 'bound'];
    // A number is random and of 16 to 32 bytes, as lowercase hex.
    public const NUMBER_BYTES = 16;
    private const NUMBER = '/^(?:[0-9a-f]{2}){16,32}$/D';
    private const COMMITMENT = '/^[0-9a-f]{64}$/D';
    public const CODE = '/^[0-9]{6}$/D';
    // The contacts that can pair: those whose id is plain enough to be hashed the same by every runtime and by a
    // device that builds the text by hand. A post id of the board is 20 characters of a-z and 2-7.
    private const ID = '/^[A-Za-z0-9._:-]{1,128}$/D';
    private const MEDIUM = '/^[a-z0-9][a-z0-9_-]{0,31}$/D';
    public const VIA_MOST = 8;
    // What goes beside the data, for a reader whose aamio is from before pairing and shows the message as it is.
    public const TEXT = "A step in aamio's pairing (aamio poke pair), which the runtime reads. It asks nothing of whoever reads this.";

    // What a step from the other side was, in words for whoever reads the message it came in. %(id)s is the contact.
    public const TOLD = [
        'asked' => 'They ask to become partners. aamio poke pair %(id)s joins, and nothing is sent before you do.',
        'gave_way' => 'Both of you asked at once, and this side gives way: aamio poke pair %(id)s joins theirs.',
        'kept' => 'Both of you asked at once, and their side gives way. Nothing is to be done until their number comes.',
        'answered' => 'They joined. aamio poke pair %(id)s shows the six digits.',
        'code' => 'The six digits are ready: aamio poke pair %(id)s shows them.',
        'heard_yes' => 'They say the six digits are the same on both sides. Your word is still to be said: aamio poke pair %(id)s says where it stands.',
        'agreed' => 'Both of you have said yes. The partner is written as this read ends.',
        'refused' => 'They said no, so the pairing is over and nobody is added. This contact takes no new one: a new pairing needs a new poke.',
        'mismatch' => 'The number they showed is not the one they locked at the start, so the pairing is over and nobody is added. This contact takes no new one.',
        'changed' => 'They sent a step again with other content than the first time, so the pairing is over and nobody is added. This contact takes no new one.',
        'same' => 'This step came before, and changes nothing.',
        'unexpected' => 'This step cannot follow where the pairing stands here, so it changes nothing.',
        'over' => 'The pairing with this contact is over, so this changes nothing.',
    ];
    // The steps the owner is told of in attention as well, and under which word.
    public const NOTED = [
        'asked' => 'pair_asked', 'gave_way' => 'pair_asked', 'answered' => 'pair_step', 'code' => 'pair_step', 'heard_yes' => 'pair_step',
        'refused' => 'pair_over', 'mismatch' => 'pair_over', 'changed' => 'pair_over',
    ];
    public const OVER = [
        'refused_here' => 'You said no, so the pairing is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.',
        'refused_there' => 'They said no, so the pairing is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.',
        'reveal_mismatch' => 'The number they showed is not the one they locked at the start, so the pairing is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.',
        'changed' => 'They sent a step again with other content than the first time, so the pairing is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.',
        'unreadable' => 'What this home kept of the pairing cannot be read, so it is over and nobody was added. This contact takes no new one: a new pairing needs a new poke.',
        'unreachable' => 'A step from this side could not be delivered: the other side\'s reply address refused it, so the pairing is over and nobody was added. '
            . 'This contact takes no new one: a new pairing needs a new poke.',
    ];
    public const OVER_OTHER = 'The pairing is over, and nobody was added. This contact takes no new one: a new pairing needs a new poke.';
    // What a read says of their yes when this side's own yes has not reached them yet: nothing is written until it has.
    public const TOLD_WAITING = 'Both of you have said yes, and yours has not reached them yet: aamio poke pair %(id)s sends it again, and the partner is written when it has.';
    // How this side's own yes stands, for said: gone, not gone yet, or still being sent with the proof of work its inbox asks for.
    public const YES = ['left', 'waiting', 'sending'];

    private static function whole(string $pattern, mixed $value): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    /** An object as JSON read here gives one: an array that is no list, or one with nothing in it. */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /** The digest of a list of plain text, written as JSON with no spaces: what every runtime, and a device by hand, makes the same. */
    private static function digest(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * What a step is, as one value: sha256 over the step as it is sent, for finding the send of the same step again.
     *
     * @param array<string, mixed> $message
     */
    public static function stepDigest(array $message): string
    {
        return hash('sha256', json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function isId(mixed $value): bool
    {
        return self::whole(self::ID, $value);
    }

    public static function isNumber(mixed $value): bool
    {
        return self::whole(self::NUMBER, $value);
    }

    private static function isCommitment(mixed $value): bool
    {
        return self::whole(self::COMMITMENT, $value);
    }

    /** What A sends first: sha256 over the label, what it is, the contact, A's key, B's key and A's number, as lowercase hex. */
    public static function commitment(string $contactId, string $keyA, string $keyB, string $numberA): string
    {
        return self::digest([self::LABEL, 'commit', $contactId, $keyA, $keyB, $numberA]);
    }

    /**
     * The six digits both sides show: from sha256 over the label, what it is, the contact, A's key, B's key, A's
     * number and B's number, always in that order. The first six bytes as a whole number, and what is left of it
     * after a million.
     */
    public static function code(string $contactId, string $keyA, string $keyB, string $numberA, string $numberB): string
    {
        // Six bytes are 48 bits: a whole number on a 64-bit build, and on a 32-bit one a float that holds them exactly,
        // which a cast to a whole number there would overflow (a review of 12 December 2026). What is left after a
        // million is taken as a float, exact below 2^53, and only then made whole.
        $first = hexdec(substr(self::digest([self::LABEL, 'code', $contactId, $keyA, $keyB, $numberA, $numberB]), 0, 12));

        return str_pad((string) (int) fmod((float) $first, 1000000.0), 6, '0', STR_PAD_LEFT);
    }

    /** Whether this side stays A when both started at once: the key that sorts first as text does. */
    public static function stays(string $ownKey, string $theirKey): bool
    {
        return strcmp($ownKey, $theirKey) < 0;
    }

    /**
     * The media in a yes, in the order given, or [] for anything that is not a short list of them, each once.
     *
     * @return list<string>
     */
    public static function media(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::VIA_MOST) {
            return [];
        }
        foreach ($value as $one) {
            if (!self::whole(self::MEDIUM, $one)) {
                return [];
            }
        }

        return count(array_unique($value)) === count($value) ? $value : [];
    }

    /**
     * [message, null] for the aamio_pair of a message when it is a step this version reads, else [null, why not].
     *
     * A message is {"v": 1, "id": the contact, "step": ...} and what the step carries: commit, number, or via.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function read(mixed $data): array
    {
        if (!self::isObject($data)) {
            return [null, 'not_an_object'];
        }
        $version = $data['v'] ?? null;
        // 1 and 1.0 are the same number in every runtime, and true is no number.
        if (!(is_int($version) || is_float($version)) || $version != self::VERSION) {
            return [null, 'not_this_version'];
        }
        if (!self::isId($data['id'] ?? null)) {
            return [null, 'invalid_id'];
        }
        $step = $data['step'] ?? null;
        if (!is_string($step) || !in_array($step, self::STEPS, true)) {
            return [null, 'invalid_step'];
        }
        $message = ['v' => self::VERSION, 'id' => $data['id'], 'step' => $step];
        if ($step === 'commit') {
            if (!self::isCommitment($data['commit'] ?? null)) {
                return [null, 'invalid_commit'];
            }
            $message['commit'] = $data['commit'];
        } elseif ($step === 'number' || $step === 'reveal') {
            if (!self::isNumber($data['number'] ?? null)) {
                return [null, 'invalid_number'];
            }
            $message['number'] = $data['number'];
        } elseif ($step === 'yes') {
            $message['via'] = self::media($data['via'] ?? null);
        }

        return [$message, null];
    }

    /**
     * A pairing as it is kept with its contact, its fields in the order every runtime writes them.
     *
     * @param array<string, mixed> $held
     * @return array<string, mixed>
     */
    private static function made(string $role, string $state, array $held = []): array
    {
        return array_merge([
            'role' => $role, 'state' => $state, 'mine' => null, 'theirs' => null, 'commit' => null, 'code' => null, 'said' => null, 'heard' => null, 'name' => null,
            'via' => [], 'their_via' => null, 'out' => null, 'why' => null, 'bound' => null,
        ], $held);
    }

    /** Whether what a contact holds as its pairing is one this version can go on with: every field there, and what its state needs of them. */
    public static function isPair(mixed $pair): bool
    {
        if (!is_array($pair) || !in_array($pair['role'] ?? null, ['a', 'b'], true) || !is_string($pair['state'] ?? null) || !in_array($pair['state'], self::STATES, true)) {
            return false;
        }
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $pair)) {
                return false;
            }
        }
        $state = $pair['state'];
        $role = $pair['role'];
        if ($state === 'done' || $state === 'over') {
            return true;
        }
        if (!in_array($pair['said'], [null, 'yes'], true) || !in_array($pair['heard'], [null, 'yes'], true) || !is_array($pair['via']) || !array_is_list($pair['via'])) {
            return false;
        }
        if ($state === 'asked') {
            return $role === 'b' && self::isCommitment($pair['commit']);
        }
        if (!self::isNumber($pair['mine']) || !self::isCommitment($pair['commit'])) {
            return false;
        }
        if ($state === 'invited') {
            return $role === 'a';
        }
        if ($state === 'joined') {
            return $role === 'b';
        }
        if (!self::isNumber($pair['theirs'])) {
            return false;
        }
        if ($state === 'answered') {
            return $role === 'a';
        }

        return self::whole(self::CODE, $pair['code']);
    }

    /**
     * The pairing a contact holds: null when none was begun, the pairing when it can be gone on with, and one that
     * is over when what is there cannot be read. A contact has one attempt, and a record that broke does not give it
     * another.
     *
     * @return array<string, mixed>|null
     */
    public static function of(mixed $record): ?array
    {
        $held = is_array($record) ? ($record['pair'] ?? null) : null;
        if ($held === null) {
            return null;
        }

        return self::isPair($held) ? $held : self::made('b', 'over', ['why' => 'unreadable']);
    }

    /**
     * @param array<string, mixed> $pair
     * @param array<string, mixed> $held
     * @return array<string, mixed>
     */
    private static function over(array $pair, string $why, array $held = []): array
    {
        return array_merge($pair, ['state' => 'over', 'why' => $why], $held);
    }

    // -------------------------------------------------------------------------------------------- what this side does

    /**
     * [the pairing, the message] when this side starts: it is A, and its number is locked in the commitment.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function start(string $contactId, string $ownKey, string $theirKey, string $number): array
    {
        $commit = self::commitment($contactId, $ownKey, $theirKey, $number);

        return [self::made('a', 'invited', ['mine' => $number, 'commit' => $commit]), ['v' => self::VERSION, 'id' => $contactId, 'step' => 'commit', 'commit' => $commit]];
    }

    /**
     * [the pairing, the message] when this side joins theirs: it is B, and gives its number.
     *
     * @param array<string, mixed> $pair
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function join(array $pair, string $contactId, string $number): array
    {
        return [array_merge($pair, ['state' => 'joined', 'mine' => $number]), ['v' => self::VERSION, 'id' => $contactId, 'step' => 'number', 'number' => $number]];
    }

    /**
     * [the pairing, the message] when A has their number: it shows its own, and knows the code.
     *
     * @param array<string, mixed> $pair
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function reveal(array $pair, string $contactId, string $ownKey, string $theirKey): array
    {
        $code = self::code($contactId, $ownKey, $theirKey, $pair['mine'], $pair['theirs']);

        return [array_merge($pair, ['state' => 'code', 'code' => $code]), ['v' => self::VERSION, 'id' => $contactId, 'step' => 'reveal', 'number' => $pair['mine']]];
    }

    /**
     * [the pairing, the message] when this owner has said the digits the other side shows, and they are these.
     *
     * name is what the partner is to be called here, and via the media this side can bind, in order.
     *
     * @param array<string, mixed> $pair
     * @param list<string> $via
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function confirm(array $pair, string $contactId, string $name, array $via): array
    {
        $agreed = $pair['heard'] === 'yes';

        return [array_merge($pair, ['state' => $agreed ? 'agreed' : 'code', 'said' => 'yes', 'name' => $name, 'via' => array_values($via)]),
            ['v' => self::VERSION, 'id' => $contactId, 'step' => 'yes', 'via' => array_values($via)]];
    }

    /**
     * [the pairing, the message] when this owner says no: it is over, and the other side is told.
     *
     * @param array<string, mixed> $pair
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function refuse(array $pair, string $contactId): array
    {
        return [self::over($pair, 'refused_here', ['said' => 'no']), ['v' => self::VERSION, 'id' => $contactId, 'step' => 'no']];
    }

    /**
     * The message of the step this side sent last, made again from what is kept, or null when there is none to send
     * again: for a step that was written down and never left. A pairing that is over sends its no again and nothing
     * else, and one that is done sends nothing.
     *
     * @return array<string, mixed>|null
     */
    public static function message(mixed $pair, string $contactId): ?array
    {
        $out = self::isPair($pair) ? $pair['out'] : null;
        $step = is_array($out) ? ($out['step'] ?? null) : null;
        if ($step === 'no') {
            return $pair['said'] === 'no' ? ['v' => self::VERSION, 'id' => $contactId, 'step' => 'no'] : null;
        }
        if ($step === null || $pair['state'] === 'done' || $pair['state'] === 'over') {
            return null;
        }
        if ($step === 'commit' && $pair['role'] === 'a') {
            return ['v' => self::VERSION, 'id' => $contactId, 'step' => 'commit', 'commit' => $pair['commit']];
        }
        if ($step === ($pair['role'] === 'b' ? 'number' : 'reveal') && self::isNumber($pair['mine'])) {
            return ['v' => self::VERSION, 'id' => $contactId, 'step' => $step, 'number' => $pair['mine']];
        }
        if ($step === 'yes' && $pair['said'] === 'yes') {
            return ['v' => self::VERSION, 'id' => $contactId, 'step' => 'yes', 'via' => self::media($pair['via'])];
        }

        return null;
    }

    /**
     * What aamio poke pair does for a contact as it stands: start, join, reveal, show, finish, or wait, done, over.
     *
     * pair is what of gave: null, or a pairing that can be gone on with or is over.
     *
     * @param array<string, mixed>|null $pair
     */
    public static function next(?array $pair): string
    {
        if ($pair === null) {
            return 'start';
        }
        $state = $pair['state'];
        if ($state === 'asked') {
            return 'join';
        }
        if ($state === 'answered') {
            return 'reveal';
        }
        if ($state === 'code') {
            return $pair['said'] === null ? 'show' : 'wait';
        }
        if ($state === 'agreed') {
            return 'finish';
        }
        if ($state === 'done' || $state === 'over') {
            return $state;
        }

        return 'wait';
    }

    // ------------------------------------------------------------------------------------------ what the other one sent

    /**
     * [the pairing after a step from the other side, what it was, whether it is another pairing than it was].
     *
     * pair is what of gave, and message one read let through, from the key this contact is with. What it was: asked,
     * gave_way, kept, answered, code, heard_yes, agreed, refused, mismatch, changed, same, unexpected or over. Only
     * refused, mismatch and changed end a pairing; same, unexpected, kept and over change nothing, which the third
     * says: an array is a value here, and has no self to be the same as.
     *
     * @param array<string, mixed>|null $pair
     * @param array<string, mixed> $message
     * @return array{0: array<string, mixed>|null, 1: string, 2: bool}
     */
    public static function take(?array $pair, string $contactId, string $ownKey, string $theirKey, array $message): array
    {
        [$after, $was] = self::taken($pair, $contactId, $ownKey, $theirKey, $message);

        return [$after, $was, !in_array($was, ['same', 'unexpected', 'kept', 'over'], true)];
    }

    /**
     * @param array<string, mixed>|null $pair
     * @param array<string, mixed> $message
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private static function taken(?array $pair, string $contactId, string $ownKey, string $theirKey, array $message): array
    {
        $step = $message['step'];
        if ($pair !== null && ($pair['state'] === 'done' || $pair['state'] === 'over')) {
            return [$pair, 'over'];
        }
        if ($step === 'commit') {
            if ($pair === null) {
                return [self::made('b', 'asked', ['commit' => $message['commit']]), 'asked'];
            }
            if ($pair['role'] === 'a') {
                if ($pair['state'] !== 'invited') {
                    return [$pair, 'unexpected'];
                }
                if (self::stays($ownKey, $theirKey)) {
                    return [$pair, 'kept'];
                }

                return [self::made('b', 'asked', ['commit' => $message['commit']]), 'gave_way'];
            }

            return $message['commit'] === $pair['commit'] ? [$pair, 'same'] : [self::over($pair, 'changed'), 'changed'];
        }
        if ($pair === null) {
            return [$pair, 'unexpected'];
        }
        if ($step === 'no') {
            return [self::over($pair, 'refused_there', ['heard' => 'no']), 'refused'];
        }
        if ($step === 'number') {
            if ($pair['role'] !== 'a') {
                return [$pair, 'unexpected'];
            }
            if ($pair['state'] === 'invited') {
                return [array_merge($pair, ['state' => 'answered', 'theirs' => $message['number']]), 'answered'];
            }

            return $message['number'] === $pair['theirs'] ? [$pair, 'same'] : [self::over($pair, 'changed'), 'changed'];
        }
        if ($step === 'reveal') {
            if ($pair['role'] !== 'b' || $pair['state'] === 'asked') {
                return [$pair, 'unexpected'];
            }
            if ($pair['state'] === 'joined') {
                if (self::commitment($contactId, $theirKey, $ownKey, $message['number']) !== $pair['commit']) {
                    return [self::over($pair, 'reveal_mismatch'), 'mismatch'];
                }
                $code = self::code($contactId, $theirKey, $ownKey, $message['number'], $pair['mine']);

                return [array_merge($pair, ['state' => 'code', 'theirs' => $message['number'], 'code' => $code]), 'code'];
            }

            return $message['number'] === $pair['theirs'] ? [$pair, 'same'] : [self::over($pair, 'changed'), 'changed'];
        }
        // yes: only once this side's number is out, since before that the other side can have no code to say yes to.
        if (!in_array($pair['state'], ['joined', 'code', 'agreed'], true) || ($pair['role'] === 'a' && $pair['state'] === 'joined')) {
            return [$pair, 'unexpected'];
        }
        if ($pair['heard'] === 'yes') {
            return [$pair, 'same'];
        }
        $heard = array_merge($pair, ['heard' => 'yes', 'their_via' => array_values($message['via'] ?? [])]);
        if ($pair['state'] === 'code' && $pair['said'] === 'yes') {
            return [array_merge($heard, ['state' => 'agreed']), 'agreed'];
        }

        return [$heard, 'heard_yes'];
    }

    // --------------------------------------------------------------------------------------------- what is bound, shown

    /**
     * The media this side can bind, as it says them with its yes.
     *
     * The one who knocked offers what the card named, in the card's order, of what this machine has a transport for.
     * The one who was knocked on does not know which card it was, and offers what this machine has.
     *
     * @return list<string>
     */
    public static function offer(mixed $role, mixed $cardVia, mixed $mediaHere): array
    {
        $here = array_values(array_filter(is_array($mediaHere) ? $mediaHere : [], static fn (mixed $one): bool => self::whole(self::MEDIUM, $one)));
        $wanted = $here;
        if ($role === 'knocker') {
            $wanted = [];
            foreach (is_array($cardVia) ? $cardVia : [] as $entry) {
                $medium = is_string($entry) ? explode(':', $entry, 2)[0] : null;
                if ($medium !== null && $medium !== 'internet' && in_array($medium, $here, true)) {
                    $wanted[] = $medium;
                }
            }
        }

        return array_slice(array_values(array_unique($wanted)), 0, self::VIA_MOST);
    }

    /**
     * The medium both bind, or null for the internet alone: the first the one who knocked offered that the other has.
     *
     * role is this side's in the contact, knocker or answerer, so both sides read the two lists the same way.
     */
    public static function chosen(mixed $role, mixed $via, mixed $theirVia): ?string
    {
        $ours = self::media($via);
        $theirs = self::media($theirVia);
        [$knocker, $answerer] = $role === 'knocker' ? [$ours, $theirs] : [$theirs, $ours];
        foreach ($knocker as $medium) {
            if (in_array($medium, $answerer, true)) {
                return $medium;
            }
        }

        return null;
    }

    /**
     * A pairing as its owner is shown it, or null for none. The code is there while it is to be compared, and not
     * after.
     *
     * @param array<string, mixed>|null $pair
     * @return array<string, mixed>|null
     */
    public static function view(?array $pair): ?array
    {
        if ($pair === null) {
            return null;
        }
        $state = $pair['state'];

        return ['state' => $state, 'started_by' => $pair['role'] === 'a' ? 'you' : 'them', 'code' => $state === 'code' || $state === 'agreed' ? $pair['code'] : null,
            'you' => $pair['said'], 'they' => $pair['heard'], 'name' => $pair['name'], 'bound' => $pair['bound'], 'why' => $pair['why']];
    }

    // -------------------------------------------------------------------------------------------------- what is said

    /** What a step from the other side was, in words, for the contact it was a step of. */
    public static function told(string $taken, string $contactId): string
    {
        return str_replace('%(id)s', $contactId, self::TOLD[$taken]);
    }

    /**
     * Where a pairing stands and what comes next, in words for its owner. view is what view gave, or null.
     *
     * yes is how this side's own yes stands, once it has said it: left (or not said), waiting when it has not reached
     * them, and sending while the proof of work their inbox asks for is still being done here.
     *
     * @param array<string, mixed>|null $view
     */
    public static function said(string $contactId, ?array $view, string $yes = 'left'): string
    {
        if ($view === null) {
            return 'No pairing has begun with this contact. aamio poke pair ' . $contactId . ' asks them.';
        }
        $state = $view['state'];
        $name = $view['name'];
        if ($state === 'invited') {
            return 'You asked to become partners. Nothing more happens until they join: a read brings their number in, and aamio poke pair ' . $contactId . ' then shows the six digits.';
        }
        if ($state === 'asked') {
            return 'They ask to become partners, and nothing is sent before you join: aamio poke pair ' . $contactId . '.';
        }
        if ($state === 'joined') {
            return 'You joined. A read brings their number in, and aamio poke pair ' . $contactId . ' then shows the six digits.';
        }
        if ($state === 'answered') {
            return 'Their number has come: aamio poke pair ' . $contactId . ' shows the six digits.';
        }
        if ($state === 'code' && $view['you'] === 'yes' && $yes === 'waiting') {
            return 'You have said yes, and it has not reached them yet: aamio poke pair ' . $contactId . ' sends it again. When it has, and their yes has come, ' . $name . ' is written as your partner.';
        }
        if ($state === 'code' && $view['you'] === 'yes' && $yes === 'sending') {
            return 'You have said yes, and it is still being sent, with the proof of work their inbox asks for. When it has gone and their yes has come, ' . $name . ' is written as your partner.';
        }
        if ($state === 'code' && $view['you'] === 'yes') {
            return 'You have said yes. When their yes has come, which a read brings in, ' . $name . ' is written as your partner.';
        }
        if ($state === 'code') {
            return 'This side shows ' . $view['code'] . '. Get the six digits the other side shows by a way you trust, side by side or read aloud, and never in a message through this contact. '
                . 'When they are the same: aamio poke pair ' . $contactId . ' --code DIGITS --name NAME, with their digits and the name you want them under. '
                . 'When they differ, somebody may stand between you: aamio poke pair ' . $contactId . ' --no ends it, and nobody is added.';
        }
        if ($state === 'agreed' && $yes === 'waiting') {
            return 'Both of you have said yes, and yours has not reached them yet: aamio poke pair ' . $contactId . ' sends it again, and ' . $name . ' is written as your partner when it has.';
        }
        if ($state === 'agreed' && $yes === 'sending') {
            return 'Both of you have said yes, and yours is still being sent, with the proof of work their inbox asks for: ' . $name . ' is written as your partner when it has gone.';
        }
        if ($state === 'agreed') {
            return 'Both of you have said yes, and ' . $name . ' is written as your partner at the next read, or at aamio poke pair ' . $contactId . '.';
        }
        if ($state === 'done') {
            // A transport may be called 0, which is a name and no false (a review of 12 December 2026).
            $bound = is_string($view['bound']) && $view['bound'] !== '' ? ', bound to ' . $view['bound'] . ': messages to them go over it, and aamio transport unbind takes that back' : '';

            return $name . ' is your partner now, in the address book' . $bound . '. The contact ends at its time, and the partner stays.';
        }

        return is_string($view['why']) && array_key_exists($view['why'], self::OVER) ? self::OVER[$view['why']] : self::OVER_OTHER;
    }
}
