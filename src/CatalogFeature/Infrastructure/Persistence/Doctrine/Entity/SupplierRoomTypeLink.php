<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Supplier-declared room-type vocabulary (permanent, declarative, never fuzzy).
 */
#[ORM\Entity]
#[ORM\Table(name: 'supplier_room_type_links')]
class SupplierRoomTypeLink
{
    #[ORM\Id]
    #[ORM\Column(name: 'supplier_code', length: 8)]
    private string $supplierCode;

    #[ORM\Id]
    #[ORM\Column(name: 'supplier_room_type_name', length: 64)]
    private string $supplierRoomTypeName;

    #[ORM\Column(name: 'canonical_room_type_id', type: Types::BIGINT)]
    private ?int $canonicalRoomTypeId = null;

    public function __construct(string $supplierCode, string $supplierRoomTypeName)
    {
        $this->supplierCode = $supplierCode;
        $this->supplierRoomTypeName = $supplierRoomTypeName;
    }

    public function getSupplierCode(): string
    {
        return $this->supplierCode;
    }

    public function getSupplierRoomTypeName(): string
    {
        return $this->supplierRoomTypeName;
    }

    public function getCanonicalRoomTypeId(): ?int
    {
        return $this->canonicalRoomTypeId;
    }

    public function setCanonicalRoomTypeId(?int $canonicalRoomTypeId): void
    {
        $this->canonicalRoomTypeId = $canonicalRoomTypeId;
    }
}
