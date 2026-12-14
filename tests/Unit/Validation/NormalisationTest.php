<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Validation;

use EnrolmentSync\Validation\CourseCode;
use EnrolmentSync\Validation\Email;
use EnrolmentSync\Validation\PersonName;
use EnrolmentSync\Validation\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalisationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function trims(): iterable
    {
        yield 'ascii spaces and tabs' => ["  \tabc\t ", 'abc'];
        yield 'no-break space' => ["\u{00A0}abc\u{00A0}", 'abc'];
        yield 'zero-width and BOM' => ["\u{200B}\u{FEFF}abc\u{200D}", 'abc'];
        yield 'inner spaces kept' => [' a  b ', 'a  b'];
        yield 'only whitespace' => ["\u{00A0} \u{200B}", ''];
    }

    public function testQuoteEscapesControlCharacters(): void
    {
        self::assertSame('"a\\u0000b\\u0085\\u001Bc\\u000A"', Text::quote("a\x00b\u{0085}\x1Bc\n"));
    }

    #[DataProvider('trims')]
    public function testTrimIsUnicodeAware(string $raw, string $expected): void
    {
        self::assertSame($expected, Text::trim($raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function emails(): iterable
    {
        yield 'already normal' => ['user1@example.com', 'user1@example.com'];
        yield 'upper case and spaces' => ['  USER15@Example.COM ', 'user15@example.com'];
        yield 'no-break space' => ["\u{00A0}a@b.nz", 'a@b.nz'];
        yield 'punycode domain decoded' => ['Jo@XN--BCHER-KVA.example', 'jo@bücher.example'];
        yield 'unicode domain kept' => ['jo@Bücher.example', 'jo@bücher.example'];
        yield 'two-letter top-level domain' => ['u@example.nz', 'u@example.nz'];
        yield 'unicode top-level domain' => ['u@example.рф', 'u@example.рф'];
        yield 'NFD composed to NFC' => ["jos\u{0065}\u{0301}@example.com", "jos\u{00E9}@example.com"];
    }

    #[DataProvider('emails')]
    public function testEmailNormalisation(string $raw, string $expected): void
    {
        self::assertSame($expected, Email::normalise($raw));
        self::assertNull(Email::problem($expected, $raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidEmails(): iterable
    {
        yield 'two at signs' => ['john@example.com@example.com', 'exactly one "@"'];
        yield 'no at sign' => ['john.example.com', 'exactly one "@"'];
        yield 'inner space' => ['jo hn@example.com', 'whitespace'];
        yield 'mailto' => ['mailto:john@example.com', 'mailto:'];
        yield 'display name' => ['john <john@example.com>', 'whitespace'];
        yield 'angle bracket' => ['<john@example.com>', '< > ; ,'];
        yield 'two addresses' => ['a@example.com;b@example.com', '< > ; ,'];
        yield 'trailing dot' => ['john@example.com.', 'ends with a dot'];
        yield 'domain without dot' => ['john@localhost', 'domain has no dot'];
        yield 'double dot' => ['john..x@example.com', 'not a valid address'];
        yield 'control character' => ["john\x01@example.com", 'control'];
        yield 'C1 control character' => ["john\u{0081}@example.com", 'control'];
        yield 'empty local part' => ['@example.com', 'not a valid address'];
        yield 'IPv4 literal domain' => ['u@[127.0.0.1]', 'IP address'];
        yield 'IPv6 literal domain' => ['u@[IPv6:2001:db8::1]', 'IP address'];
        yield 'one-letter top-level domain' => ['u@example.c', 'top-level domain "c" is shorter than 2 characters'];
    }

    #[DataProvider('invalidEmails')]
    public function testInvalidEmails(string $raw, string $expectedFragment): void
    {
        $problem = Email::problem(Email::normalise($raw), $raw);

        self::assertNotNull($problem);
        self::assertStringContainsString($expectedFragment, $problem);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'mixed case kept' => ['McDonald', 'McDonald'];
        yield 'mixed case kept with inner capital' => ['van der Berg', 'van der Berg'];
        yield 'all upper title-cased' => ['JANE', 'Jane'];
        yield 'all lower title-cased' => ['jane', 'Jane'];
        yield 'apostrophe' => ["O'BRIEN", "O'Brien"];
        yield 'typographic apostrophe' => ['d’angelo', 'D’Angelo'];
        yield 'hyphen' => ['mary-jane', 'Mary-Jane'];
        yield 'several words' => ['ANA MARIA', 'Ana Maria'];
        yield 'whitespace collapsed' => ["  Ana \t  Maria\u{00A0} ", 'Ana Maria'];
        yield 'newline becomes space' => ["Ana\nMaria", 'Ana Maria'];
        yield 'control characters removed' => ["Ana\x00Maria\x07", 'AnaMaria'];
        yield 'C1 control characters removed' => ["Ana\u{0080}Maria\u{009F}", 'AnaMaria'];
        yield 'unicode upper' => ['ÉMILIE', 'Émilie'];
        yield 'macron lower' => ['māori', 'Māori'];
        yield 'no case letters unchanged' => ['李', '李'];
        yield 'Null is a real surname' => ['Null', 'Null'];
        yield 'NFC' => ["Zoe\u{0308}", "Zo\u{00EB}"];
    }

    #[DataProvider('names')]
    public function testNameNormalisation(string $raw, string $expected): void
    {
        $name = PersonName::normalise($raw);

        self::assertSame($expected, $name);
        self::assertNull(PersonName::problem('first_name', $name, $raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badNames(): iterable
    {
        yield 'empty' => ['', 'first_name is empty'];
        yield 'whitespace only' => ["  \u{00A0}", 'first_name is empty'];
        yield 'dash' => ['-', 'no letters or digits'];
        yield 'dots' => ['...', 'no letters or digits'];
        yield 'slash' => ['/', 'no letters or digits'];
        yield 'N/A placeholder' => ['N/A', 'placeholder'];
        yield 'Excel #N/A' => ['#N/A', 'placeholder'];
        yield 'too long' => [str_repeat('a', 101), 'longer than 100'];
    }

    #[DataProvider('badNames')]
    public function testBadNames(string $raw, string $expectedFragment): void
    {
        $problem = PersonName::problem('first_name', PersonName::normalise($raw), $raw);

        self::assertNotNull($problem);
        self::assertStringContainsString($expectedFragment, $problem);
    }

    public function testNameOfExactlyMaxLengthIsAccepted(): void
    {
        $name = str_repeat('é', 100);

        self::assertNull(PersonName::problem('last_name', PersonName::normalise($name), $name));
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function courseCodes(): iterable
    {
        yield 'already normal' => ['CS101', 'CS101', null];
        yield 'lower case and spaces' => ['  cs101 ', 'CS101', null];
        yield 'inner whitespace collapsed' => ["math \t 200", 'MATH 200', null];
        yield 'unicode upper' => ['écon1', 'ÉCON1', null];
        yield 'empty' => ['  ', '', 'course_code is empty'];
        yield 'control character' => ["CS\x00101", "CS\x00101", 'control characters'];
        yield 'C1 control character' => ["CS\u{0090}101", "CS\u{0090}101", 'control characters'];
        yield 'too long' => [str_repeat('x', 101), str_repeat('X', 101), 'longer than 100'];
    }

    #[DataProvider('courseCodes')]
    public function testCourseCodes(string $raw, string $expected, ?string $problemFragment): void
    {
        $code = CourseCode::normalise($raw);
        $problem = CourseCode::problem($code);

        self::assertSame($expected, $code);
        if ($problemFragment === null) {
            self::assertNull($problem);
        } else {
            self::assertStringContainsString($problemFragment, (string) $problem);
        }
    }
}
