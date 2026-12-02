<?php

declare(strict_types=1);

namespace Supplier1Sim\Endpoints;

use DateTimeImmutable;
use DateTimeZone;
use Supplier1Sim\Db\HotelRepository;
use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\Store;
use Supplier1Sim\Support\Clock;
use Supplier1Sim\Support\Json;

/**
 * The S1 dump is deliberately BUFFERED (full page body + Content-Length):
 * the contract caps records small, so the whole page is bounded by
 * construction. S4's dump is the opposite — chunked streaming, no
 * Content-Length — and the aggregator's ingestion absorbs both transport
 * modes (see docs/decision-log.md, 2026-12-02). This is the "not ideal"
 * supplier the aggregator must face, not converge with.
 */
final class DumpHotelsJsonl
{
    public function __construct(
        private readonly HotelRepository $hotels,
        private readonly Store $store,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('dump_requests');

        $since = $this->since($request);
        $limit = $this->limit($request);

        if ($this->store->mutateDump) {
            $this->hotels->touchRandom((new DateTimeImmutable('@' . $this->clock->now()))->setTimezone(new DateTimeZone('UTC')));
        }

        $rows = $this->hotels->page($since, $limit);
        $headers = ['Content-Type' => 'application/x-ndjson; charset=utf-8'];
        if (count($rows) === $limit && $rows !== []) {
            $headers['X-Next-Since'] = (string) $rows[array_key_last($rows)]['updated_at'];
        }

        $body = '';
        foreach ($rows as $row) {
            $body .= Json::encode($row) . "\n";
        }
        $headers['Content-Length'] = (string) strlen($body);

        return new Response(200, $headers, $body);
    }

    private function since(Request $request): ?DateTimeImmutable
    {
        if (!array_key_exists('since', $request->query)) {
            return null;
        }
        $raw = $request->query['since'];
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw)) {
            throw new HttpException(400, 'INVALID_REQUEST', 'since must be ISO-8601');
        }

        try {
            return (new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new HttpException(400, 'INVALID_REQUEST', 'since must be ISO-8601');
        }
    }

    private function limit(Request $request): int
    {
        if (!array_key_exists('limit', $request->query)) {
            return 1000;
        }

        $raw = $request->query['limit'];
        $valid = is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1);
        if (!$valid) {
            throw new HttpException(400, 'INVALID_REQUEST', 'limit must be a positive integer');
        }

        $limit = (int) $raw;
        if ($limit < 1 || $limit > 10000) {
            throw new HttpException(400, 'INVALID_REQUEST', 'limit must be between 1 and 10000');
        }

        return $limit;
    }
}
