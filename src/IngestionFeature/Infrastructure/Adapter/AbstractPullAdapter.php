<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Shared adapter scaffolding: response guarding (transport vs meaning) and
 * small field helpers. The concrete adapters translate one supplier contract.
 */
abstract class AbstractPullAdapter
{
    protected function guardResponse(ResponseInterface $response, string $supplierCode, string $endpoint): void
    {
        // getStatusCode() initializes the response without throwing; getHeaders()/getContent()
        // throw ClientException for error statuses in this HttpClient version, which would
        // bypass the 429 mapping below. Read headers via getInfo() instead.
        $status = $response->getStatusCode();

        if ($status === 429) {
            $retryAfter = 0;
            foreach ($response->getInfo('response_headers') as $header) {
                if (stripos($header, 'retry-after:') === 0) {
                    $retryAfter = (int) trim(substr($header, \strlen('retry-after:')));
                }
            }

            throw new SupplierPullFailedException(
                $supplierCode,
                sprintf('%s rate limited (Retry-After: %ds); re-run the pull after that window', $endpoint, $retryAfter),
            );
        }

        if ($status !== 200) {
            throw new SupplierPullFailedException(
                $supplierCode,
                sprintf('%s returned HTTP %d', $endpoint, $status),
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function requireString(array $data, string $key, string $supplierCode): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new SupplierPullFailedException($supplierCode, sprintf('missing required field "%s"', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function requireInt(array $data, string $key, string $supplierCode): int
    {
        $value = $data[$key] ?? null;

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new SupplierPullFailedException($supplierCode, sprintf('missing required field "%s"', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function requireArray(array $data, string $key, string $supplierCode): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value)) {
            throw new SupplierPullFailedException($supplierCode, sprintf('missing required field "%s"', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    protected function listOfStrings(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item)));
    }
}
