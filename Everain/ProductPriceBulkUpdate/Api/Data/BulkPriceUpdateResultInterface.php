<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Api\Data;

interface BulkPriceUpdateResultInterface
{
    public function getUpdatedCount(): int;

    public function getValidationErrorsCount(): int;

    public function getNotFoundSkusCount(): int;

    public function getElapsedTime(): float;

    public function getLogFilePath(): string;
}
