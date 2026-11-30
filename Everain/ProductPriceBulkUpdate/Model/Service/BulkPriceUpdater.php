<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Model\Service;

use Everain\ProductPriceBulkUpdate\Api\Data\BulkPriceUpdateResultInterface;
use Everain\ProductPriceBulkUpdate\Model\Dto\BulkPriceUpdateResult;
use Magento\Framework\Exception\LocalizedException;
use Everain\ProductPriceBulkUpdate\Api\BulkPriceUpdaterInterface;
use Everain\ProductPriceBulkUpdate\Model\Csv\PriceCsvReader;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\App\CacheInterface;

class BulkPriceUpdater implements BulkPriceUpdaterInterface
{
    public const string LOG_FILE_PATH = '/var/log/bulk_price.log';

    public function __construct(
        private readonly PriceCsvReader $priceCsvReader,
        private readonly ProductResource $productResource,
        private readonly ResourceConnection $resourceConnection,
        private readonly EavConfig $eavConfig,
        private readonly LoggerInterface $logger,
        private readonly StoreManagerInterface $storeManager,
        private readonly IndexerRegistry $indexerRegistry,
        private readonly CacheInterface $cache
    ) {}

    /**
     * @throws Throwable
     * @throws LocalizedException
     */
    public function execute(string $filePath, int $storeId): BulkPriceUpdateResultInterface
    {
        $this->logger->info(sprintf(
            '=== START Bulk price update | File: "%s" | Store ID: %d ===',
            $filePath,
            $storeId
        ));
        try {
            $startTime = hrtime(true);
            $this->validateStore($storeId);
            $result = $this->priceCsvReader->read($filePath);
            $validRows = $result->validRows;
            $validationErrorsCount = $result->validationErrorsCount;
            $skus = array_keys($validRows);
            $productIdsBySku = array_change_key_case($this->productResource->getProductsIdsBySkus($skus));
            $notFoundSkus = array_keys(array_diff_key($validRows, $productIdsBySku));
            if ($notFoundSkus !== []) {
                $this->logger->warning(sprintf(
                    'Not found SKUs (%d): %s',
                    count($notFoundSkus),
                    implode(', ', $notFoundSkus)
                ));
            }
            $priceData = $this->mapPricesToProductIds($productIdsBySku, $validRows);
            $this->updatePrices($priceData, $storeId);
            $this->reindexAndCleanCache($productIdsBySku);
            $elapsedTime = (hrtime(true) - $startTime) / 1e9;
            $result = new BulkPriceUpdateResult(
                count($priceData),
                $validationErrorsCount,
                count($notFoundSkus),
                $elapsedTime,
                self::LOG_FILE_PATH
            );
            $this->logger->info(sprintf(
                '=== FINISH Bulk price update in %.2fs | File: "%s" | Store ID: %d | Updated: %d | Validation errors: %d | Not found SKUs: %d ===',
                $result->getElapsedTime(),
                $filePath,
                $storeId,
                $result->getUpdatedCount(),
                $result->getValidationErrorsCount(),
                $result->getNotFoundSkusCount()
            ));

            return $result;
        } catch (Throwable $e) {
            $this->logger->error(sprintf(
                '=== FAILED Bulk price update | File: "%s" | Store ID: %d | Error: %s ===',
                $filePath,
                $storeId,
                $e->getMessage()
            ));

            throw $e;
        }

    }

    /**
     * @throws LocalizedException
     */
    private function validateStore(int $storeId): void
    {
        if ($storeId < 0) {
            throw new LocalizedException(__('Store ID cannot be negative.'));
        }

        try {
            $this->storeManager->getStore($storeId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('Store View with ID "%1" does not exist.', $storeId));
        }
    }

    /**
     * @throws Throwable
     * @throws LocalizedException
     */
    private function updatePrices(array $priceData, $storeId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $tableName = $this->resourceConnection->getTableName('catalog_product_entity_decimal');

        $upsertRows = [];
        $productIdsToClearSpecialPrice = [];
        $priceAttributeId = (int) $this->eavConfig->getAttribute(Product::ENTITY, 'price')->getId();
        $specialPriceAttributeId = (int) $this->eavConfig->getAttribute(Product::ENTITY, 'special_price')->getId();

        foreach ($priceData as $productId => [$price, $specialPrice]) {
            $upsertRows[] = [
                'attribute_id' => $priceAttributeId,
                'store_id'     => $storeId,
                'entity_id'    => $productId,
                'value'        => $price,
            ];

            if ($specialPrice !== null) {
                $upsertRows[] = [
                    'attribute_id' => $specialPriceAttributeId,
                    'store_id'     => $storeId,
                    'entity_id'    => $productId,
                    'value'        => $specialPrice,
                ];
            } else {
                $productIdsToClearSpecialPrice[] = $productId;
            }
        }

        $connection->beginTransaction();
        try {
            if ($upsertRows !== []) {
                $connection->insertOnDuplicate($tableName, $upsertRows, ['value']);
            }
            if ($productIdsToClearSpecialPrice !== []) {
                $connection->delete($tableName, [
                    'attribute_id = ?' => $specialPriceAttributeId,
                    'store_id = ?'     => $storeId,
                    'entity_id IN (?)' => $productIdsToClearSpecialPrice,
                ]);
            }

            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, int|string> $productIdsBySku
     * @param array<string, array{float, ?float}> $pricesBySku
     * @return array<int, array{float, ?float}>
     */
    private function mapPricesToProductIds(array $productIdsBySku, array $pricesBySku): array
    {
        $pricesByProductId = [];

        foreach ($productIdsBySku as $sku => $productId) {
            if (isset($pricesBySku[$sku])) {
                $pricesByProductId[(int) $productId] = $pricesBySku[$sku];
            }
        }

        return $pricesByProductId;
    }

    private function reindexAndCleanCache(array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $priceIndexer = $this->indexerRegistry->get('catalog_product_price');
        $priceIndexer->reindexList($productIds);

        $cacheTags = array_map(
            static fn(int $id): string => Product::CACHE_TAG . '_' . $id,
            $productIds
        );
        $this->cache->clean($cacheTags);
    }
}
