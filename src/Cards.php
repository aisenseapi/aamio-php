<?php

declare(strict_types=1);

namespace Aamio;

/**
 * Signed cards, format 1: the card of a scope made in this home, made here and signed with this home's key.
 *
 *     aamio:scope/ADDRESS?n=NAME&t=EXPIRES&v=MEDIA&k=KEY
 *     aamio:card-proof/1/SIGNATURE
 *
 * The card is the one aamio-earshot plays and aamio-qrcast shows, and both check the proof beside it. The core makes
 * the whole card from what this home holds: the scope's write address, this home's public key, and for each medium the
 * first address this machine's transport for it says it is reached at. A caller gives the scope's name, a name for the
 * card, how long it is good and the media alone. So no caller, a model over MCP among them, can have this key sign an
 * address, a key or a route that is not this home's own, and only a scope made here is signed: one added from elsewhere
 * may be read by whoever shared it. A signed card always has an end, since it can be copied and shown by anyone until
 * then.
 *
 * The proof is an Ed25519 signature over aamio:card-proof/1, a zero byte and the card's bytes, written as 86 characters
 * of base64url after aamio:card-proof/1/: 105 bytes. No other signature aamio makes starts so. Those start aamio-v1,
 * aamio-presence-v1, aamio-board-v1, aamio-board-delete-v1, aamio-receipt-v1 or carry-v1's domain. The same as
 * aamio-python's aamio.cards.
 */
final class Cards
{
    public const PREFIX = 'aamio:scope/';
    public const PROOF_PREFIX = 'aamio:card-proof/1/';
    public const SIGNING_INPUT = "aamio:card-proof/1\x00";
    public const MAX_BYTES = 128;
    public const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D';
    public const MEDIUM = '/^[a-z0-9][a-z0-9_-]{0,31}$/D';
    public const ENTRY = '/^([a-z0-9][a-z0-9_-]{0,31})(?::([A-Za-z0-9._:-]{1,64}))?$/D';
    public const INTERNET = 'internet';
    public const VIA_MOST = 3;
    public const VALID_FOR_DEFAULT = 3600;
    public const VALID_FOR_MIN = 60;
    public const VALID_FOR_MAX = 86400;
    // What follows reads a card somebody else made, for poke send --card. The rules are the ones aamio-earshot and
    // aamio-qrcast read a card by, and the shared vectors in tests/card_vectors.json hold this class to them as well.
    public const ADDRESS = '/^[a-z2-7]{20}$/D';
    // A scope key or a thread's read key, as aamio makes them: never taken for a public key.
    public const KEY_SHAPED = '/^[a-z0-9]{26,64}$/D';
    // Unix seconds, as a card carries them: nine to eleven digits.
    public const EXPIRY = '/^[0-9]{9,11}$/D';
    // A public key as aamio prints it: 32 bytes of Ed25519 in base64url without padding.
    public const PUBLIC_KEY = '/^[A-Za-z0-9_-]{43}$/D';
    public const PROOF_KIND = 'aamio:card-proof/';
    public const PROOF_BYTES = 105;
    public const SIGNATURE = '/^[A-Za-z0-9_-]{86}$/D';
    public const PRINTABLE = '/^[ -~]+$/D';

    public static function mediumOf(string $entry): string
    {
        return explode(':', $entry, 2)[0];
    }

    /**
     * The card's text, in the order aamio-earshot and aamio-qrcast make it: n, t, v and k.
     *
     * @param list<string>|null $via
     */
    public static function text(string $address, string $key, int $expires, ?string $name = null, ?array $via = null): string
    {
        // t has nine digits at least: every reader takes 9 to 11, and a machine with no clock that starts at 1970 makes a
        // card that ends at a time of a few digits (a review of 13 December 2026).
        $parts = array_merge($name !== null && $name !== '' ? ['n=' . $name] : [], [sprintf('t=%09d', $expires)], $via !== null && $via !== [] ? ['v=' . implode(',', $via)] : [], ['k=' . $key]);

        return self::PREFIX . $address . '?' . implode('&', $parts);
    }

    /** The proof of the card by $keys: the prefix, and the signature over the signing input and the card. */
    public static function proof(Keys $keys, string $card): string
    {
        return self::PROOF_PREFIX . $keys->sign(self::SIGNING_INPUT . $card);
    }

    /**
     * The media a caller asked for, alone, each once and at most three, from a list or a text with commas, or null for
     * none. internet alone is what a card without v says, so it adds nothing. An InvalidArgumentException says what is
     * wrong.
     *
     * @return list<string>|null
     */
    public static function media(mixed $via): ?array
    {
        if ($via === null || $via === '' || $via === []) {
            return null;
        }
        if (is_string($via)) {
            $via = explode(',', $via);
        }
        if (!is_array($via) || !array_is_list($via) || count($via) > self::VIA_MOST || array_filter($via, static fn (mixed $entry): bool => !is_string($entry)) !== []) {
            throw new \InvalidArgumentException('via is the media you prefer answers over, in order, at most three and each once');
        }
        foreach ($via as $entry) {
            if (str_contains($entry, ':')) {
                throw new \InvalidArgumentException('give the media alone, as lan or bt: where this machine is reached on each comes from its own transports, never from a caller');
            }
            if (preg_match(self::MEDIUM, $entry) !== 1) {
                throw new \InvalidArgumentException($entry . ' is no medium: a medium is 1 to 32 characters of a-z, 0-9, _ and -, as internet, lan or bt');
            }
        }
        if (count(array_unique($via)) !== count($via)) {
            throw new \InvalidArgumentException('each medium once');
        }

        return $via === [self::INTERNET] ? null : $via;
    }

    /**
     * Each medium asked for, other than internet, given the first address this machine's transport for it says it is
     * reached at, or alone when it gives none a card can carry. $mediaHere and $here are what the transports say, as an
     * add-on that needs media and here gets them. An OutOfBoundsException names a medium no enabled transport here
     * carries.
     *
     * @param list<string> $asked
     * @return list<string>
     */
    public static function routes(array $asked, array $mediaHere, array $here): array
    {
        $ours = [];
        foreach ($mediaHere as $item) {
            if (is_array($item)) {
                $ours[] = $item['medium'] ?? null;
            }
        }
        $entries = [];
        foreach ($asked as $medium) {
            if ($medium === self::INTERNET) {
                $entries[] = $medium;
                continue;
            }
            if (!in_array($medium, $ours, true)) {
                throw new \OutOfBoundsException($medium);
            }
            $address = null;
            foreach ($here as $item) {
                if (!is_array($item) || ($item['medium'] ?? null) !== $medium || !is_array($item['here'] ?? null) || !array_is_list($item['here'])) {
                    continue;
                }
                foreach ($item['here'] as $candidate) {
                    if (is_string($candidate) && preg_match(self::ENTRY, $candidate) === 1 && self::mediumOf($candidate) === $medium) {
                        $address = $candidate;
                        break 2;
                    }
                }
            }
            $entries[] = $address ?? $medium;
        }

        return $entries;
    }

    /**
     * The entries in a v, each a medium or medium:address, or null when the text is not one: at most VIA_MOST, each
     * medium once, and internet never with an address.
     *
     * @return list<string>|null
     */
    private static function entries(string $via): ?array
    {
        $entries = explode(',', $via);
        if (count($entries) > self::VIA_MOST) {
            return null;
        }
        foreach ($entries as $entry) {
            if (preg_match(self::ENTRY, $entry) !== 1) {
                return null;
            }
        }
        $media = array_map([self::class, 'mediumOf'], $entries);
        if (count(array_unique($media)) !== count($media)) {
            return null;
        }
        foreach ($entries as $entry) {
            if ($entry !== self::INTERNET && self::mediumOf($entry) === self::INTERNET) {
                return null;
            }
        }

        return $entries;
    }

    /** Whether $key is a public key as aamio prints it, and not a secret of the shape a card refuses. */
    private static function isPublic(mixed $key): bool
    {
        if (!is_string($key) || preg_match(self::PUBLIC_KEY, $key) !== 1 || preg_match(self::KEY_SHAPED, $key) === 1) {
            return false;
        }
        $raw = base64_decode(strtr($key, '-_', '+/') . '=', true);

        return is_string($raw) && strlen($raw) === 32 && rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') === $key;
    }

    /**
     * The card in a text, with via and key when it carries them, or CardNotUnderstood. via is the entries as the card
     * has them: a medium, or medium:address.
     *
     * @return array<string, mixed>
     */
    public static function read(mixed $text): array
    {
        if (!is_string($text) || !str_starts_with($text, self::PREFIX)) {
            throw new CardNotUnderstood('not_an_aamio_card');
        }
        $rest = substr($text, strlen(self::PREFIX));
        $mark = strpos($rest, '?');
        $address = $mark === false ? $rest : substr($rest, 0, $mark);
        if (preg_match(self::ADDRESS, $address) !== 1) {
            throw new CardNotUnderstood('not_a_write_address');
        }
        $found = ['n' => null, 't' => null, 'v' => null, 'k' => null];
        $seen = [];
        if ($mark !== false) {
            foreach (explode('&', substr($rest, $mark + 1)) as $part) {
                $equals = strpos($part, '=');
                $key = $equals === false ? $part : substr($part, 0, $equals);
                if (!array_key_exists($key, $found) || $equals === false || isset($seen[$key])) {
                    throw new CardNotUnderstood('not_this_version');
                }
                $seen[$key] = true;
                $value = substr($part, $equals + 1);
                if ($key === 'n' && preg_match(self::NAME, $value) !== 1) {
                    throw new CardNotUnderstood('invalid_name');
                }
                if ($key === 't' && preg_match(self::EXPIRY, $value) !== 1) {
                    throw new CardNotUnderstood('invalid_expiry');
                }
                if ($key === 'v' && self::entries($value) === null) {
                    throw new CardNotUnderstood('invalid_via');
                }
                if ($key === 'k' && !self::isPublic($value)) {
                    throw new CardNotUnderstood('invalid_key');
                }
                $found[$key] = $value;
            }
        }
        $heard = ['kind' => 'scope', 'address' => $address, 'name' => $found['n'], 'expires_at' => $found['t'] !== null ? (int) $found['t'] : null];
        // A card without v and k reads as it always did, and one with them says them.
        if ($found['v'] !== null) {
            $heard['via'] = explode(',', $found['v']);
        }
        if ($found['k'] !== null) {
            $heard['key'] = $found['k'];
        }

        return $heard;
    }

    /** Whether a text is the proof of a card, as its start says, rather than a card or anything else. */
    public static function isProof(mixed $text): bool
    {
        return is_string($text) && str_starts_with($text, self::PROOF_KIND);
    }

    /**
     * verified when $proof is the signature over the card text by the key it carries, and invalid_proof otherwise.
     *
     * $text is a card read takes. The rules are libsodium's, as sodium_crypto_sign_verify_detached verifies: the key
     * canonical and not of small order, S below L, and R not of small order. Encodings that other libraries let through
     * are in the vectors.
     */
    public static function signature(mixed $text, mixed $proof): string
    {
        $key = self::read($text)['key'] ?? null;
        if ($key === null || !is_string($proof) || strlen($proof) !== self::PROOF_BYTES || !str_starts_with($proof, self::PROOF_PREFIX)) {
            return 'invalid_proof';
        }
        $encoded = substr($proof, strlen(self::PROOF_PREFIX));
        if (preg_match(self::SIGNATURE, $encoded) !== 1) {
            return 'invalid_proof';
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/') . '==', true);
        if (!is_string($raw) || rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') !== $encoded) {
            return 'invalid_proof';
        }
        try {
            $public = base64_decode(strtr($key, '-_', '+/') . '=', true);
            $fits = is_string($public) && sodium_crypto_sign_verify_detached($raw, self::SIGNING_INPUT . $text, $public);
        } catch (\Throwable) {
            return 'invalid_proof';
        }

        return $fits ? 'verified' : 'invalid_proof';
    }

    /**
     * What a card and the proof beside it are in format 1, the first that applies: invalid_card, unverified when $proof is
     * null, invalid_proof, expired when $now is at or past t, or verified. Verified says that whoever holds the key on the card made this card. It does not say whose key that is.
     */
    public static function check(mixed $text, mixed $proof, int|float|null $now): string
    {
        if (!is_string($text) || strlen($text) > self::MAX_BYTES || preg_match(self::PRINTABLE, $text) !== 1) {
            return 'invalid_card';
        }
        try {
            $found = self::read($text);
        } catch (CardNotUnderstood) {
            return 'invalid_card';
        }
        if ($proof === null) {
            return 'unverified';
        }
        if (self::signature($text, $proof) !== 'verified') {
            return 'invalid_proof';
        }
        // now null leaves the end unjudged: a machine whose clock is not trusted leaves it to the machine that made the card.
        if ($now !== null && $found['expires_at'] !== null && $now >= $found['expires_at']) {
            return 'expired';
        }

        return 'verified';
    }
}
