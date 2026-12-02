<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Shared adapter scaffolding: response guarding (transport vs meaning) and
 * small field helpers. The concrete adapters translate one supplier contract.
 */
abstract class AbstractPullAdapter
{
    /**
     * Default: each page is its own HTTP request (S1/S3). Single-response
     * sources (S2) override with PerPull.
     */
    public function pullShape(): PullShape
    {
        return PullShape::PerPage;
    }

    protected function guardResponse(ResponseInterface $response, string $supplierCode, string $endpoint): void
    {
        // getStatusCode() initializes the response without throwing; getHeaders()/getContent()
        // throw ClientException for error statuses in this HttpClient version, which would
        // bypass the 429 mapping below. Read headers via getInfo() instead.
        $status = $response->getStatusCode();

        if ($status === 429) {
            $retryAfter = 0;
            $headers = $response->getInfo('response_headers');

            if (is_array($headers)) {
                foreach ($headers as $header) {
                    if (is_string($header) && stripos($header, 'retry-after:') === 0) {
                        $retryAfter = (int) trim(substr($header, \strlen('retry-after:')));
                    }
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
     * First value of a response header, or null when absent. Safe only after
     * guardResponse() (error statuses make getHeaders() throw in this
     * HttpClient version).
     */
    protected function firstHeader(ResponseInterface $response, string $name): ?string
    {
        $value = $response->getHeaders()[$name][0] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Shared supplier timestamp parser (S1/S2/S3 all use the same ISO-8601 UTC
     * wire format).
     */
    protected function parseUpdatedAt(string $value, string $supplierCode): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));

        if ($date === false) {
            throw new SupplierPullFailedException($supplierCode, 'invalid updated_at');
        }

        return $date;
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
     *
     * @return array<string, mixed>
     */
    protected function requireArray(array $data, string $key, string $supplierCode): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value)) {
            throw new SupplierPullFailedException($supplierCode, sprintf('missing required field "%s"', $key));
        }

        $object = [];
        foreach ($value as $nestedKey => $item) {
            if (is_string($nestedKey)) {
                $object[$nestedKey] = $item;
            }
        }

        return $object;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    protected function requireListOfObjects(array $data, string $key, string $supplierCode): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value) || !array_is_list($value)) {
            throw new SupplierPullFailedException($supplierCode, sprintf('field "%s" must be a list of objects', $key));
        }

        $items = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new SupplierPullFailedException($supplierCode, sprintf('field "%s" must be a list of objects', $key));
            }

            $object = [];
            foreach ($item as $nestedKey => $nestedValue) {
                if (is_string($nestedKey)) {
                    $object[$nestedKey] = $nestedValue;
                }
            }

            $items[] = $object;
        }

        return $items;
    }

    /**
     * The trusted boundary between the untyped HTTP body (json_decode/toArray
     * return mixed) and the typed adapter code: validates that the value is an
     * object with string keys before it flows into normalize().
     *
     * @return array<string, mixed>
     */
    protected static function asObject(mixed $value, string $supplierCode, string $what): array
    {
        if (!is_array($value)) {
            throw new SupplierPullFailedException($supplierCode, sprintf('%s is not an object', $what));
        }

        $object = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new SupplierPullFailedException($supplierCode, sprintf('%s has non-string keys', $what));
            }

            $object[$key] = $item;
        }

        return $object;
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
