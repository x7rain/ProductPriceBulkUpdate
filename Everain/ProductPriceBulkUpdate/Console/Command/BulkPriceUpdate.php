<?php

declare(strict_types=1);

namespace Everain\ProductPriceBulkUpdate\Console\Command;

use Everain\ProductPriceBulkUpdate\Api\BulkPriceUpdaterInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class BulkPriceUpdate extends Command
{
    private const string ARGUMENT_FILEPATH = 'filepath';
    private const string OPTION_STORE = 'store';
    public function __construct(
        private readonly BulkPriceUpdaterInterface $bulkPriceUpdater
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('catalog:bulk-price:update');
        $this->setDescription('Update product prices in bulk from CSV file');
        $this->setDefinition([
            new InputArgument(
                self::ARGUMENT_FILEPATH,
                InputArgument::REQUIRED,
                'Path to CSV file with product prices'
            ),
            new InputOption(
                self::OPTION_STORE,
                's',
                InputOption::VALUE_OPTIONAL,
                'Store View ID to update prices for',
                0
            )
        ]);

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $filePath = (string) $input->getArgument(self::ARGUMENT_FILEPATH);
        $storeId = (int) $input->getOption(self::OPTION_STORE);

        try {
            $result = $this->bulkPriceUpdater->execute($filePath, $storeId);

            $output->writeln(sprintf(
                '<info>Bulk price update finished in %.2fs.</info>',
                $result->getElapsedTime()
            ));
            $output->writeln(sprintf('Updated: %d', $result->getUpdatedCount()));
            $output->writeln(sprintf('Validation errors: %d', $result->getValidationErrorsCount()));
            $output->writeln(sprintf('Not found SKUs: %d', $result->getNotFoundSkusCount()));
            $output->writeln(sprintf('Detailed report saved to %s', $result->getLogFilePath()));

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>Error: %s</error>', $e->getMessage()));
            return Command::FAILURE;
        }
    }
}
