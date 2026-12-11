<?php

declare(strict_types=1);

namespace Aamio;

/**
 * A poke as a contact invitation: who asks, where, and where an answer goes,
 * read from the post as it is.
 *
 * A poke is the same thing whoever is at either end: a person who wants to
 * reach a friend, an agent that wants to reach its owner, a device that tells
 * another one something, two services. Nothing on the wire says which, and
 * nothing new goes on the wire: a poke is a need on the board, signed with the
 * sender's key, that carries the sender's reply inbox (w) in its signed body,
 * tagged poke.<prefix> on the open board or in a scope, or any need in a scope
 * the receiver marked as a door. This class turns what was kept of such a post
 * into one contact object, and keys the one first answer each invitation gets,
 * so that it is sent once whatever happens around it: a second call, a
 * restart, a lost response.
 *
 * The contact object is a view of the post, not a proof of its own. The board
 * checked the signature when the post was made; a list does not carry the
 * signature or the signed bytes, so nothing here claims offline verification.
 * A signature names a key, never a person, and a reply inbox named by the
 * sender is where an answer goes, not a promise about who reads it.
 *
 * The same as aamio-python's aamio.contact and the Node runtime's
 * node-contact.js, and tested against the same file, tests/poke_vectors.json:
 * a home is read by whichever runtime runs in it, so the key of an answer and
 * what is told of a poke are the same from each. What JSON calls an object is
 * a \stdClass here and a list is a list, as json_decode gives them without its
 * second argument: read as arrays, {} and [] are one value, and a post whose
 * id is a number is not a member's name any more.
 */
final class Contact
{
    public const VERSION = 1;
    /** The kinds of place a poke comes from, told by the place's address and never by its local name. */
    public const KINDS = ['open', 'scope', 'door'];
    /** Said when the client posts a poke without words: the board asks for a title and a text. */
    public const DEFAULT_TITLE = 'Contact request';
    public const DEFAULT_TEXT = 'I would like to get in touch.';

    /** A list as JSON has one, and not an object read as an array. */
    public static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /** Whether $value is an exact hash prefix: eight lowercase hex characters. */
    public static function isPrefix(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{8}\z/', $value) === 1;
    }

    /** The w of a post when it looks like an inbox address, else null. */
    public static function replyAddress(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{8,128}\z/', $value) === 1 ? $value : null;
    }

    /**
     * Whether a value of JSON counts as yes, as the reference weighs one: false, null, 0, the empty text and what
     * holds nothing are no, and everything else is yes. Not PHP's own weighing, where the text "0" is no.
     */
    public static function yes(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '';
        }
        if ($value instanceof \stdClass) {
            return get_object_vars($value) !== [];
        }

        return (bool) $value;
    }

    /** A whole number as JSON has it and never true: an index into the places. */
    private static function isIndex(mixed $value, int $length): bool
    {
        return is_int($value) && $value >= 0 && $value < $length;
    }

    /**
     * The places of where a post was listed in that can have listed it, as indexes into $where.
     *
     * Never a place other than the scope the post's own signed body names: a post that names a scope is not believed
     * from the open board or from another scope, and one whose scope field is not an address is believed nowhere. One
     * that names none is believed where it was read, as a service from before scopes lists it.
     *
     * @param list<mixed> $at
     * @param list<\stdClass> $where
     * @return list<int>
     */
    public static function listedAt(array $at, array $where, \stdClass $post): array
    {
        $named = property_exists($post, 'scope');
        if ($named && !is_string($post->scope)) {
            return [];
        }
        $claimed = $named ? $post->scope : null;
        $keep = [];
        foreach ($at as $index) {
            if (!self::isIndex($index, count($where))) {
                continue;
            }
            if ($claimed !== null && $claimed !== ($where[$index]->address ?? null)) {
                continue;
            }
            $keep[] = $index;
        }

        return $keep;
    }

    /**
     * open, scope or door for one place the listener read: by its address, never by its local name.
     *
     * A scope a person named "open" is still a scope.
     */
    public static function originKind(\stdClass $source): string
    {
        if (($source->address ?? null) === null) {
            return 'open';
        }

        return self::yes($source->door ?? null) ? 'door' : 'scope';
    }

    /**
     * Where a poke for this key was found, as kinds with the scope's own address: places the post was listed in that
     * make it a poke, the open board or a scope with the exact tag, or a door with or without it.
     *
     * @param list<mixed> $at
     * @param list<\stdClass> $where
     * @param list<mixed> $tags
     * @return list<\stdClass>
     */
    public static function originsOf(array $at, array $where, array $tags, string $ownTag): array
    {
        $origins = [];
        foreach ($at as $index) {
            if (!self::isIndex($index, count($where))) {
                continue;
            }
            $source = $where[$index];
            if (!self::yes($source->door ?? null) && !in_array($ownTag, $tags, true)) {
                continue;
            }
            $origin = (object) ['kind' => self::originKind($source), 'name' => $source->place ?? null, 'address' => $source->address ?? null];
            if (!self::holds($origins, $origin)) {
                $origins[] = $origin;
            }
        }

        return $origins;
    }

    /** Whether one of $origins is $origin, field for field. */
    public static function holds(array $origins, \stdClass $origin): bool
    {
        foreach ($origins as $one) {
            if ($one instanceof \stdClass && self::same($one, $origin)) {
                return true;
            }
        }

        return false;
    }

    /** Two values of JSON that are the same value: the same members with the same values, whatever order an object has them in. */
    public static function same(mixed $a, mixed $b): bool
    {
        if ($a instanceof \stdClass && $b instanceof \stdClass) {
            $left = get_object_vars($a);
            $right = get_object_vars($b);
            if (count($left) !== count($right)) {
                return false;
            }
            foreach ($left as $name => $value) {
                if (!array_key_exists($name, $right) || !self::same($value, $right[$name])) {
                    return false;
                }
            }

            return true;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b) || array_is_list($a) !== array_is_list($b)) {
                return false;
            }
            foreach ($a as $name => $value) {
                if (!array_key_exists($name, $b) || !self::same($value, $b[$name])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /**
     * The kinds of places a kept poke came from, or null. A poke kept by a version that kept no origins has none:
     * null, never a guess.
     *
     * @return list<string>|null
     */
    public static function originKinds(\stdClass $record): ?array
    {
        $origins = $record->origins ?? null;
        if (!self::isList($origins) || $origins === []) {
            return null;
        }
        $kinds = [];
        foreach ($origins as $one) {
            if ($one instanceof \stdClass && in_array($one->kind ?? null, self::KINDS, true) && !in_array($one->kind, $kinds, true)) {
                $kinds[] = $one->kind;
            }
        }

        return $kinds === [] ? null : $kinds;
    }

    /** The first eight hex of sha256 over a key, or null for what is no key: the same in all three runtimes. */
    public static function prefixOf(mixed $key): ?string
    {
        return is_string($key) && Codec::isKey($key) ? Keys::hashPrefixOf($key) : null;
    }

    /** A name the address book gave, as the other two runtimes weigh one: null and the empty text are no name, and "0" is one. */
    private static function named(?string $partner): bool
    {
        return $partner !== null && $partner !== '';
    }

    /** The objects among what a kept poke holds as its origins. */
    private static function origins(\stdClass $record): array
    {
        $origins = $record->origins ?? null;

        return self::isList($origins) ? array_values(array_filter($origins, static fn ($one) => $one instanceof \stdClass)) : [];
    }

    /**
     * The contact object of one kept poke, as the receiver is told of it.
     *
     * $partner is the name the receiver's own address book gives the sender's key, or null. In the first notice of a
     * key that is not in the address book there is no key, no inbox and no words: what it is, from what prefix, where
     * it came, and whether it can be answered. $full adds them.
     */
    public static function view(\stdClass $record, string $ownPrefix, ?string $partner = null, bool $full = false): \stdClass
    {
        $origins = self::origins($record);
        $tags = self::isList($record->tags ?? null) ? $record->tags : [];
        $doorOnly = $origins !== [] && !in_array('poke.' . $ownPrefix, $tags, true);
        foreach ($origins as $one) {
            $doorOnly = $doorOnly && ($one->kind ?? null) === 'door';
        }
        $w = self::replyAddress($record->w ?? null);
        $known = self::named($partner);
        $sender = ['hash_prefix' => self::prefixOf($record->key ?? null), 'relationship' => $known ? 'partner' : 'stranger'];
        if ($known) {
            // From the receiver's own address book, which the receiver trusts; never a name the sender gave itself.
            $sender['name'] = $partner;
        }
        if ($full) {
            $sender['key'] = $record->key ?? null;
        }
        $reply = $w !== null ? ['available' => true] : ['available' => false, 'reason' => 'contact_metadata_missing'];
        if ($full && $w !== null) {
            $reply += ['w' => $w, 'seal_to' => $record->key ?? null];
        }
        $shown = [];
        foreach ($origins as $one) {
            $origin = ['kind' => $one->kind ?? null, 'name' => $one->name ?? null];
            if ($full) {
                $origin['address'] = $one->address ?? null;
            }
            $shown[] = (object) $origin;
        }
        $contact = [
            'version' => self::VERSION,
            'type' => 'contact_invitation',
            'sender' => (object) $sender,
            'recipient' => (object) ($doorOnly ? ['mode' => 'door'] : ['mode' => 'tag', 'prefix' => $ownPrefix]),
            'reply' => (object) $reply,
            'origins' => $shown,
            'expires_at' => $record->expire_at ?? null,
            'content_trust' => 'untrusted',
        ];
        if ($known || $full) {
            $contact['introduction'] = (object) ['title' => property_exists($record, 'title') ? $record->title : '', 'text' => property_exists($record, 'text') ? $record->text : ''];
        }

        return (object) $contact;
    }

    /** Whether $text is whole characters: UTF-8, with no half of one. A text that is not has no digest. */
    public static function wellFormed(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    /**
     * A value as the text its digest is taken over: the names of an object in order, nothing between the parts, and
     * every character as it is but the ones JSON has to escape. Only what an answer's key and fingerprint are made of:
     * text, null, a truth value, a whole number, a list and an object of these.
     */
    public static function canonical(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_string($value)) {
            // Half of a character has no UTF-8 bytes of its own, so it has no digest either.
            if (!self::wellFormed($value)) {
                throw new \InvalidArgumentException('text with half a character has no digest');
            }

            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (self::isList($value)) {
            return '[' . implode(',', array_map([self::class, 'canonical'], $value)) . ']';
        }
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);
            // By bytes, which for UTF-8 is by character: the order the other two write the names in.
            $names = array_map('strval', array_keys($members));
            sort($names, SORT_STRING);
            $parts = [];
            foreach ($names as $name) {
                $parts[] = self::canonical($name) . ':' . self::canonical($value->{$name});
            }

            return '{' . implode(',', $parts) . '}';
        }
        throw new \InvalidArgumentException('a digest is taken over text, null, a truth value, a whole number, a list or an object of these');
    }

    /**
     * The one first answer of this home to this invitation on this board: the same key whichever person, model or
     * process makes it, and after a restart.
     */
    public static function actionKey(string $ownerHash, string $boardBase, string $postId): string
    {
        return 'cr-' . hash('sha256', self::canonical(['aamio-contact-reply-v1', $ownerHash, $boardBase, $postId]));
    }

    /** sha256 over the exact UTF-8 bytes of an answer's words, with nothing normalized. */
    public static function textDigest(string $text): string
    {
        if (!self::wellFormed($text)) {
            throw new \InvalidArgumentException('text with half a character has no digest');
        }

        return hash('sha256', $text);
    }

    /** What the first answer was: to which invitation, which key, which inbox, from which place, with which words. */
    public static function fingerprint(\stdClass $record, string $text): string
    {
        $scopes = [];
        foreach (self::origins($record) as $one) {
            $address = $one->address ?? null;
            if (is_string($address) && $address !== '' && !in_array($address, $scopes, true)) {
                $scopes[] = $address;
            }
        }
        sort($scopes, SORT_STRING);

        return hash('sha256', self::canonical((object) [
            'post_id' => $record->id ?? null,
            'sender_key' => $record->key ?? null,
            'reply_w' => $record->w ?? null,
            'scope_addresses' => $scopes,
            'text' => $text,
        ]));
    }
}
