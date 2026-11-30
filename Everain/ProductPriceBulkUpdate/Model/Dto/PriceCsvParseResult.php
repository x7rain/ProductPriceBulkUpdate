<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Model\Dto;

readonly class PriceCsvParseResult
{
    /**
     * @param array<string, array{float, ?float}> $validRows Map of SKU => [price, specialPrice]
     */
    public function __construct(
        public array $validRows,
        public int $validationErrorsCount
    ) {
    }
}
