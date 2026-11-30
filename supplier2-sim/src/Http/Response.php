<?php

declare(strict_types=1);

namespace Supplier2Sim\Http;

use JsonException;
use Supplier2Sim\Support\Json;
use Throwable;

final class Response
{
    /**
     * @param array<string, string> $headers
     * @param callable(): void|null $streamer
     */
    public function __construct(
        public readonly int $status,
        public array $headers = [],
        private string $body = '',
        private mixed $streamer = null,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(int $status, mixed $data, array $headers = []): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers,
            Json::encode($data),
        );
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, string> $headers
     */
    public static function error(int $status, string $code, string $message, array $extra = [], array $headers = []): self
    {
        return self::json($status, ['code' => $code, 'message' => $message] + $extra, $headers);
    }

    /**
     * @param callable(): void $streamer
     * @param array<string, string> $headers
     */
    public static function stream(int $status, callable $streamer, array $headers = []): self
    {
        return new self($status, $headers, '', $streamer);
    }

    public function body(): string
    {
        if ($this->streamer === null) {
            return $this->body;
        }

        ob_start();
        try {
            ($this->streamer)();
        } catch (Throwable $error) {
            ob_end_clean();
            throw $error;
        }

        $this->body = (string) ob_get_clean();
        $this->streamer = null;

        return $this->body;
    }

    /**
     * Run the streamer (or echo the body) without touching HTTP headers. Lets a
     * test observe true streaming memory behaviour through an output buffer.
     */
    public function emit(): void
    {
        if ($this->streamer !== null) {
            ($this->streamer)();
            return;
        }

        echo $this->body;
    }

    /**
     * @return array<string, mixed>
     */
    public function decoded(): array
    {
        try {
            $data = json_decode($this->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new \RuntimeException('Response body is not JSON: ' . $this->body(), 0, $error);
        }

        if (!is_array($data)) {
            throw new \RuntimeException('Response JSON is not an object or list.');
        }

        return $data;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }

        if ($this->streamer !== null) {
            ($this->streamer)();
            return;
        }

        echo $this->body;
    }
}
