<?php

declare(strict_types=1);

// Front controller for `php -S 0.0.0.0:8080 -t public public/index.php`: every request,
// /api or not, goes through the kernel (unknown paths are a JSON 404). One access-log line
// per request goes to stderr: method, path (no query string, which may hold an email), status, ms.

use EnrolmentSync\ErrorHandler;
use EnrolmentSync\Http\Kernel;
use EnrolmentSync\Http\Request;
use EnrolmentSync\ServiceFactory;

$startedAt = hrtime(true);
// Relative settings such as STORAGE_DIR=var resolve against the project root, as for bin/sync.
chdir(dirname(__DIR__));
require dirname(__DIR__) . '/vendor/autoload.php';
ErrorHandler::install();

$log = fopen('php://stderr', 'wb');
assert($log !== false);

$request = Request::fromGlobals();
$response = (new Kernel(static fn (): ServiceFactory => ServiceFactory::fromEnvironment(), $log))->handle($request);
$response->send();

fwrite($log, json_encode([
    'time' => date(DATE_ATOM),
    'method' => $request->method,
    'path' => $request->path,
    'status' => $response->status,
    'ms' => round((hrtime(true) - $startedAt) / 1e6, 1),
], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
