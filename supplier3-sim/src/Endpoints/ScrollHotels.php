<?php

declare(strict_types=1);

namespace Supplier3Sim\Endpoints;

use Supplier3Sim\Db\HotelRepository;
use Supplier3Sim\Http\HttpException;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\Store;

final class ScrollHotels
{
    public function __construct(
        private readonly HotelRepository $hotels,
        private readonly Store $store,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('scroll_requests');

        $cursor = $this->cursor($request);
        $limit = $this->limit($request);

        $rows = $this->hotels->pageAfter($cursor, $limit);

        $body = ['hotels' => $rows];
        $body['next_cursor'] = count($rows) === $limit
            ? (string) $rows[array_key_last($rows)]['supplier_hotel_id']
            : null;

        return Response::json(200, $body);
    }

    private function cursor(Request $request): string
    {
        if (!array_key_exists('cursor', $request->query)) {
            return '';
        }

        $raw = $request->query['cursor'];
        if ($raw === null || $raw === '') {
            return '';
        }
        if (!is_string($raw)) {
            throw new HttpException(400, 'INVALID_REQUEST', 'cursor must be a string');
        }

        return $raw;
    }

    private function limit(Request $request): int
    {
        if (!array_key_exists('limit', $request->query)) {
            return 100;
        }

        $raw = $request->query['limit'];
        $valid = is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1);
        if (!$valid) {
            throw new HttpException(400, 'INVALID_REQUEST', 'limit must be a positive integer');
        }

        $limit = (int) $raw;
        if ($limit < 1 || $limit > 1000) {
            throw new HttpException(400, 'INVALID_REQUEST', 'limit must be between 1 and 1000');
        }

        return $limit;
    }
}
