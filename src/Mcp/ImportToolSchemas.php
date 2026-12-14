<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * The tools/list definitions of preview_import and apply_import: names, descriptions, JSON
 * Schemas for input and output, and behaviour hints. Kept apart so ImportTools reads as logic.
 */
final class ImportToolSchemas
{
    private const array FILE_PATH = [
        'type' => 'string',
        'description' => 'Path of the CSV file, relative to the file root (MCP_FILE_ROOT) or absolute inside it.',
    ];

    private const array NULLABLE_STRING = ['type' => ['string', 'null']];

    private const array COUNTS = [
        'type' => 'object',
        'description' => 'Rows per action and per reason; every action and reason is present.',
        'properties' => [
            'actions' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'reasons' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
        ],
        'required' => ['actions', 'reasons'],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function preview(): array
    {
        return [
            'name' => 'preview_import',
            'title' => 'Preview an enrolment import',
            'description' => 'Classifies every row of an enrolment CSV file against the database without writing'
                . ' anything. Returns counts per action and reason, the enrolments the file would remove, up to 50'
                . ' rows that need review (update, skip, conflict), whether apply_import would refuse the file, and'
                . ' a token. Show the result to the user, then call apply_import with the same file_path and the'
                . ' token to make the change.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['file_path' => self::FILE_PATH],
                'required' => ['file_path'],
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'file_path' => ['type' => 'string'],
                    'file_sha256' => ['type' => 'string'],
                    'total_rows' => ['type' => 'integer'],
                    'counts' => self::COUNTS,
                    'removals' => ['type' => 'integer', 'description' => 'Stored enrolments absent from the file.'],
                    'windows1252_rows' => [
                        'type' => 'integer',
                        'description' => 'Rows that were not valid UTF-8 and were read as Windows-1252.',
                    ],
                    'future_timestamp_rows' => [
                        'type' => 'integer',
                        'description' => 'Rows whose source_updated_at is further in the future than MAX_FUTURE_SKEW.'
                            . ' They are classified as usual; their messages carry a warning.',
                    ],
                    'apply_refusal' => [
                        'type' => ['object', 'null'],
                        'description' => 'null if apply_import can apply this file; otherwise the error it will'
                            . ' refuse it with (no row of the file can be applied), and nothing will be removed.',
                        'properties' => [
                            'code' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                        ],
                        'required' => ['code', 'message'],
                    ],
                    'first_removals' => [
                        'type' => 'array',
                        'description' => 'The first 20 removals, by email and course.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'email' => ['type' => 'string'],
                                'course_code' => ['type' => 'string'],
                                'role' => ['type' => 'string'],
                            ],
                            'required' => ['email', 'course_code', 'role'],
                        ],
                    ],
                    'rows_needing_attention' => [
                        'type' => 'array',
                        'description' => 'The first 50 update, skip and conflict rows, in file order.',
                        'items' => self::row(),
                    ],
                    'token' => ['type' => 'string', 'description' => 'Pass to apply_import to apply this preview.'],
                    'token_expires_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
                'required' => [
                    'file_path', 'file_sha256', 'total_rows', 'counts', 'removals', 'windows1252_rows',
                    'future_timestamp_rows', 'apply_refusal', 'first_removals', 'rows_needing_attention', 'token',
                    'token_expires_at',
                ],
            ],
            'annotations' => [
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function apply(): array
    {
        return [
            'name' => 'apply_import',
            'title' => 'Apply a previewed enrolment import',
            'description' => 'Makes the database match the CSV file: creates and updates enrolments and removes the'
                . ' ones the file no longer lists, in one transaction. Only accepts the token preview_import returned'
                . ' for this file; it is refused if the file or the database changed since, or if it has expired.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'file_path' => self::FILE_PATH,
                    'token' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => 'The token from preview_import for this file.',
                    ],
                ],
                'required' => ['file_path', 'token'],
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'run_id' => ['type' => 'integer'],
                    'applied_at' => ['type' => 'string', 'format' => 'date-time'],
                    'total_rows' => ['type' => 'integer'],
                    'counts' => self::COUNTS,
                    'removed' => ['type' => 'integer'],
                ],
                'required' => ['run_id', 'applied_at', 'total_rows', 'counts', 'removed'],
            ],
            'annotations' => [
                'readOnlyHint' => false,
                'destructiveHint' => true,
                'idempotentHint' => false,
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed> the schema of PlannedRow::toArray()
     */
    private static function row(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'line' => ['type' => 'integer', 'description' => 'Data row number (header excluded).'],
                'physical_line' => ['type' => 'integer'],
                'action' => ['type' => 'string', 'enum' => ['update', 'skip', 'conflict']],
                'reason' => ['type' => 'string'],
                'message' => self::NULLABLE_STRING,
                'email' => self::NULLABLE_STRING,
                'course_code' => self::NULLABLE_STRING,
                'role' => self::NULLABLE_STRING,
                'changes' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'field' => ['type' => 'string'],
                            'from' => self::NULLABLE_STRING,
                            'to' => self::NULLABLE_STRING,
                        ],
                        'required' => ['field', 'from', 'to'],
                    ],
                ],
            ],
            'required' => ['line', 'action', 'reason', 'message', 'changes'],
        ];
    }
}
