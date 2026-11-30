<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Api;

use Everain\ProductPriceBulkUpdate\Api\Data\BulkPriceUpdateResultInterface;
use Magento\Framework\Exception\LocalizedException;

interface BulkPriceUpdaterInterface
{
    /**
     * Update product prices from CSV file and return execution statistics.
     *
     * @throws LocalizedException
     */
    public function execute(string $filePath, int $storeId): BulkPriceUpdateResultInterface;
}
