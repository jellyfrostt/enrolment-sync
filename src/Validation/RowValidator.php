<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

use DateTimeImmutable;
use EnrolmentSync\Csv\ColumnMap;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Timestamp;

/**
 * Validates and normalises one record on its own (ARCHITECTURE §3). Stateless.
 *
 * Every problem in the row is collected; the row's single reason is the most important one:
 * missing_field > invalid_email > bad_date > ends_before_start.
 *
 * A source_updated_at more than $maxFutureSkewSeconds after $now is accepted with a warning: a
 * future watermark makes every later correction of the enrolment stale, so a human should look,
 * but rejecting it would make the classification depend on the day of the import. One import
 * builds one validator, so both planner passes judge a row against the same "now".
 */
final class RowValidator
{
    public const array ROLES = ['student', 'teacher', 'assistant'];
    public const array STATUSES = ['active', 'suspended'];
    public const int DEFAULT_MAX_FUTURE_SKEW_SECONDS = 86_400;

    /** Latest acceptable source_updated_at, UTC microseconds. */
    private readonly int $latestSourceUpdatedAt;

    /** The allowed skew in words, e.g. "24 hours", for the message. */
    private readonly string $maxFutureSkew;

    public function __construct(
        DateTimeImmutable $now,
        int $maxFutureSkewSeconds = self::DEFAULT_MAX_FUTURE_SKEW_SECONDS,
        private readonly DateTimeParser $dates = new DateTimeParser(),
    ) {
        $this->latestSourceUpdatedAt = Timestamp::fromDateTime($now) + $maxFutureSkewSeconds * 1_000_000;
        $this->maxFutureSkew = self::duration($maxFutureSkewSeconds);
    }

    public function validate(CsvRecord $record, ColumnMap $columns): ValidRow|Rejection
    {
        $value = static fn (string $column): string => $columns->value($record, $column) ?? '';
        $email = Text::trim($value('email')) === '' ? null : Email::normalise($value('email'));
        $courseCode = CourseCode::normalise($value('course_code'));
        $role = mb_strtolower(Text::trim($value('role')));
        $reject = static fn (Reason $reason, string ...$messages): Rejection => new Rejection(
            $reason,
            array_values($messages),
            $email,
            $courseCode === '' ? null : $courseCode,
            $role === '' ? null : $role,
        );

        $fieldCount = count($record->values);
        $headerCount = $columns->headerCount();
        // Missing trailing fields of unknown columns count as empty; a missing required column does not.
        if ($fieldCount < $columns->requiredFieldCount()) {
            return $reject(Reason::MissingField, sprintf(
                'row has %d fields but the header has %d',
                $fieldCount,
                $headerCount,
            ));
        }
        $extra = array_slice($record->values, $headerCount);
        if (array_filter($extra, static fn (string $v): bool => Text::trim($v) !== '') !== []) {
            return $reject(Reason::MissingField, sprintf(
                'row has %d fields but the header has %d, so its columns cannot be trusted',
                $fieldCount,
                $headerCount,
            ));
        }

        $messages = []; // in column order
        $reasons = [];  // reason value => true
        $problem = static function (Reason $reason, ?string $message) use (&$messages, &$reasons): void {
            if ($message !== null) {
                $messages[] = $message;
                $reasons[$reason->value] = true;
            }
        };

        $problem(Reason::MissingField, $email === null ? 'email is empty' : null);
        $problem(Reason::InvalidEmail, $email === null ? null : Email::problem($email, $value('email')));

        $firstName = PersonName::normalise($value('first_name'));
        $lastName = PersonName::normalise($value('last_name'));
        $problem(Reason::MissingField, PersonName::problem('first_name', $firstName, $value('first_name')));
        $problem(Reason::MissingField, PersonName::problem('last_name', $lastName, $value('last_name')));
        $problem(Reason::MissingField, CourseCode::problem($courseCode));
        $problem(Reason::MissingField, self::choiceProblem('role', $value('role'), self::ROLES));
        $status = mb_strtolower(Text::trim($value('status')));
        $problem(Reason::MissingField, self::choiceProblem('status', $value('status'), self::STATUSES));

        $times = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $column) {
            $raw = Text::trim($value($column));
            if ($raw === '') {
                $problem(Reason::MissingField, $column . ' is empty');
                continue;
            }
            try {
                $times[$column] = $this->dates->parse($raw);
            } catch (InvalidDateTime $e) {
                $problem(Reason::BadDate, sprintf('%s %s %s', $column, Text::quote($raw), $e->getMessage()));
            }
        }
        if (isset($times['starts_at'], $times['ends_at']) && $times['ends_at'] < $times['starts_at']) {
            $problem(Reason::EndsBeforeStart, sprintf(
                'ends_at %s is before starts_at %s',
                Text::quote(Text::trim($value('ends_at'))),
                Text::quote(Text::trim($value('starts_at'))),
            ));
        }

        foreach (Reason::validationPrecedence() as $reason) {
            if (isset($reasons[$reason->value])) {
                return $reject($reason, ...$messages);
            }
        }

        assert($email !== null && isset($times['starts_at'], $times['ends_at'], $times['source_updated_at']));
        $futureWarning = $times['source_updated_at'] > $this->latestSourceUpdatedAt
            ? sprintf(
                'source_updated_at %s is more than %s in the future (latest expected: %s); later corrections with'
                . ' earlier timestamps would be skipped as stale_source',
                Text::quote(Text::trim($value('source_updated_at'))),
                $this->maxFutureSkew,
                Timestamp::toIso($this->latestSourceUpdatedAt),
            )
            : null;

        return new ValidRow(
            $email,
            $firstName,
            $lastName,
            $courseCode,
            $role,
            $times['starts_at'],
            $times['ends_at'],
            $status,
            $times['source_updated_at'],
            $futureWarning,
        );
    }

    /** 86400 -> "24 hours", 1800 -> "30 minutes", 90 -> "90 seconds": the largest unit that divides evenly. */
    private static function duration(int $seconds): string
    {
        [$amount, $unit] = match (true) {
            $seconds > 0 && $seconds % 3600 === 0 => [intdiv($seconds, 3600), 'hour'],
            $seconds > 0 && $seconds % 60 === 0 => [intdiv($seconds, 60), 'minute'],
            default => [$seconds, 'second'],
        };

        return $amount . ' ' . $unit . ($amount === 1 ? '' : 's');
    }

    /**
     * Role and status are matched trimmed and case-insensitively; the message shows the value as written.
     *
     * @param list<string> $allowed
     */
    private static function choiceProblem(string $column, string $raw, array $allowed): ?string
    {
        $trimmed = Text::trim($raw);
        $value = mb_strtolower($trimmed);

        return match (true) {
            $value === '' => $column . ' is empty',
            in_array($value, $allowed, true) => null,
            default => sprintf('unknown %s %s (expected %s)', $column, Text::quote($trimmed), implode(', ', $allowed)),
        };
    }
}
