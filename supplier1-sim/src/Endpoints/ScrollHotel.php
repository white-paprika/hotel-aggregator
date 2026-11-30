<?php

declare(strict_types=1);

namespace Supplier1Sim\Endpoints;

use Supplier1Sim\Db\HotelRepository;
use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;

final class ScrollHotel
{
    public function __construct(private readonly HotelRepository $hotels)
    {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $id = $params['supplier_hotel_id'] ?? '';
        $hotel = $this->hotels->find($id);
        if ($hotel === null) {
            throw new HttpException(404, 'HOTEL_NOT_FOUND', 'Hotel not found');
        }

        return Response::json(200, $hotel);
    }
}
