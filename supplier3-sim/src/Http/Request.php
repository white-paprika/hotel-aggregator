<?php

declare(strict_types=1);

namespace Supplier3Sim\Http;

use JsonException;
use Supplier3Sim\Support\Json;

final class Request
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        public readonly array $query,
        public readonly string $body,
        public array $attributes = [],
    ) {
    }

    /**
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $query
     */
    public static function create(
        string $method,
        string $path,
        array $headers = [],
        array $query = [],
        string $body = '',
    ): self {
        $question = strpos($path, '?');
        if ($question !== false) {
            $path = substr($path, 0, $question);
        }
        if ($path === '') {
            $path = '/';
        }

        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value)
                ? implode(', ', $value)
                : (string) $value;
        }

        return new self(strtoupper($method), $path, $normalized, $query, $body);
    }

    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $queryString = parse_url($uri, PHP_URL_QUERY);
        $query = [];
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $query);
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'HTTP_')) {
                continue;
            }
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            $headers[$name] = is_string($value) ? $value : (string) $value;
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $body = file_get_contents('php://input');

        return self::create(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            is_string($path) ? $path : '/',
            $headers,
            $query,
            $body === false ? '' : $body,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isAdmin(): bool
    {
        return $this->path === '/admin' || str_starts_with($this->path, '/admin/');
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if (trim($this->body) === '') {
            return [];
        }

        try {
            $data = Json::decode($this->body);
        } catch (JsonException) {
            throw new HttpException(400, 'INVALID_REQUEST', 'Request body must be JSON');
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new HttpException(400, 'INVALID_REQUEST', 'Request body must be a JSON object');
        }

        return $data;
    }
}
