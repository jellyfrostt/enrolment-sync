<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\ServiceFactory;
use Throwable;

/**
 * Turns a Request into a Response: routes it to a controller and maps every failure to the
 * §9 error body. Expected failures carry their own error code; anything else is a 500 whose
 * details go to the log (stderr), never to the client.
 */
final readonly class Kernel
{
    /** ARCHITECTURE §9 error table: code => HTTP status. */
    private const array STATUS = [
        'invalid_request' => 400,
        'not_found' => 404,
        'import_locked' => 409,
        'preview_outdated' => 409,
        'preview_expired' => 409,
        'already_applied' => 409,
        'file_too_large' => 413,
        'invalid_file' => 422,
        'no_valid_rows' => 422,
        'invalid_token' => 422,
        'internal_error' => 500,
        'database_unavailable' => 503,
    ];

    /**
     * @param Closure(): ServiceFactory $services built per request, so a configuration error is a logged 500
     * @param resource $log where error details are written, one JSON object per line
     */
    public function __construct(
        private Closure $services,
        private mixed $log,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->router(($this->services)())->dispatch($request);
        } catch (HttpException | SyncException $e) {
            $status = self::STATUS[$e->errorCode()] ?? 500;
            if ($status >= 500) {
                // Server-side failures: the client gets a fixed message, the log gets the details.
                $this->logError($request, $e);

                return $status === 503
                    ? Response::error(503, 'database_unavailable', 'The database cannot be reached.')
                    : self::internalError();
            }

            return Response::error($status, $e->errorCode(), $e->getMessage());
        } catch (Throwable $e) {
            $this->logError($request, $e);

            return self::internalError();
        }
    }

    private function router(ServiceFactory $services): Router
    {
        $imports = new ImportController(
            $services->importService(),
            new ImportStore($services->config->storageDir . '/imports'),
        );
        $health = new HealthController($services->database());

        $router = new Router();
        $router->add('GET', '/api/health', static fn (): Response => $health->show());
        $router->add('POST', '/api/imports', static function (Request $r) use ($imports): Response {
            self::liftTimeLimit();

            return $imports->create($r);
        });
        $router->add(
            'GET',
            '/api/imports/{id}',
            static fn (Request $r, array $p): Response => $imports->show($p['id']),
        );
        $router->add(
            'GET',
            '/api/imports/{id}/rows',
            static fn (Request $r, array $p): Response => $imports->rows($r, $p['id']),
        );
        $router->add(
            'GET',
            '/api/imports/{id}/removals',
            static fn (Request $r, array $p): Response => $imports->removals($r, $p['id']),
        );
        $router->add(
            'GET',
            '/api/imports/{id}/rejects.csv',
            static fn (Request $r, array $p): Response => $imports->rejects($p['id']),
        );
        $router->add(
            'POST',
            '/api/imports/{id}/apply',
            static function (Request $r, array $p) use ($imports): Response {
                self::liftTimeLimit();

                return $imports->apply($r, $p['id']);
            },
        );

        return $router;
    }

    /**
     * Upload-and-preview and apply read the whole file, so their run time grows with it: a
     * 200,000-row file needs more CPU time than the 30 seconds `php -S` allows by default, and
     * the CLI has no limit at all. The limit is lifted here, for these two routes only, rather
     * than in docker/php/php.ini: that way it also holds when `php -S` runs without that ini
     * file, and every other request keeps the configured limit. The upload size limit bounds
     * the work.
     */
    private static function liftTimeLimit(): void
    {
        set_time_limit(0);
    }

    /**
     * For the front controller's shutdown function: a fatal error (memory or time limit) that no
     * catch block saw. It is logged like any other failure and the client gets internal_error.
     *
     * @param array{type: int, message: string, file: string, line: int} $error from error_get_last()
     */
    public function fatalError(Request $request, array $error): Response
    {
        $this->writeError($request, 'fatal error', $error['message'], $error['file'] . ':' . $error['line']);

        return self::internalError();
    }

    private static function internalError(): Response
    {
        return Response::error(500, 'internal_error', 'An unexpected error occurred.');
    }

    private function logError(Request $request, Throwable $e): void
    {
        $this->writeError($request, $e::class, $e->getMessage(), $e->getFile() . ':' . $e->getLine());
    }

    private function writeError(Request $request, string $exception, string $message, string $at): void
    {
        fwrite($this->log, json_encode([
            'time' => date(DATE_ATOM),
            'level' => 'error',
            'method' => $request->method,
            'path' => $request->path,
            'exception' => $exception,
            'message' => $message,
            'at' => $at,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
}
