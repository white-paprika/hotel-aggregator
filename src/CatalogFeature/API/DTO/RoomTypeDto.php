<?php

declare(strict_types=1);

namespace App\CatalogFeature\API\DTO;

/**
 * Read model for a canonical room type. Reserved for FR-2 (room listing grouped
 * by canonical type); populated in Phase 3, not used by the skeleton.
 */
final class RoomTypeDto
{
    public function __construct(
        private readonly ?int $id,
        private readonly string $name,
        private readonly ?int $capacity,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCapacity(): ?int
    {
        return $this->capacity;
    }
}
