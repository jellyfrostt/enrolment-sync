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

    /** C0 control characters and DEL, except tab, LF and CR (those count as whitespace). */
    private const string CONTROL = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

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

    /** Unicode NFC, so visually identical strings compare equal. */
    public static function nfc(string $value): string
    {
        $normalised = \Normalizer::normalize($value, \Normalizer::FORM_C);

        return is_string($normalised) ? $normalised : $value;
    }
}
