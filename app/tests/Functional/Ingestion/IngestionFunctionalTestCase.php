<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\CanonicalHotel as CanonicalHotelEntity;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\CanonicalRoomType;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\IngestionInbox;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\SupplierHotelLink;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\SupplierRoomTypeLink;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Boots the kernel against a real Postgres (app-db in Docker — the host has no
 * pdo_pgsql) and rebuilds the Phase 2 schema + declared vocabulary seed.
 */
abstract class IngestionFunctionalTestCase extends KernelTestCase
{
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);

        $this->rebuildSchema();
        $this->seedVocabulary();
    }

    protected function rebuildSchema(): void
    {
        $connection = $this->entityManager->getConnection();
        $schemaManager = $connection->createSchemaManager();

        foreach ([
            'raw_quarantine',
            'outbox_messages',
            'poisoned_messages',
            'ingestion_failures',
            'ingestion_inbox',
            'supplier_room_type_links',
            'supplier_hotel_links',
            'canonical_room_types',
            'canonical_hotels',
        ] as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $schemaManager->dropTable($table);
            }
        }

        $tool = new SchemaTool($this->entityManager);
        $tool->createSchema(array_map(
            fn (string $class): \Doctrine\ORM\Mapping\ClassMetadata => $this->entityManager->getClassMetadata($class),
            [
                CanonicalHotelEntity::class,
                SupplierHotelLink::class,
                CanonicalRoomType::class,
                SupplierRoomTypeLink::class,
                IngestionInbox::class,
                \App\Shared\Infrastructure\Persistence\Doctrine\Entity\PoisonedMessage::class,
                \App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\IngestionFailure::class,
                \App\IngestionFeature\Infrastructure\Persistence\Doctrine\Entity\OutboxMessage::class,
                \App\IngestionFeature\Infrastructure\Persistence\Doctrine\Entity\RawQuarantine::class,
            ],
        ));

        // SchemaTool cannot express the tier invariant (Doctrine attributes have
        // no CHECK support) — mirror the migration explicitly.
        $this->entityManager->getConnection()->executeStatement(
            'ALTER TABLE supplier_hotel_links
             ADD CONSTRAINT chk_supplier_hotel_links_raw_tier
             CHECK ((raw_payload IS NULL) <> (raw_payload_ref IS NULL))',
        );
    }

    protected function seedVocabulary(): void
    {
        $connection = $this->entityManager->getConnection();

        $connection->executeStatement(<<<'SQL'
INSERT INTO canonical_room_types (id, name) VALUES
    (1, 'standard'), (2, 'superior'), (3, 'deluxe'), (4, 'family')
SQL);

        $connection->executeStatement(<<<'SQL'
INSERT INTO supplier_room_type_links (supplier_code, supplier_room_type_name, canonical_room_type_id) VALUES
    ('s1', 'Standard Double', 1),
    ('s1', 'Superior Twin', 2),
    ('s1', 'Deluxe King', 3),
    ('s1', 'Family Suite', 4),
    ('s2', 'Standard Twin', 1),
    ('s2', 'Superior King', 2),
    ('s2', 'Deluxe Suite', 3),
    ('s2', 'Family Room', 4),
    ('s3', 'Classic Room', 1),
    ('s3', 'Executive Room', 2),
    ('s3', 'Junior Suite', 3),
    ('s3', 'Presidential Suite', 4)
SQL);

        $connection->executeStatement("SELECT setval('canonical_room_types_id_seq', 4)");
    }

    protected function event(
        string $supplierHotelId,
        string $updatedAt,
        string $supplierCode = 's1',
        string $name = 'Test Hotel',
        ?string $messageId = null,
        int $starRating = 4,
    ): NormalizedHotelEvent {
        return new NormalizedHotelEvent(
            messageId: $messageId ?? (string) \Symfony\Component\Uid\Uuid::v7(),
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: $supplierCode,
            supplierHotelId: $supplierHotelId,
            updatedAt: new \DateTimeImmutable($updatedAt),
            name: $name,
            city: 'Moscow',
            address: '1 Test Street',
            latitude: '55.7',
            longitude: '37.6',
            starRating: $starRating,
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
        );
    }

    protected function countRows(string $table): int
    {
        return (int) $this->entityManager->getConnection()
            ->executeQuery(sprintf('SELECT COUNT(*) FROM %s', $table))
            ->fetchOne();
    }

    /**
     * The pull always writes the link row (raw snapshot) before the event is
     * consumed; the writer treats a missing link as terminal (D2), so tests
     * that exercise the write path seed one first.
     */
    protected function seedLink(string $supplierHotelId, string $supplierCode = 's1'): void
    {
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
INSERT INTO supplier_hotel_links (supplier_code, supplier_hotel_id, canonical_hotel_id,
                                  match_method, confidence_score, is_locked, raw_payload, linked_at)
VALUES (:code, :id, NULL, 'auto', '1.00', false, '{}'::jsonb, now())
SQL, ['code' => $supplierCode, 'id' => $supplierHotelId]);
    }
}
