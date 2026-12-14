<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use php_user_filter;

/**
 * Stream filter for files with old Mac (CR-only) line endings: every CR becomes LF.
 * Only used when the file contains no LF at all.
 */
final class CrToLfFilter extends php_user_filter
{
    public const string NAME = 'enrolment-sync.cr-to-lf';

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) !== null) {
            $consumed += $bucket->datalen;
            $bucket->data = strtr($bucket->data, "\r", "\n");
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
