<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * The owner's rules for taking a file offer without being asked (receive --accept-if).
 *
 * A rule is the owner's consent, written on the command line before anything arrives. It names the file, or its
 * SHA-256, and may bound its size: name=rapport-*.txt,max-bytes=4096 or sha256=<64 hex>. Every condition in a rule must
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
                throw new \InvalidArgumentException('«' . $text . '» er ikke en regel. Skriv name=…, max-bytes=… og sha256=…, skilt med komma, hver høyst én gang.');
            }
            if ($key === 'max-bytes') {
                if (strlen($value) > strlen((string) $limit) || preg_match('/\A[0-9]+\z/', $value) !== 1 || (int) $value > $limit) {
                    throw new \InvalidArgumentException('max-bytes er et heltall fra 0 til ' . $limit . '.');
                }
                $rule[$key] = (int) $value;
            } elseif ($key === 'sha256') {
                if (preg_match('/\A[0-9a-fA-F]{64}\z/', $value) !== 1) {
                    throw new \InvalidArgumentException('sha256 er 64 heksadesimale tegn.');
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
                    throw new \InvalidArgumentException('name er et filnavn, eller et mønster med * og ?, med minst ett vanlig tegn og uten skråstrek.');
                }
                $rule[$key] = $value;
            }
        }
        if (!array_key_exists('name', $rule) && !array_key_exists('sha256', $rule)) {
            throw new \InvalidArgumentException('«' . $text . '» må ha name eller sha256, så en regel aldri godtar hva som helst.');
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
            return 'navnet ' . $offer['name'] . ' passer ikke med ' . $rule['name'];
        }
        if (array_key_exists('max-bytes', $rule) && $offer['size'] > $rule['max-bytes']) {
            return $offer['size'] . ' byte er mer enn ' . $rule['max-bytes'];
        }
        if (array_key_exists('sha256', $rule) && $offer['sha256'] !== $rule['sha256']) {
            return 'SHA-256 er en annen enn regelen sier';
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
                return [true, 'regel ' . ($index + 1) . ' passet'];
            }
            $reasons[] = 'regel ' . ($index + 1) . ': ' . $why;
        }

        return [false, 'ingen regel passet (' . implode('; ', $reasons) . ')'];
    }
}
