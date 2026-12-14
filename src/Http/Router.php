<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;

/**
 * Maps "METHOD /path/{param}" to a handler. A {param} matches one path segment; the
 * handler gets the matched values by name. Anything unmatched is 404 not_found.
 */
final class Router
{
    /** @var list<array{string, string, Closure(Request, array<string, string>): Response}> */
    private array $routes = [];

    /**
     * @param Closure(Request, array<string, string>): Response $handler
     */
    public function add(string $method, string $pattern, Closure $handler): void
    {
        $regex = preg_replace_callback(
            '/\{(\w+)\}|[^{]+/',
            static fn (array $m): string => isset($m[1]) ? '(?P<' . $m[1] . '>[^/]+)' : preg_quote($m[0], '#'),
            $pattern,
        );
        $this->routes[] = [$method, '#^' . $regex . '$#', $handler];
    }

    public function dispatch(Request $request): Response
    {
        foreach ($this->routes as [$method, $regex, $handler]) {
            if ($method === $request->method && preg_match($regex, $request->path, $matches) === 1) {
                return $handler($request, array_filter($matches, is_string(...), ARRAY_FILTER_USE_KEY));
            }
        }

        throw HttpException::notFound(sprintf('There is no endpoint %s %s.', $request->method, $request->path));
    }
}
