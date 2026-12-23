<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * The owner's rules for taking a file offer without being asked (receive --accept-if).
 *
 * A rule is the owner's consent, written on the command line before anything arrives. It names the file, or its
 * SHA-256, and may bound its size: name=report-*.txt,max-bytes=4096 or sha256=<64 hex>. Every condition in a rule must
 * hold, and any one rule may accept. An offer no rule fits is declined, never taken. Without rules the owner is asked on
 * the terminal. The same as aamio-python's aamio_files.accept_rules, in the same words.
 */
final class AcceptRules
{
    public const LIMIT = 16384;
    private const WILD = '*?';

    /** One rule from its text, or an \InvalidArgumentException saying what is wrong with it. */
    public static function parseRule(string $text, int $limit = self::LIMIT): array
    {
        $rule = [];
        foreach (explode(',', $text) as $part) {
            $at = strpos($part, '=');
            [$key, $value] = $at === false ? [$part, ''] : [substr($part, 0, $at), substr($part, $at + 1)];
            if ($at === false || !in_array($key, ['name', 'max-bytes', 'sha256'], true) || array_key_exists($key, $rule) || $value === '') {
                throw new \InvalidArgumentException('"' . $text . '" is not a rule. Write name=..., max-bytes=... and sha256=..., separated by commas, each at most once.');
            }
            if ($key === 'max-bytes') {
                if (strlen($value) > strlen((string) $limit) || preg_match('/\A[0-9]+\z/', $value) !== 1 || (int) $value > $limit) {
                    throw new \InvalidArgumentException('max-bytes is a whole number from 0 to ' . $limit . '.');
                }
                $rule[$key] = (int) $value;
            } elseif ($key === 'sha256') {
                if (preg_match('/\A[0-9a-fA-F]{64}\z/', $value) !== 1) {
                    throw new \InvalidArgumentException('sha256 is 64 hexadecimal characters.');
                }
                $rule[$key] = strtolower($value);
            } else {
                // The characters a file name may have here, and * and ?: no [, /, \ or anything else a pattern would read
                // as more than a name.
                $chars = Files::characters($value);
                $fits = $chars !== null && count($chars) <= 96;
                $plain = false;
                foreach ($chars ?? [] as $c) {
                    if (!Files::alnum($c) && !str_contains(' ._-' . self::WILD, $c)) {
                        $fits = false;
                    }
                    if (!str_contains(self::WILD, $c)) {
                        $plain = true;
                    }
                }
                if (!$fits || !$plain) {
                    throw new \InvalidArgumentException('name is a filename, or a pattern with * and ?, with at least one ordinary character and no slashes.');
                }
                $rule[$key] = $value;
            }
        }
        if (!array_key_exists('name', $rule) && !array_key_exists('sha256', $rule)) {
            throw new \InvalidArgumentException('"' . $text . '" needs name or sha256, so that a rule never accepts just anything.');
        }

        return $rule;
    }

    /** @param list<string> $texts */
    public static function parseRules(array $texts, int $limit = self::LIMIT): array
    {
        return array_map(static fn (string $text): array => self::parseRule($text, $limit), $texts);
    }

    /** Whether $name matches the pattern of * and ?, case and all, as Python's fnmatch.fnmatchcase. */
    public static function matches(string $name, string $pattern): bool
    {
        $source = '';
        foreach (Files::characters($pattern) ?? [] as $c) {
            $source .= $c === '*' ? '.*' : ($c === '?' ? '.' : preg_quote($c, '/'));
        }

        return preg_match('/\A' . $source . '\z/su', $name) === 1;
    }

    /** Why the offer does not fit the rule, or null when it does. */
    public static function mismatch(array $rule, array $offer): ?string
    {
        if (array_key_exists('name', $rule) && !self::matches((string) $offer['name'], $rule['name'])) {
            return 'the name ' . $offer['name'] . ' does not fit ' . $rule['name'];
        }
        if (array_key_exists('max-bytes', $rule) && $offer['size'] > $rule['max-bytes']) {
            return $offer['size'] . ' bytes is more than ' . $rule['max-bytes'];
        }
        if (array_key_exists('sha256', $rule) && $offer['sha256'] !== $rule['sha256']) {
            return 'the SHA-256 is not the one in the rule';
        }

        return null;
    }

    /** [accepted, why] for an offer the add-on has already checked with inspect. */
    public static function decide(array $rules, array $offer): array
    {
        $reasons = [];
        foreach (array_values($rules) as $index => $rule) {
            $why = self::mismatch($rule, $offer);
            if ($why === null) {
                return [true, 'rule ' . ($index + 1) . ' fits'];
            }
            $reasons[] = 'rule ' . ($index + 1) . ': ' . $why;
        }

        return [false, 'no rule fits (' . implode('; ', $reasons) . ')'];
    }
}
