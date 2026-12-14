<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * Excel "Unicode text" exports: UTF-16LE with BOM, tab-delimited.
 */
final class Utf16Files
{
    /** A lone high surrogate (U+D800 in little-endian byte order): not valid UTF-16. */
    public const string LONE_SURROGATE = "\x00\xD8";

    /**
     * $rows distinct valid enrolments (user1@example.com ... user<n>@example.com). When
     * $corruptRow is given, that row's first_name contains a lone surrogate.
     */
    public static function enrolments(int $rows, ?int $corruptRow = null): string
    {
        $bytes = "\xFF\xFE" . self::encode(str_replace(',', "\t", CsvBuilder::HEADER) . "\r\n");
        for ($row = 1; $row <= $rows; $row++) {
            $bytes .= self::encode("user$row@example.com\tAn")
                . ($row === $corruptRow ? self::LONE_SURROGATE : '')
                . self::encode("a\tSmith\tCS101\tstudent\t2026-03-01\t2026-11-01\tactive\t2026-02-01\r\n");
        }

        return $bytes;
    }

    private static function encode(string $utf8): string
    {
        return mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8');
    }
}
