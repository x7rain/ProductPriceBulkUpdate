<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Model\Csv;

use Everain\ProductPriceBulkUpdate\Model\Dto\PriceCsvParseResult;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class PriceCsvReader
{
    private const string DELIMITER = ';';
    private const array EXPECTED_HEADER = ['sku', 'price', 'special_price'];

    public function __construct(
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Validate CSV header and parse rows into [sku => [price, specialPrice]], logging errors and duplicates.
     *
     * @throws LocalizedException
     */
    public function read(string $filePath): PriceCsvParseResult
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new LocalizedException(__('File "%1" does not exist or is not readable.', $filePath));
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new LocalizedException(__('Unable to open file "%1" for reading.', $filePath));
        }

        try {
            $this->validateHeader($handle, $filePath);

            /** @var array<string, array{float, ?float}> $validRows */
            $validRows = [];
            /** @var array<string, int> $seenLines */
            $seenLines = [];
            $validationErrorsCount = 0;
            $lineNumber = 1;

            while (($rawRow = fgetcsv($handle, separator: self::DELIMITER, escape: '')) !== false) {
                $lineNumber++;
                //skip empty lines
                if ($rawRow === [null] || (count($rawRow) === 1 && trim((string) $rawRow[0]) === '')) {
                    continue;
                }

                $parsed = $this->parseAndValidateRow($rawRow, $lineNumber);
                if ($parsed === null) {
                    $validationErrorsCount++;
                    continue;
                }

                [$sku, $price, $specialPrice] = $parsed;

                //duplicates handle
                $normalizedSku = mb_strtolower($sku);
                if (isset($validRows[$normalizedSku])) {
                    [$prevPrice, $prevSpecialPrice] = $validRows[$normalizedSku];
                    $this->logger->warning(sprintf(
                        'Line %d: Duplicate SKU "%s" found. Ignoring previous valid entry from line %d (price: %s, special_price: %s) in favor of new values (price: %s, special_price: %s).',
                        $lineNumber,
                        $sku,
                        $seenLines[$normalizedSku],
                        $prevPrice,
                        $prevSpecialPrice ?? 'null',
                        $price,
                        $specialPrice ?? 'null'
                    ));
                }

                $validRows[$normalizedSku] = [$price, $specialPrice];
                $seenLines[$normalizedSku] = $lineNumber;
            }

            return new PriceCsvParseResult($validRows, $validationErrorsCount);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @throws LocalizedException
     */
    private function validateHeader($handle, string $filePath): void
    {
        $header = fgetcsv($handle, separator: self::DELIMITER, escape: '');
        if ($header === false || $header === [null]) {
            throw new LocalizedException(__('CSV file "%1" is empty.', $filePath));
        }

        // remove UTF-8 BOM
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $normalizedHeader = array_map(static fn($col): string => trim((string) $col), $header);

        if ($normalizedHeader !== self::EXPECTED_HEADER) {
            throw new LocalizedException(
                __(
                    'Invalid CSV format in "%1". Expected header "%2" separated by ";".',
                    $filePath,
                    implode(self::DELIMITER, self::EXPECTED_HEADER)
                )
            );
        }
    }

    /**
     * @param array<int, string|null> $rawRow
     * @return array{string, float, ?float}|null
     */
    private function parseAndValidateRow(array $rawRow, int $lineNumber): ?array
    {
        $sku = trim(($rawRow[0] ?? ''));

        if (count($rawRow) !== 3) {
            $this->logRowError($lineNumber, $sku, 'Invalid column count (expected sku, price, special_price)');
            return null;
        }

        if ($sku === '') {
            $this->logRowError($lineNumber, $sku, 'SKU is empty');
            return null;
        }

        $rawPrice = trim(($rawRow[1] ?? ''));
        if ($rawPrice === '' || !is_numeric($rawPrice) || (float) $rawPrice <= 0) {
            $this->logRowError($lineNumber, $sku, sprintf('Invalid price "%s" (must be a number greater than 0)', $rawPrice));
            return null;
        }
        $price = (float) $rawPrice;

        $rawSpecialPrice = trim(($rawRow[2] ?? ''));
        $specialPrice = null;

        if ($rawSpecialPrice !== '') {
            if (!is_numeric($rawSpecialPrice) || (float) $rawSpecialPrice <= 0) {
                $this->logRowError($lineNumber, $sku, sprintf('Invalid special_price "%s" (must be a number greater than 0)', $rawSpecialPrice));
                return null;
            }

            $specialPrice = (float) $rawSpecialPrice;
            if ($specialPrice >= $price) {
                $this->logRowError($lineNumber, $sku, sprintf('Invalid special_price (%s) must be strictly less than price (%s)', $specialPrice, $price));
                return null;
            }
        }

        return [$sku, $price, $specialPrice];
    }

    private function logRowError(int $lineNumber, string $sku, string $reason): void
    {
        $this->logger->warning(sprintf(
            'Line %d (SKU: %s): %s.',
            $lineNumber,
            $sku !== '' ? $sku : 'N/A',
            $reason
        ));
    }
}
