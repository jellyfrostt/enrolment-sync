<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A stored enrolment whose (email, course_code) does not appear anywhere in the file.
 */
final readonly class Removal
{
    public function __construct(
        public string $email,
        public string $courseCode,
        public string $role,
    ) {
    }

    /**
     * @return array{email: string, course_code: string, role: string}
     */
    public function toArray(): array
    {
        return ['email' => $this->email, 'course_code' => $this->courseCode, 'role' => $this->role];
    }
}
