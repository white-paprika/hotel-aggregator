<?php

declare(strict_types=1);

namespace Supplier1Sim\Http;

use DateTimeImmutable;
use DateTimeZone;

final class Input
{
    public static function day(mixed $value, string $field): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new HttpException(400, 'INVALID_REQUEST', "{$field} must be an ISO date (YYYY-MM-DD)");
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        $failed = $parsed === false
            || ($errors !== false && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
            || $parsed->format('Y-m-d') !== $value;

        if ($failed || $parsed === false) {
            throw new HttpException(400, 'INVALID_REQUEST', "{$field} must be an ISO date (YYYY-MM-DD)");
        }

        return $parsed;
    }

    public static function nonEmptyString(mixed $value, string $field): string
    {
        if (!is_string($value) || $value === '') {
            throw new HttpException(400, 'INVALID_REQUEST', "{$field} must be a non-empty string");
        }

        return $value;
    }
}
