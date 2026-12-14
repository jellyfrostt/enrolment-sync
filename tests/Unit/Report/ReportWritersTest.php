<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Report;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Exception\NoValidRowsException;
use EnrolmentSync\Exception\OutputException;
use EnrolmentSync\Import\Change;
use EnrolmentSync\Import\Counts;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Report\JsonRowsWriter;
use EnrolmentSync\Report\NdjsonRowWriter;
use EnrolmentSync\Report\RejectsCsvWriter;
use EnrolmentSync\Report\TextReportWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportWritersTest extends TestCase
{
    private const array HEADER = ['email', 'first_name', 'notes'];

    public function testJsonHasTheExactShape(): void
    {
        $stream = self::stream();
        $writer = new JsonRowsWriter($stream);
        $writer->accept(self::row(1, Action::Create, Reason::Ok));
        $writer->accept(self::row(2, Action::Skip, Reason::InvalidEmail, 'email "x" is bad'));
        $writer->finish();

        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,"action":"skip","reason":"invalid_email"}]}'
            . "\n",
            self::contents($stream),
        );
    }

    public function testJsonWithoutRows(): void
    {
        $stream = self::stream();
        (new JsonRowsWriter($stream))->finish();

        self::assertSame("{\"rows\":[]}\n", self::contents($stream));
    }

    public function testNdjsonWritesPreviewRowsAndRemovals(): void
    {
        $stream = self::stream();
        $writer = new NdjsonRowWriter($stream);
        $writer->accept(self::row(3, Action::Update, Reason::Ok, null, [new Change('status', 'active', 'suspended')]));
        $writer->accept(new Removal('zoë@example.com', 'CS101', 'student'));

        self::assertSame(
            '{"line":3,"physical_line":4,"action":"update","reason":"ok","message":null,"email":"a@example.com",'
            . '"course_code":"CS101","role":"student","changes":[{"field":"status","from":"active","to":"suspended"}]}'
            . "\n"
            . '{"email":"zoë@example.com","course_code":"CS101","role":"student"}' . "\n",
            self::contents($stream),
        );
    }

    public function testRejectsCsvHasBomQuotesEveryFieldAndEscapesFormulas(): void
    {
        $stream = self::stream();
        $writer = new RejectsCsvWriter($stream);
        $writer->accept(self::row(1, Action::Create, Reason::Ok));
        $writer->accept(self::row(2, Action::Skip, Reason::MissingField, 'first_name is empty', [], [
            '=1+1', '', 'say "hi"',
        ]));
        $formulas = ['@SUM(A1)', "\tx", "\ny"];
        $writer->accept(self::row(3, Action::Conflict, Reason::RoleConflictInFile, '-x', [], $formulas));
        $tooMany = ['a', 'b', 'c', 'extra', 'é/"'];
        $writer->accept(self::row(4, Action::Skip, Reason::MissingField, 'columns', [], $tooMany));
        $writer->finish();

        self::assertSame(
            "\xEF\xBB\xBF"
            . '"email","first_name","notes","_line","_physical_line","_action","_reason","_message","_extra_fields"'
            . "\r\n"
            . '"\'=1+1","","say ""hi""","2","3","skip","missing_field","first_name is empty",""' . "\r\n"
            . '"\'@SUM(A1)","\'' . "\t" . 'x","\'' . "\n" . 'y",'
            . '"3","4","conflict","role_conflict_in_file","\'-x",""' . "\r\n"
            . '"a","b","c","4","5","skip","missing_field","columns","[""extra"",""é/\\""""]"' . "\r\n",
            self::contents($stream),
        );
    }

    public function testRejectsCsvWithoutRowsStillHasAHeader(): void
    {
        $stream = self::stream();
        (new RejectsCsvWriter($stream))->finish();

        self::assertSame(
            "\xEF\xBB\xBF" . '"_line","_physical_line","_action","_reason","_message","_extra_fields"' . "\r\n",
            self::contents($stream),
        );
    }

    public function testTextReportPutsTheSummaryFirst(): void
    {
        $counts = new Counts();
        $stream = self::stream();
        $writer = new TextReportWriter($stream);
        foreach (
            [
                self::row(1, Action::Create, Reason::Ok),
                self::row(2, Action::Update, Reason::Ok, null, [new Change('status', 'active', 'suspended')]),
                self::row(3, Action::Skip, Reason::BadDate, 'starts_at "x" is not an ISO-8601 date-time'),
                self::row(4, Action::Unchanged, Reason::Ok),
            ] as $row
        ) {
            $counts->add($row->action, $row->reason);
            $writer->accept($row);
        }
        $writer->accept(new Removal('old@example.com', 'BIO150', 'teacher'));
        $writer->finish('Dry run of x.csv', $counts, 1);

        self::assertSame(
            "Dry run of x.csv\n"
            . "Rows: 4\n"
            . "Actions: create 1, update 1, unchanged 1, skip 1\n"
            . "Reasons: ok 3, bad_date 1\n"
            . "Removals: 1\n"
            . "\nRows to review (update, skip, conflict, or with a warning):\n"
            . "  line 2 (file line 3): update ok: status: active -> suspended\n"
            . "  line 3 (file line 4): skip bad_date: starts_at \"x\" is not an ISO-8601 date-time\n"
            . "\nRemovals (stored enrolments not in the file):\n"
            . "  old@example.com  BIO150  (teacher)\n",
            self::contents($stream),
        );
    }

    public function testTextReportSaysWhenApplyWouldBeRefusedAndThatNothingIsRemoved(): void
    {
        $stream = self::stream();
        $writer = new TextReportWriter($stream);
        $writer->accept(new Removal('old@example.com', 'BIO150', 'teacher'));
        $refusal = new NoValidRowsException('Cannot apply "x.csv": no rows.');
        $writer->finish('Dry run of x.csv', new Counts(), 1, $refusal);

        self::assertSame(
            "Dry run of x.csv\n"
            . "Apply would be refused (no_valid_rows): Cannot apply \"x.csv\": no rows.\n"
            . "Rows: 0\n"
            . "Actions: none\n"
            . "Reasons: none\n"
            . "Removals: 1 (none would happen, because apply would be refused)\n"
            . "\nStored enrolments not in the file (not removed, because apply would be refused):\n"
            . "  old@example.com  BIO150  (teacher)\n",
            self::contents($stream),
        );
    }

    public function testTextReportListsRowsWithAFutureSourceUpdatedAtAndWarnsInTheSummary(): void
    {
        $counts = new Counts();
        $stream = self::stream();
        $writer = new TextReportWriter($stream);
        $warning = 'source_updated_at "2027-03-01T08:00:00" is more than 24 hours in the future';
        foreach (
            [
                self::row(1, Action::Create, Reason::Ok),
                self::row(2, Action::Create, Reason::Ok, $warning, future: true),
                self::row(3, Action::Unchanged, Reason::Ok, $warning, future: true),
                self::row(4, Action::Update, Reason::Ok, $warning, [
                    new Change('status', 'active', 'suspended'),
                ], future: true),
            ] as $row
        ) {
            $counts->add($row->action, $row->reason);
            if ($row->futureSourceUpdatedAt) {
                $counts->addFutureTimestampRow();
            }
            $writer->accept($row);
        }
        $writer->finish('Dry run of x.csv', $counts, 0);

        self::assertSame(
            "Dry run of x.csv\n"
            . "Rows: 4\n"
            . "Actions: create 2, update 1, unchanged 1\n"
            . "Reasons: ok 4\n"
            . "Removals: 0\n"
            . "Warning: 3 rows have a source_updated_at further in the future than MAX_FUTURE_SKEW and were"
            . " classified as usual: lines 2, 3, 4\n"
            . "\nRows to review (update, skip, conflict, or with a warning):\n"
            . "  line 2 (file line 3): create ok: $warning\n"
            . "  line 3 (file line 4): unchanged ok: $warning\n"
            . "  line 4 (file line 5): update ok: $warning; status: active -> suspended\n",
            self::contents($stream),
        );
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function windows1252Rows(): iterable
    {
        yield 'one' => [1, "Warning: 1 row was not valid UTF-8 and was read as Windows-1252: line 2\n"];
        yield 'three' => [3, "Warning: 3 rows were not valid UTF-8 and were read as Windows-1252: lines 2, 3, 4\n"];
        yield 'more than ten' => [
            12,
            "Warning: 12 rows were not valid UTF-8 and were read as Windows-1252: "
            . "lines 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, …\n",
        ];
    }

    #[DataProvider('windows1252Rows')]
    public function testTextReportWarnsAboutRowsReadAsWindows1252(int $rows, string $warning): void
    {
        $stream = self::stream();
        $writer = new TextReportWriter($stream);
        $writer->accept(self::row(1, Action::Create, Reason::Ok));
        for ($line = 2; $line < 2 + $rows; $line++) {
            $writer->accept(self::row($line, Action::Create, Reason::Ok, windows1252: true));
        }
        $writer->finish('Dry run of x.csv', new Counts(), 0);

        self::assertStringContainsString("Removals: 0\n" . $warning, self::contents($stream));
    }

    /**
     * @return iterable<string, array{'json'|'ndjson'|'rejects'|'text'}>
     */
    public static function writers(): iterable
    {
        yield 'json' => ['json'];
        yield 'ndjson' => ['ndjson'];
        yield 'rejects' => ['rejects'];
        yield 'text' => ['text'];
    }

    /**
     * @param 'json'|'ndjson'|'rejects'|'text' $writer
     */
    #[DataProvider('writers')]
    public function testAFailedWriteIsAnErrorNotATruncatedReport(string $writer): void
    {
        $disk = @fopen('/dev/full', 'wb');
        if ($disk === false) {
            self::markTestSkipped('/dev/full is not available');
        }
        $row = self::row(1, Action::Skip, Reason::BadDate, 'x');

        $this->expectException(OutputException::class);

        match ($writer) {
            'json' => (new JsonRowsWriter($disk))->accept($row),
            'ndjson' => (new NdjsonRowWriter($disk))->accept($row),
            'rejects' => (new RejectsCsvWriter($disk))->accept($row),
            'text' => (static function (TextReportWriter $text) use ($row): void {
                $text->accept($row);
                $text->finish('Dry run', new Counts(), 0);
            })(new TextReportWriter($disk)),
        };
    }

    /**
     * @param list<Change> $changes
     * @param list<string> $values
     */
    private static function row(
        int $line,
        Action $action,
        Reason $reason,
        ?string $message = null,
        array $changes = [],
        array $values = ['a@example.com', 'Ana', ''],
        bool $windows1252 = false,
        bool $future = false,
    ): PlannedRow {
        return new PlannedRow(
            $line,
            $line + 1,
            $action,
            $reason,
            $message,
            'a@example.com',
            'CS101',
            'student',
            $changes,
            self::HEADER,
            $values,
            $windows1252,
            $future,
        );
    }

    /**
     * @return resource
     */
    private static function stream()
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private static function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
