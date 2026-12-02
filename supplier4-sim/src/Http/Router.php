<?php

declare(strict_types=1);

namespace Supplier4Sim\Http;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => $this->compile($pattern),
            'handler' => $handler,
        ];
    }

    /**
     * @return array{handler: callable, params: array<string, string>, pattern: string}|null
     */
    public function match(string $method, string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = rawurldecode((string) $value);
                }
            }

            return [
                'handler' => $route['handler'],
                'params' => $params,
                'pattern' => $route['pattern'],
            ];
        }

        return null;
    }

    private function compile(string $pattern): string
    {
        $regex = '';
        $offset = 0;
        $found = preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $pattern, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false || $found === 0) {
            return '#^' . preg_quote($pattern, '#') . '$#';
        }

        foreach ($matches[0] as $index => $full) {
            $start = $full[1];
            $regex .= preg_quote(substr($pattern, $offset, $start - $offset), '#');
            $regex .= '(?P<' . $matches[1][$index][0] . '>[^/]+)';
            $offset = $start + strlen($full[0]);
        }

        $regex .= preg_quote(substr($pattern, $offset), '#');

        return '#^' . $regex . '$#';
    }
}
