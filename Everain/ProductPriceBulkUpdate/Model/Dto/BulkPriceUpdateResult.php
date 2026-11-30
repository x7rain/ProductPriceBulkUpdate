<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Model\Dto;

use Everain\ProductPriceBulkUpdate\Api\Data\BulkPriceUpdateResultInterface;

readonly class BulkPriceUpdateResult implements BulkPriceUpdateResultInterface
{
    public function __construct(
        private int $updatedCount,
        private int $validationErrorsCount,
        private int $notFoundSkusCount,
        private float $elapsedTime,
        private string $logFilePath
    ) {}

    public function getUpdatedCount(): int
    {
        return $this->updatedCount;
    }

    public function getValidationErrorsCount(): int
    {
        return $this->validationErrorsCount;
    }

    public function getNotFoundSkusCount(): int
    {
        return $this->notFoundSkusCount;
    }

    public function getElapsedTime(): float
    {
        return $this->elapsedTime;
    }

    public function getLogFilePath(): string
    {
        return $this->logFilePath;
    }
}
