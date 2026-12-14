<?php

declare(strict_types=1);

// Front controller for `php -S 0.0.0.0:8080 -t public public/index.php`: every request,
// /api or not, goes through the kernel (unknown paths are a JSON 404). One access-log line
// per request goes to stderr: method, path (no query string, which may hold an email), status, ms.

use EnrolmentSync\ErrorHandler;
use EnrolmentSync\Http\Kernel;
use EnrolmentSync\Http\Request;
use EnrolmentSync\ServiceFactory;

// PHP errors are logged (php -S writes them to its stderr) and never displayed: under php -S,
// display_errors prints into the response body, even when set to "stderr", so a fatal error
// would reach the client as a 200 text/html page. Set here rather than only in
// docker/php/php.ini, so that it holds however the server is started.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$startedAt = hrtime(true);
// Relative settings such as STORAGE_DIR=var resolve against the project root, as for bin/sync.
chdir(dirname(__DIR__));
require dirname(__DIR__) . '/vendor/autoload.php';
ErrorHandler::install();

$log = fopen('php://stderr', 'wb');
assert($log !== false);

$request = Request::fromGlobals();
$kernel = new Kernel(static fn (): ServiceFactory => ServiceFactory::fromEnvironment(), $log);
$logAccess = static function (int $status) use ($log, $request, $startedAt): void {
    fwrite($log, json_encode([
        'time' => date(DATE_ATOM),
        'method' => $request->method,
        'path' => $request->path,
        'status' => $status,
        'ms' => round((hrtime(true) - $startedAt) / 1e6, 1),
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};

// A fatal error (memory or time limit) skips the kernel's catch blocks. Unless the response has
// already started, the client still gets the §9 internal_error body; the details go to the log.
ErrorHandler::onFatalError(static function (array $error) use ($kernel, $request, $logAccess): void {
    $response = $kernel->fatalError($request, $error);
    if (headers_sent()) {
        return;
    }
    $response->send();
    $logAccess($response->status);
});

$response = $kernel->handle($request);
$response->send();
$logAccess($response->status);
