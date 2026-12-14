<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

/**
 * Email addresses identify people, so they are normalised into one key:
 * trimmed, NFC, lower case, and IDN "xn--" domains decoded to Unicode so that
 * "user@bücher.nz" and "user@xn--bcher-kva.nz" are the same person.
 */
final class Email
{
    public static function normalise(string $raw): string
    {
        $email = mb_strtolower(Text::nfc(Text::trim($raw)));
        $at = strrpos($email, '@');
        if ($at !== false && str_contains(substr($email, $at), 'xn--')) {
            $domain = idn_to_utf8(substr($email, $at + 1), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($domain !== false) {
                $email = substr($email, 0, $at + 1) . mb_strtolower(Text::nfc($domain));
            }
        }

        return $email;
    }

    /**
     * Why a normalised, non-empty address is invalid, or null when it is valid. The message
     * quotes the address as written (trimmed), not the normalised form.
     */
    public static function problem(string $email, string $asWritten): ?string
    {
        $domain = substr($email, (int) strrpos($email, '@') + 1);
        $topLevel = substr($domain, (int) strrpos($domain, '.') + 1);
        $why = match (true) {
            preg_match('/[\s\p{Z}]/u', $email) === 1, Text::hasControlCharacters($email)
                => 'contains whitespace or control characters',
            str_contains($email, 'mailto:') => 'contains "mailto:"',
            strpbrk($email, '<>;,') !== false => 'contains one of < > ; ,',
            substr_count($email, '@') !== 1 => 'must contain exactly one "@"',
            str_ends_with($email, '.') => 'ends with a dot',
            str_starts_with($domain, '[') => 'has an IP address instead of a domain name',
            !str_contains($domain, '.') => 'domain has no dot',
            mb_strlen($topLevel) < 2
                => sprintf('top-level domain %s is shorter than 2 characters', Text::quote($topLevel)),
            !self::isValidAscii($email) => 'is not a valid address',
            default => null,
        };

        return $why === null ? null : sprintf('email %s %s', Text::quote(Text::trim($asWritten)), $why);
    }

    /** filter_var only understands punycode domains, so validate the ASCII form. */
    private static function isValidAscii(string $email): bool
    {
        [$local, $domain] = explode('@', $email, 2);
        $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false) {
            return false;
        }

        return filter_var($local . '@' . $ascii, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }
}
