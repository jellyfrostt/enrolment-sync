<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/**
 * Why a row got its action. The list is closed (it is part of the CLI JSON contract).
 */
enum Reason: string
{
    case Ok = 'ok';
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case RoleConflictInFile = 'role_conflict_in_file';
    case StaleSource = 'stale_source';
    case DuplicateInFile = 'duplicate_in_file';

    /**
     * Validation reasons in precedence order: a row with several problems gets the first.
     *
     * @return list<self>
     */
    public static function validationPrecedence(): array
    {
        return [self::MissingField, self::InvalidEmail, self::BadDate, self::EndsBeforeStart];
    }
}
