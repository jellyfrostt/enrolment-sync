<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Which adapter started a preview or an apply: recorded in the import_runs audit row, and the
 * audience of a preview token, so only the interface that showed the preview can apply it.
 */
enum Origin: string
{
    case Cli = 'cli';
    case Api = 'api';
    case Mcp = 'mcp';

    /** How messages name the interface that previews, e.g. "the HTTP API". */
    public function previewer(): string
    {
        return match ($this) {
            self::Cli => 'the CLI',
            self::Api => 'the HTTP API',
            self::Mcp => 'the MCP tool preview_import',
        };
    }
}
