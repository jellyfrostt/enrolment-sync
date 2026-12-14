<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

final class CourseCode
{
    public const int MAX_LENGTH = 100;

    /** "  cs  101 " -> "CS 101". */
    public static function normalise(string $raw): string
    {
        return mb_strtoupper(Text::collapseWhitespace(Text::nfc(Text::trim($raw))));
    }

    public static function problem(string $code): ?string
    {
        return match (true) {
            $code === '' => 'course_code is empty',
            Text::hasControlCharacters($code) => 'course_code contains control characters',
            mb_strlen($code) > self::MAX_LENGTH
                => sprintf('course_code is longer than %d characters', self::MAX_LENGTH),
            default => null,
        };
    }
}
