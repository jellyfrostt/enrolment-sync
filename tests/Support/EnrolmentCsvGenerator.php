<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * Writes a realistic enrolment CSV for load and concurrency tests (see tests/bin/generate-csv.php).
 *
 * Without $messy every row is a valid, unique enrolment. With $messy about 2% of rows repeat a
 * recent enrolment (same, newer or older source_updated_at), 0.5% give a recent enrolment
 * another role, 2% are invalid in some way, emails and names vary in case and whitespace, some
 * notes are quoted with commas and line breaks, and lines end in CRLF.
 */
final class EnrolmentCsvGenerator
{
    private const array FIRST_NAMES = ['Aroha', 'Jane', 'Linh', 'Mei', 'Minh', 'Omar', 'Priya', 'Sofia', 'Wiremu',
        'Zoë', 'Seán', 'José'];
    private const array LAST_NAMES = ['Doe', 'Garcia', 'Kowalski', "O'Brien", 'Nakamura', 'Patel', 'Smith', 'Tran',
        'Ngāta', 'van der Berg'];
    private const array COURSES = ['BIO150', 'CS101', 'ENG120', 'HIST310', 'MATH200', 'PHY210', 'CHEM110', 'ART101',
        'LAW330', 'MUS140'];
    private const array ROLES = ['student', 'student', 'student', 'student', 'teacher', 'assistant'];

    /**
     * @param resource $out
     */
    public function write($out, int $rows, bool $messy, int $seed): void
    {
        mt_srand($seed);
        $eol = $messy ? "\r\n" : "\n";
        $people = max(1, intdiv($rows, 3));
        fwrite($out, CsvBuilder::HEADER . ',notes' . $eol);

        $recent = []; // a small window of earlier rows to repeat
        for ($i = 0; $i < $rows; $i++) {
            $roll = mt_rand(1, 1000);
            if ($messy && $recent !== [] && $roll <= 20) {
                $row = $recent[array_rand($recent)];
                $row[8] = sprintf('2026-0%d-%02dT08:00:00', mt_rand(1, 2), mt_rand(1, 28)); // same, newer or older
            } elseif ($messy && $recent !== [] && $roll <= 25) {
                $row = $recent[array_rand($recent)];
                $row[4] = $row[4] === 'teacher' ? 'student' : 'teacher';
            } else {
                $row = $this->freshRow($i, $people);
                if ($messy) {
                    $row = self::messUp($row, $roll);
                }
            }
            if ($messy) {
                $recent[$i % 50] = $row;
            }
            fwrite($out, implode(',', array_map(self::quote(...), $row)) . $eol);
        }
    }

    /**
     * @return list<string>
     */
    private function freshRow(int $i, int $people): array
    {
        $person = $i % $people;
        $day = mt_rand(1, 28);
        $round = intdiv($i, $people); // each person gets one course per pass over the people

        return [
            sprintf('user%d@example.com', $person),
            self::FIRST_NAMES[$person % count(self::FIRST_NAMES)],
            self::LAST_NAMES[intdiv($person, count(self::FIRST_NAMES)) % count(self::LAST_NAMES)],
            self::COURSES[$round % count(self::COURSES)] . (intdiv($round, count(self::COURSES)) ?: ''),
            self::ROLES[mt_rand(0, count(self::ROLES) - 1)],
            sprintf('2026-03-%02dT09:00:00', $day),
            sprintf('2026-11-%02dT17:00:00', $day),
            mt_rand(1, 10) === 1 ? 'suspended' : 'active',
            sprintf('2026-02-%02dT08:00:00', $day),
            '',
        ];
    }

    /**
     * @param list<string> $row
     * @return list<string>
     */
    private static function messUp(array $row, int $roll): array
    {
        match (true) {
            $roll <= 30 => $row[0] = 'not-an-email-' . $roll,
            $roll <= 35 => $row[2] = '',
            $roll <= 40 => $row[5] = '31/03/2026',
            $roll <= 45 => $row[6] = '2026-01-01T00:00:00',
            $roll <= 100 => $row[0] = '  ' . strtoupper($row[0]) . ' ',
            $roll <= 150 => $row[1] = strtoupper($row[1]),
            $roll <= 160 => $row[9] = "Moved from campus B, \"confirmed\"\nby registrar",
            default => null,
        };

        return array_values($row);
    }

    private static function quote(string $value): string
    {
        return strpbrk($value, ",\"\r\n") === false ? $value : '"' . str_replace('"', '""', $value) . '"';
    }
}
