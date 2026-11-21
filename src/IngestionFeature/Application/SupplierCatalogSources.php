<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\IngestionFeature\API\Service\CatalogSourceInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Narrow service locator: many catalog sources, one pull needs one of them,
 * and each scoped HTTP client is expensive to build. Adapters are tagged
 * `ingestion.catalog_source` with the supplier key; the locator builds only
 * the selected one (notes 01-step 7).
 */
final class SupplierCatalogSources
{
    public function __construct(
        #[AutowireLocator('ingestion.catalog_source', indexAttribute: 'key')]
        private readonly ContainerInterface $sources,
    ) {
    }

    /**
     * @throws \InvalidArgumentException for an unknown supplier
     */
    public function get(string $supplierCode): CatalogSourceInterface
    {
        if (!$this->sources->has($supplierCode)) {
            throw new \InvalidArgumentException(sprintf('Unknown supplier "%s".', $supplierCode));
        }

        return $this->sources->get($supplierCode);
    }
}
