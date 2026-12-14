<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use php_user_filter;

/**
 * Stream filter that transcodes Windows-1252 to UTF-8. The encoding is single-byte, so
 * buckets can be converted independently.
 */
final class Windows1252Filter extends php_user_filter
{
    public const string NAME = 'enrolment-sync.windows-1252';

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) !== null) {
            $consumed += $bucket->datalen;
            $bucket->data = (string) mb_convert_encoding($bucket->data, 'UTF-8', 'Windows-1252');
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
