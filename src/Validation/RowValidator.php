<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

use EnrolmentSync\Csv\ColumnMap;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Domain\Reason;

/**
 * Validates and normalises one record on its own (ARCHITECTURE §3). Stateless.
 *
 * Every problem in the row is collected; the row's single reason is the most important one:
 * missing_field > invalid_email > bad_date > ends_before_start.
 */
final class RowValidator
{
    public const array ROLES = ['student', 'teacher', 'assistant'];
    public const array STATUSES = ['active', 'suspended'];

    public function __construct(private readonly DateTimeParser $dates = new DateTimeParser())
    {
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
        if ($fieldCount < $headerCount) {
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
        $problem(Reason::InvalidEmail, $email === null ? null : Email::problem($email));

        $firstName = PersonName::normalise($value('first_name'));
        $lastName = PersonName::normalise($value('last_name'));
        $problem(Reason::MissingField, PersonName::problem('first_name', $firstName));
        $problem(Reason::MissingField, PersonName::problem('last_name', $lastName));
        $problem(Reason::MissingField, CourseCode::problem($courseCode));
        $problem(Reason::MissingField, self::choiceProblem('role', $role, self::ROLES));
        $status = mb_strtolower(Text::trim($value('status')));
        $problem(Reason::MissingField, self::choiceProblem('status', $status, self::STATUSES));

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
                $problem(Reason::BadDate, sprintf('%s "%s" %s', $column, $raw, $e->getMessage()));
            }
        }
        if (isset($times['starts_at'], $times['ends_at']) && $times['ends_at'] < $times['starts_at']) {
            $problem(Reason::EndsBeforeStart, sprintf(
                'ends_at "%s" is before starts_at "%s"',
                Text::trim($value('ends_at')),
                Text::trim($value('starts_at')),
            ));
        }

        foreach (Reason::validationPrecedence() as $reason) {
            if (isset($reasons[$reason->value])) {
                return $reject($reason, ...$messages);
            }
        }

        assert($email !== null && isset($times['starts_at'], $times['ends_at'], $times['source_updated_at']));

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
        );
    }

    /**
     * @param list<string> $allowed
     */
    private static function choiceProblem(string $column, string $value, array $allowed): ?string
    {
        return match (true) {
            $value === '' => $column . ' is empty',
            in_array($value, $allowed, true) => null,
            default => sprintf('unknown %s "%s" (expected %s)', $column, $value, implode(', ', $allowed)),
        };
    }
}
