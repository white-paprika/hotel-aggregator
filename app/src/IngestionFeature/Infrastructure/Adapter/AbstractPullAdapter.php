<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Adapter;

use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Domain\Exception\InvalidRecordException;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\RejectedRecord;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Domain\SupplierContract;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Shared adapter scaffolding: response guarding (transport vs meaning) and
 * field helpers. The concrete adapters translate one supplier contract.
 *
 * Two distinct failure classes, by design:
 *  - SupplierPullFailedException — the PULL cannot continue (transport,
 *    page-level corruption, rate limit). No record identity exists.
 *  - InvalidRecordException — ONE record failed normalization (shape,
 *    missing field, timestamp). The adapter converts it into a
 *    RejectedRecord; the pull continues and the record is quarantined.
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

    /**
     * Classifies an oversized record body into a RejectedRecord WITHOUT
     * decoding it — a resource guard, not a second authority: the contract
     * gate would reject the same record later, but decoding a huge line
     * first inflates memory 3-5x and quarantine needs only the raw bytes.
     * Returns null when the body is within the contract limit.
     */
    protected static function rejectIfTooLarge(string $supplierCode, string $body, SupplierContract $contract): ?RejectedRecord
    {
        if (strlen($body) <= $contract->maxRecordBytes) {
            return null;
        }

        return new RejectedRecord(
            supplierCode: $supplierCode,
            supplierHotelId: null,
            rejectionReason: RejectionReason::RecordTooLarge,
            message: sprintf('record is %d bytes, limit is %d', strlen($body), $contract->maxRecordBytes),
            rawBody: $body,
        );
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
     * Shared supplier timestamp parser (S1/S2/S3/S4 all use the same ISO-8601
     * UTC wire format). Per-record: an unparseable timestamp is a rejected
     * record, not a pull failure.
     */
    protected function parseUpdatedAt(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));

        if ($date === false) {
            throw new InvalidRecordException(RejectionReason::InvalidTimestamp, sprintf('invalid updated_at "%s"', $value));
        }

        return $date;
    }

    /**
     * Decodes one jsonl record line with the record-level classification:
     * invalid JSON → malformed_json, a non-object or non-string keys →
     * non_object_record. The adapter catches InvalidRecordException around
     * the per-record loop and turns it into a RejectedRecord.
     *
     * @return array<string, mixed>
     */
    protected static function jsonRecord(string $json, string $what): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidRecordException(RejectionReason::MalformedJson, sprintf('%s is not valid JSON: %s', $what, $e->getMessage()));
        }

        return self::asRecordObject($decoded, $what);
    }

    /**
     * The trusted boundary between an untyped decoded value and the typed
     * adapter code — record-level: a non-object is a rejected record.
     *
     * @return array<string, mixed>
     */
    protected static function asRecordObject(mixed $value, string $what): array
    {
        if (!is_array($value)) {
            throw new InvalidRecordException(RejectionReason::NonObjectRecord, sprintf('%s is not an object', $what));
        }

        foreach ($value as $key => $_) {
            if (!is_string($key)) {
                throw new InvalidRecordException(RejectionReason::NonObjectRecord, sprintf('%s has non-string keys', $what));
            }
        }

        return $value;
    }

    /**
     * Page-level twin of asRecordObject: the whole page is not an object, so
     * no per-record identity exists — the pull fails loudly.
     *
     * @return array<string, mixed>
     */
    protected static function asObject(mixed $value, string $supplierCode, string $what): array
    {
        if (!is_array($value)) {
            throw new SupplierPullFailedException($supplierCode, sprintf('%s is not an object', $what));
        }

        foreach ($value as $key => $_) {
            if (!is_string($key)) {
                throw new SupplierPullFailedException($supplierCode, sprintf('%s has non-string keys', $what));
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new InvalidRecordException(RejectionReason::MissingField, sprintf('missing required field "%s"', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function requireInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new InvalidRecordException(RejectionReason::MissingField, sprintf('missing required field "%s"', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function requireArray(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value)) {
            throw new InvalidRecordException(RejectionReason::MissingField, sprintf('missing required field "%s"', $key));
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
    protected function requireListOfObjects(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidRecordException(RejectionReason::MissingField, sprintf('field "%s" must be a list of objects', $key));
        }

        $items = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new InvalidRecordException(RejectionReason::MissingField, sprintf('field "%s" must be a list of objects', $key));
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
