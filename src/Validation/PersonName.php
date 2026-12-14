<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

/**
 * Display-name normalisation for first_name and last_name.
 */
final class PersonName
{
    public const int MAX_LENGTH = 100;

    /**
     * Values exporters write for "no value"; they contain letters but are not names.
     * "Null" is deliberately absent: it is a real surname (DECISIONS §3.8).
     */
    private const array PLACEHOLDERS = ['n/a', '#n/a'];

    /**
     * Trim, NFC, single spaces, no control characters; names typed ALL UPPER or all lower
     * are title-cased ("O'BRIEN" -> "O'Brien"), mixed case is kept as the person wrote it.
     */
    public static function normalise(string $raw): string
    {
        $name = Text::collapseWhitespace(Text::nfc(Text::trim($raw)));
        $name = Text::trim(Text::stripControlCharacters($name));

        $hasLetters = preg_match('/\p{L}/u', $name) === 1;
        if ($hasLetters && (mb_strtoupper($name) === $name || mb_strtolower($name) === $name)) {
            $name = self::titleCase($name);
        }

        return $name;
    }

    /**
     * Why a normalised name is unusable, or null. The message names $field and quotes the
     * value as written (trimmed), not the normalised form.
     */
    public static function problem(string $field, string $name, string $asWritten): ?string
    {
        return match (true) {
            $name === '' => sprintf('%s is empty', $field),
            preg_match('/[\p{L}\p{N}]/u', $name) !== 1
                => sprintf('%s %s has no letters or digits', $field, Text::quote(Text::trim($asWritten))),
            in_array(mb_strtolower($name), self::PLACEHOLDERS, true)
                => sprintf('%s %s is a placeholder, not a name', $field, Text::quote(Text::trim($asWritten))),
            mb_strlen($name) > self::MAX_LENGTH => sprintf('%s is longer than %d characters', $field, self::MAX_LENGTH),
            default => null,
        };
    }

    private static function titleCase(string $name): string
    {
        return preg_replace_callback(
            "/(^|[\\s\\-'’])(\\p{L})/u",
            static fn (array $m): string => $m[1] . mb_convert_case($m[2], MB_CASE_TITLE),
            mb_strtolower($name),
        ) ?? $name;
    }
}
