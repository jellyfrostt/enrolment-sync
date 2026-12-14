<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

use InvalidArgumentException;

/**
 * Thrown by DateTimeParser; the message says what is wrong with the value.
 */
final class InvalidDateTime extends InvalidArgumentException
{
}
