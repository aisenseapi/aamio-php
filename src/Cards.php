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
        $parts = array_merge($name !== null && $name !== '' ? ['n=' . $name] : [], ['t=' . $expires], $via !== null && $via !== [] ? ['v=' . implode(',', $via)] : [], ['k=' . $key]);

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
}
