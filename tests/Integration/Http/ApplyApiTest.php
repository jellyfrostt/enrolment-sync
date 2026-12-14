<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Tests\Support\CsvBuilder;

/**
 * POST /api/imports/{id}/apply: tokens, already-applied, outdated previews and the import lock.
 */
final class ApplyApiTest extends HttpTestCase
{
    public function testApplyingWithTheTokenWritesTheSampleAndRecordsTheResult(): void
    {
        $preview = $this->uploadSample();

        $response = $this->applyPreview($preview);

        self::assertSame(200, $response->status, $response->body());
        $result = self::json($response);
        self::assertSame(['run_id', 'applied_at', 'total_rows', 'counts', 'removed'], array_keys($result));
        self::assertIsInt($result['run_id']);
        self::assertSame('2026-12-14T00:00:00+00:00', $result['applied_at']);
        self::assertSame(36, $result['total_rows']);
        self::assertSame($preview['counts'], $result['counts']);
        self::assertSame(0, $result['removed']);
        self::assertSame(32, $this->intScalar('SELECT count(*) FROM enrolments'));
        self::assertSame(
            [['origin' => 'api', 'file_name' => 'enrolments_sample.csv']],
            $this->rows('SELECT origin, file_name FROM import_runs'),
        );

        $id = $preview['id'];
        self::assertIsString($id);
        $after = self::json($this->get('/api/imports/' . $id));
        self::assertSame('applied', $after['status']);
        self::assertSame($result, $after['result']);
    }

    public function testApplyingTwiceIsAlreadyApplied(): void
    {
        $preview = $this->uploadSample();
        self::assertSame(200, $this->applyPreview($preview)->status);

        self::assertError(409, 'already_applied', $this->applyPreview($preview));
        self::assertSame(1, $this->intScalar('SELECT count(*) FROM import_runs'));
    }

    public function testATamperedTokenIsInvalid(): void
    {
        $preview = $this->uploadSample();
        self::assertIsString($preview['token']);
        $token = $preview['token'];
        $tampered = substr($token, 0, -1) . ($token[-1] === 'A' ? 'B' : 'A');

        self::assertError(422, 'invalid_token', $this->applyPreview($preview, $tampered));
        self::assertSame([], $this->existingTables());
    }

    public function testAMissingOrEmptyTokenIsInvalid(): void
    {
        $id = $this->uploadSample()['id'];
        self::assertIsString($id);

        self::assertError(422, 'invalid_token', $this->post("/api/imports/$id/apply", '{}'));
        self::assertError(422, 'invalid_token', $this->post("/api/imports/$id/apply", '{"token":""}'));
        self::assertError(422, 'invalid_token', $this->post("/api/imports/$id/apply", '{"token":42}'));
    }

    public function testABodyThatIsNotAJsonObjectIsABadRequest(): void
    {
        $id = $this->uploadSample()['id'];
        self::assertIsString($id);

        self::assertError(400, 'invalid_request', $this->post("/api/imports/$id/apply", '{"token":'));
        self::assertError(400, 'invalid_request', $this->post("/api/imports/$id/apply", ''));
        self::assertError(400, 'invalid_request', $this->post("/api/imports/$id/apply", '["token"]'));
    }

    public function testAPreviewIsOutdatedOnceAnotherApplyChangedTheDatabase(): void
    {
        $a = $this->uploadSample();
        $b = $this->uploadSample();
        self::assertSame(200, $this->applyPreview($b)->status);

        self::assertError(409, 'preview_outdated', $this->applyPreview($a));

        $id = $a['id'];
        self::assertIsString($id);
        self::assertSame('previewed', self::json($this->get('/api/imports/' . $id))['status']);
    }

    public function testAnExpiredPreviewIsRefused(): void
    {
        $preview = $this->uploadSample();
        $this->clock->advance('+31 minutes');

        self::assertError(409, 'preview_expired', $this->applyPreview($preview));
    }

    public function testApplyIsRefusedWhileAnotherConnectionHoldsTheImportLock(): void
    {
        $this->env = ['IMPORT_LOCK_TIMEOUT' => '0'];
        $preview = $this->uploadSample();
        $this->pdo()->exec('SELECT pg_advisory_lock(' . ImportService::LOCK_KEY . ')');
        try {
            self::assertError(409, 'import_locked', $this->applyPreview($preview));
        } finally {
            $this->pdo()->exec('SELECT pg_advisory_unlock(' . ImportService::LOCK_KEY . ')');
        }

        // Once the lock is free the same preview still applies.
        self::assertSame(200, $this->applyPreview($preview)->status);
    }

    public function testAFileWithoutValidRowsCannotBeApplied(): void
    {
        $preview = self::json($this->upload(CsvBuilder::csv([['email' => 'not-an-email']])));

        self::assertError(422, 'no_valid_rows', $this->applyPreview($preview));
    }

    public function testReuploadingAfterApplyShowsEveryRowUnchangedOrTheSameRejection(): void
    {
        self::assertSame(200, $this->applyPreview($this->uploadSample())->status);

        $again = $this->uploadSample();

        self::assertIsArray($again['counts']);
        self::assertSame(
            ['create' => 0, 'update' => 0, 'unchanged' => 32, 'skip' => 2, 'conflict' => 2],
            $again['counts']['actions'],
        );
    }
}
