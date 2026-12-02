<?php

declare(strict_types=1);

namespace Supplier4Sim\Tests\E2E;

use DateTimeImmutable;

final class Supplier4ApiTest extends SimCase
{
    public function test_dump_streams_all_rows_without_content_length(): void
    {
        $response = $this->dump(['limit' => 100]);

        self::assertSame(200, $response->status);
        self::assertArrayNotHasKey('Content-Length', $response->headers, 'the dump is deliberately chunked-streamed');
        self::assertSame('application/x-ndjson; charset=utf-8', $response->headers['Content-Type']);

        $rows = $this->ndjson($response);
        self::assertCount(30, $rows);
        self::assertArrayNotHasKey('X-Next-Since', $response->headers, 'the final page is short: no cursor');
    }

    public function test_dump_paginates_via_since_and_x_next_since(): void
    {
        $first = $this->dump(['limit' => 7]);
        $rows = $this->ndjson($first);
        self::assertCount(7, $rows);
        self::assertArrayHasKey('X-Next-Since', $first->headers);

        $since = $first->headers['X-Next-Since'];
        $this->h->clock->advance(1); // the dump is 1 request/second
        $second = $this->dump(['limit' => 7, 'since' => $since]);
        $secondRows = $this->ndjson($second);
        self::assertCount(7, $secondRows);

        // `since` is strictly-greater: nothing from the first page may return
        $firstIds = array_map(static fn (array $row): string => $row['supplier_hotel_id'], $rows);
        $secondIds = array_map(static fn (array $row): string => $row['supplier_hotel_id'], $secondRows);
        self::assertSame([], array_intersect($firstIds, $secondIds));
    }

    public function test_dump_splits_pages_by_the_media_byte_cap(): void
    {
        // 100 hotels = 10 rich (~80 MiB of media total) — far above the 64 MiB
        // page cap, so a limit=1000 request must still come back short + full.
        $this->h->fixtures->seed(100, 3);

        $seen = [];
        $since = null;
        $requests = 0;
        while (true) {
            $query = ['limit' => 1000];
            if ($since !== null) {
                $query['since'] = $since;
            }
            $response = $this->dump($query);
            self::assertSame(200, $response->status);
            $requests++;

            $rows = $this->ndjson($response);
            self::assertLessThan(100, count($rows), 'the byte cap must split the page far below the row limit');

            foreach ($rows as $row) {
                $seen[$row['supplier_hotel_id']] = true;
            }

            if (!isset($response->headers['X-Next-Since'])) {
                break;
            }

            $this->h->clock->advance(1); // the dump is 1 request/second

            // the adapter's keyset overlap: resume one second earlier, so rows
            // sharing the cutoff second are re-seen instead of silently lost
            $cursor = new DateTimeImmutable($response->headers['X-Next-Since']);
            $since = $cursor->modify('-1 second')->format('Y-m-d\TH:i:s\Z');
            self::assertLessThan(30, $requests, 'the walk must terminate');
        }

        self::assertCount(100, $seen, 'every hotel must appear at least once across the walk');
    }

    public function test_rich_records_carry_media_on_the_wire(): void
    {
        $rows = $this->ndjson($this->dump(['limit' => 100]));
        $rich = array_values(array_filter(
            $rows,
            static fn (array $row): bool => array_key_exists('media', $row),
        ));

        self::assertCount(3, $rich, 'every 10th of 30 hotels is rich');
        foreach ($rich as $row) {
            self::assertGreaterThanOrEqual(5 * 1024 * 1024, strlen($row['media']));
        }
    }

    public function test_truncate_dump_after_lines_cuts_the_stream_mid_record(): void
    {
        $this->h->store->truncateDumpAfterLines = 3;

        $response = $this->dump(['limit' => 100]);

        self::assertSame(200, $response->status, 'truncation is a transport failure, not an HTTP error');
        $body = $response->body();

        $lines = explode("\n", $body);
        self::assertCount(3, $lines, 'two full lines plus one cut line');
        self::assertSame(1, $this->h->store->counters['truncated_dumps'], 'one truncated dump');

        // the first two lines are complete records, the third is broken JSON
        foreach (array_slice($lines, 0, 2) as $line) {
            self::assertIsArray(json_decode($line, true), 'full lines must remain valid JSON');
        }
        self::assertNull(json_decode($lines[2], true), 'the cut line must NOT be a valid record');
    }

    public function test_admin_can_configure_truncation_through_simulate(): void
    {
        $response = $this->h->call('POST', '/admin/simulate', [
            'auth' => false,
            'json' => ['truncate_dump_after_lines' => 5],
        ]);

        self::assertSame(200, $response->status);
        self::assertSame(5, $this->h->store->truncateDumpAfterLines);
    }

    public function test_admin_simulate_rejects_unknown_fields(): void
    {
        $response = $this->h->call('POST', '/admin/simulate', [
            'auth' => false,
            'json' => ['booking_reject' => true],
        ]);

        self::assertSame(400, $response->status);
        self::assertStringContainsString('booking_reject', $response->body());
    }

    public function test_admin_state_reports_hotel_count_and_flags(): void
    {
        $response = $this->h->call('GET', '/admin/state', ['auth' => false]);
        $state = $response->decoded();

        self::assertSame(200, $response->status);
        self::assertSame(30, $state['hotel_count']);
        self::assertSame(0, $state['truncate_dump_after_lines']);
        self::assertSame('up', $state['mode']);
    }

    public function test_dump_requires_bearer_auth(): void
    {
        $response = $this->h->call('GET', '/dump/hotels.jsonl', ['auth' => false]);
        self::assertSame(401, $response->status);
    }

    public function test_dump_is_rate_limited_to_one_request_per_second(): void
    {
        self::assertSame(200, $this->dump(['limit' => 1])->status);

        $limited = $this->dump(['limit' => 1]);
        self::assertSame(429, $limited->status);
        self::assertArrayHasKey('Retry-After', $limited->headers);

        $this->h->clock->advance(1);
        self::assertSame(200, $this->dump(['limit' => 1])->status);
    }

    public function test_dump_rejects_invalid_pagination_parameters(): void
    {
        $this->assertError($this->dump(['since' => 'not-a-date']), 400, 'INVALID_REQUEST');
        $this->h->clock->advance(1);
        $this->assertError($this->dump(['limit' => 0]), 400, 'INVALID_REQUEST');
        $this->h->clock->advance(1);
        $this->assertError($this->dump(['limit' => 10001]), 400, 'INVALID_REQUEST');
    }

    public function test_mode_down_and_error_rate_are_injected(): void
    {
        $this->h->store->mode = 'down';
        $this->assertError($this->dump(['limit' => 1]), 503, 'SUPPLIER_DOWN');

        $this->h->store->mode = 'up';
        $this->h->store->errorRate = 1.0;
        $this->assertError($this->dump(['limit' => 1]), 500, 'INTERNAL_ERROR');
    }
}
