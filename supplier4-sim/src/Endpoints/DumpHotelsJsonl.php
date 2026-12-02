<?php

declare(strict_types=1);

namespace Supplier4Sim\Endpoints;

use DateTimeImmutable;
use DateTimeZone;
use Supplier4Sim\Db\HotelRepository;
use Supplier4Sim\Http\HttpException;
use Supplier4Sim\Http\Request;
use Supplier4Sim\Http\Response;
use Supplier4Sim\State\Store;
use Supplier4Sim\Support\Clock;
use Supplier4Sim\Support\Json;

final class DumpHotelsJsonl
{
    /**
     * A page never exceeds this many bytes of media — with 5-10 MiB records
     * a row-limited page would blow up both the sim (materialized rows) and
     * the aggregator (buffered read). The dump is deliberately CHUNKED
     * streaming (no Content-Length): the aggregator must read it line by line
     * and treat a truncated stream as a loud failure. The buffered S1 dump is
     * the opposite design — the ingestion absorbs the divergence.
     */
    private const MAX_PAGE_MEDIA_BYTES = 64 * 1024 * 1024;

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

        $page = $this->hotels->page($since, $limit, self::MAX_PAGE_MEDIA_BYTES);
        $rows = $page['rows'];

        $headers = ['Content-Type' => 'application/x-ndjson; charset=utf-8'];
        if ($page['full'] && $rows !== []) {
            $headers['X-Next-Since'] = (string) $rows[array_key_last($rows)]['updated_at'];
        }

        $truncateAfter = $this->store->truncateDumpAfterLines;
        $store = $this->store;

        return Response::stream(200, static function () use ($rows, $truncateAfter, $store): void {
            $index = 0;
            foreach ($rows as $row) {
                $index++;
                if ($truncateAfter > 0 && $index === $truncateAfter) {
                    // cut this line in half mid-JSON and stop the stream —
                    // the client must see an incomplete record, not a page
                    $store->increment('truncated_dumps');
                    $line = Json::encode($row) . "\n";
                    echo substr($line, 0, max(1, intdiv(strlen($line), 2)));
                    return;
                }
                echo Json::encode($row), "\n";
            }
        }, $headers);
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
