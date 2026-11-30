<?php

declare(strict_types=1);

namespace Supplier2Sim\Endpoints;

use DateTimeImmutable;
use DateTimeZone;
use Supplier2Sim\Db\HotelRepository;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;
use Supplier2Sim\State\Store;
use Supplier2Sim\Support\Clock;
use Supplier2Sim\Support\Xml;

final class DumpHotelsXml
{
    private const REGENERATE_FRACTION = 0.05;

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

        if ($this->store->regenerateDump) {
            $now = (new DateTimeImmutable('@' . $this->clock->now()))->setTimezone(new DateTimeZone('UTC'));
            $salt = $now->format('Y-m-d\TH:i:s\Z');
            $this->hotels->regenerate(self::REGENERATE_FRACTION, $salt, $now);
            $this->hotels->setGeneratedAt($salt);
            $this->hotels->setPriceSalt($salt);
        }

        $generatedAt = $this->hotels->generatedAt() ?? '';

        return Response::stream(200, function () use ($generatedAt): void {
            echo Xml::declaration();
            echo '<hotels generated_at="' . Xml::escape($generatedAt) . '">' . "\n";
            $this->hotels->each(function (array $hotel): void {
                $this->writeHotel($hotel);
            });
            echo '</hotels>' . "\n";
        }, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /**
     * @param array<string, mixed> $hotel
     */
    private function writeHotel(array $hotel): void
    {
        echo '<hotel id="' . Xml::escape((string) $hotel['supplier_hotel_id'])
            . '" stars="' . (int) $hotel['stars']
            . '" updated_at="' . Xml::escape((string) $hotel['updated_at']) . '">' . "\n";
        echo '<name>' . Xml::escape((string) $hotel['name']) . '</name>' . "\n";
        echo '<city>' . Xml::escape((string) $hotel['city']) . '</city>' . "\n";
        echo '<address>' . Xml::escape((string) $hotel['address']) . '</address>' . "\n";
        $coords = $hotel['coordinates'] ?? [];
        echo '<coordinates lat="' . Xml::escape((string) ($coords['lat'] ?? ''))
            . '" lng="' . Xml::escape((string) ($coords['lng'] ?? '')) . '" />' . "\n";
        echo '<rooms>' . "\n";
        foreach ($hotel['rooms'] as $room) {
            $this->writeRoom($room);
        }
        echo '</rooms>' . "\n";
        echo '</hotel>' . "\n";
    }

    /**
     * @param array<string, mixed> $room
     */
    private function writeRoom(array $room): void
    {
        echo '<room>' . "\n";
        echo '<type>' . Xml::escape((string) $room['room_type_name']) . '</type>' . "\n";
        echo '<capacity>' . (int) $room['capacity'] . '</capacity>' . "\n";
        echo '<rooms_count>' . (int) $room['rooms_count'] . '</rooms_count>' . "\n";
        echo '<price_per_night currency="' . Xml::escape((string) ($room['currency'] ?? 'RUB')) . '">'
            . Xml::escape((string) $room['price_per_night']) . '</price_per_night>' . "\n";

        $policy = $room['cancellation_policy'] ?? [];
        $freeUntil = $policy['free_until'] ?? null;
        echo '<cancellation_policy>' . "\n";
        echo '<type>' . Xml::escape((string) ($policy['type'] ?? 'free_until')) . '</type>' . "\n";
        echo '<free_until>' . ($freeUntil !== null ? Xml::escape((string) $freeUntil) : '') . '</free_until>' . "\n";
        echo '<penalty_percent>' . (int) ($policy['penalty_percent'] ?? 0) . '</penalty_percent>' . "\n";
        echo '</cancellation_policy>' . "\n";
        echo '</room>' . "\n";
    }
}
