<?php

declare(strict_types=1);

namespace Aamio;

/**
 * A home's contact link, and what a link or a public key someone gave is: aamio contact show and aamio contact inspect
 * on the command line, aamio_contact_show and aamio_contact_inspect over MCP.
 *
 *     https://poke.aamio.at/PREFIX#key=KEY
 *
 * A home with a key has a contact card that lasts as long as the key: this link, the form aamio ask takes. KEY is the
 * public key and PREFIX the first 8 hex characters of the SHA-256 of its 32 bytes. Whoever opens it on poke.aamio.at
 * gets Send a poke. It holds no inbox address, so it lets nobody read or write anything.
 *
 * The rules are those of tools/contact-vectors.py in the service's repository, and testdata/contact_vectors.json is the
 * same file in every client, so the same bytes get the same answer in Python, Node, PHP and the compiled program.
 * Nothing here reads a file or asks the network: the command line hands over what it read from the key file or from
 * standard input, and the MCP server its own key and the string it was called with.
 */
final class ContactLink
{
    /** The most bytes a contact may be. The command line reads one more, to know that more came. */
    public const LIMIT = 4096;
    public const SHOW_NOTE = 'Anyone with this link can ask you to get in touch. It holds your public key and no inbox address, and lets nobody read or write your messages.';
    public const INSPECT_NOTE = 'Well formed. That says nothing about who holds the key: compare the whole key with its owner.';
    /** A whole poke link and nothing else. $ is the end of the text, never the place before a last line break. */
    public const LINK = '/^https:\/\/poke\.aamio\.at\/([0-9a-f]{8})#key=([A-Za-z0-9_-]{43})$/D';
    /**
     * The points of small order, written as keys with the sign bit left out, as signature_vectors.json in the service's
     * repository has them: seven, which stand for the fourteen ways to write them. No private key gives one, and anybody
     * can use one, so such a key names nobody. This table and not a library's word, so that every client refuses the same
     * keys.
     */
    private const SMALL_ORDER = [
        '0000000000000000000000000000000000000000000000000000000000000000',
        '0100000000000000000000000000000000000000000000000000000000000000',
        '26e8958fc2b227b045c3f489f2ef98f0d5dfac05d3c63339b13802886d53fc05',
        'c7176a703d4dd84fba3c0b760d10670f2a2053fa2c39ccc64ec7fd7792ac037a',
        'ecffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7f',
        'edffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7f',
        'eeffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7f',
    ];

    /** What aamio contact show answers for the home whose public key is $key. */
    public static function card(string $key): array
    {
        return ['kind' => 'poke_link', 'link' => Ask::linkOf($key), 'key' => $key, 'hash_prefix' => Keys::hashPrefixOf($key), 'note' => self::SHOW_NOTE];
    }

    /**
     * public_service_only unless the service and the board are the public ones, as the runtime is given them. The link
     * names the window onto the public board, and a home on another service looks for its pokes on a board of its own,
     * where a poke sent from that window never comes. Said before the key file is looked at.
     */
    public static function checkPublic(string $host, string $board): void
    {
        if (rtrim($host, '/') !== Hosts::DEFAULT_HOST || rtrim($board, '/') !== Hosts::DEFAULT_BOARD) {
            throw new CodedRuntime('public_service_only', 'a contact link asks for pokes on the public board, and this home uses another service or board, by --host, AAMIO_HOST or AAMIO_BOARD, '
                . 'where it looks for them instead. Leave those out to use ' . Hosts::DEFAULT_HOST . ', or give the hash prefix aamio whoami shows to whoever is to poke you on the service you use');
        }
    }

    /**
     * The seed in a key file, as the runtime reads one: blanks around it are let be, and the rest is one line of 64
     * lowercase hex characters. key_unreadable for anything else, in words that repeat nothing of the file, since what is
     * in it may be the seed itself.
     */
    public static function seedOf(string $text, string $path): string
    {
        $seed = trim($text);
        if (preg_match('/^[0-9a-f]{64}$/D', $seed) !== 1) {
            throw new CodedRuntime('key_unreadable', $path . ' is not a key file this runtime can read, which holds the seed as one line of 64 lowercase hex characters and nothing else. '
                . 'Nothing was changed, and every other command stops at the same file: repair it, or move it away to start with a new key');
        }

        return $seed;
    }

    /**
     * What aamio contact inspect answers for the bytes it was given, or the refusal, in the order the vectors keep. The
     * words of a refusal repeat nothing of what was given, which may be anything, a secret pasted by mistake among it.
     */
    public static function inspect(string $given): array
    {
        if (strlen($given) > self::LIMIT) {
            throw new CodedInvalidArgument('contact_too_long', 'a contact is one link or one key of at most ' . self::LIMIT . ' bytes, and more came, so none of it was looked at');
        }
        if (preg_match('//u', $given) !== 1) {
            throw new CodedInvalidArgument('contact_unknown', 'what came is not UTF-8 text, so it is neither a contact link nor a key');
        }
        // The byte order marks at the start, which nobody sees: Windows PowerShell 5.1 sends one before what it pipes when
        // its window is set to UTF-8 and one more when $OutputEncoding is, and a file saved as UTF-8 with a mark begins
        // with one.
        while (str_starts_with($given, "\xEF\xBB\xBF")) {
            $given = substr($given, 3);
        }
        // One line end, as a file or echo leaves it, and only one: what is left must be the contact exactly.
        if (str_ends_with($given, "\r\n")) {
            $given = substr($given, 0, -2);
        } elseif (str_ends_with($given, "\n")) {
            $given = substr($given, 0, -1);
        }
        if ($given === '') {
            throw new CodedInvalidArgument('contact_empty', 'nothing came: give one contact link, https://poke.aamio.at/PREFIX#key=KEY, or one public key of 43 characters');
        }
        if (preg_match(self::LINK, $given, $found) === 1) {
            [$kind, $prefix, $key] = ['poke_link', $found[1], $found[2]];
        } elseif (Codec::isKey($given)) {
            [$kind, $prefix, $key] = ['key', null, $given];
        } else {
            throw new CodedInvalidArgument('contact_unknown', 'this is neither a contact link, https://poke.aamio.at/PREFIX#key=KEY, nor a public key of 43 characters: '
                . 'one of them alone, written exactly so, with at most one line end after it');
        }
        // The key first, then the prefix: a link whose key is no key is wrong whatever its prefix says.
        $raw = self::rawKey($key);
        if ($raw === null) {
            throw new CodedInvalidArgument('contact_key_invalid', 'the key is not written the one way its 32 bytes are written in base64url, so it is not the key it seems to be: ask its owner for it again');
        }
        if (in_array(bin2hex(substr($raw, 0, 31) . chr(ord($raw[31]) & 0x7f)), self::SMALL_ORDER, true)) {
            throw new CodedInvalidArgument('contact_key_nobody_holds', 'the key is a point of small order, which nobody holds and anybody can use, so it names nobody');
        }
        $own = substr(hash('sha256', $raw), 0, 8);
        if ($prefix !== null && $prefix !== $own) {
            throw new CodedInvalidArgument('contact_prefix_mismatch', "the link's prefix is not the first 8 hex characters of the SHA-256 of its key, so the link was changed or made wrong: ask its owner for it again");
        }

        return ['kind' => $kind, 'link' => Ask::linkOf($key), 'key' => $key, 'hash_prefix' => $own, 'note' => self::INSPECT_NOTE];
    }

    /** The 32 bytes of a key of 43 characters when the key is the one way to write them, and null when it is not. */
    private static function rawKey(string $key): ?string
    {
        try {
            $raw = Codec::unb64url($key);
        } catch (\SodiumException) {
            return null;
        }

        // Two bits of the last character are past the 256th, and set they spell the same bytes another way.
        return strlen($raw) === 32 && Codec::b64url($raw) === $key ? $raw : null;
    }
}
