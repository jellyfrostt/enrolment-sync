<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Database\Database;
use EnrolmentSync\Exception\DatabaseException;
use PDOException;

/**
 * GET /api/health: the API runs and the database answers.
 */
final readonly class HealthController
{
    public function __construct(private Database $database)
    {
    }

    /**
     * @throws DatabaseException database_unavailable (503)
     */
    public function show(): Response
    {
        try {
            $this->database->pdo()->query('SELECT 1');
        } catch (PDOException $e) {
            throw new DatabaseException('Database error: ' . $e->getMessage(), 0, $e);
        }

        return Response::json(200, ['status' => 'ok', 'database' => 'ok']);
    }
}
