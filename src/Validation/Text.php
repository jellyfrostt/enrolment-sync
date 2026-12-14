<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

/**
 * Unicode-aware string helpers shared by the field normalisers.
 */
final class Text
{
    /** Whitespace and invisible characters that exporters leave around values. */
    private const string EDGE = '[\s\p{Z}\x{200B}-\x{200D}\x{FEFF}]';

    /** C0 control characters (except tab, LF and CR, which count as whitespace), DEL and C1 (U+0080-U+009F). */
    private const string CONTROL = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x{9F}]/u';

    public static function trim(string $value): string
    {
        return preg_replace('/^' . self::EDGE . '+|' . self::EDGE . '+$/u', '', $value) ?? $value;
    }

    public static function collapseWhitespace(string $value): string
    {
        return preg_replace('/[\s\p{Z}]+/u', ' ', $value) ?? $value;
    }

    public static function hasControlCharacters(string $value): bool
    {
        return preg_match(self::CONTROL, $value) === 1;
    }

    public static function stripControlCharacters(string $value): string
    {
        return preg_replace(self::CONTROL, '', $value) ?? $value;
    }

    /**
     * A value as shown inside a message: in double quotes, with every control character
     * (including tab, LF, CR and NUL) written as \uXXXX, so a message is always one printable line.
     */
    public static function quote(string $value): string
    {
        return '"' . (preg_replace_callback(
            '/\p{Cc}/u',
            static fn (array $m): string => sprintf('\\u%04X', mb_ord($m[0])),
            $value,
        ) ?? $value) . '"';
    }

    /** Unicode NFC, so visually identical strings compare equal. */
    public static function nfc(string $value): string
    {
        $normalised = \Normalizer::normalize($value, \Normalizer::FORM_C);

        return is_string($normalised) ? $normalised : $value;
    }
}
