<?php

declare(strict_types=1);

namespace Supplier2Sim\Http;

use RuntimeException;

final class HttpException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function toResponse(): Response
    {
        return Response::json(
            $this->status,
            ['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra,
            $this->headers,
        );
    }
}
