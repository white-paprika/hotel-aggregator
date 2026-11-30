<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Doctrine persistence model for a canonical hotel. Lives in Infrastructure,
 * never in the Domain. Not final: ORM lazy-ghost proxies extend entities.
 */
#[ORM\Entity]
#[ORM\Table(name: 'canonical_hotels')]
#[ORM\Index(name: 'idx_canonical_hotels_city', columns: ['city'])]
class CanonicalHotel
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column(length: 255)]
    private string $city = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $address = null;

    #[ORM\Column(name: 'normalized_address', length: 255, nullable: true)]
    private ?string $normalizedAddress = null;

    #[ORM\Column(length: 20)]
    private string $latitude = '';

    #[ORM\Column(length: 20)]
    private string $longitude = '';

    #[ORM\Column(name: 'star_rating', type: Types::SMALLINT)]
    private int $starRating = 1;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'check_in_time', length: 5, nullable: true)]
    private ?string $checkInTime = null;

    #[ORM\Column(name: 'check_out_time', length: 5, nullable: true)]
    private ?string $checkOutTime = null;

    /** @var list<string> photo URLs as stored in the jsonb column */
    #[ORM\Column(type: 'jsonb')]
    private array $photos = [];

    #[ORM\Column(name: 'primary_supplier_code', length: 8)]
    private string $primarySupplierCode = '';

    #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function setCity(string $city): void
    {
        $this->city = $city;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(?string $address): void
    {
        $this->address = $address;
    }

    public function getNormalizedAddress(): ?string
    {
        return $this->normalizedAddress;
    }

    public function setNormalizedAddress(?string $normalizedAddress): void
    {
        $this->normalizedAddress = $normalizedAddress;
    }

    public function getLatitude(): string
    {
        return $this->latitude;
    }

    public function setLatitude(string $latitude): void
    {
        $this->latitude = $latitude;
    }

    public function getLongitude(): string
    {
        return $this->longitude;
    }

    public function setLongitude(string $longitude): void
    {
        $this->longitude = $longitude;
    }

    public function getStarRating(): int
    {
        return $this->starRating;
    }

    public function setStarRating(int $starRating): void
    {
        $this->starRating = $starRating;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getCheckInTime(): ?string
    {
        return $this->checkInTime;
    }

    public function setCheckInTime(?string $checkInTime): void
    {
        $this->checkInTime = $checkInTime;
    }

    public function getCheckOutTime(): ?string
    {
        return $this->checkOutTime;
    }

    public function setCheckOutTime(?string $checkOutTime): void
    {
        $this->checkOutTime = $checkOutTime;
    }

    /**
     * @return list<string>
     */
    public function getPhotos(): array
    {
        return $this->photos;
    }

    /**
     * @param list<string> $photos
     */
    public function setPhotos(array $photos): void
    {
        $this->photos = $photos;
    }

    public function getPrimarySupplierCode(): string
    {
        return $this->primarySupplierCode;
    }

    public function setPrimarySupplierCode(string $primarySupplierCode): void
    {
        $this->primarySupplierCode = $primarySupplierCode;
    }

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeInterface $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }
}
