<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * Reads the multipart field "file" of an upload and turns PHP's upload errors into API errors.
 * Whether the bytes are a usable CSV is the core's decision (invalid_file), not this class's.
 */
final class Upload
{
    public const string FIELD = 'file';

    /**
     * @return array{string, string} the temporary path PHP stored the upload at, and the client's file name
     * @throws HttpException invalid_request, file_too_large
     */
    public static function fromRequest(Request $request): array
    {
        $file = $request->files[self::FIELD] ?? null;
        if ($file === null && self::exceedsPostMaxSize($request->contentLength)) {
            // PHP drops the whole body (no $_FILES, no $_POST) when it is larger than post_max_size.
            throw HttpException::fileTooLarge();
        }
        if (!is_array($file) || !is_int($file['error'] ?? null)) {
            throw self::missingField();
        }

        match ($file['error']) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw HttpException::fileTooLarge(),
            UPLOAD_ERR_NO_FILE => throw self::missingField(),
            UPLOAD_ERR_PARTIAL => throw HttpException::invalidRequest('The upload was interrupted. Try again.'),
            // NO_TMP_DIR, CANT_WRITE, EXTENSION: the server's fault, logged and reported as internal_error.
            default => throw new RuntimeException(
                sprintf('PHP could not store the upload (error %d).', $file['error']),
            ),
        };
        $path = $file['tmp_name'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new RuntimeException('The upload has no temporary file.');
        }

        return [$path, self::fileName($file['name'] ?? null)];
    }

    /** The client's name for the file, reduced to a printable base name (it is echoed and logged). */
    private static function fileName(mixed $name): string
    {
        $name = is_string($name) ? basename(str_replace('\\', '/', $name)) : '';
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($name, 'UTF-8'));

        return $name === '' ? 'upload.csv' : mb_substr($name, 0, 255);
    }

    private static function missingField(): HttpException
    {
        return HttpException::invalidRequest(sprintf('Upload the CSV file as the multipart field "%s".', self::FIELD));
    }

    private static function exceedsPostMaxSize(int $contentLength): bool
    {
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));

        return $limit > 0 && $contentLength > $limit;
    }
}
