<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Tasks;

use InvalidArgumentException;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Sunnysideup\TemplateOverview\Api\LiveSiteComparer;
use Sunnysideup\TemplateOverview\Api\ReviewInventory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

class ReviewInventoryTask extends BuildTask
{
    protected static string $commandName = 'review-inventory';

    protected string $title = 'Export review inventory';

    protected static string $description = 'Export a read-only review inventory as CSV. CLI only; never overwrites an existing file.';

    private static bool $can_run_in_browser = false;

    /**
     * The command that creates the test plan (CSV), ready to copy. The task is CLI only, so this is how we remind people it exists.
     */
    public static function example_command(): string
    {
        $live = LiveSiteComparer::get_live_base_url();

        return 'vendor/bin/sake tasks:review-inventory --output=_dev/tmp/test-plan.csv --site-base=' . LiveSiteComparer::get_my_site_base_url()
            . ($live !== '' ? ' --live-base=' . $live : '');
    }

    public function getOptions(): array
    {
        return array_merge(parent::getOptions(), [
            new InputOption('output', null, InputOption::VALUE_REQUIRED, 'New CSV file path'),
            new InputOption('site-base', null, InputOption::VALUE_REQUIRED, 'Test site base URL (defaults to Silverstripe base URL)'),
            new InputOption('live-base', null, InputOption::VALUE_REQUIRED, 'Optional live base URL for unverified candidate links'),
        ]);
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (!Director::is_cli()) {
            $output->writeln('This task is available from the CLI only.');
            return Command::FAILURE;
        }
        $path = $input->getOption('output');
        if (!is_string($path) || $path === '') {
            $output->writeln('Provide a new CSV file with --output.');
            return Command::FAILURE;
        }
        try {
            $rows = Injector::inst()->get(ReviewInventory::class)->build(
                (string) ($input->getOption('site-base') ?: Director::absoluteBaseURL()),
                (string) ($input->getOption('live-base') ?: '')
            );
            $file = @fopen($path, 'x');
            if ($file === false) {
                $output->writeln('Could not create the output file; it may already exist or its directory may be unavailable.');
                return Command::FAILURE;
            }
            try {
                if ($rows !== []) {
                    self::writeRow($file, array_keys($rows[0]));
                    foreach ($rows as $row) {
                        self::writeRow($file, array_values($row));
                    }
                }
            } catch (Throwable $exception) {
                fclose($file);
                unlink($path);
                throw $exception;
            }
            fclose($file);
            $output->writeln('Exported ' . count($rows) . ' review rows.');
            return Command::SUCCESS;
        } catch (InvalidArgumentException $exception) {
            $output->writeln('Inventory export failed: ' . $exception->getMessage());
            return Command::FAILURE;
        } catch (Throwable) {
            $output->writeln('Inventory export failed. Check the application error log.');
            return Command::FAILURE;
        }
    }

    private static function writeRow($file, array $row): void
    {
        $safe = array_map(static function ($value): string {
            $value = (string) $value;
            return preg_match('/^[\x00-\x20]*[=+\-@\t\r\n]/u', $value) ? "'" . $value : $value;
        }, $row);
        if (fputcsv($file, $safe, ',', '"', '', "\r\n") === false) {
            throw new \RuntimeException('Could not write CSV output.');
        }
    }
}
